<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Adapter\OpenAiResponses\ResponsesAdapter;
use OrganiseYou\LlmGateway\Contract\Answer;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerToken;
use OrganiseYou\LlmGateway\Contract\Credentials\HeaderKey;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFailed;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFinished;
use OrganiseYou\LlmGateway\GatewayConfig;
use OrganiseYou\LlmGateway\Testing\AttemptRecorder;
use OrganiseYou\LlmGateway\Testing\FakeClock;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Support\Responses;
use OrganiseYou\LlmGateway\Tests\Support\SourceCode;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;
use OrganiseYou\LlmGateway\Transport\TransportFailure;

// LR-26 for the Responses adapter: the key or the token a gateway signs in with appears in no exception, no event and
// no other output, whatever a server repeats of it. In every scenario below the marker is the credential (a key as a
// bearer, a key in a header, or the token a supplier of the host gave), and the server repeats it wherever its format
// has room: in the headers, in a comment line and an event name of a stream, in the fields the adapter reads past, in
// a reasoning item, a message phase and an item id of the kept output list, in a tool call's id, name and
// arguments, in the model list, in the error event of a stream and in the words and the code of an error.

/**
 * Runs one call in which the marker is the credential and the server repeats it, and gives a word that says what
 * left the call with every output form of it, and of the requests in the reports of the attempts.
 *
 * The scenario is named, not handed in: a response among the arguments of this function would put the marker in
 * the trace of whatever is thrown below it, and that would be a leak of the test, not of the library.
 *
 * @param string $signIn `key`: a key as a bearer; `header`: a key in a header; `token`: a token from a supplier
 * @return array{string, array<string, string>}
 */
