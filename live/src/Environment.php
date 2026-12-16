<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Live;

use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerToken;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Contract\Credentials\Credentials;
use OrganiseYou\LlmGateway\Contract\Credentials\HeaderKey;
use OrganiseYou\LlmGateway\Contract\Credentials\NoCredentials;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\InvalidValue;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Contract\Secret;
use OrganiseYou\LlmGateway\GatewayConfig;
use OrganiseYou\LlmGateway\GatewayFactory;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\Preset;
use SensitiveParameter;

/**
 * Reads the variables of one preset from the environment and checks them, without sending anything and without
 * building a transport or a gateway (decisions G341 to G343).
 *
 * The names: LG_KEY_<ID>, LG_NO_KEY_<ID>, LG_KEY_KIND_<ID>, LG_MODEL_<ID>, LG_BASE_URL_<ID> and LG_FIELD_<ID>_<FIELD>,
 * where <ID> is the preset id in capitals with `-` as `_`, and <FIELD> the key of a field of the preset in capitals.
 * LG_TIMEOUT is shared by all presets. An empty variable counts as not set.
 */
final class Environment
{
    public const string TIMEOUT = 'LG_TIMEOUT';

    public const float DEFAULT_TIMEOUT_SECONDS = 60.0;

    public const float MAX_TIMEOUT_SECONDS = 600.0;

    /**
     * The variables of a preset, with whether each is needed and what it holds, in the order the README lists them.
     *
     * @return list<array{string, string, string}> name, "required" / "optional" / a condition, meaning
     */
    public static function variables(Preset $preset): array
    {
        $id = self::suffix($preset->id);
        $acceptsNone = in_array(CredentialKind::None, $preset->credentialKinds, true);
        $keyKinds = self::keyKinds($preset);
        $token = $keyKinds === [CredentialKind::BearerToken];

        $rows = [];
        $rows[] = [
            'LG_KEY_' . $id,
            $acceptsNone ? 'required, unless LG_NO_KEY_' . $id . '=1' : 'required',
            $token ? 'a short-lived access token (sent as a bearer token)' : 'the API key',
        ];
        if ($acceptsNone) {
            $rows[] = ['LG_NO_KEY_' . $id, 'optional', '1 for a server that asks for no key (then LG_KEY_' . $id . ' stays unset)'];
        }
        if (count($keyKinds) > 1) {
            $rows[] = [
                'LG_KEY_KIND_' . $id,
                'optional',
                'how the key is sent: ' . implode(' or ', array_map(fn(CredentialKind $kind): string => $kind->value, $keyKinds))
                    . ' (default ' . $keyKinds[0]->value . ')',
            ];
        }
        $rows[] = ['LG_MODEL_' . $id, 'required', 'the model to check, as the provider names it'];

        if ($preset->baseUrlRule === BaseUrlRule::CustomerMust) {
            $rows[] = ['LG_BASE_URL_' . $id, 'required', 'the address of the server'];
        } elseif ($preset->baseUrlRule === BaseUrlRule::CustomerMay) {
            $rows[] = ['LG_BASE_URL_' . $id, 'optional', 'an address instead of ' . (string) $preset->defaultBaseUrl];
        }

        $placeholders = $preset->placeholders();
        foreach ($preset->fields as $field) {
            $needed = match (true) {
                $field->required => 'required',
                in_array($field->key, $placeholders, true) => 'required, unless LG_BASE_URL_' . $id . ' is set',
                default => 'optional',
            };
            $rows[] = [self::fieldVariable($preset->id, $field->key), $needed, $field->label];
        }

        return $rows;
    }

