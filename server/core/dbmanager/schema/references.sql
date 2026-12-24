-- CHIM release baseline: references. Keep immutable after release.

ALTER TABLE ONLY core_action_offer_capture
    ADD CONSTRAINT core_action_offer_capture_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_action_offer_capture
    ADD CONSTRAINT core_action_offer_capture_request_fk FOREIGN KEY (request_id) REFERENCES core_dialogue_request(request_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_action_receipt
    ADD CONSTRAINT core_action_receipt_message_fk FOREIGN KEY (action_message_id) REFERENCES core_message_queue(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_ai_quest_activation
    ADD CONSTRAINT core_ai_quest_activation_definition_fk FOREIGN KEY (playthrough_id, quest_id, revision) REFERENCES core_ai_quest_definition(playthrough_id, quest_id, revision) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_ai_quest_asset_sync
    ADD CONSTRAINT core_ai_quest_asset_sync_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_ai_quest_definition
    ADD CONSTRAINT core_ai_quest_definition_quest_fk FOREIGN KEY (playthrough_id, quest_id) REFERENCES core_ai_quest(playthrough_id, quest_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_ai_quest
    ADD CONSTRAINT core_ai_quest_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_assistant_message
    ADD CONSTRAINT core_assistant_message_conversation_id_fkey FOREIGN KEY (conversation_id) REFERENCES core_assistant_conversation(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_assistant_message
    ADD CONSTRAINT core_assistant_message_turn_id_fkey FOREIGN KEY (turn_id) REFERENCES core_assistant_turn(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_assistant_turn
    ADD CONSTRAINT core_assistant_turn_conversation_id_fkey FOREIGN KEY (conversation_id) REFERENCES core_assistant_conversation(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_bard_song
    ADD CONSTRAINT core_bard_song_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_bgl_encounter_hold
    ADD CONSTRAINT core_bgl_encounter_hold_encounter_id_playthrough_id_fkey FOREIGN KEY (encounter_id, playthrough_id) REFERENCES core_bgl_encounter(encounter_id, playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_bgl_encounter_loot
    ADD CONSTRAINT core_bgl_encounter_loot_encounter_id_playthrough_id_fkey FOREIGN KEY (encounter_id, playthrough_id) REFERENCES core_bgl_encounter(encounter_id, playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_bgl_encounter_participant
    ADD CONSTRAINT core_bgl_encounter_participant_encounter_id_playthrough_id_fkey FOREIGN KEY (encounter_id, playthrough_id) REFERENCES core_bgl_encounter(encounter_id, playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_bgl_encounter_receipt
    ADD CONSTRAINT core_bgl_encounter_receipt_encounter_id_playthrough_id_fkey FOREIGN KEY (encounter_id, playthrough_id) REFERENCES core_bgl_encounter(encounter_id, playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_bgl_encounter_transition
    ADD CONSTRAINT core_bgl_encounter_transition_encounter_id_playthrough_id_fkey FOREIGN KEY (encounter_id, playthrough_id) REFERENCES core_bgl_encounter(encounter_id, playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_bgl_letter_courier_receipt
    ADD CONSTRAINT core_bgl_letter_courier_receipt_letter_id_playthrough_id_fkey FOREIGN KEY (letter_id, playthrough_id) REFERENCES core_bgl_letter(id, playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_bgl_nav_route
    ADD CONSTRAINT core_bgl_nav_route_from_location_id_fkey FOREIGN KEY (from_location_id) REFERENCES core_location(location_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_bgl_nav_route
    ADD CONSTRAINT core_bgl_nav_route_signature_fkey FOREIGN KEY (signature) REFERENCES core_bgl_nav_graph(signature) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_bgl_nav_route
    ADD CONSTRAINT core_bgl_nav_route_to_location_id_fkey FOREIGN KEY (to_location_id) REFERENCES core_location(location_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_character_creation
    ADD CONSTRAINT core_character_creation_character_id_fkey FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_chat_mode
    ADD CONSTRAINT core_chat_mode_connector_id_fkey FOREIGN KEY (connector_id) REFERENCES core_llm_connector(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_combat_bark
    ADD CONSTRAINT core_combat_bark_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_come_closer_issued
    ADD CONSTRAINT core_come_closer_issued_character_fk FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_come_closer_issued
    ADD CONSTRAINT core_come_closer_issued_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_companion_reading
    ADD CONSTRAINT core_companion_reading_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_director_moment
    ADD CONSTRAINT core_director_moment_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_director_scene_note
    ADD CONSTRAINT core_director_scene_note_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_director_scene_plan
    ADD CONSTRAINT core_director_scene_plan_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_edit_audit
    ADD CONSTRAINT core_edit_audit_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES core_timeline_branch(branch_id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_edit_audit
    ADD CONSTRAINT core_edit_audit_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_game_milestone
    ADD CONSTRAINT core_game_milestone_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_interact_receipt
    ADD CONSTRAINT core_interact_receipt_run_fk FOREIGN KEY (run_id) REFERENCES core_interact_run(run_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_interact_run
    ADD CONSTRAINT core_interact_run_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_itt_connector
    ADD CONSTRAINT core_itt_connector_api_badge_fk FOREIGN KEY (api_badge_id) REFERENCES core_api_badge(id) ON DELETE RESTRICT;

-- next
ALTER TABLE ONLY core_llm_connector
    ADD CONSTRAINT core_llm_connector_api_badge_fk FOREIGN KEY (api_badge_id) REFERENCES core_api_badge(id) ON DELETE RESTRICT;

-- next
ALTER TABLE ONLY core_llm_request_log
    ADD CONSTRAINT core_llm_request_log_replay_fk FOREIGN KEY (replay_of_id) REFERENCES core_llm_request_log(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_location_custom
    ADD CONSTRAINT core_location_custom_location_id_fkey FOREIGN KEY (location_id) REFERENCES core_location(location_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_location
    ADD CONSTRAINT core_location_hold_location_id_fkey FOREIGN KEY (hold_location_id) REFERENCES core_location(location_id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_location
    ADD CONSTRAINT core_location_map_worldspace_id_fkey FOREIGN KEY (map_worldspace_id) REFERENCES core_worldspace(worldspace_id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_location_marker
    ADD CONSTRAINT core_location_marker_location_id_fkey FOREIGN KEY (location_id) REFERENCES core_location(location_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_location_marker
    ADD CONSTRAINT core_location_marker_worldspace_id_fkey FOREIGN KEY (worldspace_id) REFERENCES core_worldspace(worldspace_id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_location
    ADD CONSTRAINT core_location_parent_location_id_fkey FOREIGN KEY (parent_location_id) REFERENCES core_location(location_id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_location_state
    ADD CONSTRAINT core_location_state_location_id_fkey FOREIGN KEY (location_id) REFERENCES core_location(location_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_location_visited
    ADD CONSTRAINT core_location_visited_location_id_fkey FOREIGN KEY (location_id) REFERENCES core_location(location_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_memory
    ADD CONSTRAINT core_memory_reinforces_id_fkey FOREIGN KEY (reinforces_id) REFERENCES core_memory(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_memory_recall_audit
    ADD CONSTRAINT core_memory_recall_audit_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_authored
    ADD CONSTRAINT core_narrator_authored_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_checkpoint
    ADD CONSTRAINT core_narrator_checkpoint_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_checkpoint
    ADD CONSTRAINT core_narrator_checkpoint_playthrough_id_parent_token_fkey FOREIGN KEY (playthrough_id, parent_token) REFERENCES core_narrator_checkpoint(playthrough_id, token);

-- next
ALTER TABLE ONLY core_narrator_definition
    ADD CONSTRAINT core_narrator_definition_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_diary
    ADD CONSTRAINT core_narrator_diary_last_event_id_fkey FOREIGN KEY (last_event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_diary
    ADD CONSTRAINT core_narrator_diary_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_diary_setting
    ADD CONSTRAINT core_narrator_diary_setting_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_diary_target
    ADD CONSTRAINT core_narrator_diary_target_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_draft
    ADD CONSTRAINT core_narrator_draft_playthrough_id_narrator_id_fkey FOREIGN KEY (playthrough_id, narrator_id) REFERENCES core_narrator_authored(playthrough_id, narrator_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_generation
    ADD CONSTRAINT core_narrator_generation_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_npc_action
    ADD CONSTRAINT core_narrator_npc_action_character_id_fkey FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_observed
    ADD CONSTRAINT core_narrator_observed_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_quest_comment
    ADD CONSTRAINT core_narrator_quest_comment_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_quest_occurrence
    ADD CONSTRAINT core_narrator_quest_occurrence_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_transcript
    ADD CONSTRAINT core_narrator_transcript_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_narrator_transcript
    ADD CONSTRAINT core_narrator_transcript_playthrough_id_narrator_id_parent_fkey FOREIGN KEY (playthrough_id, narrator_id, parent_id) REFERENCES core_narrator_transcript(playthrough_id, narrator_id, entry_id);

-- next
ALTER TABLE ONLY core_narrator_welcome
    ADD CONSTRAINT core_narrator_welcome_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_actor
    ADD CONSTRAINT core_npc_actor_base_plugin_fk FOREIGN KEY (base_plugin) REFERENCES core_game_files(canonical_name) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_npc_actor
    ADD CONSTRAINT core_npc_actor_character_fk FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_biography_application
    ADD CONSTRAINT core_npc_biography_application_character_id_fkey FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_biography_application
    ADD CONSTRAINT core_npc_biography_application_template_id_fkey FOREIGN KEY (template_id) REFERENCES core_npc_biography_template(id);

-- next
ALTER TABLE ONLY core_npc_biography_stock
    ADD CONSTRAINT core_npc_biography_stock_name_fk FOREIGN KEY (npc_name) REFERENCES core_npc_biography_name(npc_name) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_biography_import
    ADD CONSTRAINT core_npc_biography_import_character_fk FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_biography_request
    ADD CONSTRAINT core_npc_biography_request_npc_fk FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_biography_request
    ADD CONSTRAINT core_npc_biography_request_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_custom
    ADD CONSTRAINT core_npc_custom_character_fk FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_diary
    ADD CONSTRAINT core_npc_diary_character_fk FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_diary
    ADD CONSTRAINT core_npc_diary_connector_fk FOREIGN KEY (connector_id) REFERENCES core_llm_connector(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_npc_diary
    ADD CONSTRAINT core_npc_diary_last_event_fk FOREIGN KEY (last_event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_diary
    ADD CONSTRAINT core_npc_diary_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_diary
    ADD CONSTRAINT core_npc_diary_wait_event_fk FOREIGN KEY (wait_event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_dynamic_profile_history
    ADD CONSTRAINT core_npc_dynamic_profile_history_npc_fk FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_dynamic_profile_history
    ADD CONSTRAINT core_npc_dynamic_profile_history_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_faction
    ADD CONSTRAINT core_npc_faction_character_id_fkey FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_faction
    ADD CONSTRAINT core_npc_faction_faction_id_fkey FOREIGN KEY (faction_id) REFERENCES core_faction(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_greeting
    ADD CONSTRAINT core_npc_greeting_character_fk FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_greeting
    ADD CONSTRAINT core_npc_greeting_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_history
    ADD CONSTRAINT core_npc_history_npc_fk FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_plan
    ADD CONSTRAINT core_npc_plan_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_private_thought
    ADD CONSTRAINT core_npc_private_thought_event_fk FOREIGN KEY (event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc
    ADD CONSTRAINT core_npc_profile_fk FOREIGN KEY (profile_id) REFERENCES core_profiles(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_npc_profile_revision
    ADD CONSTRAINT core_npc_profile_revision_npc_fk FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_profile_rule
    ADD CONSTRAINT core_npc_profile_rule_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES core_profiles(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_npc_runtime_history
    ADD CONSTRAINT core_npc_runtime_history_character_id_fkey FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_runtime_history
    ADD CONSTRAINT core_npc_runtime_history_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_runtime
    ADD CONSTRAINT core_npc_runtime_npc_fk FOREIGN KEY (character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_runtime
    ADD CONSTRAINT core_npc_runtime_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_schedule_execution
    ADD CONSTRAINT core_npc_schedule_execution_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_schedule_save_mark
    ADD CONSTRAINT core_npc_schedule_save_mark_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_script_trigger
    ADD CONSTRAINT core_npc_script_trigger_def_id_fkey FOREIGN KEY (def_id) REFERENCES core_npc_script_def(def_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_script_trigger
    ADD CONSTRAINT core_npc_script_trigger_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_sentiment_recalculation
    ADD CONSTRAINT core_npc_sentiment_recalculation_cursor_diary_id_fkey FOREIGN KEY (cursor_diary_id) REFERENCES core_npc_diary(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_npc_sentiment_recalculation
    ADD CONSTRAINT core_npc_sentiment_recalculation_cursor_event_id_fkey FOREIGN KEY (cursor_event_id) REFERENCES core_context_event(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_npc_sentiment_recalculation
    ADD CONSTRAINT core_npc_sentiment_recalculation_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_sentiment_recalculation
    ADD CONSTRAINT core_npc_sentiment_recalculation_source_character_id_fkey FOREIGN KEY (source_character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_sentiment_recalculation
    ADD CONSTRAINT core_npc_sentiment_recalculation_target_character_id_fkey FOREIGN KEY (target_character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_sentiment_snapshot
    ADD CONSTRAINT core_npc_sentiment_snapshot_cursor_diary_id_fkey FOREIGN KEY (cursor_diary_id) REFERENCES core_npc_diary(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_sentiment_snapshot
    ADD CONSTRAINT core_npc_sentiment_snapshot_cursor_event_id_fkey FOREIGN KEY (cursor_event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_sentiment_snapshot
    ADD CONSTRAINT core_npc_sentiment_snapshot_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_sentiment_snapshot
    ADD CONSTRAINT core_npc_sentiment_snapshot_source_character_id_fkey FOREIGN KEY (source_character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_sentiment_snapshot
    ADD CONSTRAINT core_npc_sentiment_snapshot_target_character_id_fkey FOREIGN KEY (target_character_id) REFERENCES core_npc(character_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_task_destination_run
    ADD CONSTRAINT core_npc_task_destination_run_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_task
    ADD CONSTRAINT core_npc_task_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_task_progress
    ADD CONSTRAINT core_npc_task_progress_task_fk FOREIGN KEY (task_id, playthrough_id) REFERENCES core_npc_task(task_id, playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_task_save_mark
    ADD CONSTRAINT core_npc_task_save_mark_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_npc_trigger_happening
    ADD CONSTRAINT core_npc_trigger_happening_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_oghma_gameplay_contact
    ADD CONSTRAINT core_oghma_gameplay_contact_event_fk FOREIGN KEY (source_event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_oghma_gameplay_contact
    ADD CONSTRAINT core_oghma_gameplay_contact_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_oghma_gameplay_state
    ADD CONSTRAINT core_oghma_gameplay_state_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_oghma_rumor_scan
    ADD CONSTRAINT core_oghma_rumor_scan_event_fk FOREIGN KEY (event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_oghma_rumor_scan
    ADD CONSTRAINT core_oghma_rumor_scan_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_oghma_update
    ADD CONSTRAINT core_oghma_update_event_fk FOREIGN KEY (source_event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_oghma_update
    ADD CONSTRAINT core_oghma_update_milestone_fk FOREIGN KEY (milestone_id) REFERENCES core_game_milestone(milestone_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_oghma_update
    ADD CONSTRAINT core_oghma_update_parent_fk FOREIGN KEY (parent_update_id) REFERENCES core_oghma_update(update_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_oghma_update
    ADD CONSTRAINT core_oghma_update_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_physical_observation
    ADD CONSTRAINT core_physical_observation_context_event_fk FOREIGN KEY (context_event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_player_diary
    ADD CONSTRAINT core_player_diary_connector_fk FOREIGN KEY (connector_id) REFERENCES core_llm_connector(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_player_diary
    ADD CONSTRAINT core_player_diary_last_event_fk FOREIGN KEY (last_event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_player_diary
    ADD CONSTRAINT core_player_diary_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_player_diary_receipt
    ADD CONSTRAINT core_player_diary_receipt_entry_fk FOREIGN KEY (entry_id) REFERENCES core_player_diary(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_player_diary_receipt
    ADD CONSTRAINT core_player_diary_receipt_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_player_diary_receipt
    ADD CONSTRAINT core_player_diary_receipt_trigger_event_fk FOREIGN KEY (trigger_event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_player_diary_setting
    ADD CONSTRAINT core_player_diary_setting_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_player_diary
    ADD CONSTRAINT core_player_diary_trigger_event_fk FOREIGN KEY (trigger_event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_playthrough_copy
    ADD CONSTRAINT core_playthrough_copy_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_playthrough
    ADD CONSTRAINT core_playthrough_player_portrait_image_id_fkey FOREIGN KEY (player_portrait_image_id) REFERENCES core_soulgaze_image(image_id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_playthrough
    ADD CONSTRAINT core_playthrough_player_portrait_override_id_fkey FOREIGN KEY (player_portrait_override_id) REFERENCES core_soulgaze_image(image_id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_plugin_actor_fact
    ADD CONSTRAINT core_plugin_actor_fact_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_plugin_event_mark
    ADD CONSTRAINT core_plugin_event_mark_event_fk FOREIGN KEY (event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_plugin_event_tag
    ADD CONSTRAINT core_plugin_event_tag_event_fk FOREIGN KEY (event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_profile_chat_mode
    ADD CONSTRAINT core_profile_chat_mode_connector_id_fkey FOREIGN KEY (connector_id) REFERENCES core_llm_connector(id) ON DELETE RESTRICT;

-- next
ALTER TABLE ONLY core_profile_chat_mode
    ADD CONSTRAINT core_profile_chat_mode_mode_key_fkey FOREIGN KEY (mode_key) REFERENCES core_chat_mode(mode_key) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_profile_chat_mode
    ADD CONSTRAINT core_profile_chat_mode_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES core_profiles(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_profiles
    ADD CONSTRAINT core_profiles_diary_fk FOREIGN KEY (diary_connector_id) REFERENCES core_llm_connector(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_profiles
    ADD CONSTRAINT core_profiles_itt_fk FOREIGN KEY (itt_connector_id) REFERENCES core_itt_connector(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_profiles
    ADD CONSTRAINT core_profiles_llm_fallback_fk FOREIGN KEY (llm_fallback_id) REFERENCES core_llm_connector(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_profiles
    ADD CONSTRAINT core_profiles_llm_formatter_fk FOREIGN KEY (llm_formatter_id) REFERENCES core_llm_connector(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_profiles
    ADD CONSTRAINT core_profiles_llm_primary_fk FOREIGN KEY (llm_primary_id) REFERENCES core_llm_connector(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_profiles
    ADD CONSTRAINT core_profiles_llm_quaternary_fk FOREIGN KEY (llm_quaternary_id) REFERENCES core_llm_connector(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_profiles
    ADD CONSTRAINT core_profiles_llm_secondary_fk FOREIGN KEY (llm_secondary_id) REFERENCES core_llm_connector(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_profiles
    ADD CONSTRAINT core_profiles_llm_tertiary_fk FOREIGN KEY (llm_tertiary_id) REFERENCES core_llm_connector(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_profiles
    ADD CONSTRAINT core_profiles_tts_fk FOREIGN KEY (tts_connector_id) REFERENCES core_tts_connector(id) ON DELETE SET NULL;

-- next
ALTER TABLE ONLY core_reply_rating
    ADD CONSTRAINT core_reply_rating_log_fk FOREIGN KEY (log_id) REFERENCES core_llm_request_log(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_save_point
    ADD CONSTRAINT core_save_point_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_scene_note
    ADD CONSTRAINT core_scene_note_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_skyrim_stat_snapshot
    ADD CONSTRAINT core_skyrim_stat_snapshot_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_stt_connector
    ADD CONSTRAINT core_stt_connector_api_badge_fk FOREIGN KEY (api_badge_id) REFERENCES core_api_badge(id) ON DELETE RESTRICT;

-- next
ALTER TABLE ONLY core_timeline_branch
    ADD CONSTRAINT core_timeline_branch_playthrough_id_fkey FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_timeline_branch_row
    ADD CONSTRAINT core_timeline_branch_row_branch_id_fkey FOREIGN KEY (branch_id) REFERENCES core_timeline_branch(branch_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_tts_connector
    ADD CONSTRAINT core_tts_connector_api_badge_fk FOREIGN KEY (api_badge_id) REFERENCES core_api_badge(id) ON DELETE RESTRICT;

-- next
ALTER TABLE ONLY core_vanilla_quest_decision
    ADD CONSTRAINT core_vanilla_quest_decision_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_wait_diary_job
    ADD CONSTRAINT core_wait_diary_job_event_fk FOREIGN KEY (wait_event_id) REFERENCES core_context_event(id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_wait_diary_job
    ADD CONSTRAINT core_wait_diary_job_playthrough_fk FOREIGN KEY (playthrough_id) REFERENCES core_playthrough(playthrough_id) ON DELETE CASCADE;

-- next
ALTER TABLE ONLY core_worldspace
    ADD CONSTRAINT core_worldspace_map_worldspace_id_fkey FOREIGN KEY (map_worldspace_id) REFERENCES core_worldspace(worldspace_id) ON DELETE SET NULL;
