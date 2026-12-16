import type { APIRequestContext, APIResponse } from '@playwright/test';

export function unsignedPayPalAgentJwt(salesChannelId: string): string {
    const encode = (value: unknown) => Buffer.from(JSON.stringify(value)).toString('base64url');
    const now = Math.floor(Date.now() / 1000);

    return `${encode({ alg: 'none', typ: 'JWT' })}.${encode({
        iss: 'paypal.com',
        sub: salesChannelId,
        iat: now,
        exp: now + 300,
    })}.${encode('not-a-signature')}`;
}

const invalidAgentBearer = { Authorization: 'Bearer not.a.jwt' };

type MerchantCartWithoutAgent
    = | { case: 'missing' | 'badToken' }
      | { case: 'get' | 'update', cartToken: string };

export function requestMerchantCartWithoutPayPalAgent(
    request: APIRequestContext,
    options: MerchantCartWithoutAgent,
): Promise<APIResponse> {
    const headers = options.case === 'missing' ? undefined : invalidAgentBearer;

    if (options.case === 'get') {
        return request.get(`api/paypal/v1/merchant-cart/${options.cartToken}`, { headers });
    }

    if (options.case === 'update') {
        return request.put(`api/paypal/v1/merchant-cart/${options.cartToken}`, {
            headers,
            data: {},
        });
    }

    return request.post('api/paypal/v1/merchant-cart', {
        headers,
        data: {},
    });
}

export function requestMerchantCartCheckout(
    request: APIRequestContext,
    cartToken: string,
): Promise<APIResponse> {
    return request.post(`api/paypal/v1/merchant-cart/${cartToken}/checkout`, {
        headers: invalidAgentBearer,
        data: {},
    });
}

export async function requestMerchantCartTwice(
    request: APIRequestContext,
    bearer: string,
): Promise<{ first: APIResponse, second: APIResponse }> {
    const headers = { Authorization: `Bearer ${bearer}` };

    return {
        first: await request.post('api/paypal/v1/merchant-cart', {
            headers,
            data: {},
        }),
        second: await request.post('api/paypal/v1/merchant-cart', {
            headers,
            data: {},
        }),
    };
}
