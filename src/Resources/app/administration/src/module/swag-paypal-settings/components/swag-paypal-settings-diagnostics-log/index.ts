import type * as PayPal from 'SwagPayPal/types';
import { formatDiagnosticsDate, type LogEntriesFilter } from 'SwagPayPal/constant/swag-paypal-diagnostics.constant';
import { LOG_ENTRY_LEVEL_NAMES, LOG_LEVELS } from 'SwagPayPal/constant/swag-paypal-settings.constant';
import template from './swag-paypal-settings-diagnostics-log.html.twig';
import './swag-paypal-settings-diagnostics-log.scss';

const { Criteria } = Shopware.Data;

// Meteor color token groups
type LevelTone = 'critical' | 'attention' | 'brand' | 'secondary';

interface SelectOption<T> {
    value: T;
    label: string;
}

const PAGE_LIMIT = 25;

/**
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: [
        'acl',
        'repositoryFactory',
        'SwagPayPalDiagnosticsService',
    ],

    mixins: [
        Shopware.Mixin.getByName('swag-paypal-notification'),
    ],

    data(): {
        lines: TEntityCollection<'swag_paypal_log'> | [];
        page: number;
        limit: number;
        total: number;
        isLoading: boolean;
        searchTerm: string;
        selectedLevels: number[];
        detailLineId: string | null;
        loadError: string | null;
        isDisabledByEnvironment: boolean;
        searchFieldKey: number;
    } {
        return {
            lines: [],
            page: 1,
            limit: PAGE_LIMIT,
            total: 0,
            isLoading: false,
            searchTerm: '',
            selectedLevels: [],
            detailLineId: null,
            loadError: null,
            isDisabledByEnvironment: false,
            searchFieldKey: 0,
        };
    },

    computed: {
        settingsStore() {
            return Shopware.Store.get('swagPayPalSettings');
        },

        logRepository(): TRepository<'swag_paypal_log'> {
            return this.repositoryFactory.create('swag_paypal_log');
        },

        salesChannelFilter() {
            if (!this.settingsStore.salesChannel) {
                return null;
            }

            // lines without a Sales Channel, like the ones of the API client, belong to every Sales Channel
            return Criteria.multi('OR', [
                Criteria.equals('salesChannelId', this.settingsStore.salesChannel),
                Criteria.equals('salesChannelId', null),
            ]);
        },

        levelOptions(): SelectOption<number>[] {
            return Object.keys(LOG_ENTRY_LEVEL_NAMES)
                .map((level) => ({ value: Number(level), label: this.levelLabel(Number(level)) }))
                .reverse();
        },

        isFiltered(): boolean {
            return this.searchTerm.trim() !== '' || this.selectedLevels.length > 0;
        },

        logLevel(): number {
            // the default of `Settings::LOG_LEVEL`
            return this.settingsStore.getRoot('SwagPayPal.settings.logLevel') ?? LOG_LEVELS.warning;
        },

        logsOff(): boolean {
            return this.logLevel === LOG_LEVELS.off;
        },

        logLevelLabel(): string {
            return this.logsOff ? this.$t('swag-paypal-settings.logs.level.off') : this.levelLabel(this.logLevel);
        },

        emptyText(): string {
            if (this.isFiltered) {
                return this.$t('swag-paypal-settings.diagnostics.log.emptyFiltered');
            }

            if (this.isDisabledByEnvironment) {
                return this.$t('swag-paypal-settings.diagnostics.log.emptyDisabledByEnvironment');
            }

            return this.logsOff
                ? this.$t('swag-paypal-settings.diagnostics.log.emptyOff')
                : this.$t('swag-paypal-settings.diagnostics.log.empty');
        },

        columns() {
            const column = (property: string, label: string, width: string) => ({
                property,
                label: this.$t(`swag-paypal-settings.diagnostics.log.${label}`),
                sortable: false,
                width,
            });

            return [
                column('createdAt', 'columnTime', '170px'),
                column('level', 'columnLevel', '110px'),
                column('code', 'columnCode', '240px'),
                column('message', 'columnMessage', 'auto'),
            ];
        },

        detailLine(): TEntity<'swag_paypal_log'> | null {
            if (!this.detailLineId) {
                return null;
            }

            return this.lines.find((line) => line.id === this.detailLineId) ?? null;
        },
    },

    watch: {
        'settingsStore.salesChannel'() {
            if (!this.acl.can('swag_paypal_log:read')) {
                return;
            }

            this.page = 1;
            this.loadLines();
        },
    },

    created() {
        if (this.acl.can('swag_paypal_log:read')) {
            this.loadLines();
            this.loadEnvironmentState();
        }
    },

    methods: {
        createCriteria(): TCriteria {
            const criteria = new Criteria(this.page, this.limit);
            criteria.addSorting(Criteria.sort('createdAt', 'DESC'));
            // entries of the same millisecond keep their order across pages
            criteria.addSorting(Criteria.sort('id', 'DESC'));

            const term = this.searchTerm.trim();
            if (term !== '') {
                criteria.addFilter(Criteria.multi('OR', [
                    Criteria.contains('message', term),
                    Criteria.contains('code', term),
                    Criteria.contains('context', term),
                    Criteria.contains('extra', term),
                ]));
            }

            const salesChannelFilter = this.salesChannelFilter;
            if (salesChannelFilter) {
                criteria.addFilter(salesChannelFilter);
            }

            if (this.selectedLevels.length > 0) {
                criteria.addFilter(Criteria.equalsAny('level', this.selectedLevels));
            }

            return criteria;
        },

        async loadLines() {
            this.isLoading = true;
            this.loadError = null;

            try {
                const lines = await this.logRepository.search(this.createCriteria(), Shopware.Context.api);

                this.lines = lines;
                this.total = lines.total ?? 0;
            } catch (errorResponse) {
                // the old lines belong to other criteria
                this.lines = [];
                this.total = 0;
                this.loadError = this.createMessageFromError(errorResponse as PayPal.ServiceError, ' ');
            } finally {
                this.isLoading = false;
            }
        },

        async loadEnvironmentState() {
            try {
                this.isDisabledByEnvironment = !(await this.SwagPayPalDiagnosticsService.log()).enabled;
            } catch {
                // the log then shows as on, the lines show their own error
                this.isDisabledByEnvironment = false;
            }
        },

        onPageChange({ page, limit }: { page: number; limit: number }) {
            this.page = page;
            this.limit = limit;

            return this.loadLines();
        },

        onSearch(term: string) {
            this.searchTerm = term;
            this.page = 1;

            return this.loadLines();
        },

        onLevelsChange(levels: number[]) {
            this.selectedLevels = levels;
            this.page = 1;

            return this.loadLines();
        },

        async showEntries({ term, level }: LogEntriesFilter) {
            this.searchTerm = term ?? '';
            this.selectedLevels = typeof level === 'number' ? [level] : [];
            this.page = 1;
            // the search field only takes its initial term
            this.searchFieldKey += 1;

            const loading = this.loadLines();
            await this.$nextTick();
            (this.$refs.card as { $el?: Element } | undefined)?.$el?.scrollIntoView?.({ behavior: 'smooth', block: 'start' });

            return loading;
        },

        onReload() {
            this.page = 1;

            return this.loadLines();
        },

        onOpenDetails(id: string) {
            this.detailLineId = id;
        },

        onCloseDetails() {
            this.detailLineId = null;
        },

        formatTime(createdAt: string): string {
            return formatDiagnosticsDate(createdAt);
        },

        formatJson(value?: Record<string, unknown> | null): string {
            return JSON.stringify(value ?? {}, null, 2);
        },

        levelName(level: number): string {
            return LOG_ENTRY_LEVEL_NAMES[level] ?? String(level);
        },

        levelLabel(level: number): string {
            return this.$t(`swag-paypal-settings.logs.level.${this.levelName(level)}`);
        },

        levelTone(level: number): LevelTone {
            if (level >= LOG_LEVELS.error) {
                return 'critical';
            }

            if (level >= LOG_LEVELS.warning) {
                return 'attention';
            }

            return level >= LOG_LEVELS.info ? 'brand' : 'secondary';
        },
    },
});
