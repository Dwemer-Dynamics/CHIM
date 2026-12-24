-- CHIM release baseline: constraints. Keep immutable after release.

ALTER TABLE ONLY core_action_custom
    ADD CONSTRAINT core_action_custom_pkey PRIMARY KEY (owner, action_id);

-- next
ALTER TABLE ONLY core_action_offer_capture
    ADD CONSTRAINT core_action_offer_capture_actor UNIQUE (request_id, character_id, surface);

-- next
ALTER TABLE ONLY core_action_offer_capture
    ADD CONSTRAINT core_action_offer_capture_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_action
    ADD CONSTRAINT core_action_pkey PRIMARY KEY (action_id);

-- next
ALTER TABLE ONLY core_action_receipt
    ADD CONSTRAINT core_action_receipt_pkey PRIMARY KEY (action_message_id);

-- next
ALTER TABLE ONLY core_ai_quest_activation
    ADD CONSTRAINT core_ai_quest_activation_pkey PRIMARY KEY (playthrough_id, quest_id);

-- next
ALTER TABLE ONLY core_ai_quest_asset_sync
    ADD CONSTRAINT core_ai_quest_asset_sync_pkey PRIMARY KEY (playthrough_id, unit);

-- next
ALTER TABLE ONLY core_ai_quest
    ADD CONSTRAINT core_ai_quest_create_request UNIQUE (playthrough_id, create_request_id);

-- next
ALTER TABLE ONLY core_ai_quest_definition
    ADD CONSTRAINT core_ai_quest_definition_pkey PRIMARY KEY (playthrough_id, quest_id, revision);

-- next
ALTER TABLE ONLY core_ai_quest
    ADD CONSTRAINT core_ai_quest_pkey PRIMARY KEY (quest_id);

-- next
ALTER TABLE ONLY core_ai_quest
    ADD CONSTRAINT core_ai_quest_playthrough_quest UNIQUE (playthrough_id, quest_id);

-- next
ALTER TABLE ONLY core_api_badge
    ADD CONSTRAINT core_api_badge_label_unique UNIQUE (label);

-- next
ALTER TABLE ONLY core_api_badge
    ADD CONSTRAINT core_api_badge_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_assistant_audit
    ADD CONSTRAINT core_assistant_audit_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_assistant_conversation
    ADD CONSTRAINT core_assistant_conversation_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_assistant_message
    ADD CONSTRAINT core_assistant_message_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_assistant_turn
    ADD CONSTRAINT core_assistant_turn_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_bard_song
    ADD CONSTRAINT core_bard_song_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_bard_song
    ADD CONSTRAINT core_bard_song_recording_key_key UNIQUE (recording_key);

-- next
ALTER TABLE ONLY core_bgl_conversation
    ADD CONSTRAINT core_bgl_conversation_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_bgl_encounter_hold
    ADD CONSTRAINT core_bgl_encounter_hold_pkey PRIMARY KEY (playthrough_id, character_id);

-- next
ALTER TABLE ONLY core_bgl_encounter
    ADD CONSTRAINT core_bgl_encounter_key UNIQUE (encounter_key);

-- next
ALTER TABLE ONLY core_bgl_encounter_loot
    ADD CONSTRAINT core_bgl_encounter_loot_line UNIQUE (operation_id, source_character_id, recipient_character_id, item_key);

-- next
ALTER TABLE ONLY core_bgl_encounter
    ADD CONSTRAINT core_bgl_encounter_loot_operation UNIQUE (loot_operation_id);

-- next
ALTER TABLE ONLY core_bgl_encounter_loot
    ADD CONSTRAINT core_bgl_encounter_loot_pkey PRIMARY KEY (loot_id);

-- next
ALTER TABLE ONLY core_bgl_encounter
    ADD CONSTRAINT core_bgl_encounter_outcome_operation UNIQUE (outcome_operation_id);

-- next
ALTER TABLE ONLY core_bgl_encounter_participant
    ADD CONSTRAINT core_bgl_encounter_participant_actor UNIQUE (encounter_id, character_id);

