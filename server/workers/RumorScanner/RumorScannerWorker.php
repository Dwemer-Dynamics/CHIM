<?php

/**
 * Scans each finished game day for rumors the instant triggers cannot see, such as the player claiming a hold.
 *
 * Once a playthrough's newest event falls on a new game day (also after a
 * sleep or wait past midnight), the newest finished day that had events is
 * scanned; after a skip of several days only that day is. The worker reads the day as a
 * compact Markdown log (player and NPC lines, notable actions, Background
 * Life fights, and the live rumors of that day and the week before; at most rumors.scanner.max_log_chars, the most
 * important kept) with the timeline control values, asks the background model
 * (llm.background.large_connector_id) once with no transaction open, and
 * writes inside PlaythroughDAO::withCurrentWorkerCapture(): a marker for the
 * day (core_oghma_rumor_scan) and each proposed rumor as pending for the rumor
 * judge, or a renewal of the live rumor it repeats ("same_as"). A quiet day gets
 * its marker with no model call. Without a background model nothing is
 * scanned. Proposals are dated at the day's last event and point at it, so a
 * load before it removes them with the marker and the day is scanned again.
 */
declare(strict_types=1);

namespace Chim\Workers\RumorScanner;

use Chim\Managers\PromptManager\PromptTokenLimits;
use Chim\Managers\PromptManager\PromptWording;
use Chim\Core\DbManager\Dao\OghmaGameplayDAO;
use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\DbManager\Dao\RumorScanDAO;
use Chim\Core\Entities\System\OghmaArticle;
use Chim\Lib\Logger;
use Chim\Lib\PlayerName;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\OghmaManager\OghmaGameplayRules;
use Chim\Managers\OghmaManager\OghmaGameplaySettings;
use Chim\Managers\OghmaManager\OghmaTopicRouter;
use Chim\Managers\OghmaManager\RumorSeverity;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Workers\LlmTextCompletion;
use Chim\Workers\TextCompletion;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use JsonException;
use RuntimeException;
use Throwable;

final class RumorScannerWorker implements WorkerInterface
{
    public const NAME = 'rumor-scanner';
    private const MAX_EVENTS = 400;
    private const MAX_FIGHTS = 20;
    private const MAX_DAY_RUMORS = 20;
    private const MAX_TEXT = 200;
    private const MAX_LINE = 240;
    private const EVERYWHERE_TOPIC = 'skyrim';
    // Actions worth a line in the log; the rest (weapons, spells, items, levers, travel) are noise. stood_up is an NPC left
    // waiting at a meetup with another NPC (ScheduleOutcome::STOOD_UP_ACTION).
    private const NOTABLE_ACTIONS = ['killed', 'died', 'crime', 'dragon_soul', 'shout', 'transform', 'reanimate', 'reanimated', 'shout_learned',
        'word_learned', 'level_up', 'stood_up'];
    // Log sections by priority: what is kept first when the day is too long.
    private const FIRST = 0;
    private const THEN = 1;
    private const LAST = 2;

    /**
     * Takes the completion to ask; null uses the background model for each run. Tests and simulations pass a scripted one.
     */
    public function __construct(private readonly ?TextCompletion $completion = null, private readonly string $templateDirectory = __DIR__ . '/templates')
    {
    }

    /**
     * Exposes the stable CLI name.
     */
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Describes the worker in one line.
     */
    public function description(): string
    {
        return 'Reads each finished game day and proposes the rumors people would spread, for the rumor judge (LLM).';
    }

    /**
     * Counts the day waiting to be scanned (0 or 1); 0 while rumors are off or no background model is set.
     */
    public function pendingUnits(): int
    {
        $settings = OghmaGameplaySettings::load();
        $playthroughId = PlaythroughDAO::findActiveId();
        if (!$settings->enabled || !$settings->rumors || !$settings->scanner || $playthroughId === null || $this->completion() === null) {
            return 0;
        }

        return RumorScanDAO::dayToScan($playthroughId) === null ? 0 : 1;
    }

