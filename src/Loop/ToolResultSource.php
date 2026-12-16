<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Loop;

/**
 * Where the result of a tool call came from.
 */
enum ToolResultSource: string
{
    /** The executor returned it, a success or an error. */
    case Executor = 'executor';

    /** The executor threw; the model gets a fixed text. */
    case ExecutorFailed = 'executor_failed';

    /** The model called a tool that is not in the request; the executor was not called. */
    case UnknownTool = 'unknown_tool';

    /** The arguments of the call could not be read; the executor was not called. */
    case UnreadableArguments = 'unreadable_arguments';

    /** The call was not run: a limit was reached, or the answer was the final one. */
    case NotRun = 'not_run';
}
