<?php

namespace App\Pixelforge\Data;

use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use UnexpectedValueException;

/**
 * Reads the fields of a decoded Pixelforge response. A missing field or a value of the wrong
 * type throws, so a change of the API fails loudly instead of falling back to a default.
 *
 * @internal
 */
final class Fields
{
    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        if (! is_string($value)) {
            throw self::unexpected($key, 'a string', $value);
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function nullableString(array $data, string $key): ?string
    {
        return ($data[$key] ?? null) === null ? null : self::string($data, $key);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function int(array $data, string $key): int
    {
        $value = $data[$key] ?? null;

        if (! is_int($value)) {
            throw self::unexpected($key, 'an integer', $value);
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function bool(array $data, string $key): bool
    {
        $value = $data[$key] ?? null;

        if (! is_bool($value)) {
            throw self::unexpected($key, 'a boolean', $value);
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function array(array $data, string $key): array
    {
        $value = $data[$key] ?? null;

        if (! is_array($value)) {
            throw self::unexpected($key, 'an object or a list', $value);
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>|null
     */
    public static function nullableArray(array $data, string $key): ?array
    {
        return ($data[$key] ?? null) === null ? null : self::array($data, $key);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     */
    public static function stringList(array $data, string $key): array
    {
        $value = self::array($data, $key);

        if (! array_is_list($value) || array_filter($value, is_string(...)) !== $value) {
            throw self::unexpected($key, 'a list of strings', $value);
        }

        /** @var list<string> $value */
        return $value;
    }

    /**
     * A JSON object of strings. PHP stores a numeric key such as "42" as an int, so the keys are
     * ints or strings, and a JSON list of strings reads the same as an object with keys "0", "1".
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, string>
     */
    public static function stringMap(array $data, string $key): array
    {
        $value = self::array($data, $key);
        $map = [];

        foreach ($value as $name => $item) {
            if (! is_string($item)) {
                throw self::unexpected($key, 'an object of strings', $value);
            }

            $map[$name] = $item;
        }

        return $map;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<array<array-key, mixed>>
     */
    public static function objectList(array $data, string $key): array
    {
        $value = self::array($data, $key);

        if (! array_is_list($value) || array_filter($value, is_array(...)) !== $value) {
            throw self::unexpected($key, 'a list of objects', $value);
        }

        /** @var list<array<array-key, mixed>> $value */
        return $value;
    }

    /**
     * A day as YYYY-MM-DD, at midnight UTC. PHP's Y also takes a short year, so "26-02-03" reads
     * as the year 26; the parse refuses only a value that is not a real day.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function nullableDate(array $data, string $key): ?CarbonImmutable
    {
        $value = self::nullableString($data, $key);

        if ($value === null) {
            return null;
        }

        return self::parse($value, ['!Y-m-d'])
            ?? throw self::unexpected($key, 'a date YYYY-MM-DD', $value);
    }

    /**
     * An ISO-8601 time with up to six fractional digits, in UTC. PHP's P also takes a zone
     * abbreviation such as EST, so the parse refuses a value that is not a time, not each value
     * that is not ISO-8601.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function time(array $data, string $key): CarbonImmutable
    {
        $value = self::string($data, $key);

        return self::parse($value, ['Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s.uP'])?->utc()
            ?? throw self::unexpected($key, 'an ISO-8601 time', $value);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function nullableTime(array $data, string $key): ?CarbonImmutable
    {
        return ($data[$key] ?? null) === null ? null : self::time($data, $key);
    }

    /**
     * @template T of BackedEnum
     *
     * @param  array<array-key, mixed>  $data
     * @param  class-string<T>  $enum
     * @return T
     */
    public static function enum(array $data, string $key, string $enum): BackedEnum
    {
        $value = self::string($data, $key);

        return $enum::tryFrom($value)
            ?? throw new UnexpectedValueException("Pixelforge sent an unknown {$key} \"{$value}\".");
    }

    /**
     * The value in the first format that reads all of it as a real date: no rollover such as
     * 2026-02-31 to March 3, no trailing data.
     *
     * @param  list<string>  $formats
     */
    private static function parse(string $value, array $formats): ?CarbonImmutable
    {
        foreach ($formats as $format) {
            $parsed = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));

            if ($parsed !== false && DateTimeImmutable::getLastErrors() === false) {
                return CarbonImmutable::instance($parsed);
            }
        }

        return null;
    }

    private static function unexpected(string $key, string $expected, mixed $value): UnexpectedValueException
    {
        return new UnexpectedValueException("Pixelforge sent {$key} as ".get_debug_type($value).", expected {$expected}.");
    }
}
