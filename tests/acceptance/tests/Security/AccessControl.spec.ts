import { randomUUID } from 'node:crypto';
import { test, expect } from '@fixtures/AcceptanceTest';
import { requestMerchantCartCheckout, requestMerchantCartTwice, requestMerchantCartWithoutPayPalAgent, unsignedPayPalAgentJwt } from '@services/PayPalAgentCart';
import { isPayPalPaymentActive } from '@services/PayPalPaymentMethod';
import { readMerchantPayerId, readPayPalSetting } from '@services/PayPalSystemConfig';
import { openViewerClient } from '@services/PayPalViewerClient';
import { shopBaseUrl } from '@services/ShopBaseUrl';

test('SEC-01 A PayPal viewer cannot save settings', async ({
    TestDataService,
    request,
}) => {
    const viewer = await openViewerClient(TestDataService, request);
    const liveSecretBefore = await readPayPalSetting(TestDataService.AdminApiClient, 'SwagPayPal.settings.clientSecret');
    const sandboxSecretBefore = await readPayPalSetting(TestDataService.AdminApiClient, 'SwagPayPal.settings.clientSecretSandbox');

    try {
        const response = await viewer.post('api/_action/paypal/save-settings', {
            data: {
                null: {
                    'SwagPayPal.settings.clientSecret': 'viewer-must-not-write-this',
                    'SwagPayPal.settings.clientSecretSandbox': 'viewer-must-not-write-this',
                },
            },
        });

        expect(response.status()).toBe(403);
        expect(await readPayPalSetting(TestDataService.AdminApiClient, 'SwagPayPal.settings.clientSecret') === liveSecretBefore, 'Live client secret must stay unchanged').toBe(true);
        expect(await readPayPalSetting(TestDataService.AdminApiClient, 'SwagPayPal.settings.clientSecretSandbox') === sandboxSecretBefore, 'Sandbox client secret must stay unchanged').toBe(true);
    }
    finally {
        await viewer.dispose();
    }
});

test('SEC-10 A PayPal viewer cannot register or delete the webhook', async ({
    TestDataService,
    request,
}) => {
    const viewer = await openViewerClient(TestDataService, request);
    const webhookIdBefore = await readPayPalSetting(TestDataService.AdminApiClient, 'SwagPayPal.settings.webhookId');

    try {
        const registerResponse = await viewer.post('api/_action/paypal/webhook/register/null');
        const deregisterResponse = await viewer.delete('api/_action/paypal/webhook/deregister/null');

        expect(registerResponse.status()).toBe(403);
        expect(deregisterResponse.status()).toBe(403);
        expect(await readPayPalSetting(TestDataService.AdminApiClient, 'SwagPayPal.settings.webhookId') === webhookIdBefore, 'Webhook id must stay unchanged').toBe(true);
    }
    finally {
        await viewer.dispose();
    }
});

test('SEC-08 Agent route rejects a missing or bad bearer token', async ({
    request,
    AdminApiContext,
}) => {
    const sandboxSetting: unknown = await readPayPalSetting(AdminApiContext, 'SwagPayPal.settings.sandbox');
    const sandboxEnabled = sandboxSetting === true;
    const merchantBefore: unknown = await readMerchantPayerId(AdminApiContext, sandboxEnabled);
    const paymentActive: unknown = await isPayPalPaymentActive(AdminApiContext);
    const activeBefore = paymentActive === true;
    const cartToken = `CART-${randomUUID().replaceAll('-', '')}`;
    const missing = await requestMerchantCartWithoutPayPalAgent(request, { case: 'missing' });
    const badToken = await requestMerchantCartWithoutPayPalAgent(request, { case: 'badToken' });
    const getCart = await requestMerchantCartWithoutPayPalAgent(request, { case: 'get', cartToken });
    const updateCart = await requestMerchantCartWithoutPayPalAgent(request, { case: 'update', cartToken });
    const checkout = await requestMerchantCartCheckout(request, cartToken);

    expect(missing.status()).toBe(401);
    expect(badToken.status()).toBe(401);
    expect(getCart.status()).toBe(401);
    expect(updateCart.status()).toBe(401);
    expect(checkout.status()).toBe(401);

    const repeated = await requestMerchantCartTwice(request, unsignedPayPalAgentJwt(randomUUID().replaceAll('-', '')));
    expect(repeated.first.status()).toBe(401);
    expect(repeated.second.status()).toBe(401);

    const adminToken = await (AdminApiContext.constructor as unknown as {
        authenticateWithUserPassword: (
            context: typeof AdminApiContext.context,
            options: typeof AdminApiContext.options,
        ) => Promise<string>
    }).authenticateWithUserPassword(AdminApiContext.context, AdminApiContext.options);

    const adminAsAgent = await request.post('api/paypal/v1/merchant-cart', {
        headers: { Authorization: `Bearer ${adminToken}` },
        data: {},
    });
    expect(adminAsAgent.status()).toBe(401);
    expect(await readMerchantPayerId(AdminApiContext, sandboxEnabled)).toBe(merchantBefore);
    expect(await isPayPalPaymentActive(AdminApiContext)).toBe(activeBefore);
});

test('SEC-13 Storefront session cannot call PayPal admin routes', { tag: ['@Storefront'] }, async ({
    ShopCustomer,
    StorefrontAccountLogin,
    TestDataService,
    Login,
}) => {
    const customer = await TestDataService.createCustomer();

    await ShopCustomer.attemptsTo(Login(customer));

    const response = await StorefrontAccountLogin.page.request.get(
        new URL('api/_action/paypal/webhook/status/null', shopBaseUrl()).href,
    );
    const body = await response.text();

    expect([401, 403]).toContain(response.status());
    expect(body).not.toContain('webhookExecuteToken');
});
