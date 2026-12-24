-- CHIM release baseline: functions. Keep immutable after release.

CREATE FUNCTION core_ai_quest_refuse_update() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ BEGIN RAISE EXCEPTION '% rows are immutable', TG_TABLE_NAME USING ERRCODE = 'restrict_violation'; END $$;

-- next
CREATE FUNCTION core_chat_mode_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.is_standard THEN
            RAISE EXCEPTION 'Standard cannot be deleted' USING ERRCODE = 'check_violation';
        END IF;
        RETURN OLD;
    END IF;
    IF (SELECT count(*) FROM core_chat_mode) >= 8 THEN
        RAISE EXCEPTION 'At most 8 chat modes' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END
$$;

-- next
CREATE FUNCTION core_narrator_authored_limit() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ BEGIN IF (SELECT COUNT(*) FROM core_narrator_authored WHERE playthrough_id = NEW.playthrough_id) >= 128 OR (NOT NEW.retired AND (SELECT COUNT(*) FROM core_narrator_authored WHERE playthrough_id = NEW.playthrough_id AND NOT retired) >= 32) THEN RAISE EXCEPTION 'narrator limit' USING ERRCODE = 'check_violation'; END IF; RETURN NEW; END $$;

-- next
CREATE FUNCTION core_narrator_observed_shape() RETURNS trigger
    LANGUAGE plpgsql
    AS $_$
DECLARE
    applied_key text;
    applied_value jsonb;
    applied_count integer;
BEGIN
    SELECT COUNT(*) INTO applied_count FROM jsonb_each(NEW.applied);
    IF applied_count > 32 THEN
        RAISE EXCEPTION 'narrator observation' USING ERRCODE = 'check_violation';
    END IF;
    FOR applied_key, applied_value IN SELECT * FROM jsonb_each(NEW.applied) LOOP
        IF applied_key !~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
            OR jsonb_typeof(applied_value) <> 'number'
            OR (applied_value #>> '{}') !~ '^[1-9][0-9]{0,9}$'
            OR (applied_value #>> '{}')::numeric > 2147483647
        THEN
            RAISE EXCEPTION 'narrator observation' USING ERRCODE = 'check_violation';
        END IF;
    END LOOP;
    RETURN NEW;
END $_$;

-- next
CREATE FUNCTION core_npc_plugins_data_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE
    plugin text := NULLIF(current_setting('chim.plugin_id', true), '');
    old_data jsonb := CASE WHEN jsonb_typeof(OLD.plugins_data) = 'object' THEN OLD.plugins_data ELSE '{}'::jsonb END;
    new_data jsonb := CASE WHEN NEW.plugins_data IS NULL THEN '{}'::jsonb
        WHEN jsonb_typeof(NEW.plugins_data) = 'object' THEN NEW.plugins_data END;
BEGIN
    IF plugin IS NULL OR new_data IS NULL OR (old_data - plugin) IS DISTINCT FROM (new_data - plugin) THEN
        RAISE EXCEPTION 'plugin SQL may change only its own key (%) of core_npc.plugins_data', COALESCE(plugin, 'none')
            USING ERRCODE = 'insufficient_privilege';
    END IF;
    RETURN NEW;
END
$$;

-- next
CREATE FUNCTION core_npc_private_thought_purge_unheard() RETURNS trigger
    LANGUAGE plpgsql
    SET search_path FROM CURRENT
    AS $$ BEGIN DELETE FROM core_npc_private_thought WHERE event_id = NEW.id; RETURN NULL; END $$;

-- next
CREATE FUNCTION core_playthrough_copy_cleanup_preview_consume() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF NEW.preview_token IS DISTINCT FROM OLD.preview_token
       OR NEW.copy_ids IS DISTINCT FROM OLD.copy_ids
       OR NEW.expires_at IS DISTINCT FROM OLD.expires_at
       OR OLD.consumed_at IS NOT NULL
       OR NEW.consumed_at IS NULL
       OR NEW.outcome IS NULL
    THEN
        RAISE EXCEPTION '% preview is single-use and its copy ids are immutable', TG_TABLE_NAME
            USING ERRCODE = 'restrict_violation';
    END IF;
    RETURN NEW;
END
$$;

-- next
CREATE FUNCTION core_playthrough_copy_cleanup_preview_ids() RETURNS trigger
    LANGUAGE plpgsql
    AS $_$
BEGIN
    IF jsonb_typeof(NEW.copy_ids) <> 'array'
       OR jsonb_array_length(NEW.copy_ids) < 1
       OR jsonb_array_length(NEW.copy_ids) > 50
       OR jsonb_array_length(NEW.copy_ids) <> (
            SELECT count(DISTINCT value) FROM jsonb_array_elements_text(NEW.copy_ids)
       )
       OR EXISTS (
            SELECT 1 FROM jsonb_array_elements_text(NEW.copy_ids) AS ids(value)
            WHERE value !~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
       )
    THEN
        RAISE EXCEPTION '% preview must name 1 to 50 distinct copy ids', TG_TABLE_NAME
            USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END
$_$;

-- next
CREATE FUNCTION core_playthrough_copy_cleanup_preview_keep() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    RAISE EXCEPTION '% previews are kept', TG_TABLE_NAME USING ERRCODE = 'restrict_violation';
END
$$;

-- next
CREATE FUNCTION core_playthrough_copy_refuse_update() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ BEGIN RAISE EXCEPTION '% rows are immutable', TG_TABLE_NAME USING ERRCODE = 'restrict_violation'; END $$;

-- next
CREATE FUNCTION core_profiles_refuse_role_change() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ BEGIN IF TG_OP = 'DELETE' THEN IF OLD.settings_role IS NOT NULL THEN RAISE EXCEPTION 'The % profile cannot be deleted.', OLD.settings_role; END IF; RETURN OLD; END IF; IF NEW.settings_role IS DISTINCT FROM OLD.settings_role OR (OLD.settings_role IS NOT NULL AND NEW.id IS DISTINCT FROM OLD.id) THEN RAISE EXCEPTION 'A profile settings role and its ID cannot change.'; END IF; RETURN NEW; END $$;

-- next
CREATE FUNCTION core_timeline_archive_row() RETURNS trigger
    LANGUAGE plpgsql
    SET search_path FROM CURRENT
    AS $$
DECLARE
    branch TEXT := current_setting('chim.timeline_branch', true);
BEGIN
    IF branch IS NOT NULL AND branch <> '' THEN
        INSERT INTO core_timeline_branch_row (branch_id, table_name, row_data)
        SELECT branch::uuid, TG_TABLE_NAME, to_jsonb(gone) - 'embedding_384' - 'embedding_768' - 'search_fts'
        FROM archived_rows gone;
    END IF;
    RETURN NULL;
END
$$;
