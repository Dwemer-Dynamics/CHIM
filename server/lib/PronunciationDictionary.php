<?php

/**
 * Rewrites the words a TTS voice says badly, such as "Jarl", into spellings it says well, such as "Yarl".
 *
 * Only the text sent to the TTS provider changes: subtitles, the dialogue
 * history and the queued payloads keep the line as it was written. TTSWrapper
 * is the one place that applies a dictionary, once per request.
 *
 * Matching builds on HerikaServer's dictionary (lib/tts_pronunciation.php):
 *
 * - a rule matches whole words only, ignoring case: "Jarl" matches "jarl" and
 *   "Jarl's", never "Jarlsberg". Letters, combining marks, digits and "_" make
 *   up words, in any script;
 * - a built-in phrase yields to a custom pronunciation inside it. Among
 *   matches starting at the same word in the same list, the longest wins;
 * - the text is read once from left to right and replaced text is never read
 *   again, so a rule "A" → "B" next to a rule "B" → "C" gives "B", not "C";
 * - the spoken text is inserted exactly as written, never read as a pattern.
 *
 * Two small additions: the typographic apostrophe (’) and the plain one (')
 * are the same character in a rule, and any run of spaces in the text matches
 * the single space of a rule, so "Fus  Ro Dah" still matches "Fus Ro Dah".
 * A rule must start and end with a word character.
 *
 * The configured rules come before the built-in defaults. A global configured
 * rule replaces the default for its word, and a disabled global one
 * ("enabled": false, no scope) keeps the word as written. Optional npc_names,
 * races and oghma_tags restrict a rule the way HerikaServer does: every filled
 * dimension must match, and a more specific custom rule outranks a global one.
 * An empty speaker matches only rules with no scope.
 */
declare(strict_types=1);

namespace Chim\Lib;

use InvalidArgumentException;

final class PronunciationDictionary
{
    // Most rules a list may hold, and longest source and spoken texts, in characters, as in HerikaServer.
    public const MAX_RULES = 256;
    public const MAX_SOURCE_CHARACTERS = 120;
    public const MAX_SPOKEN_CHARACTERS = 240;

    // Longest text changed, before and after the rules; a longer one is spoken as written.
    public const MAX_TEXT_BYTES = 65536;

    // Donor caps: 32 values, and the comma-joined text stored in at most 512 bytes.
    public const MAX_SCOPE_VALUES = 32;
    public const MAX_SCOPE_JOIN_BYTES = 512;
    public const MAX_SCOPE_VALUE_BYTES = 120;
    public const MAX_TAG_BYTES = 64;

    // Custom rules outrank built-ins by this much; each filled scope dimension adds one (donor priority).
    private const CUSTOM_PRIORITY = 10;

    // The keys of one rule. Scope keys are optional and are omitted when that dimension is empty.
    private const RULE_KEYS = ['source', 'spoken', 'enabled', 'npc_names', 'races', 'oghma_tags'];

    // Splits a text into separators (even positions) and words (odd positions).
    private const WORD_PATTERN = '/([\p{L}\p{M}\p{N}_]+)/u';

