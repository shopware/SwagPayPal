type TransactionRecord = {
    id: string
    customFields?: Record<string, unknown> | null
};

export async function setTransactionCustomFields(
    AdminApiContext: FixtureTypes['AdminApiContext'],
    transactionId: string,
    customFields: Record<string, unknown>,
): Promise<void> {
    const response = await AdminApiContext.patch(`order-transaction/${transactionId}`, {
        data: {
            customFields,
        },
    });

    if (!response.ok()) {
        throw new Error(`Could not update order transaction ${transactionId}, HTTP ${response.status()}.`);
    }
}

export async function readTransactionCustomField(
    AdminApiContext: FixtureTypes['AdminApiContext'],
    transactionId: string,
    field: string,
): Promise<unknown> {
    const response = await AdminApiContext.post('search/order-transaction', {
        data: {
            limit: 1,
            ids: [transactionId],
        },
    });

    if (!response.ok()) {
        throw new Error(`Could not read order transaction ${transactionId}, HTTP ${response.status()}.`);
    }

    const json = await response.json() as { data: TransactionRecord[] };

    return json.data[0]?.customFields?.[field];
}
