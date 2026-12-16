<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Live;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use OrganiseYou\LlmGateway\Contract\Capabilities;
use OrganiseYou\LlmGateway\Contract\CheckResult;
use OrganiseYou\LlmGateway\Contract\CheckStatus;
use OrganiseYou\LlmGateway\Contract\ConnectionReport;
use OrganiseYou\LlmGateway\Contract\Gateway;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\InvalidValue;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\Contract\WrongUse;
use OrganiseYou\LlmGateway\GatewayFactory;
use OrganiseYou\LlmGateway\Preset\Preset;
use OrganiseYou\LlmGateway\Transport\Psr18Transport;
use SensitiveParameter;
use Throwable;

/**
 * The hand-run live check (task LG-25): the connection check and one tiny completion against the real provider of one
 * preset, through the PSR-18 bridge with Guzzle. Only a person runs it, with a key of their own; the test suite never
 * does (decision G347).
 */
final class LiveCheck
{
    /** The text of the tiny completion: the same fixed question as the plain probe of the connection check. */
    public const string PROMPT = 'Reply with the single word ok.';

    /** Room for a model that thinks before it answers; the same limit as the probes of the connection check. */
    public const int MAX_OUTPUT_TOKENS = 1024;

    public const int EXIT_PASSED = 0;

    public const int EXIT_FAILED = 1;

    public const int EXIT_NOT_RUN = 2;

