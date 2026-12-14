import type { APIRequestContext } from '@shopware-ag/acceptance-test-suite';
import { test, expect } from '@fixtures/AcceptanceTest';
import { captureSandboxCardOrder } from '@services/PayPalSandboxOrder';
import {
    addProductToStoreCart,
    getStore,
    openStoreContext,
    postStore,
    readSalesChannel,
} from '@services/PayPalStoreApi';
import { setTransactionCustomFields } from '@services/PayPalTransaction';

async function rejectPrepare(
    request: APIRequestContext,
    accessKey: string,
    contextToken: string,
    paypalOrderId: string | undefined,
    allowedStatus: number[],
): Promise<string> {
    const response = await postStore(
        request,
        accessKey,
        contextToken,
        'paypal/express/prepare-checkout',
        paypalOrderId === undefined ? {} : { token: paypalOrderId },
    );
    expect(allowedStatus).toContain(response.status());

    const body = await response.text();
    const account = await getStore(
        request,
        accessKey,
        response.headers()['sw-context-token'] ?? contextToken,
        'account/customer',
    );
    expect(account.status(), 'Express prepare must not sign a customer in').toBe(403);

    return body;
}

test('Express Checkout rejects a missing or unknown PayPal order', async ({
    request,
    AdminApiContext,
    TestDataService,
}) => {
    test.setTimeout(90_000);

    const salesChannel = await readSalesChannel(AdminApiContext, TestDataService.defaultSalesChannel.id);
    const accessKey = salesChannel.accessKey;
    const customer = await TestDataService.createCustomer();
    const contextToken = await openStoreContext(request, accessKey);

    const missing = await rejectPrepare(request, accessKey, contextToken, undefined, [400]);
    expect(missing).not.toContain(customer.email);

    const unknown = await rejectPrepare(request, accessKey, contextToken, 'UNKNOWNORDERID123', [400, 404]);
    expect(unknown).not.toContain(customer.email);
});

test('Express Checkout rejects a completed PayPal order', async ({
    request,
    AdminApiContext,
    TestDataService,
    ReadOrderTransactionState,
}) => {
    test.setTimeout(90_000);

    const salesChannel = await readSalesChannel(AdminApiContext, TestDataService.defaultSalesChannel.id);
    const accessKey = salesChannel.accessKey;
    const captured = await captureSandboxCardOrder(request, AdminApiContext);
    const payerEmail = captured.payerEmail ?? `express-${Date.now()}@example.com`;
    await TestDataService.createCustomer({
        email: payerEmail,
        guest: true,
    });

    const contextToken = await openStoreContext(request, accessKey);
    const completed = await rejectPrepare(request, accessKey, contextToken, captured.id, [400]);
    expect(completed).toContain('PAYPAL_ORDER_WRONG_STATE');
    expect(completed).not.toContain(payerEmail);

    const product = await TestDataService.createBasicProduct();
    const customer = await TestDataService.createCustomer();
    const order = await TestDataService.createOrder([{ product, quantity: 1 }], customer);
    const transaction = await ReadOrderTransactionState(order.id)();
    await setTransactionCustomFields(AdminApiContext, transaction.id, {
        swag_paypal_order_id: captured.id,
    });

    const reserved = await rejectPrepare(request, accessKey, contextToken, captured.id, [400]);
    expect(reserved).toMatch(/PAYPAL_ORDER_WRONG_STATE|PAYPAL_ORDER_ALREADY_USED/);
    expect((await ReadOrderTransactionState(order.id)()).technicalName).toBe(transaction.technicalName);

    const cartToken = await addProductToStoreCart(request, accessKey, contextToken, product.id);
    const created = await postStore(request, accessKey, cartToken, 'paypal/express/create-order', {});
    expect(created.ok(), 'The shop should still create an Express PayPal order from the cart').toBeTruthy();
    const createdBody = await created.json() as { token?: string };
    expect(createdBody.token, 'Express create-order should return the PayPal order id').toBeTruthy();

    const unapproved = await rejectPrepare(request, accessKey, cartToken, createdBody.token, [400]);
    expect(unapproved).not.toContain(customer.email);
});
