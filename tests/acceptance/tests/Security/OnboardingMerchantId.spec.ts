import type { Page } from '@shopware-ag/acceptance-test-suite';
import { test, expect } from '@fixtures/AcceptanceTest';
import { readPayPalSetting, savePayPalSettings, savePayPalSettingsFor } from '@services/PayPalSystemConfig';
import { PayPalStoreSession } from '@services/PayPalStoreApi';
import { AdminLogin } from '@page-objects/Administration/Login/AdminLogin';
import { PaymentListing } from '@page-objects/Administration/Payment/PaymentListing';

const LIVE_MERCHANT_ID = 'SwagPayPal.settings.merchantPayerId';
const SANDBOX_MERCHANT_ID = 'SwagPayPal.settings.merchantPayerIdSandbox';
const BRAND_NAME = 'SwagPayPal.settings.brandName';

async function settleSettingsSave(page: Page): Promise<void> {
    await page.waitForResponse((response) => {
        return response.url().includes('_action/paypal/save-settings') && response.request().method() === 'POST';
    }, { timeout: 2_000 }).catch(() => undefined);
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

test('The payment overview and PayPal settings ignore a crafted onboarding return, keep the live, sandbox, and sales-channel merchant ids, and still save an ordinary setting', { tag: ['@Settings'] }, async ({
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
        expect(liveReturn).not.toContain('ppOnboarding');
        expect(liveReturn).not.toContain('merchantIdInPayPal');
        expect(liveReturn.toLowerCase()).not.toContain('nonce');
        expect(sandboxReturn).not.toContain('ppOnboarding');
        expect(sandboxReturn).not.toContain('merchantIdInPayPal');

        const openCraftedReturn = async (params: Record<string, string>) => {
            const query = new URLSearchParams(params).toString();
            await ShopAdmin.goesTo(`${AdminPaymentListing.url()}?${query}`);
            await ShopAdmin.expects(AdminPaymentListing.checkoutTitle).toBeVisible();
            await ShopAdmin.expects(AdminPaymentListing.liveOnboardingButton).toBeVisible();
            await settleSettingsSave(AdminPaymentListing.page);
            await expectMerchantsUnchanged();
        };

        await openCraftedReturn({ ppOnboarding: 'live', merchantIdInPayPal: craftedLive });
        await openCraftedReturn({ ppOnboarding: 'sandbox', merchantIdInPayPal: craftedSandbox });
        await openCraftedReturn({ ppOnboarding: 'live', merchantIdInPayPal: craftedLive });
        await openCraftedReturn({ ppOnboarding: 'nope', merchantIdInPayPal: craftedLive });
        await openCraftedReturn({ ppOnboarding: '', merchantIdInPayPal: '' });
        await openCraftedReturn({ ppOnboarding: 'live' });

        await ShopAdmin.goesTo(paymentOverviewClaimingSandboxMerchantId);
        await settleSettingsSave(AdminPaymentListing.page);
        await expectMerchantsUnchanged();

        await ShopAdmin.goesTo(AdminPayPalSettings.url());
        await ShopAdmin.expects(AdminPayPalSettings.liveMerchantIdInput).toBeVisible();
        await ShopAdmin.expects(AdminPaymentListing.liveOnboardingButton.or(AdminPaymentListing.sandboxOnboardingButton)).toBeVisible();
        await ShopAdmin.expects(AdminPayPalSettings.liveMerchantIdInput).toHaveValue(typeof previousLive === 'string' ? previousLive : '');
        await ShopAdmin.expects(AdminPayPalSettings.sandboxMerchantIdInput).toHaveValue(typeof previousSandbox === 'string' ? previousSandbox : '');

        await ShopAdmin.goesTo(settingsPageClaimingLiveMerchantId);
        await settleSettingsSave(AdminPayPalSettings.page);
        await expectMerchantsUnchanged();

        await AdminPayPalSettings.brandNameInput.fill(nextBrand);
        const saveResponse = await SubmitPayPalSettings()();
        expect(saveResponse.ok(), 'An ordinary settings save should still succeed').toBeTruthy();
        expect(await readPayPalSetting(AdminApiContext, BRAND_NAME)).toBe(nextBrand);
        await expectMerchantsUnchanged();

        const accessKey = await TestDataService.readDefaultStoreAccessKey();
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
    const baseURL = test.info().project.use.baseURL ?? '';
    expect(baseURL, 'APP_URL is required so the onboarding return reaches the shop').not.toBe('');

    const context = await browser.newContext();
    const page = await context.newPage();

    try {
        const paymentOverview = new PaymentListing(page);
        const adminLogin = new AdminLogin(page);
        await page.goto(`${baseURL}admin/${paymentOverview.urlClaimingMerchantId('live', craftedLive)}`);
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
