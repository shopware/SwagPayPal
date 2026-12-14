import { randomBytes } from 'node:crypto';
import type { APIRequestContext, APIResponse } from '@shopware-ag/acceptance-test-suite';

type SalesChannelRecord = {
    id: string
    name?: string
    accessKey: string
    typeId?: string
    languageId: string
    currencyId?: string
    paymentMethodId?: string
    shippingMethodId?: string
    countryId?: string
    customerGroupId?: string
    navigationCategoryId?: string
};

export async function readSalesChannel(AdminApiContext: FixtureTypes['AdminApiContext'], salesChannelId: string): Promise<SalesChannelRecord> {
    const response = await AdminApiContext.get(`sales-channel/${salesChannelId}`);
    if (!response.ok()) {
        throw new Error(`Could not read sales channel ${salesChannelId}, HTTP ${response.status()}.`);
    }

    const json = await response.json() as { data?: SalesChannelRecord };
    const channel = json.data;
    if (!channel?.accessKey || !channel.languageId) {
        throw new Error(`Sales channel ${salesChannelId} has no store API access key.`);
    }

    return {
        ...channel,
        accessKey: channel.accessKey,
        languageId: channel.languageId,
    };
}

export async function createStorefrontSalesChannel(
    TestDataService: FixtureTypes['TestDataService'],
    source: SalesChannelRecord,
): Promise<SalesChannelRecord> {
    const { uuid } = TestDataService.IdProvider.getIdPair();
    const accessKey = `SWSC${randomBytes(16).toString('hex').slice(0, 26).toUpperCase()}`;
    const response = await TestDataService.AdminApiClient.post('sales-channel?_response=detail', {
        data: {
            id: uuid,
            name: `PayPal acceptance ${uuid.slice(0, 8)}`,
            active: true,
            typeId: source.typeId,
            accessKey,
            languageId: source.languageId,
            currencyId: source.currencyId,
            paymentMethodId: source.paymentMethodId,
            shippingMethodId: source.shippingMethodId,
            countryId: source.countryId,
            customerGroupId: source.customerGroupId,
            navigationCategoryId: source.navigationCategoryId,
            currencies: source.currencyId ? [{ id: source.currencyId }] : undefined,
            languages: [{ id: source.languageId }],
            countries: source.countryId ? [{ id: source.countryId }] : undefined,
            paymentMethods: source.paymentMethodId ? [{ id: source.paymentMethodId }] : undefined,
            shippingMethods: source.shippingMethodId ? [{ id: source.shippingMethodId }] : undefined,
        },
    });

    if (!response.ok()) {
        throw new Error(`Could not create a second storefront sales channel, HTTP ${response.status()}.`);
    }

    TestDataService.addCreatedRecord('sales-channel', uuid);

    return {
        ...source,
        id: uuid,
        accessKey,
        name: `PayPal acceptance ${uuid.slice(0, 8)}`,
    };
}

export function storeHeaders(accessKey: string, contextToken?: string): Record<string, string> {
    return {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'sw-access-key': accessKey,
        ...(contextToken ? { 'sw-context-token': contextToken } : {}),
    };
}

export async function openStoreContext(request: APIRequestContext, accessKey: string): Promise<string> {
    const response = await request.get('store-api/context', {
        headers: storeHeaders(accessKey),
    });
    if (!response.ok()) {
        throw new Error(`Could not open a store context, HTTP ${response.status()}.`);
    }

    const token = response.headers()['sw-context-token'];
    if (!token) {
        throw new Error('The store context response did not return a context token.');
    }

    return token;
}

export async function loginStoreCustomer(
    request: APIRequestContext,
    accessKey: string,
    email: string,
    password: string,
    contextToken?: string,
): Promise<string> {
    const response = await request.post('store-api/account/login', {
        headers: storeHeaders(accessKey, contextToken),
        data: {
            email,
            username: email,
            password,
        },
    });
    if (!response.ok()) {
        const detail = (await response.text()).slice(0, 180);
        throw new Error(`Store customer login failed with HTTP ${response.status()}: ${detail}`);
    }

    const token = response.headers()['sw-context-token'];
    if (!token) {
        throw new Error('Store customer login did not return a context token.');
    }

    return token;
}

export async function addProductToStoreCart(
    request: APIRequestContext,
    accessKey: string,
    contextToken: string,
    productId: string,
): Promise<string> {
    const response = await request.post('store-api/checkout/cart/line-item', {
        headers: storeHeaders(accessKey, contextToken),
        data: {
            items: [
                {
                    type: 'product',
                    referencedId: productId,
                    quantity: 1,
                },
            ],
        },
    });
    if (!response.ok()) {
        throw new Error(`Could not add the product to the cart, HTTP ${response.status()}.`);
    }

    return response.headers()['sw-context-token'] ?? contextToken;
}

export function postStore(
    request: APIRequestContext,
    accessKey: string,
    contextToken: string | undefined,
    path: string,
    data?: unknown,
): Promise<APIResponse> {
    return request.post(`store-api/${path}`, {
        headers: storeHeaders(accessKey, contextToken),
        data,
    });
}

export function getStore(
    request: APIRequestContext,
    accessKey: string,
    contextToken: string | undefined,
    path: string,
): Promise<APIResponse> {
    return request.get(`store-api/${path}`, {
        headers: storeHeaders(accessKey, contextToken),
    });
}
