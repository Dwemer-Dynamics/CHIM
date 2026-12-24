<?php

/**
 * Normalizes and validates the topic, tag and text values of Oghma articles and authored additions.
 *
 * Every rule here works on plain values and never touches the database, so
 * authored additions, the offline importer and the retrieval rules in
 * OghmaManager all read and check these values the same way. Who may know
 * an article stays in OghmaRules, using basic and advanced knowledge tags.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use InvalidArgumentException;

final class OghmaValues
{
    // The two levels of an article.
    public const LEVEL_BASIC = 'basic';
    public const LEVEL_ADVANCED = 'advanced';

    // The tag that makes basic text public; it is refused at the advanced level.
    public const TAG_COMMON = 'common';

    // Limits on authored values, checked when they are written.
    public const MAX_TOPIC_LENGTH = 128;
    public const MAX_TEXT_LENGTH = 20000;
    public const MAX_TAGS = 64;
    public const MAX_TAG_LENGTH = 64;

    private const TOPIC_PATTERN = "/^[\\p{Ll}\\p{Lo}\\p{N}][\\p{Ll}\\p{Lo}\\p{N}_'\\-]*$/u";
    private const TAG_PATTERN = '/^!?[a-z0-9][a-z0-9_]*$/';

    /**
     * Returns the canonical form of a topic, or null when it cannot be one.
     *
     * Topics are lower case, with underscores between words, such as
     * "aerin's_house" or "aevar_stone-singer".
     */
    public static function canonicalTopic(string $topic): ?string
    {
        $topic = mb_strtolower(trim($topic), 'UTF-8');
        $topic = str_replace("\u{2019}", "'", $topic);
        $topic = preg_replace('/\s+/u', '_', $topic) ?? '';
        if ($topic === '' || mb_strlen($topic, 'UTF-8') > self::MAX_TOPIC_LENGTH || preg_match(self::TOPIC_PATTERN, $topic) !== 1) {
            return null;
        }

        return $topic;
    }

    /**
     * Returns the canonical form of a topic an author gave, or explains why it cannot be one.
     *
     * @throws InvalidArgumentException When the topic is empty, too long or has characters a topic cannot have.
     */
    public static function validateTopic(mixed $topic): string
    {
        if (!is_string($topic) || !mb_check_encoding($topic, 'UTF-8')) {
            throw new InvalidArgumentException('topic must be text.');
        }

        return self::canonicalTopic($topic) ?? throw new InvalidArgumentException(
            'topic must be 1 to ' . self::MAX_TOPIC_LENGTH . " characters of lower-case letters, digits, _, ' and -."
        );
    }

    /**
     * Reads a stored tag list leniently: blank is no tags, and a tag that cannot be read is left out.
     *
     * Tags are compared in lower case with underscores between words, and
     * each tag counts once.
     *
     * @return list<string>
     */
    public static function parseTags(?string $tags): array
    {
        $parsed = [];
        foreach (explode(',', $tags ?? '') as $tag) {
            $tag = self::normalizeTag($tag);
            if ($tag !== '' && preg_match(self::TAG_PATTERN, $tag) === 1) {
                $parsed[$tag] = true;
            }
        }

        return array_keys($parsed);
    }

    /**
     * Returns the canonical form of an authored tag list, null when it is blank, or explains what is wrong.
     *
     * Supplied additions cannot use "common" at the advanced level.
     *
     * @throws InvalidArgumentException When a tag cannot be read, or there are too many.
     */
    public static function validateTags(mixed $tags, string $column, string $level, bool $standalone = false): ?string
    {
        if ($tags === null) {
            return null;
        }
        if (!is_string($tags) || !mb_check_encoding($tags, 'UTF-8')) {
            throw new InvalidArgumentException("{$column} must be text.");
        }
        if (trim($tags) === '') {
            return null;
        }

        $valid = [];
        foreach (explode(',', $tags) as $tag) {
            $tag = self::normalizeTag($tag);
            if ($tag === '') {
                continue;
            }
            if (strlen($tag) > self::MAX_TAG_LENGTH || preg_match(self::TAG_PATTERN, $tag) !== 1) {
                throw new InvalidArgumentException(
                    "{$column} holds '{$tag}'; a tag is letters a-z, digits and _, with an optional leading ! to deny."
                );
            }
            if (!$standalone && $level === self::LEVEL_ADVANCED && $tag === self::TAG_COMMON) {
                throw new InvalidArgumentException("{$column} cannot hold 'common' on an addition to supplied text.");
            }
            $valid[$tag] = true;
        }
        if (count($valid) > self::MAX_TAGS) {
            throw new InvalidArgumentException("{$column} may hold at most " . self::MAX_TAGS . ' tags.');
        }

        return $valid === [] ? null : implode(', ', array_keys($valid));
    }

    /**
     * Returns an authored text without surrounding blank space, null when it is blank, or explains what is wrong.
     *
     * @throws InvalidArgumentException When the text is not UTF-8 text or too long.
     */
    public static function validateText(mixed $text, string $column): ?string
    {
        if ($text === null) {
            return null;
        }
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException("{$column} must be text.");
        }
        $text = trim($text);
        if (mb_strlen($text, 'UTF-8') > self::MAX_TEXT_LENGTH) {
            throw new InvalidArgumentException("{$column} may hold at most " . self::MAX_TEXT_LENGTH . ' characters.');
        }

        return $text === '' ? null : $text;
    }

    /**
     * Brings one tag to its compared form: trimmed, lower case, underscores between words.
     */
    private static function normalizeTag(string $tag): string
    {
        return preg_replace('/\s+/', '_', strtolower(trim($tag))) ?? '';
    }
}
