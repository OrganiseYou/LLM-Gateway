<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Support;

use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Transport\HttpResponse;
use RuntimeException;

/**
 * The hand-written responses of tests/fixtures/connection-check, in the chat-completions format, for the tests of the
 * connection check. Its README says what each file shows.
 */
final class ConnectionCheckFixtures
{
    public static function modelsWithTheModel(): HttpResponse
    {
        return self::ok('models_with_the_model.json');
    }

    public static function modelsWithoutTheModel(): HttpResponse
    {
        return self::ok('models_without_the_model.json');
    }

    public static function textAnswer(): HttpResponse
    {
        return self::ok('text_answer.json');
    }

    public static function toolCall(): HttpResponse
    {
        return self::ok('tool_call.json');
    }

    public static function structuredValid(): HttpResponse
    {
        return self::ok('structured_valid.json');
    }

    public static function structuredInvalid(): HttpResponse
    {
        return self::ok('structured_invalid.json');
    }

    /**
     * The error body of a failed request with this provider code.
     */
    public static function failed(int $status, string $code = 'invalid_request'): HttpResponse
    {
        $written = substr((string) json_encode($code, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1);

        return new HttpResponse($status, ['Content-Type' => 'application/json'], str_replace('{{code}}', $written, self::read('failed.json')));
    }

    /**
     * Scripts the stream of the answer "ok".
     */
    public static function willStream(FakeTransport $transport): FakeTransport
    {
        return $transport->willStream(200, ['Content-Type' => 'text/event-stream'], ...self::chunks('stream.sse'));
    }

    /**
     * Scripts a stream that breaks off with an error inside it after its first piece of text.
     */
    public static function willStreamAndFail(FakeTransport $transport): FakeTransport
    {
        return $transport->willStream(200, ['Content-Type' => 'text/event-stream'], ...self::chunks('stream_failed.sse'));
    }

    private static function ok(string $file): HttpResponse
    {
        return new HttpResponse(200, ['Content-Type' => 'application/json'], self::read($file));
    }

    /**
     * One event per chunk: an event ends with a blank line.
     *
     * @return list<string>
     */
    private static function chunks(string $file): array
    {
        $chunks = preg_split('/(?<=\n\n)/', self::read($file), -1, PREG_SPLIT_NO_EMPTY);
        if ($chunks === false) {
            throw new RuntimeException('The fixture ' . $file . ' could not be split.');
        }

        return $chunks;
    }

    private static function read(string $file): string
    {
        $content = file_get_contents(dirname(__DIR__) . '/fixtures/connection-check/' . $file);
        if ($content === false) {
            throw new RuntimeException('The fixture ' . $file . ' could not be read.');
        }

        return $content;
    }
}
