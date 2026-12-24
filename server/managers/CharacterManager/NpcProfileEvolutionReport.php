<?php

/**
 * Writes a plain-text report of how one NPC's saved biography and personality changed.
 *
 * The source is that NPC's retained profile versions plus the profile as it
 * is now. Only those two fields are sent, oldest first, and an exact repeat
 * is kept once. Settings, private notes, other profile fields and
 * core_npc_history are not read into the prompt. The call uses the
 * Recollections route, including inheritance only in Single Model Mode.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\Http\HttpTransportInterface;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Workers\TextCompletion;
use RuntimeException;

final class NpcProfileEvolutionReport
{
    public const MARKER = 'npc-profile-evolution';
    public const PATH = 'evolution-report';
    public const PURPOSE = 'npc.profile_evolution';
    // Fewer than this many distinct biography/personality snapshots cannot show a change.
    public const MIN_SNAPSHOTS = 2;
    // Each saved field is shortened to this many characters before it is compared or sent.
    public const MAX_FIELD_CHARACTERS = 2000;
    public const MAX_NAME_CHARACTERS = 200;
    // A longer reply is cut here so the answer stays within the token bound.
    public const MAX_REPORT_CHARACTERS = 16384;

    /**
     * Uses the given completion in tests. Otherwise the middle-term connector is used, with the given transport only in tests.
     */
    public function __construct(
        private readonly EntityEditor $editor,
        private readonly ConfigManager $config = new ConfigManager(),
        private readonly ?TextCompletion $completion = null,
        private readonly ?HttpTransportInterface $transport = null
    ) {
    }

    /**
     * Returns the report and how many distinct biography/personality snapshots it covers.
     *
     * The NPC row and its versions are only read. A missing connector or too
     * few snapshots fails before any provider call.
     *
     * @return array{character_id: int, report: string, version_count: int}
     * @throws NpcProfileEvolutionRefused When the connector is missing or the snapshots are too few.
     */
    public function report(int $characterId): array
    {
        $listed = $this->editor->listNpcProfileRevisions($characterId);
        $snapshots = self::compress(self::snapshots($listed));
        if (count($snapshots) < self::MIN_SNAPSHOTS) {
            throw new NpcProfileEvolutionRefused(NpcProfileEvolutionRefused::INSUFFICIENT_VERSIONS);
        }
        // The connector is resolved before the name is read, so a missing connector does not load the NPC again.
        $completion = $this->completion();
        $name = $this->name($characterId);
        try {
            $answer = $completion->complete(self::messages($name, $snapshots), false, [
                'purpose' => self::PURPOSE,
                'request_id' => "npc:{$characterId}",
            ]);
        } catch (DriverConfigurationException) {
            throw new NpcProfileEvolutionRefused(NpcProfileEvolutionRefused::NO_CONNECTOR);
        }
        $report = self::boundedReport($answer);

        return ['character_id' => $characterId, 'report' => $report, 'version_count' => count($snapshots)];
    }

    /**
     * Returns the completion to use: the one given to the constructor, or else the middle-term connector.
     *
     * An explicit Off stays off. An unset value uses the large tasks model, like the Recollections worker.
     */
    private function completion(): TextCompletion
    {
        if ($this->completion !== null) {
            return $this->completion;
        }
        $connectorId = ConfigManager::resolveTaskConnector(ConfigManager::MIDDLE_TERM_LLM_CONNECTOR_ID,
            ConfigManager::LLM_BACKGROUND_LARGE)['connector_id'];
        if ($connectorId === null) {
            throw new NpcProfileEvolutionRefused(NpcProfileEvolutionRefused::NO_CONNECTOR);
        }
        $connector = LlmConnector::findById($connectorId);
        if ($connector === null) {
            throw new NpcProfileEvolutionRefused(NpcProfileEvolutionRefused::NO_CONNECTOR);
        }

        return new NpcProfileEvolutionCompletion($connector, $this->transport);
    }

    /**
     * Reads the NPC's name for the closing instruction. Other columns are not kept.
     */
    private function name(int $characterId): string
    {
        $record = $this->editor->read('npc', [(string) $characterId]);
        $name = $record['canonical_name'] ?? '';

        return self::nameText(is_string($name) ? $name : '');
    }

    /**
     * Builds oldest-first biography and personality pairs from the retained versions and the current profile.
     *
     * @param array{versions: list<array{profile: array<string, mixed>}>, current_profile: array<string, mixed>} $listed
     * @return list<array{biography: string, personality: string}>
     */
    private static function snapshots(array $listed): array
    {
        $rows = array_reverse($listed['versions']);
        $rows[] = ['profile' => $listed['current_profile']];
        $snapshots = [];
        foreach ($rows as $row) {
            $profile = is_array($row['profile'] ?? null) ? $row['profile'] : [];
            $snapshots[] = [
                'biography' => self::fieldText($profile['npc_static_bio'] ?? null),
                'personality' => self::fieldText($profile['personality'] ?? null),
            ];
        }

        return $snapshots;
    }

    /**
     * Drops blank pairs and later exact repeats, keeping the oldest of each biography and personality pair.
     *
     * @param list<array{biography: string, personality: string}> $snapshots
     * @return list<array{biography: string, personality: string}>
     */
    private static function compress(array $snapshots): array
    {
        $kept = [];
        $seen = [];
        foreach ($snapshots as $snapshot) {
            if ($snapshot['biography'] === '' && $snapshot['personality'] === '') {
                continue;
            }
            $key = $snapshot['biography'] . "\n" . $snapshot['personality'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $kept[] = $snapshot;
        }

        return $kept;
    }

    /**
     * Builds the three messages: the instruction, the versions, and the named request.
     *
     * @param list<array{biography: string, personality: string}> $snapshots
     * @return list<array{role: string, content: string}>
     */
    private static function messages(string $name, array $snapshots): array
    {
        $blocks = [];
        foreach ($snapshots as $snapshot) {
            $blocks[] = "Biography:\n{$snapshot['biography']}\nPersonality:\n{$snapshot['personality']}";
        }

        return [
            ['role' => 'system', 'content' => "You are a character assistant. Carefully read the evolution of the character's personality and write a report."],
            ['role' => 'user', 'content' => implode("\n=====\n", $blocks)],
            ['role' => 'user', 'content' => "Write a report showing {$name}'s evolution"],
        ];
    }

    /**
     * Returns one stored field as bounded UTF-8 text, or an empty string when it is not usable text.
     */
    private static function fieldText(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $text = str_replace("\0", '', $value);
        if (!mb_check_encoding($text, 'UTF-8')) {
            return '';
        }
        $text = trim($text);
        if (mb_strlen($text, 'UTF-8') <= self::MAX_FIELD_CHARACTERS) {
            return $text;
        }

        return mb_substr($text, 0, self::MAX_FIELD_CHARACTERS, 'UTF-8');
    }

    /**
     * Returns a one-line name, or a stand-in when the stored name cannot be sent.
     */
    private static function nameText(string $name): string
    {
        $name = str_replace("\0", '', $name);
        if (!mb_check_encoding($name, 'UTF-8')) {
            return 'this character';
        }
        $name = trim(preg_replace("/[\r\n]+/", ' ', $name) ?? '');
        if ($name === '') {
            return 'this character';
        }
        if (mb_strlen($name, 'UTF-8') > self::MAX_NAME_CHARACTERS) {
            $name = mb_substr($name, 0, self::MAX_NAME_CHARACTERS, 'UTF-8');
        }

        return $name;
    }

    /**
     * Returns the model's text, shortened to the report limit, or refuses a blank answer.
     */
    private static function boundedReport(string $answer): string
    {
        $text = trim(str_replace("\0", '', $answer));
        if ($text === '' || !mb_check_encoding($text, 'UTF-8')) {
            throw new RuntimeException('The evolution report was empty.');
        }
        if (mb_strlen($text, 'UTF-8') <= self::MAX_REPORT_CHARACTERS) {
            return $text;
        }

        return mb_substr($text, 0, self::MAX_REPORT_CHARACTERS, 'UTF-8');
    }
}
