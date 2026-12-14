import { randomUUID } from 'node:crypto';
import type { APIRequestContext } from '@shopware-ag/acceptance-test-suite';
import { readPayPalSetting } from '@services/PayPalSystemConfig';

const SANDBOX_API = 'https://api-m.sandbox.paypal.com';

export type CapturedPayPalOrder = {
    id: string
    payerEmail?: string
};

async function sandboxAccessToken(request: APIRequestContext, clientId: string, clientSecret: string): Promise<string> {
    const response = await request.post(`${SANDBOX_API}/v1/oauth2/token`, {
        headers: {
            Authorization: `Basic ${Buffer.from(`${clientId}:${clientSecret}`).toString('base64')}`,
            'Content-Type': 'application/x-www-form-urlencoded',
        },
        form: {
            grant_type: 'client_credentials',
        },
    });

    if (!response.ok()) {
        throw new Error(`PayPal sandbox login failed with HTTP ${response.status()}.`);
    }

    const json = await response.json() as { access_token?: string };
    if (!json.access_token) {
        throw new Error('PayPal sandbox login did not return an access token.');
    }

    return json.access_token;
}

export async function captureSandboxCardOrder(
    request: APIRequestContext,
    AdminApiContext: FixtureTypes['AdminApiContext'],
): Promise<CapturedPayPalOrder> {
    const clientId = await readPayPalSetting(AdminApiContext, 'SwagPayPal.settings.clientIdSandbox');
    const clientSecret = await readPayPalSetting(AdminApiContext, 'SwagPayPal.settings.clientSecretSandbox');
    if (typeof clientId !== 'string' || clientId === '' || typeof clientSecret !== 'string' || clientSecret === '') {
        throw new Error('PayPal sandbox credentials are not configured on the shop.');
    }

    const accessToken = await sandboxAccessToken(request, clientId, clientSecret);
    const response = await request.post(`${SANDBOX_API}/v2/checkout/orders`, {
        headers: {
            Authorization: `Bearer ${accessToken}`,
            'Content-Type': 'application/json',
            Prefer: 'return=representation',
            'PayPal-Request-Id': randomUUID(),
        },
        data: {
            intent: 'CAPTURE',
            purchase_units: [
                {
                    amount: {
                        currency_code: 'EUR',
                        value: '10.00',
                    },
                },
            ],
            payment_source: {
                card: {
                    number: '4012000077777777',
                    expiry: '2027-12',
                    security_code: '123',
                    name: 'Acceptance Buyer',
                },
            },
        },
    });

    if (!response.ok()) {
        throw new Error(`PayPal sandbox did not capture the card order, HTTP ${response.status()}.`);
    }

    const json = await response.json() as {
        id?: string
        status?: string
        payer?: { email_address?: string }
        payment_source?: { card?: { email_address?: string } }
    };
    if (!json.id || json.status !== 'COMPLETED') {
        throw new Error(`PayPal sandbox order was not completed (status ${json.status ?? 'missing'}).`);
    }

    return {
        id: json.id,
        payerEmail: json.payer?.email_address ?? json.payment_source?.card?.email_address,
    };
}
