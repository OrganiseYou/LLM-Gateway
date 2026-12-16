<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Presets;

use OrganiseYou\LlmGateway\Adapter\OpenAiCompatible\ChatCompletionsAdapter;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\Preset;

/**
 * The entry `pleias` of docs/design/adapters.md, section 9, row 12: Pleias, which offers no hosted chat API (decision
 * G9, design section 7). The customer runs one of its open models behind its own OpenAI-compatible server and gives
 * that server's address; the key is optional, since such a server may have none.
 *
 * The library ships no presets (decision G140). This file is the worked definition the tests prove, written so that
 * a host can copy it as it is. Every value comes from docs/providers/pleias.md (read on 2026-11-27) and the design.
 * A package that copies this file gives it its own namespace.
 */
final readonly class Pleias
{
    /**
     * The options of row 12: the field `max_tokens`, no tool calling (no model card documents it and the chat
     * template has no tools part), structured output and streaming emulated, a stream that is not asked for its
     * usage, and the thinking trace each answer begins with cut from the text. The chat template opens that trace in
     * the prompt, so the text may begin inside it; `strip` cuts it up to its closing mark (decision G220).
     */
    public const array OPTIONS = [
        'max_tokens_field' => 'max_tokens',
        'tool_calling' => 'none',
        'structured_output' => 'emulated',
        'streaming' => 'emulated',
        'stream_usage' => 'unasked',
        'inline_reasoning' => 'strip',
    ];

    public static function preset(): Preset
    {
        return new Preset(
            id: 'pleias',
            label: 'Pleias',
            description: 'You need one of Pleias\'s open models running behind your own OpenAI-compatible server, for example vLLM or llama.cpp, at an address you give and with the key you set on that server, if it asks for one, because Pleias offers no hosted chat API; suggested models are PleIAs/Baguettotron, PleIAs/baguettotron-600m, PleIAs/Baguettotron-MoE, PleIAs/Monad (one turn only) and PleIAs/Pleias-SLM-RAG, which are trained without a system message, call no tools and have small windows (2,048 tokens for prompt, reasoning and answer on the 600M and MoE models), while the Pleias-RAG models have no chat template and do not work here.',
            adapter: ChatCompletionsAdapter::class,
            baseUrlRule: BaseUrlRule::CustomerMust,
            defaultBaseUrl: null,
            credentialKinds: [CredentialKind::None, CredentialKind::BearerKey],
            keyHeader: null,
            fields: [],
            dataLocation: 'On your own machines, because you run the model: Pleias says its stack "Can run entirely on your own infrastructure - on-premise or on-device", and no page names a Pleias data centre for inference.',
            dataLocationSource: 'https://pleias.ai/about',
            sendsNoStoreOption: false,
            adapterOptions: self::OPTIONS,
            storageNote: 'No request option against storing, and none is needed: Pleias is not in the path of a request to a model you run, and storing and logging are settings of your own server.',
            storageNoteSource: null,
        );
    }
}
