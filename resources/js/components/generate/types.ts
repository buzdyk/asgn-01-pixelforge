import type { TokenType } from '@/components/generation/types';

export type GenerationSize = '1024x1024' | '1536x1024' | '1024x1536';

export type GenerationQuality = 'low' | 'medium' | 'high';

export type GenerateForm = {
    prompt: string;
    size: GenerationSize;
    quality: GenerationQuality;
    reference_images: string[];
};

/** The limits of StoreGenerationRequest. */
export const PROMPT_MAX = 4000;
export const REFERENCE_IMAGES_MAX = 4;

/** The input of a live estimate: the form as it is now, with a count of reference images. */
export type EstimateInput = {
    prompt: string;
    size: GenerationSize;
    quality: GenerationQuality;
    reference_image_count: number;
};

/** A user amount range, as the server formatted it (ADR 0004). */
export type EstimateRange = {
    min: string;
    max: string;
    min_exact: string;
    max_exact: string;
};

/** The answer of generations.estimate: user amounts only, never a provider cost or a rate. */
export type Estimate = EstimateRange & {
    source: 'fresh' | 'stale' | 'fallback';
    /** The balance covers the max: the server compares, JS never does money math (ADR 0002). */
    affordable: boolean;
    parts: (EstimateRange & { type: TokenType })[];
};