-- next
ALTER TABLE ONLY core_bgl_encounter_participant
    ADD CONSTRAINT core_bgl_encounter_participant_pkey PRIMARY KEY (participant_id);

-- next
ALTER TABLE ONLY core_bgl_encounter
    ADD CONSTRAINT core_bgl_encounter_pkey PRIMARY KEY (encounter_id);

-- next
ALTER TABLE ONLY core_bgl_encounter_receipt
    ADD CONSTRAINT core_bgl_encounter_receipt_pkey PRIMARY KEY (receipt_id);

-- next
ALTER TABLE ONLY core_bgl_encounter_receipt
    ADD CONSTRAINT core_bgl_encounter_receipt_subject UNIQUE (operation_id, subject_key);

-- next
ALTER TABLE ONLY core_bgl_encounter
    ADD CONSTRAINT core_bgl_encounter_scope UNIQUE (encounter_id, playthrough_id);

-- next
ALTER TABLE ONLY core_bgl_encounter_transition
    ADD CONSTRAINT core_bgl_encounter_transition_gate UNIQUE (encounter_id, operation_id, gate);

-- next
ALTER TABLE ONLY core_bgl_encounter_transition
    ADD CONSTRAINT core_bgl_encounter_transition_pkey PRIMARY KEY (transition_id);

-- next
ALTER TABLE ONLY core_bgl_history
    ADD CONSTRAINT core_bgl_history_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_bgl_item_price
    ADD CONSTRAINT core_bgl_item_price_pkey PRIMARY KEY (playthrough_id, plugin, baseid);

-- next
ALTER TABLE ONLY core_bgl_ledger
    ADD CONSTRAINT core_bgl_ledger_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_bgl_letter_courier_receipt
    ADD CONSTRAINT core_bgl_letter_courier_receipt_pkey PRIMARY KEY (letter_id, state);

-- next
ALTER TABLE ONLY core_bgl_letter
    ADD CONSTRAINT core_bgl_letter_courier_scope UNIQUE (id, playthrough_id);

-- next
ALTER TABLE ONLY core_bgl_letter
    ADD CONSTRAINT core_bgl_letter_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_bgl_merchant
    ADD CONSTRAINT core_bgl_merchant_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_bgl_merchant
    ADD CONSTRAINT core_bgl_merchant_ref UNIQUE (playthrough_id, plugin, refid);

-- next
ALTER TABLE ONLY core_bgl_nav_graph
    ADD CONSTRAINT core_bgl_nav_graph_pkey PRIMARY KEY (signature);

-- next
ALTER TABLE ONLY core_bgl_nav_route
    ADD CONSTRAINT core_bgl_nav_route_pkey PRIMARY KEY (signature, from_location_id, to_location_id);

-- next
ALTER TABLE ONLY core_bgl_position
    ADD CONSTRAINT core_bgl_position_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_bgl_run
    ADD CONSTRAINT core_bgl_run_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_bgl_task
    ADD CONSTRAINT core_bgl_task_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_book
    ADD CONSTRAINT core_book_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_character_creation
    ADD CONSTRAINT core_character_creation_creation_key_key UNIQUE (creation_key);

-- next
ALTER TABLE ONLY core_character_creation
    ADD CONSTRAINT core_character_creation_pkey PRIMARY KEY (character_id);

-- next
ALTER TABLE ONLY core_chat_mode
    ADD CONSTRAINT core_chat_mode_mode_key_key UNIQUE (mode_key);

-- next
ALTER TABLE ONLY core_chat_mode
    ADD CONSTRAINT core_chat_mode_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_combat_bark
    ADD CONSTRAINT core_combat_bark_pkey PRIMARY KEY (playthrough_id);

-- next
ALTER TABLE ONLY core_come_closer_issued
    ADD CONSTRAINT core_come_closer_issued_pkey PRIMARY KEY (issue_id);

-- next
ALTER TABLE ONLY core_companion_reading
    ADD CONSTRAINT core_companion_reading_pkey PRIMARY KEY (playthrough_id);

