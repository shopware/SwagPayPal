import type { Page } from '@shopware-ag/acceptance-test-suite';
import { test, expect } from '@fixtures/AcceptanceTest';
import { readPayPalSetting, savePayPalSettings, savePayPalSettingsFor } from '@services/PayPalSystemConfig';
import { getStore, readSalesChannel } from '@services/PayPalStoreApi';

const LIVE_MERCHANT_ID = 'SwagPayPal.settings.merchantPayerId';
const SANDBOX_MERCHANT_ID = 'SwagPayPal.settings.merchantPayerIdSandbox';
const BRAND_NAME = 'SwagPayPal.settings.brandName';

type MerchantSnapshot = {
    live: unknown
    sandbox: unknown
    channel: unknown
};

async function revealOnboardingButtons(page: Page): Promise<void> {
    await page.evaluate(`(() => {
        const store = Shopware.Store.get('swagPayPalMerchantInformation');
        const value = {
            merchantIntegrations: null,
            capabilities: {},
            sdkV6Eligible: null,
        };
        store.set(store.salesChannel, value);
        store.set(null, value);
    })()`);
}

async function settleSettingsSave(page: Page): Promise<void> {
    await page.waitForResponse((response) => {
        return response.url().includes('_action/paypal/save-settings') && response.request().method() === 'POST';
    }, { timeout: 2_000 }).catch(() => undefined);
}

async function replaceHashQuery(page: Page, query: string): Promise<void> {
    await page.evaluate(`(() => {
        const hash = document.location.hash.split('?')[0];
        document.location.hash = hash + '?' + ${JSON.stringify(query)};
    })()`);
}

function displayedSetting(value: unknown): string {
    return typeof value === 'string' ? value : '';
}

function returnAddress(href: string | null): string {
    if (!href) {
        throw new Error('The onboarding button has no link.');
    }

    const returnTo = new URL(href).searchParams.get('returnToPartnerUrl');
    if (!returnTo) {
        throw new Error('The onboarding link has no return address.');
    }

    return returnTo;
}

