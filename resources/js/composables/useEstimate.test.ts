import type { App } from 'vue';
import { createApp, defineComponent, nextTick, reactive, watch } from 'vue';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import type { Estimate, GenerateForm } from '@/components/generate/types';
import type { EstimateState, UseEstimateReturn } from './useEstimate';
import { ESTIMATE_DEBOUNCE_MS, useEstimate } from './useEstimate';

type Callbacks = { onSuccess: (estimate: Estimate) => void };

/** A stand-in for useHttp: each submit waits until the test answers it. */
const http = vi.hoisted(() => {
    const requests: {
        callbacks: Callbacks;
        resolve: (estimate: Estimate) => void;
    }[] = [];
    let cancels = 0;

    return {
        requests,
        cancels: () => cancels,
        reset(): void {
            requests.length = 0;
            cancels = 0;
        },
        fake() {
            return {
                submit(
                    _action: unknown,
                    callbacks: Callbacks,
                ): Promise<Estimate> {
                    return new Promise<Estimate>((resolve) => {
                        requests.push({ callbacks, resolve });
                    });
                },
                cancel(): void {
                    cancels++;
                },
            };
        },
    };
});

vi.mock('@inertiajs/vue3', () => ({ useHttp: () => http.fake() }));

vi.mock('@/actions/App/Http/Controllers/EstimateController', () => ({
    default: () => ({ url: '/generations/estimate', method: 'post' }),
}));

/** The answer of request `index` (0 is the request at mount) arrives. */
function answer(index: number, estimate: Estimate): void {
    const request = http.requests[index];

    if (request === undefined) {
        throw new Error(`No request ${index}: ${http.requests.length} sent.`);
    }

    request.callbacks.onSuccess(estimate);
    request.resolve(estimate);
}

function estimate(min: string): Estimate {
    return {
        min,
        max: min,
        min_exact: min,
        max_exact: min,
        source: 'fresh',
        affordable: true,
        parts: [],
    };
}

let app: App | undefined;

/** Mounts useEstimate in a host component over a form that the test edits. */
function mount(): {
    form: GenerateForm;
    estimate: UseEstimateReturn;
    states: EstimateState[];
} {
    const form = reactive<GenerateForm>({
        prompt: 'A red fox',
        size: '1024x1024',
        quality: 'medium',
        reference_images: ['https://example.test/a.png'],
    });
    const states: EstimateState[] = [];
    let result: UseEstimateReturn | undefined;

    app = createApp(
        defineComponent({
            setup() {
                result = useEstimate(() => ({
                    prompt: form.prompt,
                    size: form.size,
                    quality: form.quality,
                    reference_image_count: form.reference_images.length,
                }));
                // Each state the composable takes, also one that a later change replaces in the same tick.
                watch(result.state, (state) => states.push(state), {
                    flush: 'sync',
                });

                return () => null;
            },
        }),
    );
    app.mount(document.createElement('div'));

    if (result === undefined) {
        throw new Error('The host component did not run setup.');
    }

    return { form, estimate: result, states };
}

beforeEach(() => {
    vi.useFakeTimers();
    http.reset();
});

afterEach(() => {
    app?.unmount();
    app = undefined;
    vi.useRealTimers();
});

describe('useEstimate', () => {
    it('sends no request when the reference URLs change but their count does not', async () => {
        const { form, estimate: result } = mount();
        expect(http.requests).toHaveLength(1);
        answer(0, estimate('$0.04'));
        expect(result.state.value).toEqual({
            kind: 'ready',
            estimate: estimate('$0.04'),
        });

        form.reference_images = ['https://example.test/b.png'];
        await nextTick();
        vi.advanceTimersByTime(ESTIMATE_DEBOUNCE_MS * 2);
        await nextTick();

        expect(http.requests).toHaveLength(1);
        expect(result.state.value).toEqual({
            kind: 'ready',
            estimate: estimate('$0.04'),
        });
    });

    it.each([
        ['prompt', (form: GenerateForm) => (form.prompt = 'A blue fox')],
        ['size', (form: GenerateForm) => (form.size = '1536x1024')],
        ['quality', (form: GenerateForm) => (form.quality = 'high')],
    ])(
        'is estimating at once after an edit of the %s, and asks once after the debounce',
        async (_field, edit) => {
            const { form, estimate: result } = mount();
            answer(0, estimate('$0.04'));

            edit(form);
            await nextTick();

            expect(result.state.value).toEqual({ kind: 'estimating' });
            expect(http.requests).toHaveLength(1);

            vi.advanceTimersByTime(ESTIMATE_DEBOUNCE_MS - 1);
            expect(http.requests).toHaveLength(1);

            vi.advanceTimersByTime(1);
            expect(http.requests).toHaveLength(2);

            vi.advanceTimersByTime(ESTIMATE_DEBOUNCE_MS * 2);
            expect(http.requests).toHaveLength(2);
        },
    );

    it('drops the answer of an old request that arrives during the debounce of a newer edit', async () => {
        const { form, estimate: result, states } = mount();
        answer(0, estimate('$0.04'));

        form.prompt = 'A blue fox';
        await nextTick();
        vi.advanceTimersByTime(ESTIMATE_DEBOUNCE_MS);
        expect(http.requests).toHaveLength(2);

        const cancels = http.cancels();
        form.quality = 'high';
        await nextTick();
        expect(http.cancels()).toBe(cancels + 1);

        // The cancel came too late: the answer of the older request still arrives.
        answer(1, estimate('$0.05'));
        await nextTick();
        expect(result.state.value).toEqual({ kind: 'estimating' });

        vi.advanceTimersByTime(ESTIMATE_DEBOUNCE_MS);
        expect(http.requests).toHaveLength(3);
        answer(2, estimate('$0.17'));

        expect(result.state.value).toEqual({
            kind: 'ready',
            estimate: estimate('$0.17'),
        });
        expect(states).not.toContainEqual({
            kind: 'ready',
            estimate: estimate('$0.05'),
        });
    });
});
