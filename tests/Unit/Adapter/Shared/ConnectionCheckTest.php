<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Adapter\Shared\Internal\ConnectionProbe;
use OrganiseYou\LlmGateway\Contract\Answer;
use OrganiseYou\LlmGateway\Contract\CheckResult;
use OrganiseYou\LlmGateway\Contract\CheckStatus;
use OrganiseYou\LlmGateway\Contract\ConnectionReport;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerToken;
use OrganiseYou\LlmGateway\Contract\Credentials\TokenSupplier;
use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\FinishReason;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\ModelInfo;
use OrganiseYou\LlmGateway\Contract\Operation;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Contract\Secret;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFailed;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFinished;
use OrganiseYou\LlmGateway\Contract\Stream\TextDelta;
use OrganiseYou\LlmGateway\Contract\StructuredIssue;
use OrganiseYou\LlmGateway\Contract\StructuredIssueKind;
use OrganiseYou\LlmGateway\Contract\StructuredResult;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\Contract\ToolCall;
use OrganiseYou\LlmGateway\Contract\ToolChoiceMode;
use OrganiseYou\LlmGateway\Contract\Usage;
use OrganiseYou\LlmGateway\GatewayConfig;
use OrganiseYou\LlmGateway\GatewayFactory;
use OrganiseYou\LlmGateway\Preset\ModelOverride;
use OrganiseYou\LlmGateway\Testing\FakeClock;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Testing\OutputForms;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletions;
use OrganiseYou\LlmGateway\Tests\Support\ConnectionCheckFixtures as Fixtures;
use OrganiseYou\LlmGateway\Tests\Support\GenerateContent;
use OrganiseYou\LlmGateway\Tests\Support\RecordingObserver;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpRequest;
use OrganiseYou\LlmGateway\Transport\HttpResponse;
use OrganiseYou\LlmGateway\Transport\TransportFailure;

// LR-27, docs/design/connection-check.md: the five answers of the connection check, on the fake transport with the
// chat-completions adapter. The numbers in the names are the rows of section 9 of the design.

const CHECK_MODEL = ChatCompletions::MODEL;

/**
 * The statuses of the five answers, in the order of the report.
 *
 * @return list<CheckStatus>
 */
function statusesOf(ConnectionReport $report): array
{
    return [$report->signIn->status, $report->modelExists->status, $report->toolCall->status, $report->structuredAnswer->status, $report->stream->status];
}

/**
 * The address of every request the transport received, without the base URL, and whether it asked for a stream.
 *
 * @return list<string>
 */
function routesOf(FakeTransport $transport): array
{
    return array_map(function (HttpRequest $request): string {
        $path = substr($request->url, strlen(ChatCompletions::BASE_URL));
        if ($request->body === '') {
            return $request->method . ' ' . $path;
        }
        /** @var array<string, mixed> $body */
        $body = json_decode($request->body, true, 512, JSON_THROW_ON_ERROR);
        $kind = match (true) {
            ($body['stream'] ?? false) === true => 'stream',
            isset($body['tools']) => 'tool',
            isset($body['response_format']) => 'structured',
            default => 'text',
        };

        return $request->method . ' ' . $path . ' ' . $kind;
    }, $transport->requests());
}

/**
 * A transport that answers every request of a check that passes, after the model list (or none).
 */
function passingTransport(bool $withList = true): FakeTransport
{
    $transport = new FakeTransport();
    if ($withList) {
        $transport->willReturn(Fixtures::modelsWithTheModel());
    }
    $transport->willReturn(Fixtures::toolCall())->willReturn(Fixtures::structuredValid());

    return Fixtures::willStream($transport);
}

