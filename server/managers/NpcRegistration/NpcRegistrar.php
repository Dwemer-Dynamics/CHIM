<?php

/**
 * Registers an NPC met in the game and pushes the result to the DLL over WebSocket.
 *
 * The actor reference (rid) decides the NPC: an already registered reference
 * keeps its character_id, and a new one gets a new NPC. Stored values are
 * never overwritten; only empty actor fields are filled in. There are two
 * exceptions. Activation follows client discovery and explicit key choices. A
 * registered plugin NPC that arrives under another name takes that name, with
 * or without npc.previous_name, because mods such as RealNames Extended can
 * give the same reference a new name on every load. The activation is kept in core_npc.metadata, so loading an
 * older save restores it like the rest of the NPC. The result is
 * sent directly through notify-server and is not stored. It echoes the
 * request's session_id and request_id, so the DLL keeps only the result of
 * its latest attempt in its current load; the server keeps no receipt and
 * does not deduplicate attempts.
 *
 * The factions npc.add reports replace the stored ones on every registration
 * (NpcFactions), and a new NPC's profile rules may match them.
 *
 * Actors created while the game runs (FF rid) have no plugin. They are
 * stored in core_npc_actor with an empty plugin and the full rid, and since
 * the game reuses such FormIDs, a link whose name differs from the request's
 * moves to a new NPC created for the rid.
 *
 * npc.kind "object" registers a world object the player turned into an NPC
 * through the same identity: core_npc keyed by its core_npc_actor link (the
 * object's plugin and refid, or its full FF rid). Such an NPC is marked
 * metadata.kind "object", keeps the player's biography, never joins
 * Background Life, gets one fill of missing profile fields and one random voice the
 * first time, never a race or gender voice.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcRegistration;

use Chim\Core\Entities\System\Npc;
use Chim\Core\DbManager\Dao\NpcDAO;
use Chim\Core\DbManager\Dao\SoulgazeImageDAO;
use Chim\Core\Entities\System\NpcActor;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Lib\Logger;
use Chim\Managers\CharacterManager\NpcVoice;
use Chim\Managers\FactionManager\NpcFactions;
use Chim\Managers\MessageHandler\Notification\HttpMessageNotifier;
use Chim\Managers\MessageHandler\Notification\MessageNotifierInterface;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\PluginFormId;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Managers\ReferenceResolver\ReferenceResolution;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Managers\ReferenceResolver\UnresolvedReason;
use Chim\Managers\TtsStudio\StudioFallbackOverrides;
use Throwable;

final class NpcRegistrar
{
    private const LOG_CLASSIFIER = 'NpcRegistration';
    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';

    /**
     * Uses the given resolver, policy and notifier; tests pass fakes here.
     */
    public function __construct(
        private readonly RuntimeReferenceResolver $resolver,
        private readonly NpcManagementPolicy $policy,
        private readonly MessageNotifierInterface $notifier,
    ) {
    }

    /**
     * Creates a registrar that notifies the notify-server set in config/config.inc.php.
     */
    public static function createDefault(): self
    {
        return new self(
            RuntimeReferenceResolver::createDefault(),
            new NpcManagementPolicy(),
            HttpMessageNotifier::fromConfig(require self::CONFIG_FILE)
        );
    }

    /**
     * Pushes an object NPC's settings the NPC editor changed to the game at once.
     *
     * The DLL applies {"type": "npc.settings", "character_id": id, "object_settings": {...}} to its saved object NPC.
     * A game that is not connected, or a notify-server that is down, only logs: the next registration result
     * carries the same values.
     *
     * @param array{private: bool, talk_while_carried: bool} $settings
     */
    public static function pushObjectSettings(int $characterId, array $settings): void
    {
        try {
            HttpMessageNotifier::fromConfig(require self::CONFIG_FILE)->push(
                ['type' => 'npc.settings', 'character_id' => $characterId, 'object_settings' => $settings]
            );
        } catch (Throwable $exception) {
            Logger::log(Logger::INFO, self::LOG_CLASSIFIER, sprintf(
                'Settings of object NPC %d not pushed to the game: %s',
                $characterId,
                $exception->getMessage()
            ));
        }
    }

    /**
     * Registers the NPC, pushes the result to the DLL, and returns it.
     *
     * An unexpected error still produces a "failed" result that is pushed, so
     * the DLL gets an answer whenever the server can still give one. A failed
     * push is only logged: the registration itself is already stored.
     */
    public function register(NpcRegistrationRequest $request): NpcRegistrationResult
    {
        try {
            $result = $this->registerWithoutNotifying($request);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, self::LOG_CLASSIFIER, sprintf(
                'Registering %s failed: %s',
                $request->rid->value,
                $exception->getMessage()
            ));
            $result = NpcRegistrationResult::failed($request);
        }

        $payload = $result->toPayload();
        // The DLL renders a headshot once for a managed NPC without a portrait; a failed read only means it asks again.
        if ($result->status === NpcRegistrationResult::MANAGED && $result->characterId !== null) {
            try {
                $payload['npc']['portrait_image_id'] = SoulgazeImageDAO::portraitsOf([$result->characterId])[$result->characterId] ?? null;
            } catch (Throwable) {
                $payload['npc']['portrait_image_id'] = null;
            }
        }
        $clients = $this->push($payload, $request);

        Logger::log(Logger::INFO, self::LOG_CLASSIFIER, [
            'rid' => $request->rid->value,
            'session_id' => $request->sessionId,
            'request_id' => $request->requestId,
            'base_rid' => $request->baseRid?->value,
            'voice_id' => $request->voiceId,
            'voice_type_rid' => $request->voiceTypeRid?->value,
            'received_plugin' => $request->plugin,
            'plugin' => $result->actor?->plugin,
            'template_rid' => $request->templateRid?->value,
            'previous_name' => $request->previousName,
            'status' => $result->status,
            'reason' => $result->reason,
            'character_id' => $result->characterId,
            'created' => $result->created,
            'managed_by' => $result->managedBy,
            'activation' => $request->activation->value,
            'active' => $result->active,
            'activation_reason' => $result->activationReason,
            'clients' => $clients,
        ]);

        return $result;
    }

    /**
     * Pushes a result to the DLL and returns how many clients got it; a failed push is only logged.
     *
     * @param array<string, mixed> $payload
     */
    private function push(array $payload, NpcRegistrationRequest $request): int
    {
        try {
            return $this->notifier->push($payload);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, self::LOG_CLASSIFIER, sprintf(
                'The result for %s could not be sent: %s',
                $request->rid->value,
                $exception->getMessage()
            ));

            return 0;
        }
    }

    /**
     * Finds or creates the NPC for the actor reference and decides who manages it and whether it is active.
     *
     * The player is refused before anything is looked up: it is not an NPC.
     */
    private function registerWithoutNotifying(NpcRegistrationRequest $request): NpcRegistrationResult
    {
        if ($request->rid->isPlayer()) {
            return NpcRegistrationResult::rejected($request, NpcRegistrationResult::PLAYER_REFERENCE);
        }
        if ($request->rid->isRuntime() && $request->objectCharacterId === null) {
            return $this->registerRuntimeActor($request);
        }
        $actor = $this->resolver->resolve(ActorReferenceResolver::REFERENCE_TYPE, $request->rid->value);
        // Saved objects must still own their reference. Never resurrect a deleted character on load.
        if ($request->objectCharacterId !== null && ($actor->reason === UnresolvedReason::UnknownReference ||
            ($actor->isResolved() && ((int) $actor->stableId !== $request->objectCharacterId || !Npc::isObject($request->objectCharacterId))))) {
            return NpcRegistrationResult::rejected($request, 'object_removed', $actor);
        }
        if ($request->rid->isRuntime()) {
            return $this->registerRuntimeActor($request);
        }
        if (!in_array($actor->reason, [null, UnresolvedReason::UnknownReference], true)) {
            return NpcRegistrationResult::rejected($request, $actor->reason->value, $actor);
        }

        // Both remaining outcomes carry the decoded plugin and refid.
        $formId = $actor->formId;
        if (LoadOrderSynchronizer::canonicalName($request->plugin ?? '') !== $formId->plugin) {
            return NpcRegistrationResult::rejected($request, NpcRegistrationResult::PLUGIN_MISMATCH, $actor);
        }

        return $this->enrollPlacedActor($request, $actor, $formId);
    }

    /**
     * Creates or updates the NPC of a placed actor whose plugin was checked.
     */
    private function enrollPlacedActor(
        NpcRegistrationRequest $request,
        ReferenceResolution $actor,
        PluginFormId $formId
    ): NpcRegistrationResult {
        // A base record that cannot be decoded, such as a leveled actor's FF base, is simply not stored.
        $base = $request->baseRid === null ? null : $this->resolver->decode($request->baseRid->value);
        $factions = NpcFactions::prepare($request->factions, $this->resolver);

        if ($actor->isResolved()) {
            $registration = ['character_id' => (int) $actor->stableId, 'created' => false];
            $this->applyGameName($registration['character_id'], $request, $formId);
        } else {
            $registration = Npc::registerActor(
                $request->gamets,
                $request->name,
                $formId->plugin,
                $formId->baseId,
                $request->race,
                $request->gender,
                $request->actorClass,
                $base?->plugin,
                $base?->baseId,
                $factions['matchKeys'] ?? []
            );
        }
        if (!$registration['created']) {
            $this->fillMissingDescription($request, $formId, $base);
        }
        NpcFactions::store($registration['character_id'], $factions);
        // A new NPC has no voice yet, so the same fill rule stores it on creation too.
        Npc::fillMissingVoice($registration['character_id'], $request->voiceId);
        if ($request->isObject) {
            $this->markObject($registration['character_id'], $registration['created'], $request);
        }
        // Essential is game state a quest can change, so each registration that says it replaces the stored flag.
        if ($request->essential !== null) {
            NpcActor::setEssential($formId->plugin, $formId->baseId, $request->essential);
        }
        if ($request->vampire !== null) {
            NpcActor::setVampire($formId->plugin, $formId->baseId, $request->vampire);
        }
        $activation = $this->activate($registration['character_id'], $actor, $request);

        return NpcRegistrationResult::managed(
            $request,
            $formId,
            $base,
            $registration['character_id'],
            $registration['created'],
            $this->policy->managerFor($actor, $request),
            $activation['active'],
            $activation['reason'],
            objectSettings: $request->isObject ? Npc::objectSettings($registration['character_id']) : null
        );
    }

    /**
     * Finds or creates the NPC of an actor created while the game runs.
     *
     * The template (nearest base record from a plugin) is cross-checked like
     * rid and plugin when both template_rid and template_plugin are sent; a
     * template that no loaded plugin owns is simply not stored.
     */
    private function registerRuntimeActor(NpcRegistrationRequest $request): NpcRegistrationResult
    {
        $template = $request->templateRid === null ? null : $this->resolver->decode($request->templateRid->value);
        if (
            $template !== null
            && $request->templatePlugin !== null
            && LoadOrderSynchronizer::canonicalName($request->templatePlugin) !== $template->plugin
        ) {
            return NpcRegistrationResult::rejected($request, NpcRegistrationResult::PLUGIN_MISMATCH);
        }
        $base = $request->baseRid === null ? null : $this->resolver->decode($request->baseRid->value);
        $factions = NpcFactions::prepare($request->factions, $this->resolver);

        // Created characters already have a profile. Never select biography or voice from a face donor.
        if ($request->creationKey !== null) {
            if ($base === null || $base->plugin === '') {
                return NpcRegistrationResult::rejected($request, NpcRegistrationResult::PLUGIN_MISMATCH);
            }
            $characterId = NpcDAO::bindCreatedActor($request, $base->baseId, $base->plugin);
            NpcFactions::store($characterId, $factions);
            if ($request->essential !== null) {
                NpcActor::setEssential(NpcActor::RUNTIME_PLUGIN, $request->rid->value, $request->essential);
            }
            if ($request->vampire !== null) {
                NpcActor::setVampire(NpcActor::RUNTIME_PLUGIN, $request->rid->value, $request->vampire);
            }
            $actor = $this->resolver->resolve(ActorReferenceResolver::REFERENCE_TYPE, $request->rid->value);
            $activation = $this->activate($characterId, $actor, $request);
            return NpcRegistrationResult::managed($request, null, $base, $characterId, false,
                $this->policy->managerFor($actor, $request), $activation['active'], $activation['reason'], null);
        }
        $registration = Npc::registerRuntimeActor(
            $request->gamets,
            $request->name,
            $request->rid->value,
            $request->race,
            $request->gender,
            $request->actorClass,
            $base?->plugin,
            $base?->baseId,
            $template?->plugin,
            $template?->baseId,
            $factions['matchKeys'] ?? []
        );
        NpcFactions::store($registration['character_id'], $factions);
        if ($registration['replaced_character_id'] !== null) {
            Logger::log(Logger::INFO, self::LOG_CLASSIFIER, sprintf(
                'Runtime actor %s now belongs to "%s"; it was NPC %d before the game reused the FormID.',
                $request->rid->value,
                $request->name,
                $registration['replaced_character_id']
            ));
        }
        if (!$registration['created']) {
            NpcActor::fillMissingDescription(
                NpcActor::RUNTIME_PLUGIN,
                $request->rid->value,
                $request->race,
                $request->gender,
                $request->actorClass,
                $base?->plugin,
                $base?->baseId,
                $template?->plugin,
                $template?->baseId
            );
        }
        Npc::fillMissingVoice($registration['character_id'], $request->voiceId);
        if ($request->isObject) {
            $this->markObject($registration['character_id'], $registration['created'], $request);
        }
        if ($request->essential !== null) {
            NpcActor::setEssential(NpcActor::RUNTIME_PLUGIN, $request->rid->value, $request->essential);
        }
        if ($request->vampire !== null) {
            NpcActor::setVampire(NpcActor::RUNTIME_PLUGIN, $request->rid->value, $request->vampire);
        }

        $actor = $this->resolver->resolve(ActorReferenceResolver::REFERENCE_TYPE, $request->rid->value);
        $activation = $this->activate($registration['character_id'], $actor, $request);

        return NpcRegistrationResult::managed(
            $request,
            null,
            $base,
            $registration['character_id'],
            $registration['created'],
            $this->policy->managerFor($actor, $request),
            $activation['active'],
            $activation['reason'],
            $template,
            $request->isObject ? Npc::objectSettings($registration['character_id']) : null
        );
    }

    /**
     * Activates the NPC when the player asked for it or the policy allows it, and returns its activation.
     *
     * Key choices survive later discovery. Resolve both under the metadata row lock.
     * @return array{active: bool, reason: string|null}
     */
    private function activate(int $characterId, ReferenceResolution $actor, NpcRegistrationRequest $request): array
    {
        if ($request->activation === NpcActivation::ManualOff) {
            return Npc::activate($characterId, NpcActivation::ManualOff->value, false);
        }
        if ($request->activation === NpcActivation::Manual) {
            return Npc::activate($characterId, NpcManagementPolicy::ACTIVATED_MANUALLY);
        }

        $inactiveReason = $this->policy->inactiveReasonFor($actor, $request);
        if ($inactiveReason === null) {
            return Npc::activate($characterId, NpcManagementPolicy::ACTIVATED_BY_POLICY);
        }
        if ($request->activation === NpcActivation::Inactive) {
            return Npc::activate($characterId, $inactiveReason, false);
        }
        $stored = Npc::findActivation($characterId);

        return $stored['active'] ? $stored : ['active' => false, 'reason' => $inactiveReason];
    }

    /**
     * Gives a registered NPC the name the game shows for it now, keeping its character_id and history.
     *
     * The DLL is the source of truth for the visible name, so the new name
     * is applied whether or not the request says what the old one was. When
     * it names another old name than the stored one, that is logged as a
     * warning. Names in prompts are read from the NPC when they are built,
     * so they follow the rename.
     */
    private function applyGameName(int $characterId, NpcRegistrationRequest $request, PluginFormId $formId): void
    {
        if (Npc::findByCharacterId($characterId)?->getCanonicalName() === $request->name) {
            return;
        }
        $storedName = Npc::rename($characterId, $formId->plugin, $formId->baseId, $request->name);
        if ($storedName === null) {
            return;
        }
        if ($request->previousName !== null && $storedName !== $request->previousName) {
            Logger::log(Logger::INFO, self::LOG_CLASSIFIER, sprintf(
                'Warning: %s was renamed from "%s" to "%s", but the stored name was "%s"; the new name was applied.',
                $request->rid->value,
                $request->previousName,
                $request->name,
                $storedName
            ));

            return;
        }
        Logger::log(Logger::INFO, self::LOG_CLASSIFIER, sprintf(
            'NPC %d (%s) renamed from "%s" to "%s".',
            $characterId,
            $request->rid->value,
            $storedName,
            $request->name
        ));
    }

    /**
     * Marks an object NPC and gives it a random voice when it has none yet.
     *
     * The voice is chosen once: later registrations keep the stored one, so the
     * object always sounds the same and is never voiced by race or gender. A
     * voice the player picked arrives as voice_id and is stored first, so no
     * random one is drawn for it.
     */
    private function markObject(int $characterId, bool $created, NpcRegistrationRequest $request): void
    {
        $voiceId = Npc::findVoiceId($characterId) === null ? $this->randomObjectVoice($characterId) : null;
        Npc::markObject($characterId, $request->bio, $voiceId, $created, $request->isPrivate);
    }

    /**
     * Picks a random game voice the NPC's TTS connector speaks, or any game voice when none can be confirmed.
     *
     * The candidates are the game voice names of the race voice table; only the
     * connector's own voice map and local samples are read, never the provider.
     */
    private function randomObjectVoice(int $characterId): string
    {
        $voices = [];
        foreach (StudioFallbackOverrides::RACES as $definition) {
            $voices[$definition['male']] = true;
            $voices[$definition['female']] = true;
        }
        $voices = array_keys($voices);
        try {
            $connectorId = NpcVoice::connectorId($characterId);
            if ($connectorId !== null) {
                $tts = TTSWrapper::fromConnectorId($connectorId);
                $spoken = array_values(array_filter($voices, static fn (string $voice): bool => $tts->speaksGameVoice($voice)));
                $voices = $spoken !== [] ? $spoken : $voices;
            }
        } catch (Throwable $exception) {
            Logger::log(Logger::INFO, self::LOG_CLASSIFIER, sprintf(
                'The voices of NPC %d could not be read (%s); any game voice may be chosen.',
                $characterId,
                $exception->getMessage()
            ));
        }

        return $voices[random_int(0, count($voices) - 1)];
    }

    /**
     * Fills the existing actor's empty fields from the request, never changing stored values.
     */
    private function fillMissingDescription(NpcRegistrationRequest $request, PluginFormId $formId, ?PluginFormId $base): void
    {
        NpcActor::fillMissingDescription(
            $formId->plugin,
            $formId->baseId,
            $request->race,
            $request->gender,
            $request->actorClass,
            $base?->plugin,
            $base?->baseId
        );
    }
}
