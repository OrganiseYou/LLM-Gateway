<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Live;

use OrganiseYou\LlmGateway\Preset\Preset;
use OrganiseYou\LlmGateway\Tests\Presets\AlephAlpha;
use OrganiseYou\LlmGateway\Tests\Presets\Claude;
use OrganiseYou\LlmGateway\Tests\Presets\Cohere;
use OrganiseYou\LlmGateway\Tests\Presets\Gemini;
use OrganiseYou\LlmGateway\Tests\Presets\Grok;
use OrganiseYou\LlmGateway\Tests\Presets\Kimi;
use OrganiseYou\LlmGateway\Tests\Presets\KimiCn;
use OrganiseYou\LlmGateway\Tests\Presets\LightOn;
use OrganiseYou\LlmGateway\Tests\Presets\LmStudio;
use OrganiseYou\LlmGateway\Tests\Presets\Mistral;
use OrganiseYou\LlmGateway\Tests\Presets\MistralEu;
use OrganiseYou\LlmGateway\Tests\Presets\OpenAi;
use OrganiseYou\LlmGateway\Tests\Presets\OpenAiCompatible;
use OrganiseYou\LlmGateway\Tests\Presets\OpenAiEu;
use OrganiseYou\LlmGateway\Tests\Presets\Pleias;
use OrganiseYou\LlmGateway\Tests\Presets\SiloAi;
use OrganiseYou\LlmGateway\Tests\Presets\Stackit;
use OrganiseYou\LlmGateway\Tests\Presets\VertexAi;
use OrganiseYou\LlmGateway\Tests\Presets\VertexAiEu;

/**
 * The preset definitions the live check can run, by id. The library ships no presets (decision G140): the
 * definitions are the worked ones under tests/Presets, loaded through the autoload-dev entry of composer.json. This
 * table lives here and not in src/, so that src/ stays without a provider name (decision G340).
 */
final class PresetTable
{
    /** The ids in the order of docs/design/adapters.md, section 9. `azure-openai` and `kyutai` are not built. */
    public const array IDS = [
        'openai', 'openai-eu', 'claude', 'gemini', 'vertex-ai', 'vertex-ai-eu', 'cohere', 'aleph-alpha', 'silo-ai',
        'lighton', 'pleias', 'mistral', 'mistral-eu', 'stackit', 'grok', 'kimi', 'kimi-cn', 'lm-studio',
        'openai-compatible',
    ];

    /**
     * The notes of docs/plan/tasks.md, task LG-27, that name what is not confirmed for an entry and must be seen live.
     * Every entry also has the notes "From LG-23" (the five answers) and "From LG-22" (the loop's transcript).
     */
    public const array NOTES = [
        'openai' => ['From LG-33', 'From LG-34'],
        'openai-eu' => ['From LG-33', 'From LG-34'],
        'claude' => ['From LG-14', 'From the presets'],
        'gemini' => ['From LG-21', 'From LG-15'],
        'vertex-ai' => ['From LG-21', 'From LG-15'],
        'vertex-ai-eu' => ['From LG-21', 'From LG-15'],
        'cohere' => ['From LG-21', 'From LG-16'],
        'aleph-alpha' => ['From LG-19'],
        'silo-ai' => ['From LG-20'],
        'lighton' => ['From LG-19'],
        'pleias' => ['From LG-20'],
        'mistral' => ['From LG-13', 'From the presets'],
        'mistral-eu' => ['From LG-13', 'From the presets'],
        'stackit' => ['From LG-18 (Kimi, STACKIT)'],
        'grok' => ['From LG-18 (grok)', 'From LG-34'],
        'kimi' => ['From LG-18 (Kimi, STACKIT)'],
        'kimi-cn' => ['From LG-18 (Kimi, STACKIT)'],
        'lm-studio' => ['From LG-19'],
        'openai-compatible' => ['From LG-19'],
    ];

    public static function find(string $id): ?Preset
    {
        return match ($id) {
            'openai' => OpenAi::preset(),
            'openai-eu' => OpenAiEu::preset(),
            'claude' => Claude::preset(),
            'gemini' => Gemini::preset(),
            'vertex-ai' => VertexAi::preset(),
            'vertex-ai-eu' => VertexAiEu::preset(),
            'cohere' => Cohere::preset(),
            'aleph-alpha' => AlephAlpha::preset(),
            'silo-ai' => SiloAi::preset(),
            'lighton' => LightOn::preset(),
            'pleias' => Pleias::preset(),
            'mistral' => Mistral::preset(),
            'mistral-eu' => MistralEu::preset(),
            'stackit' => Stackit::preset(),
            'grok' => Grok::preset(),
            'kimi' => Kimi::preset(),
            'kimi-cn' => KimiCn::preset(),
            'lm-studio' => LmStudio::preset(),
            'openai-compatible' => OpenAiCompatible::preset(),
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    public static function notes(string $id): array
    {
        return self::NOTES[$id] ?? [];
    }
}
