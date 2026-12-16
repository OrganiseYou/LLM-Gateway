<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Loop;

use OrganiseYou\LlmGateway\Contract\ToolCall;

/**
 * The caller's tools: the one way through which a tool runs. The library never runs a tool itself.
 *
 * The loop calls it only for a call whose name is one of the request's tools and whose arguments could be read, so
 * the arguments of the call are never null here. It does not check them against the tool's schema: the executor
 * does. Calls come one after another, in the order of the answer.
 *
 * An exception it throws is caught: the model gets the fixed text ToolLoop::TOOL_FAILED, and the exception's
 * message, class and trace are copied nowhere. To let the model read a reason, return ToolResult::error() instead.
 * An \Error is not caught.
 */
interface ToolExecutor
{
    public function execute(ToolCall $call): ToolResult;
}
