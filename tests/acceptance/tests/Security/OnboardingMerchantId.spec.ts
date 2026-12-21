import type { Page } from '@shopware-ag/acceptance-test-suite';
import { test, expect } from '@fixtures/AcceptanceTest';
import { readPayPalSetting, savePayPalSettings, savePayPalSettingsFor } from '@services/PayPalSystemConfig';

const LIVE_MERCHANT_ID = 'SwagPayPal.settings.merchantPayerId';
const SANDBOX_MERCHANT_ID = 'SwagPayPal.settings.merchantPayerIdSandbox';
const BRAND_NAME = 'SwagPayPal.settings.brandName';

async function followOnboardingReturn(page: Page, hashUrl: string): Promise<void> {
    // The onboarding button removes the query, so don't wait for the original URL to persist.
    await page.goto(new URL(hashUrl, page.url()).href, { waitUntil: 'commit' });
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
    const nextBrand = `Acceptance brand ${Date.now()}`;
    const claimedLiveOnboardingQuery = new URLSearchParams({
        ppOnboarding: 'live',
        merchantIdInPayPal: craftedLive,
    });
    const settingsPageClaimingLiveMerchantId = `${AdminPayPalSettings.url()}?${claimedLiveOnboardingQuery.toString()}`;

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
        await ShopAdmin.expects(AdminPaymentListing.checkoutTitle).toBeVisible();
        await ShopAdmin.expects(AdminPaymentListing.liveOnboardingButton).toBeVisible();
        await ShopAdmin.expects(AdminPaymentListing.sandboxOnboardingButton).toBeVisible();

        for (const button of [AdminPaymentListing.liveOnboardingButton, AdminPaymentListing.sandboxOnboardingButton]) {
            const returnUrl = returnAddress(await button.getAttribute('href'));
            expect(returnUrl).toContain(AdminPaymentListing.url());
            expect(returnUrl).not.toMatch(/ppOnboarding|merchantIdInPayPal|nonce/i);
        }

        await ShopAdmin.goesTo(AdminPayPalSettings.url());
        await ShopAdmin.expects(AdminPayPalSettings.liveMerchantIdInput).toBeVisible();
        await ShopAdmin.expects(AdminPaymentListing.liveOnboardingButton.or(AdminPaymentListing.sandboxOnboardingButton)).toBeVisible();
        await ShopAdmin.expects(AdminPayPalSettings.liveMerchantIdInput).toHaveValue(typeof previousLive === 'string' ? previousLive : '');
        await ShopAdmin.expects(AdminPayPalSettings.sandboxMerchantIdInput).toHaveValue(typeof previousSandbox === 'string' ? previousSandbox : '');

        await AdminPayPalSettings.brandNameInput.fill(nextBrand);
        const saveResponse = await SubmitPayPalSettings()();
        expect(saveResponse.ok(), 'An ordinary settings save should still succeed').toBeTruthy();
        expect(await readPayPalSetting(AdminApiContext, BRAND_NAME)).toBe(nextBrand);
        await expectMerchantsUnchanged();

        const openCraftedReturn = async (params: Record<string, string>) => {
            const query = new URLSearchParams(params).toString();
            await followOnboardingReturn(AdminPaymentListing.page, `${AdminPaymentListing.url()}?${query}`);
            await ShopAdmin.expects(AdminPaymentListing.checkoutTitle).toBeVisible();
            await ShopAdmin.expects(AdminPaymentListing.liveOnboardingButton).toBeVisible();
            await expectMerchantsUnchanged();
        };

        await openCraftedReturn({ ppOnboarding: 'live', merchantIdInPayPal: craftedLive });
        await openCraftedReturn({ ppOnboarding: 'sandbox', merchantIdInPayPal: craftedSandbox });
        await openCraftedReturn({ ppOnboarding: 'nope', merchantIdInPayPal: craftedLive });
        await openCraftedReturn({ ppOnboarding: '', merchantIdInPayPal: '' });
        await openCraftedReturn({ ppOnboarding: 'live' });

        await followOnboardingReturn(AdminPayPalSettings.page, settingsPageClaimingLiveMerchantId);
        await ShopAdmin.expects(AdminPayPalSettings.liveMerchantIdInput).toBeVisible();
        await expectMerchantsUnchanged();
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
