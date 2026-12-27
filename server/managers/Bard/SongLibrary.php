<?php

/** The database owns finished songs. Skyrim receives only a temporary playback copy. */
declare(strict_types=1);

namespace Chim\Managers\Bard;

use Chim\Core\DbManager\Database;
use Chim\Drivers\Tts\Audio\PcmWavValidator;
use Chim\Drivers\Tts\Storage\AudioCache;
use RuntimeException;

final class SongLibrary {
    /** Store one complete performance atomically, without retaining the player's prompt. */
    public static function save(array $details, string $path): void {
        $format = PcmWavValidator::check($path, 9_000_000);
        $bytes = file_get_contents($path);
        if (!$bytes) {
            throw new RuntimeException('Bard performance unavailable.');
        }
        Database::getEntityManager()->getConnection()->executeStatement(<<<'SQL'
            INSERT INTO core_bard_song
                (playthrough_id, character_id, performer, title, lyrics, location, provider, model, voice,
                 recording_key, repertoire, duration_ms, gamets, audio)
            VALUES (:playthrough, :npc, :performer, :title, :lyrics, :location, :provider, :model, :voice,
                    :hash, :repertoire, :duration, :gamets, decode(:audio, 'base64'))
            SQL, $details + ['duration' => (int) round($format['dataBytes'] / 48), 'audio' => base64_encode($bytes)]);
    }

    /** Prefer an exact request. A named song can also be requested in a different sentence. */
    public static function requested(string $repertoire, string $hash, string $topic): ?array {
        $db = Database::getEntityManager()->getConnection();
        $row = $db->fetchAssociative(<<<'SQL'
            UPDATE core_bard_song SET last_requested_at = NOW()
            WHERE id = (
                SELECT id FROM core_bard_song
                WHERE repertoire = :scope AND (recording_key = :hash
                    OR (char_length(title) >= 4 AND strpos(lower(:topic), lower(title)) > 0))
                ORDER BY (recording_key = :hash) DESC, char_length(title) DESC, id DESC LIMIT 1
            ) RETURNING recording_key, lyrics, title
            SQL, ['scope' => $repertoire, 'hash' => $hash, 'topic' => $topic]);
        return $row ?: null;
    }

    /** Only the newest request may fill an idle slot. Claim it once after the NPC decides. */
    public static function recent(string $scope, int $cooldown, ?string $claim): ?array {
        $db = Database::getEntityManager()->getConnection();
        $sql = "SELECT id FROM core_bard_song WHERE repertoire = :scope ORDER BY last_requested_at DESC, id DESC LIMIT 1";
        $condition = "id = ($sql) AND last_requested_at <= NOW() - CAST(:seconds AS integer) * INTERVAL '1 second'";
        $params = ['scope' => $scope, 'seconds' => $cooldown];
        if ($claim === null) {
            return $db->fetchAssociative("SELECT recording_key, lyrics FROM core_bard_song WHERE $condition", $params) ?: null;
        }
        return $db->fetchAssociative("UPDATE core_bard_song SET last_requested_at = NOW() WHERE $condition
            AND recording_key = :claim RETURNING recording_key, lyrics", $params + ['claim' => $claim]) ?: null;
    }

    /** Recreate a discarded cache file without a new music or conversion request. */
    public static function playback(AudioCache $cache, string $hash): string {
        $key = 'bard-' . $hash . '.wav';
        if ($cache->exists($key)) {
            PcmWavValidator::check($cache->getPath($key), 9_000_000);
            return $cache->getPath($key);
        }
        $data = Database::getEntityManager()->getConnection()->fetchOne(
            "SELECT encode(audio, 'base64') FROM core_bard_song WHERE recording_key = ?", [$hash]
        );
        $wav = is_string($data) ? base64_decode($data, true) : false;
        $temporary = $cache->createTemporaryFile($key);
        try {
            if (!$wav || file_put_contents($temporary, $wav) !== strlen($wav)) {
                throw new RuntimeException('Could not restore the saved song.');
            }
            PcmWavValidator::check($temporary, 9_000_000);
            return $cache->publish($temporary, $key, true);
        } finally {
            $cache->discard($temporary);
        }
    }
}
