ALTER TABLE exchanges
    ADD COLUMN journal_entry_id BIGINT UNSIGNED NULL AFTER status,
    ADD COLUMN cancelled_by BIGINT UNSIGNED NULL AFTER journal_entry_id,
    ADD COLUMN cancelled_at DATETIME NULL AFTER cancelled_by,
    ADD COLUMN cancel_reason VARCHAR(255) NULL AFTER cancelled_at,
    ADD KEY ix_exchanges_journal_entry_id (journal_entry_id),
    ADD KEY ix_exchanges_cancelled_by (cancelled_by),
    ADD CONSTRAINT fk_exchanges_journal_entry_id
        FOREIGN KEY (journal_entry_id) REFERENCES journal_entries (id),
    ADD CONSTRAINT fk_exchanges_cancelled_by
        FOREIGN KEY (cancelled_by) REFERENCES users (id);

ALTER TABLE customer_payments
    ADD COLUMN exchange_id BIGINT UNSIGNED NULL AFTER sales_return_id,
    ADD KEY ix_customer_payments_exchange_id (exchange_id),
    ADD CONSTRAINT fk_customer_payments_exchange_id
        FOREIGN KEY (exchange_id) REFERENCES exchanges (id);