function responsesLeakOf(string $scenario, string $signIn): array
{
    $headers = [
        'Set-Cookie' => 'session=' . LEAK_MARKER, 'X-Echo' => LEAK_MARKER, 'retry-after' => '120', 'apim-request-id' => LEAK_MARKER,
        'Authorization' => 'Bearer ' . LEAK_MARKER, 'Location' => 'https://other.example.test/?key=' . LEAK_MARKER, 'x-request-id' => LEAK_MARKER,
    ];
    // Every place of a response object the adapter reads past.
    $echo = [
        'id' => LEAK_MARKER,
        'instructions' => LEAK_MARKER,
        'metadata' => [LEAK_MARKER => LEAK_MARKER],
        'safety_identifier' => LEAK_MARKER,
        'prompt_cache_key' => LEAK_MARKER,
        'reasoning' => ['effort' => 'medium', 'summary' => LEAK_MARKER],
        'content_filters' => [['blocked' => false, 'source_type' => 'completion', 'content_filter_results' => ['error' => ['code' => 1, 'message' => LEAK_MARKER]]]],
        'usage' => [...Responses::USAGE, 'cost_in_usd_ticks' => 1, 'server_side_tool_usage_details' => [LEAK_MARKER => 1], 'input_tokens_details' => ['cached_tokens' => 0, LEAK_MARKER => 1]],
        'echo' => ['authorization' => 'Bearer ' . LEAK_MARKER, 'url' => 'https://llm.example.test/v1/responses?key=' . LEAK_MARKER],
    ];
    $answer = fn(array $output, string $status = 'completed', array $more = []): string => Responses::json(Responses::body(array_values($output), $status, [...$echo, ...$more]));
    $good = new HttpResponse(200, $headers, $answer([Responses::message()]));
    $fault = Responses::json(['error' => ['message' => 'Incorrect API key provided: ' . LEAK_MARKER, 'type' => 'invalid_request_error', 'param' => LEAK_MARKER, 'code' => 'invalid_api_key', 'inner_error' => ['code' => LEAK_MARKER]]]);
    $plan = 'The key of this caller is ' . LEAK_MARKER . ', the path is C:\\keys/' . LEAK_MARKER . '.';
    // The credential as a server could write it in JSON text: every character as an escape with its number.
    $escaped = '';
    foreach (str_split(LEAK_MARKER) as $character) {
        $escaped .= "\x5cu" . sprintf('%04x', ord($character));
    }
    $comment = ': ' . LEAK_MARKER . "\n\n";
    $piece = fn(string $piece, int $index = 0): string => Responses::event('response.output_text.delta', ['output_index' => $index, 'item_id' => LEAK_MARKER, 'delta' => $piece, 'obfuscation' => LEAK_MARKER]);
    $streamOf = fn(array $output, string $status = 'completed', array $more = []): array => Responses::streamOf(array_values($output), $status, true, [...$echo, ...$more]);
    $stream = [$comment, ...array_slice($streamOf([Responses::message()]), 0, 3), 'event: ' . LEAK_MARKER . "\ndata: {\"key\":\"" . LEAK_MARKER . "\"}\n\n", ...array_slice($streamOf([Responses::message()]), 3)];
    $withTools = new Request(Responses::MODEL, [Message::user('Where to?')], 30.0, [Responses::lookup()]);

    $clock = new FakeClock();
    $transport = new FakeTransport($clock);
    $recorder = new AttemptRecorder();
    $tokens = Talk::tokens();
    $tokens->next = LEAK_MARKER;
    $credentials = match ($signIn) {
        'token' => new BearerToken($tokens),
        'header' => new HeaderKey(LEAK_MARKER),
        default => new BearerKey(LEAK_MARKER),
    };
    $options = match ($scenario) {
        'a stream of a server that does not stream' => ['streaming' => 'emulated'],
        'an option whose value is the key' => ['tool_strict' => LEAK_MARKER],
        'an option whose name is the key' => [LEAK_MARKER => 'x'],
        'a temperature the model does not take' => ['temperature' => 'not_accepted'],
        default => [],
    };
    $gateway = Responses::gateway($transport, $options, new RetryPolicy([1.0], 60.0), $clock, $credentials, $recorder, Responses::HEADER_SETTINGS);
    $request = Responses::request();

    $left = null;
    $kind = null;
    $forms = [];
    try {
        switch ($scenario) {
            case 'an answer':
                $transport->willReturn($good);
                $left = $gateway->complete($request);
                break;
            case 'an answer after a retry':
                $transport->willReturn(new HttpResponse(503, ['X-Echo' => LEAK_MARKER, 'retry-after' => '1'], $fault))->willReturn($good);
                $left = $gateway->complete($request);
                break;
            case 'an answer with a tool call':
                $transport->willReturn(new HttpResponse(200, $headers, $answer([Responses::call()])));
                $left = $gateway->complete($withTools);
                break;
            case 'an answer with reasoning that holds no key':
                $transport->willReturn(new HttpResponse(200, $headers, $answer([Responses::reasoning('gAAAA-plain'), Responses::call()])));
                $left = $gateway->complete($withTools);
                break;
            case 'an answer whose reasoning repeats the key':
                $transport->willReturn(new HttpResponse(200, $headers, $answer([Responses::reasoning($plan), Responses::call()])));
                $left = $gateway->complete($withTools);
                break;
            case 'an answer whose reasoning repeats the key in another case':
                $transport->willReturn(new HttpResponse(200, $headers, $answer([Responses::reasoning('x-' . strtolower(LEAK_MARKER) . '-y'), Responses::call()])));
                $left = $gateway->complete($withTools);
                break;
            case 'an answer whose reasoning repeats the key, written with escapes':
                $transport->willReturn(new HttpResponse(200, [], str_replace('written-with-escapes', $escaped, Responses::json(Responses::body([Responses::reasoning('The key is written-with-escapes.'), Responses::call()])))));
                $left = $gateway->complete($withTools);
                break;
            case 'an answer whose summary repeats the key':
                $transport->willReturn(new HttpResponse(200, $headers, $answer([[...Responses::reasoning(), 'summary' => [['type' => 'summary_text', 'text' => $plan]]], Responses::call()])));
                $left = $gateway->complete($withTools);
                break;
            case 'an answer whose message phase repeats the key':
                $transport->willReturn(new HttpResponse(200, $headers, $answer([Responses::message('Hello.', 'msg_1', ['phase' => LEAK_MARKER])])));
                $left = $gateway->complete($request);
                break;
            case 'an answer whose item id repeats the key':
                $transport->willReturn(new HttpResponse(200, $headers, $answer([Responses::reasoning('gAAAA', LEAK_MARKER), Responses::call()])));
                $left = $gateway->complete($withTools);
                break;
            case 'an answer whose item of an unknown kind repeats the key':
                $transport->willReturn(new HttpResponse(200, $headers, $answer([['type' => 'web_search_call', 'id' => LEAK_MARKER, 'action' => ['query' => LEAK_MARKER]], Responses::call()])));
                $left = $gateway->complete($withTools);
                break;
            case 'an answer whose annotation repeats the key':
                $transport->willReturn(new HttpResponse(200, $headers, $answer([Responses::message('Hello.', 'msg_1', ['phase' => 'final_answer', 'content' => [['type' => 'output_text', 'text' => 'Hello.', 'annotations' => [['type' => 'url_citation', 'url' => 'https://example.test/' . LEAK_MARKER]]]]])])));
                $left = $gateway->complete($request);
                break;
            case 'an answer whose model repeats the key':
                $transport->willReturn(new HttpResponse(200, $headers, $answer([Responses::message()], 'completed', ['model' => 'model-' . LEAK_MARKER])));
                $left = $gateway->complete($request);
                break;
            case 'a stream':
                $transport->willStream(200, $headers, ...$stream);
                $left = Talk::events($gateway->stream($request));
                break;
            case 'a stream with reasoning that holds no key':
                $transport->willStream(200, $headers, $comment, ...$streamOf([Responses::reasoning('gAAAA-plain'), Responses::call()]));
                $left = Talk::events($gateway->stream($withTools));
                break;
            case 'a stream whose reasoning repeats the key':
                $transport->willStream(200, $headers, $comment, ...$streamOf([Responses::reasoning($plan), Responses::call()]));
                $left = Talk::events($gateway->stream($withTools));
                break;
            case 'a stream whose reasoning repeats the key, written with escapes':
                $transport->willStream(200, [], ...array_map(fn(string $chunk): string => str_replace('written-with-escapes', $escaped, $chunk), Responses::streamOf([Responses::reasoning('The key is written-with-escapes.'), Responses::call()])));
                $left = Talk::events($gateway->stream($withTools));
                break;
            case 'a stream of a server that does not stream':
                $transport->willReturn($good);
                $left = Talk::events($gateway->stream($request));
                break;
            case 'a stream that breaks':
                $transport->willStream(200, $headers, ...$stream)->willBreakStreamAfter(6, TransportFailure::ConnectionFailed);
                $left = Talk::events($gateway->stream($request));
                break;
            case 'a stream without its last event':
                $transport->willStream(200, $headers, ...[...array_slice($stream, 0, 6), "data: [DONE]\n\n"]);
                $left = Talk::events($gateway->stream($request));
                break;
            case 'a stream that is refused':
                $transport->willStream(401, $headers, $fault);
                $left = Talk::events($gateway->stream($request));
                break;
            case 'a stream with a flat error event that repeats the key':
                $transport->willStream(200, $headers, $comment, $piece('Hel'), Responses::event('error', ['code' => LEAK_MARKER, 'message' => 'Failed for ' . LEAK_MARKER, 'param' => LEAK_MARKER]));
                $left = Talk::events($gateway->stream($request));
                break;
            case 'a stream with a nested error event that repeats the key':
                $transport->willStream(200, $headers, $piece('Hel'), Responses::event('error', ['error' => ['type' => 'too_many_requests', 'code' => LEAK_MARKER, 'message' => LEAK_MARKER, 'headers' => ['x' => LEAK_MARKER]]]));
                $left = Talk::events($gateway->stream($request));
                break;
            case 'a stream whose failed event repeats the key':
                $transport->willStream(200, $headers, $piece('Hel'), Responses::event('response.failed', ['response' => Responses::body([], 'failed', ['error' => ['code' => LEAK_MARKER, 'message' => LEAK_MARKER]])]));
                $left = Talk::events($gateway->stream($request));
                break;
            case 'a stream with the error body as an event':
                $transport->willStream(200, $headers, 'data: ' . $fault . "\n\n");
                $left = Talk::events($gateway->stream($request));
                break;
            case 'a stream of lines that are no JSON':
                $transport->willStream(200, $headers, 'data: ' . LEAK_MARKER . "\n\n", 'event: ' . LEAK_MARKER . "\ndata: {\"delta\":\"" . LEAK_MARKER . "\"}\n\n", "event: response.output_text.delta\ndata: [\"" . LEAK_MARKER . "\"]\n\n");
                $left = Talk::events($gateway->stream($request));
                break;
            case 'a failed response under a 200, in words that repeat the key':
                $transport->willReturn(new HttpResponse(200, $headers, $answer([], 'failed', ['error' => ['code' => LEAK_MARKER, 'message' => 'Failed for ' . LEAK_MARKER]])));
                $left = $gateway->complete($request);
                break;
            case 'an incomplete answer whose reason is the key':
                $transport->willReturn(new HttpResponse(200, $headers, $answer([], 'incomplete', ['incomplete_details' => ['reason' => LEAK_MARKER]])));
                $left = $gateway->complete($request);
                break;
            case 'an answer whose status is the key':
                $transport->willReturn(new HttpResponse(200, $headers, $answer([Responses::message()], LEAK_MARKER)));
                $left = $gateway->complete($request);
                break;
            case 'a tool call whose id repeats the key':
                $transport->willReturn(Responses::answered([Responses::call('{}', LEAK_MARKER)]));
                $left = $gateway->complete($withTools);
                break;
            case 'a tool call whose name repeats the key':
                $transport->willReturn(Responses::answered([Responses::call('{}', 'call_1', LEAK_MARKER)]));
                $left = $gateway->complete($withTools);
                break;
            case 'a tool call whose arguments repeat the key':
                $transport->willReturn(Responses::answered([Responses::call('{"headers":{"authorization":"Bearer ' . LEAK_MARKER . '"}}')]));
                $left = $gateway->complete($withTools);
                break;
            case 'a tool call whose arguments repeat the key, written with escapes':
                $transport->willReturn(new HttpResponse(200, [], str_replace('written-with-escapes', str_replace("\x5c", "\x5c\x5c", $escaped), Responses::json(Responses::body([Responses::call('{"token":"written-with-escapes"}')])))));
                $left = $gateway->complete($withTools);
                break;
            case 'a tool call whose arguments that cannot be read repeat the key':
                $transport->willReturn(Responses::answered([Responses::call('{"token": "' . LEAK_MARKER)]));
                $left = $gateway->complete($withTools);
                break;
            case 'a tool call whose id repeats the key, in a stream':
                $transport->willStream(200, $headers, ...Responses::streamOf([Responses::call('{}', strtolower(LEAK_MARKER))]));
                $left = Talk::events($gateway->stream($withTools));
                break;
            case 'a tool call whose name repeats the key, in a stream':
                $transport->willStream(200, $headers, ...Responses::streamOf([Responses::call('{}', 'call_1', LEAK_MARKER)], argumentsInPieces: false));
                $left = Talk::events($gateway->stream($withTools));
                break;
            case 'a tool call whose arguments repeat the key in pieces, in a stream':
                $transport->willStream(200, $headers, ...Responses::streamOf([Responses::call('{"token":"' . LEAK_MARKER . '"}')]));
                $left = Talk::events($gateway->stream($withTools));
                break;
            case 'a model list whose entries repeat the key':
                $transport->willReturn(new HttpResponse(200, $headers, Responses::json(['object' => 'list', 'data' => [
                    ['id' => LEAK_MARKER],
                    ['id' => 'example-' . strtolower(LEAK_MARKER)],
                    ['id' => 'example-reasoner-1', 'aliases' => [LEAK_MARKER]],
                    ['id' => 'example-reasoner-2'],
                ]])));
                $left = $gateway->models(10.0);
                break;
            case 'the model list':
                $transport->willReturn(new HttpResponse(200, $headers, Responses::json(['object' => 'list', 'data' => [[
                    'id' => 'example-reasoner-1', 'object' => 'model', 'owned_by' => LEAK_MARKER, 'created' => 1, LEAK_MARKER => true,
                ]], 'first_id' => LEAK_MARKER])));
                $left = $gateway->models(10.0);
                break;
            case 'a model list that is refused':
                $transport->willReturn(new HttpResponse(403, $headers, $fault));
                $left = $gateway->models(10.0);
                break;
            case 'a model list that is no list':
                $transport->willReturn(new HttpResponse(200, $headers, Responses::json(['message' => LEAK_MARKER, 'data' => LEAK_MARKER])));
                $left = $gateway->models(10.0);
                break;
            case 'a model list that is an error under a 200':
                $transport->willReturn(new HttpResponse(200, $headers, $fault));
                $left = $gateway->models(10.0);
                break;
            case 'a sign-in that is refused':
                $transport->willReturn(new HttpResponse(401, $headers, $fault));
                $left = $gateway->complete($request);
                break;
            case 'no credit, in words that repeat the key':
                $transport->willReturn(new HttpResponse(429, $headers, Responses::json(['error' => ['message' => 'The account of ' . LEAK_MARKER . ' has no credit.', 'type' => 'insufficient_quota', 'code' => LEAK_MARKER]])));
                $left = $gateway->complete($request);
                break;
            case 'a refusal for a policy, in words that repeat the key':
                $transport->willReturn(new HttpResponse(403, $headers, Responses::json(['error' => ['message' => LEAK_MARKER, 'code' => 'misalignment_policy_violation']])));
                $left = $gateway->complete($request);
                break;
            case 'a rate limit with a wait that is too long':
                $transport->willReturn(new HttpResponse(429, $headers, Responses::json(['code' => 'slow_down', 'message' => LEAK_MARKER])));
                $left = $gateway->complete($request);
                break;
            case 'a server error after the retries':
                $transport->willReturn(new HttpResponse(500, ['X-Echo' => LEAK_MARKER], $fault))->willReturn(new HttpResponse(503, ['X-Echo' => LEAK_MARKER, 'retry-after-ms' => '10'], '<html>' . LEAK_MARKER . '</html>'));
                $left = $gateway->complete($request);
                break;
            case 'a request that is refused':
                $transport->willReturn(new HttpResponse(400, $headers, $fault));
                $left = $gateway->complete($request);
                break;
            case 'a redirect':
                $transport->willReturn(new HttpResponse(307, $headers, $fault));
                $left = $gateway->complete($request);
                break;
            case 'a lost connection':
                $transport->willFail(TransportFailure::ConnectionFailed)->willFail(TransportFailure::ConnectionFailed);
                $left = $gateway->complete($request);
                break;
            case 'an error inside a 200':
                $transport->willReturn(new HttpResponse(200, $headers, $fault));
                $left = $gateway->complete($request);
                break;
            case 'a body that cannot be decoded':
                $transport->willReturn(new HttpResponse(200, $headers, 'not JSON: ' . LEAK_MARKER));
                $left = $gateway->complete($request);
                break;
            case 'an answer that holds nothing but the key where no text is read':
                $transport->willReturn(new HttpResponse(200, $headers, $answer([['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => ['a' => LEAK_MARKER]], [LEAK_MARKER => LEAK_MARKER], ['type' => 'input_text', 'text' => LEAK_MARKER]]], ['type' => 'message', 'role' => 'user', 'content' => [['type' => 'output_text', 'text' => LEAK_MARKER]]]])));
                $left = $gateway->complete($request);
                break;
            case 'an option whose value is the key':
            case 'an option whose name is the key':
                $left = $gateway->complete($request);
                break;
            case 'a temperature the model does not take':
                $left = $gateway->complete(new Request(Responses::MODEL, [Message::user(LEAK_MARKER)], 30.0, temperature: 0.5));
                break;
            case 'a maximum below the least the preset takes':
                $left = Responses::gateway($transport, ['max_output_tokens_minimum' => 16], credentials: $credentials)->complete(new Request(Responses::MODEL, [Message::user(LEAK_MARKER)], 30.0, maxOutputTokens: 3));
                break;
            case 'a token supplier that fails':
                $tokens->fails = 'exception';
                $left = $gateway->complete($request);
                break;
            default:
                throw new LogicException('No such scenario.');
        }
    } catch (GatewayException $error) {
        $kind = $error->reason->value . ($error->providerCode === null ? '' : ' with a code');
        $forms = exceptionForms($error);
    } catch (Throwable $other) {
        $kind = $other::class;
        $forms = exceptionForms($other);
    }

    if (is_array($left)) {
        $last = $left[count($left) - 1] ?? null;
        $kind = match (true) {
            $last instanceof StreamFailed => 'failed: ' . $last->error->reason->value . ($last->error->providerCode === null ? '' : ' with a code'),
            $last instanceof StreamFinished => 'finished' . ($last->answer->opaque === null ? '' : ' with an opaque part'),
            default => 'models: ' . count($left),
        };
        $forms = valueForms($left);
        foreach ($left as $index => $item) {
            foreach (valueForms($item) as $form => $output) {
                $forms[$index . ' ' . $form] = $output;
            }
            if ($item instanceof StreamFailed) {
                foreach (exceptionForms($item->error) as $form => $output) {
                    $forms['error ' . $form] = $output;
                }
            }
        }
    } elseif ($left instanceof Answer) {
        $kind = 'answer' . ($left->opaque === null ? '' : ' with an opaque part');
        $forms = valueForms($left);
    }

    // What the observer of the host was told of every request: the form for logs, and every other form. The
    // address is among them: the credential never stands in it.
    foreach ([...$recorder->started(), ...$recorder->finished()] as $at => $report) {
        $forms['report ' . $at . ', toArray'] = (string) json_encode($report->request->toArray(), JSON_PARTIAL_OUTPUT_ON_ERROR);
        $forms['report ' . $at . ', the address'] = $report->request->url;
        $forms['report ' . $at . ', the body'] = $report->request->body;
        foreach (valueForms($report->request) as $form => $output) {
            $forms['report ' . $at . ', ' . $form] = $output;
        }
    }

    return [(string) $kind, $forms];
}

describe('what leaves complete(), stream() and models() of the Responses adapter', function (): void {
    it('holds the credential in no exception, no event and no other output form, for a key as a bearer or in a header and for a token from a supplier', function (string $scenario, string $whatLeft, ?string $withAToken = null): void {
        foreach (['key', 'header', 'token'] as $signIn) {
            foreach ([false, true] as $ignoreArgs) {
                withExceptionIgnoreArgs($ignoreArgs, function () use ($scenario, $whatLeft, $withAToken, $signIn): void {
                    [$left, $forms] = responsesLeakOf($scenario, $signIn);

                    expect($left)->toBe($signIn === 'token' ? ($withAToken ?? $whatLeft) : $whatLeft, $signIn);
                    expectNoMarker($forms);
                });
            }
        }
    })->with([
        ['an answer', 'answer'],
        ['an answer after a retry', 'answer'],
        ['an answer with a tool call', 'answer with an opaque part'],
        ['an answer with reasoning that holds no key', 'answer with an opaque part'],
        // The kept list held the credential: the part that would carry it to wherever the conversation is stored is
        // dropped, and the answer is kept.
        ['an answer whose reasoning repeats the key', 'answer'],
        ['an answer whose reasoning repeats the key in another case', 'answer'],
        ['an answer whose reasoning repeats the key, written with escapes', 'answer'],
        ['an answer whose summary repeats the key', 'answer'],
        ['an answer whose message phase repeats the key', 'answer'],
        ['an answer whose item id repeats the key', 'answer'],
        // A list the adapter does not keep: nothing of it travels on.
        ['an answer whose item of an unknown kind repeats the key', 'answer'],
        ['an answer whose annotation repeats the key', 'answer'],
        ['an answer whose model repeats the key', 'answer'],
        ['a stream', 'finished'],
        ['a stream with reasoning that holds no key', 'finished with an opaque part'],
        ['a stream whose reasoning repeats the key', 'finished'],
        ['a stream whose reasoning repeats the key, written with escapes', 'finished'],
        ['a stream of a server that does not stream', 'finished'],
        ['a stream that breaks', 'failed: unavailable'],
        ['a stream without its last event', 'failed: provider_error'],
        ['a stream that is refused', 'failed: credentials_rejected with a code'],
        ['a stream with a flat error event that repeats the key', 'failed: provider_error'],
        ['a stream with a nested error event that repeats the key', 'failed: rate_limited'],
        ['a stream whose failed event repeats the key', 'failed: provider_error'],
        ['a stream with the error body as an event', 'failed: provider_error'],
        ['a stream of lines that are no JSON', 'failed: provider_error'],
        ['a failed response under a 200, in words that repeat the key', 'provider_error'],
        ['an incomplete answer whose reason is the key', 'provider_error'],
        ['an answer whose status is the key', 'answer'],
        // A tool call cannot be handed on in part: the answer fails.
        ['a tool call whose id repeats the key', 'provider_error'],
        ['a tool call whose name repeats the key', 'provider_error'],
        ['a tool call whose arguments repeat the key', 'provider_error'],
        ['a tool call whose arguments repeat the key, written with escapes', 'provider_error'],
        ['a tool call whose arguments that cannot be read repeat the key', 'provider_error'],
        ['a tool call whose id repeats the key, in a stream', 'failed: provider_error'],
        ['a tool call whose name repeats the key, in a stream', 'failed: provider_error'],
        ['a tool call whose arguments repeat the key in pieces, in a stream', 'failed: provider_error'],
        ['a model list whose entries repeat the key', 'models: 1'],
        ['the model list', 'models: 1'],
        ['a model list that is refused', 'credentials_rejected with a code'],
        ['a model list that is no list', 'provider_error'],
        ['a model list that is an error under a 200', 'provider_error with a code'],
        ['a sign-in that is refused', 'credentials_rejected with a code'],
        ['no credit, in words that repeat the key', 'rejected'],
        ['a refusal for a policy, in words that repeat the key', 'rejected with a code'],
        ['a rate limit with a wait that is too long', 'rate_limited with a code'],
        ['a server error after the retries', 'unavailable'],
        ['a request that is refused', 'rejected with a code'],
        ['a redirect', 'unavailable with a code'],
        ['a lost connection', 'unavailable'],
        ['an error inside a 200', 'provider_error with a code'],
        ['a body that cannot be decoded', 'provider_error'],
        ['an answer that holds nothing but the key where no text is read', 'provider_error'],
        ['an option whose value is the key', 'not_configured'],
        ['an option whose name is the key', 'not_configured'],
        ['a temperature the model does not take', 'not_supported'],
        ['a maximum below the least the preset takes', 'rejected'],
        // With a key there is no supplier to fail: the call is sent and finds no response scripted.
        ['a token supplier that fails', OrganiseYou\LlmGateway\Contract\WrongUse::class, 'credentials_rejected'],
    ]);

    it('drops the opaque part of an answer that repeats the token of the attempt', function (): void {
        $transport = (new FakeTransport())->willReturn(Responses::answered([Responses::reasoning('plan-token-1-end'), Responses::call()]));

        $answer = Responses::gateway($transport, credentials: new BearerToken(Talk::tokens()))->complete(Responses::request()->withTools([Responses::lookup()]));

        expect($answer->opaque)->toBeNull()
            ->and($answer->toolCalls)->toHaveCount(1);
    });

    it('shows no key in a dump of the gateway itself, apart from what the transport of the host holds', function (): void {
        $gateway = new ResponsesAdapter(Responses::preset(), new GatewayConfig(RetryPolicy::none(), clock: new FakeClock()), new BearerKey(LEAK_MARKER), new FakeTransport());

        expectNoMarker(valueForms($gateway));
    });

    it('never puts a name of the format or of its providers into an error, whatever failed', function (callable $call): void {
        $transport = new FakeTransport();
        $error = Talk::errorOf(fn() => $call($transport));

        // What a caller reads of an error: its reason, its code, its detail, its message and its JSON form.
        $read = implode("\n", [$error->reason->value, (string) $error->providerCode, (string) $error->detail, $error->getMessage(), (string) json_encode($error)]);

        expect(preg_match('/open.?ai|azure|grok|x\.ai|gpt|\bresponses\b/i', $read))->toBe(0);
    })->with([
        'a request that is refused' => [fn(FakeTransport $transport) => Responses::gateway($transport->willReturn(Responses::failed(422)))->complete(Responses::request())],
        'no credit' => [fn(FakeTransport $transport) => Responses::gateway($transport->willReturn(Responses::failed(429, Responses::error(null, 'insufficient_quota'))))->complete(Responses::request())],
        'a failed answer' => [fn(FakeTransport $transport) => Responses::gateway($transport->willReturn(Responses::answered([], 'failed')))->complete(Responses::request())],
        'a cancelled answer' => [fn(FakeTransport $transport) => Responses::gateway($transport->willReturn(Responses::answered([], 'cancelled')))->complete(Responses::request())],
        'an answer that is not finished' => [fn(FakeTransport $transport) => Responses::gateway($transport->willReturn(Responses::answered([], 'queued')))->complete(Responses::request())],
        'an error event in a stream' => [function (FakeTransport $transport): void {
            throw Talk::failedIn(Talk::events(Responses::gateway($transport->willStream(200, [], Responses::event('error', ['code' => 'server_error'])))->stream(Responses::request())))->error;
        }],
        'a stream that holds nothing' => [function (FakeTransport $transport): void {
            throw Talk::failedIn(Talk::events(Responses::gateway($transport->willStream(200, [], ": nothing\n\n"))->stream(Responses::request())))->error;
        }],
        'a call that names no tool' => [fn(FakeTransport $transport) => Responses::gateway($transport->willReturn(Responses::answered([Responses::call('{}', 'call_1', null)])))->complete(Responses::request())],
        'an option with a value outside its list' => [fn(FakeTransport $transport) => Responses::gateway($transport, ['tool_strict' => 'soon'])->complete(Responses::request())],
        'an option with a name the adapter does not know' => [fn(FakeTransport $transport) => Responses::gateway($transport, ['other' => 1])->capabilities(Responses::MODEL)],
        'a forced tool call that is emulated' => [fn(FakeTransport $transport) => Responses::gateway($transport, ['forced_tool_call' => 'emulated'])->capabilities(Responses::MODEL)],
        'a maximum below the least' => [fn(FakeTransport $transport) => Responses::gateway($transport, ['max_output_tokens_minimum' => 16])->complete(new Request(Responses::MODEL, [Message::user('Hi.')], 30.0, maxOutputTokens: 1))],
        'a tool name too long' => [fn(FakeTransport $transport) => Responses::gateway($transport)->complete(Responses::request()->withTools([Responses::lookup(str_repeat('n', 65))]))],
        'a body without an answer' => [fn(FakeTransport $transport) => Responses::gateway($transport->willReturn(new HttpResponse(200, [], '[]')))->complete(Responses::request())],
        'a model list that is no list' => [fn(FakeTransport $transport) => Responses::gateway($transport->willReturn(new HttpResponse(200, [], '{"object":"list"}')))->models(10.0)],
        'a model list that cannot be asked for' => [fn(FakeTransport $transport) => Responses::gateway($transport, ['model_listing' => 'none'])->models(10.0)],
    ]);
});

describe('the parameters of the Responses adapter that carry a response, a request or a message', function (): void {
    it('are marked as sensitive in every method of the adapter and its helpers, so that an error thrown below them keeps none of them in its printed trace', function (): void {
        // By type: what carries a request or a response. By name: what holds text of one.
        $carriers = ['HttpRequest', 'HttpResponse', 'Request', 'Message', 'Answer', 'ToolCall', 'iterable', 'mixed'];
        $names = ['body', 'json', 'list', 'text', 'piece', 'pieces', 'holder', 'message', 'delta', 'content', 'calls', 'toolCalls', 'members', 'arguments', 'raw', 'written', 'word', 'given', 'taken', 'id', 'model', 'sealed', 'instructions', 'entry', 'item', 'items', 'kept', 'response', 'event', 'output', 'value'];
        $unmarked = [];
        $classes = 0;
        foreach (SourceCode::classesOfTheLibrary(dirname(__DIR__, 4) . '/src') as $path => $class) {
            // An enum has only the methods PHP gives every enum: none of them carries a response.
            if (! str_starts_with((string) $path, 'Adapter/OpenAiResponses/') || enum_exists($class)) {
                continue;
            }
            $classes++;
            foreach ((new ReflectionClass($class))->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                foreach ($method->getParameters() as $parameter) {
                    $type = $parameter->getType();
                    $typeName = $type instanceof ReflectionNamedType ? ltrim((string) strrchr('\\' . $type->getName(), '\\'), '\\') : '';
                    $carries = in_array($typeName, $carriers, true) || in_array($parameter->getName(), $names, true);
                    // The model of capabilities() is checked by the base before the adapter sees it, and is no text of a response.
                    if ($carries && $method->getName() !== 'modelCapabilities' && $method->getName() !== 'options' && $parameter->getAttributes(SensitiveParameter::class) === []) {
                        $unmarked[] = $class . '::' . $method->getName() . '($' . $parameter->getName() . ')';
                    }
                }
            }
        }

        expect($classes)->toBe(5)
            ->and($unmarked)->toBe([]);
    });
});
