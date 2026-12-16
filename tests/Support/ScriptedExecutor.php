<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Support;

use OrganiseYou\LlmGateway\Contract\ToolCall;
use OrganiseYou\LlmGateway\Loop\ToolExecutor;
use OrganiseYou\LlmGateway\Loop\ToolResult;
use Throwable;

/**
 * An executor for the tests of the tool loop: it keeps every call it got and answers by the tool's name, with a
 * result or with what it throws. A name it does not know gets a success that says which call it was.
 */
final class ScriptedExecutor implements ToolExecutor
{
    /** @var list<ToolCall> */
    public array $calls = [];

    /**
     * @param array<string, ToolResult|Throwable> $byName
     */
    public function __construct(private readonly array $byName = []) {}

    public function execute(ToolCall $call): ToolResult
    {
        $this->calls[] = $call;

        $answer = $this->byName[$call->name] ?? ToolResult::success('result of ' . $call->id);
        if ($answer instanceof Throwable) {
            throw $answer;
        }

        return $answer;
    }
}
