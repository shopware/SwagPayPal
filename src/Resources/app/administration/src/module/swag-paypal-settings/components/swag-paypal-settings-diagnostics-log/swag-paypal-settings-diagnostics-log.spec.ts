import { config, mount, type VueWrapper } from '@vue/test-utils';
import EntityCollection from '@shopware-ag/meteor-admin-sdk/es/_internals/data/EntityCollection';
import type { LOG_LEVEL } from 'SwagPayPal/constant/swag-paypal-settings.constant';
import SwagPayPalSettingsDiagnosticsLog from '.';

Shopware.Component.register('swag-paypal-settings-diagnostics-log', Promise.resolve(SwagPayPalSettingsDiagnosticsLog));

type Line = TEntity<'swag_paypal_log'>;
type Wrapper = Awaited<ReturnType<typeof createWrapper>>['wrapper'];

const SALES_CHANNEL_ID = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
const LINE_ID = '98432def39fc4624b33213a56b8c944d';

// lines like the ones of the API client or the browser reports have no Sales Channel
const SALES_CHANNEL_FILTER = {
    type: 'multi',
    operator: 'OR',
    queries: [
        { type: 'equals', field: 'salesChannelId', value: SALES_CHANNEL_ID },
        { type: 'equals', field: 'salesChannelId', value: null },
    ],
};

const stubs = {
    'mt-card': { template: '<div class="mt-card"><slot name="subtitle" /><slot name="grid" /></div>' },
    'sw-container': { template: '<div class="sw-container"><slot /></div>' },
    'sw-card-filter': {
        props: ['placeholder', 'initialSearchTerm'],
        emits: ['sw-card-filter-term-change'],
        template: '<input class="sw-card-filter" :placeholder="placeholder" :value="initialSearchTerm">',
    },
    'mt-select': {
        props: {
            modelValue: null,
            options: null,
            placeholder: null,
            enableMultiSelection: Boolean,
            small: Boolean,
        },
        emits: ['update:modelValue'],
        template: '<div class="mt-select" />',
    },
    'mt-banner': { props: ['variant'], template: '<div class="mt-banner"><slot /></div>' },
    'sw-label': { props: ['variant', 'appearance', 'size'], template: '<span class="sw-label"><slot /></span>' },
    'mt-button': { emits: ['click'], template: '<button class="mt-button" @click="$emit(\'click\')"><slot /></button>' },
    'mt-icon': true,
    'mt-link': { props: ['to', 'type'], template: '<a class="mt-link"><slot /></a>' },
    'sw-data-grid': {
        props: ['dataSource', 'columns', 'isLoading', 'showSelection', 'showActions'],
        template: `
            <div class="sw-data-grid">
                <div v-for="item in dataSource" :key="item.id" class="sw-data-grid__row">
                    <slot name="column-createdAt" :item="item" />
                    <slot name="column-level" :item="item" />
                    <slot name="column-message" :item="item" />
                </div>
            </div>`,
    },
    'sw-pagination': {
        props: ['page', 'limit', 'total', 'steps'],
        emits: ['page-change'],
        template: '<div class="sw-pagination" />',
    },
    'sw-modal': {
        props: ['title'],
        emits: ['modal-close'],
        template: '<div class="sw-modal"><slot /><slot name="modal-footer" /></div>',
    },
};

function createLine(line: Partial<Omit<Line, 'id'>> & { id?: string } = {}): Line {
    return {
        id: LINE_ID,
        level: 400,
        code: 'CHECKOUT_PAYMENT_FAILED',
        message: 'Could not capture PayPal order 5O190127TN364715T',
        context: { orderId: '5O190127TN364715T' },
        extra: { uid: 'abc' },
        createdAt: '2026-11-20T14:30:15.000+00:00',
        ...line,
    } as Line;
}

function createLines(lines: Line[], total = lines.length) {
    return new EntityCollection<'swag_paypal_log'>('/swag-paypal-log', 'swag_paypal_log', Shopware.Context.api, null, lines, total);
}

async function createWrapper({
    lines = createLines([createLine()]),
    privileges = ['swag_paypal_log:read'],
    codes = ['API_REQUEST_FAILED', 'CHECKOUT_PAYMENT_FAILED'],
}: {
    lines?: ReturnType<typeof createLines>;
    privileges?: string[];
    codes?: string[];
} = {}) {
    const logSearch = jest.fn((criteria: TCriteria) => {
        if (criteria.aggregations.length > 0) {
            return Promise.resolve({ aggregations: { codes: { buckets: codes.map((key) => ({ key, count: 1 })) } } });
        }

        return Promise.resolve(lines);
    });

    const wrapper = mount(
        await Shopware.Component.build('swag-paypal-settings-diagnostics-log') as typeof SwagPayPalSettingsDiagnosticsLog,
        {
            global: {
                stubs,
                provide: {
                    acl: { can: (privilege: string) => privileges.includes(privilege) },
                    repositoryFactory: {
                        create: jest.fn(() => ({ search: logSearch })),
                    },
                },
            },
        },
    );
    await flushPromises();

    return { wrapper, logSearch };
}

