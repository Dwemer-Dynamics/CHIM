<?php

/**
 * Converts a portable NPC export into the fields a new catalog record can own.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Editor;

use Chim\Core\Entities\System\NpcProfileValues;
use InvalidArgumentException;

final class NpcCatalogImport
{
    // Leave room in the request for the name and JSON envelope around a 512 KiB file.
    public const MAX_BODY_BYTES = 513 * 1024;

    private const TEXT_FIELDS = [
        'prompt_head', 'core', 'base', 'npc_static_bio', 'oghma_knowledge_tags', 'emote_moods',
        'personality', 'occupation', 'appearance', 'speechstyle', 'voiceid', 'tags',
        'public_summary', 'public_appearance',
    ];
    private const FLAG_FIELDS = ['npc_favorite', 'lock_profile'];
    private const FILE_FIELDS = ['export_version', 'export_date', 'npc_name', 'skills', 'goals', 'chim_goals', 'creation'];

    /**
     * Validates the file and returns only native Create NPC values and review notes.
     *
     * @return array{values: array<string, mixed>, warnings: list<string>, creation: ?array}
     */
    public static function plan(array $body, ?array $catalog = null): array {
        // The chosen name is independent of the export's label and never selects an existing row.
        $name = $body['name'] ?? null;
        $document = $body['document'] ?? null;
        if (count($body) !== 2 || !is_string($name) || !is_array($document)) {
            throw EditError::invalid('Provide a name and one NPC export object.');
        }
        $name = trim($name, ' ');
        if ($name === '' || mb_strlen($name) > 255 || preg_match('/\p{Cc}/u', $name) === 1) {
            throw EditError::invalid('Enter an NPC name of 1 to 255 characters without control characters.');
        }
        if (($document['export_version'] ?? null) !== '1.0') {
            throw EditError::invalid('Choose a version 1.0 NPC export.');
        }

        $values = ['canonical_name' => $name];
        $warnings = [];
        foreach (self::TEXT_FIELDS as $field) {
            if (isset($document[$field])) {
                $values[$field] = self::text($document[$field], $field);
            }
        }
        foreach (self::FLAG_FIELDS as $field) {
            $flag = $document[$field] ?? null;
            if ($flag !== null) {
                if (!in_array($flag, [0, 1, false, true], true)) {
                    throw EditError::invalid("{$field} must be 0 or 1.");
                }
                $values[$field] = (int) $flag;
            }
        }

        // Legacy skills become backstory expertise through the same mapping as biography application.
        if (isset($document['skills'])) {
            $background = $values['npc_static_bio'] ?? null;
            $withExpertise = NpcProfileValues::withExpertise($background, self::text($document['skills'], 'skills'));
            if ($withExpertise !== $background) {
                $values['npc_static_bio'] = self::text($withExpertise, 'npc_static_bio');
                $warnings[] = 'Skills will be added to Backstory under Expertise.';
            }
        }
        $goals = self::goals($document, $warnings);
        if ($goals !== null) {
            $values['goals'] = $goals;
        }
        $omitted = array_diff(array_keys($document), self::TEXT_FIELDS, self::FLAG_FIELDS, self::FILE_FIELDS);
        if ($omitted !== []) {
            $warnings[] = 'Fields outside catalog import were skipped. These can include actor details, private data, settings and generated state.';
        }

        $creation = isset($document['creation']) ? CharacterCreation::validate($document['creation'], $catalog) : null;
        if ($creation !== null) {
            $warnings[] = 'Includes appearance, starting inventory and placement settings. Import will not spawn an actor.';
        }
        return ['values' => $values, 'warnings' => $warnings, 'creation' => $creation];
    }

    /** Validates portable text before the catalog preview can offer to store it. */
    private static function text(mixed $value, string $field): string {
        // Public-facing descriptions have smaller native limits than ordinary biography text.
        $limit = match ($field) {
            'public_summary' => 240,
            'public_appearance' => 480,
            default => 20000,
        };
        if (!is_string($value) || str_contains($value, "\0") || mb_strlen($value) > $limit) {
            throw EditError::invalid("{$field} must be text of at most {$limit} characters without NUL characters.");
        }

        return str_replace(["\r\n", "\r"], "\n", $value);
    }

    /**
     * Keeps goal text and status, using new IDs scoped to the new catalog record.
     *
     * @param list<string> $warnings
     */
    private static function goals(array $document, array &$warnings): ?array {
        // The native export carries full text and status in chim_goals, with legacy bullets as a fallback.
        $source = $document['chim_goals'] ?? $document['goals'] ?? null;
        if ($source === null) {
            return null;
        }
        $legacyText = is_string($source) && !isset($document['chim_goals']);
        if ($legacyText) {
            if (mb_strlen($source) > 20000) {
                $warnings[] = 'Free-text goals could not be converted. Add them in the NPC editor.';
                return null;
            }
            $text = trim(self::text($source, 'goals'));
            if ($text === '') {
                return null;
            }
            $lines = explode("\n", $text);
            $goals = [];
            foreach ($lines as $line) {
                if (preg_match('/\A\* (\S(?:.*\S)?)\z/u', $line, $match) !== 1 && count($lines) !== 1) {
                    $warnings[] = 'Free-text goals could not be converted. Add them in the NPC editor.';
                    return null;
                }
                $goals[] = ['text' => $match[1] ?? $line, 'status' => 'active'];
            }
            $source = $goals;
        }
        if (!is_array($source) || !array_is_list($source)) {
            throw EditError::invalid('Goals must be a list of goals or donor goal text.');
        }
        $goals = [];
        foreach ($source as $index => $goal) {
            if (!is_array($goal) || array_diff(array_keys($goal), ['id', 'text', 'status']) !== []) {
                throw EditError::invalid('Each goal must provide text and status.');
            }
            $goals[] = [
                'id' => 'import-' . ($index + 1),
                'text' => self::text($goal['text'] ?? null, 'goals'),
                'status' => $goal['status'] ?? null,
            ];
        }

        try {
            return NpcProfileValues::validateGoals($goals);
        } catch (InvalidArgumentException $error) {
            if ($legacyText) {
                $warnings[] = 'Free-text goals could not be converted. Add them in the NPC editor.';
                return null;
            }
            throw EditError::invalid($error->getMessage());
        }
    }
}
