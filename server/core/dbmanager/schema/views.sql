-- CHIM release baseline: views. Keep immutable after release.

CREATE VIEW chim_key_references AS
 SELECT id,
    label,
    shared_key_id
   FROM core_api_badge;

-- next
CREATE VIEW core_action_combined AS
 SELECT COALESCE(c.owner, b.owner) AS owner,
    COALESCE(c.action_id, b.action_id) AS action_id,
    (b.action_id IS NOT NULL) AS vanilla,
    b.label,
    b.summary,
    b.description,
    b.return_message,
    b.category,
    b.enabled,
    b.confirmation,
    b.cooldown_seconds,
    b.policy AS base_policy,
    b.settings,
    COALESCE(c.overrides, '{}'::jsonb) AS overrides,
    COALESCE(c.policy, '{}'::jsonb) AS policy,
    COALESCE(c.revision, (0)::bigint) AS revision,
    COALESCE(c.updated_at, b.updated_at) AS updated_at
   FROM (core_action b
     FULL JOIN core_action_custom c ON (((c.owner = b.owner) AND (c.action_id = b.action_id))));
