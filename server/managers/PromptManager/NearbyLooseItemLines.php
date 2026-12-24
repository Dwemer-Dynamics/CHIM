<?php

// Adds a bounded request-time loose-item observation to the existing item section.
declare(strict_types=1);

namespace Chim\Managers\PromptManager;

final class NearbyLooseItemLines {
    private const MAX_ITEMS = 12;
    private const MAX_CHARACTERS = 2000;
    private const HEADER = '## Loose objects ("would be stealing": theft if the player takes it; otherwise not evidence of ownership)';
    private const PARTIAL = 'This sample is incomplete.';

    /**
     * Reuses the existing item formatter and counts its escaped text before adding each line.
     *
     * @param list<array<string, mixed>> $items Catalog-checked rows in observation order.
     * @param callable(array): string $formatItems Existing formatter for the item section.
     */
    public static function render(array $items, bool $partial, callable $formatItems, bool $groupDuplicates = false): string {
        $lines = [];
        $remaining = self::MAX_CHARACTERS - mb_strlen(self::HEADER . "\n" . self::PARTIAL, 'UTF-8');
        $partial = $partial || count($items) > self::MAX_ITEMS;
        $items = array_slice($items, 0, self::MAX_ITEMS);
        if ($groupDuplicates) {
            $groups = [];
            foreach ($items as $index => $item) {
                // Keep unknown forms distinct, and preserve individual custom names on the same base form.
                // An owned copy and a free one, or the one the player is looking at, stay on lines of their own.
                $key = isset($item['base_key']) ? $item['base_key'] . "\0" . $item['type'] . "\0" . $item['name']
                    . "\0" . (int) (($item['stealing'] ?? false) === true) . (int) (($item['looking_at'] ?? false) === true) : $index;
                if (!isset($groups[$key])) {
                    $groups[$key] = $item;
                    $groups[$key]['count'] = 1;
                    continue;
                }
                ++$groups[$key]['count'];
                $groups[$key]['distance'] = min($groups[$key]['distance'], $item['distance']);
            }
            $items = array_values($groups);
        }
        foreach ($items as $item) {
            $line = $formatItems([$item]);
            $size = mb_strlen($line, 'UTF-8') + 1;
            if ($size > $remaining) {
                // Keep the item label if an escaped description would crowd out the rest of the sample.
                unset($item['description']);
                $line = $formatItems([$item]);
                $size = mb_strlen($line, 'UTF-8') + 1;
                $partial = true;
            }
            if ($size > $remaining) {
                break;
            }
            if ($line !== '') {
                $lines[] = $line;
                $remaining -= $size;
            }
        }

        if ($lines === []) {
            return '';
        }
        return self::HEADER . "\n" . implode("\n", $lines) . ($partial ? "\n" . self::PARTIAL : '');
    }
}
