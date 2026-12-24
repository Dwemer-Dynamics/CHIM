<?php

/**
 * Validates and normalizes a v1 quest definition: a title, a briefing and 1 to 8 ordered steps, each with one dialogue-intent trigger.
 *
 * The accepted shape is exactly
 * {"version":1,"title":"...","briefing":"...","steps":[{"id":"talk","objective":"...",
 * "trigger":{"type":"dialogue_intent","character_id":42,"intent":"..."}}]}.
 * Every key is required and no other key is allowed, so a definition can
 * carry no action, effect or code. A trigger's character_id must be one of
 * the registered NPC IDs the caller allows; names are never matched and IDs
 * are never inferred. The quest UUID and revision belong to the storage
 * envelope, not to the definition.
 *
 * An optional "cast" key lists up to MAX_CAST registered NPC IDs the author
 * explicitly gave the quest's Current Quest section, whether or not a step
 * names them; a step never adds its NPC to the cast. It is accepted only when
 * the caller allows a cast (the quest editor's save, not draft generation),
 * comes back sorted, and an empty list is dropped, so a definition without a
 * cast keeps exactly its earlier shape.
 *
 * An optional "topics" key, allowed on the same terms, lists up to
 * MAX_TOPICS authored topics in the author's order, as HerikaServer's quest
 * topics: a single-line name (names may repeat, as the donor keyed topics by
 * ref and an author may give a same-named topic to different NPCs), the
 * character_id of exactly one NPC of the definition's own cast (its giver)
 * and nonblank info. A topic never names an NPC outside the cast, so topics
 * need an explicit cast; an empty list is dropped like an empty cast.
 *
 * An optional "assets" key on a step lists up to MAX_STEP_ASSETS things the
 * game places or gives when that step becomes current, at most MAX_ASSETS per
 * quest, each with an "id" unique in the quest and a "kind":
 * {"id","kind":"npc","template","name"} places a named NPC near the player;
 * {"id","kind":"item","item","count","delivery"} (plus an optional "name")
 * gives or places an item; {"id","kind":"letter","title","text","delivery"}
 * gives or places a readable letter. Templates and items are keys of
 * QuestAssetCatalog, never FormIDs, and "delivery" is "give" or "place". It is
 * allowed in generated drafts too, and an empty list is dropped.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestAuthoring;

final class QuestDefinition
{
    public const VERSION = 1;
    public const TRIGGER_DIALOGUE_INTENT = 'dialogue_intent';
    public const MIN_STEPS = 1;
    public const MAX_STEPS = 8;
    // Largest value of a signed 32-bit integer column, which NPC character_id columns are.
    public const MAX_CHARACTER_ID = 2147483647;
    // Lowercase ASCII words joined by single "_" or "-".
    public const STEP_ID_PATTERN = '/\A[a-z0-9]+(?:[_-][a-z0-9]+)*\z/';
    public const MAX_STEP_ID_LENGTH = 40;
    // Longest accepted texts, in characters.
    public const MAX_TITLE_LENGTH = 120;
    public const MAX_BRIEFING_LENGTH = 2000;
    public const MAX_OBJECTIVE_LENGTH = 300;
    public const MAX_INTENT_LENGTH = 300;
    // Registered NPCs one definition may explicitly cast.
    public const MAX_CAST = 8;
    // Authored topics one definition may carry, and their longest texts in characters.
    public const MAX_TOPICS = 8;
    public const MAX_TOPIC_NAME_LENGTH = 80;
    public const MAX_TOPIC_INFO_LENGTH = 500;
    // Assets one step and one quest may carry, and their limits.
    public const MAX_STEP_ASSETS = 3;
    public const MAX_ASSETS = 8;
    public const MAX_ASSET_NAME_LENGTH = 60;
    public const MAX_LETTER_TITLE_LENGTH = 80;
    public const MAX_LETTER_TEXT_LENGTH = 1500;
    public const MAX_ITEM_COUNT = 20;
    public const MAX_GOLD_COUNT = 1000;
    public const ASSET_NPC = 'npc';
    public const ASSET_ITEM = 'item';
    public const ASSET_LETTER = 'letter';
    public const DELIVERIES = ['give', 'place'];

    private const KEYS = ['version', 'title', 'briefing', 'steps'];
    private const CAST_KEY = 'cast';
    private const TOPICS_KEY = 'topics';
    private const TOPIC_KEYS = ['name', 'character_id', 'info'];
    private const STEP_KEYS = ['id', 'objective', 'trigger'];
    private const TRIGGER_KEYS = ['type', 'character_id', 'intent'];
    private const ASSETS_KEY = 'assets';
    private const ASSET_KEYS = [
        self::ASSET_NPC => ['id', 'kind', 'template', 'name'],
        self::ASSET_ITEM => ['id', 'kind', 'item', 'count', 'delivery'],
        self::ASSET_LETTER => ['id', 'kind', 'title', 'text', 'delivery'],
    ];

    /**
     * Returns the definition with texts trimmed and keys in canonical order.
     *
     * @param mixed $definition The decoded JSON object, as an associative array.
     * @param list<int> $allowedCharacterIds Registered NPC IDs the triggers may name.
     * @param bool $allowCast Whether the definition may carry a cast and topics; off, neither key is allowed.
     * @return array{version: int, title: string, briefing: string, steps: list<array{id: string, objective: string, trigger: array{type: string, character_id: int, intent: string}}>, cast?: list<int>, topics?: list<array{name: string, character_id: int, info: string}>}
     * @throws QuestDefinitionInvalid When anything is missing, extra, of the wrong type or out of bounds.
     */
    public static function normalize(mixed $definition, array $allowedCharacterIds, bool $allowCast = false): array
    {
        $allowed = [];
        foreach ($allowedCharacterIds as $id) {
            if (!self::isCharacterId($id)) {
                throw new QuestDefinitionInvalid('allowed_character_ids', 'must list only positive 32-bit integer IDs');
            }
            $allowed[$id] = true;
        }

        $cast = [];
        if ($allowCast && is_array($definition) && array_key_exists(self::CAST_KEY, $definition)) {
            $cast = self::cast($definition[self::CAST_KEY]);
            unset($definition[self::CAST_KEY]);
        }
        $topics = [];
        if ($allowCast && is_array($definition) && array_key_exists(self::TOPICS_KEY, $definition)) {
            $topics = self::topics($definition[self::TOPICS_KEY], $cast);
            unset($definition[self::TOPICS_KEY]);
        }
        self::requireKeys($definition, self::KEYS, '$');
        if ($definition['version'] !== self::VERSION) {
            throw new QuestDefinitionInvalid('version', 'must be the integer ' . self::VERSION);
        }
        $title = self::text($definition['title'], 'title', self::MAX_TITLE_LENGTH, false);
        $briefing = self::text($definition['briefing'], 'briefing', self::MAX_BRIEFING_LENGTH, true);

        $steps = $definition['steps'];
        if (!is_array($steps) || !array_is_list($steps) || count($steps) < self::MIN_STEPS || count($steps) > self::MAX_STEPS) {
            throw new QuestDefinitionInvalid('steps', 'must be a list of ' . self::MIN_STEPS . ' to ' . self::MAX_STEPS . ' steps');
        }
        $normalized = [];
        $seen = [];
        $assetIds = [];
        foreach ($steps as $index => $step) {
            $path = "steps[{$index}]";
            $assets = [];
            if (is_array($step) && array_key_exists(self::ASSETS_KEY, $step)) {
                $assets = self::assets($step[self::ASSETS_KEY], "{$path}." . self::ASSETS_KEY, $assetIds);
                unset($step[self::ASSETS_KEY]);
            }
            self::requireKeys($step, self::STEP_KEYS, $path);

            $id = $step['id'];
            if (!is_string($id) || strlen($id) > self::MAX_STEP_ID_LENGTH || preg_match(self::STEP_ID_PATTERN, $id) !== 1) {
                throw new QuestDefinitionInvalid("{$path}.id", 'must be a lowercase ASCII slug of at most ' . self::MAX_STEP_ID_LENGTH . ' characters');
            }
            if (isset($seen[$id])) {
                throw new QuestDefinitionInvalid("{$path}.id", 'repeats an earlier step id');
            }
            $seen[$id] = true;

            $trigger = $step['trigger'];
            self::requireKeys($trigger, self::TRIGGER_KEYS, "{$path}.trigger");
            if ($trigger['type'] !== self::TRIGGER_DIALOGUE_INTENT) {
                throw new QuestDefinitionInvalid("{$path}.trigger.type", "must be '" . self::TRIGGER_DIALOGUE_INTENT . "'");
            }
            $characterId = $trigger['character_id'];
            if (!self::isCharacterId($characterId)) {
                throw new QuestDefinitionInvalid("{$path}.trigger.character_id", 'must be a positive 32-bit integer');
            }
            if (!isset($allowed[$characterId])) {
                throw new QuestDefinitionInvalid("{$path}.trigger.character_id", 'is not one of the allowed characters');
            }

            $normalizedStep = [
                'id' => $id,
                'objective' => self::text($step['objective'], "{$path}.objective", self::MAX_OBJECTIVE_LENGTH, false),
                'trigger' => [
                    'type' => self::TRIGGER_DIALOGUE_INTENT,
                    'character_id' => $characterId,
                    'intent' => self::text($trigger['intent'], "{$path}.trigger.intent", self::MAX_INTENT_LENGTH, false),
                ],
            ];
            $normalized[] = $assets === [] ? $normalizedStep : $normalizedStep + [self::ASSETS_KEY => $assets];
        }

        $result = ['version' => self::VERSION, 'title' => $title, 'briefing' => $briefing, 'steps' => $normalized];

        if ($cast !== []) {
            $result[self::CAST_KEY] = $cast;
        }

        return $topics === [] ? $result : $result + [self::TOPICS_KEY => $topics];
    }

    /**
     * Returns the definition's cast: its explicitly cast NPC IDs, sorted, or [] when it has none.
     *
     * @param array<string, mixed> $definition A normalized definition.
     * @return list<int>
     */
    public static function castOf(array $definition): array
    {
        return $definition[self::CAST_KEY] ?? [];
    }

    /**
     * Returns the definition's topics in the author's order, or [] when it has none.
     *
     * @param array<string, mixed> $definition A normalized definition.
     * @return list<array{name: string, character_id: int, info: string}>
     */
    public static function topicsOf(array $definition): array
    {
        return $definition[self::TOPICS_KEY] ?? [];
    }

    /**
     * Returns a step's assets, or [] when it has none.
     *
     * @param array<string, mixed> $step A normalized step.
     * @return list<array<string, mixed>>
     */
    public static function assetsOf(array $step): array
    {
        return $step[self::ASSETS_KEY] ?? [];
    }

    /**
     * Tells whether any step of a normalized definition carries assets.
     *
     * @param array<string, mixed> $definition
     */
    public static function hasAssets(array $definition): bool
    {
        foreach ($definition['steps'] ?? [] as $step) {
            if (self::assetsOf($step) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks one step's asset list against the catalog and the quest-wide limits; $assetIds collects the quest's asset IDs.
     *
     * @param array<string, true> $assetIds
     * @return list<array<string, mixed>>
     */
    private static function assets(mixed $assets, string $path, array &$assetIds): array
    {
        if (!is_array($assets) || !array_is_list($assets) || count($assets) > self::MAX_STEP_ASSETS) {
            throw new QuestDefinitionInvalid($path, 'must be a list of at most ' . self::MAX_STEP_ASSETS . ' assets');
        }
        $normalized = [];
        foreach ($assets as $index => $asset) {
            $assetPath = "{$path}[{$index}]";
            $kind = is_array($asset) ? ($asset['kind'] ?? null) : null;
            if (!is_string($kind) || !isset(self::ASSET_KEYS[$kind])) {
                throw new QuestDefinitionInvalid("{$assetPath}.kind", "must be 'npc', 'item' or 'letter'");
            }
            $keys = self::ASSET_KEYS[$kind];
            $hasName = $kind === self::ASSET_ITEM && array_key_exists('name', $asset);
            self::requireKeys($asset, $hasName ? [...$keys, 'name'] : $keys, $assetPath);

            $id = $asset['id'];
            if (!is_string($id) || strlen($id) > self::MAX_STEP_ID_LENGTH || preg_match(self::STEP_ID_PATTERN, $id) !== 1) {
                throw new QuestDefinitionInvalid("{$assetPath}.id", 'must be a lowercase ASCII slug of at most ' . self::MAX_STEP_ID_LENGTH . ' characters');
            }
            if (isset($assetIds[$id])) {
                throw new QuestDefinitionInvalid("{$assetPath}.id", 'repeats an earlier asset id');
            }
            $assetIds[$id] = true;
            if (count($assetIds) > self::MAX_ASSETS) {
                throw new QuestDefinitionInvalid($assetPath, 'exceeds ' . self::MAX_ASSETS . ' assets in the quest');
            }

            $normalized[] = match ($kind) {
                self::ASSET_NPC => self::npcAsset($asset, $assetPath),
                self::ASSET_ITEM => self::itemAsset($asset, $assetPath, $hasName),
                default => self::letterAsset($asset, $assetPath),
            };
        }

        return $normalized;
    }

    /**
     * Checks an NPC asset: a catalog template and a name.
     *
     * @param array<string, mixed> $asset
     * @return array<string, mixed>
     */
    private static function npcAsset(array $asset, string $path): array
    {
        if (!is_string($asset['template']) || QuestAssetCatalog::npcFormId($asset['template']) === null) {
            throw new QuestDefinitionInvalid("{$path}.template", 'is not a known NPC template');
        }

        return [
            'id' => $asset['id'],
            'kind' => self::ASSET_NPC,
            'template' => $asset['template'],
            'name' => self::text($asset['name'], "{$path}.name", self::MAX_ASSET_NAME_LENGTH, false),
        ];
    }

    /**
     * Checks an item asset: a catalog item, a bounded count, a delivery and an optional name; a placed or named item is one item.
     *
     * @param array<string, mixed> $asset
     * @return array<string, mixed>
     */
    private static function itemAsset(array $asset, string $path, bool $hasName): array
    {
        $item = $asset['item'];
        if (!is_string($item) || QuestAssetCatalog::itemFormId($item) === null) {
            throw new QuestDefinitionInvalid("{$path}.item", 'is not a known item');
        }
        $delivery = self::delivery($asset['delivery'], "{$path}.delivery");
        $maxCount = $item === 'gold' ? self::MAX_GOLD_COUNT : self::MAX_ITEM_COUNT;
        if ($delivery === 'place' || $hasName) {
            $maxCount = 1;
        }
        $count = $asset['count'];
        if (!is_int($count) || $count < 1 || $count > $maxCount) {
            throw new QuestDefinitionInvalid("{$path}.count", "must be an integer from 1 to {$maxCount}");
        }
        $result = ['id' => $asset['id'], 'kind' => self::ASSET_ITEM, 'item' => $item, 'count' => $count, 'delivery' => $delivery];

        return $hasName ? $result + ['name' => self::text($asset['name'], "{$path}.name", self::MAX_ASSET_NAME_LENGTH, false)] : $result;
    }

    /**
     * Checks a letter asset: a single-line title, a multi-line text and a delivery.
     *
     * @param array<string, mixed> $asset
     * @return array<string, mixed>
     */
    private static function letterAsset(array $asset, string $path): array
    {
        return [
            'id' => $asset['id'],
            'kind' => self::ASSET_LETTER,
            'title' => self::text($asset['title'], "{$path}.title", self::MAX_LETTER_TITLE_LENGTH, false),
            'text' => self::text($asset['text'], "{$path}.text", self::MAX_LETTER_TEXT_LENGTH, true),
            'delivery' => self::delivery($asset['delivery'], "{$path}.delivery"),
        ];
    }

    /**
     * Returns a checked delivery: "give" or "place".
     */
    private static function delivery(mixed $delivery, string $path): string
    {
        if (!is_string($delivery) || !in_array($delivery, self::DELIVERIES, true)) {
            throw new QuestDefinitionInvalid($path, "must be 'give' or 'place'");
        }

        return $delivery;
    }

    /**
     * Checks a topic list: at most MAX_TOPICS topics, each given by one NPC of the cast.
     *
     * @param list<int> $cast The definition's checked cast.
     * @return list<array{name: string, character_id: int, info: string}>
     */
    private static function topics(mixed $topics, array $cast): array
    {
        if (!is_array($topics) || !array_is_list($topics) || count($topics) > self::MAX_TOPICS) {
            throw new QuestDefinitionInvalid(self::TOPICS_KEY, 'must be a list of at most ' . self::MAX_TOPICS . ' topics');
        }
        $normalized = [];
        foreach ($topics as $index => $topic) {
            $path = self::TOPICS_KEY . "[{$index}]";
            self::requireKeys($topic, self::TOPIC_KEYS, $path);
            $name = self::text($topic['name'], "{$path}.name", self::MAX_TOPIC_NAME_LENGTH, false);
            $characterId = $topic['character_id'];
            if (!self::isCharacterId($characterId)) {
                throw new QuestDefinitionInvalid("{$path}.character_id", 'must be a positive 32-bit integer');
            }
            if (!in_array($characterId, $cast, true)) {
                throw new QuestDefinitionInvalid("{$path}.character_id", 'is not in the cast');
            }
            $normalized[] = [
                'name' => $name,
                'character_id' => $characterId,
                'info' => self::text($topic['info'], "{$path}.info", self::MAX_TOPIC_INFO_LENGTH, true),
            ];
        }

        return $normalized;
    }

    /**
     * Checks a cast list: at most MAX_CAST distinct character IDs, returned sorted.
     *
     * @return list<int>
     */
    private static function cast(mixed $cast): array
    {
        if (!is_array($cast) || !array_is_list($cast) || count($cast) > self::MAX_CAST) {
            throw new QuestDefinitionInvalid(self::CAST_KEY, 'must be a list of at most ' . self::MAX_CAST . ' character IDs');
        }
        $ids = [];
        foreach ($cast as $index => $id) {
            if (!self::isCharacterId($id)) {
                throw new QuestDefinitionInvalid(self::CAST_KEY . "[{$index}]", 'must be a positive 32-bit integer');
            }
            if (isset($ids[$id])) {
                throw new QuestDefinitionInvalid(self::CAST_KEY . "[{$index}]", 'repeats an earlier character');
            }
            $ids[$id] = $id;
        }
        sort($ids);

        return array_values($ids);
    }

    /**
     * Requires an object (associative array) with exactly these keys.
     *
     * @param list<string> $keys
     * @phpstan-assert array<string, mixed> $value
     */
    private static function requireKeys(mixed $value, array $keys, string $path): void
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new QuestDefinitionInvalid($path, 'must be a JSON object');
        }
        foreach ($keys as $key) {
            if (!array_key_exists($key, $value)) {
                throw new QuestDefinitionInvalid(self::join($path, $key), 'is missing');
            }
        }
        foreach (array_keys($value) as $key) {
            if (!in_array($key, $keys, true)) {
                throw new QuestDefinitionInvalid(self::join($path, (string) $key), 'is not allowed');
            }
        }
    }

    private static function join(string $path, string $key): string
    {
        return $path === '$' ? $key : "{$path}.{$key}";
    }

    private static function isCharacterId(mixed $value): bool
    {
        return is_int($value) && $value > 0 && $value <= self::MAX_CHARACTER_ID;
    }

    /**
     * Returns the trimmed text, which must be valid UTF-8, not blank, within $maxLength characters and free of control characters (line breaks and tabs only where $multiline).
     */
    private static function text(mixed $value, string $path, int $maxLength, bool $multiline): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new QuestDefinitionInvalid($path, 'must be UTF-8 text');
        }
        $text = trim($value);
        if (preg_match('/\A[\p{Z}\s]*\z/u', $text) === 1) {
            throw new QuestDefinitionInvalid($path, 'must not be blank');
        }
        if (mb_strlen($text, 'UTF-8') > $maxLength) {
            throw new QuestDefinitionInvalid($path, "must be at most {$maxLength} characters");
        }
        $control = $multiline ? '/[\x00-\x08\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
        if (preg_match($control, $value) === 1) {
            throw new QuestDefinitionInvalid($path, 'must not contain control characters');
        }

        return $text;
    }
}
