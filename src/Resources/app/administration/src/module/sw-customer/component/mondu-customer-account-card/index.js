import template67 from './mondu-customer-account-card.html.twig';
import template66 from './mondu-customer-account-card.sw66.html.twig';
import { pickTemplate } from '../../../../compat';

const template = pickTemplate(template67, template66);

const { Component } = Shopware;
const { Criteria } = Shopware.Data;

/**
 * Shows the Mondu buyer onboarding of a customer on the customer detail page: one block per
 * sales channel the customer applied in, with the company data and the purchasing limit.
 */
Component.register('mondu-customer-account-card', {
    template,

    inject: ['repositoryFactory'],

    props: {
        customerId: {
            type: String,
            required: true,
        },
    },

    data() {
        return {
            buyers: [],
            isLoading: false,
        };
    },

    computed: {
        buyerRepository() {
            return this.repositoryFactory.create('mondu_buyer');
        },

        showSalesChannel() {
            return this.buyers.length > 1;
        },
    },

    watch: {
        customerId: {
            immediate: true,
            handler() {
                this.loadBuyers();
            },
        },
    },

    methods: {
        loadBuyers() {
            const criteria = new Criteria(1, 25);
            criteria.addFilter(Criteria.equals('customerId', this.customerId));
            criteria.addAssociation('salesChannel.currency');
            criteria.addSorting(Criteria.sort('createdAt', 'ASC'));

            this.isLoading = true;
            this.buyerRepository.search(criteria).then((result) => {
                this.buyers = Array.from(result);
            }).catch(() => {
                this.buyers = [];
            }).finally(() => {
                this.isLoading = false;
            });
        },

        stateLabel(state) {
            const key = `sw-customer-mondu.account.states.${state}`;

            return this.$te(key) ? this.$tc(key) : state;
        },

        isApproved(buyer) {
            return buyer.state === 'accepted';
        },

        formatCents(buyer, cents) {
            if (cents === null || cents === undefined) {
                return '-';
            }

            const currencyCode = buyer.salesChannel?.currency?.isoCode || 'EUR';

            return Shopware.Filter.getByName('currency')(cents / 100, currencyCode, 2);
        },

        formatDate(value) {
            if (!value) {
                return '-';
            }

            return Shopware.Filter.getByName('date')(value, {
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
            });
        },

        rows(buyer) {
            const rows = [
                { label: 'status', value: this.stateLabel(buyer.state) },
                { label: 'buyerUuid', value: buyer.buyerUuid },
                { label: 'company', value: buyer.companyName },
                { label: 'registrationNumber', value: buyer.registrationNumber },
                { label: 'registeredAddress', value: buyer.registeredAddress },
            ];

            if (this.isApproved(buyer)) {
                rows.push(
                    { label: 'totalLimit', value: this.formatCents(buyer, buyer.purchasingLimitCents) },
                    { label: 'balance', value: this.formatCents(buyer, buyer.balanceCents) },
                    { label: 'available', value: this.formatCents(buyer, buyer.maxPurchaseValueCents) },
                    { label: 'lastUpdated', value: this.formatDate(buyer.purchasingLimitUpdatedAt) },
                );
            }

            return rows.filter(row => row.value !== null && row.value !== undefined && row.value !== '');
        },
    },
});
