import { randomBytes } from 'node:crypto';
import { test, expect } from '@fixtures/AcceptanceTest';
import {
    createStorefrontSalesChannel,
    getStore,
    loginStoreCustomer,
    openStoreContext,
    readSalesChannel,
} from '@services/PayPalStoreApi';
import { setTransactionCustomFields, readTransactionCustomField } from '@services/PayPalTransaction';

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

test('Pay upon invoice instructions are returned only to the customer who owns the transaction', async ({
    request,
    AdminApiContext,
    TestDataService,
    ReadOrderTransactionState,
}) => {
    test.setTimeout(90_000);

    const salesChannel = await readSalesChannel(AdminApiContext, TestDataService.defaultSalesChannel.id);
    const otherChannel = await createStorefrontSalesChannel(TestDataService, salesChannel);
    const accessKey = salesChannel.accessKey;
    const owner = await TestDataService.createCustomer();
    const otherCustomer = await TestDataService.createCustomer();
    const product = await TestDataService.createBasicProduct();
    const ownedOrder = await TestDataService.createOrder([{ product, quantity: 1 }], owner);
    const otherPaymentOrder = await TestDataService.createOrder([{ product, quantity: 1 }], owner);
    const walletOrder = await TestDataService.createOrder([{ product, quantity: 1 }], owner);
    const ownedTransaction = await ReadOrderTransactionState(ownedOrder.id)();
    const otherPayment = await ReadOrderTransactionState(otherPaymentOrder.id)();
    const walletTransaction = await ReadOrderTransactionState(walletOrder.id)();

    await setTransactionCustomFields(AdminApiContext, ownedTransaction.id, {
        swag_paypal_pui_payment_instruction: INSTRUCTIONS,
    });
    await setTransactionCustomFields(AdminApiContext, walletTransaction.id, {
        swag_paypal_order_id: 'WALLETNOTPUIORDER1',
    });

    const stored = await readTransactionCustomField(
        AdminApiContext,
        ownedTransaction.id,
        'swag_paypal_pui_payment_instruction',
    );
    expect(stored, 'The transaction should keep the PayPal invoice instructions').toMatchObject({
        paymentReference: REFERENCE,
    });

    const storeContext = await openStoreContext(request, accessKey);
    const ownerToken = await loginStoreCustomer(request, accessKey, owner.email, owner.password, storeContext);
    const otherToken = await loginStoreCustomer(request, accessKey, otherCustomer.email, otherCustomer.password, storeContext);
    const unknownId = randomBytes(16).toString('hex');

    const unknownResponse = await getStore(
        request,
        accessKey,
        ownerToken,
        `paypal/pui/payment-instructions/${unknownId}`,
    );
    expect(unknownResponse.status()).toBe(404);
    expect(await unknownResponse.text()).not.toContain(IBAN);

    const otherCustomerResponse = await getStore(
        request,
        accessKey,
        otherToken,
        `paypal/pui/payment-instructions/${ownedTransaction.id}`,
    );
    expect(otherCustomerResponse.status()).toBe(unknownResponse.status());
    expect(await otherCustomerResponse.text()).not.toContain(IBAN);

    const anonymous = await getStore(
        request,
        accessKey,
        undefined,
        `paypal/pui/payment-instructions/${ownedTransaction.id}`,
    );
    expect(anonymous.status()).toBe(403);
    expect(await anonymous.text()).not.toContain(IBAN);

    const otherChannelResponse = await getStore(
        request,
        otherChannel.accessKey,
        ownerToken,
        `paypal/pui/payment-instructions/${ownedTransaction.id}`,
    );
    expect([403, 404]).toContain(otherChannelResponse.status());
    expect(await otherChannelResponse.text()).not.toContain(IBAN);

    const ownerResponse = await getStore(
        request,
        accessKey,
        ownerToken,
        `paypal/pui/payment-instructions/${ownedTransaction.id}`,
    );
    const ownerBody = await ownerResponse.text();
    expect(ownerResponse.status(), ownerBody.slice(0, 240)).toBe(200);
    expect(ownerBody).toContain(IBAN);
    expect(ownerBody).toContain(REFERENCE);

    const otherPaymentBefore = (await ReadOrderTransactionState(otherPaymentOrder.id)()).technicalName;
    const otherPaymentResponse = await getStore(
        request,
        accessKey,
        ownerToken,
        `paypal/pui/payment-instructions/${otherPayment.id}`,
    );
    expect(otherPaymentResponse.status()).toBe(404);
    expect(await otherPaymentResponse.text()).not.toContain(IBAN);
    expect((await ReadOrderTransactionState(otherPaymentOrder.id)()).technicalName).toBe(otherPaymentBefore);

    const walletBefore = (await ReadOrderTransactionState(walletOrder.id)()).technicalName;
    const walletResponse = await getStore(
        request,
        accessKey,
        ownerToken,
        `paypal/pui/payment-instructions/${walletTransaction.id}`,
    );
    expect(walletResponse.status()).not.toBe(200);
    expect(await walletResponse.text()).not.toContain(IBAN);
    expect((await ReadOrderTransactionState(walletOrder.id)()).technicalName).toBe(walletBefore);
});
