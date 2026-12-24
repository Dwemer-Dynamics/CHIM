-- CHIM release baseline: indexes. Keep immutable after release.

CREATE INDEX bard_playthrough ON core_bard_song USING btree (playthrough_id, id DESC);

-- next
CREATE INDEX bard_repertoire ON core_bard_song USING btree (repertoire, last_requested_at DESC);

-- next
CREATE INDEX core_action_offer_capture_character_latest ON core_action_offer_capture USING btree (character_id, id DESC);

-- next
CREATE INDEX core_action_offer_capture_recent_idx ON core_action_offer_capture USING btree (playthrough_id, session_id, character_id, created_at);

-- next
CREATE INDEX core_action_receipt_recent_idx ON core_action_receipt USING btree (playthrough_id, session_id, character_id, created_at);

-- next
CREATE INDEX core_assistant_audit_at_idx ON core_assistant_audit USING btree (at DESC);

-- next
CREATE INDEX core_assistant_conversation_recent_idx ON core_assistant_conversation USING btree (surface, archived, updated_at DESC);

-- next
CREATE INDEX core_assistant_message_conversation_idx ON core_assistant_message USING btree (conversation_id, id);

-- next
CREATE INDEX core_assistant_turn_conversation_idx ON core_assistant_turn USING btree (conversation_id, created_at);

-- next
CREATE UNIQUE INDEX core_assistant_turn_core_request_idx ON core_assistant_turn USING btree (core_request_id) WHERE (core_request_id IS NOT NULL);

-- next
CREATE UNIQUE INDEX core_assistant_turn_operation_idx ON core_assistant_turn USING btree (operation_id) WHERE (operation_id IS NOT NULL);

-- next
CREATE INDEX core_assistant_turn_recent_idx ON core_assistant_turn USING btree (created_at);

-- next
CREATE INDEX core_bgl_conversation_npc_idx ON core_bgl_conversation USING btree (playthrough_id, character_id, gamets);

-- next
CREATE INDEX core_bgl_conversation_partner_idx ON core_bgl_conversation USING btree (playthrough_id, partner_character_id, gamets);

-- next
CREATE INDEX core_bgl_encounter_playthrough_idx ON core_bgl_encounter USING btree (playthrough_id, gamets, encounter_id);

-- next
CREATE INDEX core_bgl_encounter_receipt_cut_idx ON core_bgl_encounter_receipt USING btree (playthrough_id, gamets);

-- next
CREATE INDEX core_bgl_encounter_transition_cut_idx ON core_bgl_encounter_transition USING btree (playthrough_id, gamets);

-- next
CREATE INDEX core_bgl_history_npc_idx ON core_bgl_history USING btree (playthrough_id, character_id, gamets);

-- next
CREATE INDEX core_bgl_item_price_name ON core_bgl_item_price USING btree (playthrough_id, lower(name));

-- next
CREATE INDEX core_bgl_ledger_npc_idx ON core_bgl_ledger USING btree (playthrough_id, character_id, gamets);

-- next
CREATE INDEX core_bgl_letter_courier_receipt_rewind_idx ON core_bgl_letter_courier_receipt USING btree (playthrough_id, gamets);

-- next
CREATE INDEX core_bgl_letter_people_idx ON core_bgl_letter USING btree (playthrough_id, recipient_character_id, author_character_id);

-- next
CREATE INDEX core_bgl_letter_time_idx ON core_bgl_letter USING btree (playthrough_id, gamets);

-- next
CREATE INDEX core_bgl_position_npc_idx ON core_bgl_position USING btree (playthrough_id, character_id, gamets);

-- next
CREATE INDEX core_bgl_run_npc_idx ON core_bgl_run USING btree (playthrough_id, character_id, gamets);

-- next
CREATE INDEX core_bgl_task_pending_idx ON core_bgl_task USING btree (playthrough_id, state, character_id);

