<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Loop;

/**
 * How a run of the tool loop ended. None of these is thrown.
 *
 * A `match` over this enum needs an arm for every case or a default arm: a later version may add a case.
 */
enum LoopStatus: string
{
    /** An answer without tool calls; with a response format, its structured result is usable. */
    case Answered = 'answered';

    /** A response format was given and the final structured result is not usable: its reasons are in it. */
    case StructuredUnusable = 'structured_unusable';

    /** Another round was needed and the maximum of rounds was used. */
    case RoundLimit = 'round_limit';

    /** An answer asked for a tool call beyond the maximum of tool calls. */
    case ToolCallLimit = 'tool_call_limit';

    /** The model declined to answer. */
    case Refused = 'refused';

    /** The provider withheld the output. */
    case ContentFiltered = 'content_filtered';

    /** The gateway failed, or the schema of the response format could not be used. The error is in the result. */
    case Failed = 'failed';
}
