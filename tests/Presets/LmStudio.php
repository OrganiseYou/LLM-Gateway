<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Presets;

use OrganiseYou\LlmGateway\Adapter\OpenAiCompatible\ChatCompletionsAdapter;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\Preset;

/**
 * The entry `lm-studio` of docs/design/adapters.md, section 9, row 20: the local server of LM Studio on the
 * customer's own machine. The address is suggested and the customer may replace it (another port, another machine);
 * no key is needed until the customer switches authentication on.
 *
 * The library ships no presets (decision G140). This file is the worked definition the tests prove, written so that
 * a host can copy it as it is. Every value comes from docs/providers/lm-studio.md (read on 2026-11-27) and the
 * design. A package that copies this file gives it its own namespace.
 */
final readonly class LmStudio
{
    /**
     * The options of row 20: the field `max_tokens`, and no named tool forced, which the provider does not document.
     */
    public const array OPTIONS = [
        'max_tokens_field' => 'max_tokens',
        'named_tool_choice' => 'unsupported',
    ];

    public static function preset(): Preset
    {
        return new Preset(
            id: 'lm-studio',
            label: 'LM Studio',
            description: 'LM Studio on your own machine: start its local server (the "Start server" switch in the Developer tab, or lms server start) and give its address, by default http://localhost:1234/v1; any chat model you downloaded in it works, and the first request to a model that is not loaded takes longer; no key is needed unless you switched on "Require Authentication" in the server settings, and then you give a token made there under "Manage Tokens".',
            adapter: ChatCompletionsAdapter::class,
            baseUrlRule: BaseUrlRule::CustomerMay,
            defaultBaseUrl: 'http://localhost:1234/v1',
            credentialKinds: [CredentialKind::None, CredentialKind::BearerKey],
            keyHeader: null,
            fields: [],
            dataLocation: 'On your own machine: the provider says that requests to the local server "stay local" and that "Nothing you enter into LM Studio when chatting with LLMs leaves your device."; with LM Link the model may run on another device of yours, and whether that traffic passes the provider\'s servers is not stated (condensed reading).',
            dataLocationSource: 'https://lmstudio.ai/docs/app/offline',
            sendsNoStoreOption: false,
            adapterOptions: self::OPTIONS,
            storageNote: 'Nothing to send: the chat-completions endpoint keeps no conversation; the local log (lms log stream) shows the text sent to the model and its output to anyone with access to your machine, and how long the application keeps logs is not stated; the application\'s privacy policy does not speak of training for local use.',
            storageNoteSource: 'https://lmstudio.ai/docs/developer/rest',
        );
    }
}
