import { test, expect } from '@fixtures/AcceptanceTest';
import { readPayPalSetting } from '@services/PayPalSystemConfig';
import { readTransactionCustomField, setTransactionCustomFields } from '@services/PayPalTransaction';

function paypalActivityHost(sandbox: boolean): string {
    return sandbox ? 'sandbox.paypal.com' : 'www.paypal.com';
}
const HTML_RESOURCE_ID = '"><img src=x onerror=alert(1)>';

const RESOURCE_FIELD = 'swag_paypal_resource_id';

test('The order screen links only a safe PayPal resource id', { tag: ['@Administration'] }, async ({
    ShopAdmin,
    AdminOrderDetail,
    AdminApiContext,
    TestDataService,
    ReadOrderTransactionState,
}) => {
    test.setTimeout(120_000);

    const host = paypalActivityHost(await readPayPalSetting(AdminApiContext, 'SwagPayPal.settings.sandbox') === true);
    const product = await TestDataService.createBasicProduct();
    const customer = await TestDataService.createCustomer();
    const examples = [
        { resourceId: '5O190127TN364715T', linked: true },
        { resourceId: 'A'.repeat(64), linked: true },
        { resourceId: 'B'.repeat(65), linked: false },
        { resourceId: 'ABC DEF', linked: false },
        { resourceId: HTML_RESOURCE_ID, linked: false },
    ];

    AdminOrderDetail.page.on('dialog', (dialog) => {
        throw new Error(`The order screen ran a script from the PayPal resource id: ${dialog.message()}`);
    });

    const orders: { resourceId: string, linked: boolean, orderId: string, transactionId: string }[] = [];
    for (const example of examples) {
        const order = await TestDataService.createOrder([{ product, quantity: 1 }], customer);
        const transaction = await ReadOrderTransactionState(order.id)();
        await setTransactionCustomFields(AdminApiContext, transaction.id, {
            [RESOURCE_FIELD]: example.resourceId,
        });
        orders.push({ ...example, orderId: order.id, transactionId: transaction.id });
    }

    const plainOrder = await TestDataService.createOrder([{ product, quantity: 1 }], customer);
    const htmlTransactionId = orders.find(order => order.resourceId === HTML_RESOURCE_ID)?.transactionId ?? '';
    expect(await readTransactionCustomField(AdminApiContext, htmlTransactionId, RESOURCE_FIELD)).toBe(HTML_RESOURCE_ID);

    for (const example of orders.filter(order => !order.linked)) {
        await ShopAdmin.goesTo(AdminOrderDetail.url(example.orderId));
        await AdminOrderDetail.page.getByRole('tab', { name: 'Details' }).click();
        await ShopAdmin.expects(AdminOrderDetail.payPalCarrierLink).toHaveCount(0);
        await ShopAdmin.expects(AdminOrderDetail.payPalCarrierDescription.locator('img')).toHaveCount(0);
        await ShopAdmin.expects(AdminOrderDetail.page.getByText('onerror')).toHaveCount(0);
    }

    for (const example of orders.filter(order => order.linked)) {
        await ShopAdmin.goesTo(AdminOrderDetail.url(example.orderId));
        await AdminOrderDetail.page.getByRole('tab', { name: 'Details' }).click();
        const href = `https://${host}/activity/payment/${example.resourceId}`;
        await ShopAdmin.expects(AdminOrderDetail.payPalCarrierLink).toBeVisible();
        await ShopAdmin.expects(AdminOrderDetail.payPalCarrierLink).toHaveAttribute('href', href);
        await ShopAdmin.expects(AdminOrderDetail.payPalCarrierLink).toHaveAttribute('target', '_blank');
        await ShopAdmin.expects(AdminOrderDetail.payPalCarrierLink).toHaveAttribute('rel', /noopener/);
        await ShopAdmin.expects(AdminOrderDetail.payPalCarrierLink).toHaveAttribute('rel', /noreferrer/);
        await ShopAdmin.expects(AdminOrderDetail.payPalCarrierBlock).toContainText(/not set|nicht festgelegt/);
        await ShopAdmin.expects(AdminOrderDetail.payPalCarrierDescription).toContainText(/change the carrier|Versanddienstleister/i);
        await ShopAdmin.expects(AdminOrderDetail.payPalCarrierDescription).not.toContainText(example.resourceId);
    }

    await ShopAdmin.goesTo(AdminOrderDetail.url(plainOrder.id));
    await AdminOrderDetail.page.getByRole('tab', { name: 'Details' }).click();
    await ShopAdmin.expects(AdminOrderDetail.payPalCarrierDescription).toHaveCount(0);
});
