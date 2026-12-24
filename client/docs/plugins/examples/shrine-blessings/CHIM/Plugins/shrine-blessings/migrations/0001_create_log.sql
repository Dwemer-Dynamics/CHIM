-- Runs in the plugin's own schema, plugin_shrine_blessings, so plain names land there.
-- One row per blessing: a prayer the game reported (event_id set) or a blessing an NPC granted.
CREATE TABLE log (
    id BIGSERIAL PRIMARY KEY,
    event_id BIGINT UNIQUE,
    playthrough_id TEXT NOT NULL,
    gamets BIGINT NOT NULL,
    deity TEXT NOT NULL,
    granted_by TEXT
);

CREATE INDEX log_recent ON log (playthrough_id, gamets DESC);
