/**
 * The one place where the admin code asks which Shopware it runs in.
 * 6.6: Vuex order state, sw-* form components. 6.7: Pinia store, mt-* (Meteor) components.
 */
export function shopwareVersion() {
    return window.Shopware?.Context?.app?.config?.version || '';
}

export function isShopware66() {
    return shopwareVersion().startsWith('6.6.');
}

/** Picks the template written for the running Shopware. */
export function pickTemplate(template67, template66) {
    return isShopware66() ? template66 : template67;
}

/** Order-create state: Pinia in 6.7, Vuex in 6.6. */
export function swOrderStore() {
    try {
        const store = window.Shopware.Store?.get('swOrder');
        if (store) {
            return store;
        }
    } catch (e) {
        // not a Pinia store in this Shopware
    }
    return window.Shopware.State.get('swOrder');
}