-- next
CREATE UNIQUE INDEX core_book_source_idx ON core_book USING btree (source, source_key);

-- next
CREATE INDEX core_book_title_idx ON core_book USING btree (title);

-- next
CREATE INDEX core_come_closer_issued_actor_idx ON core_come_closer_issued USING btree (playthrough_id, character_id, action, gamets DESC);

-- next
CREATE INDEX core_context_event_chain_idx ON core_context_event USING btree (chain_id);

-- next
CREATE INDEX core_context_event_expiry_idx ON core_context_event USING btree (playthrough_id, expires_gamets) WHERE (expires_gamets IS NOT NULL);

-- next
CREATE INDEX core_context_event_reanimation_idx ON core_context_event USING btree (playthrough_id, gamets) WHERE ((payload ->> 'action'::text) = ANY (ARRAY['reanimate'::text, 'reanimated'::text, 'reanimation_end'::text]));

-- next
CREATE INDEX core_context_event_request_idx ON core_context_event USING btree (request_id);

-- next
CREATE INDEX core_context_event_status_idx ON core_context_event USING btree (playthrough_id, dialogue_status, gamets, gametm);

-- next
CREATE INDEX core_context_event_time_idx ON core_context_event USING btree (playthrough_id, gamets, gametm);

-- next
CREATE INDEX core_context_event_type_idx ON core_context_event USING btree (playthrough_id, event_type, gamets, gametm);

-- next
CREATE INDEX core_context_event_unresolved_idx ON core_context_event USING btree (id) WHERE ((context_metadata -> 'unresolved_references'::text) IS NOT NULL);

-- next
CREATE INDEX core_dialogue_request_chain_idx ON core_dialogue_request USING btree (chain_id, created_at);

-- next
CREATE INDEX core_dialogue_request_conversation_idx ON core_dialogue_request USING btree (conversation_id);

-- next
CREATE UNIQUE INDEX core_dialogue_request_legacy_rechat ON core_dialogue_request USING btree (rechat_open) WHERE (rechat_open AND (conversation_id IS NULL));

-- next
CREATE UNIQUE INDEX core_dialogue_request_open_rechat ON core_dialogue_request USING btree (conversation_id) WHERE rechat_open;

-- next
CREATE INDEX core_director_moment_recent_idx ON core_director_moment USING btree (playthrough_id, created_at);

-- next
CREATE INDEX core_director_scene_note_read_idx ON core_director_scene_note USING btree (playthrough_id, session_id, expires_at);

-- next
CREATE INDEX core_director_scene_plan_load_idx ON core_director_scene_plan USING btree (playthrough_id, session_id, status);

-- next
CREATE INDEX core_edit_audit_playthrough ON core_edit_audit USING btree (playthrough_id, created_at DESC, id DESC);

-- next
CREATE UNIQUE INDEX core_faction_form_uidx ON core_faction USING btree (plugin, local_formid);

-- next
CREATE INDEX core_game_files_formid_prefix_idx ON core_game_files USING btree (formid_prefix);

-- next
CREATE UNIQUE INDEX core_game_milestone_bounty_key ON core_game_milestone USING btree (playthrough_id, lower(subject_plugin), subject_form_id, gamets, gametm) WHERE (kind = 'hold_bounty'::text);

-- next
CREATE UNIQUE INDEX core_game_milestone_hold_key ON core_game_milestone USING btree (playthrough_id, lower(subject_plugin), subject_form_id, stage, gamets, gametm) WHERE (kind = 'hold_owner'::text);

-- next
CREATE UNIQUE INDEX core_game_milestone_jarl_key ON core_game_milestone USING btree (playthrough_id, lower(subject_plugin), subject_form_id, gamets, gametm) WHERE (kind = 'hold_jarl'::text);

-- next
CREATE UNIQUE INDEX core_game_milestone_key ON core_game_milestone USING btree (playthrough_id, kind, lower(subject_plugin), subject_form_id, COALESCE(stage, '-1'::integer)) WHERE (kind = ANY (ARRAY['quest_stage'::text, 'actor_death'::text, 'house_owned'::text]));

