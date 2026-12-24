<?php

// Validates transient faction readings and describes them only to the answering NPC.
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\ReferenceField;
use stdClass;

final class FactionObservation {
    public const CAPABILITY = 'listener_faction_rpc';
    public const METHOD = 'dialogue.factions.get';
    private const MAX_ENTRIES = 16;
    private const MAX_JSON_BYTES = 4096;
    // Skyrim.esm FACT records identified in HerikaServer's faction descriptions and vanilla catalog.
    private const GUILDS = [
        '0001F259' => 'College of Winterhold',
        '00029DA9' => 'Thieves Guild',
        '0004135B' => 'Dark Brotherhood',
        '00048362' => 'The Companions',
    ];

    // Freeze the original direct player turn so a later route change cannot retarget the read.
    public static function origin(array $input): ?array {
        $dialogue = $input['dialogue'] ?? null;
        $routing = $input['routing'] ?? null;
        if (!is_array($dialogue) || !is_array($routing)) {
            return null;
        }
        $speaker = RuntimeId::tryParse(ReferenceField::readRid(
            $dialogue, 'speaker', 'speaker_rid', ActorReferenceResolver::REFERENCE_TYPE
        ))?->value;
        $listener = RuntimeId::tryParse(ReferenceField::readRid(
            $routing, 'listener', 'listener_rid', ActorReferenceResolver::REFERENCE_TYPE
        ))?->value;
        if ($speaker !== RuntimeId::PLAYER || $listener === null || $listener === RuntimeId::PLAYER
            || $listener === '00000000' || ($input['routing']['target_mode'] ?? null) !== 'direct'
            || !in_array($input['dialogue']['input_mode'] ?? null, ['standard', 'voice'], true)
            || !is_string($input['chain_id'] ?? null) || $input['chain_id'] === '' || strlen($input['chain_id']) > 128
            || !is_string($input['session_id'] ?? null) || $input['session_id'] === '' || strlen($input['session_id']) > 128
            || !is_string($input['playthrough_id'] ?? null) || $input['playthrough_id'] === '' || strlen($input['playthrough_id']) > 128
            || !is_int($input['gamets'] ?? null) || !is_int($input['gametm'] ?? null)) {
            return null;
        }
        return ['owner_rid' => $listener, 'session_id' => $input['session_id'], 'chain_id' => $input['chain_id'],
            'gamets' => $input['gamets'], 'gametm' => $input['gametm'], 'playthrough_id' => $input['playthrough_id'],
            'input_mode' => $dialogue['input_mode']];
    }

    // Require the actual capture stamps and the admitted server request and character as well as the origin.
    public static function validateReply(array $reply, array $binding): ?array {
        if (($reply['request_id'] ?? null) !== $binding['request_id']
            || ($reply['character_id'] ?? null) !== $binding['character_id']
            || ($reply['playthrough_id'] ?? null) !== $binding['playthrough_id']
            || ($reply['input_mode'] ?? null) !== $binding['input_mode']
            || !is_int($reply['capture_gamets'] ?? null) || !is_int($reply['capture_gametm'] ?? null)
            || !is_array($reply['entries'] ?? null) || !array_is_list($reply['entries'])
            || count($reply['entries']) > self::MAX_ENTRIES) {
            return null;
        }
        foreach ($reply['entries'] as $index => $entry) {
            if (!is_array($entry) || array_is_list($entry)) {
                return null;
            }
            $reply['entries'][$index] = (object) $entry;
        }
        return self::validate((object) $reply, $binding);
    }

    // Bind readings to the direct turn already admitted by dialogue, then retain only known guilds.
    // Any malformed entry invalidates the observation without failing the dialogue request.
    public static function validate(mixed $value, array $binding): ?array {
        if (!$value instanceof stdClass || !is_bool($value->complete ?? null)
            || !is_array($value->entries ?? null) || !array_is_list($value->entries)
            || count($value->entries) > self::MAX_ENTRIES) {
            return null;
        }
        $encoded = json_encode($value);
        if ($encoded === false || strlen($encoded) > self::MAX_JSON_BYTES) {
            return null;
        }

        $owner = RuntimeId::tryParse($value->owner_rid ?? null)?->value;
        if ($owner === null || $owner === RuntimeId::PLAYER || $owner === '00000000'
            || $owner !== ($binding['owner_rid'] ?? null)) {
            return null;
        }
        foreach (['session_id', 'chain_id', 'gamets', 'gametm'] as $field) {
            if (!isset($binding[$field], $value->$field) || $value->$field !== $binding[$field]) {
                return null;
            }
        }

        $complete = $value->complete;
        $guilds = [];
        foreach ($value->entries as $entry) {
            if (!$entry instanceof stdClass
                || !is_string($entry->plugin ?? null) || strlen($entry->plugin) > 120
                || !is_string($entry->local_id ?? null)
                || preg_match('/\A[0-9A-Fa-f]{8}\z/', $entry->local_id) !== 1
                || !is_int($entry->rank ?? null) || $entry->rank < 0 || $entry->rank > 127) {
                return null;
            }
            $localId = strtoupper($entry->local_id);
            if (strcasecmp($entry->plugin, 'Skyrim.esm') !== 0 || !isset(self::GUILDS[$localId])) {
                $complete = false;
                continue;
            }
            if (isset($guilds[$localId])) {
                return null;
            }
            $guilds[$localId] = $entry->rank;
        }
        ksort($guilds, SORT_STRING);
        return ['owner_rid' => $owner, 'complete' => $complete, 'guilds' => $guilds];
    }

    // Use only curated names and literal engine ranks. The four fixed names bound the prompt size.
    public static function render(array $observation): string {
        if ($observation['guilds'] === []) {
            return '';
        }

        $guilds = [];
        foreach ($observation['guilds'] as $localId => $rank) {
            $guilds[] = ['guild' => self::GUILDS[$localId], 'game_rank' => $rank];
        }
        $coverage = $observation['complete'] ? '' : ' This reading is partial.';
        return 'Current game readings of your own guild memberships only.' . $coverage
            . ' Missing guilds are unknown. A game rank is a number, without a verified title or authority.'
            . ' Keep private memberships private when the situation calls for it. '
            . json_encode($guilds, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    }
}
