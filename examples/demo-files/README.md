# Demo files

English · [Česky](README.cs.md)

**Artificially created** PDFs for trying out Contexico with demo data (`php artisan contexico:demo-seed`).
All people, companies and numbers are fictitious; the company IDs deliberately fail the check digit of the Czech IČO, so
they cannot belong to a real company. The files are created by `make-demo-files.sh` (LibreOffice converts fixed text to
PDF).

There is a set for each language of the demo data ([Trying it with demo data](../../docs/administration.md#trying-it-with-demo-data)):
the English set in `en/` for an English instance, the Czech set directly in this folder for a Czech instance.

## English set

| File | Content | What it shows |
|---|---|---|
| `en/demo-invoice.pdf` | invoice INV-2026-1001, due 15 October 2026, EUR 24,200.00 | the classification rule “Invoices (demo)” and the field rules (number, due date, amount, company IDs) |
| `en/demo-contract.pdf` | purchase contract CT-2026-0042 | filing as “Contract” |
| `en/demo-invoice-two-columns.pdf` | an invoice in two columns (supplier × customer) | reading a value up to the column boundary, occurrence and scope of a label |
| `en/demo-purchase-order.pdf` | purchase order PO-DEMO-0101 under the framework agreement AGR-DEMO-007 | linking an order with a contract |
| `en/demo-framework-agreement.pdf` | framework agreement AGR-DEMO-007 | the target of the references from the order and the invoice |
| `en/demo-invoice-for-order.pdf` | invoice INV-DEMO-0042 for purchase order PO-DEMO-0101 and agreement AGR-DEMO-007 | Related documents in the document detail, the column in the list, the search “contract for invoice INV-DEMO-0042” |
| `en/demo-credit-note.pdf` | credit note CN-DEMO-0044 for invoice INV-DEMO-0042 | linking a credit note with an invoice |

## Czech set

| File | Content | What it shows |
|---|---|---|
| `demo-faktura.pdf` | invoice FV-2026-1001, due 15 October 2026, CZK 24,200.00 | the classification rule “Faktury (ukázka)” and the field rules (number, due date, amount) |
| `demo-smlouva.pdf` | purchase contract KS-2026-0042 | filing as “Smlouva” (contract) |
| `demo-faktura-dvasloupce.pdf` | an invoice in two columns (supplier × customer) | reading a value up to the column boundary, occurrence and scope of a label |
| `demo-objednavka.pdf` | order OBJ-DEMO-0101 based on the framework contract SML-DEMO-007 | linking an order with a contract |
| `demo-ramcova-smlouva.pdf` | framework contract SML-DEMO-007 | the target of the references from the order and the invoice |
| `demo-faktura-k-objednavce.pdf` | invoice FV-DEMO-0042 for order OBJ-DEMO-0101 and contract SML-DEMO-007 | Related documents in the document detail, the column in the list, the search “smlouva k faktuře FV-DEMO-0042” (contract for the invoice) |
| `demo-dobropis.pdf` | corrective tax document (credit note) DB-DEMO-0044 for invoice FV-DEMO-0042 | linking a credit note with an invoice |
| `demo-purchase-order.pdf`, `demo-invoice.pdf` | English order PO-DEMO-0102 and invoice INV-DEMO-0043, which refers to it | linking of English documents in a Czech instance, the search “order for invoice INV-DEMO-0043” |

## How to try them

1. Switch on the import in `.env`: `INBOX_ENABLED=true` and `INBOX_PATH=/absolute/path/to/inbox`.
   On a server then run `sudo -u www-data php artisan config:cache` and `sudo -u www-data php artisan queue:restart`.
2. Copy the PDFs of one set to the inbox directory: `cp examples/demo-files/en/*.pdf /absolute/path/to/inbox/` (English)
   or `cp examples/demo-files/*.pdf /absolute/path/to/inbox/` (Czech).
3. If the queue and the scheduler are running, the files appear in the **Inbox** within a minute, with a suggested type and
   suggested values (or click “Scan now” in Administration → Import).

The demo rules find no number and no amount in a credit note (and in the English invoice of the Czech set); fill them in
by hand when filing.

## Linking documents

The files with numbers `…-DEMO-…` link themselves after filing: an invoice with an order and a contract, an order with a
contract and a credit note with an invoice; in the Czech set also an English invoice with an order. Before that, the
types must have **Linking** set (Administration → Document types → Use the recommended linking; the demo data from
`contexico:demo-seed` set it by themselves). Note: filed documents stay in the archive — documents cannot be deleted in
Contexico. Therefore put the files only into an instance for testing, not into an archive with real documents.