-- next
CREATE INDEX core_game_milestone_time_idx ON core_game_milestone USING btree (playthrough_id, gamets);

-- next
CREATE INDEX core_gesture_variant_cue_idx ON core_gesture_variant USING btree (cue_key);

-- next
CREATE UNIQUE INDEX core_gesture_variant_donor_idx ON core_gesture_variant USING btree (donor_identity);

-- next
CREATE UNIQUE INDEX core_gesture_variant_row_idx ON core_gesture_variant USING btree (donor_row);

-- next
CREATE INDEX core_llm_request_log_correlation_idx ON core_llm_request_log USING btree (correlation_id);

-- next
CREATE INDEX core_llm_request_log_created_idx ON core_llm_request_log USING btree (created_at);

-- next
CREATE INDEX core_llm_request_log_replay_idx ON core_llm_request_log USING btree (replay_of_id);

-- next
CREATE UNIQUE INDEX core_location_game_form_idx ON core_location USING btree (plugin, baseid) WHERE ((kind)::text = 'game'::text);

-- next
CREATE INDEX core_location_parent_form_idx ON core_location USING btree (parent_plugin, parent_baseid);

-- next
CREATE INDEX core_location_parent_idx ON core_location USING btree (parent_location_id);

-- next
CREATE INDEX core_media_request_log_correlation_idx ON core_media_request_log USING btree (correlation_id);

-- next
CREATE INDEX core_media_request_log_created_idx ON core_media_request_log USING btree (created_at);

-- next
CREATE INDEX core_memory_characters_idx ON core_memory USING gin (character_ids);

-- next
CREATE INDEX core_memory_emb384_idx ON core_memory USING hnsw (embedding_384 vector_cosine_ops);

-- next
CREATE INDEX core_memory_english_idx ON core_memory USING gin (((setweight(to_tsvector('english'::regconfig, COALESCE(text, ''::text)), 'A'::"char") || setweight(to_tsvector('english'::regconfig, COALESCE(tags, ''::text)), 'B'::"char"))));

-- next
CREATE INDEX core_memory_followup_idx ON core_memory USING btree (reinforces_id) WHERE (reinforces_id IS NOT NULL);

-- next
CREATE INDEX core_memory_forgotten ON core_memory USING btree (playthrough_id, gamets DESC) WHERE (status = 'forgotten'::text);

-- next
CREATE INDEX core_memory_fts_idx ON core_memory USING gin (search_fts);

-- next
CREATE INDEX core_memory_owner_idx ON core_memory USING btree (owner_character_id);

-- next
CREATE INDEX core_memory_recall_audit_created_idx ON core_memory_recall_audit USING btree (created_at);

-- next
CREATE INDEX core_memory_recall_audit_npc_idx ON core_memory_recall_audit USING btree (playthrough_id, character_id, created_at);

-- next
CREATE INDEX core_memory_recall_audit_request_idx ON core_memory_recall_audit USING btree (request_id);

-- next
CREATE UNIQUE INDEX core_memory_source_idx ON core_memory USING btree (playthrough_id, source_type, source_key, episode);

-- next
CREATE INDEX core_memory_time_idx ON core_memory USING btree (playthrough_id, gamets);

-- next
CREATE INDEX core_message_queue_request_idx ON core_message_queue USING btree (request_id, request_created_at);

-- next
CREATE INDEX core_message_queue_scope_idx ON core_message_queue USING btree (request_scope, request_created_at);

-- next
CREATE INDEX core_message_queue_status_idx ON core_message_queue USING btree (status, created_at, id);

-- next
CREATE UNIQUE INDEX core_narrator_authored_create_request ON core_narrator_authored USING btree (playthrough_id, create_request_id) WHERE (create_request_id IS NOT NULL);

