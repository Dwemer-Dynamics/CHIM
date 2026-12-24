-- Entries of the test ledger.
CREATE TABLE entries (
    id BIGSERIAL PRIMARY KEY,
    character_id BIGINT NOT NULL,
    amount INTEGER NOT NULL,
    note TEXT NOT NULL DEFAULT ''
);
CREATE INDEX entries_character_idx ON entries (character_id);