test('A crafted onboarding return does not change the PayPal merchant id', { tag: ['@Settings'] }, async ({
    ShopAdmin,
    AdminPaymentListing,
    AdminPayPalSettings,
    AdminApiContext,
    TestDataService,
    request,
}) => {
    test.setTimeout(120_000);

    const salesChannel = await readSalesChannel(AdminApiContext, TestDataService.defaultSalesChannel.id);
    const craftedLive = `crafted-live-${Date.now()}`;
    const craftedSandbox = `crafted-sandbox-${Date.now()}`;
    const channelMarker = `channel-merchant-${Date.now()}`;
    const previousLive = await readPayPalSetting(AdminApiContext, LIVE_MERCHANT_ID);
    const previousSandbox = await readPayPalSetting(AdminApiContext, SANDBOX_MERCHANT_ID);
    const previousChannel = await readPayPalSetting(AdminApiContext, LIVE_MERCHANT_ID, salesChannel.id);
    const previousBrand = await readPayPalSetting(AdminApiContext, BRAND_NAME);
    const nextBrand = `Acceptance brand ${Date.now()}`;

    await savePayPalSettingsFor(AdminApiContext, salesChannel.id, {
        [LIVE_MERCHANT_ID]: channelMarker,
    });

    const unchanged: MerchantSnapshot = {
        live: previousLive,
        sandbox: previousSandbox,
        channel: channelMarker,
    };

    const readMerchants = async (): Promise<MerchantSnapshot> => ({
        live: await readPayPalSetting(AdminApiContext, LIVE_MERCHANT_ID),
        sandbox: await readPayPalSetting(AdminApiContext, SANDBOX_MERCHANT_ID),
        channel: await readPayPalSetting(AdminApiContext, LIVE_MERCHANT_ID, salesChannel.id),
    });

    try {
        await ShopAdmin.goesTo(AdminPaymentListing.url());
        await ShopAdmin.expects(AdminPaymentListing.page.getByText('PayPal Checkout', { exact: true })).toBeVisible();
        await revealOnboardingButtons(AdminPaymentListing.page);
        const liveOnboardingButton = AdminPaymentListing.page.locator('a.swag-paypal-onboarding-button.is--live');
        const sandboxOnboardingButton = AdminPaymentListing.page.locator('a.swag-paypal-onboarding-button.is--sandbox');
        await ShopAdmin.expects(liveOnboardingButton).toBeVisible();
        await ShopAdmin.expects(sandboxOnboardingButton).toBeVisible();

        const liveReturn = returnAddress(await liveOnboardingButton.getAttribute('href'));
        const sandboxReturn = returnAddress(await sandboxOnboardingButton.getAttribute('href'));
        expect(liveReturn).not.toContain('ppOnboarding');
        expect(liveReturn).not.toContain('merchantIdInPayPal');
        expect(liveReturn.toLowerCase()).not.toContain('nonce');
        expect(sandboxReturn).not.toContain('ppOnboarding');
        expect(sandboxReturn).not.toContain('merchantIdInPayPal');

        const openCraftedReturn = async (params: Record<string, string>) => {
            const query = new URLSearchParams(params).toString();
            await ShopAdmin.goesTo(`${AdminPaymentListing.url()}?${query}`);
            await ShopAdmin.expects(AdminPaymentListing.page.getByText('PayPal Checkout', { exact: true })).toBeVisible();
            await revealOnboardingButtons(AdminPaymentListing.page);
            await ShopAdmin.expects(AdminPaymentListing.page.locator('a.swag-paypal-onboarding-button.is--live')).toBeVisible();
            await settleSettingsSave(AdminPaymentListing.page);
            expect(await readMerchants()).toEqual(unchanged);
        };

        await openCraftedReturn({ ppOnboarding: 'live', merchantIdInPayPal: craftedLive });
        await openCraftedReturn({ ppOnboarding: 'sandbox', merchantIdInPayPal: craftedSandbox });
        await openCraftedReturn({ ppOnboarding: 'live', merchantIdInPayPal: craftedLive });
        await openCraftedReturn({ ppOnboarding: 'nope', merchantIdInPayPal: craftedLive });
        await openCraftedReturn({ ppOnboarding: '', merchantIdInPayPal: '' });
        await openCraftedReturn({ ppOnboarding: 'live' });

        await replaceHashQuery(
            AdminPaymentListing.page,
            new URLSearchParams({ ppOnboarding: 'sandbox', merchantIdInPayPal: craftedSandbox }).toString(),
        );
        await settleSettingsSave(AdminPaymentListing.page);
        expect(await readMerchants()).toEqual(unchanged);

        await ShopAdmin.goesTo(AdminPayPalSettings.url());
        await revealOnboardingButtons(AdminPayPalSettings.page);
        await ShopAdmin.expects(AdminPayPalSettings.liveMerchantIdInput).toBeVisible();
        await ShopAdmin.expects(AdminPayPalSettings.liveMerchantIdInput).toHaveValue(displayedSetting(previousLive));
        await ShopAdmin.expects(AdminPayPalSettings.sandboxMerchantIdInput).toHaveValue(displayedSetting(previousSandbox));

        await replaceHashQuery(
            AdminPayPalSettings.page,
            new URLSearchParams({ ppOnboarding: 'live', merchantIdInPayPal: craftedLive }).toString(),
        );
        await settleSettingsSave(AdminPayPalSettings.page);
        expect(await readMerchants()).toEqual(unchanged);

        await AdminPayPalSettings.brandNameInput.fill(nextBrand);
        const saveResponse = AdminPayPalSettings.page.waitForResponse((response) => {
            return response.url().includes('_action/paypal/save-settings') && response.request().method() === 'POST';
        });
        await AdminPayPalSettings.saveButton.click();
        expect((await saveResponse).ok(), 'An ordinary settings save should still succeed').toBeTruthy();
        expect(await readPayPalSetting(AdminApiContext, BRAND_NAME)).toBe(nextBrand);
        expect(await readMerchants()).toEqual(unchanged);

        const paymentMethods = await getStore(request, salesChannel.accessKey, undefined, 'payment-method');
        expect(paymentMethods.ok(), 'The storefront should still list payment methods').toBeTruthy();
        expect(await paymentMethods.text()).toContain('PayPal');
    }
    finally {
        await savePayPalSettings(AdminApiContext, {
            [LIVE_MERCHANT_ID]: previousLive ?? null,
            [SANDBOX_MERCHANT_ID]: previousSandbox ?? null,
            [BRAND_NAME]: previousBrand ?? null,
        });
        await savePayPalSettingsFor(AdminApiContext, salesChannel.id, {
            [LIVE_MERCHANT_ID]: previousChannel ?? null,
        });
    }
});

test('A signed-out onboarding return does not change the PayPal merchant id', { tag: ['@Settings'] }, async ({
    browser,
    AdminApiContext,
}) => {
    const craftedLive = `crafted-signed-out-${Date.now()}`;
    const previousLive = await readPayPalSetting(AdminApiContext, LIVE_MERCHANT_ID);
    const previousSandbox = await readPayPalSetting(AdminApiContext, SANDBOX_MERCHANT_ID);
    const baseURL = test.info().project.use.baseURL ?? '';
    expect(baseURL, 'APP_URL is required so the onboarding return reaches the shop').not.toBe('');

    const context = await browser.newContext();
    const page = await context.newPage();

    try {
        const query = new URLSearchParams({
            ppOnboarding: 'live',
            merchantIdInPayPal: craftedLive,
        });
        await page.goto(`${baseURL}admin/#/sw/settings/payment/overview?${query.toString()}`);
        await expect(page.getByRole('button', { name: /log in|anmelden/i })).toBeVisible();
        expect(await readPayPalSetting(AdminApiContext, LIVE_MERCHANT_ID)).toBe(previousLive);
        expect(await readPayPalSetting(AdminApiContext, SANDBOX_MERCHANT_ID)).toBe(previousSandbox);
    }
    finally {
        await context.close();
        await savePayPalSettings(AdminApiContext, {
            [LIVE_MERCHANT_ID]: previousLive ?? null,
            [SANDBOX_MERCHANT_ID]: previousSandbox ?? null,
        });
    }
});
