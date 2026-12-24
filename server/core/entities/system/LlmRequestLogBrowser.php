<?php

/** Provides bounded read-only browsing for global LLM request log entries. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\LlmRequestLogDAO;
use InvalidArgumentException;

final class LlmRequestLogBrowser
{
    /** Returns the available purpose labels for the request-type selector. */
    public static function purposeOptions(): array
    {
        return LlmRequestLogDAO::roleplayPurposeOptions();
    }

    /**
     * Validates global request-log paging and applies an optional exact purpose filter.
     *
     * @param array<string, mixed> $query
     */
    public static function page(array $query = []): array
    {
        if (array_diff(array_keys($query), ['limit', 'offset', 'purpose', 'unlabelled']) !== []) {
            throw new InvalidArgumentException('Request log pages accept only limit, offset, purpose and unlabelled.');
        }

        $options = ['limit' => 50, 'offset' => 0];
        foreach ($options as $name => $default) {
            $raw = $query[$name] ?? $default;
            if ((!is_string($raw) && !is_int($raw))
                || filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
                throw new InvalidArgumentException($name . ' must be a nonnegative integer.');
            }
            $options[$name] = (int) $raw;
        }
        if ($options['limit'] < 1 || $options['limit'] > 200) {
            throw new InvalidArgumentException('limit must be from 1 to 200.');
        }

        $purpose = $query['purpose'] ?? null;
        if ($purpose !== null && (!is_string($purpose) || $purpose === '')) {
            throw new InvalidArgumentException('purpose must be a nonempty string.');
        }
        $unlabelled = $query['unlabelled'] ?? '0';
        if (!is_string($unlabelled) || !in_array($unlabelled, ['0', '1'], true)
            || ($unlabelled === '1' && $purpose !== null)) {
            throw new InvalidArgumentException('unlabelled must be 1 without a purpose filter, or omitted.');
        }

        return LlmRequestLogDAO::roleplayPage(
            $options['limit'],
            $options['offset'],
            $purpose,
            $unlabelled === '1'
        );
    }
}