-- next
CREATE INDEX core_narrator_authored_plugin_idx ON core_narrator_authored USING btree (plugin_id) WHERE (plugin_id IS NOT NULL);

-- next
CREATE INDEX core_narrator_npc_action_playthrough ON core_narrator_npc_action USING btree (playthrough_id, action, created_at);

-- next
CREATE INDEX core_npc_actor_character_idx ON core_npc_actor USING btree (character_id);

-- next
CREATE UNIQUE INDEX core_npc_bio_template_active_target ON core_npc_biography_template USING btree (target_key) WHERE ((enabled = 1) AND (deleted = 0));

-- next
CREATE INDEX core_npc_bio_template_target_idx ON core_npc_biography_template USING btree (target_key);

-- next
CREATE UNIQUE INDEX core_npc_biography_import_name ON core_npc_biography_import (npc_name) WHERE match_report->>'outcome' = 'imported_by_name';

-- next
CREATE INDEX core_npc_biography_stock_name ON core_npc_biography_stock (npc_name);

-- next
CREATE INDEX core_npc_created_gamets_idx ON core_npc USING btree (created_gamets);

-- next
CREATE INDEX core_npc_diary_last_event_idx ON core_npc_diary USING btree (last_event_id);

-- next
CREATE UNIQUE INDEX core_npc_diary_operation_key ON core_npc_diary USING btree (operation_id);

-- next
CREATE INDEX core_npc_diary_read_idx ON core_npc_diary USING btree (playthrough_id, character_id, gamets DESC, gametm DESC, id DESC);

-- next
CREATE UNIQUE INDEX core_npc_diary_requested_key ON core_npc_diary USING btree (playthrough_id, character_id, source_digest) WHERE (source = 'requested'::text);

-- next
CREATE INDEX core_npc_diary_time_idx ON core_npc_diary USING btree (playthrough_id, gamets, id);

-- next
CREATE INDEX core_npc_diary_wait_event_idx ON core_npc_diary USING btree (wait_event_id);

-- next
CREATE UNIQUE INDEX core_npc_diary_wait_key ON core_npc_diary USING btree (playthrough_id, character_id, wait_id) WHERE (source = ANY (ARRAY['after_wait'::text, 'after_sleep'::text]));

-- next
CREATE UNIQUE INDEX core_npc_diary_wait_running_key ON core_npc_diary USING btree (playthrough_id, character_id) WHERE ((status = 'running'::text) AND (source = ANY (ARRAY['after_wait'::text, 'after_sleep'::text])));

-- next
CREATE INDEX core_npc_dynamic_profile_history_npc_idx ON core_npc_dynamic_profile_history USING btree (playthrough_id, character_id, updated_gamets DESC, copy_id DESC);

-- next
CREATE INDEX core_npc_faction_faction_idx ON core_npc_faction USING btree (faction_id);

-- next
CREATE INDEX core_npc_greeting_actor_idx ON core_npc_greeting USING btree (playthrough_id, character_id, gamets DESC, gametm DESC);

-- next
CREATE UNIQUE INDEX core_npc_greeting_live_anchor ON core_npc_greeting USING btree (playthrough_id, character_id, anchor_key) WHERE (status = ANY (ARRAY['leased'::text, 'played'::text, 'interrupted'::text]));

-- next
CREATE INDEX core_npc_greeting_request_idx ON core_npc_greeting USING btree (request_id);

-- next
CREATE INDEX core_npc_history_saved_idx ON core_npc_history USING btree (saved_gamets);

-- next
CREATE INDEX core_npc_plan_actors ON core_npc_plan USING gin (actors);

-- next
CREATE UNIQUE INDEX core_npc_plan_one_active_plan ON core_npc_plan USING btree (playthrough_id, character_id) WHERE ((status = 'active'::text) AND (kind = 'plan'::text));

-- next
CREATE INDEX core_npc_plan_playthrough ON core_npc_plan USING btree (playthrough_id, created_at);

