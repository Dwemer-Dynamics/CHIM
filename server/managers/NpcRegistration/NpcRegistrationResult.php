<?php

/**
 * Reports the outcome of one NPC registration and builds the npc.add.result sent to the DLL.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcRegistration;

use Chim\Managers\ReferenceResolver\PluginFormId;
use Chim\Managers\ReferenceResolver\ReferenceResolution;

final class NpcRegistrationResult
{
    public const MANAGED = 'managed';
    public const REJECTED = 'rejected';
    public const FAILED = 'failed';

    // A reason used only by registration: the rid's plugin differs from the plugin the DLL sent.
    public const PLUGIN_MISMATCH = 'plugin_mismatch';
    // A reason used only by registration: the rid is the player, who is never an NPC.
    public const PLAYER_REFERENCE = 'player_reference';

    /**
     * Keeps the outcome; use managed(), rejected(), or failed() to create one.
     *
     * @param PluginFormId|null $actor The decoded rid; null for runtime (FF) actors, which have no plugin.
     * @param PluginFormId|null $template The decoded template record of a runtime actor, when sent and known.
     */
    private function __construct(
        public readonly string $status,
        public readonly ?string $reason,
        public readonly NpcRegistrationRequest $request,
        public readonly ?PluginFormId $actor,
        public readonly ?PluginFormId $base,
        public readonly ?int $characterId,
        public readonly bool $created,
        public readonly ?string $managedBy,
        public readonly bool $active = false,
        public readonly ?string $activationReason = null,
        public readonly ?PluginFormId $template = null,
        public readonly ?array $objectSettings = null,
    ) {
    }

    /**
     * Creates the result of a registered NPC, active or not.
     *
     * @param PluginFormId|null $actor The decoded rid; null for a runtime (FF) actor.
     * @param string|null $activationReason How it was activated ("policy" or "manual"), or why it is not.
     * @param PluginFormId|null $template A runtime actor's decoded template record, when known.
     * @param array{private: bool, talk_while_carried: bool}|null $objectSettings An object NPC's stored settings.
     */
    public static function managed(
        NpcRegistrationRequest $request,
        ?PluginFormId $actor,
        ?PluginFormId $base,
        int $characterId,
        bool $created,
        string $managedBy,
        bool $active,
        ?string $activationReason,
        ?PluginFormId $template = null,
        ?array $objectSettings = null
    ): self {
        return new self(
            self::MANAGED,
            null,
            $request,
            $actor,
            $base,
            $characterId,
            $created,
            $managedBy,
            $active,
            $activationReason,
            $template,
            $objectSettings
        );
    }

    /**
     * Creates the result of a request the stored data does not allow, such as an unknown plugin.
     *
     * No NPC exists, so it is inactive, and the rejection reason is also why.
     */
    public static function rejected(NpcRegistrationRequest $request, string $reason, ?ReferenceResolution $actor = null): self
    {
        return new self(self::REJECTED, $reason, $request, $actor?->formId, null, null, false, null, false, $reason);
    }

    /**
     * Creates the result of a registration that stopped because of a server error.
     */
    public static function failed(NpcRegistrationRequest $request): self
    {
        return new self(self::FAILED, null, $request, null, null, null, false, null);
    }

    /**
     * Returns the npc.add.result payload.
     *
     * rid and base_rid are the values the DLL sent, normalized, so it can
     * match the answer to its request. received_plugin is the plugin it sent,
     * unchanged; plugin and reported_plugin describe the plugin that owns the
     * rid in the manifest, so a plugin_mismatch shows both sides.
     * activation echoes the requested mode; active tells whether the NPC is
     * active now, and activation_reason how it was activated or why not.
     * template_plugin and template_formid are only set for runtime (FF)
     * actors, which have no plugin, reported_plugin, or refid. session_id
     * and request_id echo the request unchanged, at the top level, on every
     * status (managed, rejected and failed), so the DLL can drop a result of
     * another load or of an older attempt. object_settings is only set for an
     * object NPC: the private and talk_while_carried values the NPC editor
     * stored, which the DLL applies in place of its saved ones.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        $payload = [
            'type' => 'npc.add.result',
            'session_id' => $this->request->sessionId,
            'request_id' => $this->request->requestId,
            'status' => $this->status,
            'reason' => $this->reason,
            'npc' => [
                'reference_type' => 'actor',
                'rid' => $this->request->rid->value,
                'base_rid' => $this->request->baseRid?->value,
                'received_plugin' => $this->request->plugin,
                'plugin' => $this->actor?->plugin,
                'reported_plugin' => $this->actor?->reportedPlugin,
                'refid' => $this->actor?->baseId,
                'template_plugin' => $this->template?->plugin,
                'template_formid' => $this->template?->baseId,
                'base_plugin' => $this->base?->plugin,
                'base_formid' => $this->base?->baseId,
                'character_id' => $this->characterId,
                'created' => $this->created,
                'managed_by' => $this->managedBy,
                'activation' => $this->request->activation->value,
                'active' => $this->active,
                'activation_reason' => $this->activationReason,
            ],
        ];
        if ($this->objectSettings !== null) {
            $payload['npc']['object_settings'] = $this->objectSettings;
        }

        return $payload;
    }
}
