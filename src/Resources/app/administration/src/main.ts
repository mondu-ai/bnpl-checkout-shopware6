import './module/sw-order';
import './module/sw-customer';
import './init/invoice-service.init';
import './init/credit_note-service.init';
import './init/mondu-config-service.init';
import './init/mondu-async-order-service.init';
import './module/sw-mondu-test-api-button';
import './module/mondu-net-term-select';

// Import decorator to fix ZUGFeRD invoice filtering in Credit Note modal
import './decorator/sw-order-document-settings-credit-note-modal';

// Colours for the payment states of orders created in the admin (Mondu async orders)
import './decorator/state-styling';

// Import decorator to show Mondu-specific errors on state machine transitions
import './decorator/sw-order-state-cards';

// 6.6 only (guarded inside): hide the raw event id in the Flow Builder list
import './decorator/sw-flow-list';

// Root snippets (plugin configuration and shared labels)
import rootDe from '../snippet/de-DE.json';
import rootEn from '../snippet/en-GB.json';

Shopware.Locale.extend('de-DE', rootDe);
Shopware.Locale.extend('en-GB', rootEn);

// Register snippets for all supported locales
import snEn from './module/sw-order/snippet/en-GB.json';
import snDe from './module/sw-order/snippet/de-DE.json';
import snNl from './module/sw-order/snippet/nl-NL.json';
import snFr from './module/sw-order/snippet/fr-FR.json';

Shopware.Locale.extend('en-GB', snEn);
Shopware.Locale.extend('de-DE', snDe);
Shopware.Locale.extend('nl-NL', snNl);
Shopware.Locale.extend('fr-FR', snFr);

