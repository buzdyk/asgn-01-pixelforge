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