describe('the answers', function (): void {
    it('1: asks the list, the tool, the structured answer and the stream, in that order, and all five are yes', function (): void {
        $transport = passingTransport();

        $report = ChatCompletions::gateway($transport)->check(CHECK_MODEL, 10.0, 'trace-check');

        expect(statusesOf($report))->toBe(array_fill(0, 5, CheckStatus::Yes))
            ->and($report->allPassed())->toBeTrue()
            ->and($report->traceId)->toBe('trace-check')
            ->and(routesOf($transport))->toBe(['GET /models', 'POST /chat/completions tool', 'POST /chat/completions structured', 'POST /chat/completions stream'])
            ->and($transport->remaining())->toBe(0);
    });

    it('2: asks the plain question when the list does not hold the model, and the answer says the model exists', function (): void {
        $transport = (new FakeTransport())->willReturn(Fixtures::modelsWithoutTheModel())->willReturn(Fixtures::textAnswer())
            ->willReturn(Fixtures::toolCall())->willReturn(Fixtures::structuredValid());
        Fixtures::willStream($transport);

        $report = ChatCompletions::gateway($transport)->check(CHECK_MODEL, 10.0);

        expect(statusesOf($report))->toBe(array_fill(0, 5, CheckStatus::Yes))
            ->and(routesOf($transport))->toBe(['GET /models', 'POST /chat/completions text', 'POST /chat/completions tool', 'POST /chat/completions structured', 'POST /chat/completions stream']);
    });

    it('3: decides sign-in and model exists by the plain question when the gateway lists no models', function (): void {
        $transport = (new FakeTransport())->willReturn(Fixtures::textAnswer())->willReturn(Fixtures::toolCall())->willReturn(Fixtures::structuredValid());
        Fixtures::willStream($transport);

        $report = ChatCompletions::gateway($transport, ['model_listing' => 'none'])->check(CHECK_MODEL, 10.0);

        expect(statusesOf($report))->toBe(array_fill(0, 5, CheckStatus::Yes))
            ->and(routesOf($transport))->toBe(['POST /chat/completions text', 'POST /chat/completions tool', 'POST /chat/completions structured', 'POST /chat/completions stream']);
    });

    it('4: answers sign-in no with the reason, the status and the code at a 401, and sends nothing more', function (bool $withList): void {
        $transport = (new FakeTransport())->willReturn(Fixtures::failed(401, 'invalid_api_key'));

        $report = ChatCompletions::gateway($transport, $withList ? [] : ['model_listing' => 'none'])->check(CHECK_MODEL, 10.0);

        expect($report->signIn->status)->toBe(CheckStatus::No)
            ->and($report->signIn->reason)->toBe(ErrorReason::CredentialsRejected)
            ->and($report->signIn->httpStatus)->toBe(401)
            ->and($report->signIn->providerCode)->toBe('invalid_api_key')
            ->and(array_slice(statusesOf($report), 1))->toBe(array_fill(0, 4, CheckStatus::NotRun))
            ->and($report->allPassed())->toBeFalse()
            ->and($transport->requests())->toHaveCount(1);
    })->with(['at the model list' => [true], 'at the plain question' => [false]]);

    it('5: answers sign-in no with the status at a 400 for a wrong key, and sends nothing more', function (): void {
        $transport = (new FakeTransport())->willReturn(Fixtures::failed(400, 'invalid_key'));

        $report = ChatCompletions::gateway($transport, ['model_listing' => 'none'])->check(CHECK_MODEL, 10.0);

        expect($report->signIn->status)->toBe(CheckStatus::No)
            ->and($report->signIn->reason)->toBe(ErrorReason::Rejected)
            ->and($report->signIn->httpStatus)->toBe(400)
            ->and($report->signIn->providerCode)->toBe('invalid_key')
            ->and(array_slice(statusesOf($report), 1))->toBe(array_fill(0, 4, CheckStatus::NotRun))
            ->and($transport->requests())->toHaveCount(1);
    });

    it('5: asks the plain question when the model list fails for another reason than the sign-in, and that decides', function (Closure $list): void {
        $transport = (new FakeTransport())->willReturn($list())->willReturn(Fixtures::textAnswer())
            ->willReturn(Fixtures::toolCall())->willReturn(Fixtures::structuredValid());
        Fixtures::willStream($transport);

        $report = ChatCompletions::gateway($transport)->check(CHECK_MODEL, 10.0);

        expect(statusesOf($report))->toBe(array_fill(0, 5, CheckStatus::Yes))
            ->and(routesOf($transport))->toBe(['GET /models', 'POST /chat/completions text', 'POST /chat/completions tool', 'POST /chat/completions structured', 'POST /chat/completions stream']);
    })->with([
        'a server without a list: 404' => [fn() => Fixtures::failed(404, 'not_found')],
        'a refusal: 400' => [fn() => Fixtures::failed(400, 'invalid_request')],
        'a server error: 500' => [fn() => Fixtures::failed(500, 'server_error')],
        'a list that cannot be read' => [fn() => new HttpResponse(200, ['Content-Type' => 'application/json'], 'not a list')],
    ]);

    it('5: answers sign-in no at the plain question after a model list that failed for another reason', function (): void {
        $transport = (new FakeTransport())->willReturn(Fixtures::failed(404, 'not_found'))->willReturn(Fixtures::failed(401, 'invalid_api_key'));

        $report = ChatCompletions::gateway($transport)->check(CHECK_MODEL, 10.0);

        expect($report->signIn->status)->toBe(CheckStatus::No)
            ->and($report->signIn->reason)->toBe(ErrorReason::CredentialsRejected)
            ->and($report->signIn->httpStatus)->toBe(401)
            ->and(array_slice(statusesOf($report), 1))->toBe(array_fill(0, 4, CheckStatus::NotRun))
            ->and($transport->requests())->toHaveCount(2);
    });

    it('6: answers sign-in no without a status when the transport fails at the first request', function (TransportFailure $failure, ErrorReason $reason): void {
        $transport = (new FakeTransport())->willFail($failure);

        $report = ChatCompletions::gateway($transport)->check(CHECK_MODEL, 10.0);

        expect($report->signIn->status)->toBe(CheckStatus::No)
            ->and($report->signIn->reason)->toBe($reason)
            ->and($report->signIn->httpStatus)->toBeNull()
            ->and($report->signIn->providerCode)->toBeNull()
            ->and(array_slice(statusesOf($report), 1))->toBe(array_fill(0, 4, CheckStatus::NotRun))
            ->and($transport->requests())->toHaveCount(1);
    })->with([
        'timed out' => [TransportFailure::TimedOut, ErrorReason::Timeout],
        'connection failed' => [TransportFailure::ConnectionFailed, ErrorReason::Unavailable],
    ]);

    it('7: answers sign-in no when the token supplier fails, and sends nothing', function (): void {
        $transport = new FakeTransport();
        $supplier = new class implements TokenSupplier {
            public function token(): Secret
            {
                throw new RuntimeException('The supplier of the test has no token.');
            }
        };

        $report = ChatCompletions::gateway($transport, credentials: new BearerToken($supplier))->check(CHECK_MODEL, 10.0);

        expect($report->signIn->status)->toBe(CheckStatus::No)
            ->and($report->signIn->reason)->toBe(ErrorReason::CredentialsRejected)
            ->and($report->signIn->httpStatus)->toBeNull()
            ->and(array_slice(statusesOf($report), 1))->toBe(array_fill(0, 4, CheckStatus::NotRun))
            ->and($transport->requests())->toBe([]);
    });

    it('8: answers model exists no when the plain question fails after a list without the model, and sends nothing more', function (): void {
        $transport = (new FakeTransport())->willReturn(Fixtures::modelsWithoutTheModel())->willReturn(Fixtures::failed(404, 'model_not_found'));

        $report = ChatCompletions::gateway($transport)->check(CHECK_MODEL, 10.0);

        expect($report->signIn->status)->toBe(CheckStatus::Yes)
            ->and($report->modelExists->status)->toBe(CheckStatus::No)
            ->and($report->modelExists->reason)->not->toBeNull()
            ->and($report->modelExists->httpStatus)->toBe(404)
            ->and($report->modelExists->providerCode)->toBe('model_not_found')
            ->and(array_slice(statusesOf($report), 2))->toBe(array_fill(0, 3, CheckStatus::NotRun))
            ->and($transport->requests())->toHaveCount(2);
    });

    it('9: answers model exists no and sign-in not run when the adapter refuses the model name before sending', function (): void {
        $transport = new FakeTransport();

        $report = GenerateContent::gateway($transport, ['model_listing' => 'none'])->check('publisher/example-generate-1', 10.0);

        expect($report->signIn->status)->toBe(CheckStatus::NotRun)
            ->and($report->modelExists->status)->toBe(CheckStatus::No)
            ->and($report->modelExists->reason)->toBe(ErrorReason::Rejected)
            ->and($report->modelExists->httpStatus)->toBeNull()
            ->and(array_slice(statusesOf($report), 2))->toBe(array_fill(0, 3, CheckStatus::NotRun))
            ->and($transport->requests())->toBe([]);
    });

    it('10: answers tool call no without a reason when the tool probe gets text, and still asks the other two', function (): void {
        $transport = (new FakeTransport())->willReturn(Fixtures::modelsWithTheModel())->willReturn(Fixtures::textAnswer())->willReturn(Fixtures::structuredValid());
        Fixtures::willStream($transport);

        $report = ChatCompletions::gateway($transport)->check(CHECK_MODEL, 10.0);

        expect($report->toolCall->status)->toBe(CheckStatus::No)
            ->and($report->toolCall->reason)->toBeNull()
            ->and($report->toolCall->providerCode)->toBeNull()
            ->and($report->toolCall->httpStatus)->toBeNull()
            ->and($report->structuredAnswer->status)->toBe(CheckStatus::Yes)
            ->and($report->stream->status)->toBe(CheckStatus::Yes)
            ->and($transport->requests())->toHaveCount(4);
    });

    it('11: answers tool call no with the reason, the status and the code at a 400, and still asks the other two', function (): void {
        $transport = (new FakeTransport())->willReturn(Fixtures::modelsWithTheModel())->willReturn(Fixtures::failed(400, 'invalid_tools'))->willReturn(Fixtures::structuredValid());
        Fixtures::willStream($transport);

        $report = ChatCompletions::gateway($transport)->check(CHECK_MODEL, 10.0);

        expect($report->toolCall->status)->toBe(CheckStatus::No)
            ->and($report->toolCall->reason)->toBe(ErrorReason::Rejected)
            ->and($report->toolCall->httpStatus)->toBe(400)
            ->and($report->toolCall->providerCode)->toBe('invalid_tools')
            ->and($report->structuredAnswer->status)->toBe(CheckStatus::Yes)
            ->and($report->stream->status)->toBe(CheckStatus::Yes)
            ->and($transport->requests())->toHaveCount(4);
    });

    it('12: names the tool where a forced call is allowed, and goes with auto where it is not', function (): void {
        $forced = passingTransport();
        ChatCompletions::gateway($forced)->check(CHECK_MODEL, 10.0);

        $free = passingTransport();
        ChatCompletions::gateway($free, ['forced_tool_call' => 'none'])->check(CHECK_MODEL, 10.0);
        $freeBody = ChatCompletions::sent($free, 1);

        expect(ChatCompletions::sent($forced, 1)['tool_choice'])->toBe(['type' => 'function', 'function' => ['name' => ConnectionProbe::TOOL_NAME]])
            ->and($freeBody)->not->toHaveKey('tool_choice')
            ->and($freeBody['tool_choice'] ?? 'auto')->not->toBe('required')
            ->and($freeBody['tools'])->toHaveCount(1);
    });

    it('13: answers tool call not supported, without a request, when a model override says the model cannot call tools', function (): void {
        $transport = (new FakeTransport())->willReturn(Fixtures::modelsWithTheModel())->willReturn(Fixtures::structuredValid());
        Fixtures::willStream($transport);

        $report = ChatCompletions::gateway($transport, overrides: [new ModelOverride(CHECK_MODEL, ['tool_calling' => 'none'])])->check(CHECK_MODEL, 10.0);

        expect($report->toolCall->status)->toBe(CheckStatus::NotSupported)
            ->and($report->toolCall->reason)->toBeNull()
            ->and($report->allPassed())->toBeTrue()
            ->and(routesOf($transport))->toBe(['GET /models', 'POST /chat/completions structured', 'POST /chat/completions stream']);
    });

    it('13: probes the tool call natively when the preset itself says none', function (): void {
        $transport = passingTransport();

        $report = ChatCompletions::gateway($transport, ['tool_calling' => 'none'])->check(CHECK_MODEL, 10.0);

        expect($report->toolCall->status)->toBe(CheckStatus::Yes)
            ->and(ChatCompletions::sent($transport, 1))->not->toHaveKey('tool_choice');
    });

    it('14: asks the native response format when the preset says emulated, and judges the answer', function (string $fixture, CheckStatus $status): void {
        $transport = (new FakeTransport())->willReturn(Fixtures::modelsWithTheModel())->willReturn(Fixtures::toolCall())->willReturn(Fixtures::$fixture());
        Fixtures::willStream($transport);

        $report = ChatCompletions::gateway($transport, ['structured_output' => 'emulated'])->check(CHECK_MODEL, 10.0);
        $body = ChatCompletions::sent($transport, 2);

        expect($body)->toHaveKey('response_format')
            ->and($body['response_format']['json_schema']['name'] ?? null)->toBe(ConnectionProbe::FORMAT_NAME)
            ->and(json_encode($body['messages'], JSON_UNESCAPED_SLASHES))->not->toContain('JSON Schema')
            ->and($report->structuredAnswer->status)->toBe($status)
            ->and($report->structuredAnswer->reason)->toBeNull();
    })->with([
        'a usable answer' => ['structuredValid', CheckStatus::Yes],
        'an answer that fails the schema' => ['structuredInvalid', CheckStatus::No],
    ]);

    it('15: asks a real stream when the preset says emulated', function (): void {
        $transport = passingTransport();

        $report = ChatCompletions::gateway($transport, ['streaming' => 'emulated'])->check(CHECK_MODEL, 10.0);

        expect($report->stream->status)->toBe(CheckStatus::Yes)
            ->and(ChatCompletions::sent($transport, 3)['stream'] ?? null)->toBeTrue();
    });

    it('15: answers stream no with the reason and the status when the stream ends in a failure', function (): void {
        $transport = (new FakeTransport())->willReturn(Fixtures::modelsWithTheModel())->willReturn(Fixtures::toolCall())->willReturn(Fixtures::structuredValid());
        Fixtures::willStreamAndFail($transport);

        $report = ChatCompletions::gateway($transport, ['streaming' => 'emulated'])->check(CHECK_MODEL, 10.0);

        expect($report->stream->status)->toBe(CheckStatus::No)
            ->and($report->stream->reason)->toBe(ErrorReason::ProviderError)
            ->and($report->stream->httpStatus)->toBe(200)
            ->and($report->stream->providerCode)->toBe('server_overloaded')
            ->and($report->allPassed())->toBeFalse();
    });

    it('22: throws not_configured, before any request, when an option of the preset is outside its list', function (): void {
        $transport = new FakeTransport();

        $error = null;
        try {
            ChatCompletions::gateway($transport, ['streaming' => 'sometimes'])->check(CHECK_MODEL, 10.0, 'trace-nc');
        } catch (GatewayException $thrown) {
            $error = $thrown;
        }

        expect($error?->reason)->toBe(ErrorReason::NotConfigured)
            ->and($error?->traceId)->toBe('trace-nc')
            ->and($transport->requests())->toBe([]);
    });
});

