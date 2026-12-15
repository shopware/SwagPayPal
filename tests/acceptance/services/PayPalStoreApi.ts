import { request } from '@playwright/test';
import type { APIRequestContext, APIResponse } from '@shopware-ag/acceptance-test-suite';

type StoreUser = {
    email: string
    password: string
};

type ExpressPrepareCheckout = {
    status: number
    body: string
    accountStatus: number
};

/**
 * Store API session for one sales-channel access key.
 *
 * The acceptance suite's StoreApiContext does this for the default channel, and it is not a public export, so a second channel cannot reuse that fixture.
 * This session follows the same JSON headers, base path, and login body, and keeps the context token Shopware returns.
 */
export class PayPalStoreSession {
    private constructor(
        private readonly store: APIRequestContext,
        private token?: string,
    ) {
    }

    static async open(accessKey: string): Promise<PayPalStoreSession> {
        const store = await PayPalStoreSession.createContext(accessKey);
        const context = await store.get('context');
        if (!context.ok()) {
            await store.dispose();
            throw new Error(`Could not open a store context, HTTP ${context.status()}.`);
        }

        return new PayPalStoreSession(store, context.headers()['sw-context-token']);
    }

    static async anonymous(accessKey: string): Promise<PayPalStoreSession> {
        return new PayPalStoreSession(await PayPalStoreSession.createContext(accessKey));
    }

    static async login(accessKey: string, user: StoreUser): Promise<PayPalStoreSession> {
        const guest = await PayPalStoreSession.open(accessKey);

        try {
            const store = await PayPalStoreSession.createContext(accessKey, guest.token);
            const response = await store.post('account/login', {
                data: {
                    email: user.email,
                    username: user.email,
                    password: user.password,
                },
            });
            if (!response.ok()) {
                const detail = (await response.text()).slice(0, 180);
                await store.dispose();
                throw new Error(`Store customer login failed with HTTP ${response.status()}: ${detail}`);
            }

            const token = response.headers()['sw-context-token'];
            if (!token) {
                await store.dispose();
                throw new Error('Store customer login did not return a context token.');
            }

            return new PayPalStoreSession(store, token);
        }
        finally {
            await guest.store.dispose();
        }
    }

    static async withToken(accessKey: string, contextToken: string | undefined): Promise<PayPalStoreSession> {
        if (!contextToken) {
            throw new Error('A store context token is required.');
        }

        return new PayPalStoreSession(await PayPalStoreSession.createContext(accessKey, contextToken), contextToken);
    }

    get contextToken(): string | undefined {
        return this.token;
    }

    get(path: string): Promise<APIResponse> {
        return this.store.get(path, this.requestOptions());
    }

    addProductToCart(productId: string, quantity = 1): Promise<APIResponse> {
        return this.post('checkout/cart/line-item', {
            items: [
                {
                    type: 'product',
                    referencedId: productId,
                    quantity,
                },
            ],
        });
    }

    createExpressOrder(): Promise<APIResponse> {
        return this.post('paypal/express/create-order', {});
    }

    puiPaymentInstructions(transactionId: string): Promise<APIResponse> {
        return this.get(`paypal/pui/payment-instructions/${transactionId}`);
    }

    async prepareCheckout(paypalOrderId?: string): Promise<ExpressPrepareCheckout> {
        const response = await this.post(
            'paypal/express/prepare-checkout',
            paypalOrderId === undefined ? {} : { token: paypalOrderId },
        );
        const body = await response.text();
        const account = await this.get('account/customer');

        return {
            status: response.status(),
            body,
            accountStatus: account.status(),
        };
    }

    async post(path: string, data?: unknown): Promise<APIResponse> {
        const response = await this.store.post(path, {
            ...this.requestOptions(),
            data,
        });
        const nextToken = response.headers()['sw-context-token'];
        if (nextToken) {
            this.token = nextToken;
        }

        return response;
    }

    private static createContext(accessKey: string, contextToken?: string): Promise<APIRequestContext> {
        const appUrl = process.env['APP_URL'] ?? 'http://localhost:8000/';

        return request.newContext({
            baseURL: `${appUrl.replace(/\/+$/, '')}/store-api/`,
            extraHTTPHeaders: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'sw-access-key': accessKey,
                ...(contextToken ? { 'sw-context-token': contextToken } : {}),
            },
        });
    }

    private requestOptions(): { headers?: Record<string, string> } {
        if (!this.token) {
            return {};
        }

        return {
            headers: {
                'sw-context-token': this.token,
            },
        };
    }
}
