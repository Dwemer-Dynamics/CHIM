<?php

/** Scope narrator diaries to one active game. Saves and roster mutations take the same playthrough lock. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Dao\NarratorDiaryDAO;
use Chim\Core\DbManager\Dao\PlayerDiaryDAO;
use DomainException;

final class NarratorDiary
{
    private readonly NarratorDiaryDAO $store;

    /** Bind each request to the page's original load. */
    public function __construct(private readonly string $game, private readonly string $session)
    {
        $this->store = new NarratorDiaryDAO(Database::getEntityManager()->getConnection(), $game);
    }

    /** Called inside a checkpoint mutation while the game is locked. */
    public static function target(string $game, string $session, string $token, bool $confirmed): void
    {
        (new self($game, $session))->store->target($session, $token, $confirmed);
    }

    /** The game acknowledges only a mutation it successfully applied. */
    public static function confirm(string $game, string $session, string $operation): array
    {
        $diary = new self($game, $session);
        $diary->change(function () use ($diary, $session, $operation): void {
            $diary->store->confirm($session, $operation);
        });
        return ['confirmed' => true];
    }

    /** Serialize settings and acknowledgements with native edits. */
    private function change(callable $update): void
    {
        $result = Playthrough::withActivePlaythrough($this->game, function () use ($update): void {
            PlayerDiaryDAO::checkLoaded($this->game, $this->session);
            $update();
        }, serializeDialogue: true);
        if (!array_key_exists('result', $result)) {
            throw new DomainException('no_loaded_game');
        }
    }

    /** Reject a previous load even when the same character and game time are active again. */
    public function selected(): ?array
    {
        PlayerDiaryDAO::checkLoaded($this->game, $this->session, true);
        return $this->store->selected($this->session);
    }

    /** A stale page must never grant consent to the new narrator. */
    public function enable(string $author, int $revision, bool $enabled): void
    {
        $this->change(function () use ($author, $revision, $enabled): void {
            $selected = $this->store->selected($this->session);
            if (($selected['narrator_id'] ?? null) !== $author || $selected['revision'] !== $revision) {
                throw new DomainException('stale_author');
            }
            if ($enabled !== $selected['enabled']) {
                $this->store->enable($author, $enabled);
            }
        });
    }

    /** History stays readable without a connector, opt-in or active narrator. */
    public function book(?string $author, int $offset): array
    {
        $capture = Playthrough::captureWorkerControl(function () use ($author, $offset): array {
            $selected = $this->selected();
            $active = $selected['narrator_id'] ?? null;
            $authors = array_column($this->store->authors(), 'name', 'narrator_id');
            if ($active !== null) {
                $authors = [$active => $selected['settings']['name']] + $authors;
            }
            $author ??= array_key_first($authors);
            if ($author !== null && !isset($authors[$author])) {
                throw new DomainException('stale_author');
            }
            $entries = $author === null ? [] : $this->store->entries($author, $offset);
            return [
                'active' => $active, 'authors' => (object) $authors, 'author' => $author,
                'enabled' => $selected['enabled'] ?? false, 'revision' => $selected['revision'] ?? 0,
                'entries' => array_slice($entries, 0, 10), 'more' => count($entries) > 10,
            ];
        });
        return $capture['input'];
    }

    /** Mix only the player's public spoken conversations and the bounded adventure observations. */
    public function sources(string $player): array
    {
        $lines = [];
        foreach (PlayerDiary::readSources($this->game) as $line) {
            $who = $line['kind'] === 'said' ? $player . ' to ' . $line['npc'] : $line['npc'] . ' to ' . $player;
            $line['text'] = $who . ': ' . $line['text'];
            $lines[] = $line;
        }
        foreach ($this->store->events() as $event) {
            if ($event['event_type'] === 'time.skip') {
                $hours = (float) $event['hours'];
                if ($hours <= 0 || $hours > 24 * 31) {
                    continue;
                }
                $text = $player . ($event['cause'] === 'sleep' ? ' slept' : ' waited') . " for {$hours} hours.";
            } else {
                if (!in_array($event['state'], ['displayed', 'completed', 'failed'], true) || !trim($event['objective'] ?? '')) {
                    continue;
                }
                $text = $event['quest'] . ' (' . $event['state'] . ') ' . $event['objective'];
            }
            $lines[] = ['event_id' => (int) $event['event_id'], 'gamets' => (int) $event['gamets'],
                'gametm' => (int) $event['gametm'], 'text' => $text];
        }
        // ID alone is not chronological when dialogue finishes out of order.
        usort($lines, static fn (array $a, array $b): int =>
            [$a['gamets'], $a['gametm'], $a['event_id']] <=> [$b['gamets'], $b['gametm'], $b['event_id']]);
        return array_slice($lines, -30);
    }

    /** Refuse concurrent provider work before reading the preview again. */
    public function exclusive(callable $write): array
    {
        return $this->store->exclusive($write);
    }

    /** Only new events can lead to a new entry from this narrator. */
    public function existing(string $author, int $event): bool
    {
        return $this->store->existing($author, $event);
    }

    /** The caller rechecks selection and permission under the current save lock. */
    public function publish(array $author, array $last, string $body): void
    {
        $this->store->publish($author, $last, $body);
    }
}