    /**
     * English voice hints, adapted from HerikaServer's lib/tts_pronunciation.php.
     * Keep names together unless a word break helps the voice read a difficult sound.
     *
     * @var list<array{0: string, 1: string}>
     */
    public const DEFAULT_RULES = [
        ['Jorrvaskr', 'Yorvaskr'], ['Ysgramor', 'Eesgramor'], ['Aela', 'Ayeella'], ['Mjoll', 'Meeyoll'],
        ['Sovngarde', 'Sovngard'], ["Thu'um", 'Thoom'], ['Jarl', 'Yarl'], ['Brynjolf', 'Brinyolf'],
        ['Eorlund', 'Yorlund'], ['Hjaalmarch', 'Yahl March'], ['Njada', 'Nyahdah'], ['Skjor', 'Skeeyor'],
        ['Arngeir', 'Arn Gear'], ['Dovahkiin', 'Dohvahkeen'], ['Paarthurnax', 'Parthurnax'], ['Odahviing', 'Ohdahving'],
        ['Alduin', 'Aldooin'], ['Fus Ro Dah', 'Foos Roh Dah'], ['Falkreath', 'Fallkreeth'], ['Ivarstead', 'Eyevarstead'],
        ['Kynesgrove', 'Kinesgrove'], ['Rorikstead', 'Roarikstead'], ['Saarthal', 'Sarthall'], ['Solstheim', 'Soulstime'],
        ['Skaal', 'Skahl'], ['Miraak', 'Meerack'], ['Stalhrim', 'Stahlreem'], ['Riekling', 'Reekling'],
        ['Dwemer', 'Dwemmer'], ['Draugr', 'Drawgur'], ['Khajiit', 'Kahjeet'], ['Daedra', 'Daydra'],
        ['Daedric', 'Daydrick'], ['Aedra', 'Aydra'], ['Cyrodiil', 'Sirohdill'], ['Akatosh', 'Ahkahtosh'],
        ['Kynareth', 'Kinahreth'], ['Sheogorath', 'Sheeohgorath'], ['Mehrunes Dagon', 'Mehroons Daygon'], ['Hermaeus Mora', 'Hermayus Moreah'],
        ['Molag Bal', 'Moelag Ball'], ['Peryite', 'Pereyeite'], ['Vaermina', 'Vairmeenah'], ['Hircine', 'Herseen'],
        ['Psijic', 'Sighjick'], ['Volkihar', 'Volkeehar'], ['Auriel', 'Awreeel'], ['Gelebor', 'Gehlehbor'],

        // Characters and followers.
        ['Faendal', 'Fayndahl'], ['Ulfric', 'Oolfrick'], ["J'zargo", 'Juh Zargo'], ['Uthgerd', 'Oothgurd'],
        ['Ysolda', 'Eesolda'], ['Irileth', 'Irilleth'], ['Rikke', 'Rikkah'], ['Cicero', 'Sisseroh'],
        ['Teldryn', 'Teldrin'], ['Kharjo', 'Karjo'], ['Frea', 'Frayah'], ['Erandur', 'Erandurr'],
        ['Brelyna', 'Brelina'], ['Neloth', 'Nelloth'], ['Isran', 'Izrahn'], ['Elisif', 'Ellissif'],
        ['Torygg', 'Torigg'], ['Esbern', 'Esburn'], ['Ancano', 'Ankahno'], ['Galmar', 'Gahlmar'],
        ['Ralof', 'Raloff'], ['Morvayn', 'Morvane'], ['Roggvir', 'Rogveer'], ['Madanach', 'Madanack'],
        ['Sabjorn', 'Sah Bjorn'], ['Calcelmo', 'Kalselmo'], ['Siddgeir', 'Siddgheer'], ['Hrongar', 'Hrongahr'],
        ['Hlaalu', 'Lahloo'], ["M'aiq", 'Muh Eek'], ["Ri'saad", 'Ree Sahd'], ['Ahkari', 'Ahkahree'],
        ["Ma'dran", 'Mahdrahn'], ['Jordis', 'Yordiss'], ['Joric', 'Yorick'], ['Jonna', 'Yonna'],
        ['Hjorunn', 'Yorunn'], ['Arnbjorn', 'Arn Bjorn'], ['Athis', 'Athiss'], ['Jyrik', 'Yirrick'],
        ['Jurgen', 'Yurghen'], ['Geirmund', 'Gearmund'], ['Hjalti', 'Yaltee'],

        // Settlements, holds and landmarks.
        ['Helgen', 'Helgun'], ['Hrothgar', 'Rothgar'], ['Dragonsreach', 'Dragons Reach'], ['Haafingar', 'Hahfingar'],
        ['Eastmarch', 'East March'], ['Skuldafn', 'Skooldahfn'], ['Ustengrav', 'Oostengrav'], ['Cidhna', 'Sidna'],
        ['Mithryn', 'Mithrin'], ['Irkngthand', 'Irkingthand'], ['Mzulft', 'Mizulft'], ['Avanchnzel', 'Avanchanzel'],
        ['Bthardamz', 'Bithardamz'], ['Nchuand-Zel', 'Enchuand Zell'], ['Nchardak', 'Enchardak'], ['Kagrenzel', 'Kagrinzel'],
        ['Nchuanthumz', 'Enchooanthumz'], ['Valthume', 'Valthoom'], ['Yngol', 'Ingol'], ['Yngvild', 'Ingvild'],
        ['Hjerim', 'Yerrim'], ['Hroldan', 'Roldan'], ['Rkund', 'Ruhkund'], ['Raldbthar', 'Raldbithar'],
        ['Mzark', 'Mizark'], ['Mzund', 'Mizund'], ['Bthar-zel', 'Bithar Zell'], ['Mzinchaleft', 'Mizinchaleft'],

        // Peoples, religion and lore.
        ['Morrowind', 'Morrow Wind'], ['Elsweyr', 'Elsewhere'], ['Wuuthrad', 'Woothrad'], ['Talos', 'Tahloss'],
        ['Arkay', 'Ar Kay'], ['Boethiah', 'Boethia'], ['Malacath', 'Malakath'], ['Azura', 'Azurah'],
        ['Sithis', 'Sithiss'], ['Mephala', 'Meffala'], ['Clavicus', 'Klavikuss'], ['Jyggalag', 'Jiggahlag'],
        ['Dibella', 'Debella'], ['Stendarr', 'Stendar'], ['Shor', 'Shore'], ['Kyne', 'Kine'],
        ['Tsun', 'Tsoon'], ['Aetherium', 'Eetherium'], ['Chaurus', 'Korus'], ['Telvanni', 'Telvahnee'],
        ['Redoran', 'Redorahn'], ['Aldmeri', 'Aldmeeri'], ['Tsaesci', 'Saysee'], ['Akavir', 'Akaveer'],
        ['Ysmir', 'Eesmeer'], ['Vivec', 'Veeveck'], ['Sujamma', 'Soojamma'], ['Atronach', 'Atronack'],
        ['Jarls', 'Yarls'], ['Rieklings', 'Reeklings'], ['Psijics', 'Sighjicks'], ['Auri-El', 'Awree El'],
        ['Aedric', 'Aydrick'], ['Dremora', 'Dremorah'], ['Atronachs', 'Atronacks'], ['Dwemeri', 'Dwemmeri'],
    ];

