import { test, expect } from '@fixtures/AcceptanceTest';
import { PayPalDataProvider } from '@services/PayPalDataProvider';
import { PayPalStoreSession } from '@services/PayPalStoreApi';

const sandboxCaptureAllowed = new PayPalDataProvider().get('SANDBOX', true);

test('SEC-17 Express rejects missing and unknown orders without signing the customer in', async ({
    TestDataService,
    StoreApiContext,
}) => {
    const customer = await TestDataService.createCustomer();
    const store = await PayPalStoreSession.open(StoreApiContext);

    const missing = await store.prepareCheckout();
    expect(missing.status).toBe(400);
    expect(missing.accountStatus, 'Express prepare must not sign a customer in').toBe(403);
    expect(missing.body).not.toContain(customer.email);

    const unknown = await store.prepareCheckout('UNKNOWNORDERID123');
    expect(unknown.status).toBe(404);
    expect(unknown.body).toContain('SWAG_PAYPAL__API_INVALID_RESOURCE_ID');
    expect(unknown.accountStatus).toBe(403);
    expect(unknown.body).not.toContain(customer.email);
});

test.describe('sandbox card capture', () => {
    // The card capture targets the sandbox API and throws in live mode.
    // eslint-disable-next-line playwright/no-skipped-test -- skipped only when PAYPAL_SANDBOX is disabled
    test.skip(!sandboxCaptureAllowed, 'Sandbox card capture is refused when PAYPAL_SANDBOX is disabled.');

    test('SEC-18 Express rejects captured card and unapproved orders and keeps the cart anonymous', async ({
        TestDataService,
        StoreApiContext,
        CaptureSandboxPayPalOrder,
    }) => {
        test.setTimeout(90_000);

        const paypalOrderId = await CaptureSandboxPayPalOrder()();
        const payerEmail = `express-${Date.now()}@example.com`;
        await TestDataService.createCustomer({
            email: payerEmail,
            guest: true,
        });

        const store = await PayPalStoreSession.open(StoreApiContext);
        const completed = await store.prepareCheckout(paypalOrderId);
        expect(completed.status).toBe(400);
        expect(completed.accountStatus).toBe(403);
        expect(completed.body).not.toContain(payerEmail);

        const product = await TestDataService.createBasicProduct();
        const lineItem = await store.addProductToCart(product.id);
        expect(lineItem.ok(), 'The cart should accept the product before Express creates an order').toBeTruthy();

        const created = await store.createExpressOrder();
        expect(created.ok(), 'The shop should still create an Express PayPal order from the cart').toBeTruthy();
        const createdBody = await created.json() as { token?: string };
        expect(createdBody.token, 'Express create-order should return the PayPal order id').toBeTruthy();

        const unapproved = await store.prepareCheckout(createdBody.token);
        expect(unapproved.status).toBe(400);
        expect(unapproved.accountStatus).toBe(403);
        expect(unapproved.body).not.toContain(payerEmail);
    });
});
