<?php

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Charge;
use App\Models\Generation;
use App\Models\WebhookEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/*
| The money rules of ADR 0005 and ADR 0007 end to end: a succeeded generation is charged exactly
| once, at the cost of its own usage and rates plus 25%, and no other outcome is charged. Each
| case is a row of the one dataset at the end of the file.
*/

const EDGE_SECRET = 'whsec_money_edge_cases';

const EDGE_BASE = 'https://pixelforge.test/v1';

const EDGE_PIXELFORGE_ID = 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K';

/**
 * A Pixelforge generation of the given status for the local row of $localId, from the fixtures
 * of the Pixelforge docs. The one source of each webhook body and each faked API answer here.
 *
 * @param  'queued'|'processing'|'succeeded'|'failed'  $status
 * @param  array<string, mixed>  $overrides  top-level fields of the generation object
 * @return array<string, mixed>
 */
function edgeSnapshot(string $status, string $localId, array $overrides = []): array
{
    $data = match ($status) {
        'queued' => pixelforgeFixture('generation-queued'),
        'processing' => array_replace(pixelforgeFixture('generation-queued'), ['status' => 'processing', 'started_at' => '2026-11-04T14:03:13Z']),
        'succeeded' => pixelforgeFixture('generation-succeeded'),
        'failed' => pixelforgeFixture('generation-failed'),
    };
    $data['metadata'] = ['local_id' => $localId];

    return array_replace($data, $overrides);
}

/**
 * The raw body of a generation.<status> event of Pixelforge.
 *
 * @param  'processing'|'succeeded'|'failed'  $status
 * @param  array<string, mixed>  $overrides  top-level fields of the generation object
 */
function edgeEvent(string $status, string $localId, string $eventId = 'evt_money_1', array $overrides = []): string
{
    return json_encode([
        'id' => $eventId,
        'object' => 'event',
        'type' => 'generation.'.$status,
        'created_at' => '2026-11-04T14:03:29Z',
        'data' => ['object' => edgeSnapshot($status, $localId, $overrides)],
    ], JSON_THROW_ON_ERROR);
}

/**
 * POST an event body to the webhook route, signed with the test secret.
 *
 * @return TestResponse<Response>
 */
function postEdgeEvent(TestCase $test, string $body): TestResponse
{
    return postPixelforgeWebhook($test, $body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, EDGE_SECRET)]);
}

/**
 * Runs the submit job of the row once, as the queue worker would on its first attempt.
 */
function runEdgeSubmit(Generation $generation): void
{
    $job = (new SubmitGeneration($generation->id))->setJob(new FakeJob);

    app()->call([$job, 'handle']);
}

/**
 * The stored columns of the one charge of the row.
 *
 * @return array<string, mixed>
 */
function edgeCharge(Generation $generation): array
{
    return Charge::query()->where('generation_id', $generation->id)->sole()->getAttributes();
}

beforeEach(function () {
    config([
        'services.pixelforge.driver' => 'http',
        'services.pixelforge.base_url' => EDGE_BASE,
        'services.pixelforge.api_key' => 'pf_test_5b8e1c3a7d9f2e4b',
        'services.pixelforge.webhook_secret' => EDGE_SECRET,
    ]);
    $this->travelTo('2026-12-01 10:00:00');
});

