<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The input of a live estimate (ASGN-27): the fields of a submit as the form has them now. The
 * prompt, size and quality rules and messages are the ones of StoreGenerationRequest, except
 * that the prompt may be empty, and the form sends the count of reference images, not the URLs.
 */
class EstimateGenerationRequest extends FormRequest
{
    private const COUNT_MESSAGE = 'The count of reference images must be a whole number from 0 to 4.';

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $store = (new StoreGenerationRequest)->rules();
        $prompt = $store['prompt'];
        assert(is_array($prompt));

        return [
            'prompt' => ['nullable', ...array_values(array_filter($prompt, fn (mixed $rule) => $rule !== 'required'))],
            'size' => $store['size'],
            'quality' => $store['quality'],
            'reference_image_count' => ['required', 'integer', 'min:0', 'max:4'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $store = (new StoreGenerationRequest)->messages();

        return [
            ...array_intersect_key($store, array_flip(['prompt.max'])),
            'reference_image_count.required' => self::COUNT_MESSAGE,
            'reference_image_count.integer' => self::COUNT_MESSAGE,
            'reference_image_count.min' => self::COUNT_MESSAGE,
            'reference_image_count.max' => $store['reference_images.max'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            ...array_intersect_key((new StoreGenerationRequest)->attributes(), array_flip(['prompt', 'size', 'quality'])),
            'reference_image_count' => 'reference images',
        ];
    }

    /** The prompt as the estimator takes it: an empty field arrives as null. */
    public function prompt(): string
    {
        return $this->validated('prompt') ?? '';
    }
}
