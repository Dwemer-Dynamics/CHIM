<?php

/**
 * Reports the outcome of resolving one runtime reference, successful or not.
 *
 * The original rid is always kept so callers can trace what the game sent.
 * A failed resolution carries an explicit reason instead of only a null
 * stable ID. The stable ID depends on the reference type: for actors it is
 * the character_id.
 */
declare(strict_types=1);

namespace Chim\Managers\ReferenceResolver;

final class ReferenceResolution
{
    /**
     * Keeps the resolution values; use resolved() or unresolved() to create one.
     *
     * @param array<string, mixed> $details Type-specific extra values, such as an actor's name.
     */
    private function __construct(
        public readonly string $referenceType,
        public readonly string $rid,
        public readonly ?UnresolvedReason $reason,
        public readonly ?PluginFormId $formId,
        public readonly int|string|null $stableId,
        public readonly array $details,
    ) {
    }

    /**
     * Creates a successful resolution for a decoded FormID and its stable ID.
     *
     * @param array<string, mixed> $details
     */
    public static function resolved(
        string $referenceType,
        PluginFormId $formId,
        int|string $stableId,
        array $details = []
    ): self {
        return new self($referenceType, $formId->rid->value, null, $formId, $stableId, $details);
    }

    /**
     * Creates a successful resolution of a runtime (FF) rid, which has no plugin part.
     *
     * @param array<string, mixed> $details
     */
    public static function resolvedRuntime(
        string $referenceType,
        RuntimeId $rid,
        int|string $stableId,
        array $details = []
    ): self {
        return new self($referenceType, $rid->value, null, null, $stableId, $details);
    }

    /**
     * Creates a failed resolution that keeps the received rid and, when known, the decoded plugin part.
     */
    public static function unresolved(
        string $referenceType,
        string $rid,
        UnresolvedReason $reason,
        ?PluginFormId $formId = null
    ): self {
        return new self($referenceType, $rid, $reason, $formId, null, []);
    }

    /**
     * Tells whether a stable ID was found.
     */
    public function isResolved(): bool
    {
        return $this->reason === null;
    }

    /**
     * Returns the resolution as plain values for logs, payloads, and storage.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'reference_type' => $this->referenceType,
            'rid' => $this->rid,
            'status' => $this->isResolved() ? 'resolved' : 'unresolved',
            'reason' => $this->reason?->value,
            'plugin' => $this->formId?->plugin,
            'reported_plugin' => $this->formId?->reportedPlugin,
            'baseid' => $this->formId?->baseId,
            'stable_id' => $this->stableId,
            'is_light' => $this->formId?->isLight,
            'details' => $this->details,
        ];
    }
}
