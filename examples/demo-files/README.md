# Demo files

English · [Česky](README.cs.md)

**Artificially created** PDFs for trying out Contexico with demo data (`php artisan contexico:demo-seed`).
All people, companies and numbers are fictitious; the company IDs (IČO) deliberately fail the check digit, so they cannot
belong to a real company. The files are created by `make-demo-files.sh` (LibreOffice converts fixed text to PDF).

| File | Content | What it shows |
|---|---|---|
| `demo-faktura.pdf` | invoice FV-2026-1001, due 15 October 2026, CZK 24,200.00 | the classification rule “Faktura” (invoice) and the field rules (number, due date, amount) |
| `demo-smlouva.pdf` | purchase contract KS-2026-0042 | filing as “Smlouva” (contract) |
| `demo-faktura-dvasloupce.pdf` | an invoice in two columns (supplier × customer) | reading a value up to the column boundary, occurrence and scope of a label |
| `demo-objednavka.pdf` | order OBJ-DEMO-0101 based on the framework contract SML-DEMO-007 | linking an order with a contract |
| `demo-ramcova-smlouva.pdf` | framework contract SML-DEMO-007 | the target of the references from the order and the invoice |
| `demo-faktura-k-objednavce.pdf` | invoice FV-DEMO-0042 for order OBJ-DEMO-0101 and contract SML-DEMO-007 | Related documents in the document detail, the column in the list, the search “smlouva k faktuře FV-DEMO-0042” (contract for the invoice) |
| `demo-dobropis.pdf` | corrective tax document (credit note) DB-DEMO-0044 for invoice FV-DEMO-0042 | linking a credit note with an invoice |
| `demo-purchase-order.pdf`, `demo-invoice.pdf` | English order PO-DEMO-0102 and invoice INV-DEMO-0043, which refers to it | linking of English documents, the search “order for invoice INV-DEMO-0043” |

## How to try them

1. Switch on the import in `.env`: `INBOX_ENABLED=true` and `INBOX_PATH=/absolute/path/to/inbox`.
2. Copy the PDFs to the inbox directory, e.g. `cp examples/demo-files/*.pdf /absolute/path/to/inbox/`.
3. If the queue and the scheduler are running, the files appear in the **Inbox** within a minute, with a suggested type and
   suggested values (or click “Scan now” in Administration → Import).

## Linking documents

The six files with numbers `…-DEMO-…` link themselves after filing (an invoice with an order and a contract, an order with
a contract, a credit note with an invoice, an English invoice with an order). Before that, the types Faktura (invoice),
Objednávka (order) and Smlouva (contract) must have **Linking** set (Administration → Document types → Use the recommended
linking; the demo data from `contexico:demo-seed` sets it by itself). Note: filed documents stay in the archive — documents
cannot be deleted in Contexico. Therefore put the files only into an instance for testing, not into an archive with real
documents.