-- next
ALTER TABLE ONLY core_config_setting
    ADD CONSTRAINT core_config_setting_pkey PRIMARY KEY (config_key);

-- next
ALTER TABLE ONLY core_context_event
    ADD CONSTRAINT core_context_event_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_creator_item_scan
    ADD CONSTRAINT core_creator_item_scan_pkey PRIMARY KEY (singleton);

-- next
ALTER TABLE ONLY core_dialogue_request
    ADD CONSTRAINT core_dialogue_request_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_dialogue_request
    ADD CONSTRAINT core_dialogue_request_request_id_key UNIQUE (request_id);

-- next
ALTER TABLE ONLY core_director_moment
    ADD CONSTRAINT core_director_moment_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_director_scene_note
    ADD CONSTRAINT core_director_scene_note_key UNIQUE (playthrough_id, session_id, note_id);

-- next
ALTER TABLE ONLY core_director_scene_note
    ADD CONSTRAINT core_director_scene_note_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_director_scene_plan
    ADD CONSTRAINT core_director_scene_plan_key UNIQUE (playthrough_id, session_id, plan_id);

-- next
ALTER TABLE ONLY core_director_scene_plan
    ADD CONSTRAINT core_director_scene_plan_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_director_scene_plan
    ADD CONSTRAINT core_director_scene_plan_request_key UNIQUE (request_id);

-- next
ALTER TABLE ONLY core_edit_audit
    ADD CONSTRAINT core_edit_audit_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_faction_catalog_state
    ADD CONSTRAINT core_faction_catalog_state_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_faction
    ADD CONSTRAINT core_faction_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_game_files
    ADD CONSTRAINT core_game_files_pkey PRIMARY KEY (canonical_name);

-- next
ALTER TABLE ONLY core_game_milestone
    ADD CONSTRAINT core_game_milestone_pkey PRIMARY KEY (milestone_id);

-- next
ALTER TABLE ONLY core_gesture_clip
    ADD CONSTRAINT core_gesture_clip_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_gesture_variant_choice
    ADD CONSTRAINT core_gesture_variant_choice_pkey PRIMARY KEY (donor_identity);

-- next
ALTER TABLE ONLY core_gesture_variant
    ADD CONSTRAINT core_gesture_variant_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_interact_composition
    ADD CONSTRAINT core_interact_composition_pkey PRIMARY KEY (composition_id);

-- next
ALTER TABLE ONLY core_interact_receipt
    ADD CONSTRAINT core_interact_receipt_pkey PRIMARY KEY (run_id);

-- next
ALTER TABLE ONLY core_interact_run
    ADD CONSTRAINT core_interact_run_pkey PRIMARY KEY (run_id);

-- next
ALTER TABLE ONLY core_interact_run
    ADD CONSTRAINT core_interact_run_request UNIQUE (session_id, request_id);

-- next
ALTER TABLE ONLY core_item_description_custom
    ADD CONSTRAINT core_item_description_custom_pkey PRIMARY KEY (plugin, baseid);

-- next
ALTER TABLE ONLY core_item_description
    ADD CONSTRAINT core_item_description_pkey PRIMARY KEY (plugin, baseid);

-- next
ALTER TABLE ONLY core_itt_connector
    ADD CONSTRAINT core_itt_connector_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_llm_connector
    ADD CONSTRAINT core_llm_connector_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_llm_request_log
    ADD CONSTRAINT core_llm_request_log_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_location_catalog_state
    ADD CONSTRAINT core_location_catalog_state_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_location_custom
    ADD CONSTRAINT core_location_custom_pkey PRIMARY KEY (location_id);

-- next
ALTER TABLE ONLY core_location_marker
    ADD CONSTRAINT core_location_marker_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_location_marker
    ADD CONSTRAINT core_location_marker_ref_idx UNIQUE (location_id, marker_type, plugin, baseid);

