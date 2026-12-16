<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Loop;

/**
 * Why a round of the tool loop calls the model.
 */
enum RoundKind: string
{
    /** A round with the caller's tools. */
    case Tools = 'tools';

    /** The extra round that asks for the final structured answer. */
    case StructuredAnswer = 'structured_answer';
}
