import { test } from '@fixtures/AcceptanceTest';
import { setTransactionCustomFields } from '@services/PayPalTransaction';

const HTML_RESOURCE_ID = '"><img src=x onerror=alert(1)>';

test('The customer account does not show the PayPal resource id', { tag: ['@Storefront'] }, async ({
    ShopCustomer,
    StorefrontAccountOrder,
    TestDataService,
    Login,
    ReadOrderTransactionState,
    AdminApiContext,
}) => {
    const product = await TestDataService.createBasicProduct();
    const customer = await TestDataService.createCustomer();
    const order = await TestDataService.createOrder([{ product, quantity: 1 }], customer);
    const transaction = await ReadOrderTransactionState(order.id)();

    await setTransactionCustomFields(AdminApiContext, transaction.id, {
        swag_paypal_resource_id: HTML_RESOURCE_ID,
    });

    StorefrontAccountOrder.page.on('dialog', (dialog) => {
        throw new Error(`The account order page ran a script from the PayPal resource id: ${dialog.message()}`);
    });

    await ShopCustomer.attemptsTo(Login(customer));
    await ShopCustomer.goesTo(StorefrontAccountOrder.url());
    await ShopCustomer.expects(StorefrontAccountOrder.page.getByText(order.orderNumber).first()).toBeVisible();
    await ShopCustomer.expects(StorefrontAccountOrder.page.getByText(HTML_RESOURCE_ID, { exact: false })).toHaveCount(0);
    await ShopCustomer.expects(StorefrontAccountOrder.page.locator('img[src="x"]')).toHaveCount(0);
});
