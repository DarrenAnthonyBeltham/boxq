/**
 * Yield control back to the browser main thread to keep Interaction to Next Paint (INP) responsive.
 * Uses modern scheduler.yield() where available, falling back to a macrotask timer.
 */
export async function yieldToMain(): Promise<void> {
    const win = window as Window & {
        scheduler?: { yield?: () => Promise<void> };
    };
    if (typeof win.scheduler?.yield === 'function') {
        return win.scheduler.yield();
    }
    return new Promise((resolve) => setTimeout(resolve, 0));
}
