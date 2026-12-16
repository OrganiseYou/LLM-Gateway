<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Adapter\Cohere;

use OrganiseYou\LlmGateway\Contract\Internal\Rules;
use OrganiseYou\LlmGateway\Contract\ModelInfo;
use SensitiveParameter;

/**
 * Reads the model list of the Chat v2 format: `{"models": […], "next_page_token": …}`, each entry with `name`,
 * `endpoints`, `context_length` and `is_deprecated` (`docs/providers/cohere.md`, "What a request can do"). An
 * unknown field never breaks a list, and an entry without a usable name is skipped, as is one whose endpoints name
 * others but not chat. The list is one page: `next_page_token` is not read, and nothing of a response
 * (`tokenizer_url` among it) ever becomes an address.
 */
final readonly class ModelList
{
    /** The endpoint this adapter calls; an entry lists the endpoints its model serves. */
    private const string ENDPOINT = 'chat';

    /**
     * @param array<mixed> $body the decoded body of the response
     * @return list<ModelInfo>|null null when the body holds no list
     */
    public static function read(#[SensitiveParameter] array $body): ?array
    {
        $entries = $body['models'] ?? null;
        if (! is_array($entries) || ! array_is_list($entries)) {
            return null;
        }

        $models = [];
        foreach ($entries as $entry) {
            $name = is_array($entry) ? ($entry['name'] ?? null) : null;
            // A name is the model of a request: not empty, and without a control character.
            if (! is_array($entry) || ! is_string($name) || ! Rules::isModelName($name) || self::saysItDoesNotChat($entry)) {
                continue;
            }

            $contextLength = Reading::count($entry['context_length'] ?? null);

            $models[] = new ModelInfo(
                $name,
                null,
                $contextLength !== null && $contextLength > 0 ? $contextLength : null,
                [],
                ($entry['is_deprecated'] ?? null) === true,
            );
        }

        return $models;
    }

    /**
     * Whether the entry's endpoints name at least one endpoint, and chat is not among them. Endpoints that are
     * absent, empty, not a list or hold no word say nothing, and the entry is kept: the request asked for the
     * models that chat.
     *
     * @param array<mixed> $entry
     */
    private static function saysItDoesNotChat(#[SensitiveParameter] array $entry): bool
    {
        $endpoints = $entry['endpoints'] ?? null;
        if (! is_array($endpoints) || ! array_is_list($endpoints)) {
            return false;
        }

        $named = array_values(array_filter($endpoints, is_string(...)));

        return $named !== [] && ! in_array(self::ENDPOINT, $named, true);
    }
}
