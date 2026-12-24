<?php

/**
 * Turns runtime IDs sent by the DLL into stable references using the active load order.
 *
 * The runtime ID is decoded into a plugin and local FormID here, the same way
 * for every reference type. Looking that pair up is left to the resolver
 * registered for the type, so new types such as locations or objects are added
 * by registering a resolver, not by changing this class. Object NPCs (npc.add
 * kind "object") are a deliberate exception: they resolve as actors, through
 * core_npc_actor, so every NPC feature finds them (NpcRegistration README §6).
 *
 * Runtime IDs created while the game runs (FF prefix) have no plugin. They go
 * to the type's RuntimeFormResolver, which looks up the full FormID: the
 * database holds a single playthrough.
 */
declare(strict_types=1);

namespace Chim\Managers\ReferenceResolver;

use Chim\Core\Entities\System\GameFile;
use Chim\Lib\Logger;
use Chim\Managers\LocationManager\LocationReferenceResolver;
use InvalidArgumentException;

final class RuntimeReferenceResolver
{
    private const LOG_CLASSIFIER = 'ReferenceResolver';

    /** @var array<string, ReferenceTypeResolver> */
    private array $resolvers = [];

    /**
     * Registers the resolver for each reference type.
     *
     * @param array<int, ReferenceTypeResolver> $resolvers
     * @throws InvalidArgumentException When two resolvers claim the same type.
     */
    public function __construct(array $resolvers)
    {
        foreach ($resolvers as $resolver) {
            $type = $resolver->referenceType();
            if (isset($this->resolvers[$type])) {
                throw new InvalidArgumentException("A resolver for '{$type}' references is already registered.");
            }
            $this->resolvers[$type] = $resolver;
        }
    }

    /**
     * Creates a resolver with every reference type the application currently supports.
     */
    public static function createDefault(): self
    {
        return new self([new ActorReferenceResolver(), new LocationReferenceResolver()]);
    }

    /**
     * Resolves one runtime ID of the given type and logs the outcome.
     *
     * Every failure is returned as an unresolved result with a reason; nothing
     * here invents a stable ID or guesses between several matches.
     *
     * @param string|null $requestId Included in the log to connect the outcome to its request.
     */
    public function resolve(string $referenceType, mixed $rid, ?string $requestId = null): ReferenceResolution
    {
        $resolution = $this->resolveWithoutLogging($referenceType, $rid);
        $this->logResolution($resolution, $requestId);

        return $resolution;
    }

    /**
     * Validates the input, decodes the runtime ID, and hands it to the type's resolver.
     */
    private function resolveWithoutLogging(string $referenceType, mixed $rid): ReferenceResolution
    {
        $receivedRid = is_string($rid) ? $rid : '';
        $resolver = $this->resolvers[$referenceType] ?? null;
        if ($resolver === null) {
            return ReferenceResolution::unresolved(
                $referenceType,
                $receivedRid,
                UnresolvedReason::UnsupportedReferenceType
            );
        }

        $runtimeId = RuntimeId::tryParse($rid);
        if ($runtimeId === null) {
            return ReferenceResolution::unresolved($referenceType, $receivedRid, UnresolvedReason::InvalidRid);
        }
        if ($runtimeId->isRuntime()) {
            return $this->resolveRuntime($resolver, $runtimeId);
        }

        $formId = $this->decodeRuntimeId($runtimeId);
        if ($formId instanceof UnresolvedReason) {
            return ReferenceResolution::unresolved($referenceType, $runtimeId->value, $formId);
        }

        return $resolver->resolve($formId);
    }

    /**
     * Hands a runtime (FF) rid to the type's runtime resolver.
     *
     * A type that cannot have runtime forms keeps the old answer: no loaded
     * plugin owns the prefix.
     */
    private function resolveRuntime(ReferenceTypeResolver $resolver, RuntimeId $runtimeId): ReferenceResolution
    {
        if (!$resolver instanceof RuntimeFormResolver) {
            return ReferenceResolution::unresolved($resolver->referenceType(), $runtimeId->value, UnresolvedReason::UnknownPluginPrefix);
        }

        return $resolver->resolveRuntime($runtimeId);
    }

    /**
     * Matches a runtime ID to its loaded plugin without looking up any reference type.
     *
     * Used for FormIDs that are only recorded, such as an actor's base NPC
     * record. Returns null when the ID is invalid or no single loaded plugin owns it.
     */
    public function decode(mixed $rid): ?PluginFormId
    {
        $runtimeId = RuntimeId::tryParse($rid);
        if ($runtimeId === null) {
            return null;
        }
        $formId = $this->decodeRuntimeId($runtimeId);

        return $formId instanceof PluginFormId ? $formId : null;
    }

    /**
     * Finds the one loaded plugin that owns the runtime ID's prefix, or says why there is none.
     */
    private function decodeRuntimeId(RuntimeId $runtimeId): PluginFormId|UnresolvedReason
    {
        // Only a plugin of the matching layout may own the prefix, and exactly one must.
        $plugins = array_values(array_filter(
            GameFile::findByFormidPrefix($runtimeId->pluginPrefix()),
            static fn (GameFile $plugin): bool => $plugin->isLight() === $runtimeId->isLight()
        ));
        if ($plugins === []) {
            return UnresolvedReason::UnknownPluginPrefix;
        }
        if (count($plugins) > 1) {
            return UnresolvedReason::AmbiguousReference;
        }

        return new PluginFormId(
            $runtimeId,
            $plugins[0]->getCanonicalName(),
            $plugins[0]->getReportedName(),
            $runtimeId->localFormId(),
            $plugins[0]->isLight()
        );
    }

    /**
     * Logs the reference type, rid, plugin or prefix, and request ID, but never the request payload.
     *
     * An actor not registered yet is normal (npc.add looks it up before
     * creating it, and the player is never an NPC), so it is logged at DEBUG
     * like a success. Other failures point at a real problem and stay at INFO.
     */
    private function logResolution(ReferenceResolution $resolution, ?string $requestId): void
    {
        $context = [
            'request_id' => $requestId,
            'reference_type' => $resolution->referenceType,
            'rid' => $resolution->rid,
            'plugin' => $resolution->formId?->plugin,
            'prefix' => RuntimeId::tryParse($resolution->rid)?->pluginPrefix(),
        ];

        if ($resolution->isResolved()) {
            Logger::log(Logger::DEBUG, self::LOG_CLASSIFIER, $context + ['stable_id' => $resolution->stableId]);
            return;
        }

        $level = $resolution->reason === UnresolvedReason::UnknownReference ? Logger::DEBUG : Logger::INFO;
        Logger::log($level, self::LOG_CLASSIFIER, $context + ['reason' => $resolution->reason?->value]);
    }
}
