import { test } from '@playwright/test';

/**
 * Shop root (`APP_URL`) from the Playwright project base URL.
 *
 * A storefront `page.request` is based at the sales-channel domain, so a relative admin path stays on that domain.
 * Callers use this root to send the storefront session to a shop admin route.
 */
export function shopBaseUrl(): string {
    const baseURL = test.info().project.use.baseURL;
    if (!baseURL) {
        throw new Error('APP_URL is required so this request reaches the shop admin route.');
    }

    return baseURL;
}
