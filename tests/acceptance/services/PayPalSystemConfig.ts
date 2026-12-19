import { expect } from '@shopware-ag/acceptance-test-suite';

const LIVE_MERCHANT_PAYER_ID = 'SwagPayPal.settings.merchantPayerId';
const SANDBOX_MERCHANT_PAYER_ID = 'SwagPayPal.settings.merchantPayerIdSandbox';

export function merchantPayerIdKey(sandbox: boolean): typeof LIVE_MERCHANT_PAYER_ID | typeof SANDBOX_MERCHANT_PAYER_ID {
    if (sandbox) {
        return SANDBOX_MERCHANT_PAYER_ID;
    }

    return LIVE_MERCHANT_PAYER_ID;
}

type ConfigRow = {
    salesChannelId: string | null
    configurationKey: string
    configurationValue: unknown
};

export async function readPayPalSetting(
    AdminApiContext: FixtureTypes['AdminApiContext'],
    key: string,
    salesChannelId: string | null = null,
): Promise<unknown> {
    const response = await AdminApiContext.post('search/system-config', {
        data: {
            limit: 100,
            filter: [
                {
                    type: 'equals',
                    field: 'configurationKey',
                    value: key,
                },
            ],
        },
    });

    expect(response.ok(), `Should read system config ${key}`).toBeTruthy();

    const json = await response.json() as { data: ConfigRow[] };
    const config = json.data.find(row => row.salesChannelId === salesChannelId && row.configurationKey === key);

    return config?.configurationValue;
}

export function readMerchantPayerId(
    AdminApiContext: FixtureTypes['AdminApiContext'],
    sandbox: boolean,
): Promise<unknown> {
    return readPayPalSetting(AdminApiContext, merchantPayerIdKey(sandbox));
}

export async function savePayPalSettingsFor(
    AdminApiContext: FixtureTypes['AdminApiContext'],
    salesChannelId: string | null,
    values: Record<string, unknown>,
): Promise<void> {
    const response = await AdminApiContext.post('./_action/paypal/save-settings', {
        data: {
            [salesChannelId ?? 'null']: values,
        },
    });

    expect(response.ok(), 'Should save the PayPal settings that this test changed').toBeTruthy();
}

export async function savePayPalSettings(
    AdminApiContext: FixtureTypes['AdminApiContext'],
    values: Record<string, unknown>,
): Promise<void> {
    await savePayPalSettingsFor(AdminApiContext, null, values);
}
