ALTER TABLE exchanges
    ADD COLUMN reversal_journal_entry_id BIGINT UNSIGNED NULL AFTER journal_entry_id,
    ADD KEY ix_exchanges_reversal_journal_entry_id (reversal_journal_entry_id),
    ADD CONSTRAINT fk_exchanges_reversal_journal_entry_id
        FOREIGN KEY (reversal_journal_entry_id) REFERENCES journal_entries (id);
