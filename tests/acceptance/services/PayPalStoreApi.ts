import type { APIResponse } from '@shopware-ag/acceptance-test-suite';

type ExpressPrepareCheckout = {
    status: number
    body: string
    accountStatus: number
};

// Keep the Express cart local to the test without changing the worker's ATS context.
export class PayPalStoreSession {
    private constructor(
        private readonly store: FixtureTypes['StoreApiContext'],
        private token: string,
    ) {
    }

    static async open(store: FixtureTypes['StoreApiContext']): Promise<PayPalStoreSession> {
        const context = await store.get('context');
        const token = context.headers()['sw-context-token'];
        if (!context.ok() || !token) {
            throw new Error(`Could not open a store context, HTTP ${context.status()}.`);
        }

        return new PayPalStoreSession(store, token);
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

    async prepareCheckout(paypalOrderId?: string): Promise<ExpressPrepareCheckout> {
        const response = await this.post(
            'paypal/express/prepare-checkout',
            paypalOrderId === undefined ? {} : { token: paypalOrderId },
        );
        const body = await response.text();
        const account = await this.store.get('account/customer', { headers: { 'sw-context-token': this.token } });

        return {
            status: response.status(),
            body,
            accountStatus: account.status(),
        };
    }

    private async post(path: string, data: unknown): Promise<APIResponse> {
        const response = await this.store.post(path, {
            headers: { 'sw-context-token': this.token },
            data,
        });
        const nextToken = response.headers()['sw-context-token'];
        if (nextToken) {
            this.token = nextToken;
        }

        return response;
    }
}
