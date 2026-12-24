<?php

/** Exposes built-in rules and evaluates an explicit draft without reading settings or calling a voice provider. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Lib\PronunciationDictionary;
use Chim\Lib\PronunciationScope;
use InvalidArgumentException;

final class PronunciationPreview
{
    public static function catalog(): array
    {
        return [
            'scoping' => true,
            'defaults' => array_map(static fn (array $rule): array => [
                'source' => $rule[0], 'spoken' => $rule[1], 'enabled' => true,
            ], PronunciationDictionary::DEFAULT_RULES),
            'limits' => [
                'rules' => PronunciationDictionary::MAX_RULES,
                'source_characters' => PronunciationDictionary::MAX_SOURCE_CHARACTERS,
                'spoken_characters' => PronunciationDictionary::MAX_SPOKEN_CHARACTERS,
                'text_bytes' => PronunciationDictionary::MAX_TEXT_BYTES,
            ],
        ];
    }

    public static function preview(array $values): array
    {
        $keys = array_keys($values);
        sort($keys);
        $scoped = $keys === ['defaults', 'rules', 'speaker', 'text'];
        if ((!$scoped && $keys !== ['defaults', 'rules', 'text']) || !is_bool($values['defaults']) || !is_string($values['text'])) {
            throw new InvalidArgumentException('Supply exactly rules, defaults as a boolean, and text as a string.');
        }
        $text = $values['text'];
        if (!mb_check_encoding($text, 'UTF-8') || strlen($text) > PronunciationDictionary::MAX_TEXT_BYTES) {
            throw new InvalidArgumentException('Preview text must be UTF-8 within the native text byte limit.');
        }
        $scope = $scoped ? self::speaker($values['speaker']) : null;
        $output = PronunciationDictionary::fromRules($values['rules'], $values['defaults'])->apply($text, $scope);

        return ['text' => $output, 'changed' => $output !== $text];
    }

    /**
     * Reads the optional preview speaker. It is not a saved NPC and it is not resolved.
     */
    private static function speaker(mixed $value): PronunciationScope
    {
        if (!is_array($value) || array_is_list($value) || array_diff(array_keys($value), ['npc_name', 'race', 'knowledge_tags']) !== []) {
            throw new InvalidArgumentException('Preview speaker must be an object with only npc_name, race and knowledge_tags.');
        }
        $name = $value['npc_name'] ?? '';
        $race = $value['race'] ?? '';
        if (!is_string($name) || !is_string($race) || !mb_check_encoding($name . $race, 'UTF-8')
            || preg_match('/\p{Cc}/u', $name) === 1 || preg_match('/\p{Cc}/u', $race) === 1) {
            throw new InvalidArgumentException('Preview speaker name and race must be text without control characters.');
        }
        $tags = $value['knowledge_tags'] ?? [];
        if (!is_array($tags) || !array_is_list($tags) || count($tags) > PronunciationDictionary::MAX_SCOPE_VALUES) {
            throw new InvalidArgumentException('Preview speaker knowledge_tags must be a list of at most '
                . PronunciationDictionary::MAX_SCOPE_VALUES . ' strings.');
        }
        foreach ($tags as $tag) {
            if (!is_string($tag) || !mb_check_encoding($tag, 'UTF-8') || trim($tag) === '' || preg_match('/\p{Cc}/u', $tag) === 1
                || strlen(trim($tag)) > PronunciationDictionary::MAX_TAG_BYTES) {
                throw new InvalidArgumentException('Preview speaker tags must be text of at most '
                    . PronunciationDictionary::MAX_TAG_BYTES . ' bytes.');
            }
        }

        return new PronunciationScope(trim($name), trim($race), $tags);
    }
}
