<?php

// Binds a private journal read to the game's original direct player line.
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\WorldManager\NearbyItemObservation;

final class JournalObservation {
    public const CAPABILITY = 'listener_journal_rpc';
    public const FIELD = 'listener_journal';
    public const METHOD = 'dialogue.journal.get';

    // Any original direct line the game offered the read on, keeping its exact text so plugins cannot rewrite or move it.
    public static function origin(array $input): ?array {
        $text = $input['dialogue']['text'] ?? null;
        if (($input['type'] ?? null) !== 'dialogue.request' || !is_string($text) || trim($text) === '') {
            return null;
        }
        $origin = NearbyItemObservation::origin($input);
        return $origin === null ? null : $origin + ['text' => $text];
    }

    // The explicit player ask that keeps the existing grounded journal answer.
    //
    // Ordinary possessives are only "my" and "our". The line is one anchored
    // English request of at most 100 bytes: current or active quests and
    // objectives, including "please tell me" and "what my active quests are",
    // or a direct "read" or "check" of "my" or "our quest journal" with at most
    // one leading "please" or "could you". It still means the displayed-objective
    // read. A number, a quest name, or a generic reference such as "that quest"
    // or "the quest" is not this consent.
    //
    // Later waves still own the donor narrator offer and a specific quest ID.
    // The catalog offers the action to the narrator as well as NPCs and followers;
    // this matcher only classifies a player line the route has already bound, and
    // it does not admit a narrator turn. The donor command echoes an optional ID
    // and does not read the journal. DataQuestJournal has no tracked call site,
    // and its specific-quest branch is unreachable because the default branch
    // includes "|| true", so a numbered lookup stays advertised rather than proven.
    public static function isObjectiveQuestion(array $origin): bool {
        $text = $origin['text'] ?? null;
        $possessive = '(?:my|our)';
        $status = '(?:current|active)';
        $question = '(?:please tell me )?what (?:'
            . 'is ' . $possessive . ' ' . $status . ' (?:objective|quest)'
            . '|are ' . $possessive . ' ' . $status . ' (?:objectives|quests)'
            . '|' . $possessive . ' ' . $status . ' (?:(?:objective|quest) is|(?:objectives|quests) are)'
            . ')';
        $journal = '(?:please |could you )?(?:read|check) ' . $possessive . ' quest journal';
        return is_string($text) && strlen($text) <= 100
            && preg_match('/\A(?:' . $question . '|' . $journal . ')[?.]?\z/iD', trim($text)) === 1;
    }

    // Return only bounded printable objective text. An unavailable read has no fact block.
    public static function render(array $reply, array $binding): ?string {
        $objectives = self::objectives($reply, $binding);
        if ($objectives === null) {
            return null;
        }
        [$rows, $complete] = $objectives;
        if ($rows === []) {
            return 'Current player journal: No current objectives are displayed.';
        }
        $header = $complete ? 'Current player journal objectives:' : 'Current player journal objectives (partial list):';
        return $header . "\n- " . implode("\n- ", $rows)
            . "\nUse these entries as facts about the player's current objectives. Do not invent other journal details.";
    }

    /** @return array{0: list<string>, 1: bool}|null */
    private static function objectives(array $reply, array $binding): ?array {
        foreach ($binding as $field => $value) {
            if (($reply[$field] ?? null) !== $value) {
                return null;
            }
        }
        $rows = $reply['objectives'] ?? null;
        $complete = $reply['complete'] ?? null;
        if (!is_bool($complete) || !is_array($rows) || !array_is_list($rows) || count($rows) > 10) {
            return null;
        }
        $bytes = 0;
        foreach ($rows as $row) {
            if (!is_string($row) || trim($row) === '' || strlen($row) > 512
                || preg_match('/[<>\p{C}\p{Zl}\p{Zp}]/u', $row) !== 0) {
                return null;
            }
            $bytes += strlen($row);
        }
        return $bytes > 2500 || (!$complete && $rows === []) ? null : [$rows, $complete];
    }
}