-- next
ALTER TABLE ONLY core_location
    ADD CONSTRAINT core_location_pkey PRIMARY KEY (location_id);

-- next
ALTER TABLE ONLY core_location_state
    ADD CONSTRAINT core_location_state_pkey PRIMARY KEY (playthrough_id, location_id);

-- next
ALTER TABLE ONLY core_location_visited
    ADD CONSTRAINT core_location_visited_pkey PRIMARY KEY (playthrough_id, location_id);

-- next
ALTER TABLE ONLY core_media_request_log
    ADD CONSTRAINT core_media_request_log_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_memory
    ADD CONSTRAINT core_memory_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_memory_recall_audit
    ADD CONSTRAINT core_memory_recall_audit_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_message_queue
    ADD CONSTRAINT core_message_queue_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_music_connector
    ADD CONSTRAINT core_music_connector_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_narrator_authored
    ADD CONSTRAINT core_narrator_authored_pkey PRIMARY KEY (playthrough_id, narrator_id);

-- next
ALTER TABLE ONLY core_narrator_checkpoint
    ADD CONSTRAINT core_narrator_checkpoint_pkey PRIMARY KEY (playthrough_id, token);

-- next
ALTER TABLE ONLY core_narrator_checkpoint
    ADD CONSTRAINT core_narrator_checkpoint_playthrough_id_operation_id_key UNIQUE (playthrough_id, operation_id);

-- next
ALTER TABLE ONLY core_narrator_definition
    ADD CONSTRAINT core_narrator_definition_pkey PRIMARY KEY (playthrough_id, narrator_id, definition_id);

-- next
ALTER TABLE ONLY core_narrator_diary
    ADD CONSTRAINT core_narrator_diary_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_narrator_diary
    ADD CONSTRAINT core_narrator_diary_playthrough_id_narrator_id_last_event_i_key UNIQUE (playthrough_id, narrator_id, last_event_id);

-- next
ALTER TABLE ONLY core_narrator_diary_setting
    ADD CONSTRAINT core_narrator_diary_setting_pkey PRIMARY KEY (playthrough_id, narrator_id);

-- next
ALTER TABLE ONLY core_narrator_diary_target
    ADD CONSTRAINT core_narrator_diary_target_pkey PRIMARY KEY (playthrough_id);

-- next
ALTER TABLE ONLY core_narrator_draft
    ADD CONSTRAINT core_narrator_draft_pkey PRIMARY KEY (playthrough_id, narrator_id);

-- next
ALTER TABLE ONLY core_narrator_generation
    ADD CONSTRAINT core_narrator_generation_pkey PRIMARY KEY (playthrough_id, operation_id);

-- next
ALTER TABLE ONLY core_narrator_npc_action
    ADD CONSTRAINT core_narrator_npc_action_message UNIQUE (action_message_id);

-- next
ALTER TABLE ONLY core_narrator_npc_action
    ADD CONSTRAINT core_narrator_npc_action_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_narrator_observed
    ADD CONSTRAINT core_narrator_observed_pkey PRIMARY KEY (playthrough_id);

-- next
ALTER TABLE ONLY core_narrator_quest_comment
    ADD CONSTRAINT core_narrator_quest_comment_pkey PRIMARY KEY (playthrough_id);

-- next
ALTER TABLE ONLY core_narrator_quest_occurrence
    ADD CONSTRAINT core_narrator_quest_occurrence_pkey PRIMARY KEY (playthrough_id, objective_state, plugin, baseid, objective_index, instance_id);

-- next
ALTER TABLE ONLY core_narrator_transcript
    ADD CONSTRAINT core_narrator_transcript_pkey PRIMARY KEY (playthrough_id, narrator_id, entry_id);

-- next
ALTER TABLE ONLY core_narrator_welcome
    ADD CONSTRAINT core_narrator_welcome_pkey PRIMARY KEY (playthrough_id);

-- next
ALTER TABLE ONLY core_npc_actor
    ADD CONSTRAINT core_npc_actor_pkey PRIMARY KEY (plugin, refid);

