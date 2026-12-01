<?php

namespace App\Enums\Pixelforge\Fake;

/**
 * A test keyword of a prompt, e.g. "[fail]" (https://pixelforge.promptedit.dev/docs#testing).
 * Reorder and Lost exist only in the fake (ADR 0009, ADR 0019).
 */
enum Keyword: string
{
    case Blocked = 'blocked';
    case Overloaded = 'overloaded';
    case Fail = 'fail';
    case Succeed = 'succeed';
    case Slow = 'slow';
    case Duplicate = 'duplicate';
    case Reorder = 'reorder';
    case Lost = 'lost';

    /**
     * The keywords anywhere in the prompt, case-insensitive, each once, in the order of the cases.
     *
     * @return list<self>
     */
    public static function inPrompt(string $prompt): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $keyword): bool => stripos($prompt, "[{$keyword->value}]") !== false,
        ));
    }
}
