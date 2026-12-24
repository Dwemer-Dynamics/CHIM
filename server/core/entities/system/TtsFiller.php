<?php

/** Validate TTS Studio edits and expose only enabled filler text to dialogue. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\TtsFillerDAO;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use DomainException;

final class TtsFiller {
    /** The same global library applies to every voice. */
    public static function enabledLines(): array {
        return array_column(TtsFillerDAO::lines(true), 'line');
    }

    /** Return server-owned identities and revisions with each editable row. */
    public static function library(): array {
        return ['lines' => TtsFillerDAO::lines()];
    }

    /** Validate a single action. Never accept markup, speech instructions or multiline dialogue. */
    public static function save(array $input): void {
        ['action' => $action, 'id' => $id, 'revision' => $revision, 'value' => $value] = $input;
        if ($action === 'add' || $action === 'edit') {
            if (!is_string($value) || preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}<>\[\]]/u', $value)) {
                throw new DomainException('invalid_filler');
            }
            $value = preg_replace('/\s+/u', ' ', $value);
            $value = trim($value);
            if (strlen($value) > 64 || !preg_match('/\p{L}/u', $value)) {
                throw new DomainException('invalid_filler');
            }
        } elseif (!(($action === 'toggle' && is_bool($value)) || ($action === 'delete' && $value === null))) {
            throw new DomainException('invalid_input');
        }
        try {
            if ($action === 'add' && $id === null && $revision === null) {
                TtsFillerDAO::add($value);
                return;
            }
            if ($action === 'add' || !is_int($id) || $id < 1 || !is_int($revision) || $revision < 1) {
                throw new DomainException('invalid_input');
            }
            if (!TtsFillerDAO::change($id, $revision, $action, $value)) {
                throw new DomainException('filler_changed');
            }
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('duplicate_filler');
        }
    }
}
