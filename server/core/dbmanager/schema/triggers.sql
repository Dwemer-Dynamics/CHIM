-- CHIM release baseline: triggers. Keep immutable after release.

CREATE TRIGGER core_ai_quest_activation_immutable BEFORE UPDATE ON core_ai_quest_activation FOR EACH ROW EXECUTE FUNCTION core_ai_quest_refuse_update();

-- next
CREATE TRIGGER core_ai_quest_definition_immutable BEFORE UPDATE ON core_ai_quest_definition FOR EACH ROW EXECUTE FUNCTION core_ai_quest_refuse_update();

-- next
CREATE TRIGGER core_chat_mode_guard_delete BEFORE DELETE ON core_chat_mode FOR EACH ROW EXECUTE FUNCTION core_chat_mode_guard();

-- next
CREATE TRIGGER core_chat_mode_guard_insert BEFORE INSERT ON core_chat_mode FOR EACH ROW EXECUTE FUNCTION core_chat_mode_guard();

-- next
CREATE TRIGGER core_narrator_authored_limit BEFORE INSERT ON core_narrator_authored FOR EACH ROW EXECUTE FUNCTION core_narrator_authored_limit();

-- next
CREATE TRIGGER core_narrator_observed_shape BEFORE INSERT OR UPDATE ON core_narrator_observed FOR EACH ROW EXECUTE FUNCTION core_narrator_observed_shape();

-- next
CREATE TRIGGER core_npc_plugins_data_guard BEFORE UPDATE OF plugins_data ON core_npc FOR EACH ROW WHEN ((CURRENT_USER = 'chim_plugins'::name)) EXECUTE FUNCTION core_npc_plugins_data_guard();

-- next
CREATE TRIGGER core_npc_private_thought_purge_unheard AFTER UPDATE OF dialogue_status ON core_context_event FOR EACH ROW WHEN (((old.dialogue_status = 'pending'::text) AND (new.dialogue_status IS DISTINCT FROM 'pending'::text) AND (NOT ((NOT (new.dialogue_status IS DISTINCT FROM 'spoken'::text)) AND (NOT ((new.context_metadata ->> 'speech_confirmation'::text) IS DISTINCT FROM 'confirmed'::text)) AND (NOT ((new.context_metadata ->> 'reason'::text) IS DISTINCT FROM 'played'::text)))))) EXECUTE FUNCTION core_npc_private_thought_purge_unheard();

-- next
CREATE TRIGGER core_playthrough_copy_cleanup_preview_consume BEFORE UPDATE ON core_playthrough_copy_cleanup_preview FOR EACH ROW EXECUTE FUNCTION core_playthrough_copy_cleanup_preview_consume();

-- next
CREATE TRIGGER core_playthrough_copy_cleanup_preview_ids BEFORE INSERT ON core_playthrough_copy_cleanup_preview FOR EACH ROW EXECUTE FUNCTION core_playthrough_copy_cleanup_preview_ids();

-- next
CREATE TRIGGER core_playthrough_copy_cleanup_preview_keep BEFORE DELETE ON core_playthrough_copy_cleanup_preview FOR EACH ROW EXECUTE FUNCTION core_playthrough_copy_cleanup_preview_keep();

-- next
CREATE TRIGGER core_playthrough_copy_immutable BEFORE UPDATE ON core_playthrough_copy FOR EACH ROW EXECUTE FUNCTION core_playthrough_copy_refuse_update();

-- next
CREATE TRIGGER core_playthrough_copy_recovery_immutable BEFORE UPDATE ON core_playthrough_copy_recovery FOR EACH ROW EXECUTE FUNCTION core_playthrough_copy_refuse_update();

-- next
CREATE TRIGGER core_profiles_settings_role_immutable BEFORE DELETE OR UPDATE ON core_profiles FOR EACH ROW EXECUTE FUNCTION core_profiles_refuse_role_change();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_bgl_conversation REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_bgl_encounter REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_bgl_encounter_receipt REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_bgl_encounter_transition REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_bgl_history REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_bgl_ledger REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_bgl_letter REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_bgl_letter_courier_receipt REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_bgl_run REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_bgl_task REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_come_closer_issued REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_context_event REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_game_milestone REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_memory REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_narrator_diary REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_npc_diary REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_npc_dynamic_profile_history REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_npc_greeting REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_npc_private_thought REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_npc_runtime_history REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_npc_task_progress REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_npc_task_save_mark REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_oghma_update REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_physical_observation REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_player_diary REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_player_diary_receipt REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_plugin_save_store REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_save_point REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();

-- next
CREATE TRIGGER core_timeline_archive AFTER DELETE ON core_wait_diary_job REFERENCING OLD TABLE AS archived_rows FOR EACH STATEMENT EXECUTE FUNCTION core_timeline_archive_row();
