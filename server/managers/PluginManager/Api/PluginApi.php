<?php

/**
 * The version of the plugin API that this chim provides, and what it offers by name.
 *
 * The version follows SemVer: a minor release only adds hooks, fields or
 * services; anything that breaks an existing plugin needs a new major.
 * A plugin's "api" range in plugin.json is checked against VERSION.
 * The version changes once per planned release, never per change.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

final class PluginApi
{
    // 1.0.0 is the first release: PHP hooks and services, content files (lore, bios, world rules, prompt fragments,
    // actions, asks, narrators, NPC scripts and triggers), assistant plugin drafts and game API level 1.
    public const VERSION = '1.0.0';

    // A plugin id: lowercase letters and digits in words joined by single hyphens, such as "shrine-blessings".
    public const ID_PATTERN = '/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/';
    // The longest id, so the plugin's schema "plugin_<id in snake_case>" fits PostgreSQL's 63-byte names.
    public const MAX_ID_LENGTH = 56;

    // What this API version offers, by name, for GET /api/v1/health and tests; not a list modders need.
    public const CAPABILITIES = [
        // Prompt and reply.
        'prompt_sections',
        'context_sections_filter',
        'turn_kind',
        'forced_reply_fields',
        'hide_actions',
        'turn_emotions',
        'enforce_actions',
        'request_skip',
        'retarget_player_line',
        'unprompted_decide',
        // Data.
        'settings',
        'secret_settings',
        // The settings form (GET/PATCH /api/v1/plugins/{id}/settings), plugin.settings.changed and "ingame_page".
        'settings_form',
        'settings_changed',
        'ingame_page',
        'global_store',
        'save_store',
        'npc_data',
        'own_tables',
        'content_packs',
        'world_rules',
        'prompt_fragments',
        'content_narrators',
        'content_scripts',
        'script_powers',
        'trigger_events',
        'memories',
        'memory_remove',
        'event_tags',
        // Actions.
        'actions',
        'rechat_content_actions',
        'game_actions',
        'action_follow_up',
        'later_action_results',
        'core_action_completed',
        // Game.
        'game_push',
        'start_turn',
        'turn_length',
        'turn_ids',
        'turn_requested',
        'turn_completed',
        'forced_listener_id',
        'fixed_line',
        'interrupt',
        'give_letter',
        'director_scene',
        'overrides',
        'actor_state',
        'game_route_bridge',
        'content_asks',
        // Events.
        'event_types',
        'event_text_templates',
        'derived_event_switches',
        'dialogue_line_spoken',
        'save_events',
        'playthrough_events',
        'core_happenings',
        'game_events',
        // Core reads and writes.
        'core_read',
        'core_write',
        'core_settings',
        'npc_editor',
        'npc_tasks',
        'authored_quests',
        'event_delete',
        'memory_edit',
        'npc_profiles',
        'prompt_additions',
        'action_settings',
        'player_state',
        'nearby_actors',
        'location_place',
        // Models and voices.
        'llm_chat',
        'llm_decide',
        'tts_call',
        'tts_chosen_voice',
        'stt_call',
        'vision_call',
        'voice_params',
        // Routes, page and workers.
        'routes',
        'web_page',
        'assets',
        'workers',
        'persistent_workers',
        'wake_worker',
        'services',
        'suggests',
        'game_api_level',
        // Tooling.
        'manifest_schema',
        'dev_links',
        'hook_check',
        'sync_removed',
        'plugin_problems',
        'plugin_drafts',
    ];
}
