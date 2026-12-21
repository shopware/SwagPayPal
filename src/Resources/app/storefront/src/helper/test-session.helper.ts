import CookieStorageHelper from 'src/helper/storage/cookie-storage.helper';
import { RequestHelper } from './request.helper';

export type ScriptConfig =
    | { available: false }
    | {
        available: true;
        clientId: string;
        merchantPayerId: string;
        environment: 'production' | 'sandbox';
        partnerAttributionId: string;
    };

type ScriptConfigOptions = {
    scriptConfigUrl?: string | null;
    clientId: string | null;
    merchantPayerId: string | null;
    environment?: 'production' | 'sandbox';
    partnerAttributionId: string;
};

/**
 * Cacheable pages carry the configured environment's values, so a test session fetches its own from an uncached route
 */
export class TestSessionHelper {
    /**
     * Set by core in a test session, only a hint: the route decides from the session
     */
    private static readonly MARKER_COOKIE = 'sw-test-session';

    private static configs: Record<string, Promise<ScriptConfig>> = {};

    public static isTestSession(): boolean {
        return Boolean(CookieStorageHelper.getItem(this.MARKER_COOKIE));
    }

    /**
     * Resolves to false if PayPal isn't available in the test session
     */
    public static async applyScriptConfig(options: ScriptConfigOptions): Promise<boolean> {
        const config = await this.loadScriptConfig(options.scriptConfigUrl);
        if (config === null) {
            return true;
        }

        if (!config.available) {
            return false;
        }

        options.clientId = config.clientId;
        options.merchantPayerId = config.merchantPayerId;
        options.environment = config.environment;
        options.partnerAttributionId = config.partnerAttributionId;

        return true;
    }

    /**
     * Resolves to null outside a test session, where the values of the page apply
     */
    private static loadScriptConfig(url: string | null | undefined): Promise<ScriptConfig | null> {
        if (!url || !this.isTestSession()) {
            return Promise.resolve(null);
        }

        this.configs[url] ??= RequestHelper.fetch(url)
            .then((response) => (response.ok ? response.json() as Promise<ScriptConfig> : { available: false as const }))
            // without the values for the sandbox, PayPal stays hidden
            .catch(() => ({ available: false as const }));

        return this.configs[url];
    }
}