    /**
     * @param list<string> $arguments the command line, the script's name first
     * @param array<string, string> $variables the environment, as getenv() gives it
     */
    public static function run(array $arguments, #[SensitiveParameter] array $variables, Printer $out): int
    {
        $id = $arguments[1] ?? null;
        if ($id === null || $id === '-h' || $id === '--help' || count($arguments) > 2) {
            self::usage($out);

            return self::EXIT_NOT_RUN;
        }

        $preset = PresetTable::find($id);
        if ($preset === null) {
            $out->line('Unknown preset "' . Printer::plain($id) . '".');
            self::usage($out);

            return self::EXIT_NOT_RUN;
        }

        // Read and check everything first. Nothing below this block is reached unless the reading is complete and
        // valid: no client, no transport, no gateway is built and nothing is sent before that.
        $reading = Environment::read($preset, $variables);
        if ($reading->plan === null) {
            self::refuse($preset, $reading, $out);

            return self::EXIT_NOT_RUN;
        }

        return self::check($reading->plan, $out);
    }

    /**
     * Says what is missing or wrong, by variable name only, and that nothing was sent.
     */
    private static function refuse(Preset $preset, Reading $reading, Printer $out): void
    {
        $out->line('Live check of "' . $preset->id . '" (' . $preset->label . '): not run.');
        if ($reading->missing !== []) {
            $out->line();
            $out->line('Missing in the environment:');
            foreach ($reading->missing as $name) {
                $out->line('  ' . $name);
            }
        }
        if ($reading->problems !== []) {
            $out->line();
            $out->line('Not usable:');
            foreach ($reading->problems as $problem) {
                $out->line('  ' . $problem);
            }
        }
        $out->line();
        $out->line('The variables of this preset:');
        foreach (Environment::variables($preset) as [$name, $needed, $meaning]) {
            $out->line(sprintf('  %-36s %s: %s', $name, $needed, $meaning));
        }
        $out->line();
        $out->line('Nothing was sent. See live/README.md.');
    }

    private static function check(Plan $plan, Printer $out): int
    {
        $preset = $plan->preset;
        $traceId = 'live-' . bin2hex(random_bytes(8));

        $out->line('Live check of "' . $preset->id . '" (' . $preset->label . ')');
        $out->line('  address:    ' . $plan->address);
        $out->line('  model:      ' . Printer::plain($plan->model));
        $out->line('  sign-in:    ' . $plan->credentials->kind()->value);
        $out->line('  timeout:    ' . $plan->timeoutSeconds . ' s per request, no retries');
        $out->line('  trace id:   ' . $traceId);
        $out->line();

        try {
            $gateway = self::gateway($plan);
            $capabilities = $gateway->capabilities($plan->model);
            $out->line('What the preset reports for this model, before the check:');
            $out->line('  tool calling ' . $capabilities->toolCalling->value . ', structured output '
                . $capabilities->structuredOutput->value . ', streaming ' . $capabilities->streaming->value
                . ', model list ' . $capabilities->modelListing->value);
            $out->line();

            $report = $gateway->check($plan->model, $plan->timeoutSeconds, $traceId . '-check');
            self::printReport($report, $capabilities, $out);

            $answered = self::complete($gateway, $plan, $report, $traceId . '-complete', $out);
        } catch (GatewayException $error) {
            // Before any request: the preset or its options do not fit (not_configured).
            $out->line('The check could not start:');
            $out->failure($error);

            return self::EXIT_FAILED;
        } catch (InvalidValue|WrongUse $refused) {
            // The library's own classes: their text is a fixed sentence of the library and holds no secret.
            $out->line('The check stopped: ' . $refused::class . ': ' . Printer::plain($refused->getMessage()));

            return self::EXIT_FAILED;
        } catch (Throwable $thrown) {
            // A fault in code. Only its class: the text of a foreign exception is not known to be free of secrets.
            $out->line('The check stopped on an error of class ' . $thrown::class . '.');

            return self::EXIT_FAILED;
        }

        self::notes($preset, $out);

        return $report->allPassed() && $answered ? self::EXIT_PASSED : self::EXIT_FAILED;
    }

    /**
     * The one place where a connection can start: Guzzle behind the library's PSR-18 bridge (decision G344).
     */
    private static function gateway(Plan $plan): Gateway
    {
        $client = new Client([
            'allow_redirects' => false,        // never follow a redirect; the bridge refuses a 3xx as well
            'http_errors' => false,            // a 4xx or 5xx is a response, as PSR-18 asks
            // With 'stream' => true Guzzle 8.8 uses its stream handler, which reads no connect_timeout: the
            // connect and the wait for the headers are bounded by the smaller of these two, so by the per-request
            // timeout; the silence between two body reads by read_timeout; the whole request by timeout.
            'read_timeout' => $plan->timeoutSeconds,
            'timeout' => $plan->timeoutSeconds,
            'stream' => true,                  // hand the body over while it arrives
            'cookies' => false,                // keep nothing between two requests
            'proxy' => ['no' => ['*']],        // no proxy, also none from the environment
            'verify' => true,
        ]);
        $factory = new HttpFactory();

        return GatewayFactory::create(
            $plan->preset,
            $plan->credentials,
            new Psr18Transport($client, $factory, $factory),
            $plan->config,
        );
    }

    private static function printReport(ConnectionReport $report, Capabilities $before, Printer $out): void
    {
        $out->line('The connection check (trace id ' . $report->traceId . '):');
        $out->answer('sign-in', $report->signIn, $report->signIn->status === CheckStatus::NotRun
            // Sign-in is "not run" only when the adapter refused the model before anything was sent (G251).
            ? 'not run: the model name was refused before sending; nothing was sent'
            : self::meaningOfAccess($report->signIn, 'the key, the token or the address'));
        $out->answer('model exists', $report->modelExists, self::meaningOfAccess($report->modelExists, 'the model name'));
        $out->answer('tool call', $report->toolCall, self::meaningOfCapability($report->toolCall, 'tool_calling', $before->toolCalling));
        $out->answer('structured answer', $report->structuredAnswer, self::meaningOfCapability($report->structuredAnswer, 'structured_output', $before->structuredOutput));
        $out->answer('stream', $report->stream, self::meaningOfCapability($report->stream, 'streaming', $before->streaming));
        $out->line('  all passed:        ' . ($report->allPassed() ? 'yes' : 'no'));
        $out->line();
    }

    /**
     * docs/design/connection-check.md, section 8, for sign-in and model exists.
     */
    private static function meaningOfAccess(CheckResult $result, string $what): string
    {
        return match ($result->status) {
            CheckStatus::Yes => 'nothing to do',
            CheckStatus::No => 'check ' . $what . '; a host shows this reason, status and code to the person who entered the settings',
            CheckStatus::NotRun => 'not run: an earlier answer failed',
            CheckStatus::NotSupported => 'not supported',
        };
    }

    /**
     * docs/design/connection-check.md, section 8, for the three capabilities a host may raise.
     */
    private static function meaningOfCapability(CheckResult $result, string $option, Support $before): string
    {
        return match ($result->status) {
            CheckStatus::Yes => $before === Support::Native
                ? 'works natively, as the preset reports'
                : 'works natively: a host may raise ' . $option . ' to native (the preset reports ' . $before->value . ')',
            CheckStatus::No => $result->reason === null
                ? 'keep the preset\'s ' . $option . ' (' . $before->value . '); the native route did not give the answer asked for'
                : 'keep the preset\'s ' . $option . ' (' . $before->value . '); the native request failed',
            CheckStatus::NotSupported => 'no probe: a model override or the adapter keeps ' . $option . ' below native; nothing to raise',
            CheckStatus::NotRun => 'not run: sign-in or the model failed',
        };
    }

    /**
     * The tiny completion, only after sign-in and the model passed: one more request would tell nothing new.
     */
    private static function complete(Gateway $gateway, Plan $plan, ConnectionReport $report, string $traceId, Printer $out): bool
    {
        $out->line('One tiny completion ("' . self::PROMPT . '"):');
        if ($report->signIn->status !== CheckStatus::Yes || $report->modelExists->status !== CheckStatus::Yes) {
            $out->line('  not sent: sign-in or the model did not pass.');
            $out->line();

            return false;
        }

        try {
            $answer = $gateway->complete(new Request(
                model: $plan->model,
                messages: [Message::user(self::PROMPT)],
                timeoutSeconds: $plan->timeoutSeconds,
                maxOutputTokens: self::MAX_OUTPUT_TOKENS,
                traceId: $traceId,
            ));
        } catch (GatewayException $error) {
            $out->failure($error);
            $out->line();

            return false;
        }

        $out->line('  text:          ' . ($answer->text === '' ? '(empty)' : Printer::plain($answer->text)));
        $out->line('  finish reason: ' . $answer->finishReason->value);
        $out->line('  model:         ' . Printer::plain($answer->model));
        $out->line('  tokens:        ' . ($answer->usage->inputTokens ?? '?') . ' in, ' . ($answer->usage->outputTokens ?? '?') . ' out');
        $out->line('  attempts:      ' . $answer->attempts . ', ' . $answer->latencyMs . ' ms');
        $out->line('  trace id:      ' . $answer->traceId);
        $out->line();

        return true;
    }

    private static function notes(Preset $preset, Printer $out): void
    {
        $out->line('To be seen live for this preset: docs/plan/tasks.md, task LG-27, the notes "From LG-23", "From LG-22"'
            . implode('', array_map(fn(string $note): string => ', "' . $note . '"', PresetTable::notes($preset->id))) . '.');
        $out->line('Write the outcome in docs/providers/live-results.md.');
    }

    private static function usage(Printer $out): void
    {
        $out->line('Usage: php live/check.php <preset>');
        $out->line('Sends real requests with a real key: it may cost money. See live/README.md for the variables.');
        $out->line('Presets: ' . implode(', ', PresetTable::IDS));
    }
}