-- next
ALTER TABLE ONLY core_npc_biography_template
    ADD CONSTRAINT core_npc_bio_template_name_key UNIQUE (name_key);

-- next
ALTER TABLE ONLY core_npc_biography_application
    ADD CONSTRAINT core_npc_biography_application_pkey PRIMARY KEY (character_id);

-- next
ALTER TABLE ONLY core_npc_biography_import
    ADD CONSTRAINT core_npc_biography_import_pkey PRIMARY KEY (character_id);

-- next
ALTER TABLE ONLY core_npc_biography_name
    ADD CONSTRAINT core_npc_biography_name_pkey PRIMARY KEY (npc_name);

-- next
ALTER TABLE ONLY core_npc_biography_request
    ADD CONSTRAINT core_npc_biography_request_pkey PRIMARY KEY (character_id);

-- next
ALTER TABLE ONLY core_npc_biography_stock
    ADD CONSTRAINT core_npc_biography_stock_pkey PRIMARY KEY (plugin, refid);

-- next
ALTER TABLE ONLY core_npc_biography_template
    ADD CONSTRAINT core_npc_biography_template_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_npc_custom
    ADD CONSTRAINT core_npc_custom_pkey PRIMARY KEY (character_id);

-- next
ALTER TABLE ONLY core_npc_diary
    ADD CONSTRAINT core_npc_diary_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_npc_dynamic_profile_history
    ADD CONSTRAINT core_npc_dynamic_profile_history_pkey PRIMARY KEY (copy_id);

-- next
ALTER TABLE ONLY core_npc_faction
    ADD CONSTRAINT core_npc_faction_pkey PRIMARY KEY (character_id, faction_id);

-- next
ALTER TABLE ONLY core_npc_greeting
    ADD CONSTRAINT core_npc_greeting_pkey PRIMARY KEY (greeting_id);

-- next
ALTER TABLE ONLY core_npc_history
    ADD CONSTRAINT core_npc_history_pkey PRIMARY KEY (character_id, saved_gamets);

-- next
ALTER TABLE ONLY core_npc_perception
    ADD CONSTRAINT core_npc_perception_pkey PRIMARY KEY (playthrough_id, character_id);

-- next
ALTER TABLE ONLY core_npc
    ADD CONSTRAINT core_npc_pkey PRIMARY KEY (character_id);

-- next
ALTER TABLE ONLY core_npc_plan
    ADD CONSTRAINT core_npc_plan_pkey PRIMARY KEY (plan_id);

-- next
ALTER TABLE ONLY core_npc_private_thought
    ADD CONSTRAINT core_npc_private_thought_pkey PRIMARY KEY (event_id);

-- next
ALTER TABLE ONLY core_npc_private_thought
    ADD CONSTRAINT core_npc_private_thought_request_key UNIQUE (playthrough_id, request_id, owner_character_id);

-- next
ALTER TABLE ONLY core_npc_profile_revision
    ADD CONSTRAINT core_npc_profile_revision_pkey PRIMARY KEY (revision_id);

-- next
ALTER TABLE ONLY core_npc_profile_rule
    ADD CONSTRAINT core_npc_profile_rule_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_npc_runtime_history
    ADD CONSTRAINT core_npc_runtime_history_pkey PRIMARY KEY (playthrough_id, character_id, saved_gamets);

-- next
ALTER TABLE ONLY core_npc_runtime
    ADD CONSTRAINT core_npc_runtime_pkey PRIMARY KEY (playthrough_id, character_id);

-- next
ALTER TABLE ONLY core_npc_schedule_execution
    ADD CONSTRAINT core_npc_schedule_execution_pkey PRIMARY KEY (playthrough_id, character_id);

-- next
ALTER TABLE ONLY core_npc_schedule_occurrence
    ADD CONSTRAINT core_npc_schedule_occurrence_pkey PRIMARY KEY (occurrence_id);

-- next
ALTER TABLE ONLY core_npc_schedule_occurrence
    ADD CONSTRAINT core_npc_schedule_occurrence_token_key UNIQUE (token);

