<?php

/**
 * Tests how the server reads its build version and which fields the health route adds.
 */
declare(strict_types=1);

namespace Chim\Tests\Lib;

use Chim\Lib\ServerBuild;
use PHPUnit\Framework\TestCase;

final class ServerBuildTest extends TestCase
{
    private string $file;

    /**
     * Each test writes its own build file in the temporary folder.
     */
    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'chim-build-');
    }

    /**
     * Removes the build file a test wrote.
     */
    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    /**
     * A packaged build file gives its version as written.
     */
    public function testThePackagedVersionIsRead(): void
    {
        file_put_contents($this->file, '{"version":"4.0.0-beta.2+abc1234"}');

        $this->assertSame('4.0.0-beta.2+abc1234', ServerBuild::readVersion($this->file));
    }

    /**
     * Without a build file the version is unknown, never a guess.
     */
    public function testAMissingFileGivesUnknown(): void
    {
        unlink($this->file);

        $this->assertSame(ServerBuild::UNKNOWN_VERSION, ServerBuild::readVersion($this->file));
    }

    /**
     * A file that is not JSON, is over the size limit, has no usable version or carries unsafe text gives unknown.
     */
    public function testAnUnusableFileGivesUnknown(): void
    {
        $previousLog = ini_set('error_log', '/dev/null');
        try {
            foreach (['not json', '{}', '{"version":4}', '{"version":""}', '{"version":"1.0 beta"}', '{"version":"1.0\n"}',
                '{"version":"' . str_repeat('9', 65) . '"}', '["1.0"]', '{"version":"1.0"}' . str_repeat(' ', 4096)] as $content) {
                file_put_contents($this->file, $content);
                $this->assertSame(ServerBuild::UNKNOWN_VERSION, ServerBuild::readVersion($this->file), $content);
            }
        } finally {
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
        }
    }

    /**
     * The health route adds the version, both protocol numbers and the capabilities under "server".
     */
    public function testTheHealthFieldsNameTheBuildAndProtocol(): void
    {
        $fields = ServerBuild::healthFields();

        $this->assertSame(['server'], array_keys($fields));
        // The distro assistant's public part is fixed (it has no settings), so no database is opened.
        $this->assertSame(['enabled', 'in_game', 'name'], array_keys($fields['server']['assistant']));
        $this->assertSame(ServerBuild::version(), $fields['server']['version']);
        $this->assertSame(ServerBuild::PRODUCT_VERSION, $fields['server']['product_version']);
        $this->assertSame(ServerBuild::PROTOCOL, $fields['server']['protocol']);
        $this->assertSame(ServerBuild::MIN_CLIENT_PROTOCOL, $fields['server']['min_client_protocol']);
        $this->assertLessThanOrEqual(ServerBuild::PROTOCOL, ServerBuild::MIN_CLIENT_PROTOCOL);
        $this->assertIsBool($fields['server']['capabilities']['director_scene_sleep']);
        $this->assertTrue($fields['server']['capabilities']['director_scene_sleep']);
        $this->assertStringContainsString('"director_scene_sleep":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"director_scene_sleep":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertSame(['actor_power_observation' => true, 'combat_bark' => true, 'combat_decide_first' => true, 'director_scene_notes' => true, 'director_scene' => true, 'multichat' => true, 'conversation_scopes_v2' => true, 'conversation_settings' => true, 'director_scene_sleep' => true, 'nearby_equipped_items' => true, 'npc_perception' => true, 'scene_observation' => true, 'nearby_actor_factions' => true, 'dialogue_target_equipment' => true, 'inline_narration_parts' => true, 'inline_narration_part_receipts' => true, 'narrator_sync_authored' => true, 'action_receipts' => true, 'inspect_surroundings' => true, 'check_inventory' => true, 'check_inventory_detail' => true, 'end_conversation' => true, 'sheathe_weapon' => true, 'come_closer' => true, 'equip_gear' => true, 'remove_gear' => true, 'toast' => true, 'forgive_crime' => true, 'open_inventory' => true, 'accept_gift' => true, 'add_bounty' => true, 'pay_bounty' => true, 'training' => true, 'arrest_player' => true, 'consume' => true, 'give_gold_to' => true, 'give_item_to' => true, 'use_soulgaze' => true, 'follow_actor' => true, 'cast_spell' => true, 'take_gold_from_player' => true, 'rent_room' => true, 'hire_carriage' => true, 'hire_ferry' => true, 'make_follower' => true, 'return_back_home' => true, 'seat_outcomes' => true, 'group_orders' => true, 'sleep_orders' => true, 'interact_compositions' => true, 'interact_plan' => true, 'time_skip_nearby' => true, 'npc_auto_greeting' => true, 'continue_speaking' => true, 'continue_scene_note' => true, 'chat_delivery_extras' => true, 'auto_chat' => true, 'auto_chat_suggestions' => true, 'player_compliance' => true, 'npc_hypnosis' => true, 'smart_wait' => true, 'player_song' => true, 'narrator_skip_status' => true, 'narrator_cancel' => true, 'narrator_retire' => true, 'narrator_triggers' => true, 'narrator_books' => true, 'narrator_prompt_texts' => true, 'narrator_group' => true, 'narrator_automatic_speaker' => true, 'event_comments' => true, 'plugin_turn_requests' => true, 'event_comment_candidates' => true, 'event_comment_types' => ['mighty_kill', 'shout_learned', 'dragon_soul', 'level_up', 'bleedout', 'woke_up', 'fast_travel_arrival', 'location_entered', 'lockpick', 'grab_item', 'overheard_conversation'], 'take_held_item' => true, 'open_mic' => true, 'plugin_sync' => true, 'csv_auto_import' => true, 'plugin_game' => true, 'distro_assistant' => true, 'assistant_game_actions' => true, 'assistant_console' => true, 'assistant_progress' => true, 'npc_schedules' => true, 'npc_tasks' => true, 'travel_to' => true, 'move_to' => true, 'set_pace' => true, 'pick_up_item' => true, 'go_through' => true, 'combat_actions' => true, 'vampire_feed' => true, 'narrator_actions' => true, 'narrator_npc_actions' => true], $fields['server']['capabilities']);
        $this->assertIsBool($fields['server']['capabilities']['narrator_sync_authored']);
        $this->assertTrue($fields['server']['capabilities']['narrator_sync_authored']);
        $this->assertStringContainsString('"narrator_sync_authored":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"narrator_sync_authored":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertTrue($fields['server']['capabilities']['inspect_surroundings']);
        $this->assertIsBool($fields['server']['capabilities']['check_inventory']);
        $this->assertTrue($fields['server']['capabilities']['check_inventory']);
        $this->assertIsBool($fields['server']['capabilities']['check_inventory_detail']);
        $this->assertTrue($fields['server']['capabilities']['check_inventory_detail']);
        $this->assertStringContainsString('"check_inventory_detail":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"check_inventory_detail":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertIsBool($fields['server']['capabilities']['sheathe_weapon']);
        $this->assertTrue($fields['server']['capabilities']['sheathe_weapon']);
        $this->assertIsBool($fields['server']['capabilities']['come_closer']);
        $this->assertTrue($fields['server']['capabilities']['come_closer']);
        $this->assertStringContainsString('"come_closer":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertIsBool($fields['server']['capabilities']['equip_gear']);
        $this->assertTrue($fields['server']['capabilities']['equip_gear']);
        $this->assertIsBool($fields['server']['capabilities']['toast']);
        $this->assertTrue($fields['server']['capabilities']['toast']);
        $this->assertStringContainsString('"toast":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"toast":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertIsBool($fields['server']['capabilities']['forgive_crime']);
        $this->assertTrue($fields['server']['capabilities']['forgive_crime']);
        $this->assertIsBool($fields['server']['capabilities']['open_inventory']);
        $this->assertTrue($fields['server']['capabilities']['open_inventory']);
        $this->assertIsBool($fields['server']['capabilities']['accept_gift']);
        $this->assertTrue($fields['server']['capabilities']['accept_gift']);
        $this->assertIsBool($fields['server']['capabilities']['add_bounty']);
        $this->assertTrue($fields['server']['capabilities']['add_bounty']);
        $this->assertStringContainsString('"add_bounty":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertIsBool($fields['server']['capabilities']['pay_bounty']);
        $this->assertTrue($fields['server']['capabilities']['pay_bounty']);
        $this->assertStringContainsString('"pay_bounty":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"pay_bounty":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('"open_inventory":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('"accept_gift":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertIsBool($fields['server']['capabilities']['training']);
        $this->assertTrue($fields['server']['capabilities']['training']);
        $this->assertStringContainsString('"training":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"training":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertIsBool($fields['server']['capabilities']['arrest_player']);
        $this->assertTrue($fields['server']['capabilities']['arrest_player']);
        $this->assertStringContainsString('"arrest_player":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"arrest_player":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertIsBool($fields['server']['capabilities']['give_gold_to']);
        $this->assertTrue($fields['server']['capabilities']['give_gold_to']);
        $this->assertStringContainsString('"give_gold_to":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"give_gold_to":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertIsBool($fields['server']['capabilities']['give_item_to']);
        $this->assertTrue($fields['server']['capabilities']['give_item_to']);
        $this->assertStringContainsString('"give_item_to":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"give_item_to":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertIsBool($fields['server']['capabilities']['use_soulgaze']);
        $this->assertTrue($fields['server']['capabilities']['use_soulgaze']);
        $this->assertStringContainsString('"use_soulgaze":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"use_soulgaze":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertIsBool($fields['server']['capabilities']['follow_actor']);
        $this->assertTrue($fields['server']['capabilities']['follow_actor']);
        $this->assertStringContainsString('"follow_actor":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"follow_actor":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertIsBool($fields['server']['capabilities']['hire_carriage']);
        $this->assertTrue($fields['server']['capabilities']['hire_carriage']);
        $this->assertStringContainsString('"hire_carriage":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"hire_carriage":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertIsBool($fields['server']['capabilities']['interact_compositions']);
        $this->assertTrue($fields['server']['capabilities']['interact_compositions']);
        $this->assertSame(true, $fields['server']['capabilities']['interact_compositions']);
        $this->assertStringContainsString('"interact_compositions":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"interact_compositions":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertSame(true, $fields['server']['capabilities']['interact_plan']);
        $this->assertSame(true, ServerBuild::INTERACT_PLAN);
        $this->assertStringContainsString('"interact_plan":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"interact_plan":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertIsBool($fields['server']['capabilities']['time_skip_nearby']);
        $this->assertTrue($fields['server']['capabilities']['time_skip_nearby']);
        $this->assertSame(true, ServerBuild::TIME_SKIP_NEARBY);
        $this->assertStringContainsString('"time_skip_nearby":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"time_skip_nearby":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertIsBool($fields['server']['capabilities']['npc_auto_greeting']);
        $this->assertSame(true, $fields['server']['capabilities']['npc_auto_greeting']);
        $this->assertArrayNotHasKey('npc_greeting', $fields['server']['capabilities']);
        $this->assertStringContainsString('"npc_auto_greeting":true', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"npc_auto_greeting":1', json_encode($fields['server']['capabilities'], JSON_THROW_ON_ERROR));
        $this->assertSame(1, ServerBuild::PROTOCOL);
        $this->assertSame('4.0.2', ServerBuild::PRODUCT_VERSION);
    }
}
