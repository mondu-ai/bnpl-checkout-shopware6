import './component/mondu-customer-account-card';
import './view/sw-customer-detail-base';

// Users who may view customers may also read their Mondu buyer onboarding.
Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'permissions',
    parent: null,
    key: 'customer',
    roles: {
        viewer: {
            privileges: ['mondu_buyer:read', 'sales_channel:read', 'currency:read'],
            dependencies: [],
        },
    },
});
