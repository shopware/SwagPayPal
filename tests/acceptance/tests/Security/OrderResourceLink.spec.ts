import { test, expect, waitForOrderVersion } from '@fixtures/AcceptanceTest';
import { readPayPalSetting } from '@services/PayPalSystemConfig';

function paypalActivityHost(sandbox: boolean): string {
    return sandbox ? 'sandbox.paypal.com' : 'www.paypal.com';
}
const RESOURCE_FIELD = 'swag_paypal_resource_id';

test('The order details screen links a PayPal resource id to PayPal in a new tab, and an order without one shows no carrier link', { tag: ['@Administration'] }, async ({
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
    await ShopAdmin.expects(AdminOrderDetail.payPalCarrierInput).toHaveAttribute('placeholder', /not set|nicht festgelegt/);
    await ShopAdmin.expects(AdminOrderDetail.payPalCarrierDescription).toContainText(/change the carrier|Versanddienstleister/i);
    await ShopAdmin.expects(AdminOrderDetail.payPalCarrierDescription).not.toContainText(resourceId);

    await ShopAdmin.goesTo(AdminOrderDetail.url(plainOrder.id, 'details'));
    await ShopAdmin.expects(AdminOrderDetail.shippingAddressCard).toBeVisible();
    await ShopAdmin.expects(AdminOrderDetail.payPalCarrierDescription).toHaveCount(0);
    await ShopAdmin.expects(AdminOrderDetail.payPalCarrierBlock).toHaveCount(0);
});
