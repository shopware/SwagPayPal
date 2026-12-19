import { test } from '@fixtures/AcceptanceTest';

const CREATE_ORDER_URL = '**/paypal/create-order**';

test('SEPA direct debit with SDK v6 creates the PayPal order on the confirm page', { tag: ['@Storefront'] }, async ({
    ShopCustomer,
    StorefrontProductDetail,
    StorefrontCheckoutConfirm,
    TestDataService,
    Login,
    AddProductToCart,
    ProceedFromProductToCheckout,
    ConfirmTermsAndConditions,
    SelectPaymentOption,
    SelectShippingMethod,
    ReadPaymentMethodId,
}) => {
    // SEPA is only available for German billing addresses paying in euro
    const salesChannelId = TestDataService.defaultSalesChannel.id;
    const germany = await TestDataService.getCountry('DE');
    const euro = await TestDataService.getCurrency('EUR');
    await TestDataService.assignSalesChannelCountry(salesChannelId, germany.id);
    await TestDataService.assignSalesChannelCurrency(salesChannelId, euro.id);
    await TestDataService.assignSalesChannelPaymentMethod(salesChannelId, await ReadPaymentMethodId('swag_paypal_sepa')());
    await TestDataService.setSystemConfig({ 'SwagPayPal.settings.sdkV6Enabled': true });

    const salutation = await TestDataService.getSalutation('mr') as { id: string };
    const germanAddress = {
        firstName: 'John',
        lastName: 'Goldblum',
        street: 'Ebbinghoff 10',
        zipcode: '48624',
        city: 'Schöppingen',
        countryId: germany.id,
        salutationId: salutation.id,
    };
    const customer = await TestDataService.createCustomer({
        defaultBillingAddress: germanAddress,
        defaultShippingAddress: germanAddress,
    });
    const product = await TestDataService.createBasicProduct();

    await ShopCustomer.attemptsTo(Login(customer));
    const currencySwitch = await StorefrontProductDetail.page.request.post('checkout/configure', {
        form: { currencyId: euro.id },
    });
    ShopCustomer.expects(currencySwitch.ok()).toBeTruthy();

    await ShopCustomer.goesTo(StorefrontProductDetail.url(product));
    await ShopCustomer.attemptsTo(AddProductToCart(product));
    await ShopCustomer.attemptsTo(ProceedFromProductToCheckout());
    await ShopCustomer.attemptsTo(SelectPaymentOption('Sepa'));
    await ShopCustomer.attemptsTo(SelectShippingMethod('Standard'));
    await ShopCustomer.attemptsTo(ConfirmTermsAndConditions());

    const sepaButton = StorefrontCheckoutConfirm.page.locator('sepa-button[data-swag-paypal-checkout-sepa]');
    await ShopCustomer.expects(sepaButton).toBeVisible();

    const createOrderResponse = StorefrontCheckoutConfirm.page.waitForResponse(CREATE_ORDER_URL);
    await sepaButton.click();
    ShopCustomer.expects((await createOrderResponse).ok()).toBeTruthy();
});
