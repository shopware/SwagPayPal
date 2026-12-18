import type { Page } from '@shopware-ag/acceptance-test-suite';
import { test, expect } from '@fixtures/AcceptanceTest';
import { readPayPalSetting, savePayPalSettings, savePayPalSettingsFor } from '@services/PayPalSystemConfig';
import { PayPalStoreSession } from '@services/PayPalStoreApi';
import { AdminLogin } from '@page-objects/Administration/Login/AdminLogin';
import { PaymentListing } from '@page-objects/Administration/Payment/PaymentListing';

const LIVE_MERCHANT_ID = 'SwagPayPal.settings.merchantPayerId';
const SANDBOX_MERCHANT_ID = 'SwagPayPal.settings.merchantPayerIdSandbox';
const BRAND_NAME = 'SwagPayPal.settings.brandName';

async function followOnboardingReturn(page: Page, hashUrl: string): Promise<void> {
    // The onboarding button removes the query as soon as it sees ppOnboarding.
    // goesTo waits until that exact address stays loaded, so the visit sets the hash
    // and the caller waits for the page that remains.
    await page.evaluate(`document.location = ${JSON.stringify(hashUrl)}`);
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

test('The onboarding return names only the live or sandbox mode, a crafted return does not change the stored merchant ids, and an ordinary setting still saves', { tag: ['@Settings'] }, async ({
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
    const paymentOverviewClaimingSandboxMerchantId = AdminPaymentListing.urlClaimingMerchantId('sandbox', craftedSandbox);
    const claimedLiveOnboardingQuery = new URLSearchParams({
        ppOnboarding: 'live',
        merchantIdInPayPal: craftedLive,
    });
    const settingsPageClaimingLiveMerchantId = `${AdminPayPalSettings.url()}?${claimedLiveOnboardingQuery.toString()}`;

    await savePayPalSettingsFor(AdminApiContext, salesChannelId, {
        [LIVE_MERCHANT_ID]: channelMarker,
    });

    const expectMerchantsUnchanged = async (): Promise<void> => {
        expect(await readPayPalSetting(AdminApiContext, LIVE_MERCHANT_ID)).toBe(previousLive);
        expect(await readPayPalSetting(AdminApiContext, SANDBOX_MERCHANT_ID)).toBe(previousSandbox);
        expect(await readPayPalSetting(AdminApiContext, LIVE_MERCHANT_ID, salesChannelId)).toBe(channelMarker);
    };

    try {
        await StubPayPalMerchantInformation()();
        await ShopAdmin.goesTo(AdminPaymentListing.url());
        await ShopAdmin.expects(AdminPaymentListing.checkoutTitle).toBeVisible();
        await ShopAdmin.expects(AdminPaymentListing.liveOnboardingButton).toBeVisible();
        await ShopAdmin.expects(AdminPaymentListing.sandboxOnboardingButton).toBeVisible();

        const liveReturn = returnAddress(await AdminPaymentListing.liveOnboardingButton.getAttribute('href'));
        const sandboxReturn = returnAddress(await AdminPaymentListing.sandboxOnboardingButton.getAttribute('href'));
        expect(liveReturn).toContain('#/sw/settings/payment/overview');
        expect(liveReturn).not.toContain('ppOnboarding');
        expect(liveReturn).not.toContain('merchantIdInPayPal');
        expect(liveReturn.toLowerCase()).not.toContain('nonce');
        expect(sandboxReturn).toContain('#/sw/settings/payment/overview');
        expect(sandboxReturn).not.toContain('ppOnboarding');
        expect(sandboxReturn).not.toContain('merchantIdInPayPal');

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
        await openCraftedReturn({ ppOnboarding: 'live', merchantIdInPayPal: craftedLive });
        await openCraftedReturn({ ppOnboarding: 'nope', merchantIdInPayPal: craftedLive });
        await openCraftedReturn({ ppOnboarding: '', merchantIdInPayPal: '' });
        await openCraftedReturn({ ppOnboarding: 'live' });

        await followOnboardingReturn(AdminPaymentListing.page, paymentOverviewClaimingSandboxMerchantId);
        await ShopAdmin.expects(AdminPaymentListing.checkoutTitle).toBeVisible();
        await expectMerchantsUnchanged();

        await followOnboardingReturn(AdminPayPalSettings.page, settingsPageClaimingLiveMerchantId);
        await ShopAdmin.expects(AdminPayPalSettings.liveMerchantIdInput).toBeVisible();
        await expectMerchantsUnchanged();

        const accessKey = TestDataService.readDefaultStoreAccessKey();
        const store = await PayPalStoreSession.anonymous(accessKey);
        const paymentMethods = await store.get('payment-method');
        expect(paymentMethods.ok(), 'The storefront should still list payment methods').toBeTruthy();
        expect(await paymentMethods.text()).toContain('PayPal');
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

test('A signed-out visit to the payment overview with a crafted PayPal merchant id stays on the login screen and does not change the stored merchant ids', { tag: ['@Settings'] }, async ({
    browser,
    AdminApiContext,
}) => {
    const craftedLive = `crafted-signed-out-${Date.now()}`;
    const previousLive = await readPayPalSetting(AdminApiContext, LIVE_MERCHANT_ID);
    const previousSandbox = await readPayPalSetting(AdminApiContext, SANDBOX_MERCHANT_ID);
    const adminURL = process.env.ADMIN_URL ?? '';
    expect(adminURL, 'ADMIN_URL is required so the signed-out visit reaches the administration').not.toBe('');

    const context = await browser.newContext();
    const page = await context.newPage();

    try {
        const paymentOverview = new PaymentListing(page);
        const adminLogin = new AdminLogin(page);
        await page.goto(`${adminURL}${paymentOverview.urlClaimingMerchantId('live', craftedLive)}`);
        await expect(adminLogin.loginButton).toBeVisible();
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
