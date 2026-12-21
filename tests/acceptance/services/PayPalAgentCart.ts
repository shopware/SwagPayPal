import type { APIRequestContext, APIResponse } from '@playwright/test';

const invalidAgentBearer = { Authorization: 'Bearer not.a.jwt' };

type MerchantCartWithoutAgent =
  | { case: 'missing' | 'badToken' }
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
