<?php

/**
 * Remembers the plugin problems Server Plugins must show and sync must not repeat.
 *
 * Two kinds, one record per plugin id, kept in <store>/.problems.json:
 * - "game": a problem the game found in the mod folder (bad manifest, too large, bad layout, a missing game
 *   plugin, a failed upload). It shows on the plugin's card, or as a card of its own when the plugin was never
 *   installed. The game reports it in the sync request or with POST plugins/sync/problem.
 * - "server": a folder chim refused while another copy stays active. Sync answers the saved status for that
 *   folder hash instead of asking for the same upload on every launch.
 * A successful install, an uninstall, or the game listing the folder again without the problem forgets it.
 * Callers hold the sync advisory lock, so reads and writes do not race.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use DateTimeImmutable;
use DateTimeZone;

final class PluginProblems
{
    public const FROM_GAME = 'game';
    public const FROM_SERVER = 'server';

    private const FILE_NAME = '.problems.json';
    private const MAX_RECORDS = 128;

    /**
     * Keeps the plugin store folder the record file lives in.
     */
    public function __construct(private readonly string $storeDirectory)
    {
    }

    /**
     * Returns every saved problem by plugin id.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $saved = @file_get_contents($this->file());
        $records = is_string($saved) ? json_decode($saved, true) : null;

        return is_array($records) ? array_filter($records, 'is_array') : [];
    }

    /**
     * Returns one plugin's saved problem, or null.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->all()[$id] ?? null;
    }

    /**
     * Saves the problem of one plugin, replacing any earlier one.
     *
     * @param array{state: string, code: int, version: string, source: string, reason: string|null, message: string} $status
     *        The wire status the game was given for it.
     * @param string $against For a server refusal: the active copy it was refused against (see PluginSync).
     */
    public function save(string $id, string $from, string $folderHash, array $status, string $against = ''): void
    {
        $records = $this->all();
        $records[$id] = [
            'from' => $from,
            'folder_hash' => $folderHash,
            'status' => $status,
            'against' => $against,
            'at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
        ];
        // Bounded like the sync list: the oldest records go first.
        $this->write(array_slice($records, -self::MAX_RECORDS, null, true));
    }

    /**
     * Forgets the problem of each id given; unknown ids are fine.
     *
     * @param list<string> $ids
     */
    public function forget(array $ids): void
    {
        $records = $this->all();
        $kept = array_diff_key($records, array_flip($ids));
        if (count($kept) !== count($records)) {
            $this->write($kept);
        }
    }

    /**
     * Returns the problems the game reported, for the Server Plugins page.
     *
     * @return list<array{id: string, version: string, reason: string|null, message: string, at: string}>
     */
    public function gameProblems(): array
    {
        $list = [];
        foreach ($this->all() as $id => $record) {
            if (($record['from'] ?? null) !== self::FROM_GAME) {
                continue;
            }
            $status = is_array($record['status'] ?? null) ? $record['status'] : [];
            $list[] = [
                'id' => (string) $id,
                'version' => (string) ($status['version'] ?? ''),
                'reason' => isset($status['reason']) ? (string) $status['reason'] : null,
                'message' => (string) ($status['message'] ?? ''),
                'at' => (string) ($record['at'] ?? ''),
            ];
        }

        return $list;
    }

    /**
     * Writes the records whole; an empty set removes the file.
     *
     * @param array<string, array<string, mixed>> $records
     */
    private function write(array $records): void
    {
        if ($records === []) {
            @unlink($this->file());
            return;
        }
        if (!is_dir($this->storeDirectory)) {
            @mkdir($this->storeDirectory, 0775, true);
        }
        $temporary = $this->file() . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($temporary, json_encode($records, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false
            || !@rename($temporary, $this->file())) {
            @unlink($temporary);
            throw new PluginSyncException(500, 'store_unwritable', 'Cannot write to the plugin store.');
        }
    }

    /**
     * Returns the path of the record file.
     */
    private function file(): string
    {
        return rtrim($this->storeDirectory, '/\\') . '/' . self::FILE_NAME;
    }
}
