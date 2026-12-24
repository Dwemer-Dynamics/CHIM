<?php

/**
 * Holds the validated "npc" object of an npc.add request sent by the DLL, with its session_id and request_id.
 *
 * Only the shape of the values is checked here; whether the rid matches a
 * loaded plugin is decided later, by NpcRegistrar. Actors created while the
 * game runs (FF rid) have no plugin. session_id (the load the DLL is
 * playing) and request_id (new for each attempt) are only correlation: they
 * are kept unchanged from here on and echoed on every npc.add.result, so
 * the DLL can drop a result of another load or of an older attempt. The
 * server stores neither of them.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcRegistration;

use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;

final class NpcRegistrationRequest
{
    private const MAX_NAME_LENGTH = 255;
    private const MAX_DESCRIPTION_LENGTH = 128;
    private const MAX_VOICE_ID_LENGTH = 128;
    // The DLL sends at most this many factions; more are ignored.
    private const MAX_FACTIONS = 128;
    private const MAX_FACTION_NAME_LENGTH = 128;
    private const MAX_FACTION_RANK = 127;
    // npc.kind of a world object the player turned into an NPC; any other value is refused.
    public const KIND_OBJECT = 'object';
    private const MAX_BIO_LENGTH = 2000;
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /**
     * Keeps already validated values; use fromArray() to create one.
     *
     * @param RuntimeId $rid The actor reference placed in the game.
     * @param RuntimeId|null $baseRid The actor's base NPC record, when sent.
     * @param int $gamets In-game time of the request; a new NPC is placed at this point of the timeline.
     * @param string|null $plugin The plugin the DLL says owns the rid; null only for runtime (FF) rids.
     * @param RuntimeId|null $templateRid Nearest base NPC record that comes from a plugin, for runtime actors.
     * @param string $sessionId Lowercase UUID of the load the DLL sent the request in.
     * @param string $requestId Lowercase UUID of this attempt.
     * @param list<array{rid: RuntimeId, plugin: string, name: string, rank: int, vendor: bool, crime: bool}>|null $factions
     *     Every faction the actor belongs to; null when the DLL sent no list, [] when it belongs to none.
     * @param bool|null $essential Whether the game marks the actor essential now; null when the DLL did not say.
     * @param bool $isObject Whether the reference is a world object the player turned into an NPC (npc.kind "object").
     * @param string|null $bio The short biography the player wrote for that object; null when not sent.
     * @param bool $isPrivate Whether only the player may hear that object (npc.private); false for an actor.
     * @param bool|null $vampire Whether the game reports the actor as a vampire now (npc.is_vampire); null when not sent.
     */
    private function __construct(
        public readonly string $sessionId,
        public readonly string $requestId,
        public readonly int $gamets,
        public readonly RuntimeId $rid,
        public readonly ?RuntimeId $baseRid,
        public readonly ?string $plugin,
        public readonly string $name,
        public readonly ?string $race,
        public readonly ?string $gender,
        public readonly ?string $actorClass,
        public readonly ?string $voiceId = null,
        public readonly ?RuntimeId $voiceTypeRid = null,
        public readonly NpcActivation $activation = NpcActivation::Auto,
        public readonly ?RuntimeId $templateRid = null,
        public readonly ?string $templatePlugin = null,
        public readonly ?string $previousName = null,
        public readonly ?array $factions = null,
        public readonly ?bool $essential = null,
        public readonly bool $isObject = false,
        public readonly ?string $bio = null,
        public readonly ?int $objectCharacterId = null,
        public readonly ?string $creationKey = null,
        public readonly bool $isPrivate = false,
        public readonly ?bool $vampire = null,
    ) {
    }

    /**
     * Validates the "npc" object of the request and returns its trimmed values.
     *
     * rid, plugin, and name are required, except plugin for a runtime (FF)
     * rid, which no plugin owns. base_rid, race, gender, class, voice_id,
     * voice_type_rid, template_rid, and template_plugin are optional; an
     * empty string counts as not sent. previous_name (up to 255 characters,
     * like name) is the name the game showed before a rename; see
     * NpcRegistrar. factions is an optional list of {rid, plugin, name, rank,
     * vendor?, crime?}; name is the faction's display name and may be empty,
     * and an unusable entry is left out. Other fields, such as playthrough_id,
     * are ignored. voice_id (the voice type's editor ID, used as the TTS voice name)
     * is lowercased. activation is "auto" (the default when absent or null)
     * or another NpcActivation value. is_essential is an optional
     * boolean (null counts as not sent); any other value is refused. gamets, session_id and
     * request_id come from the top level of the request, as in dialogue
     * requests; both IDs are required UUIDs, trimmed and lowercased. kind is
     * absent, null or "object" (a world object the player turned into an
     * NPC); bio, the player's short text for such an object, is read only
     * with kind "object" and may hold line breaks. private (a boolean, false
     * when absent) is read only with kind "object" too.
     *
     * @throws InvalidArgumentException When a field is missing, has the wrong type, is too long, or is not a FormID or UUID.
     */
    public static function fromArray(mixed $npc, mixed $gamets, mixed $sessionId, mixed $requestId): self
    {
        $sessionId = self::uuid($sessionId, 'session_id');
        $requestId = self::uuid($requestId, 'request_id');
        if (!is_int($gamets) || $gamets < 0) {
            throw new InvalidArgumentException('The gamets field must be a non-negative integer.');
        }
        if (!is_array($npc)) {
            throw new InvalidArgumentException('The npc field must be an object.');
        }

        $rid = RuntimeId::tryParse($npc['rid'] ?? null);
        if ($rid === null) {
            throw new InvalidArgumentException('The npc.rid field must be a hexadecimal FormID of up to 8 digits.');
        }

        $baseRid = null;
        $baseRidText = self::optionalText($npc, 'base_rid', 10);
        if ($baseRidText !== null) {
            $baseRid = RuntimeId::tryParse($baseRidText)
                ?? throw new InvalidArgumentException('The npc.base_rid field must be a hexadecimal FormID of up to 8 digits.');
        }

        $voiceTypeRid = null;
        $voiceTypeRidText = self::optionalText($npc, 'voice_type_rid', 10);
        if ($voiceTypeRidText !== null) {
            $voiceTypeRid = RuntimeId::tryParse($voiceTypeRidText)
                ?? throw new InvalidArgumentException('The npc.voice_type_rid field must be a hexadecimal FormID of up to 8 digits.');
        }
        $voiceId = self::optionalText($npc, 'voice_id', self::MAX_VOICE_ID_LENGTH);

        $plugin = self::optionalText($npc, 'plugin', self::MAX_NAME_LENGTH);
        if ($plugin === null && !$rid->isRuntime()) {
            throw new InvalidArgumentException('The npc.plugin field is required.');
        }

        $templateRid = null;
        $templateRidText = self::optionalText($npc, 'template_rid', 10);
        if ($templateRidText !== null) {
            $templateRid = RuntimeId::tryParse($templateRidText)
                ?? throw new InvalidArgumentException('The npc.template_rid field must be a hexadecimal FormID of up to 8 digits.');
        }
        $name = self::optionalText($npc, 'name', self::MAX_NAME_LENGTH)
            ?? throw new InvalidArgumentException('The npc.name field is required.');

        $activation = $npc['activation'] ?? null;
        $activation = $activation === null
            ? NpcActivation::Auto
            : (is_string($activation) ? NpcActivation::tryFrom($activation) : null);
        if ($activation === null) {
            throw new InvalidArgumentException('The npc.activation field must be auto, inactive, manual or manual_off.');
        }
        $essential = $npc['is_essential'] ?? null;
        if ($essential !== null && !is_bool($essential)) {
            throw new InvalidArgumentException('The npc.is_essential field must be a boolean.');
        }
        $vampire = $npc['is_vampire'] ?? null;
        if ($vampire !== null && !is_bool($vampire)) {
            throw new InvalidArgumentException('The npc.is_vampire field must be a boolean.');
        }
        $kind = $npc['kind'] ?? null;
        if ($kind !== null && $kind !== self::KIND_OBJECT) {
            throw new InvalidArgumentException('The npc.kind field must be object when sent.');
        }
        $bio = null;
        if ($kind === self::KIND_OBJECT && ($npc['bio'] ?? null) !== null) {
            $bio = is_string($npc['bio']) && mb_check_encoding($npc['bio'], 'UTF-8') && preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $npc['bio']) !== 1
                ? trim($npc['bio'])
                : throw new InvalidArgumentException('The npc.bio field must be printable text.');
            if (mb_strlen($bio) > self::MAX_BIO_LENGTH) {
                throw new InvalidArgumentException('The npc.bio field is longer than ' . self::MAX_BIO_LENGTH . ' characters.');
            }
            $bio = $bio === '' ? null : $bio;
        }
        $private = $npc['private'] ?? false;
        if (!is_bool($private)) {
            throw new InvalidArgumentException('The npc.private field must be a boolean.');
        }

        $creationKey = isset($npc['creation_key']) ? self::uuid($npc['creation_key'], 'creation_key') : null;
        if ($creationKey !== null && (!$rid->isRuntime() || $kind !== null || $baseRid === null || $templateRid !== null)) {
            throw new InvalidArgumentException('A created character needs a runtime reference and its own base.');
        }

        return new self(
            $sessionId,
            $requestId,
            $gamets,
            $rid,
            $baseRid,
            $plugin,
            $name,
            self::optionalText($npc, 'race', self::MAX_DESCRIPTION_LENGTH),
            self::optionalText($npc, 'gender', self::MAX_DESCRIPTION_LENGTH),
            self::optionalText($npc, 'class', self::MAX_DESCRIPTION_LENGTH),
            $voiceId === null ? null : mb_strtolower($voiceId),
            $voiceTypeRid,
            $activation,
            $templateRid,
            self::optionalText($npc, 'template_plugin', self::MAX_NAME_LENGTH),
            self::optionalText($npc, 'previous_name', self::MAX_NAME_LENGTH),
            self::factions($npc['factions'] ?? null),
            $essential,
            $kind === self::KIND_OBJECT,
            $bio,
            $kind === self::KIND_OBJECT && is_int($npc['object_character_id'] ?? null) ? $npc['object_character_id'] : null,
            $creationKey,
            $kind === self::KIND_OBJECT && $private,
            $vampire,
        );
    }

    /**
     * Reads the reported factions, leaving out entries that cannot be used so one odd record never refuses an NPC.
     *
     * The first entry of a faction counts. A name is cleaned of control
     * characters and shortened to its column.
     *
     * @return list<array{rid: RuntimeId, plugin: string, name: string, rank: int, vendor: bool, crime: bool}>|null
     * @throws InvalidArgumentException When factions is sent and is not a list.
     */
    private static function factions(mixed $factions): ?array
    {
        if ($factions === null) {
            return null;
        }
        if (!is_array($factions) || !array_is_list($factions)) {
            throw new InvalidArgumentException('The npc.factions field must be a list.');
        }
        $read = [];
        foreach (array_slice($factions, 0, self::MAX_FACTIONS) as $faction) {
            if (!is_array($faction)) {
                continue;
            }
            $rid = RuntimeId::tryParse($faction['rid'] ?? null);
            $plugin = $faction['plugin'] ?? null;
            $name = $faction['name'] ?? '';
            $rank = $faction['rank'] ?? null;
            if ($rid === null || $rid->isRuntime() || isset($read[$rid->value])
                || !is_string($plugin) || trim($plugin) === '' || mb_strlen($plugin) > self::MAX_NAME_LENGTH
                || !is_string($name) || !mb_check_encoding($name, 'UTF-8')
                || !is_int($rank) || $rank < 0 || $rank > self::MAX_FACTION_RANK) {
                continue;
            }
            $name = trim((string) preg_replace(['/\p{Cf}+/u', '/[\s\p{Cc}]+/u'], ['', ' '], $name));
            $read[$rid->value] = [
                'rid' => $rid,
                'plugin' => trim($plugin),
                'name' => trim(mb_substr($name, 0, self::MAX_FACTION_NAME_LENGTH)),
                'rank' => $rank,
                'vendor' => ($faction['vendor'] ?? null) === true,
                'crime' => ($faction['crime'] ?? null) === true,
            ];
        }

        return array_values($read);
    }

    /**
     * Reads a required top-level UUID and returns it trimmed and lowercase, the form the DLL compares.
     *
     * @throws InvalidArgumentException When the value is missing or not a UUID.
     */
    private static function uuid(mixed $value, string $field): string
    {
        $uuid = is_string($value) ? strtolower(trim($value)) : '';
        if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
            throw new InvalidArgumentException("The {$field} field must be a UUID.");
        }

        return $uuid;
    }

    /**
     * Returns a trimmed printable string, or null when the field is absent, null, or empty.
     *
     * @param array<mixed> $npc
     * @throws InvalidArgumentException When the value is not a string, is too long, or has control characters.
     */
    private static function optionalText(array $npc, string $field, int $maxLength): ?string
    {
        $value = $npc[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException("The npc.{$field} field must be printable text.");
        }

        $value = trim($value);
        if (mb_strlen($value) > $maxLength) {
            throw new InvalidArgumentException("The npc.{$field} field is longer than {$maxLength} characters.");
        }

        return $value === '' ? null : $value;
    }
}
