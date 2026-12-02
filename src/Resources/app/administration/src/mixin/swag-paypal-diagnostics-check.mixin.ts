import type * as PayPal from 'SwagPayPal/types';

export type DiagnosticsCheckName = 'twig';

export type DiagnosticsCheck<Result = unknown> =
    | { status: 'checking' }
    | { status: 'failed' }
    | { status: 'done'; result: Result };

/**
 * Runs the check of a diagnostics card once per Sales Channel.
 * The card names its check in `checkName`, which is the name of the service method and of the snippet group.
 */
export default Shopware.Mixin.register('swag-paypal-diagnostics-check', Shopware.Component.wrapComponentConfig({
    inject: [
        'SwagPayPalDiagnosticsService',
    ],

    mixins: [
        Shopware.Mixin.getByName('swag-paypal-notification'),
    ],

    data(): {
        checkName: DiagnosticsCheckName;
        checks: Record<string, DiagnosticsCheck>;
    } {
        return {
            checkName: 'twig',
            checks: {},
        };
    },

    computed: {
        settingsStore() {
            return Shopware.Store.get('swagPayPalSettings');
        },

        salesChannelId(): string | null {
            return this.settingsStore.salesChannel;
        },

        check(): DiagnosticsCheck | null {
            return this.salesChannelId ? this.checks[this.salesChannelId] ?? null : null;
        },

        isChecking(): boolean {
            return this.check?.status === 'checking';
        },
    },

    watch: {
        salesChannelId: {
            immediate: true,
            handler(salesChannelId: string | null) {
                if (salesChannelId && !this.checks[salesChannelId]) {
                    this.runCheck(salesChannelId);
                }
            },
        },
    },

    methods: {
        async runCheck(salesChannelId: string) {
            this.checks[salesChannelId] = { status: 'checking' };

            let result;
            try {
                result = await this.SwagPayPalDiagnosticsService[this.checkName](salesChannelId);
            } catch (errorResponse) {
                this.checks[salesChannelId] = { status: 'failed' };

                this.createNotificationError({
                    title: this.$t(`swag-paypal-settings.diagnostics.${this.checkName}.title`),
                    message: this.$t(`swag-paypal-settings.diagnostics.${this.checkName}.errorMessage`, {
                        message: this.createMessageFromError(errorResponse as PayPal.ServiceError),
                    }),
                });

                return;
            }

            this.checks[salesChannelId] = { status: 'done', result };
        },

        onCheck() {
            if (this.salesChannelId) {
                this.runCheck(this.salesChannelId);
            }
        },
    },
}));
