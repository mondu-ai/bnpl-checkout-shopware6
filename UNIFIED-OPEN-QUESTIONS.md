# Unified branch: open questions

No open questions. Decisions taken while the branch was built are kept below.

## ZUGFeRD credit note after a plain credit note

Decision (2026-12-12): the workaround (`ZugferdCreditNoteRendererDecorator` and
`CreditNoteDocumentSubscriber`) stays on Shopware 6.6 only (`compat/shopware66.xml`). It is not
enabled on 6.7.

Why:

- The 6.7 core is consistent: `CreditNoteRenderer` and `ZugferdCreditNoteRenderer` both skip credit
  items that already have a credit note document, so a credit item ends up in exactly one document.
  A ZUGFeRD credit note for a new credit item is created as usual.
- The 6.6 core is not: the plain renderer does not skip such items, the ZUGFeRD renderer does.
  That is why 6.6 needs the workaround.

Behaviour on 6.6 when two documents are created for the same credit items:

- The second document is stored with the Mondu credit note of the first one. Mondu receives one
  credit note, the document card shows both documents as sent.
- Cancelling either document cancels the credit note at Mondu and closes both documents. Deleting
  one of the two documents leaves the credit note at Mondu untouched.
- Cancelling a document that was never sent to Mondu only detaches it from the invoice, and the
  document card says so.

Documents created before this change are not migrated: an older second document stays "Not sent".
