<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Loop;

use OrganiseYou\LlmGateway\Contract\Answer;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\InvalidValue;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\StructuredResult;
use OrganiseYou\LlmGateway\Contract\Usage;

/**
 * How a run of the tool loop ended, with the whole transcript.
 */
final readonly class LoopResult
{
    /**
     * @param list<Message> $messages the request's messages and every message the loop added, in order. Every tool
     *                                call in it has its tool message, so it is a valid next request
     * @param Answer|null $answer the last answer received; null only when the first round failed
     * @param StructuredResult|null $structured the final structured result; null when no response format was given
     *                                          or the run ended before a final answer
     * @param Usage $usage summed over every answer received; a count is null when any answer did not report it
     * @param int $rounds rounds started, from 1
     * @param int $toolCalls calls handed to the executor
     * @param GatewayException|null $error only with the status Failed
     */
    public function __construct(
        public LoopStatus $status,
        public array $messages,
        public ?Answer $answer,
        public ?StructuredResult $structured,
        public Usage $usage,
        public int $rounds,
        public int $toolCalls,
        public ?GatewayException $error = null,
    ) {
        self::assertMessages($messages);

        if ($status === LoopStatus::Failed && $error === null) {
            throw new InvalidValue('A failed run needs its error.');
        }
        if ($status !== LoopStatus::Failed && $error !== null) {
            throw new InvalidValue('Only a failed run has an error.');
        }
        if ($status !== LoopStatus::Failed && $answer === null) {
            throw new InvalidValue('A run that did not fail has an answer.');
        }

        self::assertStructured($status, $structured);

        if ($rounds < 1) {
            throw new InvalidValue('The rounds of a run must be 1 or more.');
        }
        if ($toolCalls < 0) {
            throw new InvalidValue('The tool calls of a run must be 0 or more.');
        }
    }

    /**
     * @param array<mixed> $messages
     */
    private static function assertMessages(array $messages): void
    {
        if ($messages === []) {
            throw new InvalidValue('The messages of a run must not be empty.');
        }
        if (! array_is_list($messages)) {
            throw new InvalidValue('The messages of a run must be a list.');
        }
        foreach ($messages as $message) {
            if (! $message instanceof Message) {
                throw new InvalidValue('The messages of a run hold a value that is not a message.');
            }
        }
    }

    private static function assertStructured(LoopStatus $status, ?StructuredResult $structured): void
    {
        if ($status === LoopStatus::StructuredUnusable) {
            if ($structured === null || $structured->isUsable()) {
                throw new InvalidValue('A run whose structured answer is unusable needs that unusable result.');
            }

            return;
        }
        if ($status === LoopStatus::Answered) {
            if ($structured !== null && ! $structured->isUsable()) {
                throw new InvalidValue('An answered run holds no unusable structured result.');
            }

            return;
        }
        if ($structured !== null) {
            throw new InvalidValue('Only an answered run, or one whose structured answer is unusable, holds a structured result.');
        }
    }
}
