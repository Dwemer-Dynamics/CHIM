<?php

/**
 * Enrols the game's targeted NPC in Background Life and sets its per-NPC rules, for the in-game dashboard.
 *
 * The roster and the rules stay what they already are: the NPC's own bgl.*
 * settings in core_npc.metadata. Each change goes through the NPC editor's
 * one-key settings write (EntityEditor::updateSetting), so the same scope,
 * value, row-lock and revision checks apply as in the browser. Turning a
 * rule off stores an explicit false, never "inherit", so automatic
 * enrollment never puts back an NPC the player took off.
 *
 * Only the active playthrough's current load session may write. The
 * session check, the actor lookup and every write share one transaction
 * under the active-playthrough lock, so a save or load cannot slip in
 * between, and a refused rule leaves every rule of the request unchanged.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Managers\ReferenceResolver\UnresolvedReason;

final class BglNpcRules
{
    public const TYPE = BglNpcRulesRequest::TYPE;

    // The outcome of an accepted request; every other outcome is a fixed error token.
    public const ACCEPTED = 'accepted';

    // The editor entity whose settings hold the rules.
    private const NPC_ENTITY = 'npc';

    /**
     * Uses the given editor, actor lookup and settings reader.
     */
    public function __construct(
        private readonly EntityEditor $editor,
        private readonly RuntimeReferenceResolver $references,
        private readonly ConfigManager $config,
    ) {
    }

    /**
     * Creates the service on the shared database set up by Database::boot().
     */
    public static function createDefault(): self
    {
        return new self(EntityEditor::createDefault(), RuntimeReferenceResolver::createDefault(), new ConfigManager());
    }

    /**
     * Applies the request's rules to the targeted NPC and returns its rules afterwards, or a refusal token.
     *
     * Outcomes other than accepted: inactive_playthrough, inactive_session,
     * unknown_actor, ambiguous_actor, and conflict when the NPC's settings
     * changed under the write or are stored in a shape the editor will not
     * edit. Nothing is written for any refusal.
     *
     * @return array{outcome: string, body?: array<string, mixed>}
     */
    public function apply(BglNpcRulesRequest $request): array
    {
        try {
            $fenced = Playthrough::withActivePlaythrough(
                $request->playthroughId,
                fn (): array => $this->applyInCurrentLoad($request)
            );
        } catch (EditError $error) {
            // The transaction is rolled back. Only the status is logged; the message may hold stored text.
            Logger::log(Logger::INFO, 'BglApi', 'bgl_npc_rules_refused (' . $error->getStatus() . ')');
            if ($error->getStatus() === 404) {
                return ['outcome' => 'unknown_actor'];
            }
            if ($error->getStatus() === 409) {
                return ['outcome' => 'conflict'];
            }
            throw $error;
        }
        if ($fenced['outcome'] !== Playthrough::ACCEPTED) {
            return ['outcome' => 'inactive_playthrough'];
        }

        return $fenced['result'];
    }

    /**
     * Checks the load session, finds the NPC, writes the rules that differ, and reads the NPC's rules back.
     *
     * Runs inside the active-playthrough transaction. A rule whose own stored
     * value already matches is not written again.
     *
     * @return array{outcome: string, body?: array<string, mixed>}
     */
    private function applyInCurrentLoad(BglNpcRulesRequest $request): array
    {
        if (!Playthrough::companionCommentSessionMatches($request->playthroughId, $request->sessionId)) {
            return ['outcome' => 'inactive_session'];
        }
        $actor = $this->references->resolve(ActorReferenceResolver::REFERENCE_TYPE, $request->rid);
        if ($actor->reason === UnresolvedReason::AmbiguousReference) {
            return ['outcome' => 'ambiguous_actor'];
        }
        if (!$actor->isResolved() || !is_int($actor->stableId)) {
            return ['outcome' => 'unknown_actor'];
        }
        $characterId = $actor->stableId;
        $key = [(string) $characterId];
        $metadata = $this->editor->read(self::NPC_ENTITY, $key)['metadata'] ?? null;
        $stored = is_array($metadata) ? $metadata : null;

        $changed = [];
        foreach ($request->rules as $rule => $value) {
            $setting = BglNpcRulesRequest::settingOf($rule);
            $override = $this->config->overrideStatus($setting, $stored);
            if ($override['present'] && $override['valid'] && $override['value'] === $value) {
                continue;
            }
            // Each key's revision depends on that key alone, so earlier writes of this request keep it current.
            $this->editor->updateSetting(self::NPC_ENTITY, $key, $setting, [
                'present' => true,
                'value' => $value,
                'expected' => $override['revision'],
            ]);
            $changed[] = $rule;
        }
        if ($changed !== []) {
            Logger::log(Logger::INFO, 'BglApi', ['bgl_npc_rules_changed' => ['character_id' => $characterId, 'rules' => $changed]]);
        }

        return ['outcome' => self::ACCEPTED, 'body' => [
            'type' => self::TYPE,
            'playthrough_id' => $request->playthroughId,
            'character_id' => $characterId,
            'changed' => $changed,
            'rules' => $this->currentRules($characterId),
        ]];
    }

    /**
     * Returns the value each rule has for the NPC now, from one fresh read: its own, else inherited, else the default.
     *
     * @return array<string, mixed>
     */
    private function currentRules(int $characterId): array
    {
        $values = $this->config->valuesForCharacterNow($characterId, ...array_values(BglNpcRulesRequest::RULES));
        $rules = [];
        foreach (BglNpcRulesRequest::RULES as $rule => $setting) {
            $rules[$rule] = $values[$setting] ?? null;
        }

        return $rules;
    }
}