-- next
CREATE INDEX core_npc_profile_revision_npc_idx ON core_npc_profile_revision USING btree (character_id, revision_id);

-- next
CREATE INDEX core_npc_runtime_history_playthrough_saved_idx ON core_npc_runtime_history USING btree (playthrough_id, saved_gamets);

-- next
CREATE INDEX core_npc_schedule_meet_link_idx ON core_npc_schedule USING btree (playthrough_id, meet_link) WHERE (meet_link IS NOT NULL);

-- next
CREATE UNIQUE INDEX core_npc_schedule_occurrence_day_key ON core_npc_schedule_occurrence USING btree (schedule_id, revision, day) WHERE ((state)::text <> 'cancelled'::text);

-- next
CREATE UNIQUE INDEX core_npc_schedule_occurrence_open_key ON core_npc_schedule_occurrence USING btree (playthrough_id, character_id) WHERE ((state)::text = ANY ((ARRAY['reserved'::character varying, 'deferred'::character varying, 'dispatched'::character varying])::text[]));

-- next
CREATE INDEX core_npc_schedule_occurrence_owner_idx ON core_npc_schedule_occurrence USING btree (playthrough_id, character_id, occurrence_id);

-- next
CREATE INDEX core_npc_schedule_owner_idx ON core_npc_schedule USING btree (playthrough_id, character_id);

-- next
CREATE UNIQUE INDEX core_npc_script_def_name ON core_npc_script_def USING btree (lower(name));

-- next
CREATE INDEX core_npc_script_def_plugin ON core_npc_script_def USING btree (plugin_id) WHERE (plugin_id IS NOT NULL);

-- next
CREATE INDEX core_npc_script_trigger_active ON core_npc_script_trigger USING btree (playthrough_id) WHERE (status = 'active'::text);

-- next
CREATE INDEX core_npc_script_trigger_def ON core_npc_script_trigger USING btree (def_id);

-- next
CREATE UNIQUE INDEX core_npc_script_trigger_plugin ON core_npc_script_trigger USING btree (playthrough_id, plugin_id, plugin_key) WHERE (plugin_id IS NOT NULL);

-- next
CREATE INDEX core_npc_sentiment_recalculation_diary_idx ON core_npc_sentiment_recalculation USING btree (cursor_diary_id);

-- next
CREATE INDEX core_npc_sentiment_recalculation_event_idx ON core_npc_sentiment_recalculation USING btree (cursor_event_id);

-- next
CREATE UNIQUE INDEX core_npc_sentiment_recalculation_pair_idx ON core_npc_sentiment_recalculation USING btree (playthrough_id, source_character_id, target_kind, COALESCE(target_character_id, 0));

-- next
CREATE INDEX core_npc_sentiment_recalculation_source_idx ON core_npc_sentiment_recalculation USING btree (source_character_id);

-- next
CREATE INDEX core_npc_sentiment_snapshot_diary_idx ON core_npc_sentiment_snapshot USING btree (cursor_diary_id);

-- next
CREATE INDEX core_npc_sentiment_snapshot_event_idx ON core_npc_sentiment_snapshot USING btree (cursor_event_id);

-- next
CREATE INDEX core_npc_sentiment_snapshot_pair_idx ON core_npc_sentiment_snapshot USING btree (playthrough_id, source_character_id, target_kind, target_character_id, id DESC);

-- next
CREATE INDEX core_npc_sentiment_snapshot_source_idx ON core_npc_sentiment_snapshot USING btree (source_character_id);

-- next
CREATE INDEX core_npc_task_assigned_idx ON core_npc_task USING btree (playthrough_id, character_id) WHERE (authored_state = 'assigned'::text);

-- next
CREATE INDEX core_npc_task_progress_playthrough_idx ON core_npc_task_progress USING btree (playthrough_id, progress_seq);

-- next
CREATE INDEX core_oghma_audit_request_idx ON core_oghma_audit USING btree (request_id, id DESC);

