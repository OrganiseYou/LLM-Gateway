<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Adapter\Shared\Internal\ConnectionProbe;
use OrganiseYou\LlmGateway\Contract\CheckStatus;
use OrganiseYou\LlmGateway\Contract\ConnectionReport;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Support\ChatV2;
use OrganiseYou\LlmGateway\Tests\Support\GenerateContent;
use OrganiseYou\LlmGateway\Tests\Support\Messages;
use OrganiseYou\LlmGateway\Tests\Support\Responses;

// LR-27: a whole connection check on each shipped adapter, with the responses of its own format. The model list is
// left out (model_listing: none), so every check asks the plain question, the tool, the structured answer and the
// stream: four requests, and all five answers are yes.

const CHECK_STRUCTURED = '{"status":"ok"}';

const CHECK_ARGUMENTS = '{"word":"ok"}';

/**
 * @return list<CheckStatus>
 */
function fiveStatuses(ConnectionReport $report): array
{
    return [$report->signIn->status, $report->modelExists->status, $report->toolCall->status, $report->structuredAnswer->status, $report->stream->status];
}

it('passes a whole check on the Messages adapter', function (array $options): void {
    $transport = (new FakeTransport())
        ->willReturn(Messages::answered([Messages::text('ok')]))
        ->willReturn(Messages::answered([Messages::call(['word' => 'ok'], 'toolu_check01', ConnectionProbe::TOOL_NAME)], 'tool_use'))
        ->willReturn(Messages::answered([Messages::text(CHECK_STRUCTURED)]))
        ->willStream(200, ['Content-Type' => 'text/event-stream'], ...Messages::saying('o', 'k'));

    $report = Messages::gateway($transport, [...$options, 'model_listing' => 'none'])->check(Messages::MODEL, 10.0);

    expect(fiveStatuses($report))->toBe(array_fill(0, 5, CheckStatus::Yes))
        ->and($transport->requests())->toHaveCount(4)
        ->and($transport->remaining())->toBe(0);
})->with([
    'the earlier version' => [Messages::EARLIER_VERSION],
    'the current version' => [Messages::CURRENT_VERSION],
]);

it('passes a whole check on the generate-content adapter', function (): void {
    $transport = (new FakeTransport())
        ->willReturn(GenerateContent::answered([GenerateContent::text('ok')]))
        ->willReturn(GenerateContent::answered([GenerateContent::call(['word' => 'ok'], 'fc-check01', ConnectionProbe::TOOL_NAME)]))
        ->willReturn(GenerateContent::answered([GenerateContent::text(CHECK_STRUCTURED)]))
        ->willStream(200, ['Content-Type' => 'text/event-stream'], ...GenerateContent::saying('o', 'k'));

    $report = GenerateContent::gateway($transport, ['model_listing' => 'none'])->check(GenerateContent::MODEL, 10.0);

    expect(fiveStatuses($report))->toBe(array_fill(0, 5, CheckStatus::Yes))
        ->and($transport->requests())->toHaveCount(4)
        ->and($transport->remaining())->toBe(0);
});

it('passes a whole check on the Chat v2 adapter', function (): void {
    $transport = (new FakeTransport())
        ->willReturn(ChatV2::answered([ChatV2::text('ok')]))
        ->willReturn(ChatV2::answered(null, [ChatV2::call(CHECK_ARGUMENTS, 'echo_word_check01', ConnectionProbe::TOOL_NAME)]))
        ->willReturn(ChatV2::answered([ChatV2::text(CHECK_STRUCTURED)]))
        ->willStream(200, ['Content-Type' => 'text/event-stream'], ...ChatV2::saying('o', 'k'));

    $report = ChatV2::gateway($transport, ['model_listing' => 'none'])->check(ChatV2::MODEL, 10.0);

    expect(fiveStatuses($report))->toBe(array_fill(0, 5, CheckStatus::Yes))
        ->and($transport->requests())->toHaveCount(4)
        ->and($transport->remaining())->toBe(0);
});

it('passes a whole check on the Responses adapter, and asks every probe not to be stored', function (array $options): void {
    $transport = (new FakeTransport())
        ->willReturn(Responses::answered([Responses::message('ok')]))
        ->willReturn(Responses::answered([Responses::call(CHECK_ARGUMENTS, 'call_check01', ConnectionProbe::TOOL_NAME)]))
        ->willReturn(Responses::answered([Responses::message(CHECK_STRUCTURED)]))
        ->willStream(200, ['Content-Type' => 'text/event-stream'], ...Responses::streamOf([Responses::message('ok')]));

    $report = Responses::gateway($transport, [...$options, 'model_listing' => 'none'])->check(Responses::MODEL, 10.0);

    expect(fiveStatuses($report))->toBe(array_fill(0, 5, CheckStatus::Yes))
        ->and($transport->requests())->toHaveCount(4)
        ->and($transport->remaining())->toBe(0);
    foreach (array_keys($transport->requests()) as $at) {
        expect(Responses::sent($transport, $at))->toHaveKey('store')
            ->and(Responses::sent($transport, $at)['store'])->toBeFalse();
    }
})->with([
    'the first option set' => [Responses::OPENAI_OPTIONS],
    'the option set without strict tools' => [Responses::AZURE_OPTIONS],
    'the option set without strict words' => [Responses::GROK_OPTIONS],
]);
