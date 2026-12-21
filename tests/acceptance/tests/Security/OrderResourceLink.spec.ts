import { test, expect, waitForOrderVersion } from '@fixtures/AcceptanceTest';
import { readPayPalSetting } from '@services/PayPalSystemConfig';

function paypalActivityHost(sandbox: boolean): string {
    return sandbox ? 'sandbox.paypal.com' : 'www.paypal.com';
}
const RESOURCE_FIELD = 'swag_paypal_resource_id';

test('SEC-15 Order details open PayPal activity in a protected new tab only for orders with a resource ID', { tag: ['@Administration'] }, async ({
    ShopAdmin,
    AdminPage,
    AdminOrderDetail,
    AdminApiContext,
    TestDataService,
    ReadOrderTransactionState,
}) => {
    test.setTimeout(120_000);

    const host = paypalActivityHost(await readPayPalSetting(AdminApiContext, 'SwagPayPal.settings.sandbox') === true);
    const product = await TestDataService.createBasicProduct();
    const customer = await TestDataService.createCustomer();
    const resourceId = '5O190127TN364715T';
    const order = await TestDataService.createOrder([{ product, quantity: 1 }], customer);
    const transaction = await ReadOrderTransactionState(order.id)();
    await TestDataService.setTransactionCustomFields(transaction.id, {
        [RESOURCE_FIELD]: resourceId,
    });
    expect(await TestDataService.readTransactionCustomField(transaction.id, RESOURCE_FIELD)).toBe(resourceId);

    const plainOrder = await TestDataService.createOrder([{ product, quantity: 1 }], customer);

    const versionResponse = waitForOrderVersion(AdminPage, order.id);
    await ShopAdmin.goesTo(AdminOrderDetail.url(order.id, 'details'));
    expect((await versionResponse).ok()).toBeTruthy();

    const href = `https://${host}/activity/payment/${resourceId}`;
    await ShopAdmin.expects(AdminOrderDetail.payPalCarrierLink).toBeVisible();
    await ShopAdmin.expects(AdminOrderDetail.payPalCarrierLink).toHaveAttribute('href', href);
    await ShopAdmin.expects(AdminOrderDetail.payPalCarrierLink).toHaveAttribute('target', '_blank');
    await ShopAdmin.expects(AdminOrderDetail.payPalCarrierLink).toHaveAttribute('rel', /(?:^|\s)noopener(?:\s|$)/i);
    await ShopAdmin.expects(AdminOrderDetail.payPalCarrierLink).toHaveAttribute('rel', /(?:^|\s)noreferrer(?:\s|$)/i);

    const plainVersionResponse = waitForOrderVersion(AdminPage, plainOrder.id);
    await ShopAdmin.goesTo(AdminOrderDetail.url(plainOrder.id, 'details'));
    expect((await plainVersionResponse).ok()).toBeTruthy();
    await ShopAdmin.expects(AdminOrderDetail.shippingAddressCard).toBeVisible();
    await ShopAdmin.expects(AdminOrderDetail.payPalCarrierBlock).toHaveCount(0);
});
