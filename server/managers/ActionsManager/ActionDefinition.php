<?php

/**
 * One action family as a single declarative record (F39).
 *
 * A definition never offers an action by itself. The game gates each action per line: requestFlag names the
 * integer the game sends on the original direct line, and the row is listed only when that flag is bound to this
 * exact line and still present after the request filter. Server-side gates may only take an offer away.
 *
 * The owner class keeps the action's words (its prompt rows) and its own logic. The definition says where the
 * action may be offered, how its flag binds, which receipt shape marks its dialogue.action, and what the catalog
 * shows about confirmation, cooldown and editable metadata. ActionDefinitions holds every definition.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Closure;

final class ActionDefinition
{
    /** The owner class binds the flag itself (rides, held items, sleep, companion orders, opt-in actions). */
    public const BINDING_CUSTOM = 'custom';

    /** Integer 1 on the original direct line, re-checked against that same line after the request filter. */
    public const BINDING_LINE = 'line';

    /** As BINDING_LINE, and a bounty follow-up comment line may carry the same flag. */
    public const BINDING_LINE_OR_FOLLOW_UP = 'line_or_follow_up';

    /** The single result field is exactly true and nothing else is published beside it. */
    public const RECEIPT_FLAG = 'flag';

    /** A companion order verb on result.companion_order. */
    public const RECEIPT_COMPANION_ORDER = 'companion_order';

    public const CONFIRM_NONE = 'none';
    public const CONFIRM_PRISMA_PURCHASE = 'prisma_purchase';
    public const CONFIRM_PRISMA_PAYMENT = 'prisma_payment';
    public const CONFIRM_PRISMA_ARREST = 'prisma_arrest';
    public const CONFIRM_MESSAGE_BOX = 'message_box';
    /** The game asks Confirm/Cancel in the Prisma confirmation view before the action runs (ConfirmationView::openAction). */
    public const CONFIRM_PRISMA_ACTION = 'prisma_action';
    /** The CHIM confirmation's narrator kind (Allow / Cancel), with the game's message box as its fallback. */
    public const CONFIRM_PRISMA_NARRATOR = 'prisma_narrator';

    /**
     * @param string $family Family key. It is also the turn gate unless $gate says otherwise.
     * @param class-string $owner The class that owns the words and the logic.
     * @param Closure(): list<array<string, mixed>>|null $rows Prompt rows. Null for an action that is wired by hand
     *     and has no registry row (Cheat Mode console, held item, plugin action).
     * @param list<string> $scopes Where it may be offered: "npc", "director", "rechat". "follower" and "narrator" are reserved.
     * @param string|null $requestFlag The integer flag the game sends on the original direct line.
     * @param list<string> $candidates Request fields frozen with the flag and removed with it.
     * @param string|null $gate The key in the turn's offer map. Null uses $family. Books have no gate.
     * @param bool $optIn True when the registry leaves the family off and only its own turn gate appends it.
     * @param array<string, 'seat'|'sleep'> $rowRequires Rows listed only with the seat or sleep gate as well.
     * @param string|array{0: class-string, 1: string}|null $receipt Null when no dialogue.action is marked for an
     *     outcome report. Otherwise RECEIPT_FLAG, RECEIPT_COMPANION_ORDER, or a callable that takes the
     *     published fields and returns whether they are one complete marked result.
     * @param string|null $receiptField The result field RECEIPT_FLAG checks.
     * @param array<string, mixed>|null $cooldown {seconds, ledger}, or one such pair per wire name. Shown in the catalog.
     *     The owner class enforces it.
     * @param list<string> $metadata Catalog fields an editor may change.
     * @param string|null $capability The /health capability key. Null when it is not advertised on its own.
     * @param bool $registered False for an action wired by hand, outside the registry rows.
     */
    public function __construct(
        public readonly string $family,
        public readonly string $label,
        public readonly string $owner,
        public readonly ?Closure $rows,
        public readonly array $scopes,
        public readonly ?string $requestFlag = null,
        public readonly string $binding = self::BINDING_CUSTOM,
        public readonly array $candidates = [],
        public readonly ?string $gate = null,
        public readonly bool $optIn = false,
        public readonly array $rowRequires = [],
        public readonly string $resolution = '',
        public readonly bool $direct = false,
        public readonly string|array|null $receipt = null,
        public readonly ?string $receiptField = null,
        public readonly string $confirmation = self::CONFIRM_NONE,
        public readonly ?array $cooldown = null,
        public readonly array $metadata = [],
        public readonly ?string $capability = null,
        public readonly string $sceneAdmission = ActionDeclaration::SCENE_NONE,
        public readonly string $sceneCapability = '',
        public readonly int $sceneAdmissionOrder = 0,
        public readonly bool $registered = true,
        public readonly ?string $name = null,
    ) {
    }

    /**
     * Returns the prompt rows this family shows, as the owner class wrote them.
     *
     * @return list<array<string, mixed>>
     */
    public function promptRows(): array
    {
        return $this->rows === null ? [] : ($this->rows)();
    }

    /**
     * Returns every wire name of this family.
     *
     * @return list<string>
     */
    public function names(): array
    {
        if ($this->rows === null) {
            return $this->name === null ? [] : [$this->name];
        }
        $names = [];
        foreach ($this->promptRows() as $row) {
            if (is_string($row['name'] ?? null) && $row['name'] !== '') {
                $names[] = $row['name'];
            }
        }

        return $names;
    }

    /**
     * Returns the cooldown of one wire name of this family, or null when it has none.
     *
     * @return array{seconds: int, ledger: string}|null
     */
    public function cooldownFor(string $name): ?array
    {
        $cooldown = $this->cooldown;
        if ($cooldown === null) {
            return null;
        }
        if (!isset($cooldown['seconds'])) {
            $cooldown = $cooldown[$name] ?? null;
        }
        if (!is_array($cooldown) || !is_int($cooldown['seconds'] ?? null) || !is_string($cooldown['ledger'] ?? null)) {
            return null;
        }

        return ['seconds' => $cooldown['seconds'], 'ledger' => $cooldown['ledger']];
    }

    /**
     * Returns the gate key this family is offered under, or null for the book controls.
     */
    public function gateKey(): ?string
    {
        return $this->family === 'books' ? null : ($this->gate ?? $this->family);
    }

    /**
     * True when the flag binds the plain way, so the dialogue route can bind it in one loop.
     */
    public function bindsOnLine(): bool
    {
        return $this->requestFlag !== null
            && ($this->binding === self::BINDING_LINE || $this->binding === self::BINDING_LINE_OR_FOLLOW_UP);
    }

    /**
     * Returns the origin this line still binds, or null when the flag was not bound to this exact line.
     *
     * @param array<string, mixed>|null $binding What api/index.php bound before the request filter ran.
     * @param array<string, mixed> $input The request after the filter.
     * @param array<string, mixed>|null $followUpLine The bounty follow-up line, for BINDING_LINE_OR_FOLLOW_UP.
     * @return array<string, mixed>|null
     */
    public function boundOrigin(?array $binding, array $input, ?array $followUpLine): ?array
    {
        if ($binding === null) {
            return null;
        }
        if ($binding === ($this->owner)::origin($input)) {
            return $binding;
        }
        if ($this->binding === self::BINDING_LINE_OR_FOLLOW_UP && $binding === $followUpLine) {
            return $binding;
        }

        return null;
    }
}