function vmOf(wrapper: Wrapper, selector: string) {
    return (wrapper.findComponent(selector) as VueWrapper).vm as unknown as {
        $props: Record<string, unknown>;
        $emit: (event: string, ...args: unknown[]) => void;
    };
}

async function emit(wrapper: Wrapper, selector: string, event: string, ...args: unknown[]) {
    vmOf(wrapper, selector).$emit(event, ...args);
    await flushPromises();
}

const search = (wrapper: Wrapper, term: string) => emit(wrapper, '.sw-card-filter', 'sw-card-filter-term-change', term);

const propsOf = (wrapper: Wrapper, selector: string) => vmOf(wrapper, selector).$props;

function select(wrapper: Wrapper, name: 'period' | 'level' | 'code') {
    return propsOf(wrapper, `.swag-paypal-settings-diagnostics-log__${name}-filter`);
}

const selectValues = (wrapper: Wrapper, name: 'period' | 'level' | 'code', values: unknown) => emit(
    wrapper,
    `.swag-paypal-settings-diagnostics-log__${name}-filter`,
    'update:modelValue',
    values,
);

async function changePage(wrapper: Wrapper, page: number, limit = 25) {
    await emit(wrapper, '.sw-pagination', 'page-change', { page, limit });
}

function lineCriteria(logSearch: jest.Mock): TCriteria[] {
    return logSearch.mock.calls.map(([criteria]) => criteria as TCriteria).filter((c) => c.aggregations.length === 0);
}

function codeCriteria(logSearch: jest.Mock): TCriteria[] {
    return logSearch.mock.calls.map(([criteria]) => criteria as TCriteria).filter((c) => c.aggregations.length > 0);
}

function deferred<T>() {
    let resolve!: (value: T) => void;
    const promise = new Promise<T>((done) => { resolve = done; });

    return { promise, resolve };
}

const lastLineCriteria = (logSearch: jest.Mock) => lineCriteria(logSearch).at(-1) as TCriteria;
const lastCodeCriteria = (logSearch: jest.Mock) => codeCriteria(logSearch).at(-1) as TCriteria;

