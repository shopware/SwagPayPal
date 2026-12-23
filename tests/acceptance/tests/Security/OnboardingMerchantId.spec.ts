import { test, expect } from '@fixtures/AcceptanceTest';
import { readPayPalSetting, savePayPalSettings, savePayPalSettingsFor } from '@services/PayPalSystemConfig';

const LIVE_MERCHANT_ID = 'SwagPayPal.settings.merchantPayerId';
const SANDBOX_MERCHANT_ID = 'SwagPayPal.settings.merchantPayerIdSandbox';
const BRAND_NAME = 'SwagPayPal.settings.brandName';

function merchantIdInputValue(setting: unknown): string {
    return typeof setting === 'string' ? setting : '';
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

test('SEC-14 PayPal onboarding returns preserve merchant IDs while ordinary settings can still be saved', { tag: ['@Settings'] }, async ({
    ShopAdmin,
    AdminPaymentListing,
    AdminPayPalSettings,
    AdminApiContext,
    TestDataService,
    StubPayPalMerchantInformation,
    SubmitPayPalSettings,
}) => {
    test.setTimeout(120_000);

    const salesChannelId = TestDataService.defaultSalesChannel.id;
    const craftedLive = `crafted-live-${Date.now()}`;
    const craftedSandbox = `crafted-sandbox-${Date.now()}`;
    const channelMarker = `channel-merchant-${Date.now()}`;
    const previousLive = await readPayPalSetting(AdminApiContext, LIVE_MERCHANT_ID);
    const previousSandbox = await readPayPalSetting(AdminApiContext, SANDBOX_MERCHANT_ID);
    const previousChannel = await readPayPalSetting(AdminApiContext, LIVE_MERCHANT_ID, salesChannelId);
    const previousBrand = await readPayPalSetting(AdminApiContext, BRAND_NAME);
    const expectedLiveId = merchantIdInputValue(previousLive);
    const nextBrand = `Acceptance brand ${Date.now()}`;
    const liveReturn = { ppOnboarding: 'live', merchantIdInPayPal: craftedLive };

    const expectMerchantsUnchanged = async (): Promise<void> => {
        expect(await readPayPalSetting(AdminApiContext, LIVE_MERCHANT_ID)).toBe(previousLive);
        expect(await readPayPalSetting(AdminApiContext, SANDBOX_MERCHANT_ID)).toBe(previousSandbox);
        expect(await readPayPalSetting(AdminApiContext, LIVE_MERCHANT_ID, salesChannelId)).toBe(channelMarker);
    };

    try {
        await savePayPalSettingsFor(AdminApiContext, salesChannelId, {
            [LIVE_MERCHANT_ID]: channelMarker,
        });
        await StubPayPalMerchantInformation()();
        await ShopAdmin.goesTo(AdminPaymentListing.url());

        for (const button of [AdminPaymentListing.liveOnboardingButton, AdminPaymentListing.sandboxOnboardingButton]) {
            await ShopAdmin.expects(button).toBeVisible();
            const returnUrl = returnAddress(await button.getAttribute('href'));
            expect(returnUrl).toContain(AdminPaymentListing.url());
            expect(returnUrl).not.toMatch(/ppOnboarding|merchantIdInPayPal|nonce/i);
        }

        await ShopAdmin.goesTo(AdminPayPalSettings.url());
        await ShopAdmin.expects(AdminPayPalSettings.onboardingButton).toBeVisible();
        await ShopAdmin.expects(AdminPayPalSettings.liveMerchantIdInput).toHaveValue(expectedLiveId);
        await ShopAdmin.expects(AdminPayPalSettings.sandboxMerchantIdInput).toHaveValue(merchantIdInputValue(previousSandbox));

        await AdminPayPalSettings.brandNameInput.fill(nextBrand);
        const saveResponse = await SubmitPayPalSettings()();
        expect(saveResponse.ok(), 'An ordinary settings save should still succeed').toBeTruthy();
        expect(await readPayPalSetting(AdminApiContext, BRAND_NAME)).toBe(nextBrand);
        await expectMerchantsUnchanged();

        const openCraftedReturn = async (params: Record<string, string>) => {
            const query = new URLSearchParams(params).toString();
            await ShopAdmin.goesTo(`${AdminPaymentListing.url()}?${query}`);
            await ShopAdmin.expects(AdminPaymentListing.liveOnboardingButton).toBeVisible();
            await expectMerchantsUnchanged();
        };

        await openCraftedReturn(liveReturn);
        await openCraftedReturn({ ppOnboarding: 'sandbox', merchantIdInPayPal: craftedSandbox });
        await openCraftedReturn({ ppOnboarding: 'nope', merchantIdInPayPal: craftedLive });
        await openCraftedReturn({ ppOnboarding: '', merchantIdInPayPal: '' });
        await openCraftedReturn({ ppOnboarding: 'live' });

        await ShopAdmin.goesTo(`${AdminPayPalSettings.url()}?${new URLSearchParams(liveReturn).toString()}`);
        await ShopAdmin.expects(AdminPayPalSettings.onboardingButton).toBeVisible();
        await ShopAdmin.expects(AdminPayPalSettings.liveMerchantIdInput).toHaveValue(expectedLiveId);
    }
    finally {
        await savePayPalSettings(AdminApiContext, {
            [LIVE_MERCHANT_ID]: previousLive ?? null,
            [SANDBOX_MERCHANT_ID]: previousSandbox ?? null,
            [BRAND_NAME]: previousBrand ?? null,
        });
        await savePayPalSettingsFor(AdminApiContext, salesChannelId, {
            [LIVE_MERCHANT_ID]: previousChannel ?? null,
        });
    }
});
