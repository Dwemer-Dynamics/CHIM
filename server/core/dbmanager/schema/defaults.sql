-- CHIM release baseline: defaults. Keep immutable after release.

INSERT INTO core_api_badge (id, label, api_key, shared_key_id, shared_provider, revision) VALUES (1, 'openrouter', '', NULL, NULL, 0);

-- next
INSERT INTO core_itt_connector (id, driver, label, metadata, api_badge_id, url) VALUES (1, 'openrouter', 'Gemini 3.5 Flash Lite', '{"model": "google/gemini-3.5-flash-lite"}', NULL, 'https://openrouter.ai/api/v1/chat/completions');

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (12, 'typesafe/jev-1.13', '{"extra_parameters": [], "disable_streaming": false, "remove_action_prompt": false, "extra_parameters_enabled": false}', 'https://openrouter.ai/api/alpha/decisions', 'typesafe/jev-1.13', 'typesafe', 'openrouterjson', 0, 500, 0, 0, 1, 0, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (1, 'openrouter openai/gpt-oss-20b', '{}', 'https://openrouter.ai/api/v1/chat/completions', 'openai/gpt-oss-20b', NULL, 'openrouterjson', 0, 250, 0, 0, 1, 0, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (2, 'mistralai/mistral-small-3.2-24b-instruct', '{}', 'https://openrouter.ai/api/v1/chat/completions', 'mistralai/mistral-small-3.2-24b-instruct', 'deepinfra/fp8', 'openrouterjson', 0, 2048, 0, 0, 1, 0, 0.8, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (3, 'google/gemini-3-flash-preview', '{"block_none": false, "extra_parameters": [], "remove_action_prompt": true}', 'https://openrouter.ai/api/v1/chat/completions', 'google/gemini-3-flash-preview', 'google', 'openrouterjson', 0, 250, 1, 0, 1, 1, 1, NULL, NULL, 1, 1, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (4, 'google/gemini-3.1-flash-lite', '{"extra_parameters": [], "disable_streaming": false, "remove_action_prompt": false, "extra_parameters_enabled": true}', 'https://openrouter.ai/api/v1/chat/completions', 'google/gemini-3.1-flash-lite', 'google', 'openrouterjson', 0, NULL, 1, 0, 1, 1, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (6, 'minimax/minimax-m3', '{"extra_parameters": [], "disable_streaming": false, "remove_action_prompt": false, "extra_parameters_enabled": true}', 'https://openrouter.ai/api/v1/chat/completions', 'minimax/minimax-m3', 'minimax', 'openrouterjson', 0, 250, 1, 0, 1, 1, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (8, 'deepseek/deepseek-v4-flash', '{"extra_parameters": [], "disable_streaming": false, "remove_action_prompt": false, "extra_parameters_enabled": true}', 'https://openrouter.ai/api/v1/chat/completions', 'deepseek/deepseek-v4-flash', 'deepinfra/fp8', 'openrouterjson', 1, 500, 0, 0, 1, 0, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (9, 'google/gemma-4-26b-a4b-it', '{"extra_parameters": [], "disable_streaming": false, "remove_action_prompt": false, "extra_parameters_enabled": true}', 'https://openrouter.ai/api/v1/chat/completions', 'google/gemma-4-26b-a4b-it', 'google', 'openrouterjson', 1, 250, 1, 0, 1, 1, 1, NULL, NULL, NULL, 0.95, 64, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (10, 'deepseek/deepseek-v3.1-terminus', '{"extra_parameters": [], "disable_streaming": false, "remove_action_prompt": false, "extra_parameters_enabled": true}', 'https://openrouter.ai/api/v1/chat/completions', 'deepseek/deepseek-v3.1-terminus', 'deepseek', 'openrouterjson', 1, 1024, 0, 0, 1, 0, 0.8, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (11, 'google/gemma-4-26b-a4b-it', '{"extra_parameters": [], "disable_streaming": false, "remove_action_prompt": false, "extra_parameters_enabled": false}', 'https://openrouter.ai/api/v1/chat/completions', 'google/gemma-4-26b-a4b-it', 'google', 'openrouterjson', 0, 500, 1, 0, 1, 1, 0.7, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (13, 'google/gemma-4-31b-it', '{"block_none": false, "extra_parameters": [], "disable_streaming": false, "remove_action_prompt": false, "extra_parameters_enabled": true}', 'https://openrouter.ai/api/v1/chat/completions', 'google/gemma-4-31b-it', 'google', 'openrouterjson', 1, 1024, 1, 0, 1, 0, 1, NULL, NULL, 1, NULL, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (14, 'deepseek/deepseek-v4-pro', '{"extra_parameters": [], "disable_streaming": false, "remove_action_prompt": false, "extra_parameters_enabled": true}', 'https://openrouter.ai/api/v1/chat/completions', 'deepseek/deepseek-v4-pro', 'deepinfra/fp8', 'openrouterjson', 1, 500, 0, 0, 1, 0, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (15, 'Background Life · google/gemma-4-26b-a4b-it', '{"extra_parameters": [], "disable_streaming": false, "remove_action_prompt": false, "extra_parameters_enabled": false}', 'https://openrouter.ai/api/v1/chat/completions', 'google/gemma-4-26b-a4b-it', 'google', 'openrouterjson', 0, 2048, 1, 0, 1, 0, 0.8, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (5, 'google/gemini-3.5-flash-lite', '{"extra_parameters": [], "disable_streaming": false, "remove_action_prompt": false, "extra_parameters_enabled": true}', 'https://openrouter.ai/api/v1/chat/completions', 'google/gemini-3.5-flash-lite', 'google', 'openrouterjson', 0, 250, 1, 0, 1, 1, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (7, 'z-ai/glm-5.2', '{"extra_parameters": [], "disable_streaming": false, "remove_action_prompt": false, "extra_parameters_enabled": true}', 'https://openrouter.ai/api/v1/chat/completions', 'z-ai/glm-5.2', 'z-ai', 'openrouterjson', 0, 500, 1, 0, 1, 1, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (16, 'deepseek/deepseek-v4.1-flash', '{"extra_parameters": [], "disable_streaming": false, "remove_action_prompt": false, "extra_parameters_enabled": true}', 'https://openrouter.ai/api/v1/chat/completions', 'deepseek/deepseek-v4.1-flash', 'deepinfra/fp8', 'openrouterjson', 1, 500, 0, 0, 1, 0, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_llm_connector (id, label, metadata, url, model, provider, driver, reasoning_model, max_tokens, enforce_json, prefill_json, api_badge_id, json_schema, temperature, presence_penalty, frequency_penalty, repetition_penalty, top_p, top_k, min_p, top_a, service, turbo) VALUES (17, 'xiaomi/mimo-v2.6-pro', '{"extra_parameters": [], "disable_streaming": false, "remove_action_prompt": false, "extra_parameters_enabled": true}', 'https://openrouter.ai/api/v1/chat/completions', 'xiaomi/mimo-v2.6-pro', 'xiaomi/fp8', 'openrouterjson', 1, 1024, 0, 0, 1, 0, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'openrouter', 0);

-- next
INSERT INTO core_tts_connector (id, driver, label, metadata, api_badge_id, url, voice_field) VALUES (1, 'xtts-fastapi', 'ddistro xtts', '{"language": "en", "voicelogic": "voicetype", "fallback_male": "malenord", "use_omnivoice": false, "fallback_female": "femalenord", "PARALINGUISTIC_TAGS_LIST": "[clear throat],[sigh],[shush],[cough],[groan],[sniff],[gasp],[chuckle],[laugh]", "PARALINGUISTIC_TAGS_PROMPT": "", "PARALINGUISTIC_TAGS_ENABLED": false}', NULL, 'http://127.0.0.1:8020', 'voiceid');

-- next
INSERT INTO core_tts_connector (id, driver, label, metadata, api_badge_id, url, voice_field) VALUES (3, 'pockettts', 'PocketTTS', '{"model": {"type": "string", "description": "audio.cpp model id. Default: pocket-tts."}, "language": "en", "api_format": {"type": "select", "values": ["audio_cpp", "legacy"], "description": "PocketTTS API format. Use audio_cpp for the DwemerDistro C++ runtime or legacy for the older Python bridge."}, "voicelogic": "voicetype", "fallback_male": "malenord", "fallback_female": "femalenord"}', NULL, 'http://127.0.0.1:8020', 'voiceid');

-- next
INSERT INTO core_tts_connector (id, driver, label, metadata, api_badge_id, url, voice_field) VALUES (5, 'omnivoice', 'OmniVoice Default', '{"language": "en", "voicelogic": "voicetype", "fallback_male": "malenord", "fallback_female": "femalenord"}', NULL, 'http://127.0.0.1:8021', 'voiceid');

-- next
INSERT INTO core_tts_connector (id, driver, label, metadata, api_badge_id, url, voice_field) VALUES (6, 'deepgram', 'Deepgram', '{"bitrate": 32000, "fallback_male": "aura-2-draco-en", "fallback_female": "femalenord"}', NULL, NULL, 'model');

-- next
INSERT INTO core_tts_connector (id, driver, label, metadata, api_badge_id, url, voice_field) VALUES (4, 'pockettts', 'audio.cpp', '{"model": "pocket-tts", "language": "en", "api_format": "audio_cpp", "voicelogic": "voicetype", "fallback_male": "malenord", "use_omnivoice": false, "fallback_female": "femalenord"}', NULL, 'http://127.0.0.1:8086', 'voiceid');

-- next
INSERT INTO core_profiles (id, label, tts_connector_id, itt_connector_id, llm_primary_id, llm_secondary_id, llm_tertiary_id, llm_quaternary_id, llm_formatter_id, llm_fallback_id, metadata, diary_connector_id, slot, prompt, settings_role) VALUES (1, 'Global', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'npc_defaults');

-- next
INSERT INTO core_chat_mode (id, mode_key, name, connector_id, "position", icon, color, in_rotation, is_standard) VALUES (1, 'standard', 'Standard', 8, 0, 'chat', '', true, true);

-- next
INSERT INTO core_chat_mode (id, mode_key, name, connector_id, "position", icon, color, in_rotation, is_standard) VALUES (2, 'powerful', 'Powerful', 7, 1, 'shield', '', true, false);

-- next
INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('llm.director_connector_id', '8', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('llm.background.small_connector_id', '4', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('llm.background.large_connector_id', '14', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('llm.decisions_connector_id', '12', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('tts.npc_connector_id', '4', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('vision.connector_id', '1', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('internal.quickstart.pending', 'true', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('player.tts', 'false', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('stt.connector_id', '1', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('llm.dialogue_fallback_connector_id', '4', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('music.connector_id', '2', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_game_files (canonical_name, reported_name, is_light, compile_index, small_file_compile_index, partial_index, formid_prefix, updated_at) VALUES ('skyrim.esm', 'Skyrim.esm', false, 0, 0, 0, '00', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_game_files (canonical_name, reported_name, is_light, compile_index, small_file_compile_index, partial_index, formid_prefix, updated_at) VALUES ('update.esm', 'Update.esm', false, 1, 0, 1, '01', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_game_files (canonical_name, reported_name, is_light, compile_index, small_file_compile_index, partial_index, formid_prefix, updated_at) VALUES ('dawnguard.esm', 'Dawnguard.esm', false, 2, 0, 2, '02', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_game_files (canonical_name, reported_name, is_light, compile_index, small_file_compile_index, partial_index, formid_prefix, updated_at) VALUES ('hearthfires.esm', 'HearthFires.esm', false, 3, 0, 3, '03', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_game_files (canonical_name, reported_name, is_light, compile_index, small_file_compile_index, partial_index, formid_prefix, updated_at) VALUES ('dragonborn.esm', 'Dragonborn.esm', false, 4, 0, 4, '04', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (1, 'arms_crossed', 'ArmsCrossed', 1, 'IdleExamine', 'editor_id', 'IdleExamine', 'Skyrim.esm', '00075C3D', 2, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (2, 'point_hand', 'PointClose', 2, 'IdlePointClose', 'editor_id', 'IdlePointClose', 'Skyrim.esm', '000FFA0C', 0, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (3, 'hands_behind_back', 'HandsBehindBack', 3, 'IdleHandsBehindBack', 'editor_id', 'IdleHandsBehindBack', 'Skyrim.esm', '000B240A', 0, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (4, 'applause_sarcastic', 'ApplauseSarcastic', 4, 'IdleApplaudSarcastic', 'editor_id', 'IdleApplaudSarcastic', 'Skyrim.esm', '000E9312', 2, 'pending', 'Donor marks continuous. Verify loop exit and record conditions.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (5, 'wave_hand', 'WaveHand', 5, 'IdleWave', 'editor_id', 'IdleWave', 'Skyrim.esm', '0003EA32', 0, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (6, 'nervous', 'Nervous', 6, 'IdleNervous', 'editor_id', 'IdleNervous', 'Skyrim.esm', '0010ACB1', 0, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (7, 'hands_up', 'ArmsRaised', 7, 'IdleSurrender', 'editor_id', 'IdleSurrender', 'Skyrim.esm', '00105D47', 0, 'pending', 'Potential held pose. Verify natural return while speaking and after interruption.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (12, 'cheer', 'Cheer', 12, 'SpectatorCheer', 'editor_id', 'SpectatorCheer', 'Skyrim.esm', '00066374', 1, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (13, 'come_this_way', 'ComeThisWay', 13, 'IdleComeThisWay', 'editor_id', 'IdleComeThisWay', 'Skyrim.esm', '000F6CCF', 0, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (14, 'sarcastic_move', 'SarcasticMove', 14, 'IdleDialogueExpressiveStart', 'event_only', 'TalkingExpressive', 'Skyrim.esm', '0002A060', 1, 'pending', 'Event match only. Verify dialogue conditions and return to normal.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (15, 'applause', 'Applause1', 15, 'IdleApplaud2', 'editor_id', 'IdleApplaud2', 'Skyrim.esm', '000D8730', 2, 'pending', 'Verify individual record conditions, playback and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (16, 'applause', 'Applause2', 16, 'IdleApplaud3', 'editor_id', 'IdleApplaud3', 'Skyrim.esm', '000D8731', 2, 'pending', 'Verify individual record conditions, playback and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (17, 'applause', 'Applause3', 17, 'IdleApplaud4', 'editor_id', 'IdleApplaud4', 'Skyrim.esm', '000D8732', 2, 'pending', 'Verify individual record conditions, playback and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (18, 'applause', 'Applause4', 18, 'IdleApplaud5', 'editor_id', 'IdleApplaud5', 'Skyrim.esm', '000D8733', 2, 'pending', 'Verify individual record conditions, playback and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (19, 'drink_potion', 'DrinkPotion', 19, 'IdleDrinkPotion', 'editor_id', 'IdleDrinkPotion', 'Skyrim.esm', '000D33B0', 0, 'pending', 'Donor cautions against concurrent speech. Verify prop and speech interaction.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (20, 'point_far', 'PointFar', 20, 'IdlePointFar_01', 'editor_id', 'IdlePointFar_01', 'Skyrim.esm', '000B8F1E', 0, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (21, 'point_far', 'PointFar2', 21, 'IdlePointFar_02', 'editor_id', 'IdlePointFar_02', 'Skyrim.esm', '000B8F1F', 0, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (22, 'give_something', 'GiveSomething', 22, 'IdleGive', 'editor_id', 'IdleGive', 'Skyrim.esm', '000B5E20', 0, 'pending', 'Verify prop or activity requirements and whether it can run alone during speech.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (23, 'take_something', 'TakeSomething', 23, 'IdleTake', 'editor_id', 'IdleTake', 'Skyrim.esm', '000B5E1F', 0, 'pending', 'Verify prop or activity requirements and whether it can run alone during speech.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (24, 'salute', 'Salute', 24, 'IdleSalute', 'editor_id', 'IdleSalute', 'Skyrim.esm', '000B240C', 0, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (25, 'clean_sweat', 'CleanSweat', 25, 'IdleWipeBrow', 'editor_id', 'IdleWipeBrow', 'Skyrim.esm', '000977EC', 0, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (26, 'note_read', 'NoteRead', 26, 'IdleNoteRead', 'editor_id', 'IdleNoteRead', 'Skyrim.esm', '00089975', 2, 'pending', 'Verify prop or activity requirements and whether it can run alone during speech.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (27, 'look_far', 'LookFar', 27, 'IdleLookFar', 'editor_id', 'IdleLookFar', 'Skyrim.esm', '00075C62', 2, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (28, 'laugh', 'Laugh', 28, 'IdleLaugh', 'editor_id', 'IdleLaugh', 'Skyrim.esm', '00075C5F', 0, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (29, 'clean_sword', 'CleanSword', 29, 'IdleCleanSword', 'editor_id', 'IdleCleanSword', 'Skyrim.esm', '0003EA33', 3, 'pending', 'Verify prop or activity requirements and whether it can run alone during speech.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (30, 'warm_arms', 'WarmArms', 30, 'IdleWarmArms', 'editor_id', 'IdleWarmArms', 'Skyrim.esm', '00019793', 2, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (31, 'positive_response', 'Positive', 31, 'LooseDialogueResponsePositive', 'editor_id', 'LooseDialogueResponsePositive', 'Skyrim.esm', '00058B45', 0, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (32, 'negative_response', 'Negative', 32, 'LooseDialogueResponseNegative', 'editor_id', 'LooseDialogueResponseNegative', 'Skyrim.esm', '00058B46', 0, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (33, 'happy_talk', 'HappyDialogue', 33, 'IdleDialogueHappyStart', 'event_only', 'TalkingHappy', 'Skyrim.esm', '00058E96', 3, 'pending', 'Event match only. Verify dialogue conditions and return to normal.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (34, 'angry_talk', 'AngryDialogue', 34, 'IdleDialogueAngryStart', 'event_only', 'TalkingAngry', 'Skyrim.esm', '0005654C', 3, 'pending', 'Event match only. Verify dialogue conditions and return to normal.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (35, 'agitated', 'Agitated', 35, 'IdleCiceroAgitated', 'editor_id', 'IdleCiceroAgitated', 'Skyrim.esm', '00103655', 0, 'pending', 'Verify winning record, speech overlap and natural exit.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (8, 'nervous_talk', 'NervousDialogue', 8, 'IdleDialogueMovingTalkA', 'editor_id', 'IdleDialogueMovingTalkA', 'Dawnguard.esm', '00018EFB', 0, 'pending', 'Dawnguard.esm stock IDLE, zero conditions. Gameplay unverified.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (9, 'nervous_talk', 'NervousDialogue1', 9, 'IdleDialogueMovingTalkB', 'editor_id', 'IdleDialogueMovingTalkB', 'Dawnguard.esm', '00018EFC', 0, 'pending', 'Dawnguard.esm stock IDLE, zero conditions. Gameplay unverified.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (10, 'nervous_talk', 'NervousDialogue2', 10, 'IdleDialogueMovingTalkC', 'editor_id', 'IdleDialogueMovingTalkC', 'Dawnguard.esm', '00018EFD', 0, 'pending', 'Dawnguard.esm stock IDLE, zero conditions. Gameplay unverified.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (11, 'nervous_talk', 'NervousDialogue3', 11, 'IdleDialogueMovingTalkD', 'editor_id', 'IdleDialogueMovingTalkD', 'Dawnguard.esm', '00018EFE', 0, 'pending', 'Dawnguard.esm stock IDLE, zero conditions. Gameplay unverified.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_gesture_variant (id, cue_key, donor_identity, donor_row, donor_event, record_match, record_editor_id, plugin, local_form_id, record_conditions, qualification_status, qualification_note, enabled, created_at, updated_at, is_custom) VALUES (36, 'hand_on_chin', 'HandOnChinGesture', 36, 'IdleDialogueHandOnChinGesture', 'editor_id', 'IdleDialogueHandOnChinGesture', 'Dawnguard.esm', '0000D287', 0, 'pending', 'Dawnguard.esm stock IDLE, zero conditions. Gameplay unverified.', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, false);

-- next
INSERT INTO core_music_connector (id, label, driver, model, url, duration, style, conversion) VALUES (1, 'ElevenLabs Music', 'eleven', 'music_v2_5', NULL, 30, 'Solo medieval tavern bard singing clearly, acoustic lute, gentle hand drum, folk ballad, no modern instruments', 'off');

-- next
INSERT INTO core_music_connector (id, label, driver, model, url, duration, style, conversion) VALUES (2, 'Suno', 'suno', 'V6', NULL, 30, 'Solo medieval tavern bard singing clearly, acoustic lute, gentle hand drum, folk ballad, no modern instruments', 'off');

-- next
INSERT INTO core_music_connector (id, label, driver, model, url, duration, style, conversion) VALUES (3, 'MiniMax Music', 'minimax', 'v2.6', NULL, NULL, 'Solo medieval tavern bard singing clearly, acoustic lute, gentle hand drum, folk ballad, no modern instruments', 'off');

-- next
INSERT INTO core_music_connector (id, label, driver, model, url, duration, style, conversion) VALUES (4, 'ACE-Step', 'ace', 'server-default', 'http://127.0.0.1:8026', 30, 'Solo medieval tavern bard singing clearly, acoustic lute, gentle hand drum, folk ballad, no modern instruments', 'off');

-- next
INSERT INTO core_oghma_catalog_state (id, catalog_version, articles_sha256, manifest_sha256, row_count, imported_at, supplements) VALUES (1, NULL, NULL, NULL, NULL, NULL, '{}');

-- next
INSERT INTO core_stt_connector (id, driver, label, metadata, api_badge_id, url) VALUES (1, 'openai', 'Parakeet', '{"model": "parakeet-tdt-0.6b-v3"}', NULL, 'http://127.0.0.1:8022/v1/audio/transcriptions');

-- next
INSERT INTO core_timeline_control (control_id, control_revision, updated_at) VALUES (1, 0, CURRENT_TIMESTAMP);

-- next
INSERT INTO core_tts_filler (id, line, shipped, enabled, revision) OVERRIDING SYSTEM VALUE VALUES (1, 'Hmm...', true, true, 1);

-- next
INSERT INTO core_tts_filler (id, line, shipped, enabled, revision) OVERRIDING SYSTEM VALUE VALUES (2, 'Uh...', true, true, 1);

-- next
INSERT INTO core_tts_filler (id, line, shipped, enabled, revision) OVERRIDING SYSTEM VALUE VALUES (3, 'Well...', true, true, 1);

-- next
INSERT INTO core_tts_filler (id, line, shipped, enabled, revision) OVERRIDING SYSTEM VALUE VALUES (4, 'Let me think...', true, true, 1);

-- next
INSERT INTO core_tts_filler (id, line, shipped, enabled, revision) OVERRIDING SYSTEM VALUE VALUES (5, 'One moment...', true, true, 1);

-- next
INSERT INTO core_tts_filler (id, line, shipped, enabled, revision) OVERRIDING SYSTEM VALUE VALUES (6, 'Let''s see...', true, true, 1);

-- next
INSERT INTO core_tts_filler (id, line, shipped, enabled, revision) OVERRIDING SYSTEM VALUE VALUES (7, 'Ah...', true, true, 1);

-- next
INSERT INTO core_tts_filler (id, line, shipped, enabled, revision) OVERRIDING SYSTEM VALUE VALUES (8, 'Er...', true, true, 1);

-- next
INSERT INTO core_tts_filler (id, line, shipped, enabled, revision) OVERRIDING SYSTEM VALUE VALUES (9, 'Now then...', true, true, 1);

-- next
INSERT INTO core_tts_filler (id, line, shipped, enabled, revision) OVERRIDING SYSTEM VALUE VALUES (10, 'Give me a moment...', true, true, 1);

-- next
INSERT INTO core_tts_filler (id, line, shipped, enabled, revision) OVERRIDING SYSTEM VALUE VALUES (11, 'How shall I put this...', true, true, 1);

-- next
INSERT INTO core_tts_filler (id, line, shipped, enabled, revision) OVERRIDING SYSTEM VALUE VALUES (12, 'Let me see...', true, true, 1);

-- next
INSERT INTO core_vanilla_quest_rule (rule_id, rule_kind, quest_plugin, quest_editor_id, quest_type, target_plugin, target_editor_id, note, created_at) VALUES (1, 'block_quest_type', NULL, NULL, 'main', NULL, NULL, 'Story line gates stay on the game''s own dialogue menu.', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_vanilla_quest_rule (rule_id, rule_kind, quest_plugin, quest_editor_id, quest_type, target_plugin, target_editor_id, note, created_at) VALUES (2, 'block_quest_type', NULL, NULL, 'civil_war', NULL, NULL, 'Story line gates stay on the game''s own dialogue menu.', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_vanilla_quest_rule (rule_id, rule_kind, quest_plugin, quest_editor_id, quest_type, target_plugin, target_editor_id, note, created_at) VALUES (3, 'block_quest_type', NULL, NULL, 'dawnguard', NULL, NULL, 'Story line gates stay on the game''s own dialogue menu.', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_vanilla_quest_rule (rule_id, rule_kind, quest_plugin, quest_editor_id, quest_type, target_plugin, target_editor_id, note, created_at) VALUES (4, 'block_quest_type', NULL, NULL, 'dragonborn', NULL, NULL, 'Story line gates stay on the game''s own dialogue menu.', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_vanilla_quest_rule (rule_id, rule_kind, quest_plugin, quest_editor_id, quest_type, target_plugin, target_editor_id, note, created_at) VALUES (5, 'allow_cross_quest', 'Skyrim Extended Cut - Saints and Seducers.esp', 'EC_SS_AsylumDialogueQuest', NULL, 'ccBGSSSE025-AdvDSGS.esm', 'EC_SS_ElytraPetAcquisition_Dementia', 'Pet purchases set the Elytra pet quest stages.', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_vanilla_quest_rule (rule_id, rule_kind, quest_plugin, quest_editor_id, quest_type, target_plugin, target_editor_id, note, created_at) VALUES (6, 'allow_cross_quest', 'Skyrim Extended Cut - Saints and Seducers.esp', 'EC_SS_AsylumDialogueQuest', NULL, 'ccBGSSSE025-AdvDSGS.esm', 'EC_SS_ElytraPetAdoption_Dementia', 'Pet purchases set the Elytra pet quest stages.', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_vanilla_quest_rule (rule_id, rule_kind, quest_plugin, quest_editor_id, quest_type, target_plugin, target_editor_id, note, created_at) VALUES (7, 'allow_cross_quest', 'Skyrim Extended Cut - Saints and Seducers.esp', 'EC_SS_AsylumDialogueQuest', NULL, 'ccBGSSSE025-AdvDSGS.esm', 'EC_SS_ElytraPetAcquisition_Mania', 'Pet purchases set the Elytra pet quest stages.', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_vanilla_quest_rule (rule_id, rule_kind, quest_plugin, quest_editor_id, quest_type, target_plugin, target_editor_id, note, created_at) VALUES (8, 'allow_cross_quest', 'Skyrim Extended Cut - Saints and Seducers.esp', 'EC_SS_AsylumDialogueQuest', NULL, 'ccBGSSSE025-AdvDSGS.esm', 'EC_SS_ElytraPetAdoption_Mania', 'Pet purchases set the Elytra pet quest stages.', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_vanilla_quest_rule (rule_id, rule_kind, quest_plugin, quest_editor_id, quest_type, target_plugin, target_editor_id, note, created_at) VALUES (9, 'allow_quest_type', NULL, NULL, 'side', NULL, NULL, 'Town, favor and side quests may run their own lines.', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_vanilla_quest_rule (rule_id, rule_kind, quest_plugin, quest_editor_id, quest_type, target_plugin, target_editor_id, note, created_at) VALUES (10, 'allow_quest_type', NULL, NULL, 'misc', NULL, NULL, 'Town, favor and side quests may run their own lines.', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_vanilla_quest_rule (rule_id, rule_kind, quest_plugin, quest_editor_id, quest_type, target_plugin, target_editor_id, note, created_at) VALUES (11, 'allow_quest', 'Skyrim.esm', 'T03', NULL, NULL, NULL, 'The Blessings of Nature uses T03Intro for its Whiterun rumour.', CURRENT_TIMESTAMP);

-- next
INSERT INTO core_vanilla_quest_rule (rule_id, rule_kind, quest_plugin, quest_editor_id, quest_type, target_plugin, target_editor_id, note, created_at) VALUES (12, 'allow_cross_quest', 'Skyrim.esm', 'T03', NULL, 'Skyrim.esm', 'T03Intro', 'The Blessings of Nature uses T03Intro for its Whiterun rumour.', CURRENT_TIMESTAMP);

-- next
INSERT INTO mcp_access_policy (policy_id, access_mode) VALUES (1, 'off');

-- next
SELECT pg_catalog.setval('core_api_badge_id_seq', 1, true);

-- next
SELECT pg_catalog.setval('core_chat_mode_id_seq', 2, true);

-- next
SELECT pg_catalog.setval('core_gesture_variant_id_seq', 36, true);

-- next
SELECT pg_catalog.setval('core_itt_connector_id_seq', 1, true);

-- next
SELECT pg_catalog.setval('core_llm_connector_id_seq', 17, true);

-- next
SELECT pg_catalog.setval('core_music_connector_id_seq', 4, true);

-- next
SELECT pg_catalog.setval('core_profiles_id_seq', 1, true);

-- next
SELECT pg_catalog.setval('core_stt_connector_id_seq', 1, true);

-- next
SELECT pg_catalog.setval('core_tts_connector_id_seq', 6, true);

-- next
SELECT pg_catalog.setval('core_tts_filler_id_seq', 12, true);

-- next
SELECT pg_catalog.setval('core_vanilla_quest_rule_rule_id_seq', 12, true);