-- next
CREATE INDEX core_oghma_custom_kind_idx ON core_oghma_custom USING btree (kind);

-- next
CREATE INDEX core_oghma_custom_plugin_idx ON core_oghma_custom USING btree (plugin_id);

-- next
CREATE INDEX core_oghma_gameplay_contact_event_idx ON core_oghma_gameplay_contact USING btree (source_event_id);

-- next
CREATE INDEX core_oghma_rumor_scan_event_idx ON core_oghma_rumor_scan USING btree (event_id);

-- next
CREATE INDEX core_oghma_subject_topic_idx ON core_oghma_subject USING btree (topic);

-- next
CREATE INDEX core_oghma_update_event_idx ON core_oghma_update USING btree (source_event_id) WHERE (source_event_id IS NOT NULL);

-- next
CREATE INDEX core_oghma_update_fact_idx ON core_oghma_update USING btree (playthrough_id, gamets) WHERE ((gameplay_kind = 'fact'::text) AND (status = 'active'::text));

-- next
CREATE UNIQUE INDEX core_oghma_update_knows_key ON core_oghma_update USING btree (playthrough_id, topic, COALESCE(basic_tags, ''::text), COALESCE(advanced_tags, ''::text)) WHERE (gameplay_kind = 'knows'::text);

-- next
CREATE INDEX core_oghma_update_lifetime_idx ON core_oghma_update USING btree (playthrough_id, expires_gamets) WHERE ((expires_gamets IS NOT NULL) AND (status = 'active'::text));

-- next
CREATE UNIQUE INDEX core_oghma_update_renew_key ON core_oghma_update USING btree (parent_update_id, ((gamets / 10000000))) WHERE (gameplay_kind = 'renew'::text);

-- next
CREATE INDEX core_oghma_update_renew_lookup_idx ON core_oghma_update USING btree (playthrough_id, ((provenance ->> 'renew_key'::text))) WHERE ((gameplay_kind = 'fact'::text) AND jsonb_exists(provenance, 'renew_key'::text));

-- next
CREATE UNIQUE INDEX core_oghma_update_rule_key ON core_oghma_update USING btree (milestone_id, rule_id, append_index) WHERE (milestone_id IS NOT NULL);

-- next
CREATE UNIQUE INDEX core_oghma_update_spread_key ON core_oghma_update USING btree (parent_update_id, ((provenance ->> 'step'::text))) WHERE (gameplay_kind = 'spread'::text);

-- next
CREATE INDEX core_oghma_update_time_idx ON core_oghma_update USING btree (playthrough_id, gamets);

-- next
CREATE INDEX core_oghma_update_topic_idx ON core_oghma_update USING btree (playthrough_id, topic) WHERE (status = 'active'::text);

-- next
CREATE INDEX core_oghma_update_unjudged_idx ON core_oghma_update USING btree (playthrough_id, update_id) WHERE ((gameplay_kind = 'fact'::text) AND (status = ANY (ARRAY['pending'::text, 'active'::text])) AND jsonb_exists(provenance, 'severity'::text) AND (NOT jsonb_exists(provenance, 'judge'::text)));

-- next
CREATE INDEX core_physical_observation_character_idx ON core_physical_observation USING btree (character_id, gamets);

-- next
CREATE UNIQUE INDEX core_physical_observation_context_event_idx ON core_physical_observation USING btree (context_event_id);

-- next
CREATE INDEX core_player_diary_last_event_idx ON core_player_diary USING btree (last_event_id);

-- next
CREATE INDEX core_player_diary_read_idx ON core_player_diary USING btree (playthrough_id, status, gamets DESC, gametm DESC, id DESC);

-- next
CREATE INDEX core_player_diary_receipt_entry_idx ON core_player_diary_receipt USING btree (entry_id);

-- next
CREATE INDEX core_player_diary_receipt_trigger_event_idx ON core_player_diary_receipt USING btree (trigger_event_id);

