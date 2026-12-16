<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Support;

use DirectoryIterator;
use OrganiseYou\LlmGateway\Contract\Capabilities;
use OrganiseYou\LlmGateway\Contract\Credentials\Credentials;
use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\Gateway;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\GatewayConfig;
use OrganiseYou\LlmGateway\GatewayFactory;
use OrganiseYou\LlmGateway\Preset\Preset;
use OrganiseYou\LlmGateway\Testing\AdapterFixtures;
use OrganiseYou\LlmGateway\Testing\ContractFixture;
use OrganiseYou\LlmGateway\Testing\FakeClock;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Transport\AttemptObserver;
use OrganiseYou\LlmGateway\Transport\HttpResponse;
use OrganiseYou\LlmGateway\Transport\NullAttemptObserver;
use ReflectionClass;
use RuntimeException;
use SensitiveParameter;

/**
 * What the tests of the preset definitions under tests/Presets share: a gateway built from a definition on the fake
 * transport, the fixtures of its adapter as the answers, and the capabilities as a list of fields.
 */
final class PresetProof
{
    /**
     * @param array<string, string> $settings
     */
    public static function gateway(
        Preset $preset,
        FakeTransport $transport,
        #[SensitiveParameter]
        Credentials $credentials,
        array $settings = [],
        ?RetryPolicy $retry = null,
        ?AttemptObserver $observer = null,
        #[SensitiveParameter]
        ?string $baseUrl = null,
    ): Gateway {
        return GatewayFactory::create(
            $preset,
            $credentials,
            $transport,
            new GatewayConfig($retry ?? RetryPolicy::none(), $baseUrl, $settings, $observer ?? new NullAttemptObserver(), new FakeClock()),
        );
    }

    /**
     * The whole answer of the adapter's own fixture for this case.
     */
    public static function fixture(AdapterFixtures $fixtures, ContractFixture $case): HttpResponse
    {
        $response = $fixtures->answer($case);
        if (! $response instanceof HttpResponse) {
            throw new RuntimeException('The fixtures have no whole answer for ' . $case->value . '.');
        }

        return $response;
    }

    /**
     * Every field of the capabilities by its name, so that two of them are compared field by field and a failure
     * names the field.
     *
     * @return array<string, mixed>
     */
    public static function fields(Capabilities $capabilities): array
    {
        $fields = [];
        foreach ((new ReflectionClass($capabilities))->getProperties() as $property) {
            $fields[$property->getName()] = $property->getValue($capabilities);
        }

        return $fields;
    }

    /**
     * The address of every request the transport received.
     *
     * @return list<string>
     */
    public static function urls(FakeTransport $transport): array
    {
        $urls = [];
        foreach ($transport->requests() as $request) {
            $urls[] = $request->url;
        }

        return $urls;
    }

    /**
     * What each of a number of calls of the same request ended in: "answer", or the reason it failed with.
     *
     * @return list<string>
     */
    public static function outcomes(Gateway $gateway, Request $request, int $calls): array
    {
        $outcomes = [];
        for ($call = 0; $call < $calls; $call++) {
            try {
                $gateway->complete($request);
                $outcomes[] = 'answer';
            } catch (GatewayException $failure) {
                $outcomes[] = $failure->reason->value;
            }
        }

        return $outcomes;
    }

    /**
     * The reason a gateway cannot be built from the preset with these credentials and this base URL, or null when it
     * can. Nothing is sent either way.
     */
    public static function refusal(
        Preset $preset,
        #[SensitiveParameter]
        Credentials $credentials,
        ?string $baseUrl = null,
    ): ?ErrorReason {
        $transport = new FakeTransport();
        try {
            self::gateway($preset, $transport, $credentials, baseUrl: $baseUrl);
            $reason = null;
        } catch (GatewayException $refusal) {
            $reason = $refusal->reason;
        }
        if ($transport->requests() !== []) {
            throw new RuntimeException('Building a gateway sent a request.');
        }

        return $reason;
    }

    /**
     * The host of an address, in small letters.
     */
    public static function host(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    /**
     * The provider file under docs/providers, as text.
     */
    public static function providerFile(string $name): string
    {
        $text = file_get_contents(dirname(__DIR__, 2) . '/docs/providers/' . $name . '.md');
        if ($text === false) {
            throw new RuntimeException('The provider file ' . $name . ' could not be read.');
        }

        return $text;
    }

    /**
     * The id of every definition under tests/Presets, sorted: each file there holds one class of its name with a
     * static preset().
     *
     * @return list<string>
     */
    public static function definedIds(): array
    {
        $ids = [];
        foreach (new DirectoryIterator(dirname(__DIR__) . '/Presets') as $entry) {
            if (! $entry->isFile() || $entry->getExtension() !== 'php') {
                continue;
            }
            $class = 'OrganiseYou\\LlmGateway\\Tests\\Presets\\' . $entry->getBasename('.php');
            $preset = is_callable([$class, 'preset']) ? $class::preset() : null;
            if (! $preset instanceof Preset) {
                throw new RuntimeException('The definition ' . $entry->getFilename() . ' has no preset().');
            }
            $ids[] = $preset->id;
        }
        sort($ids);

        return $ids;
    }
}
