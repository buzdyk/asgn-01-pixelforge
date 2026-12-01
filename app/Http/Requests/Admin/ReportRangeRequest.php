<?php

namespace App\Http\Requests\Admin;

use App\Reports\ReportRange;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * The range of the admin report: from and to, UTC dates, both inclusive (ADR 0020). A missing
 * one comes from the default range of the last 30 days. A failure goes back to the same page
 * with no query, so a bad link cannot loop; the filter keeps what the admin typed.
 */
class ReportRangeRequest extends FormRequest
{
    private const FORMAT_MESSAGE = 'Enter a date as YYYY-MM-DD.';

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'from.date_format' => self::FORMAT_MESSAGE,
            'to.date_format' => self::FORMAT_MESSAGE,
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $range = $this->range();

                if ($range->days() < 1) {
                    $validator->errors()->add('from', 'The start date must be on or before the end date ('.$range->to->toDateString().').');
                } elseif ($range->days() > ReportRange::MAX_DAYS) {
                    $validator->errors()->add('from', 'A range can have at most '.ReportRange::MAX_DAYS.' days. This one has '.$range->days().'.');
                }
            },
        ];
    }

    public function range(): ReportRange
    {
        return ReportRange::of($this->dateInput('from'), $this->dateInput('to'));
    }

    protected function getRedirectUrl(): string
    {
        return $this->url();
    }

    private function dateInput(string $key): ?string
    {
        $value = $this->query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