    /**
     * @param list<array{key: string, parts: list<string>, spoken: string|null, priority: int, names: list<string>, races: list<string>, tags: list<string>}> $rules
     */
    private function __construct(private readonly array $rules)
    {
    }

    /**
     * Returns a dictionary that changes nothing.
     */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * Builds the dictionary from a list of rules as stored in a setting, optionally followed by the built-in defaults.
     *
     * The rules are checked again, since a stored value may have been written
     * by hand. Which rule speaks a word is chosen in apply(), for that speaker.
     *
     * @throws InvalidArgumentException When the rules are not valid.
     */
    public static function fromRules(mixed $rules, bool $withDefaults): self
    {
        $compiled = [];
        foreach (self::normalizeRules($rules) as $rule) {
            $compiled[] = self::compile($rule, builtin: false);
        }
        if ($withDefaults) {
            foreach (self::DEFAULT_RULES as [$source, $spoken]) {
                $compiled[] = self::compile(['source' => $source, 'spoken' => $spoken, 'enabled' => true], builtin: true);
            }
        }
        $compiled = array_values(array_filter($compiled));

        return new self($compiled);
    }

    /**
     * Checks a list of rules as it is stored in a setting, and returns it trimmed, with "enabled" always set.
     *
     * A rule is an object with "source" and "spoken" texts, an optional boolean
     * "enabled", and optional "npc_names", "races" and "oghma_tags". A global
     * rule is stored with only source, spoken and enabled. Scope lists are
     * omitted when empty. Two rules may not share a source and the same scope.
     *
     * @return list<array{source: string, spoken: string, enabled: bool, npc_names?: list<string>, races?: list<string>, oghma_tags?: list<string>}>
     * @throws InvalidArgumentException When the list or one of its rules is not valid.
     */
    public static function normalizeRules(mixed $rules): array
    {
        if (!is_array($rules) || !array_is_list($rules)) {
            throw new InvalidArgumentException('Pronunciation rules must be a list.');
        }
        if (count($rules) > self::MAX_RULES) {
            throw new InvalidArgumentException('Pronunciation rules hold at most ' . self::MAX_RULES . ' entries.');
        }

        $normalized = [];
        $keys = [];
        foreach ($rules as $index => $rule) {
            $name = 'Pronunciation rule ' . ($index + 1);
            if (!is_array($rule) || array_is_list($rule) || array_diff(array_keys($rule), self::RULE_KEYS) !== []) {
                throw new InvalidArgumentException("{$name} must be an object with only \"source\", \"spoken\", \"enabled\", \"npc_names\", \"races\" and \"oghma_tags\".");
            }
            $enabled = array_key_exists('enabled', $rule) ? $rule['enabled'] : true;
            if (!is_bool($enabled)) {
                throw new InvalidArgumentException("{$name}: \"enabled\" must be a boolean.");
            }
            $source = self::checkedText($rule['source'] ?? null, self::MAX_SOURCE_CHARACTERS, "{$name}: \"source\"");
            $spoken = self::checkedText($rule['spoken'] ?? null, self::MAX_SPOKEN_CHARACTERS, "{$name}: \"spoken\"");
            // Invisible format characters would make a source that looks right but never matches.
            $source = (string) preg_replace('/\s+/u', ' ', $source);
            $parts = preg_match('/\p{Cf}/u', $source) === 1 ? null : self::keyParts($source);
            if ($parts === null) {
                throw new InvalidArgumentException("{$name}: \"source\" must start and end with a letter or digit, without invisible characters.");
            }
            $names = self::scopeValues($rule['npc_names'] ?? null, "{$name}: \"npc_names\"", tags: false);
            $races = self::scopeValues($rule['races'] ?? null, "{$name}: \"races\"", tags: false);
            $tags = self::scopeValues($rule['oghma_tags'] ?? null, "{$name}: \"oghma_tags\"", tags: true);
            $identity = implode("\n", $parts) . "\n" . self::scopeIdentity($names) . "\n" . self::scopeIdentity($races) . "\n" . self::scopeIdentity($tags);
            if (isset($keys[$identity])) {
                throw new InvalidArgumentException("{$name}: \"{$source}\" is already in the list for this scope.");
            }
            $keys[$identity] = true;
            $stored = ['source' => $source, 'spoken' => $spoken, 'enabled' => $enabled];
            if ($names !== []) {
                $stored['npc_names'] = $names;
            }
            if ($races !== []) {
                $stored['races'] = $races;
            }
            if ($tags !== []) {
                $stored['oghma_tags'] = $tags;
            }
            $normalized[] = $stored;
        }

        return $normalized;
    }