-- next
ALTER TABLE ONLY core_npc_schedule
    ADD CONSTRAINT core_npc_schedule_pkey PRIMARY KEY (schedule_id);

-- next
ALTER TABLE ONLY core_npc_schedule_save_mark
    ADD CONSTRAINT core_npc_schedule_save_mark_pkey PRIMARY KEY (playthrough_id, gamets);

-- next
ALTER TABLE ONLY core_npc_script_def
    ADD CONSTRAINT core_npc_script_def_pkey PRIMARY KEY (def_id);

-- next
ALTER TABLE ONLY core_npc_script_trigger
    ADD CONSTRAINT core_npc_script_trigger_pkey PRIMARY KEY (trigger_id);

-- next
ALTER TABLE ONLY core_npc_sentiment_recalculation
    ADD CONSTRAINT core_npc_sentiment_recalculation_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_npc_sentiment_snapshot
    ADD CONSTRAINT core_npc_sentiment_snapshot_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_npc_task_destination_run
    ADD CONSTRAINT core_npc_task_destination_run_pkey PRIMARY KEY (playthrough_id);

-- next
ALTER TABLE ONLY core_npc_task
    ADD CONSTRAINT core_npc_task_pkey PRIMARY KEY (task_id);

-- next
ALTER TABLE ONLY core_npc_task_progress
    ADD CONSTRAINT core_npc_task_progress_pkey PRIMARY KEY (task_id);

-- next
ALTER TABLE ONLY core_npc_task_progress
    ADD CONSTRAINT core_npc_task_progress_seq_key UNIQUE (progress_seq);

-- next
ALTER TABLE ONLY core_npc_task_save_mark
    ADD CONSTRAINT core_npc_task_save_mark_pkey PRIMARY KEY (playthrough_id, gamets);

-- next
ALTER TABLE ONLY core_npc_task
    ADD CONSTRAINT core_npc_task_scope_key UNIQUE (task_id, playthrough_id);

-- next
ALTER TABLE ONLY core_npc_trigger_happening
    ADD CONSTRAINT core_npc_trigger_happening_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_oghma_article
    ADD CONSTRAINT core_oghma_article_pkey PRIMARY KEY (topic);

-- next
ALTER TABLE ONLY core_oghma_audit
    ADD CONSTRAINT core_oghma_audit_id_key UNIQUE (id);

-- next
ALTER TABLE ONLY core_oghma_audit
    ADD CONSTRAINT core_oghma_audit_pkey PRIMARY KEY (slot);

-- next
ALTER TABLE ONLY core_oghma_catalog_state
    ADD CONSTRAINT core_oghma_catalog_state_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_oghma_custom
    ADD CONSTRAINT core_oghma_custom_pkey PRIMARY KEY (topic);

-- next
ALTER TABLE ONLY core_oghma_gameplay_contact
    ADD CONSTRAINT core_oghma_gameplay_contact_pkey PRIMARY KEY (playthrough_id, a_character_id, b_character_id, kind, game_day);

-- next
ALTER TABLE ONLY core_oghma_gameplay_state
    ADD CONSTRAINT core_oghma_gameplay_state_pkey PRIMARY KEY (playthrough_id);

-- next
ALTER TABLE ONLY core_oghma_reader_tags
    ADD CONSTRAINT core_oghma_reader_tags_pkey PRIMARY KEY (topic);

-- next
ALTER TABLE ONLY core_oghma_rumor_scan
    ADD CONSTRAINT core_oghma_rumor_scan_pkey PRIMARY KEY (playthrough_id, game_day);

-- next
ALTER TABLE ONLY core_oghma_subject
    ADD CONSTRAINT core_oghma_subject_pkey PRIMARY KEY (plugin, formid);

-- next
ALTER TABLE ONLY core_oghma_update
    ADD CONSTRAINT core_oghma_update_pkey PRIMARY KEY (update_id);

