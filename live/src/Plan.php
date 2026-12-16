<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Live;

use OrganiseYou\LlmGateway\Contract\Credentials\Credentials;
use OrganiseYou\LlmGateway\GatewayConfig;
use OrganiseYou\LlmGateway\Preset\Preset;
use SensitiveParameter;

/**
 * Everything one run needs, read from the environment and checked. Only a complete and valid reading becomes a plan;
 * the gateway and its transport are built from a plan and from nothing else.
 */
final readonly class Plan
{
    /**
     * @param string $address the scheme and host of the base URL, for the printout; never the path
     */
    public function __construct(
        public Preset $preset,
        public string $model,
        #[SensitiveParameter]
        public Credentials $credentials,
        public GatewayConfig $config,
        public float $timeoutSeconds,
        public string $address,
    ) {}
}
