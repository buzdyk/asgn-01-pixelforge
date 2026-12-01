type Errors = Record<string, string | undefined>;

/**
 * The row errors after the removal of a row: the error of the removed row goes, and each error
 * of a later row moves up one index. `prefix.N` keys the error of row N (reference_images.N).
 */
export function shiftRowErrors(
    errors: Errors,
    prefix: string,
    removed: number,
): { stale: string[]; shifted: Record<string, string> } {
    const pattern = new RegExp(`^${prefix}\\.(\\d+)(\\..*)?$`);
    const stale: string[] = [];
    const shifted: Record<string, string> = {};

    for (const [key, message] of Object.entries(errors)) {
        const match = pattern.exec(key);

        if (!match) {
            continue;
        }

        stale.push(key);
        const index = Number(match[1]);

        if (index === removed || message === undefined) {
            continue;
        }

        const next = index > removed ? index - 1 : index;
        shifted[`${prefix}.${next}${match[2] ?? ''}`] = message;
    }

    return { stale, shifted };
}
