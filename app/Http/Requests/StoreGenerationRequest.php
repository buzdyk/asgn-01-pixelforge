<?php

namespace App\Http\Requests;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The input of a submit. The server computes the estimate itself: an estimate that the form
 * sends is not a rule here, so validated() drops it.
 */
class StoreGenerationRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'prompt' => ['required', 'string', 'max:4000'],
            'size' => ['required', Rule::enum(GenerationSize::class)],
            'quality' => ['required', Rule::enum(GenerationQuality::class)],
            'reference_images' => ['array', 'max:4'],
            'reference_images.*' => ['required', 'url:http,https'],
        ];
    }

    /**
     * The texts of the form (ASGN-25): each one shows next to its field.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'prompt.required' => 'Enter a prompt.',
            'prompt.max' => 'The prompt can be at most 4,000 characters.',
            'reference_images.max' => 'Add at most 4 reference images.',
            'reference_images.*.required' => 'Enter an http or https URL, or remove this row.',
            'reference_images.*.url' => 'Enter an http or https URL, or remove this row.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'prompt' => 'prompt',
            'size' => 'size',
            'quality' => 'quality',
            'reference_images' => 'reference images',
            'reference_images.*' => 'reference image',
        ];
    }
}
