import { randomUUID } from 'node:crypto';
import { test, expect } from '@fixtures/AcceptanceTest';
import { readPayPalSetting } from '@services/PayPalSystemConfig';
import { openAdminUserClient, openViewerClient } from '@services/PayPalViewerClient';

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
    const merchantCart = 'api/paypal/v1/merchant-cart';
    const cartPath = `${merchantCart}/CART-${randomUUID().replaceAll('-', '')}`;
    const headers = { Authorization: 'Bearer not.a.jwt' };

    const missing = await request.post(merchantCart, { data: {} });
    const badToken = await request.post(merchantCart, { headers, data: {} });
    const getCart = await request.get(cartPath, { headers });
    const updateCart = await request.put(cartPath, { headers, data: {} });
    const checkout = await request.post(`${cartPath}/checkout`, { headers, data: {} });

    expect(missing.status()).toBe(401);
    expect(badToken.status()).toBe(401);
    expect(getCart.status()).toBe(401);
    expect(updateCart.status()).toBe(401);
    expect(checkout.status()).toBe(401);

    const { admin_username, admin_password } = AdminApiContext.options;
    const admin = await openAdminUserClient(request, admin_username, admin_password);

    try {
        const adminAsAgent = await admin.post(merchantCart, { data: {} });
        expect(adminAsAgent.status()).toBe(401);
    }
    finally {
        await admin.dispose();
    }
});

test('SEC-13 Storefront session cannot call PayPal admin routes', { tag: ['@Storefront'] }, async ({
    baseURL,
    ShopCustomer,
    StorefrontAccountLogin,
    TestDataService,
    Login,
}) => {
    const customer = await TestDataService.createCustomer();

    await ShopCustomer.attemptsTo(Login(customer));

    const response = await StorefrontAccountLogin.page.request.get(
        new URL('api/_action/paypal/webhook/status/null', baseURL).href,
    );
    const body = await response.text();

    expect([401, 403]).toContain(response.status());
    expect(body).not.toContain('webhookExecuteToken');
});
