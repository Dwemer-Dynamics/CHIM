<?php

/**
 * Reads the bundled list of who can be Jarl of each Civil War hold, for the game's watch and the World State panel.
 *
 * resources/oghma/updates/<package>/jarls.json names, per hold location, the placed actors whose base is in
 * JobJarlFaction (from a read-only xEdit dump) and the faction itself. The game reports which candidate is in the
 * faction now, which is how vanilla quests find the sitting Jarl, so the server never guesses a Civil War swap. A
 * report naming a Jarl that is not a candidate of that hold is dropped. Each hold also names its crime faction, whose
 * crime gold is the player's bounty in that hold. The parsed file is kept per process.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use InvalidArgumentException;
use RuntimeException;

final class OghmaJarls
{
    public const FORMAT = 'chim-oghma-jarls';
    public const MAX_HOLDS = 16;
    public const MAX_CANDIDATES = 8;
    private const MAX_FILE_BYTES = 65536;
    private const PLUGIN_PATTERN = '/^[^\\\\\/:*?"<>|\x00-\x1F]{1,255}\.(esm|esp|esl)$/i';
    private const FORM_ID_PATTERN = '/^[0-9A-F]{6}$/';
    private const EDITOR_ID_PATTERN = '/^[A-Za-z0-9_]{1,128}$/';

    /** @var array<string, self> Parsed files by path. */
    private static array $loaded = [];

    /**
     * @param array{plugin: string, form_id: string, editor_id: string} $faction
     * @param list<array{plugin: string, form_id: string, editor_id: string, crime_faction: array{plugin: string, form_id: string, editor_id: string},
     *     candidates: list<array{plugin: string, form_id: string, editor_id: string, name: string}>}> $holds
     */
    private function __construct(
        public readonly string $version,
        public readonly array $faction,
        public readonly array $holds,
    ) {
    }

    /**
     * Returns the parsed list of the bundled package, read once per process.
     *
     * @throws RuntimeException When the file cannot be read.
     * @throws InvalidArgumentException When it is malformed.
     */
    public static function load(string $directory = OghmaUpdateRules::BUNDLED_PACKAGE): self
    {
        $path = $directory . '/jarls.json';
        if (isset(self::$loaded[$path])) {
            return self::$loaded[$path];
        }
        $raw = @file_get_contents($path, false, null, 0, self::MAX_FILE_BYTES + 1);
        if (!is_string($raw) || strlen($raw) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('oghma_jarls_unreadable');
        }
        $document = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($document) || ($document['format'] ?? null) !== self::FORMAT || ($document['format_version'] ?? null) !== 1
            || !is_array($document['holds'] ?? null) || !array_is_list($document['holds']) || count($document['holds']) > self::MAX_HOLDS
        ) {
            throw new InvalidArgumentException('jarls.json must be a chim-oghma-jarls version 1 list of holds.');
        }
        $faction = self::form($document['faction'] ?? null, 'faction');
        $holds = [];
        foreach ($document['holds'] as $hold) {
            $form = self::form($hold, 'hold', ['candidates', 'crime_faction']);
            $form['crime_faction'] = self::form($hold['crime_faction'] ?? null, 'crime faction');
            $candidates = $hold['candidates'] ?? null;
            if (!is_array($candidates) || !array_is_list($candidates) || $candidates === [] || count($candidates) > self::MAX_CANDIDATES) {
                throw new InvalidArgumentException('Each hold must list 1 to ' . self::MAX_CANDIDATES . ' Jarl candidates.');
            }
            $form['candidates'] = array_map(static function (mixed $candidate): array {
                $checked = self::form($candidate, 'candidate', ['name']);
                $name = $candidate['name'] ?? null;
                if (!is_string($name) || $name === '' || mb_strlen($name, 'UTF-8') > 128) {
                    throw new InvalidArgumentException('A Jarl candidate needs a name.');
                }

                return $checked + ['name' => $name];
            }, $candidates);
            $holds[] = $form;
        }

        return self::$loaded[$path] = new self(substr(hash('sha256', $raw), 0, 16), $faction, $holds);
    }

    /**
     * Returns the hold with this plugin and form ID, or null.
     *
     * @return array{plugin: string, form_id: string, editor_id: string, candidates: list<array<string, string>>}|null
     */
    public function hold(string $plugin, string $formId): ?array
    {
        foreach ($this->holds as $hold) {
            if (strcasecmp($hold['plugin'], $plugin) === 0 && $hold['form_id'] === $formId) {
                return $hold;
            }
        }

        return null;
    }

    /**
     * Returns the candidate of a hold with this plugin and form ID, or null.
     *
     * @param array{candidates: list<array<string, string>>} $hold
     * @return array{plugin: string, form_id: string, editor_id: string, name: string}|null
     */
    public static function candidate(array $hold, string $plugin, string $formId): ?array
    {
        foreach ($hold['candidates'] as $candidate) {
            if (strcasecmp($candidate['plugin'], $plugin) === 0 && $candidate['form_id'] === $formId) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Checks a {plugin, form_id, editor_id} object, allowing the extra keys named.
     *
     * @param list<string> $extra
     * @return array{plugin: string, form_id: string, editor_id: string}
     */
    private static function form(mixed $form, string $what, array $extra = []): array
    {
        if (!is_array($form) || array_diff(array_keys($form), ['plugin', 'form_id', 'editor_id', ...$extra]) !== []
            || !is_string($form['plugin'] ?? null) || preg_match(self::PLUGIN_PATTERN, $form['plugin']) !== 1
            || !is_string($form['form_id'] ?? null) || preg_match(self::FORM_ID_PATTERN, $form['form_id']) !== 1 || $form['form_id'] === '000000'
            || !is_string($form['editor_id'] ?? null) || preg_match(self::EDITOR_ID_PATTERN, $form['editor_id']) !== 1
        ) {
            throw new InvalidArgumentException("A Jarl list {$what} must be a form with an editor ID.");
        }

        return ['plugin' => $form['plugin'], 'form_id' => $form['form_id'], 'editor_id' => $form['editor_id']];
    }
}
