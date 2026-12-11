# Unified branch: open questions

## Сниппеты: расхождения текста

P13. Ключи с разным текстом в ветках; в единой ветке оставлен текст 6.7. В `flow.*.json` и в de-DE/fr-FR/nl-NL расхождений текста нет.

- `src/Resources/app/administration/src/module/sw-order/snippet/en-GB.json` → `sw-mondu-config.apiValidation.apiConfigurationValidationTitle`
  - 6.6: "API validation"
  - 6.7 (взято): "API Validation"
- `src/Resources/app/administration/src/module/sw-order/snippet/en-GB.json` → `sw-mondu-config.apiValidation.apiConfigurationValidationMessage`
  - 6.6: "Validating API credentials..."
  - 6.7 (взято): "API Credentials validation started..."
- `src/Resources/app/administration/src/module/sw-order/snippet/en-GB.json` → `sw-mondu-config.apiValidation.apiConfigurationSuccessMessage`
  - 6.6: "API credentials are valid!"
  - 6.7 (взято): "API Credentials are valid!"
- `src/Resources/app/administration/src/module/sw-order/snippet/en-GB.json` → `sw-mondu-config.apiValidation.apiConfigurationFailureTitle`
  - 6.6: "Error!"
  - 6.7 (взято): "Failure!"
- `src/Resources/app/administration/src/module/sw-order/snippet/en-GB.json` → `sw-mondu-config.apiValidation.apiConfigurationFailureMessage`
  - 6.6: "API credentials are invalid."
  - 6.7 (взято): "API Credentials are invalid."
- `src/Resources/app/administration/src/module/sw-order/snippet/en-GB.json` → `sw-mondu-config.apiValidation.testApiConfiguration`
  - 6.6: "Test API credentials"
  - 6.7 (взято): "Test API Credentials"

## P15: тест ZUGFeRD на Shopware 6.7

`tests/CodeReviewFixes/CreditNoteDocumentSubscriberZugferdTest.php` и сам `CreditNoteDocumentSubscriber` используют `Doctrine\DBAL\Connection::PARAM_STR_ARRAY`. В DBAL 4 (Shopware 6.7) этой константы нет. Подписчик регистрируется только на 6.6.10+, поэтому в работе на 6.7 он не исполняется, но этот тест на 6.7 упадёт. Решение за проверяющим: пропускать тест на 6.7 или заменить константу.

## P18: Node в GitHub Actions

`releaser.sh` теперь вызывает `bin/build-admin.sh` (нужны Node и доступ к npm-реестру). Скрипт запускается из переиспользуемого workflow `mondu-ai/release-action`; есть ли там Node, не проверено.
