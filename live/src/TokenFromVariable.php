<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Live;

use OrganiseYou\LlmGateway\Contract\Credentials\TokenSupplier;
use OrganiseYou\LlmGateway\Contract\Secret;
use SensitiveParameter;

/**
 * The token supplier of the live check: one short-lived token the person put in the environment before the run. It is
 * not renewed; a token that runs out during the run fails as a refused sign-in.
 */
final readonly class TokenFromVariable implements TokenSupplier
{
    public function __construct(#[SensitiveParameter] private Secret $token) {}

    public function token(): Secret
    {
        return $this->token;
    }
}
