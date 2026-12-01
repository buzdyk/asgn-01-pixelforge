import { describe, expect, it } from 'vite-plus/test';
import { shiftRowErrors } from './rowErrors';

type Case = {
    name: string;
    errors: Record<string, string | undefined>;
    removed: number;
    stale: string[];
    shifted: Record<string, string>;
};

const cases: Case[] = [
    {
        name: 'no row errors',
        errors: { prompt: 'p' },
        removed: 0,
        stale: [],
        shifted: {},
    },
    {
        name: 'an error of the removed row',
        errors: { 'reference_images.1': 'a' },
        removed: 1,
        stale: ['reference_images.1'],
        shifted: {},
    },
    {
        name: 'an error of an earlier row',
        errors: { 'reference_images.0': 'a' },
        removed: 1,
        stale: ['reference_images.0'],
        shifted: { 'reference_images.0': 'a' },
    },
    {
        name: 'an error of a later row',
        errors: { 'reference_images.2': 'a' },
        removed: 1,
        stale: ['reference_images.2'],
        shifted: { 'reference_images.1': 'a' },
    },
    {
        name: 'a nested key of a later row',
        errors: { 'reference_images.2.url': 'a' },
        removed: 0,
        stale: ['reference_images.2.url'],
        shifted: { 'reference_images.1.url': 'a' },
    },
    {
        name: 'an undefined message',
        errors: { 'reference_images.2': undefined },
        removed: 0,
        stale: ['reference_images.2'],
        shifted: {},
    },
    {
        name: 'an error of the whole list and other fields',
        errors: { reference_images: 'l', prompt: 'p' },
        removed: 0,
        stale: [],
        shifted: {},
    },
    {
        name: 'a key that only starts with the prefix',
        errors: { 'reference_images_x.1': 'a' },
        removed: 0,
        stale: [],
        shifted: {},
    },
    {
        name: 'several rows at once',
        errors: {
            'reference_images.0': 'a',
            'reference_images.1': 'b',
            'reference_images.2': 'c',
            'reference_images.3': 'd',
        },
        removed: 1,
        stale: [
            'reference_images.0',
            'reference_images.1',
            'reference_images.2',
            'reference_images.3',
        ],
        shifted: {
            'reference_images.0': 'a',
            'reference_images.1': 'c',
            'reference_images.2': 'd',
        },
    },
];

describe('shiftRowErrors', () => {
    it.each(cases)('$name', ({ errors, removed, stale, shifted }) => {
        const result = shiftRowErrors(errors, 'reference_images', removed);

        // The order of stale is the order of the keys of errors, which the contract leaves open.
        expect([...result.stale].sort()).toEqual([...stale].sort());
        expect(result.shifted).toEqual(shifted);
    });
});