-- next
ALTER TABLE ONLY core_oghma_update_rule
    ADD CONSTRAINT core_oghma_update_rule_pkey PRIMARY KEY (rule_id);

-- next
ALTER TABLE ONLY core_physical_observation
    ADD CONSTRAINT core_physical_observation_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_player_diary
    ADD CONSTRAINT core_player_diary_operation_key UNIQUE (operation_id);

-- next
ALTER TABLE ONLY core_player_diary
    ADD CONSTRAINT core_player_diary_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_player_diary_receipt
    ADD CONSTRAINT core_player_diary_receipt_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_player_diary_receipt
    ADD CONSTRAINT core_player_diary_receipt_scope_key UNIQUE (playthrough_id, scope_key);

-- next
ALTER TABLE ONLY core_player_diary
    ADD CONSTRAINT core_player_diary_scope_key UNIQUE (playthrough_id, scope_key);

-- next
ALTER TABLE ONLY core_player_diary_setting
    ADD CONSTRAINT core_player_diary_setting_pkey PRIMARY KEY (playthrough_id);

-- next
ALTER TABLE ONLY core_playthrough_copy_cleanup_preview
    ADD CONSTRAINT core_playthrough_copy_cleanup_preview_pkey PRIMARY KEY (preview_token);

-- next
ALTER TABLE ONLY core_playthrough_copy
    ADD CONSTRAINT core_playthrough_copy_pkey PRIMARY KEY (copy_id);

-- next
ALTER TABLE ONLY core_playthrough_copy_recovery
    ADD CONSTRAINT core_playthrough_copy_recovery_pkey PRIMARY KEY (copy_id);

-- next
ALTER TABLE ONLY core_playthrough
    ADD CONSTRAINT core_playthrough_pkey PRIMARY KEY (playthrough_id);

-- next
ALTER TABLE ONLY core_plugin_actor_fact
    ADD CONSTRAINT core_plugin_actor_fact_pkey PRIMARY KEY (playthrough_id, rid, state_key);

-- next
ALTER TABLE ONLY core_plugin_actor_state
    ADD CONSTRAINT core_plugin_actor_state_pkey PRIMARY KEY (session_id, rid, state_key);

-- next
ALTER TABLE ONLY core_plugin_change
    ADD CONSTRAINT core_plugin_change_pkey PRIMARY KEY (plugin_id, kind, target);

-- next
ALTER TABLE ONLY core_plugin_event_mark
    ADD CONSTRAINT core_plugin_event_mark_pkey PRIMARY KEY (plugin_id, event_id);

-- next
ALTER TABLE ONLY core_plugin_event_tag
    ADD CONSTRAINT core_plugin_event_tag_pkey PRIMARY KEY (plugin_id, event_id, tag);

-- next
ALTER TABLE ONLY core_plugin_events
    ADD CONSTRAINT core_plugin_events_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_plugin_migrations
    ADD CONSTRAINT core_plugin_migrations_pkey PRIMARY KEY (plugin_id, name);

-- next
ALTER TABLE ONLY core_plugin_override
    ADD CONSTRAINT core_plugin_override_pkey PRIMARY KEY (session_id, scope_id, character_id, override_key);

-- next
ALTER TABLE ONLY core_plugin_request
    ADD CONSTRAINT core_plugin_request_pkey PRIMARY KEY (request_id);

-- next
ALTER TABLE ONLY core_plugin_save_store
    ADD CONSTRAINT core_plugin_save_store_pkey PRIMARY KEY (plugin_id, playthrough_id, store_key, gamets);

-- next
ALTER TABLE ONLY core_plugin_store
    ADD CONSTRAINT core_plugin_store_pkey PRIMARY KEY (plugin_id, store_key);

-- next
ALTER TABLE ONLY core_plugins
    ADD CONSTRAINT core_plugins_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_profile_chat_mode
    ADD CONSTRAINT core_profile_chat_mode_pkey PRIMARY KEY (profile_id, mode_key);

-- next
ALTER TABLE ONLY core_profile_settings_preset
    ADD CONSTRAINT core_profile_settings_preset_name_key UNIQUE (name_key);

