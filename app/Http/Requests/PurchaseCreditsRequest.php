<?php

namespace App\Http\Requests;

use App\Enums\CreditPack;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use LogicException;

/**
 * The input of a fake purchase: a pack key and the idempotency token of the dialog. The server
 * never reads an amount from the request; a body with one is refused.
 */
class PurchaseCreditsRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'pack' => ['required', Rule::enum(CreditPack::class), 'prohibits:amount'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'pack.required' => 'Choose a pack.',
            'pack.enum' => 'Choose one of the packs.',
            'pack.prohibits' => 'Choose one of the packs.',
            'idempotency_key.required' => 'Close the dialog and open it again.',
            'idempotency_key.uuid' => 'Close the dialog and open it again.',
        ];
    }

    public function pack(): CreditPack
    {
        return $this->enum('pack', CreditPack::class) ?? throw new LogicException('The pack is validated.');
    }
}