describe('swag-paypal-settings-diagnostics-log', () => {
    beforeAll(() => {
        // i18n-t renders the link only for a message with its placeholders
        const i18n = config.global.plugins.find((plugin) => 'global' in plugin) as unknown as {
            global: { mergeLocaleMessage: (locale: string, messages: Record<string, string>) => void };
        };
        i18n.global.mergeLocaleMessage('en', {
            'swag-paypal-settings.diagnostics.log.subtitle': 'Level {level}, change it in the {advanced} tab.',
            'swag-paypal-settings.tabs.advanced': 'Advanced',
        });
    });

    describe('lines', () => {
        it('should load the newest lines first', async () => {
            const { logSearch } = await createWrapper();

            const criteria = lastLineCriteria(logSearch);
            expect(criteria.page).toBe(1);
            expect(criteria.limit).toBe(25);
            expect(criteria.sortings).toEqual([
                { field: 'createdAt', order: 'DESC', naturalSorting: false },
                { field: 'id', order: 'DESC', naturalSorting: false },
            ]);
            expect(criteria.totalCountMode).toBe(1);
            expect(criteria.filters).toEqual([]);
        });

        it('should load the lines of the selected Sales Channel and the ones without a Sales Channel', async () => {
            Shopware.Store.get('swagPayPalSettings').salesChannel = SALES_CHANNEL_ID;

            const { logSearch } = await createWrapper();

            expect(lastLineCriteria(logSearch).filters).toEqual([SALES_CHANNEL_FILTER]);
        });

        it('should reload the first page when the Sales Channel changes', async () => {
            const { wrapper, logSearch } = await createWrapper({ lines: createLines([createLine()], 60) });
            await changePage(wrapper, 2);
            const before = lineCriteria(logSearch).length;

            Shopware.Store.get('swagPayPalSettings').salesChannel = SALES_CHANNEL_ID;
            await flushPromises();

            expect(lineCriteria(logSearch)).toHaveLength(before + 1);
            expect(lastLineCriteria(logSearch).page).toBe(1);
            expect(lastLineCriteria(logSearch).filters).toEqual([SALES_CHANNEL_FILTER]);

            Shopware.Store.get('swagPayPalSettings').salesChannel = null;
            await flushPromises();
            expect(lastLineCriteria(logSearch).filters).toEqual([]);
        });

        it('should search message, code, context and extra and go back to the first page', async () => {
            const { wrapper, logSearch } = await createWrapper({ lines: createLines([createLine()], 60) });
            await changePage(wrapper, 2);
            expect(lastLineCriteria(logSearch).page).toBe(2);

            expect(wrapper.find('.sw-card-filter').attributes('placeholder'))
                .toBe('swag-paypal-settings.diagnostics.log.searchPlaceholder');
            await search(wrapper, ' 5O190127TN364715T ');

            const criteria = lastLineCriteria(logSearch);
            expect(criteria.page).toBe(1);
            expect(criteria.filters).toEqual([{
                type: 'multi',
                operator: 'OR',
                queries: ['message', 'code', 'context', 'extra'].map((field) => ({
                    type: 'contains',
                    field,
                    value: '5O190127TN364715T',
                })),
            }]);
        });

        it.each([
            ['level', [400, 500], 'level', '400|500'],
            ['code', ['API_REQUEST_FAILED'], 'code', 'API_REQUEST_FAILED'],
        ] as const)('should filter by the %s and go back to the first page', async (name, values, field, value) => {
            const { wrapper, logSearch } = await createWrapper({ lines: createLines([createLine()], 60) });
            await changePage(wrapper, 2);

            await selectValues(wrapper, name, [...values]);

            const criteria = lastLineCriteria(logSearch);
            expect(criteria.page).toBe(1);
            expect(criteria.filters).toEqual([{ type: 'equalsAny', field, value }]);

            await selectValues(wrapper, name, []);
            expect(lastLineCriteria(logSearch).filters).toEqual([]);
        });

        it('should combine the Sales Channel, the search, the level and the code', async () => {
            Shopware.Store.get('swagPayPalSettings').salesChannel = SALES_CHANNEL_ID;
            const { wrapper, logSearch } = await createWrapper();

            await search(wrapper, 'abc');
            await selectValues(wrapper, 'level', [400]);
            await selectValues(wrapper, 'code', ['API_REQUEST_FAILED']);

            expect(lastLineCriteria(logSearch).filters.map((filter) => filter.type))
                .toEqual(['multi', 'multi', 'equalsAny', 'equalsAny']);
        });

        describe('period', () => {
            const NOW = new Date('2026-11-27T12:00:00.000Z');

            beforeEach(() => {
                jest.useFakeTimers({ doNotFake: ['nextTick', 'setImmediate', 'setTimeout', 'queueMicrotask'] });
                jest.setSystemTime(NOW);
            });

            afterEach(() => {
                jest.useRealTimers();
            });

            it('should add no range for all time', async () => {
                const { wrapper, logSearch } = await createWrapper();

                expect(select(wrapper, 'period').modelValue).toBe('all');
                expect(lastLineCriteria(logSearch).filters).toEqual([]);
            });

            it.each([
                ['hour', '2026-11-27T11:00:00.000Z'],
                ['day', '2026-11-26T12:00:00.000Z'],
                ['week', '2026-11-20T12:00:00.000Z'],
            ])('should load the lines of the last %s and go back to the first page', async (period, from) => {
                const { wrapper, logSearch } = await createWrapper({ lines: createLines([createLine()], 60) });
                await changePage(wrapper, 2);

                await selectValues(wrapper, 'period', period);

                const criteria = lastLineCriteria(logSearch);
                expect(criteria.page).toBe(1);
                expect(criteria.filters).toEqual([{ type: 'range', field: 'createdAt', parameters: { gte: from } }]);
            });

            it('should move the window on reload and not narrow the code options', async () => {
                const { wrapper, logSearch } = await createWrapper();
                await selectValues(wrapper, 'period', 'hour');

                jest.setSystemTime(new Date('2026-11-27T12:30:00.000Z'));
                await wrapper.find('.swag-paypal-settings-diagnostics-log__reload').trigger('click');
                await flushPromises();

                expect(lastLineCriteria(logSearch).filters).toEqual([
                    { type: 'range', field: 'createdAt', parameters: { gte: '2026-11-27T11:30:00.000Z' } },
                ]);
                expect(lastCodeCriteria(logSearch).filters).toEqual([
                    { type: 'not', operator: 'AND', queries: [{ type: 'equals', field: 'code', value: null }] },
                ]);
            });

            it('should offer the periods and count as a filter', async () => {
                const { wrapper } = await createWrapper({ lines: createLines([]) });

                expect((select(wrapper, 'period').options as { value: string }[]).map((option) => option.value))
                    .toEqual(['all', 'hour', 'day', 'week']);

                await selectValues(wrapper, 'period', 'day');
                expect(wrapper.find('.swag-paypal-settings-diagnostics-log__empty').text())
                    .toBe('swag-paypal-settings.diagnostics.log.emptyFiltered');
            });
        });

        it('should offer the levels from critical to debug', async () => {
            const { wrapper } = await createWrapper();

            const options = select(wrapper, 'level').options as { value: number }[];
            expect(options.map((option) => option.value)).toEqual([500, 400, 300, 250, 200, 100]);
            expect(select(wrapper, 'level').placeholder).toBe('swag-paypal-settings.diagnostics.log.filter.level');
            expect(select(wrapper, 'level').enableMultiSelection).toBe(true);
        });

        it('should load the page and the page size from the pagination', async () => {
            const { wrapper, logSearch } = await createWrapper({ lines: createLines([createLine()], 120) });

            expect(propsOf(wrapper, '.sw-pagination')).toEqual(expect.objectContaining({
                page: 1,
                limit: 25,
                total: 120,
                steps: [25, 50, 100],
            }));

            await changePage(wrapper, 3, 50);

            expect(lastLineCriteria(logSearch).page).toBe(3);
            expect(lastLineCriteria(logSearch).limit).toBe(50);
        });
    });

    describe('load error', () => {
        const ERROR = '.swag-paypal-settings-diagnostics-log__error';

        async function createFailedWrapper() {
            const result = await createWrapper({ lines: createLines([createLine()], 60) });
            result.wrapper.vm.logRepository.search = jest.fn(() => Promise.reject({
                response: { data: { errors: [{ code: 'FAILED', detail: 'database down' }] } },
            }));
            await result.wrapper.vm.loadLines();
            await flushPromises();

            return result;
        }

        it('should show an error state instead of the old lines, the pagination and the empty text', async () => {
            const { wrapper } = await createFailedWrapper();

            expect(wrapper.vm.loadError).toBe('database down');
            expect(wrapper.find(ERROR).text()).toContain('swag-paypal-settings.diagnostics.log.errorMessage');
            expect(wrapper.find(ERROR).text()).toContain('swag-paypal-settings.diagnostics.log.reload');
            expect(wrapper.find('.sw-data-grid').exists()).toBe(false);
            expect(wrapper.find('.sw-pagination').exists()).toBe(false);
            expect(wrapper.find('.swag-paypal-settings-diagnostics-log__empty').exists()).toBe(false);
            expect(wrapper.vm.isLoading).toBe(false);
        });

        it('should show the error state for a failure without a message', async () => {
            const { wrapper } = await createWrapper();
            wrapper.vm.logRepository.search = jest.fn(() => Promise.reject(new Error('failed')));

            await wrapper.vm.loadLines();
            await flushPromises();

            expect(wrapper.find(ERROR).exists()).toBe(true);
        });

        it('should keep the toolbar', async () => {
            const { wrapper } = await createFailedWrapper();

            expect(wrapper.find('.swag-paypal-settings-diagnostics-log__reload').exists()).toBe(true);
            expect(wrapper.find('.sw-card-filter').exists()).toBe(true);
            expect(wrapper.find('.swag-paypal-settings-diagnostics-log__period-filter').exists()).toBe(true);
        });

        it('should reload from the error state and show the grid again after a success', async () => {
            const { wrapper } = await createFailedWrapper();
            wrapper.vm.logRepository.search = jest.fn((criteria: TCriteria) => Promise.resolve(
                criteria.aggregations.length > 0 ? { aggregations: {} } as unknown as ReturnType<typeof createLines> : createLines([createLine()]),
            ));

            await wrapper.find('.swag-paypal-settings-diagnostics-log__error-reload').trigger('click');
            await flushPromises();

            expect(wrapper.vm.logRepository.search).toHaveBeenCalledTimes(2);
            expect(wrapper.vm.loadError).toBeNull();
            expect(wrapper.find(ERROR).exists()).toBe(false);
            expect(wrapper.find('.sw-data-grid').exists()).toBe(true);
        });

        it('should reset the error when a new request starts', async () => {
            const { wrapper } = await createFailedWrapper();
            wrapper.vm.logRepository.search = jest.fn(() => new Promise(() => {}));

            wrapper.vm.loadLines();

            expect(wrapper.vm.loadError).toBeNull();
        });

        it('should not change anything when a superseded request fails', async () => {
            const { wrapper } = await createWrapper();
            const newer = deferred<ReturnType<typeof createLines>>();
            wrapper.vm.logRepository.search = jest.fn()
                .mockReturnValueOnce(Promise.reject(new Error('failed')))
                .mockReturnValueOnce(newer.promise);

            const first = wrapper.vm.loadLines();
            const second = wrapper.vm.loadLines();
            await first;

            expect(wrapper.vm.loadError).toBeNull();
            expect(wrapper.vm.isLoading).toBe(true);

            newer.resolve(createLines([createLine()]));
            await second;

            expect(wrapper.vm.loadError).toBeNull();
            expect(wrapper.find('.sw-data-grid').exists()).toBe(true);
        });
    });

    describe('superseded requests', () => {
        it('should ignore a response that arrives after the one of a newer request', async () => {
            const { wrapper } = await createWrapper();
            const older = deferred<ReturnType<typeof createLines>>();
            const newer = deferred<ReturnType<typeof createLines>>();
            wrapper.vm.logRepository.search = jest.fn()
                .mockReturnValueOnce(older.promise)
                .mockReturnValueOnce(newer.promise);

            const first = wrapper.vm.loadLines();
            const second = wrapper.vm.loadLines();

            newer.resolve(createLines([createLine({ id: 'newer' })], 1));
            await second;
            older.resolve(createLines([createLine({ id: 'older' })], 7));
            await first;

            expect([...(wrapper.vm.lines as Line[])].map((line) => line.id)).toEqual(['newer']);
            expect(wrapper.vm.total).toBe(1);
            expect(wrapper.vm.isLoading).toBe(false);
        });

        it('should keep loading until the newest request answers', async () => {
            const { wrapper } = await createWrapper();
            const older = deferred<ReturnType<typeof createLines>>();
            const newer = deferred<ReturnType<typeof createLines>>();
            wrapper.vm.logRepository.search = jest.fn()
                .mockReturnValueOnce(older.promise)
                .mockReturnValueOnce(newer.promise);

            const first = wrapper.vm.loadLines();
            const second = wrapper.vm.loadLines();

            older.resolve(createLines([createLine({ id: 'older' })]));
            await first;

            expect(wrapper.vm.isLoading).toBe(true);

            newer.resolve(createLines([createLine({ id: 'newer' })]));
            await second;

            expect([...(wrapper.vm.lines as Line[])].map((line) => line.id)).toEqual(['newer']);
            expect(wrapper.vm.isLoading).toBe(false);
        });

        it('should drop the pending lines of the previous Sales Channel while its code options load', async () => {
            const { wrapper } = await createWrapper({ lines: createLines([]) });
            const pending = deferred<ReturnType<typeof createLines>>();
            const options = deferred<unknown>();
            wrapper.vm.logRepository.search = jest.fn()
                .mockReturnValueOnce(pending.promise)
                .mockReturnValueOnce(options.promise)
                .mockResolvedValueOnce(createLines([createLine({ id: 'current' })]));

            const request = wrapper.vm.loadLines();
            Shopware.Store.get('swagPayPalSettings').salesChannel = SALES_CHANNEL_ID;
            await flushPromises();

            pending.resolve(createLines([createLine({ id: 'previous' })]));
            await request;

            expect(wrapper.vm.lines).toHaveLength(0);
            expect(wrapper.vm.isLoading).toBe(true);

            options.resolve({ aggregations: { codes: { buckets: [] } } });
            await flushPromises();

            expect([...(wrapper.vm.lines as Line[])].map((line) => line.id)).toEqual(['current']);
            expect(wrapper.vm.isLoading).toBe(false);
        });

        it('should ignore a code options response that arrives after the one of a newer request', async () => {
            const { wrapper } = await createWrapper();
            const older = deferred<unknown>();
            const newer = deferred<unknown>();
            wrapper.vm.logRepository.search = jest.fn()
                .mockReturnValueOnce(older.promise)
                .mockReturnValueOnce(newer.promise);

            const first = wrapper.vm.loadFilterOptions();
            const second = wrapper.vm.loadFilterOptions();

            newer.resolve({ aggregations: { codes: { buckets: [{ key: 'NEWER' }] } } });
            await second;
            older.resolve({ aggregations: { codes: { buckets: [{ key: 'OLDER' }] } } });
            await first;

            expect(wrapper.vm.codes).toEqual(['NEWER']);
        });
    });

    describe('code options', () => {
        it('should aggregate the codes of all lines', async () => {
            const { wrapper, logSearch } = await createWrapper();

            expect(lastCodeCriteria(logSearch).aggregations[0])
                .toEqual(expect.objectContaining({ type: 'terms', name: 'codes', field: 'code' }));
            expect((select(wrapper, 'code').options as { value: string }[]).map((option) => option.value))
                .toEqual(['API_REQUEST_FAILED', 'CHECKOUT_PAYMENT_FAILED']);
        });

        it('should sort the codes in the database without counting the lines', async () => {
            const { logSearch } = await createWrapper();

            const criteria = lastCodeCriteria(logSearch);
            expect(criteria.totalCountMode).toBe(0);
            expect(criteria.aggregations[0]).toEqual(expect.objectContaining({
                type: 'terms',
                sort: { field: 'code', order: 'ASC', naturalSorting: false },
            }));
        });

        it('should not narrow them by the search or the level', async () => {
            const { wrapper, logSearch } = await createWrapper();
            const before = codeCriteria(logSearch).length;

            await search(wrapper, 'abc');
            await selectValues(wrapper, 'level', [400]);

            expect(codeCriteria(logSearch)).toHaveLength(before);
            expect(lastCodeCriteria(logSearch).filters).toEqual([
                { type: 'not', operator: 'AND', queries: [{ type: 'equals', field: 'code', value: null }] },
            ]);
        });

        it('should be scoped to the selected Sales Channel and reloaded when it changes', async () => {
            const { logSearch } = await createWrapper();
            expect(codeCriteria(logSearch)).toHaveLength(1);

            Shopware.Store.get('swagPayPalSettings').salesChannel = SALES_CHANNEL_ID;
            await flushPromises();

            expect(codeCriteria(logSearch)).toHaveLength(2);
            expect(lastCodeCriteria(logSearch).filters).toContainEqual(SALES_CHANNEL_FILTER);
        });

        it('should drop selected codes without lines in the new Sales Channel', async () => {
            const codes = ['API_REQUEST_FAILED', 'CHECKOUT_PAYMENT_FAILED'];
            const { wrapper, logSearch } = await createWrapper({ codes });
            await selectValues(wrapper, 'code', ['API_REQUEST_FAILED', 'CHECKOUT_PAYMENT_FAILED']);

            codes.splice(0, 1);
            Shopware.Store.get('swagPayPalSettings').salesChannel = SALES_CHANNEL_ID;
            await flushPromises();

            expect(select(wrapper, 'code').modelValue).toEqual(['CHECKOUT_PAYMENT_FAILED']);
            expect(lastLineCriteria(logSearch).filters)
                .toContainEqual({ type: 'equalsAny', field: 'code', value: 'CHECKOUT_PAYMENT_FAILED' });
        });

        it('should clear the options and the selected codes when loading them for a new Sales Channel fails', async () => {
            const { wrapper } = await createWrapper();
            await selectValues(wrapper, 'code', ['API_REQUEST_FAILED']);

            const failingCodes = jest.fn((criteria: TCriteria) => (criteria.aggregations.length > 0
                ? Promise.reject(new Error('failed'))
                : Promise.resolve(createLines([createLine()]))));
            wrapper.vm.logRepository.search = failingCodes;
            Shopware.Store.get('swagPayPalSettings').salesChannel = SALES_CHANNEL_ID;
            await flushPromises();

            expect(select(wrapper, 'code').options).toEqual([]);
            expect(select(wrapper, 'code').modelValue).toEqual([]);
            expect(lastLineCriteria(failingCodes).filters)
                .not.toContainEqual(expect.objectContaining({ type: 'equalsAny', field: 'code' }));
        });
    });

    describe('reload', () => {
        it('should reload the lines and the code options on the first page and keep the filters', async () => {
            const { wrapper, logSearch } = await createWrapper({ lines: createLines([createLine()], 60) });
            await search(wrapper, 'abc');
            await changePage(wrapper, 2);
            const lines = lineCriteria(logSearch).length;
            const codes = codeCriteria(logSearch).length;

            await wrapper.find('.swag-paypal-settings-diagnostics-log__reload').trigger('click');
            await flushPromises();

            expect(lineCriteria(logSearch)).toHaveLength(lines + 1);
            expect(codeCriteria(logSearch)).toHaveLength(codes + 1);
            expect(lastLineCriteria(logSearch).page).toBe(1);
            expect(lastLineCriteria(logSearch).filters).toHaveLength(1);
        });

        it('should have an accessible label', async () => {
            const { wrapper } = await createWrapper();

            expect(wrapper.find('.swag-paypal-settings-diagnostics-log__reload').attributes('aria-label'))
                .toBe('swag-paypal-settings.diagnostics.log.reload');
        });
    });

    describe('subtitle', () => {
        it.each([
            [undefined, 'swag-paypal-settings.logs.level.warning'],
            [100, 'swag-paypal-settings.logs.level.debug'],
            [0, 'swag-paypal-settings.logs.level.off'],
        ])('should name the stored log level %s', async (logLevel, levelLabel) => {
            if (logLevel !== undefined) {
                Shopware.Store.get('swagPayPalSettings').setConfig(null, { 'SwagPayPal.settings.logLevel': logLevel as LOG_LEVEL });
            }

            const { wrapper } = await createWrapper();

            expect(wrapper.find('.swag-paypal-settings-diagnostics-log__subtitle').text())
                .toBe(`Level ${levelLabel}, change it in the swag-paypal-settings.tabs.advanced tab.`);
        });

        it('should link to the log level setting in the Advanced tab', async () => {
            const { wrapper } = await createWrapper();

            const link = wrapper.find('.swag-paypal-settings-diagnostics-log__subtitle .mt-link');
            const linkProps = propsOf(wrapper, '.swag-paypal-settings-diagnostics-log__subtitle .mt-link');
            expect(linkProps.type).toBe('internal');
            expect(linkProps.to).toEqual({ name: 'swag.paypal.settings.index.advanced' });
            expect(link.text()).toBe('swag-paypal-settings.tabs.advanced');
        });
    });

    describe('grid', () => {
        it('should show the lines without selection and actions', async () => {
            const { wrapper } = await createWrapper();

            const grid = propsOf(wrapper, '.sw-data-grid');
            expect(grid.showSelection).toBe(false);
            expect(grid.showActions).toBe(false);
            expect((grid.columns as { property: string; sortable: boolean }[])
                .map(({ property, sortable }) => [property, sortable]))
                .toEqual([['createdAt', false], ['level', false], ['code', false], ['message', false]]);
            expect(grid.dataSource).toHaveLength(1);
        });

        it('should show the full time and the level as a badge', async () => {
            const { wrapper } = await createWrapper();

            expect(wrapper.find('.sw-data-grid__row').text()).toContain(wrapper.vm.formatTime('2026-11-20T14:30:15.000+00:00'));
            expect(propsOf(wrapper, '.swag-paypal-settings-diagnostics-log__level'))
                .toEqual(expect.objectContaining({ variant: 'danger', appearance: 'pill', size: 'small' }));
            expect(wrapper.find('.swag-paypal-settings-diagnostics-log__level').text())
                .toBe('swag-paypal-settings.logs.level.error');
        });

        it.each([
            [100, 'neutral'],
            [200, 'info'],
            [250, 'info'],
            [300, 'warning'],
            [400, 'danger'],
            [500, 'danger'],
        ])('should show level %i as a %s label', async (level, variant) => {
            const { wrapper } = await createWrapper({ lines: createLines([createLine({ level })]) });

            expect(propsOf(wrapper, '.swag-paypal-settings-diagnostics-log__level').variant).toBe(variant);
        });
    });

    describe('empty state', () => {
        it('should show an empty text instead of the grid', async () => {
            const { wrapper } = await createWrapper({ lines: createLines([]) });

            expect(wrapper.find('.swag-paypal-settings-diagnostics-log__empty').text())
                .toBe('swag-paypal-settings.diagnostics.log.empty');
            expect(wrapper.find('.sw-data-grid').exists()).toBe(false);
        });

        it('should say that no logs are stored when the level is off', async () => {
            Shopware.Store.get('swagPayPalSettings').setConfig(null, { 'SwagPayPal.settings.logLevel': 0 });

            const { wrapper } = await createWrapper({ lines: createLines([]) });

            expect(wrapper.find('.swag-paypal-settings-diagnostics-log__empty').text())
                .toBe('swag-paypal-settings.diagnostics.log.emptyOff');
        });

        it('should say that no line matches while searching', async () => {
            Shopware.Store.get('swagPayPalSettings').setConfig(null, { 'SwagPayPal.settings.logLevel': 0 });

            const { wrapper } = await createWrapper({ lines: createLines([]) });
            await search(wrapper, 'abc');

            expect(wrapper.find('.swag-paypal-settings-diagnostics-log__empty').text())
                .toBe('swag-paypal-settings.diagnostics.log.emptyFiltered');
        });

        it.each(['level', 'code'] as const)('should say that no line matches while filtering by the %s', async (name) => {
            const { wrapper } = await createWrapper({ lines: createLines([]) });

            await selectValues(wrapper, name, name === 'level' ? [400] : ['API_REQUEST_FAILED']);

            expect(wrapper.find('.swag-paypal-settings-diagnostics-log__empty').text())
                .toBe('swag-paypal-settings.diagnostics.log.emptyFiltered');
        });

        it('should keep the grid while loading', async () => {
            const { wrapper } = await createWrapper({ lines: createLines([]) });
            await wrapper.setData({ isLoading: true });

            expect(wrapper.find('.swag-paypal-settings-diagnostics-log__empty').exists()).toBe(false);
            expect(wrapper.find('.sw-data-grid').exists()).toBe(true);
        });
    });

    describe('details', () => {
        const openDetails = async (wrapper: Wrapper) => {
            await wrapper.find('.swag-paypal-settings-diagnostics-log__message').trigger('click');
            await flushPromises();
        };

        it('should open a line from its message with the message, context and extra', async () => {
            const { wrapper } = await createWrapper({
                lines: createLines([createLine({ context: { orderId: 'abc', nested: { a: 1 } }, extra: { uid: 'xyz' } })]),
            });
            expect(wrapper.find('.sw-modal').exists()).toBe(false);

            await openDetails(wrapper);

            const modal = wrapper.find('.swag-paypal-settings-diagnostics-log-detail');
            expect(modal.exists()).toBe(true);
            expect(modal.find('.swag-paypal-settings-diagnostics-log-detail__message').text())
                .toBe('Could not capture PayPal order 5O190127TN364715T');
            expect(modal.find('.swag-paypal-settings-diagnostics-log-detail__code').text()).toBe('CHECKOUT_PAYMENT_FAILED');
            expect(propsOf(wrapper, '.swag-paypal-settings-diagnostics-log-detail__level').variant).toBe('danger');
            expect(modal.find('.swag-paypal-settings-diagnostics-log-detail__context').text())
                .toBe(JSON.stringify({ orderId: 'abc', nested: { a: 1 } }, null, 2));
            expect(modal.find('.swag-paypal-settings-diagnostics-log-detail__extra').text())
                .toBe(JSON.stringify({ uid: 'xyz' }, null, 2));
        });

        it('should show an empty value as an empty object', async () => {
            const { wrapper } = await createWrapper({ lines: createLines([createLine({ context: null, extra: undefined })]) });

            await openDetails(wrapper);

            expect(wrapper.find('.swag-paypal-settings-diagnostics-log-detail__context').text()).toBe('{}');
            expect(wrapper.find('.swag-paypal-settings-diagnostics-log-detail__extra').text()).toBe('{}');
        });

        it('should close the line with the button and with the modal', async () => {
            const { wrapper } = await createWrapper();

            await openDetails(wrapper);
            await wrapper.find('.sw-modal .mt-button').trigger('click');
            expect(wrapper.find('.sw-modal').exists()).toBe(false);

            await openDetails(wrapper);
            await emit(wrapper, '.sw-modal', 'modal-close');
            expect(wrapper.find('.sw-modal').exists()).toBe(false);
        });
    });

    describe('showing entries', () => {
        it('should search the term with the other filters reset, on the first page, and scroll to the card', async () => {
            const scrollIntoView = jest.fn();
            Element.prototype.scrollIntoView = scrollIntoView;
            const { wrapper, logSearch } = await createWrapper({ lines: createLines([createLine()], 60) });
            await changePage(wrapper, 2);
            await selectValues(wrapper, 'level', [400]);
            await selectValues(wrapper, 'code', ['API_REQUEST_FAILED']);
            await selectValues(wrapper, 'period', 'hour');

            await wrapper.vm.showEntries({ term: 'EXPRESS_CALLBACK' });
            await flushPromises();

            const criteria = lastLineCriteria(logSearch);
            expect(criteria.page).toBe(1);
            expect(criteria.filters).toEqual([{
                type: 'multi',
                operator: 'OR',
                queries: ['message', 'code', 'context', 'extra'].map((field) => ({
                    type: 'contains',
                    field,
                    value: 'EXPRESS_CALLBACK',
                })),
            }]);
            expect(select(wrapper, 'level').modelValue).toEqual([]);
            expect(select(wrapper, 'code').modelValue).toEqual([]);
            expect(select(wrapper, 'period').modelValue).toBe('all');
            expect(propsOf(wrapper, '.sw-card-filter').initialSearchTerm).toBe('EXPRESS_CALLBACK');
            expect(scrollIntoView).toHaveBeenCalledTimes(1);
        });

        it('should filter by the code and the level, without a search for null', async () => {
            Element.prototype.scrollIntoView = jest.fn();
            const { wrapper, logSearch } = await createWrapper();
            await search(wrapper, 'abc');

            await wrapper.vm.showEntries({ term: null, code: 'API_REQUEST_FAILED', level: 400 });
            await flushPromises();

            expect(lastLineCriteria(logSearch).filters).toEqual([
                { type: 'equalsAny', field: 'level', value: '400' },
                { type: 'equalsAny', field: 'code', value: 'API_REQUEST_FAILED' },
            ]);
            expect(select(wrapper, 'level').modelValue).toEqual([400]);
            expect(select(wrapper, 'code').modelValue).toEqual(['API_REQUEST_FAILED']);
            expect(propsOf(wrapper, '.sw-card-filter').initialSearchTerm).toBe('');
        });
    });

    it('should be hidden and not load without the privilege', async () => {
        const { wrapper, logSearch } = await createWrapper({ privileges: [] });

        expect(logSearch).not.toHaveBeenCalled();
        expect(wrapper.find('.mt-card').exists()).toBe(false);
    });
});
