<?php

declare(strict_types=1);

namespace Chim\Managers\PromptManager;

use Chim\Managers\CharacterManager\BiographyGenerator;

/** Several catalog entries can supply the wording for a single request budget. */
final class PromptTokenLimits
{
    public const LLAMA_DEFAULT = 256;

    private const REQUESTS = [
        'player_respeech' => [384, 'Player re-speech'],
        'player_auto_chat_suggestions' => [128, 'Player Auto Chat suggestions'],
        'player_auto_chat' => [384, 'Player auto chat'],
        'narrator_reply' => [384, 'Narrator reply'],
        'requested_npc_diary' => [1000, 'Requested NPC diary'],
        'wait_npc_diary' => [1000, 'Wait-triggered NPC diary'],
        'player_diary' => [700, 'Player diary'],
        'biography_draft' => [BiographyGenerator::MAX_ANSWER_TOKENS, 'Biography draft'],
        'character_draft' => [2200, 'Character draft'],
        'npc_hypnosis' => [BiographyGenerator::MAX_ANSWER_TOKENS, 'NPC hypnosis'],
        'quest_draft' => [4000, 'Quest draft'],
        'context_episodes' => [4000, 'Context episodes'],
        'middle_term_memory' => [3000, 'Middle term memory'],
        'individual_memory' => [1500, 'Individual memory'],
        'rumor_scan' => [1500, 'Rumor scan'],
        'background_life_simulation' => [3000, 'Background Life worker'],
        'biography_field_personality' => [3000, 'Dynamic biography personality'],
        'biography_recent_developments' => [1500, 'Dynamic biography except personality'],
        'vision_scene' => [1024, 'Vision descriptions'],
    ];

    private const SHARED = [
        'player_auto_chat_continue' => 'player_auto_chat',
        'narrator_commentary' => 'narrator_reply',
        'narrator_reply_style' => 'narrator_reply',
        'narrator_checkpoints' => 'narrator_reply',
        'narrator_joining' => 'narrator_reply',
        'narrator_welcome' => 'narrator_reply',
        'narrator_random' => 'narrator_reply',
        'narrator_bored' => 'narrator_reply',
        'narrator_quest_comment' => 'narrator_reply',
        'smart_wait' => 'narrator_reply',
        'narrated_books' => 'narrator_reply',
        'narrated_book_ending' => 'narrator_reply',
        'requested_npc_diary_style' => 'requested_npc_diary',
        'player_diary_style' => 'player_diary',
        'context_episodes_request' => 'context_episodes',
        'middle_term_request' => 'middle_term_memory',
        'background_life_letters' => 'background_life_simulation',
        'background_life_conversation' => 'background_life_simulation',
        'background_life_inception' => 'background_life_simulation',
        'background_life_thought' => 'background_life_simulation',
        'background_life_diary' => 'background_life_simulation',
        'background_life_daily_thought' => 'background_life_simulation',
        'background_life_daily_diary' => 'background_life_simulation',
        'background_life_letter_reply' => 'background_life_simulation',
        'biography_field_core' => 'biography_recent_developments',
        'biography_field_appearance' => 'biography_recent_developments',
        'biography_field_occupation' => 'biography_recent_developments',
        'biography_field_speechstyle' => 'biography_recent_developments',
        'biography_field_goals' => 'biography_recent_developments',
        'vision_background' => 'vision_scene',
        'vision_place' => 'vision_scene',
        'vision_item' => 'vision_scene',
        'vision_npc_appearance' => 'vision_scene',
    ];

    public static function slot(string $id): ?string
    {
        $request = self::SHARED[$id] ?? $id;

        return isset(self::REQUESTS[$request]) ? $request . '__tokens' : null;
    }

    /** Aliases share a revision and cannot create separate storage rows. */
    public static function definition(string $slot): ?array
    {
        if (!str_ends_with($slot, '__tokens')) {
            return null;
        }
        $request = substr($slot, 0, -8);
        if (!isset(self::REQUESTS[$request])) {
            return null;
        }
        [$default, $group] = self::REQUESTS[$request];

        $definition = ['default' => $default, 'group' => $group];
        if ($request === 'vision_scene') {
            $definition['llama_default'] = self::LLAMA_DEFAULT;
        }

        return $definition;
    }

    public static function valid(string $value): bool
    {
        return preg_match('/^[1-9][0-9]{0,4}$/D', $value) === 1 && (int) $value <= 32000;
    }

    /** Keep the original driver budget when no valid override is active. */
    public static function get(string $id, ?int $driverDefault = null): int
    {
        $slot = self::slot($id);
        $default = $driverDefault ?? self::definition($slot)['default'];

        return (int) PromptWording::resolve($slot, (string) $default);
    }
}