    /**
     * Folds a stored Oghma tag list the way a speaker's tags are compared. Over-long or blank tags are skipped.
     *
     * @return list<string>
     */
    public static function knowledgeTagsFromStored(mixed $tags): array
    {
        $values = [];
        foreach (self::tagTokens($tags) as $tag) {
            if ($tag === '' || strlen($tag) > self::MAX_TAG_BYTES) {
                continue;
            }
            $values[strtolower($tag)] = strtolower($tag);
        }

        return array_values($values);
    }

    /**
     * Returns the text with every matched word sequence replaced by its spoken text.
     *
     * An omitted scope matches only rules that name no NPC, race or tag, which
     * is how a preview and a line without a resolved speaker keep today's global
     * rules. A text that is empty, too long, or not valid UTF-8 is returned as
     * it is, and so is a text whose replacements would make it too long.
     */
    public function apply(string $text, ?PronunciationScope $scope = null): string
    {
        $active = $this->active($scope ?? PronunciationScope::none());
        if ($active['spoken'] === [] || $text === '' || strlen($text) > self::MAX_TEXT_BYTES) {
            return $text;
        }
        $parts = preg_split(self::WORD_PATTERN, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $text;
        }

        // Words are at odd positions, each followed by the separator before the next word.
        $keys = [];
        foreach ($parts as $index => $part) {
            $keys[$index] = $index % 2 === 1 ? mb_convert_case($part, MB_CASE_FOLD_SIMPLE, 'UTF-8') : self::separatorKey($part);
        }
        $count = count($parts);
        $result = $parts[0];
        $index = 1;
        while ($index < $count) {
            // Grow the match one word at a time while it can still become a rule, and keep the longest rule.
            $key = $keys[$index];
            $matchKey = null;
            $matchEnd = $index;
            for ($end = $index; ; $end += 2) {
                if (isset($active['spoken'][$key])) {
                    $matchKey = $key;
                    $matchEnd = $end;
                }
                if ($end + 2 >= $count || !isset($active['prefixes'][$key])) {
                    break;
                }
                $key .= $keys[$end + 1] . $keys[$end + 2];
            }
            // The words of a match are skipped, so the spoken text is never matched again.
            $result .= ($matchKey === null ? $parts[$index] : $active['spoken'][$matchKey]) . $parts[$matchEnd + 1];
            $index = $matchEnd + 2;
            if (strlen($result) > self::MAX_TEXT_BYTES) {
                return $text;
            }
        }

        return $result;
    }

