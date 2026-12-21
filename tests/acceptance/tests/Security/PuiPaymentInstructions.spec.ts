import { randomBytes } from 'node:crypto';
import { test, expect } from '@fixtures/AcceptanceTest';
import type { APIResponse } from '@fixtures/AcceptanceTest';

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

async function expectInstructionsWithheld(response: APIResponse, status: 403 | 404) {
    expect(response.status()).toBe(status);
    const body = await response.text();
    expect(body).not.toContain(IBAN);
    expect(body).not.toContain(REFERENCE);
}

test('SEC-16 Only the owning customer can read payment instructions for a Pay Upon Invoice order', async ({
    TestDataService,
    ReadOrderTransactionState,
    ReadPaymentMethodId,
    StoreApiContext,
}) => {
    test.setTimeout(90_000);

    const ownerCustomer = await TestDataService.createCustomer();
    const otherCustomer = await TestDataService.createCustomer();
    const product = await TestDataService.createBasicProduct();
    const ownedOrder = await TestDataService.createOrder([{ product, quantity: 1 }], ownerCustomer);
    const otherPaymentOrder = await TestDataService.createOrder([{ product, quantity: 1 }], ownerCustomer);
    const ownedTransaction = await ReadOrderTransactionState(ownedOrder.id)();
    const otherPayment = await ReadOrderTransactionState(otherPaymentOrder.id)();

    await TestDataService.assignTransactionPaymentMethod(
        ownedTransaction.id,
        await ReadPaymentMethodId('swag_paypal_pui')(),
    );
    await TestDataService.setTransactionCustomFields(ownedTransaction.id, {
        swag_paypal_pui_payment_instruction: INSTRUCTIONS,
    });
    await TestDataService.assignTransactionPaymentMethod(
        otherPayment.id,
        await ReadPaymentMethodId('swag_paypal_paypal')(),
    );
    await TestDataService.setTransactionCustomFields(otherPayment.id, {
        swag_paypal_pui_payment_instruction: INSTRUCTIONS,
    });

    const instructionsPath = (id: string) => `paypal/pui/payment-instructions/${id}`;
    const path = instructionsPath(ownedTransaction.id);
    // StoreApiContext.login changes the worker-wide session. Keep each customer's login local to these requests.
    const signIn = async (customer: typeof ownerCustomer) => {
        const login = await StoreApiContext.post('account/login', {
            data: { username: customer.email, password: customer.password },
        });
        expect(login.ok(), 'The test customer must be signed in').toBeTruthy();
        const token = login.headers()['sw-context-token'];
        expect(token, 'The shop must issue a customer context').toBeTruthy();
        return { headers: { 'sw-context-token': token } };
    };

    await expectInstructionsWithheld(await StoreApiContext.get(path), 403);
    const owner = await signIn(ownerCustomer);
    const ownerResponse = await StoreApiContext.get(path, owner);
    expect(ownerResponse.status()).toBe(200);
    const ownerBody = await ownerResponse.text();
    expect(ownerBody).toContain(IBAN);
    expect(ownerBody).toContain(REFERENCE);

    const other = await signIn(otherCustomer);
    await expectInstructionsWithheld(await StoreApiContext.get(path, other), 404);
    await expectInstructionsWithheld(await StoreApiContext.get(instructionsPath(randomBytes(16).toString('hex')), owner), 404);
    await expectInstructionsWithheld(await StoreApiContext.get(instructionsPath(otherPayment.id), owner), 404);
    expect((await ReadOrderTransactionState(otherPaymentOrder.id)()).technicalName).toBe(otherPayment.technicalName);
});