describe('what the check sends', function (): void {
    it('16: leaves the preset as it was, and two checks in a row send the same bytes', function (): void {
        $preset = ChatCompletions::preset(['structured_output' => 'emulated', 'streaming' => 'emulated', 'tool_calling' => 'none']);
        $options = $preset->adapterOptions;
        $first = passingTransport();
        $second = passingTransport();
        $config = new GatewayConfig(retry: RetryPolicy::none(), clock: new FakeClock());

        GatewayFactory::create($preset, new BearerKey('key-of-the-test'), $first, $config)->check(CHECK_MODEL, 10.0, 'trace-same');
        GatewayFactory::create($preset, new BearerKey('key-of-the-test'), $second, $config)->check(CHECK_MODEL, 10.0, 'trace-same');

        $bytes = fn(FakeTransport $transport): array => array_map(fn(HttpRequest $request): array => [$request->method, $request->url, $request->headers, $request->body], $transport->requests());

        expect($preset->adapterOptions)->toBe($options)
            ->and($bytes($first))->toBe($bytes($second))
            ->and($first->requests())->toHaveCount(4);
    });

    it('16: gives the same report and sends the same bytes when one gateway is checked twice, and keeps nothing', function (): void {
        $transport = (new FakeTransport())->willReturn(Fixtures::modelsWithTheModel())->willReturn(Fixtures::toolCall())->willReturn(Fixtures::structuredValid());
        Fixtures::willStream($transport);
        $transport->willReturn(Fixtures::modelsWithTheModel())->willReturn(Fixtures::toolCall())->willReturn(Fixtures::structuredValid());
        Fixtures::willStream($transport);
        $gateway = ChatCompletions::gateway($transport, ['structured_output' => 'emulated', 'streaming' => 'emulated']);
        $before = $gateway->capabilities(CHECK_MODEL);

        $first = $gateway->check(CHECK_MODEL, 10.0, 'trace-twice');
        $second = $gateway->check(CHECK_MODEL, 10.0, 'trace-twice');

        $bytes = array_map(fn(HttpRequest $request): array => [$request->method, $request->url, $request->headers, $request->body], $transport->requests());

        expect($second)->toEqual($first)
            ->and(statusesOf($first))->toBe(array_fill(0, 5, CheckStatus::Yes))
            ->and($bytes)->toHaveCount(8)
            ->and(array_slice($bytes, 4))->toBe(array_slice($bytes, 0, 4))
            ->and($gateway->capabilities(CHECK_MODEL))->toEqual($before)
            ->and($before->structuredOutput)->toBe(Support::Emulated)
            ->and($before->streaming)->toBe(Support::Emulated);
    });

    it('16: probes on the gateway as built when the adapter refuses the raised options, and answers instead of throwing', function (): void {
        $transport = (new FakeTransport())
            ->willReturn(Talk::answered('ok'))
            ->willReturn(Talk::answered('', ['calls' => [['ref' => 'call_check01', 'tool' => ConnectionProbe::TOOL_NAME, 'input' => '{"word":"ok"}']], 'end' => 'calls']))
            ->willStream(200, [], Talk::event('say', ['piece' => 'ok']), Talk::event('end', ['end' => 'done']));
        $gateway = Talk::gateway($transport, options: ['lists_models' => false, 'structured_output' => 'emulated', 'refuses_native_structured' => true]);

        $report = $gateway->check('model-a', 10.0);

        expect(fn() => $gateway->capabilities('model-a'))->not->toThrow(GatewayException::class)
            ->and(statusesOf($report))->toBe([CheckStatus::Yes, CheckStatus::Yes, CheckStatus::Yes, CheckStatus::NotSupported, CheckStatus::Yes])
            ->and($transport->requests())->toHaveCount(3)
            ->and($transport->remaining())->toBe(0);
    });

    it('17: adds a setting that travels as a header to every request', function (): void {
        $transport = (new FakeTransport())->willReturn(Fixtures::modelsWithoutTheModel())->willReturn(Fixtures::textAnswer())
            ->willReturn(Fixtures::toolCall())->willReturn(Fixtures::structuredValid());
        Fixtures::willStream($transport);

        ChatCompletions::gateway($transport, settings: ['project' => 'project-7'])->check(CHECK_MODEL, 10.0);

        expect($transport->requests())->toHaveCount(5);
        foreach ($transport->requests() as $request) {
            expect($request->headers['X-Example-Project'] ?? null)->toBe('project-7');
        }
    });

    it('18: sends no text but the fixed texts of the check and the model', function (): void {
        $transport = (new FakeTransport())->willReturn(Fixtures::modelsWithoutTheModel())->willReturn(Fixtures::textAnswer())
            ->willReturn(Fixtures::toolCall())->willReturn(Fixtures::structuredValid());
        Fixtures::willStream($transport);

        ChatCompletions::gateway($transport)->check(CHECK_MODEL, 10.0);

        $fixed = [
            CHECK_MODEL, ConnectionProbe::TEXT_PROMPT, ConnectionProbe::TOOL_NAME, ConnectionProbe::TOOL_DESCRIPTION,
            ConnectionProbe::TOOL_PROMPT, ConnectionProbe::FORMAT_NAME, ConnectionProbe::FORMAT_PROMPT,
            // The words of the format and of the two schemas.
            'user', 'function', 'json_schema', 'object', 'string', 'word', 'status',
        ];
        $schemas = [json_decode(ConnectionProbe::TOOL_SCHEMA, true), json_decode(ConnectionProbe::FORMAT_SCHEMA, true)];
        $texts = [];
        foreach (array_slice($transport->requests(), 1) as $request) {
            $body = json_decode($request->body, true, 512, JSON_THROW_ON_ERROR);
            array_walk_recursive($body, function (mixed $value) use (&$texts): void {
                if (is_string($value)) {
                    $texts[] = $value;
                }
            });
            expect($body['max_completion_tokens'] ?? $body['max_tokens'] ?? null)->toBe(ConnectionProbe::MAX_OUTPUT_TOKENS)
                ->and($body)->not->toHaveKey('temperature')
                ->and($body['messages'])->toHaveCount(1);
            if (isset($body['tools'])) {
                expect($body['tools'][0]['function']['parameters'])->toBe($schemas[0]);
            }
            if (isset($body['response_format'])) {
                expect($body['response_format']['json_schema']['schema'])->toBe($schemas[1]);
            }
        }

        expect(array_values(array_diff(array_unique($texts), $fixed)))->toBe([]);
    });
});