    /**
     * @param array{source: string, spoken: string, enabled: bool, npc_names?: list<string>, races?: list<string>, oghma_tags?: list<string>} $rule
     * @return array{key: string, parts: list<string>, spoken: string|null, priority: int, names: list<string>, races: list<string>, tags: list<string>}|null
     */
    private static function compile(array $rule, bool $builtin): ?array
    {
        $names = $rule['npc_names'] ?? [];
        $races = $rule['races'] ?? [];
        $tags = $rule['oghma_tags'] ?? [];
        // A disabled scoped rule matches nobody and suppresses nothing (donor skips disabled rows first).
        if (!$rule['enabled'] && ($names !== [] || $races !== [] || $tags !== [])) {
            return null;
        }
        $parts = self::keyParts($rule['source']);
        if ($parts === null) {
            return null;
        }
        $specificity = ($names !== [] ? 1 : 0) + ($races !== [] ? 1 : 0) + ($tags !== [] ? 1 : 0);

        return [
            'key' => implode('', $parts),
            'parts' => $parts,
            'spoken' => $rule['enabled'] ? $rule['spoken'] : null,
            'priority' => ($builtin ? 0 : self::CUSTOM_PRIORITY) + $specificity,
            'names' => $names,
            'races' => $races,
            'tags' => $tags,
        ];
    }

    /**
     * @return array{spoken: array<string, string>, prefixes: array<string, true>}
     */
    private function active(PronunciationScope $scope): array
    {
        $winners = [];
        foreach ($this->rules as $rule) {
            if (!$this->allows($rule, $scope)) {
                continue;
            }
            $current = $winners[$rule['key']] ?? null;
            // Equal priority keeps the later rule, as the donor does when the new priority is not lower.
            if ($current !== null && $current['priority'] > $rule['priority']) {
                continue;
            }
            $winners[$rule['key']] = $rule;
        }

        $spoken = [];
        $prefixes = [];
        foreach ($winners as $rule) {
            if ($rule['spoken'] === null) {
                continue;
            }
            if ($rule['priority'] === 0 && count($rule['parts']) > 1 && self::containsCustomRule($rule['parts'], $winners)) {
                continue;
            }
            $spoken[$rule['key']] = $rule['spoken'];
            $prefix = $rule['parts'][0];
            $count = count($rule['parts']);
            for ($index = 2; $index < $count; $index += 2) {
                $prefixes[$prefix] = true;
                $prefix .= $rule['parts'][$index - 1] . $rule['parts'][$index];
            }
        }

        return ['spoken' => $spoken, 'prefixes' => $prefixes];
    }

