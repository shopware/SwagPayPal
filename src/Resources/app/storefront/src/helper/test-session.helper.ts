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

/**
 * The HTTP cache shares pages between test sessions and other visitors, so cacheable pages carry the PayPal script
 * values of the configured environment. Test orders are paid in the sandbox, so in a test session the scripts load
 * the values from the `frontend.paypal.script_config` route, which is never cached.
 */
export class TestSessionHelper {
    /**
     * The name of the cookie core sets during a test session. It is only a hint, the route decides from the session.
     */
    private static readonly MARKER_COOKIE = 'sw-test-session';

    private static configs: Record<string, Promise<ScriptConfig>> = {};

    public static isTestSession(): boolean {
        return Boolean(CookieStorageHelper.getItem(this.MARKER_COOKIE));
    }

    /**
     * Resolves to null outside a test session, where the values of the page apply
     */
    public static loadScriptConfig(url: string | null | undefined): Promise<ScriptConfig | null> {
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