describe('the reports', function (): void {
    it('19: reports every attempt as the operation check with the trace id of the report', function (?string $given): void {
        $observer = new RecordingObserver();
        $transport = (new FakeTransport())->willReturn(Fixtures::modelsWithoutTheModel())->willReturn(Fixtures::textAnswer())
            ->willReturn(Fixtures::toolCall())->willReturn(Fixtures::structuredValid());
        Fixtures::willStream($transport);

        $report = ChatCompletions::gateway($transport, observer: $observer)->check(CHECK_MODEL, 10.0, $given);

        expect($observer->started)->toHaveCount(5)
            ->and($observer->finished)->toHaveCount(5)
            ->and(array_unique(array_map(fn($attempt): Operation => $attempt->operation, [...$observer->started, ...$observer->finished]), SORT_REGULAR))->toBe([Operation::Check])
            ->and(array_unique(array_map(fn($attempt): string => $attempt->traceId, [...$observer->started, ...$observer->finished])))->toBe([$report->traceId]);
        if ($given !== null) {
            expect($report->traceId)->toBe($given);
        } else {
            expect($report->traceId)->toMatch('/^[0-9a-f]{32}$/D');
        }
    })->with(['a given trace id' => ['trace-given'], 'none given' => [null]]);

    it('20: tries a request of the check again under the retry policy of the configuration', function (): void {
        $observer = new RecordingObserver();
        $transport = (new FakeTransport())->willReturn(Fixtures::modelsWithTheModel())->willReturn(Fixtures::failed(503, 'overloaded'))
            ->willReturn(Fixtures::toolCall())->willReturn(Fixtures::structuredValid());
        Fixtures::willStream($transport);

        $report = ChatCompletions::gateway($transport, retry: new RetryPolicy([0.0], 0.0), observer: $observer)->check(CHECK_MODEL, 10.0);

        expect($report->toolCall->status)->toBe(CheckStatus::Yes)
            ->and(routesOf($transport))->toBe(['GET /models', 'POST /chat/completions tool', 'POST /chat/completions tool', 'POST /chat/completions structured', 'POST /chat/completions stream'])
            ->and(array_map(fn($attempt): int => $attempt->attempt, $observer->finished))->toBe([1, 1, 2, 1, 1])
            ->and($observer->finished[1]->willRetry)->toBeTrue();
    });

    it('21: shows the key nowhere, also when the provider repeats it as its code', function (): void {
        $observer = new RecordingObserver();
        $transport = (new FakeTransport())->willReturn(Fixtures::modelsWithTheModel())->willReturn(Fixtures::failed(400, LEAK_MARKER))
            ->willReturn(Fixtures::failed(401, LEAK_MARKER));
        Fixtures::willStream($transport);
        $gateway = ChatCompletions::gateway($transport, credentials: new BearerKey(LEAK_MARKER), observer: $observer);

        $report = $gateway->check(CHECK_MODEL, 10.0);

        expect($report->toolCall->status)->toBe(CheckStatus::No)
            ->and($report->toolCall->providerCode)->toBeNull()
            ->and($report->structuredAnswer->providerCode)->toBeNull()
            ->and($transport->requests()[1]->secretHeaders)->not->toBe([])
            ->and(OutputForms::holding(OutputForms::ofValue($report), 'MARKER'))->toBe([]);
        // What the provider wrote goes to the observer as it came (contract 12); the requests of the check do not
        // show the key.
        foreach ($observer->started as $attempt) {
            expect(OutputForms::holding(OutputForms::ofValue($attempt), 'MARKER'))->toBe([]);
        }
        foreach ($observer->finished as $attempt) {
            expect(OutputForms::holding(OutputForms::ofValue($attempt->request) + ['as an array' => print_r($attempt->request->toArray(), true)], 'MARKER'))->toBe([]);
        }
    });
});

