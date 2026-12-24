-- CHIM release baseline: policies. Keep immutable after release.

ALTER TABLE core_oghma_custom ENABLE ROW LEVEL SECURITY;

-- next
CREATE POLICY core_oghma_custom_core ON core_oghma_custom USING ((CURRENT_USER <> 'chim_plugins'::name)) WITH CHECK ((CURRENT_USER <> 'chim_plugins'::name));

-- next
CREATE POLICY core_oghma_custom_plugin_own ON core_oghma_custom USING (((CURRENT_USER = 'chim_plugins'::name) AND (plugin_id = NULLIF(current_setting('chim.plugin_id'::text, true), ''::text)) AND (NOT COALESCE(((source = 'import'::text) AND (jsonb_typeof((provenance -> 'plugin'::text)) = 'string'::text)), false)))) WITH CHECK (((CURRENT_USER = 'chim_plugins'::name) AND (plugin_id = NULLIF(current_setting('chim.plugin_id'::text, true), ''::text)) AND (NOT COALESCE(((source = 'import'::text) AND (jsonb_typeof((provenance -> 'plugin'::text)) = 'string'::text)), false)) AND (source = 'import'::text) AND (kind =
CASE
    WHEN (EXISTS ( SELECT 1
       FROM core_oghma_article a
      WHERE (a.topic = core_oghma_custom.topic))) THEN 'addition'::text
    ELSE 'custom_only'::text
END)));

-- next
CREATE POLICY core_oghma_custom_plugin_read ON core_oghma_custom FOR SELECT USING ((CURRENT_USER = 'chim_plugins'::name));
