import CookieStorageHelper from 'src/helper/storage/cookie-storage.helper';
import type { SwagPaypalBaseOptions } from '../base/swag-paypal.base';
import { RequestHelper } from './request.helper';

type ScriptConfig = { available: boolean }
    & Partial<Pick<SwagPaypalBaseOptions, 'clientId' | 'merchantPayerId' | 'environment' | 'partnerAttributionId'>>;

/**
 * Cacheable pages carry the configured environment's values, so a test session fetches its own from an uncached route
 */
export class TestSessionHelper {
    /**
     * Set by core in a test session, only a hint: the route decides from the session
     */
    private static readonly MARKER_COOKIE = 'sw-test-session';

    private static config: Promise<ScriptConfig> | null = null;

    /**
     * Resolves to false if PayPal isn't available in the test session
     */
    public static async applyScriptConfig(options: SwagPaypalBaseOptions): Promise<boolean> {
        if (!options.scriptConfigUrl || !CookieStorageHelper.getItem(this.MARKER_COOKIE)) {
            return true;
        }

        this.config ??= RequestHelper.fetch(options.scriptConfigUrl)
            .then((response) => (response.ok ? response.json() as Promise<ScriptConfig> : { available: false }))
            // without the values for the sandbox, PayPal stays hidden
            .catch(() => ({ available: false }));

        const { available, ...values } = await this.config;
        Object.assign(options, values);

        return available;
    }
}