    /**
     * Scans the newest finished day, if it waits: one capture of the day, at most one model call outside any
     * transaction, then one guarded write of the marker and the proposals.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $settings = OghmaGameplaySettings::load();
        if (!$settings->enabled || !$settings->rumors || !$settings->scanner) {
            return WorkerReport::idle(self::NAME, 'disabled');
        }
        $completion = $this->completion();
        if ($completion === null) {
            return WorkerReport::idle(self::NAME, 'no_connector');
        }
        $activeId = PlaythroughDAO::findActiveId();
        if ($activeId === null) {
            return WorkerReport::idle(self::NAME, 'no_active_playthrough');
        }
        $report = new WorkerReport(self::NAME);
        $captured = PlaythroughDAO::captureWorkerControl(static function (array $control): ?array {
            $playthroughId = $control['playthrough_id'];
            $day = $playthroughId === null ? null : RumorScanDAO::dayToScan($playthroughId);

            return $day === null ? null : $day + [
                'events' => RumorScanDAO::dayEvents($playthroughId, $day['day'], self::NOTABLE_ACTIONS, self::MAX_EVENTS),
                'fights' => RumorScanDAO::dayFights($playthroughId, $day['day'], self::MAX_FIGHTS),
                'rumors' => RumorScanDAO::liveRumors($playthroughId, $day['day'], self::MAX_DAY_RUMORS),
            ];
        });
        $day = $captured['input'];
        if ($captured['playthrough_id'] !== $activeId || $day === null) {
            return $report->finish($this->pendingUnits());
        }
        $log = $this->log($day, $settings->scanLogChars);
        $proposals = [];
        if ($log !== null) {
            try {
                $answer = $completion->complete([['role' => 'user', 'content' => $this->prompt($day, $log, $settings->scanRumorsPerDay)]], true,
                    ['purpose' => 'worker.' . self::NAME, 'request_id' => "day:{$day['day']}"]);
                $proposals = self::proposals($answer, array_column($day['rumors'], 'update_id'), $settings->scanRumorsPerDay);
            } catch (\Chim\Drivers\Llm\Exception\ModelDeferred) {
                return $report->deferred();
            } catch (Throwable $exception) {
                // The day stays unscanned and is asked again on the next run.
                Logger::log(Logger::WARN, 'RumorScannerWorker', 'Scanning game day ' . $day['day'] . ' failed (' . $exception::class . ').');
                $report->addFailure('day', 'scan_failed');

                return $report->finish($this->pendingUnits());
            }
        }
        // The article names are read before the write, which only holds the timeline lock for its inserts.
        $index = $proposals === [] ? [] : OghmaArticle::searchIndex();
        $outcome = PlaythroughDAO::withCurrentWorkerCapture($captured, fn (): bool => $this->publish($activeId, $day, $proposals, $index, $settings->severity));
        if ($outcome['outcome'] === PlaythroughDAO::ACCEPTED && $outcome['result'] === true) {
            $report->unitsDone++;
        }

        return $report->finish($this->pendingUnits());
    }

    /**
     * Writes the day's marker and its proposals: each a pending rumor for the judge, or a renewal of the live rumor it
     * repeats. False when another run scanned the day first.
     *
     * @param array{day: int, event_id: int, gamets: int, gametm: int} $day
     * @param list<array{text: string, place: ?string, people: list<string>, severity: string, same_as: ?int}> $proposals
     * @param list<array{topic: string, aliases: string, retrieval_phrases: string}> $index Every article's names.
     */
    private function publish(string $playthroughId, array $day, array $proposals, array $index, RumorSeverity $severityTable): bool
    {
        if (!RumorScanDAO::addMarker($playthroughId, $day['day'], $day['event_id'], count($proposals))) {
            return false;
        }
        foreach ($proposals as $number => $proposal) {
            $live = $proposal['same_as'] === null ? [] : OghmaGameplayDAO::happeningOf($playthroughId, $proposal['same_as'], $day['gamets']);
            foreach ($live as $row) {
                $severity = RumorSeverity::isSeverity($row['severity']) ? $row['severity'] : $proposal['severity'];
                OghmaGameplayDAO::addRenew($playthroughId, $row['update_id'], $row['topic'], $day['gamets'], $severityTable->expires($day['gamets'], $severity),
                    '', $day['event_id'], ['severity' => $severity, 'by' => 'scanner']);
            }
            // A repeat of a rumor gone since the model saw it has no text of its own to write.
            if ($live !== [] || $proposal['text'] === '') {
                continue;
            }
            $place = $proposal['place'] === null ? null : RumorScanDAO::placeNamed($proposal['place']);
            $topic = ($place === null ? null : OghmaTopicRouter::resolve($index, $place['name']))
                ?? ($place['hold'] ?? null ? OghmaTopicRouter::resolve($index, (string) preg_replace('/^the\s+|\s+hold$/i', '', (string) $place['hold'])) : null)
                ?? self::EVERYWHERE_TOPIC;
            OghmaGameplayDAO::addFact($playthroughId, $topic, $proposal['text'], '', $day['gamets'], $day['gametm'], $day['event_id'], null, [
                'rule' => 'daily_scan',
                'trigger' => 'daily_scan',
                'severity' => $proposal['severity'],
                'place' => $place['name'] ?? $proposal['place'],
                'people' => $proposal['people'],
                'event_key' => "s:{$day['day']}:{$number}",
                'spread' => OghmaGameplayRules::spreadPlan(OghmaGameplayRules::holdTag($place['hold'] ?? null), [], true),
            ], $severityTable->expires($day['gamets'], $proposal['severity']), OghmaGameplayDAO::STATUS_PENDING);
        }

        return true;
    }

