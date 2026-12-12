# Unified branch: one plugin for Shopware 6.6.5 – 6.7

This branch replaces `main-v6.6` and `main-v6.7`: one code base, one zip for every supported version.

## Supported versions

- Shopware `>=6.6.5 <6.8` (`composer.json`). The lower bound is the first release that has
  `AbstractPaymentHandler`.
- Shopware 6.5 and 6.6.0 – 6.6.4 stay on the 1.9.x line.

## Where version differences may live

All business logic is shared. Version dependent code is allowed in two places only:

| Layer | Place | What is there |
|---|---|---|
| PHP | `src/Compat/` | `ShopwareVersion`, `ShopwareCompatPass` (service wiring), `OrderTransactions` |
| Administration | `src/Resources/app/administration/src/compat.js` | `isShopware66()`, `pickTemplate()`, `swOrderStore()` |

Everywhere else there is no `version_compare`, no `kernel.shopware_version`, no `Feature::isActive`
and no version check in JavaScript. Services that exist for one version only are declared in
`src/Resources/config/compat/` and loaded from `Mond1SW6::build()`.

## Version specific administration template

Shopware 6.6 uses `sw-*` components, 6.7 uses `mt-*`. When a component needs different markup:

1. Keep the 6.7 template as `my-component.html.twig`.
2. Add the 6.6 template next to it as `my-component.sw66.html.twig`.
3. Pick one in the component:

```js
import template67 from './my-component.html.twig';
import template66 from './my-component.sw66.html.twig';
import { pickTemplate } from '../../compat';

const template = pickTemplate(template67, template66);
```

The component logic (`index.js`) stays shared.

## Building the administration

```bash
bash bin/build-admin.sh
```

One Vite build produces `src/Resources/public/administration/assets/mond1-s-w6.js` (loaded by 6.7).
The script then writes the same bundle, wrapped in a function, to
`src/Resources/public/administration/js/mond1-s-w6.js` (loaded by 6.6 as a classic script).
Commit both files. Never edit them by hand.

## Checking the rules

```bash
bash bin/check-unified.sh
```

Exits with 1 and lists the violations when a version switch sits outside the two places above,
a tracked file has CRLF line endings, or the 6.6 bundle is not the wrapped 6.7 bundle.
