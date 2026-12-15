import { randomBytes } from 'node:crypto';
import { test, expect } from '@fixtures/AcceptanceTest';
import { PayPalStoreSession } from '@services/PayPalStoreApi';

const IBAN = 'DE89370400440532013000';
const REFERENCE = 'PUI-ACCEPTANCE-REF';
const INSTRUCTIONS = {
    paymentReference: REFERENCE,
    depositBankDetails: {
        iban: IBAN,
        bic: 'COBADEFFXXX',
        bankName: 'Acceptance Bank',
        accountHolderName: 'Acceptance Holder',
    },
};

test('Pay upon invoice instructions are returned for the stored transaction and withheld from an anonymous caller', async ({
    TestDataService,
    ReadOrderTransactionState,
}) => {
    test.setTimeout(90_000);

    const accessKey = await TestDataService.readDefaultStoreAccessKey();
    const otherChannel = await TestDataService.createStorefrontSalesChannel();
    const ownerCustomer = await TestDataService.createCustomer();
    const otherCustomer = await TestDataService.createCustomer();
    const product = await TestDataService.createBasicProduct();
    const ownedOrder = await TestDataService.createOrder([{ product, quantity: 1 }], ownerCustomer);
    const otherPaymentOrder = await TestDataService.createOrder([{ product, quantity: 1 }], ownerCustomer);
    const walletOrder = await TestDataService.createOrder([{ product, quantity: 1 }], ownerCustomer);
    const ownedTransaction = await ReadOrderTransactionState(ownedOrder.id)();
    const otherPayment = await ReadOrderTransactionState(otherPaymentOrder.id)();
    const walletTransaction = await ReadOrderTransactionState(walletOrder.id)();

    await TestDataService.usePayUponInvoice(ownedTransaction.id);
    await TestDataService.setTransactionCustomFields(ownedTransaction.id, {
        swag_paypal_pui_payment_instruction: INSTRUCTIONS,
    });
    await TestDataService.setTransactionCustomFields(walletTransaction.id, {
        swag_paypal_order_id: 'WALLETNOTPUIORDER1',
    });

    const stored = await TestDataService.readTransactionCustomField(
        ownedTransaction.id,
        'swag_paypal_pui_payment_instruction',
    );
    expect(stored, 'The transaction should keep the PayPal invoice instructions').toMatchObject({
        paymentReference: REFERENCE,
    });

    const ownerSession = await PayPalStoreSession.login(accessKey, ownerCustomer);
    const otherSession = await PayPalStoreSession.login(accessKey, otherCustomer);
    const unknownId = randomBytes(16).toString('hex');

    const unknownResponse = await ownerSession.puiPaymentInstructions(unknownId);
    expect(unknownResponse.status()).toBe(404);
    expect(await unknownResponse.text()).not.toContain(IBAN);

    const otherCustomerResponse = await otherSession.puiPaymentInstructions(ownedTransaction.id);
    const otherCustomerBody = await otherCustomerResponse.text();
    expect([200, 404]).toContain(otherCustomerResponse.status());
    expect(otherCustomerBody.includes(IBAN)).toBe(otherCustomerResponse.status() === 200);

    const anonymousSession = await PayPalStoreSession.anonymous(accessKey);
    const anonymous = await anonymousSession.puiPaymentInstructions(ownedTransaction.id);
    expect(anonymous.status()).toBe(403);
    expect(await anonymous.text()).not.toContain(IBAN);

    const otherChannelSession = await PayPalStoreSession.withToken(otherChannel.accessKey, ownerSession.contextToken);
    const otherChannelResponse = await otherChannelSession.puiPaymentInstructions(ownedTransaction.id);
    expect([403, 404]).toContain(otherChannelResponse.status());
    expect(await otherChannelResponse.text()).not.toContain(IBAN);

    const ownerResponse = await ownerSession.puiPaymentInstructions(ownedTransaction.id);
    const ownerBody = await ownerResponse.text();
    expect(ownerResponse.status(), ownerBody.slice(0, 240)).toBe(200);
    expect(ownerBody).toContain(IBAN);
    expect(ownerBody).toContain(REFERENCE);

    const otherPaymentBefore = (await ReadOrderTransactionState(otherPaymentOrder.id)()).technicalName;
    const otherPaymentResponse = await ownerSession.puiPaymentInstructions(otherPayment.id);
    expect(otherPaymentResponse.status()).toBe(404);
    expect(await otherPaymentResponse.text()).not.toContain(IBAN);
    expect((await ReadOrderTransactionState(otherPaymentOrder.id)()).technicalName).toBe(otherPaymentBefore);

    const walletBefore = (await ReadOrderTransactionState(walletOrder.id)()).technicalName;
    const walletResponse = await ownerSession.puiPaymentInstructions(walletTransaction.id);
    expect(walletResponse.status()).not.toBe(200);
    expect(await walletResponse.text()).not.toContain(IBAN);
    expect((await ReadOrderTransactionState(walletOrder.id)()).technicalName).toBe(walletBefore);
});