    /**
     * Returns the day as Markdown lines, the most important kept within $maxChars and then put back in time
     * order; null for a quiet day (no line of the player, no notable action, no fight).
     *
     * @param array{events: list<array<string, mixed>>, fights: list<array<string, mixed>>} $day
     */
    private function log(array $day, int $maxChars): ?string
    {
        $items = [];
        $notable = false;
        $player = PlayerName::forDisplay();
        $names = $this->names($day['events']);
        foreach ($day['events'] as $event) {
            $payload = json_decode($event['payload'], true);
            $payload = is_array($payload) ? $payload : [];
            $characters = json_decode($event['characters_present'], true);
            $characters = is_array($characters) ? $characters : [];
            $who = static function (string $role) use ($characters, $names, $player): ?string {
                foreach ($characters as $character) {
                    if (is_array($character) && ($character['role'] ?? null) === $role) {
                        return ($character['player'] ?? false) === true ? $player : ($names[(int) ($character['character_id'] ?? 0)] ?? null);
                    }
                }

                return null;
            };
            $at = $event['place'] === null ? '' : " ({$event['place']})";
            $text = is_string($payload['text'] ?? null) ? $payload['text'] : (is_string($payload['description'] ?? null) ? $payload['description'] : '');
            $type = $event['event_type'];
            if (in_array($type, ['dialogue', 'menu_dialogue'], true) && in_array($event['dialogue_status'], [null, 'spoken'], true) && $text !== '') {
                $speaker = $who('speaker') ?? 'someone';
                $byPlayer = $speaker === $player;
                $notable = $notable || $byPlayer;
                $items[] = [$byPlayer ? self::FIRST : self::THEN, $event['gamets'], "{$speaker} to " . ($who('listener') ?? 'those nearby') . "{$at}: \"{$text}\""];
            } elseif (in_array($type, ['player.action', 'npc.action'], true) && in_array($payload['action'] ?? null, self::NOTABLE_ACTIONS, true) && $text !== '') {
                $notable = true;
                $items[] = [self::FIRST, $event['gamets'], $text . $at];
            } elseif ($type === 'bgl.conversation' && $text !== '') {
                $items[] = [self::LAST, $event['gamets'], 'Overheard' . $at . ': ' . $text];
            } elseif ($type === 'location' && $event['place'] !== null) {
                $items[] = [self::LAST, $event['gamets'], "{$player} arrives at {$event['place']}."];
            }
        }
        foreach ($day['fights'] as $fight) {
            $notable = true;
            $items[] = [self::FIRST, $fight['gamets'], "{$fight['initiator']} fought {$fight['target']} (" . ($fight['result'] ?? 'unknown') . ($fight['died'] ? ', someone died' : '') . ').'];
        }
        if (!$notable) {
            return null;
        }
        usort($items, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $kept = [];
        $size = 0;
        foreach ($items as $index => [$priority, $gamets, $line]) {
            // One line per item: a line's own breaks or headings never reach the prompt's structure.
            $line = '- ' . self::clock($gamets) . ' ' . mb_substr(self::oneLine($line), 0, self::MAX_LINE, 'UTF-8');
            if ($size + mb_strlen($line, 'UTF-8') + 1 > $maxChars) {
                break;
            }
            $size += mb_strlen($line, 'UTF-8') + 1;
            $kept[] = [$gamets, $index, $line];
        }
        sort($kept);

        return implode("\n", array_column($kept, 2));
    }

    /**
     * Fills the Markdown prompt template with the day.
     *
     * @param array{day: int, rumors: list<array{update_id: int, text: string}>} $day
     */
    private function prompt(array $day, string $log, int $max): string
    {
        $template = @file_get_contents($this->templateDirectory . '/scan.md');
        if ($template === false) {
            throw new RuntimeException('The rumor scanner template is missing.');
        }
        $rumors = array_map(static fn (array $rumor): string => "- #{$rumor['update_id']}: "
            . mb_substr(self::oneLine(str_replace(OghmaGameplayRules::PLAYER, PlayerName::forDisplay(), $rumor['text'])), 0, self::MAX_LINE, 'UTF-8'), $day['rumors']);

        return strtr(PromptWording::worker('rumor_scan', $template), [
            '{{name}}' => self::oneLine(PlayerName::forDisplay()),
            '{{date}}' => 'game day ' . $day['day'],
            '{{log}}' => $log,
            '{{rumors}}' => $rumors === [] ? '(none)' : implode("\n", $rumors),
            '{{max}}' => (string) $max,
        ]);
    }

    /**
     * Checks the model's answer: at most $max proposals, each with a short text and a severity, or a
     * same_as naming one of the live rumors it was shown. Anything else in a proposal is dropped; a broken answer throws.
     *
     * @param list<int> $known The IDs of the live rumors the model was shown; a proposal may repeat one.
     * @return list<array{text: string, place: ?string, people: list<string>, severity: string, same_as: ?int}>
     * @throws JsonException When the answer is not JSON.
     */
    private static function proposals(string $answer, array $known, int $max): array
    {
        $decoded = json_decode(trim((string) preg_replace('/\A```(?:json)?\s*|\s*```\z/i', '', trim($answer))), true, 8, JSON_THROW_ON_ERROR);
        $list = is_array($decoded) && is_array($decoded['rumors'] ?? null) ? $decoded['rumors'] : [];
        $proposals = [];
        $player = PlayerName::forDisplay();
        foreach (array_slice(array_values(array_filter($list, 'is_array')), 0, $max) as $item) {
            $sameAs = is_int($item['same_as'] ?? null) && in_array($item['same_as'], $known, true) ? $item['same_as'] : null;
            $text = is_string($item['text'] ?? null) ? trim(str_replace($player, OghmaGameplayRules::PLAYER, $item['text'])) : '';
            if ($sameAs === null && ($text === '' || mb_strlen($text, 'UTF-8') > self::MAX_TEXT)) {
                continue;
            }
            $proposals[] = [
                'text' => $text,
                'place' => is_string($item['place'] ?? null) && trim($item['place']) !== '' ? mb_substr(trim($item['place']), 0, 100, 'UTF-8') : null,
                'people' => array_values(array_slice(array_filter(is_array($item['people'] ?? null) ? $item['people'] : [], 'is_string'), 0, 5)),
                'severity' => RumorSeverity::isSeverity($item['severity'] ?? null) ? $item['severity'] : RumorSeverity::NOTABLE,
                'same_as' => $sameAs,
            ];
        }

        return $proposals;
    }

    /**
     * Returns the names of the NPCs the day's events list, by character ID.
     *
     * @param list<array<string, mixed>> $events
     * @return array<int, string>
     */
    private function names(array $events): array
    {
        $ids = [];
        foreach ($events as $event) {
            foreach (json_decode($event['characters_present'], true) ?: [] as $character) {
                if (is_array($character) && is_int($character['character_id'] ?? null)) {
                    $ids[] = $character['character_id'];
                }
            }
        }

        return array_map(static fn (array $npc): string => $npc['name'], OghmaGameplayDAO::npcs($ids));
    }

    /**
     * Returns a text on one line: runs of white space, line breaks included, become one space.
     */
    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Returns a game time's hour of the day, as [hh:mm].
     */
    private static function clock(int $gamets): string
    {
        $minutes = intdiv(($gamets % WorldManager::GAMETS_PER_DAY) * 1440, WorldManager::GAMETS_PER_DAY);

        return sprintf('[%02d:%02d]', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * Returns the completion to ask: the given one, or the background model's; null when none is set.
     */
    private function completion(): ?TextCompletion
    {
        if ($this->completion !== null) {
            return $this->completion;
        }
        $connectorId = ConfigManager::resolveTaskConnector(null, ConfigManager::LLM_BACKGROUND_LARGE)['connector_id'];

        return $connectorId === null ? null : new LlmTextCompletion($connectorId, ['max_tokens' => PromptTokenLimits::get('rumor_scan')]);
    }
}
