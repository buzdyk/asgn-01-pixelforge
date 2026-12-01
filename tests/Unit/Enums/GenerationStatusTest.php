<?php

use App\Enums\GenerationStatus;

$p = GenerationStatus::Pending;
$q = GenerationStatus::Queued;
$pr = GenerationStatus::Processing;
$s = GenerationStatus::Succeeded;
$f = GenerationStatus::Failed;
$r = GenerationStatus::Rejected;

$rows = [
    'pending → pending' => [$p, $p, false],
    'pending → queued' => [$p, $q, true],
    'pending → processing' => [$p, $pr, true],
    'pending → succeeded' => [$p, $s, true],
    'pending → failed' => [$p, $f, true],
    'pending → rejected' => [$p, $r, true],

    'queued → pending' => [$q, $p, false],
    'queued → queued' => [$q, $q, false],
    'queued → processing' => [$q, $pr, true],
    'queued → succeeded' => [$q, $s, true],
    'queued → failed' => [$q, $f, true],
    'queued → rejected' => [$q, $r, false],

    'processing → pending' => [$pr, $p, false],
    'processing → queued' => [$pr, $q, false],
    'processing → processing' => [$pr, $pr, false],
    'processing → succeeded' => [$pr, $s, true],
    'processing → failed' => [$pr, $f, true],
    'processing → rejected' => [$pr, $r, false],

    'succeeded → pending' => [$s, $p, false],
    'succeeded → queued' => [$s, $q, false],
    'succeeded → processing' => [$s, $pr, false],
    'succeeded → succeeded' => [$s, $s, false],
    'succeeded → failed' => [$s, $f, false],
    'succeeded → rejected' => [$s, $r, false],

    'failed → pending' => [$f, $p, false],
    'failed → queued' => [$f, $q, false],
    'failed → processing' => [$f, $pr, false],
    'failed → succeeded' => [$f, $s, false],
    'failed → failed' => [$f, $f, false],
    'failed → rejected' => [$f, $r, false],

    'rejected → pending' => [$r, $p, false],
    'rejected → queued' => [$r, $q, false],
    'rejected → processing' => [$r, $pr, false],
    'rejected → succeeded' => [$r, $s, false],
    'rejected → failed' => [$r, $f, false],
    'rejected → rejected' => [$r, $r, false],
];

test('a transition is allowed only for a forward move', function (GenerationStatus $from, GenerationStatus $to, bool $allowed) {
    expect($from->canTransitionTo($to))->toBe($allowed);
})->with($rows);

test('the transition dataset has one row for each pair of statuses', function () use ($rows) {
    $pairs = array_map(fn (array $row) => $row[0]->value.' → '.$row[1]->value, $rows);

    $expected = [];
    foreach (GenerationStatus::cases() as $from) {
        foreach (GenerationStatus::cases() as $to) {
            $expected[] = $from->value.' → '.$to->value;
        }
    }

    expect(array_values($pairs))->toEqualCanonicalizing($expected)
        ->and(array_keys($rows))->toBe(array_values($pairs));
});

test('the terminal statuses are Succeeded, Failed and Rejected', function () {
    $terminal = array_filter(GenerationStatus::cases(), fn (GenerationStatus $status) => $status->isTerminal());

    expect(array_values($terminal))->toEqualCanonicalizing([
        GenerationStatus::Succeeded,
        GenerationStatus::Failed,
        GenerationStatus::Rejected,
    ]);
});