    /**
     * @param array<string, string> $variables the environment, as getenv() gives it
     */
    public static function read(Preset $preset, #[SensitiveParameter] array $variables): Reading
    {
        $value = static fn(string $name): ?string => isset($variables[$name]) && $variables[$name] !== '' ? $variables[$name] : null;
        $id = self::suffix($preset->id);
        $missing = [];
        $problems = [];

        // The model.
        $modelVariable = 'LG_MODEL_' . $id;
        $model = $value($modelVariable);
        if ($model === null) {
            $missing[] = $modelVariable;
        } elseif (preg_match('/[\x00-\x1f\x7f]/', $model) === 1) {
            $problems[] = $modelVariable . ' holds a control character.';
        }

        // The address.
        $baseUrlVariable = 'LG_BASE_URL_' . $id;
        $baseUrl = $value($baseUrlVariable);
        if ($preset->baseUrlRule === BaseUrlRule::Fixed && $baseUrl !== null) {
            $problems[] = $baseUrlVariable . ' is set, but this preset has a fixed address: unset it.';
            $baseUrl = null;
        }
        if ($preset->baseUrlRule === BaseUrlRule::CustomerMust && $baseUrl === null) {
            $missing[] = $baseUrlVariable;
        }

        // The settings.
        $settings = [];
        $placeholders = $preset->placeholders();
        foreach ($preset->fields as $field) {
            $name = self::fieldVariable($preset->id, $field->key);
            $setting = $value($name);
            if ($setting === null) {
                if ($field->required) {
                    $missing[] = $name;
                } elseif ($baseUrl === null && in_array($field->key, $placeholders, true)) {
                    $missing[] = $name . ' (or ' . $baseUrlVariable . ')';
                }

                continue;
            }
            if (! $field->accepts($setting)) {
                $problems[] = $name . ' does not have the form of a ' . $field->label . ' (pattern ' . (string) $field->pattern . ').';

                continue;
            }
            $settings[$field->key] = $setting;
        }

        // The sign-in.
        $credentials = self::credentials($preset, $value, $missing, $problems);

        // The timeout of each request.
        $timeout = self::DEFAULT_TIMEOUT_SECONDS;
        $timeoutText = $value(self::TIMEOUT);
        if ($timeoutText !== null) {
            if (! is_numeric($timeoutText) || (float) $timeoutText <= 0.0 || (float) $timeoutText > self::MAX_TIMEOUT_SECONDS) {
                $problems[] = self::TIMEOUT . ' must be a number of seconds above 0 and at most ' . (int) self::MAX_TIMEOUT_SECONDS . '.';
            } else {
                $timeout = (float) $timeoutText;
            }
        }

        if ($missing !== [] || $problems !== [] || $credentials === null || $model === null) {
            return new Reading(null, $missing, $problems);
        }

        // Everything is there: the library's own checks of the address and the settings, still without sending.
        try {
            $config = new GatewayConfig(RetryPolicy::none(), $baseUrl, $settings);
        } catch (InvalidValue) {
            return new Reading(null, [], [$baseUrlVariable . ' must be an absolute http or https address with a host, without user info, query or fragment.']);
        }
        try {
            $address = GatewayFactory::resolveBaseUrl($preset, $config);
        } catch (GatewayException $refused) {
            return new Reading(null, [], ['The settings do not fit the preset: ' . ($refused->detail ?? $refused->reason->value) . '.']);
        }

        return new Reading(new Plan($preset, $model, $credentials, $config, $timeout, self::schemeAndHost($address)), [], []);
    }

    /**
     * The id as it stands in a variable name: capitals, `-` as `_`.
     */
    public static function suffix(string $presetId): string
    {
        return strtoupper(str_replace('-', '_', $presetId));
    }

    public static function fieldVariable(string $presetId, string $fieldKey): string
    {
        return 'LG_FIELD_' . self::suffix($presetId) . '_' . strtoupper($fieldKey);
    }

    /**
     * @param callable(string): ?string $value
     * @param list<string> $missing
     * @param list<string> $problems
     */
    private static function credentials(Preset $preset, callable $value, array &$missing, array &$problems): ?Credentials
    {
        $id = self::suffix($preset->id);
        $keyVariable = 'LG_KEY_' . $id;
        $noKeyVariable = 'LG_NO_KEY_' . $id;
        $kindVariable = 'LG_KEY_KIND_' . $id;
        $acceptsNone = in_array(CredentialKind::None, $preset->credentialKinds, true);
        $keyKinds = self::keyKinds($preset);

        $key = $value($keyVariable);
        $noKey = $value($noKeyVariable);

        if ($noKey !== null) {
            if (! $acceptsNone) {
                $problems[] = $noKeyVariable . ' is set, but this preset always needs a key: unset it.';

                return null;
            }
            if ($noKey !== '1') {
                $problems[] = $noKeyVariable . ' must be 1 or unset.';

                return null;
            }
            if ($key !== null) {
                $problems[] = 'Both ' . $keyVariable . ' and ' . $noKeyVariable . ' are set: unset one.';

                return null;
            }

            return new NoCredentials();
        }

        if ($key === null) {
            $missing[] = $acceptsNone ? $keyVariable . ' (or ' . $noKeyVariable . '=1 for a server without a key)' : $keyVariable;

            return null;
        }
        if ($keyKinds === []) {
            $problems[] = $keyVariable . ' is set, but this preset takes no key: unset it.';

            return null;
        }

        $kind = $keyKinds[0];
        $kindName = $value($kindVariable);
        if ($kindName !== null) {
            $chosen = CredentialKind::tryFrom($kindName);
            if ($chosen === null || ! in_array($chosen, $keyKinds, true)) {
                $problems[] = $kindVariable . ' must be one of: '
                    . implode(', ', array_map(fn(CredentialKind $one): string => $one->value, $keyKinds)) . '.';

                return null;
            }
            $kind = $chosen;
        }

        // The checks BearerKey and HeaderKey make in their constructors. A token is checked by the library only when
        // the supplier is asked, during the run, where a bad one shows as a refused sign-in: check it here, first.
        if (preg_match('/[\x00-\x1f\x7f]/', $key) === 1) {
            $problems[] = $keyVariable . ' holds a control character, a line break or a tab.';

            return null;
        }
        if (preg_match('/^[ \t]|[ \t]$/D', $key) === 1) {
            $problems[] = $keyVariable . ' starts or ends with a space or a tab.';

            return null;
        }

        try {
            return match ($kind) {
                CredentialKind::BearerKey => new BearerKey($key),
                CredentialKind::HeaderKey => new HeaderKey($key),
                CredentialKind::BearerToken => new BearerToken(new TokenFromVariable(new Secret($key))),
                CredentialKind::None => new NoCredentials(),
            };
        } catch (InvalidValue $refused) {
            // The library's own fixed sentence: it never holds the key.
            $problems[] = $keyVariable . ' cannot be used: ' . $refused->getMessage();

            return null;
        }
    }

    /**
     * The kinds of the preset that send a secret, in the preset's order: the first is the default.
     *
     * @return list<CredentialKind>
     */
    private static function keyKinds(Preset $preset): array
    {
        return array_values(array_filter(
            $preset->credentialKinds,
            fn(CredentialKind $kind): bool => $kind !== CredentialKind::None,
        ));
    }

    /**
     * The scheme and the host (with a port when one is given) of an address, for the printout: a path a customer
     * gave can hold more than the person running the check wants on the screen.
     */
    private static function schemeAndHost(#[SensitiveParameter] string $address): string
    {
        $parts = parse_url($address);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return '(address not shown)';
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