describe('ConnectionProbe', function (): void {
    it('24: finds the model by its id or an alias, exactly as written', function (): void {
        $probe = new ConnectionProbe();
        $models = [new ModelInfo('example-a'), new ModelInfo('example-b-2026', aliases: ['example-b'])];

        expect($probe->isListed($models, 'example-a'))->toBeTrue()
            ->and($probe->isListed($models, 'example-b'))->toBeTrue()
            ->and($probe->isListed($models, 'example-b-2026'))->toBeTrue()
            ->and($probe->isListed($models, 'Example-A'))->toBeFalse()
            ->and($probe->isListed($models, 'example'))->toBeFalse()
            ->and($probe->isListed([], 'example-a'))->toBeFalse();
    });

    it('24: builds its requests from its constants alone', function (): void {
        $probe = new ConnectionProbe();

        $text = $probe->textRequest('example-a', 7.0, 'trace-p');
        $forced = $probe->toolRequest('example-a', 7.0, 'trace-p', true);
        $free = $probe->toolRequest('example-a', 7.0, 'trace-p', false);
        $structured = $probe->structuredRequest('example-a', 7.0, 'trace-p');

        expect($text->messages[0]->text())->toBe(ConnectionProbe::TEXT_PROMPT)
            ->and($text->messages)->toHaveCount(1)
            ->and($text->tools)->toBe([])
            ->and($text->responseFormat)->toBeNull()
            ->and($text->temperature)->toBeNull()
            ->and($text->maxOutputTokens)->toBe(1024)
            ->and($text->timeoutSeconds)->toBe(7.0)
            ->and($text->traceId)->toBe('trace-p')
            ->and($forced->toolChoice->mode)->toBe(ToolChoiceMode::Tool)
            ->and($forced->toolChoice->toolName)->toBe(ConnectionProbe::TOOL_NAME)
            ->and($free->toolChoice->mode)->toBe(ToolChoiceMode::Auto)
            ->and($free->tools[0]->name)->toBe(ConnectionProbe::TOOL_NAME)
            ->and($free->tools[0]->description)->toBe(ConnectionProbe::TOOL_DESCRIPTION)
            ->and($free->messages[0]->text())->toBe(ConnectionProbe::TOOL_PROMPT)
            ->and($structured->responseFormat?->name)->toBe(ConnectionProbe::FORMAT_NAME)
            ->and($structured->responseFormat?->description)->toBe('')
            ->and($structured->messages[0]->text())->toBe(ConnectionProbe::FORMAT_PROMPT);
    });

    it('24: judges a tool call by its name and its readable arguments', function (array $calls, FinishReason $finish, CheckStatus $status): void {
        $answer = new Answer($calls === [] ? 'ok' : '', null, array_values($calls), $finish, 'example-a', new Usage(null, null), 0, 1, 'trace-p');

        $result = (new ConnectionProbe())->judgeTool($answer);

        expect($result->status)->toBe($status)
            ->and($result->reason)->toBeNull();
    })->with([
        'the tool, readable' => [[ToolCall::decoded('c1', ConnectionProbe::TOOL_NAME, ['word' => 'ok'], '{"word":"ok"}')], FinishReason::ToolCalls, CheckStatus::Yes],
        'the tool, other arguments' => [[ToolCall::decoded('c1', ConnectionProbe::TOOL_NAME, ['other' => 1], '{"other":1}')], FinishReason::ToolCalls, CheckStatus::Yes],
        'text only' => [[], FinishReason::Stop, CheckStatus::No],
        'another name' => [[ToolCall::decoded('c1', 'other_tool', ['word' => 'ok'], '{"word":"ok"}')], FinishReason::ToolCalls, CheckStatus::No],
        'unreadable arguments' => [[ToolCall::unreadable('c1', ConnectionProbe::TOOL_NAME, 'not JSON', '{"word":')], FinishReason::ToolCalls, CheckStatus::No],
        'cut off' => [[ToolCall::unreadable('c1', ConnectionProbe::TOOL_NAME, 'cut off', '{"wo')], FinishReason::Length, CheckStatus::No],
    ]);

    it('24: judges a structured answer by whether it is usable', function (?StructuredResult $structured, CheckStatus $status): void {
        $answer = new Answer('{"status":"ok"}', $structured, [], FinishReason::Stop, 'example-a', new Usage(null, null), 0, 1, 'trace-p');

        expect((new ConnectionProbe())->judgeStructured($answer)->status)->toBe($status);
    })->with([
        'usable' => [new StructuredResult(['status' => 'ok'], []), CheckStatus::Yes],
        'not usable' => [new StructuredResult(null, [new StructuredIssue(StructuredIssueKind::SchemaMismatch, 'missing', '/status')]), CheckStatus::No],
        'none' => [null, CheckStatus::No],
    ]);

    it('24: judges a stream by its last event and the text before it', function (array $events, CheckStatus $status, ?ErrorReason $reason): void {
        $result = (new ConnectionProbe())->judgeStream($events);

        expect($result->status)->toBe($status)
            ->and($result->reason)->toBe($reason);
    })->with(function (): array {
        $answer = new Answer('ok', null, [], FinishReason::Stop, 'example-a', new Usage(null, null), 0, 1, 'trace-p');
        $failure = new GatewayException(ErrorReason::Unavailable, 'trace-p', 503, 'overloaded', null, 1);

        return [
            'text, then finished' => [[new TextDelta('ok'), new StreamFinished($answer)], CheckStatus::Yes, null],
            'finished without text' => [[new StreamFinished($answer)], CheckStatus::No, null],
            'failed' => [[new TextDelta('o'), new StreamFailed($failure, 'o', [])], CheckStatus::No, ErrorReason::Unavailable],
            'no last event' => [[new TextDelta('ok')], CheckStatus::No, null],
        ];
    });

    it('24: copies the reason, the code and the status of a failure, and nothing else', function (): void {
        $result = (new ConnectionProbe())->failed(new GatewayException(ErrorReason::RateLimited, 'trace-p', 429, 'Slow_Down', 30, 3, 'a sentence of the library'));

        expect($result)->toEqual(new CheckResult(CheckStatus::No, ErrorReason::RateLimited, 'slow_down', 429));
    });
});
