<?php

/**
 * Stands in for a future reference type, such as locations, and records what it was asked to resolve.
 */
declare(strict_types=1);

namespace Chim\Tests\ReferenceResolver\Support;

use Chim\Managers\ReferenceResolver\PluginFormId;
use Chim\Managers\ReferenceResolver\ReferenceResolution;
use Chim\Managers\ReferenceResolver\ReferenceTypeResolver;

final class FakeReferenceTypeResolver implements ReferenceTypeResolver
{
    /** @var array<int, PluginFormId> */
    public array $received = [];

    /**
     * Creates a resolver for one type that answers with a fixed stable ID.
     */
    public function __construct(private readonly string $type, private readonly string $stableId)
    {
    }

    /**
     * Returns the configured reference type.
     */
    public function referenceType(): string
    {
        return $this->type;
    }

    /**
     * Records the decoded FormID and resolves it to the fixed stable ID.
     */
    public function resolve(PluginFormId $formId): ReferenceResolution
    {
        $this->received[] = $formId;

        return ReferenceResolution::resolved($this->type, $formId, $this->stableId);
    }
}