-- next
CREATE INDEX core_player_diary_trigger_event_idx ON core_player_diary USING btree (trigger_event_id);

-- next
CREATE UNIQUE INDEX core_playthrough_active_idx ON core_playthrough USING btree (active) WHERE active;

-- next
CREATE INDEX core_playthrough_copy_playthrough_idx ON core_playthrough_copy USING btree (playthrough_id);

-- next
CREATE INDEX core_playthrough_copy_recovery_deleted_idx ON core_playthrough_copy_recovery USING btree (deleted_at, copy_id);

-- next
CREATE INDEX core_plugin_actor_state_playthrough ON core_plugin_actor_state USING btree (playthrough_id);

-- next
CREATE INDEX core_plugin_event_mark_event ON core_plugin_event_mark USING btree (event_id);

-- next
CREATE INDEX core_plugin_event_tag_event ON core_plugin_event_tag USING btree (event_id);

-- next
CREATE INDEX core_plugin_events_due_idx ON core_plugin_events USING btree (available_at);

-- next
CREATE INDEX core_plugin_override_playthrough ON core_plugin_override USING btree (playthrough_id);

-- next
CREATE INDEX core_plugin_request_cooldown ON core_plugin_request USING btree (plugin_id, action, character_id, created_at) WHERE (kind = 'action'::text);

-- next
CREATE INDEX core_plugin_request_due ON core_plugin_request USING btree (due_at) WHERE (status = 'scheduled'::text);

-- next
CREATE INDEX core_plugin_request_playthrough ON core_plugin_request USING btree (playthrough_id);

-- next
CREATE INDEX core_plugin_request_rate ON core_plugin_request USING btree (plugin_id, kind, created_at);

-- next
CREATE INDEX core_plugin_save_store_rewind ON core_plugin_save_store USING btree (playthrough_id, gamets);

-- next
CREATE INDEX core_profile_chat_mode_connector ON core_profile_chat_mode USING btree (connector_id);

-- next
CREATE UNIQUE INDEX core_profiles_settings_role_uidx ON core_profiles USING btree (settings_role) WHERE (settings_role IS NOT NULL);

-- next
CREATE INDEX core_soulgaze_image_created_idx ON core_soulgaze_image USING btree (created_at);

-- next
CREATE INDEX core_timeline_branch_edit ON core_timeline_branch USING btree (playthrough_id, created_at DESC) WHERE (cause = 'edit'::text);

-- next
CREATE INDEX core_timeline_branch_playthrough ON core_timeline_branch USING btree (playthrough_id, created_at DESC);

-- next
CREATE INDEX core_timeline_branch_row_branch ON core_timeline_branch_row USING btree (branch_id, table_name);

-- next
CREATE UNIQUE INDEX core_tts_filler_line ON core_tts_filler USING btree (lower(line));

-- next
CREATE INDEX core_vanilla_quest_decision_ran ON core_vanilla_quest_decision USING btree (playthrough_id, ran_at) WHERE (ran_at IS NOT NULL);

-- next
CREATE UNIQUE INDEX core_vanilla_quest_rule_key ON core_vanilla_quest_rule USING btree (rule_kind, lower(COALESCE(quest_plugin, ''::text)), lower(COALESCE(quest_editor_id, ''::text)), COALESCE(quest_type, ''::text), lower(COALESCE(target_plugin, ''::text)), lower(COALESCE(target_editor_id, ''::text)));

-- next
CREATE INDEX core_vision_description_attempt_idx ON core_vision_description USING btree (attempted_at);

-- next
CREATE INDEX core_wait_diary_job_open_idx ON core_wait_diary_job USING btree (playthrough_id, wait_event_id) WHERE (finished_at IS NULL);

-- next
CREATE INDEX narrator_diary_book ON core_narrator_diary USING btree (playthrough_id, narrator_id, id DESC);
