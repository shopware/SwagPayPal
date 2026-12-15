import { test, expect } from '@fixtures/AcceptanceTest';
import { PayPalDataProvider } from '@services/PayPalDataProvider';
import { PayPalStoreSession } from '@services/PayPalStoreApi';

const sandboxCaptureAllowed = new PayPalDataProvider().get('SANDBOX', true);

test('Express prepare-checkout rejects a missing or unknown PayPal order without signing a customer in or returning their email', async ({
    TestDataService,
}) => {
    const accessKey = await TestDataService.readDefaultStoreAccessKey();
    const customer = await TestDataService.createCustomer();
    const store = await PayPalStoreSession.open(accessKey);

    const missing = await store.prepareCheckout();
    expect(missing.status).toBe(400);
    expect(missing.accountStatus, 'Express prepare must not sign a customer in').toBe(403);
    expect(missing.body).not.toContain(customer.email);

    const unknown = await store.prepareCheckout('UNKNOWNORDERID123');
    expect([400, 404]).toContain(unknown.status);
    expect(unknown.accountStatus).toBe(403);
    expect(unknown.body).not.toContain(customer.email);
});

test.describe('sandbox card capture', () => {
    // The card capture targets the sandbox API and throws in live mode.
    // eslint-disable-next-line playwright/no-skipped-test -- skipped only when PAYPAL_SANDBOX is disabled
    test.skip(!sandboxCaptureAllowed, 'Sandbox card capture is refused when PAYPAL_SANDBOX is disabled.');

    test('Express prepare-checkout rejects a captured, already stored, or unapproved PayPal order without signing a customer in, leaves the transaction unchanged, and still creates an order from the cart', async ({
        TestDataService,
        ReadOrderTransactionState,
        CaptureSandboxPayPalOrder,
    }) => {
        test.setTimeout(90_000);

        const accessKey = await TestDataService.readDefaultStoreAccessKey();
        const paypalOrderId = await CaptureSandboxPayPalOrder()();
        const payerEmail = `express-${Date.now()}@example.com`;
        await TestDataService.createCustomer({
            email: payerEmail,
            guest: true,
        });

        const store = await PayPalStoreSession.open(accessKey);
        const completed = await store.prepareCheckout(paypalOrderId);
        expect(completed.status).toBe(400);
        expect(completed.accountStatus).toBe(403);
        expect(completed.body).not.toContain(payerEmail);
        expect(completed.body).toContain('PAYPAL_ORDER_WRONG_STATE');

        const product = await TestDataService.createBasicProduct();
        const customer = await TestDataService.createCustomer();
        const order = await TestDataService.createOrder([{ product, quantity: 1 }], customer);
        const transaction = await ReadOrderTransactionState(order.id)();
        await TestDataService.setTransactionCustomFields(transaction.id, {
            swag_paypal_order_id: paypalOrderId,
        });

        const reserved = await store.prepareCheckout(paypalOrderId);
        expect(reserved.status).toBe(400);
        expect(reserved.accountStatus).toBe(403);
        expect(reserved.body).not.toContain(payerEmail);
        expect(reserved.body).toMatch(/PAYPAL_ORDER_WRONG_STATE|PAYPAL_ORDER_ALREADY_USED/);
        expect((await ReadOrderTransactionState(order.id)()).technicalName).toBe(transaction.technicalName);

        const lineItem = await store.addProductToCart(product.id);
        expect(lineItem.ok(), 'The cart should accept the product before Express creates an order').toBeTruthy();

        const created = await store.createExpressOrder();
        expect(created.ok(), 'The shop should still create an Express PayPal order from the cart').toBeTruthy();
        const createdBody = await created.json() as { token?: string };
        expect(createdBody.token, 'Express create-order should return the PayPal order id').toBeTruthy();

        const unapproved = await store.prepareCheckout(createdBody.token);
        expect(unapproved.status).toBe(400);
        expect(unapproved.accountStatus).toBe(403);
        expect(unapproved.body).not.toContain(customer.email);
    });
});
