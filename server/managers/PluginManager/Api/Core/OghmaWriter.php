<?php

/**
 * core()->oghma(): Oghma lore a plugin writes while it runs, stored like the Oghma additions a user types.
 *
 * Each topic the plugin adds is its own row in core_oghma_custom, with the plugin's id as owner. Oghma search and
 * NPC prompts read it like core lore while the plugin is enabled. It does not follow saves. Rows of the plugin's
 * "content.lore" stay managed by that file; this writer never changes them.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\OghmaCatalogState;
use Chim\Core\Entities\System\OghmaCustom;
use Chim\Core\Entities\System\OghmaValues;
use Chim\Lib\Logger;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use OutOfBoundsException;
use RuntimeException;

final class OghmaWriter
{
    // The fields of an article, as in "content.lore".
    public const FIELDS = ['basic_text', 'basic_tags', 'advanced_text', 'advanced_tags'];

    /**
     * Keeps the plugin that owns the topics it writes.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly string $pluginId)
    {
    }

    /**
     * Adds a topic, and tells whether it was stored.
     *
     * $article holds any of FIELDS. A topic with a stock article adds to it (kind addition); any other topic is its
     * own article (kind custom_only) and needs basic_text or advanced_text. It is not stored when the topic already
     * has additions (the user's, another plugin's or your own), chim holds 5,000 topics with additions, or no Oghma
     * catalog is imported yet.
     *
     * @param array<string, string|null> $article
     * @throws InvalidArgumentException When the topic or a field is invalid or unknown.
     */
    public function add(string $topic, array $article): bool
    {
        $topic = OghmaValues::validateTopic($topic);
        $this->requireFields($article);
        Database::boot();
        try {
            OghmaCustom::create(['topic' => $topic] + $article, $this->now(), $this->pluginId);
        } catch (DomainException) {
            return false;
        } catch (RuntimeException $exception) {
            if (str_starts_with($exception->getMessage(), OghmaCatalogState::NOT_IMPORTED)) {
                return false;
            }
            throw $exception;
        }
        Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, "Oghma topic {$topic} added.");

        return true;
    }

    /**
     * Changes the given fields of a topic this writer added, and tells whether there was one; null or '' clears a field.
     *
     * @param array<string, string|null> $article
     * @throws InvalidArgumentException When a field is invalid or unknown, or a custom_only topic would lose all text.
     */
    public function update(string $topic, array $article): bool
    {
        $topic = OghmaValues::validateTopic($topic);
        $this->requireFields($article);
        Database::boot();
        try {
            OghmaCustom::update($topic, $article, $this->now(), $this->pluginId);
        } catch (OutOfBoundsException) {
            return false;
        }
        Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, "Oghma topic {$topic} changed.");

        return true;
    }

    /**
     * Deletes a topic this writer added, and tells whether there was one. Any other topic is left alone.
     */
    public function remove(string $topic): bool
    {
        try {
            $topic = OghmaValues::validateTopic($topic);
        } catch (InvalidArgumentException) {
            return false;
        }
        Database::boot();
        try {
            OghmaCustom::remove($topic, $this->pluginId);
        } catch (OutOfBoundsException) {
            return false;
        }
        Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, "Oghma topic {$topic} removed.");

        return true;
    }

    /**
     * Lists the topics this writer added, by topic: [{topic, kind, basic_text, basic_tags, advanced_text, advanced_tags}].
     *
     * @return list<array<string, string|null>>
     */
    public function list(): array
    {
        Database::boot();

        return array_map(static fn (array $row): array => [
            'topic' => (string) $row['topic'],
            'kind' => (string) $row['kind'],
            'basic_text' => $row['basic_text'],
            'basic_tags' => $row['basic_tags'],
            'advanced_text' => $row['advanced_text'],
            'advanced_tags' => $row['advanced_tags'],
        ], OghmaCustom::runtimeRowsOf($this->pluginId));
    }

    /**
     * Refuses an article with keys other than FIELDS.
     *
     * @param array<string, mixed> $article
     */
    private function requireFields(array $article): void
    {
        if (array_diff(array_keys($article), self::FIELDS) !== []) {
            throw new InvalidArgumentException('An Oghma article takes only the fields ' . implode(', ', self::FIELDS) . '.');
        }
    }

    /**
     * Returns the current time in UTC.
     */
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
