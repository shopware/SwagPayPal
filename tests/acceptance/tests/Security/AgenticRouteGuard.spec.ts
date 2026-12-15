import { randomBytes, randomUUID } from 'node:crypto';
import { test, expect } from '@fixtures/AcceptanceTest';
import { readPayPalSetting } from '@services/PayPalSystemConfig';

function unsignedJwt(salesChannelId: string): string {
    const encode = (value: unknown) => Buffer.from(JSON.stringify(value)).toString('base64url');
    const now = Math.floor(Date.now() / 1000);

    return `${encode({ alg: 'none', typ: 'JWT' })}.${encode({
        iss: 'paypal.com',
        sub: salesChannelId,
        iat: now,
        exp: now + 300,
    })}.${encode('not-a-signature')}`;
}

function adminCredential(name: 'SHOPWARE_ADMIN_USERNAME' | 'SHOPWARE_ADMIN_PASSWORD'): string {
    const value = process.env[name];
    if (!value) {
        throw new Error(`${name} is required.`);
    }

    return value;
}

function merchantKeyFor(sandbox: boolean): string {
    return sandbox
        ? 'SwagPayPal.settings.merchantPayerIdSandbox'
        : 'SwagPayPal.settings.merchantPayerId';
}

async function paypalPaymentStaysActive(AdminApiContext: FixtureTypes['AdminApiContext']): Promise<boolean> {
    const response = await AdminApiContext.post('search/payment-method', {
        data: {
            limit: 5,
            filter: [
                {
                    type: 'contains',
                    field: 'handlerIdentifier',
                    value: 'PayPalPaymentHandler',
                },
            ],
        },
    });
    expect(response.ok(), 'Should read the PayPal payment method').toBeTruthy();

    const json = await response.json() as { data: { active?: boolean }[] };

    return json.data.some(method => method.active === true);
}

test('Agentic cart routes reject credentials that are not a PayPal agent', async ({
    request,
    AdminApiContext,
}) => {
    const merchantKey = merchantKeyFor(await readPayPalSetting(AdminApiContext, 'SwagPayPal.settings.sandbox') === true);
    const merchantBefore = await readPayPalSetting(AdminApiContext, merchantKey);
    const activeBefore = await paypalPaymentStaysActive(AdminApiContext);
    const cartToken = `CART-${randomBytes(16).toString('hex')}`;
    const badBearer = { Authorization: 'Bearer not.a.jwt' };

    const getCart = await request.get(`api/paypal/v1/merchant-cart/${cartToken}`, { headers: badBearer });
    const updateCart = await request.put(`api/paypal/v1/merchant-cart/${cartToken}`, {
        headers: badBearer,
        data: {},
    });
    const checkout = await request.post(`api/paypal/v1/merchant-cart/${cartToken}/checkout`, {
        headers: badBearer,
        data: {},
    });

    expect(getCart.status()).toBe(401);
    expect(updateCart.status()).toBe(401);
    expect(checkout.status()).toBe(401);

    const agentToken = unsignedJwt(randomUUID().replaceAll('-', ''));
    const firstAgent = await request.post('api/paypal/v1/merchant-cart', {
        headers: { Authorization: `Bearer ${agentToken}` },
        data: {},
    });
    const secondAgent = await request.post('api/paypal/v1/merchant-cart', {
        headers: { Authorization: `Bearer ${agentToken}` },
        data: {},
    });
    expect(firstAgent.status()).toBe(401);
    expect(secondAgent.status()).toBe(401);

    const adminLogin = await request.post('api/oauth/token', {
        data: {
            grant_type: 'password',
            client_id: 'administration',
            scope: 'write',
            username: adminCredential('SHOPWARE_ADMIN_USERNAME'),
            password: adminCredential('SHOPWARE_ADMIN_PASSWORD'),
        },
    });
    expect(adminLogin.ok(), 'The shop admin login should be available for this check').toBeTruthy();
    const adminJson = await adminLogin.json() as { access_token?: string };
    expect(adminJson.access_token).toBeTruthy();

    const adminAsAgent = await request.post('api/paypal/v1/merchant-cart', {
        headers: { Authorization: `Bearer ${adminJson.access_token ?? ''}` },
        data: {},
    });
    expect(adminAsAgent.status()).toBe(401);

    expect(await readPayPalSetting(AdminApiContext, merchantKey)).toBe(merchantBefore);
    expect(await paypalPaymentStaysActive(AdminApiContext)).toBe(activeBefore);
});
