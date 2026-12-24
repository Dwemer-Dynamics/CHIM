<?php

/** Adapts the donor's English word frequencies to structured native dialogue text. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\DialogueWordsReadDAO;
use Chim\Core\DbManager\Editor\EditError;
use InvalidArgumentException;

final class DialogueWordsRead
{
    // Retain the pinned donor's stop words and ASCII token rules; speakers are separate native fields.
    private const STOP_WORDS = 'the be to of and a in that have i it for not on with he as you do at this but his by from they we say her she or an will my one all would there their what so up out if about who get which go me when make can like time no just him know take people into year your good some could them see other than then now look only come its over think also back after use two how our work first well way even new want because any these give day most us im ive are was been had has yes no ok okay oh ah hmm uh er um whats thats youre dont cant wont shouldnt couldnt wouldnt lets theres heres wheres whos nobodys everybodys talking talk said says tell told went gone coming going doing done being having getting putting taking making finding found made put took got get goes went come came goes going';

    public static function read(array $query): array
    {
        if (array_diff(array_keys($query), ['playthrough']) !== []) {
            throw new InvalidArgumentException('Dialogue word counts accept only a playthrough.');
        }
        $scope = $query['playthrough'] ?? null;
        if (!is_string($scope) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $scope) !== 1) {
            throw new InvalidArgumentException('Supply a canonical lowercase playthrough UUID.');
        }
        $sample = DialogueWordsReadDAO::read($scope);
        $stopWords = array_fill_keys(explode(' ', self::STOP_WORDS), true);
        $frequencies = [];
        $tokens = 0;
        foreach ($sample['texts'] as $text) {
            $text = preg_replace('/\([^)]+\)/', '', $text);
            $text = preg_replace("/[^\\w\\s']/", '', strtolower(trim($text)));
            $text = preg_replace("/\\s'|'(\\s|$)|('+)/", ' ', $text);
            foreach (preg_split('/\s+/', $text) as $word) {
                if (strlen($word) <= 2 || isset($stopWords[$word])) {
                    continue;
                }
                if (strlen($word) > 256) {
                    throw EditError::conflict('A word exceeds the 256-byte processing limit. No partial word counts are returned.');
                }
                $frequencies[$word] = ($frequencies[$word] ?? 0) + 1;
                $tokens++;
                if (count($frequencies) > 100000) {
                    throw EditError::conflict('The sample exceeds 100000 distinct words. No partial word counts are returned.');
                }
            }
        }
        $items = [];
        foreach ($frequencies as $word => $count) {
            $items[] = ['text' => (string) $word, 'count' => $count];
        }
        usort($items, static fn (array $a, array $b): int => ($b['count'] <=> $a['count']) ?: strcmp($a['text'], $b['text']));
        return ['scope' => 'playthrough_recorded_dialogue', 'playthrough_id' => $scope, 'sample_limit' => 10000,
            'sampled_lines' => $sample['sampled_lines'], 'sample_bytes' => $sample['sample_bytes'], 'counted_words' => $tokens,
            'distinct_words' => count($frequencies), 'items' => array_slice($items, 0, 100)];
    }
}
