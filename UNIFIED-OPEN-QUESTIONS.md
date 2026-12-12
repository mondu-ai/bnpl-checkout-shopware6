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

## P18: Node в GitHub Actions

`releaser.sh` теперь вызывает `bin/build-admin.sh` (нужны Node и доступ к npm-реестру). Скрипт запускается из переиспользуемого workflow `mondu-ai/release-action`; есть ли там Node, не проверено.

## ZUGFeRD: кредит-ноты после обычной кредит-ноты

Решено 2026-12-12: обход (`ZugferdCreditNoteRendererDecorator` + `CreditNoteDocumentSubscriber`) остаётся только для Shopware 6.6 (`compat/shopware66.xml`), на 6.7 не включаем.

Почему:

- Ядро 6.7 согласовано: и `CreditNoteRenderer`, и `ZugferdCreditNoteRenderer` отсеивают уже обработанные кредитные позиции, позиция попадает ровно в один документ. Отказ «no unprocessed credit line items exists» на 6.7.10.0 для той же позиции — правило ядра; на новую позицию ZUGFeRD-кредит-нота создаётся.
- Ядро 6.6 несогласовано (обычный рендерер не отсеивает, ZUGFeRD отсеивает), поэтому там обход нужен.

Проверено на 6.6.10.20 (два документа на одну кредитную позицию, 5 €):

- Суммы в Mondu не удваиваются: `CreditNoteSubscriber` отправляет только первую кредит-ноту, для второго документа сумма новых позиций равна 0. Порядок (обычная → ZUGFeRD или наоборот) не важен.
- Второй документ не попадает в `mondu_invoice_data`, в карточке документов у него «Active / Not sent».

Открыто (только 6.6, поведение такое же в 1.9.0):

- После отмены отправленной кредит-ноты её неотправленный дубль на ту же позицию остаётся «Active», хотя кредит в Mondu отменён. Вариант исправления: при отмене отвязывать и неотправленные дубли на те же позиции.
- «Cancel credit note» для неотправленного документа показывает «Successfully cancelled», хотя в Mondu ничего не уходит (документ только отвязывается от счёта). Нужен другой текст.
