<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Adapter\OpenAiResponses;

/**
 * What is written in a `strict` flag of the Responses format: the values of the options `tool_strict` and
 * `json_schema_strict` (`docs/design/adapters.md`, 4.4.1).
 *
 * @internal
 */
enum StrictFlag: string
{
    /** `true` when the schema already fits the documented subset, otherwise `false`. */
    case WhenFits = 'when_fits';

    /** Always `false`. */
    case AlwaysFalse = 'false';

    /** Not written. */
    case Omit = 'omit';
}
