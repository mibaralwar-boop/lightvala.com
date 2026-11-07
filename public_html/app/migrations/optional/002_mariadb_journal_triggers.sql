-- OPTIONAL defence-in-depth for MariaDB/MySQL: make the journal append-only at the database level.
-- STATUS: NOT EXECUTED (no MariaDB in the build environment). Test on staging before production.
-- The application already never updates/deletes these tables (enforced by a static test).
CREATE TRIGGER trg_journal_entries_no_update BEFORE UPDATE ON journal_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'journal_entries is append-only';
CREATE TRIGGER trg_journal_entries_no_delete BEFORE DELETE ON journal_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'journal_entries is append-only';
CREATE TRIGGER trg_journal_lines_no_update BEFORE UPDATE ON journal_lines FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'journal_lines is append-only';
CREATE TRIGGER trg_journal_lines_no_delete BEFORE DELETE ON journal_lines FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'journal_lines is append-only';
