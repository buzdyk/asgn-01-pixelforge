<?php

use App\Enums\GenerationStatus;
use App\Http\Resources\GenerationDetailResource;
use App\Http\Resources\HistoryRowResource;
use App\Models\Generation;
use App\Pixelforge\FailureMessage;

/**
 * The failure field of a row with this status, error code and stored error message.
 *
 * @return array<string, mixed>|null
 */
function failureOf(GenerationStatus $status, ?string $code, ?string $message = null): ?array
{
    $generation = Generation::factory()->create([
        'status' => $status,
        'error_code' => $code,
        'error_message' => $message,
    ]);
    $generation->loadExists('retry');

    return (new HistoryRowResource($generation))->toArray(request())['failure'];
}

test('a row in flight or succeeded has no failure, whatever its code', function (GenerationStatus $status, ?string $code) {
    expect(failureOf($status, $code, 'Something the provider wrote.'))->toBeNull();
})->with([
    GenerationStatus::Pending,
    GenerationStatus::Queued,
    GenerationStatus::Processing,
    GenerationStatus::Succeeded,
])->with([
    'no code' => null,
    'internal_error' => 'internal_error',
    'concurrency_limit_exceeded' => 'concurrency_limit_exceeded',
]);

test('a failed or rejected row shows the message of its code and the note', function (GenerationStatus $status, ?string $code, ?string $stored, string $message) {
    expect(failureOf($status, $code, $stored))->toBe([
        'message' => $message,
        'note' => 'You were not charged.',
        'can_retry' => $status === GenerationStatus::Failed && $code === 'internal_error',
    ]);
})->with([
    'failed generation_failed' => [GenerationStatus::Failed, 'generation_failed', null, "The model couldn't make an image for this prompt. Try rewording it."],
    'failed internal_error' => [GenerationStatus::Failed, 'internal_error', null, 'Provider error. Retrying usually works.'],
    'rejected content_policy_violation' => [GenerationStatus::Rejected, 'content_policy_violation', null, "This prompt was blocked by the provider's content policy."],
    'rejected rate_limit_exceeded' => [GenerationStatus::Rejected, 'rate_limit_exceeded', null, 'The provider is busy. Try again in a minute.'],
    'rejected overloaded' => [GenerationStatus::Rejected, 'overloaded', null, 'The provider is busy. Try again in a minute.'],
    'rejected concurrency_limit_exceeded' => [GenerationStatus::Rejected, 'concurrency_limit_exceeded', null, 'The provider is busy. Try again in a minute.'],
    'rejected daily_limit_exceeded' => [GenerationStatus::Rejected, 'daily_limit_exceeded', null, 'Daily limit reached. Try again after 00:00 UTC.'],
    'rejected validation_failed' => [GenerationStatus::Rejected, 'validation_failed', 'The selected size is invalid.', 'The selected size is invalid.'],
    'rejected validation_failed, no message' => [GenerationStatus::Rejected, 'validation_failed', null, 'Something went wrong on our side.'],
    'rejected validation_failed, empty message' => [GenerationStatus::Rejected, 'validation_failed', '', 'Something went wrong on our side.'],
    'rejected invalid_api_key' => [GenerationStatus::Rejected, 'invalid_api_key', null, 'Something went wrong on our side.'],
    'rejected idempotency_key_reused' => [GenerationStatus::Rejected, 'idempotency_key_reused', null, 'Something went wrong on our side.'],
    'rejected another code' => [GenerationStatus::Rejected, 'some_future_code', null, 'Something went wrong on our side.'],
    'rejected no code' => [GenerationStatus::Rejected, null, null, 'Something went wrong on our side.'],
    'failed another code' => [GenerationStatus::Failed, 'some_future_code', null, 'Something went wrong on our side.'],
    'failed no code' => [GenerationStatus::Failed, null, null, 'Something went wrong on our side.'],
    // A code of the other terminal status is not a case of it.
    'failed validation_failed' => [GenerationStatus::Failed, 'validation_failed', 'The selected size is invalid.', 'Something went wrong on our side.'],
    'failed content_policy_violation' => [GenerationStatus::Failed, 'content_policy_violation', null, 'Something went wrong on our side.'],
]);

test('an old row that holds the provider text shows the message of its code', function (GenerationStatus $status, string $code, string $stored, string $message) {
    $failure = failureOf($status, $code, $stored);

    expect($failure['message'] ?? null)->toBe($message)
        ->and(json_encode($failure))->not->toContain($stored);
})->with([
    'failed internal_error' => [GenerationStatus::Failed, 'internal_error', 'Something went wrong on our side while generating. You were not charged; please retry.', FailureMessage::PROVIDER_ERROR],
    'failed generation_failed' => [GenerationStatus::Failed, 'generation_failed', "The model couldn't produce an image for the prompt. You were not charged.", FailureMessage::GENERATION_FAILED],
    'rejected with the old generic text' => [GenerationStatus::Rejected, 'invalid_api_key', 'Something went wrong on our side. You were not charged.', FailureMessage::GENERIC],
    'rejected content_policy_violation' => [GenerationStatus::Rejected, 'content_policy_violation', 'Your prompt was flagged by our safety system.', FailureMessage::CONTENT_POLICY],
]);

test('the detail resource has the failure of the row', function () {
    $generation = Generation::factory()->failed()->create();
    $generation->loadExists('retry');

    expect((new GenerationDetailResource($generation))->toArray(request())['failure'])
        ->toBe(['message' => FailureMessage::PROVIDER_ERROR, 'note' => FailureMessage::NOTE, 'can_retry' => true]);
});

test('an internal_error row can no longer retry once it has its copy', function () {
    $source = Generation::factory()->failed()->create();
    Generation::factory()->for($source->user)->create(['retry_of_id' => $source->id]);
    $source->loadExists('retry');

    expect((new HistoryRowResource($source))->toArray(request())['failure']['can_retry'] ?? null)->toBeFalse();
});
