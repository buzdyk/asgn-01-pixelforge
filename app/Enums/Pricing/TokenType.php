<?php

namespace App\Enums\Pricing;

/**
 * A kind of token that Pixelforge bills. The value is the key in the `usage` and the `rates`
 * of a generation.
 */
enum TokenType: string
{
    case InputText = 'input_text_tokens';
    case InputImage = 'input_image_tokens';
    case Output = 'output_tokens';
    case Reasoning = 'reasoning_tokens';
}