    // Check only the short built-in phrases, after resolving this speaker's overrides.
    private static function containsCustomRule(array $parts, array $winners): bool {
        // Step over separators so a custom "Dagon" can take effect inside "Mehrunes Dagon".
        $count = count($parts);
        for ($start = 0; $start < $count; $start += 2) {
            for ($end = $start; $end < $count; $end += 2) {
                $key = implode('', array_slice($parts, $start, $end - $start + 1));
                $match = $winners[$key] ?? null;
                if ($match !== null && $match['priority'] >= self::CUSTOM_PRIORITY && $match['spoken'] !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array{names: list<string>, races: list<string>, tags: list<string>} $rule
     */
    private function allows(array $rule, PronunciationScope $scope): bool
    {
        if ($rule['names'] !== [] && !self::valueMatches($scope->npcName, $rule['names'])) {
            return false;
        }
        if ($rule['races'] !== [] && !self::valueMatches($scope->race, $rule['races'])) {
            return false;
        }
        if ($rule['tags'] === []) {
            return true;
        }

        $knowledge = [];
        foreach ($scope->knowledgeTags as $tag) {
            if (!is_string($tag)) {
                continue;
            }
            $tag = strtolower(trim($tag));
            if ($tag !== '') {
                $knowledge[$tag] = true;
            }
        }

        if (isset($knowledge['knowall'])) {
            return true;
        }
        foreach ($rule['tags'] as $tag) {
            if (isset($knowledge[$tag])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $allowed
     */
    private static function valueMatches(string $value, array $allowed): bool
    {
        $value = self::fold($value);
        if ($value === '') {
            return false;
        }
        foreach ($allowed as $candidate) {
            if (self::fold($candidate) === $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function scopeValues(mixed $value, string $name, bool $tags): array
    {
        if ($value === null) {
            return [];
        }
        $limit = $tags ? self::MAX_TAG_BYTES : self::MAX_SCOPE_VALUE_BYTES;
        $tokens = [];
        if (is_string($value)) {
            if (!mb_check_encoding($value, 'UTF-8') || preg_match('/\p{Cc}/u', $value) === 1) {
                throw new InvalidArgumentException("{$name} must be text without control characters.");
            }
            $tokens = explode(',', $value);
        } elseif (is_array($value) && array_is_list($value)) {
            foreach ($value as $item) {
                if (!is_string($item) || !mb_check_encoding($item, 'UTF-8') || preg_match('/\p{Cc}/u', $item) === 1) {
                    throw new InvalidArgumentException("{$name} must be a list of text, or one comma-separated text.");
                }
                $tokens[] = $item;
            }
        } else {
            throw new InvalidArgumentException("{$name} must be a list of text, or one comma-separated text.");
        }

        $kept = [];
        foreach ($tokens as $token) {
            $token = (string) preg_replace('/^\s+|\s+$/u', '', $token);
            if ($token === '') {
                continue;
            }
            if (strlen($token) > $limit) {
                throw new InvalidArgumentException("{$name} values must be at most {$limit} bytes.");
            }
            $stored = $tags ? strtolower($token) : $token;
            $kept[self::fold($stored)] = $stored;
        }
        $kept = array_values($kept);
        if (count($kept) > self::MAX_SCOPE_VALUES) {
            throw new InvalidArgumentException("{$name} lists at most " . self::MAX_SCOPE_VALUES . ' values.');
        }
        if (strlen(implode(', ', $kept)) > self::MAX_SCOPE_JOIN_BYTES) {
            throw new InvalidArgumentException("{$name} must join to at most " . self::MAX_SCOPE_JOIN_BYTES . ' bytes.');
        }

        return $kept;
    }

    /**
     * @return list<string>
     */
    private static function tagTokens(mixed $tags): array
    {
        if ($tags === null) {
            return [];
        }
        if (is_string($tags)) {
            return mb_check_encoding($tags, 'UTF-8') ? explode(',', $tags) : [];
        }
        if (!is_array($tags) || !array_is_list($tags)) {
            return [];
        }
        $tokens = [];
        foreach ($tags as $tag) {
            if (is_string($tag) && mb_check_encoding($tag, 'UTF-8')) {
                $tokens[] = $tag;
            }
        }

        return $tokens;
    }

    /**
     * @param list<string> $values
     */
    private static function scopeIdentity(array $values): string
    {
        $folded = array_map(self::fold(...), $values);
        sort($folded);

        return implode("\n", $folded);
    }

    private static function fold(string $value): string
    {
        $value = trim($value);

        return $value === '' ? '' : mb_strtolower($value, 'UTF-8');
    }

    /**
     * Returns a rule text trimmed, after checking it is printable UTF-8 text of 1 to $maxCharacters characters.
     *
     * @throws InvalidArgumentException
     */
    private static function checkedText(mixed $value, int $maxCharacters, string $name): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/\p{Cc}/u', $value) === 1) {
            throw new InvalidArgumentException("{$name} must be text without control characters.");
        }
        $value = (string) preg_replace('/^\s+|\s+$/u', '', $value);
        if ($value === '' || mb_strlen($value, 'UTF-8') > $maxCharacters) {
            throw new InvalidArgumentException("{$name} must hold 1 to {$maxCharacters} characters.");
        }

        return $value;
    }

    /**
     * Returns a source's words, case-folded, and the separators between them, normalized; null when it does not start and end with a word.
     *
     * Words are at even positions; joined, the parts are the key the source is matched by.
     *
     * @return list<string>|null
     */
    private static function keyParts(string $source): ?array
    {
        $parts = preg_split(self::WORD_PATTERN, $source, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false || count($parts) < 3 || $parts[0] !== '' || end($parts) !== '') {
            return null;
        }
        $parts = array_slice($parts, 1, -1);
        foreach ($parts as $index => $part) {
            $parts[$index] = $index % 2 === 0 ? mb_convert_case($part, MB_CASE_FOLD_SIMPLE, 'UTF-8') : self::separatorKey($part);
        }

        return $parts;
    }

    /**
     * Returns a separator as it is compared: typographic apostrophes as plain ones and any run of spaces as one space.
     */
    private static function separatorKey(string $separator): string
    {
        if ($separator === '') {
            return '';
        }

        return (string) preg_replace('/\s+/u', ' ', str_replace("\u{2019}", "'", $separator));
    }
}
