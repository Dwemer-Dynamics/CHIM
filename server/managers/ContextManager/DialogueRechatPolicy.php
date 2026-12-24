<?php

/** Reads budgets stored by earlier servers so an in-flight exchange keeps its original cap. */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

final class DialogueRechatPolicy {
    public const TURNS_FIELD = 'rechat_turns_allowed';

    /** A damaged legacy budget must not open unlimited turns. */
    public static function budget(array $root): ?int
    {
        $payload = $root['request_payload'] ?? null;
        if (!is_array($payload) || !array_key_exists(self::TURNS_FIELD, $payload)) {
            return null;
        }
        $allowed = $payload[self::TURNS_FIELD];

        return is_int($allowed) && $allowed >= 0 ? $allowed : 0;
    }
}
