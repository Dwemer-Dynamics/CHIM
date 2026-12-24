<?php

/**
 * Gives narrator code the immutable checkpoints, definitions and histories of one playthrough.
 *
 * It works on the shared Doctrine connection, so every call takes part in the
 * caller's active-playthrough transaction and keeps its locks. Generation
 * claims, appends and the recursive history read stay in NarratorDAO.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\NarratorDAO;
use Chim\Core\DbManager\Database;

final class NarratorBranches
{
    /**
     * Keeps the DAO bound to one playthrough; use open() to get one.
     */
    private function __construct(private readonly NarratorDAO $dao)
    {
    }

    /**
     * Opens the narrator data of a playthrough inside the transaction the caller already started.
     */
    public static function open(string $playthrough): self
    {
        return new self(new NarratorDAO(Database::getEntityManager()->getConnection(), $playthrough));
    }

    /**
     * Returns the manifest stored under a token, or null when the token is unknown.
     */
    public function manifest(string $token): ?array
    {
        return $this->dao->manifest($token);
    }

    /**
     * Returns the checkpoint an operation already committed, so a retry can repeat its answer.
     */
    public function operation(string $operation): ?array
    {
        return $this->dao->operation($operation);
    }

    /**
     * Reserves the single provider attempt of an operation for the load that asks; false when it is already reserved.
     */
    public function claimGeneration(string $operation, ?string $session = null): bool
    {
        return $this->dao->claimGeneration($operation, $session);
    }

    /**
     * Marks the claim this load took for an operation cancelled; with $current and no claim yet, stores one already
     * cancelled. False when another load holds the claim, or there is none and the load is not current.
     */
    public function cancelGeneration(string $operation, string $session, bool $current = false): bool
    {
        return $this->dao->cancelGeneration($operation, $session, $current);
    }

    /**
     * Returns the parent token of a stored checkpoint (null for a first child), or false when the token is unknown.
     */
    public function checkpointParent(string $token): string|false|null
    {
        return $this->dao->checkpointParent($token);
    }

    /**
     * Tells whether the game cancelled this operation, so its line must never be committed.
     */
    public function generationCancelled(string $operation): bool
    {
        return $this->dao->generationCancelled($operation);
    }

    /**
     * Tells whether a reply of this operation is being generated.
     */
    public function generationClaimed(string $operation): bool
    {
        return $this->dao->generationClaimed($operation);
    }

    /**
     * Releases the generation claim once the reply is committed; a cancelled claim stays.
     */
    public function releaseGeneration(string $operation): void
    {
        $this->dao->releaseGeneration($operation);
    }

    /**
     * Appends a child manifest; an existing token or operation is refused by the database.
     */
    public function appendManifest(string $token, ?string $parent, string $operation, string $session, string $action, string $digest, array $manifest): void
    {
        $this->dao->appendManifest($token, $parent, $operation, $session, $action, $digest, $manifest);
    }

    /**
     * Returns the settings of one narrator definition, or null when it does not exist.
     */
    public function definition(string $narrator, string $definition): ?array
    {
        return $this->dao->definition($narrator, $definition);
    }

    /**
     * Appends a new immutable definition of a narrator.
     */
    public function appendDefinition(string $narrator, string $definition, array $settings): void
    {
        $this->dao->appendDefinition($narrator, $definition, $settings);
    }

    /**
     * Appends one line to a narrator's history after its parent entry.
     */
    public function appendEntry(string $narrator, string $entry, ?string $parent, string $role, string $body): void
    {
        $this->dao->appendEntry($narrator, $entry, $parent, $role, $body);
    }

    /**
     * Returns a narrator's history up to the given head, oldest line first.
     */
    public function history(string $narrator, string $head): array
    {
        return $this->dao->history($narrator, $head);
    }
}