-- next
ALTER TABLE ONLY core_profile_settings_preset
    ADD CONSTRAINT core_profile_settings_preset_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_profiles
    ADD CONSTRAINT core_profiles_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_prompt_template_override
    ADD CONSTRAINT core_prompt_template_override_pkey PRIMARY KEY (template_id);

-- next
ALTER TABLE ONLY core_reply_rating
    ADD CONSTRAINT core_reply_rating_pkey PRIMARY KEY (log_id);

-- next
ALTER TABLE ONLY core_save_point
    ADD CONSTRAINT core_save_point_pkey PRIMARY KEY (playthrough_id, gamets);

-- next
ALTER TABLE ONLY core_scene_note
    ADD CONSTRAINT core_scene_note_pkey PRIMARY KEY (playthrough_id);

-- next
ALTER TABLE ONLY core_skyrim_stat_snapshot
    ADD CONSTRAINT core_skyrim_stat_snapshot_pkey PRIMARY KEY (playthrough_id);

-- next
ALTER TABLE ONLY core_soulgaze_image
    ADD CONSTRAINT core_soulgaze_image_pkey PRIMARY KEY (image_id);

-- next
ALTER TABLE ONLY core_stt_connector
    ADD CONSTRAINT core_stt_connector_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_timeline_branch
    ADD CONSTRAINT core_timeline_branch_pkey PRIMARY KEY (branch_id);

-- next
ALTER TABLE ONLY core_timeline_branch_row
    ADD CONSTRAINT core_timeline_branch_row_pkey PRIMARY KEY (row_id);

-- next
ALTER TABLE ONLY core_timeline_control
    ADD CONSTRAINT core_timeline_control_pkey PRIMARY KEY (control_id);

-- next
ALTER TABLE ONLY core_tts_connector
    ADD CONSTRAINT core_tts_connector_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_tts_filler
    ADD CONSTRAINT core_tts_filler_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY core_use_soulgaze_claim
    ADD CONSTRAINT core_use_soulgaze_claim_pkey PRIMARY KEY (message_id);

-- next
ALTER TABLE ONLY core_vanilla_quest_decision
    ADD CONSTRAINT core_vanilla_quest_decision_message UNIQUE (playthrough_id, message_id);

-- next
ALTER TABLE ONLY core_vanilla_quest_decision
    ADD CONSTRAINT core_vanilla_quest_decision_pkey PRIMARY KEY (decision_id);

-- next
ALTER TABLE ONLY core_vanilla_quest_rule
    ADD CONSTRAINT core_vanilla_quest_rule_pkey PRIMARY KEY (rule_id);

-- next
ALTER TABLE ONLY core_vision_description
    ADD CONSTRAINT core_vision_description_pkey PRIMARY KEY (subject_kind, subject_id, playthrough_id);

-- next
ALTER TABLE ONLY core_wait_diary_job
    ADD CONSTRAINT core_wait_diary_job_pkey PRIMARY KEY (wait_event_id);

-- next
ALTER TABLE ONLY core_worker_unit
    ADD CONSTRAINT core_worker_unit_pkey PRIMARY KEY (worker, unit_key);

-- next
ALTER TABLE ONLY core_worldspace
    ADD CONSTRAINT core_worldspace_form_idx UNIQUE (plugin, baseid);

-- next
ALTER TABLE ONLY core_worldspace
    ADD CONSTRAINT core_worldspace_pkey PRIMARY KEY (worldspace_id);

-- next
ALTER TABLE ONLY mcp_access_policy
    ADD CONSTRAINT mcp_access_policy_pkey PRIMARY KEY (policy_id);

-- next
ALTER TABLE ONLY core_server
    ADD CONSTRAINT server_pkey PRIMARY KEY (id);

-- next
ALTER TABLE ONLY tmp_sentiment_decision_cache
    ADD CONSTRAINT tmp_sentiment_decision_cache_pkey PRIMARY KEY (cache_key);