it('keeps the money rules', function (Closure $act, GenerationStatus $status, int $charges) {
    $generation = Generation::factory()->create();

    $act($this, $generation);

    expect($generation->fresh()?->status)->toBe($status)
        ->and(Charge::query()->where('generation_id', $generation->id)->count())->toBe($charges);
})->with([
    'duplicate event' => [function (TestCase $test, Generation $generation) {
        $body = edgeEvent('succeeded', $generation->id);

        postEdgeEvent($test, $body)->assertOk();
        postEdgeEvent($test, $body)->assertOk();

        expect(WebhookEvent::query()->count())->toBe(1);
    }, GenerationStatus::Succeeded, 1],

    // A stale processing row (its webhook is late) is polled to succeeded, then the webhook comes.
    'webhook + poll' => [function (TestCase $test, Generation $generation) {
        Generation::query()->whereKey($generation->id)->update([
            'status' => GenerationStatus::Processing,
            'pixelforge_id' => EDGE_PIXELFORGE_ID,
            'updated_at' => now()->subSeconds(61),
        ]);
        Http::fake([EDGE_BASE.'/generations/'.EDGE_PIXELFORGE_ID => Http::response(edgeSnapshot('succeeded', $generation->id))]);

        expect(Artisan::call('pixelforge:poll'))->toBe(0);
        $charge = edgeCharge($generation);

        postEdgeEvent($test, edgeEvent('succeeded', $generation->id))->assertOk();

        Http::assertSentCount(1);
        expect(edgeCharge($generation))->toBe($charge);
    }, GenerationStatus::Succeeded, 1],

    'out of order' => [function (TestCase $test, Generation $generation) {
        postEdgeEvent($test, edgeEvent('succeeded', $generation->id, 'evt_money_1'))->assertOk();
        $charge = edgeCharge($generation);

        postEdgeEvent($test, edgeEvent('processing', $generation->id, 'evt_money_2'))->assertOk();

        expect(edgeCharge($generation))->toBe($charge)
            ->and(WebhookEvent::query()->count())->toBe(2);
    }, GenerationStatus::Succeeded, 1],

    'early webhook' => [function (TestCase $test, Generation $generation) {
        Http::fake([EDGE_BASE.'/generations' => function (Request $request) use ($test, $generation) {
            // The webhook finds the row by metadata.local_id: it has no pixelforge_id yet.
            expect(json_decode($request->body(), true)['metadata'])->toBe(['local_id' => $generation->id])
                ->and($generation->fresh()?->pixelforge_id)->toBeNull();
            postEdgeEvent($test, edgeEvent('succeeded', $generation->id))->assertOk();

            return Http::response(edgeSnapshot('queued', $generation->id), 202);
        }]);

        runEdgeSubmit($generation);

        Http::assertSentCount(1);
        expect($generation->fresh()?->pixelforge_id)->toBe(EDGE_PIXELFORGE_ID);
    }, GenerationStatus::Succeeded, 1],

    'failed' => [function (TestCase $test, Generation $generation) {
        postEdgeEvent($test, edgeEvent('failed', $generation->id))->assertOk();

        $row = $generation->fresh();
        expect($row?->user_charge)->toBeNull()
            ->and($row?->provider_cost)->toBeNull();
    }, GenerationStatus::Failed, 0],

    'rejected at submit' => [function (TestCase $test, Generation $generation) {
        Http::fake([EDGE_BASE.'/generations' => Http::response(pixelforgeFixture('error-validation-failed'), 422)]);

        runEdgeSubmit($generation);

        $row = $generation->fresh();
        expect($row?->error_code)->toBe('validation_failed')
            ->and($row?->user_charge)->toBeNull()
            ->and($row?->provider_cost)->toBeNull();
    }, GenerationStatus::Rejected, 0],

    'exact charge' => [function (TestCase $test, Generation $generation) {
        // The price list of tests/Fixtures/pixelforge/pricing.json is 5.00, 10.00, 40.00 and
        // 12.50: at those rates this usage costs 305_510_000. The generation's own rates win.
        $rates = [
            'input_text_tokens' => '2.40',
            'input_image_tokens' => '8.00',
            'output_tokens' => '30.00',
            'reasoning_tokens' => '16.00',
        ];

        postEdgeEvent($test, edgeEvent('succeeded', $generation->id, overrides: ['rates' => $rates]))->assertOk();

        // Nanodollars per token = USD per 1M tokens * 1000, times the usage of the fixture:
        //      12 *  2_400 =      28_800
        //     765 *  8_000 =   6_120_000
        //   6_450 * 30_000 = 193_500_000
        //   3_184 * 16_000 =  50_944_000
        $providerCost = 250_592_800;
        $userCharge = 313_241_000; // 250_592_800 * 5 / 4

        $row = $generation->fresh();
        $charge = Charge::query()->where('generation_id', $generation->id)->sole();
        // jsonb keeps no key order.
        expect($row?->rates)->toEqual($rates)
            ->and($row?->provider_cost?->nanos())->toBe($providerCost)
            ->and($row?->user_charge?->nanos())->toBe($userCharge)
            ->and($charge->provider_cost->nanos())->toBe($providerCost)
            ->and($charge->user_charge->nanos())->toBe($userCharge);
    }, GenerationStatus::Succeeded, 1],

    // Not a true parallel run: GenerationSync serializes the deliveries of one generation with
    // lockForUpdate, so a second one sees the row succeeded and charges nothing. The net under
    // that lock is the unique index on charges.generation_id: this row proves it stops a second
    // insert, in a savepoint so the test transaction goes on.
    'concurrent deliveries (fallback)' => [function (TestCase $test, Generation $generation) {
        postEdgeEvent($test, edgeEvent('succeeded', $generation->id))->assertOk();
        $charge = edgeCharge($generation);

        expect(fn () => DB::transaction(function () use ($generation) {
            $second = new Charge;
            $second->generation_id = $generation->id;
            $second->user_id = $generation->user_id;
            $second->provider_cost = $generation->fresh()?->provider_cost;
            $second->user_charge = $generation->fresh()?->user_charge;
            $second->completed_at = now();
            $second->save();
        }))->toThrow(UniqueConstraintViolationException::class);

        expect(edgeCharge($generation))->toBe($charge);
    }, GenerationStatus::Succeeded, 1],
]);
