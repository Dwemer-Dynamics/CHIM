<?php

/** Validate the complete saved configuration at edit time and before dispatch. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;

final class MusicConnector {
    public const SERVICES = [
        'eleven' => 'ElevenLabs Music', 'suno' => 'Suno', 'minimax' => 'MiniMax Music', 'ace' => 'ACE-Step',
    ];

    public const MODELS = [
        'eleven' => ['music_v2_5', 'music_v2'],
        'suno' => ['V6', 'V6_MINI', 'V6_WILD'],
        'minimax' => ['v2.6'],
        'ace' => ['server-default'],
    ];

    /** Keep the connector ID and audio settings stable across display name changes. */
    public static function generationOptions(int $id): array {
        $row = Database::getEntityManager()->getConnection()->fetchAssociative(
            'SELECT id, label, driver, model, url, duration, style, conversion FROM core_music_connector WHERE id = ?', [$id]
        );
        if (!$row) {
            throw EditError::notFound('Select a saved music connector.');
        }
        self::validate($row);
        unset($row['label']);
        return $row;
    }

    /** A cloud URL is never supplied by the editor. ACE-Step permits loopback HTTP or a secure origin. */
    public static function validate(array $row): void {
        $driver = $row['driver'] ?? null;
        if (!is_string($driver) || !in_array($row['model'] ?? null, self::MODELS[$driver] ?? [], true)) {
            throw EditError::invalid('Choose a model offered by this music provider.');
        }
        foreach (['label' => 100, 'style' => 200] as $field => $limit) {
            $text = $row[$field] ?? null;
            if (!is_string($text) || trim($text) === '' || mb_strlen($text) > $limit || preg_match('/[\x00-\x1f\x7f]/', $text)) {
                throw EditError::invalid("Enter a music {$field} of 1 to {$limit} characters on one line.");
            }
        }
        $duration = $row['duration'] ?? null;
        // ElevenLabs receives one composition chunk for the whole verse.
        $maximum = $driver === 'eleven' ? 120 : 180;
        if ($driver === 'minimax' ? $duration !== null : (!is_int($duration) || $duration < 10 || $duration > $maximum)) {
            throw EditError::invalid($driver === 'minimax' ? 'Leave duration unset for MiniMax.' : "Use 10 to {$maximum} seconds.");
        }
        if (!in_array($row['conversion'] ?? 'off', ['off', 'eleven'], true)) {
            throw EditError::invalid('Choose Off or ElevenLabs for voice conversion.');
        }
        $url = $row['url'] ?? null;
        if ($driver === 'ace') {
            if (!is_string($url) || !preg_match('~^(?:http://(?:localhost|127\.0\.0\.1|\[::1\])|https://(?:[a-z0-9.-]+|\[::1\]))(?::([0-9]{1,5}))?$~iD', $url, $match)
                || (isset($match[1]) && ((int) $match[1] < 1 || (int) $match[1] > 65535))) {
                throw EditError::invalid('Enter an ACE-Step HTTPS or loopback HTTP origin without a path.');
            }
        } elseif ($url !== null) {
            throw EditError::invalid('Cloud music endpoints are fixed.');
        }
    }
}
