-- tachly#727: wipe one organization's books (invoices, contacts, journal, bank imports, expenses)
-- and keep the organization, its users, tokens, webhook, chart of accounts and bank accounts.
-- For test data only: it turns Gäld's immutability guards off for the length of the transaction.
--   psql -v ON_ERROR_STOP=1 -v o=<org uuid> -v bank_iban=<IBAN> -v bank_code=1010 -v finish=ROLLBACK|COMMIT -f reset-org-books.sql
BEGIN;
ALTER TABLE journal_entries DISABLE TRIGGER posted_entry_guard;
ALTER TABLE transaction_lines DISABLE TRIGGER posted_line_guard;
ALTER TABLE invoices DISABLE TRIGGER invoices_archive_guard;
ALTER TABLE expenses DISABLE TRIGGER expenses_archive_guard;

DELETE FROM bank_transactions WHERE bank_account_id IN (SELECT id FROM bank_accounts WHERE organization_id = :'o'); -- bank_matches cascade
DELETE FROM bank_imports WHERE organization_id = :'o';
DELETE FROM expenses WHERE organization_id = :'o';
DELETE FROM invoices WHERE organization_id = :'o'; -- lines, payments cascade
DELETE FROM lettrage_lots WHERE account_id IN (SELECT id FROM accounts WHERE organization_id = :'o');
DELETE FROM journal_entries WHERE organization_id = :'o'; -- lines, events, vat entries cascade
DELETE FROM contacts WHERE organization_id = :'o';
DELETE FROM api_idempotency_keys WHERE organization_id = :'o';

UPDATE bank_accounts SET account_id = (SELECT id FROM accounts WHERE organization_id = :'o' AND code = :'bank_code')
 WHERE organization_id = :'o' AND iban = :'bank_iban';
UPDATE bank_accounts SET is_default_for_invoicing = false WHERE organization_id = :'o' AND iban <> :'bank_iban';

ALTER TABLE journal_entries ENABLE TRIGGER posted_entry_guard;
ALTER TABLE transaction_lines ENABLE TRIGGER posted_line_guard;
ALTER TABLE invoices ENABLE TRIGGER invoices_archive_guard;
ALTER TABLE expenses ENABLE TRIGGER expenses_archive_guard;

SELECT (SELECT count(*) FROM invoices WHERE organization_id = :'o') invoices,
       (SELECT count(*) FROM journal_entries WHERE organization_id = :'o') journal,
       (SELECT count(*) FROM contacts WHERE organization_id = :'o') contacts,
       (SELECT count(*) FROM journal_entries) journal_all_orgs,
       (SELECT count(*) FROM accounts WHERE organization_id = :'o') accounts;
SELECT b.id, b.iban, a.code, b.is_default_for_invoicing FROM bank_accounts b LEFT JOIN accounts a ON a.id = b.account_id WHERE b.organization_id = :'o';
:finish;
