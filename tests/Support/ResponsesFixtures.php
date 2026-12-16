<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Support;

use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\ToolDefinition;
use OrganiseYou\LlmGateway\Testing\AdapterFixtures;
use OrganiseYou\LlmGateway\Testing\ContractFixture;
use OrganiseYou\LlmGateway\Testing\NotApplicable;
use OrganiseYou\LlmGateway\Transport\HttpResponse;
use RuntimeException;

/**
 * The hand-written responses of the Responses format, for the shared test set. There are two sets, each in its own
 * folder under tests/fixtures/openai-responses; its README says what each set shows (decision G183).
 */
final readonly class ResponsesFixtures implements AdapterFixtures
{
    /** Calls whose arguments arrive in pieces, a stream without `[DONE]`, the flat `error` event. */
    public const string PIECES = 'pieces';

    /** Calls that arrive whole in their item, `data: [DONE]` after the last event, the nested `error` event. */
    public const string WHOLE_CALLS = 'whole-calls';

    /**
     * @param string $set one of the two constants
     */
    public function __construct(private string $set = self::PIECES)
    {
        if (! in_array($set, [self::PIECES, self::WHOLE_CALLS], true)) {
            throw new RuntimeException('There is no such set of fixtures.');
        }
    }

    public function answer(ContractFixture $fixture): HttpResponse
    {
        return new HttpResponse(200, ['Content-Type' => 'application/json'], $this->read($this->name($fixture) . '.json'));
    }

    public function stream(ContractFixture $fixture): array
    {
        return self::chunks($this->read($this->name($fixture) . '.sse'));
    }

    public function failed(int $status, string $echo): HttpResponse
    {
        return new HttpResponse($status, ['Content-Type' => 'application/json'], $this->filled('failed.json', $echo));
    }

    public function retryForbidden(HttpResponse $failed): NotApplicable
    {
        return new NotApplicable('no provider file of this format documents a header or a field that says a failed request must not be tried again');
    }

    public function errorInBody(string $echo): HttpResponse
    {
        return new HttpResponse(200, ['Content-Type' => 'application/json'], $this->filled('error_in_body.json', $echo));
    }

    public function errorInStream(string $echo): array
    {
        return [$this->filled('error_in_stream.sse', $echo)];
    }

    public function requestTheFormatCannotCarry(Request $request): Request
    {
        // Letters only, and one more than the 64 the format allows.
        $tools = $request->tools;
        $tools[] = new ToolDefinition(str_repeat('n', 65), 'A tool with a name that is too long.', $tools[0]->parameters);

        return $request->withTools($tools);
    }

    /**
     * The file of a case without its ending: every case exists in both sets.
     */
    private function name(ContractFixture $fixture): string
    {
        return match ($fixture) {
            ContractFixture::PlainAnswer => 'plain_answer',
            ContractFixture::ToolCall, ContractFixture::ToolCallBesideResponseFormat => 'tool_call',
            ContractFixture::ParallelToolCalls => 'parallel_tool_calls',
            ContractFixture::GarbledToolCall => 'garbled_tool_call',
            ContractFixture::StructuredValid => 'structured_valid',
            ContractFixture::StructuredInvalid => 'structured_invalid',
            ContractFixture::CutOff => 'cut_off',
            ContractFixture::EmptyAnswer => 'empty_answer',
            ContractFixture::ToolCallWithOpaqueData => 'tool_call_with_opaque_data',
            ContractFixture::Refused => 'refused',
            ContractFixture::Withheld => 'withheld',
        };
    }

    /**
     * The chunks a server would send: a chunk ends after every delta and after every finished item, so the first
     * piece of text is in the first chunk that holds text.
     *
     * @return list<string>
     */
    private static function chunks(string $events): array
    {
        $parts = preg_split('/(?<=\n\n)/', $events, -1, PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            throw new RuntimeException('The events of a fixture could not be cut.');
        }

        $chunks = [];
        $chunk = '';
        foreach ($parts as $event) {
            $chunk .= $event;
            if (preg_match('/^event: response\.(?:[a-z_]+\.delta|output_item\.done)\n/', $event) === 1) {
                $chunks[] = $chunk;
                $chunk = '';
            }
        }
        if ($chunk !== '') {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    private function filled(string $file, string $echo): string
    {
        // A text inside JSON: written as JSON writes a string, without its quotes.
        $written = substr((string) json_encode($echo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1);

        return str_replace('{{echo}}', $written, $this->read($file));
    }

    private function read(string $file): string
    {
        $content = file_get_contents(dirname(__DIR__) . '/fixtures/openai-responses/' . $this->set . '/' . $file);
        if ($content === false) {
            throw new RuntimeException('The fixture ' . $file . ' could not be read.');
        }

        return $content;
    }
}
