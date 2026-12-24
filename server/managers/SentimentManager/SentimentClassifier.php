<?php

/**
 * Turns one directional 17-dimension sentiment vector, plus explicit evidence records, into sentiment labels.
 *
 * Ported from the sentiments proof of concept (RelationshipClassifier::classifyWithStrength()). The vector is the
 * only source of emotional labels; social, historical and behavioural labels need an evidence record with a valid
 * source and supporting text, and are never inferred from the vector. Pure: no database, no clock, no model.
 * Game time is CHIM gamets (WorldManager::GAMETS_PER_DAY per in-game day).
 */
declare(strict_types=1);

namespace Chim\Managers\SentimentManager;

use Chim\Managers\WorldManager\WorldManager;
use InvalidArgumentException;

final class SentimentClassifier
{
    // Enthralled needs two separate dialogue or diary records.
    private const EVIDENCE_CONFIRMATION_COUNTS = ['Enthralled' => 2];

    // The 17 dimensions, each 0..100, independent and directional.
    public const DIMENSIONS = [
        'Love', 'Affection', 'Desire', 'Trust', 'Respect', 'Gratitude', 'Loyalty', 'Protectiveness', 'Admiration',
        'Submission', 'Rivalry',
        'Fear', 'Distrust', 'Resentment', 'Hate', 'Contempt', 'Jealousy',
    ];

    public const CLASSIFICATION_CATEGORIES = ['Relationship', 'SocialRole', 'RelationalAttitude', 'RelationshipStatus', 'RelationshipHistory'];

    public const INFORMATION_SOURCES = ['Sentiment', 'History', 'Context', 'Behaviour', 'Hybrid'];

    // A Hirer contract fades over one in-game year.
    public const HIRER_DECAY_GAMETS = 365 * WorldManager::GAMETS_PER_DAY;

    /**
     * Category and valid evidence sources per label. A non-sentiment label needs an explicit record.
     */
    public const LABEL_METADATA = [
        'Friend' => ['category' => 'Relationship', 'sources' => ['Sentiment']],
        'Close Friend' => ['category' => 'Relationship', 'sources' => ['Sentiment']],
        'Best Friend' => ['category' => 'Relationship', 'sources' => ['Sentiment']],
        'Confidant' => ['category' => 'Relationship', 'sources' => ['Sentiment']],
        'Ally' => ['category' => 'Relationship', 'sources' => ['Sentiment']],
        'Rival' => ['category' => 'Relationship', 'sources' => ['Sentiment']],
        'Enemy' => ['category' => 'Relationship', 'sources' => ['Sentiment']],
        'Foe' => ['category' => 'Relationship', 'sources' => ['Behaviour']],
        'Nemesis' => ['category' => 'Relationship', 'sources' => ['Sentiment']],
        'Lover' => ['category' => 'Relationship', 'sources' => ['Sentiment']],
        'Crush' => ['category' => 'Relationship', 'sources' => ['Sentiment']],
        'Romantic Attachment' => ['category' => 'Relationship', 'sources' => ['Sentiment']],
        'Secret Admirer' => ['category' => 'RelationalAttitude', 'sources' => ['Hybrid']],
        'Familial' => ['category' => 'Relationship', 'sources' => ['Context', 'History'], 'descriptors' => [
            ['min' => 0, 'max' => 39, 'name' => 'Distant Family'],
            ['min' => 40, 'max' => 74, 'name' => 'Close Family'],
            ['min' => 75, 'max' => 100, 'name' => 'Deeply Bonded Family'],
        ]],
        'Professional' => ['category' => 'Relationship', 'sources' => ['Context'], 'descriptors' => [
            ['min' => 0, 'max' => 34, 'name' => 'Occasional Colleague'],
            ['min' => 35, 'max' => 69, 'name' => 'Professional Associate'],
            ['min' => 70, 'max' => 100, 'name' => 'Trusted Colleague'],
        ]],
        'Hirer' => [
            'category' => 'SocialRole',
            'sources' => ['Context', 'History'],
            'descriptors' => [
                ['min' => 80, 'max' => 100, 'name' => 'Active Hirer'],
                ['min' => 50, 'max' => 79, 'name' => 'Fading Hirer'],
            ],
            'decay' => ['type' => 'linear', 'duration' => self::HIRER_DECAY_GAMETS, 'minStrength' => 50],
        ],
        'Transactional' => ['category' => 'Relationship', 'sources' => ['Context', 'History']],
        'Mentor' => ['category' => 'SocialRole', 'sources' => ['Context']],
        'Student' => ['category' => 'SocialRole', 'sources' => ['Context']],
        'Servant' => ['category' => 'SocialRole', 'sources' => ['Context']],
        'Client' => ['category' => 'SocialRole', 'sources' => ['Context']],
        'Patron' => ['category' => 'SocialRole', 'sources' => ['Context']],
        'Protective' => ['category' => 'Relationship', 'sources' => ['Sentiment']],
        'Indebted' => ['category' => 'RelationalAttitude', 'sources' => ['Behaviour', 'History', 'Context'], 'descriptors' => [
            ['min' => 0, 'max' => 34, 'name' => 'Acknowledges a Favour'],
            ['min' => 35, 'max' => 69, 'name' => 'Feels Indebted'],
            ['min' => 70, 'max' => 100, 'name' => 'Deeply Indebted'],
        ]],
        'Fanatical' => ['category' => 'RelationalAttitude', 'sources' => ['Behaviour'], 'descriptors' => [
            ['min' => 0, 'max' => 34, 'name' => 'Devoted'],
            ['min' => 35, 'max' => 69, 'name' => 'Zealous'],
            ['min' => 70, 'max' => 100, 'name' => 'Fanatical'],
        ]],
        'Obsessed' => ['category' => 'RelationalAttitude', 'sources' => ['Behaviour'], 'descriptors' => [
            ['min' => 0, 'max' => 34, 'name' => 'Fascinated'],
            ['min' => 35, 'max' => 69, 'name' => 'Fixated'],
            ['min' => 70, 'max' => 100, 'name' => 'Obsessed'],
        ]],
        'Awed' => ['category' => 'RelationalAttitude', 'sources' => ['Behaviour', 'Context'], 'descriptors' => [
            ['min' => 0, 'max' => 34, 'name' => 'Impressed'],
            ['min' => 35, 'max' => 69, 'name' => 'Awed'],
            ['min' => 70, 'max' => 100, 'name' => 'Reverent'],
        ]],
        'Pitying' => ['category' => 'RelationalAttitude', 'sources' => ['Behaviour'], 'descriptors' => [
            ['min' => 0, 'max' => 34, 'name' => 'Sympathetic'],
            ['min' => 35, 'max' => 69, 'name' => 'Pitying'],
            ['min' => 70, 'max' => 100, 'name' => 'Deeply Pitying'],
        ]],
        'Curious' => ['category' => 'RelationalAttitude', 'sources' => ['Behaviour'], 'descriptors' => [
            ['min' => 0, 'max' => 34, 'name' => 'Interested'],
            ['min' => 35, 'max' => 69, 'name' => 'Curious'],
            ['min' => 70, 'max' => 100, 'name' => 'Intrigued'],
        ]],
        'Dismissive' => ['category' => 'RelationalAttitude', 'sources' => ['Behaviour'], 'descriptors' => [
            ['min' => 0, 'max' => 34, 'name' => 'Indifferent'],
            ['min' => 35, 'max' => 69, 'name' => 'Dismissive'],
            ['min' => 70, 'max' => 100, 'name' => 'Scornful'],
        ]],
        'Enthralled' => ['category' => 'RelationalAttitude', 'sources' => ['Behaviour'], 'descriptors' => [
            ['min' => 0, 'max' => 34, 'name' => 'Intrigued'],
            ['min' => 35, 'max' => 69, 'name' => 'Enthralled'],
            ['min' => 70, 'max' => 100, 'name' => 'Spellbound'],
        ]],
        'Estranged' => ['category' => 'RelationshipStatus', 'sources' => ['History', 'Context']],
        'Betrayed' => ['category' => 'RelationshipHistory', 'sources' => ['History']],
        'Ex-Lover' => ['category' => 'RelationshipHistory', 'sources' => ['History']],
        'Former Master' => ['category' => 'RelationshipHistory', 'sources' => ['History']],
        'Former Student' => ['category' => 'RelationshipHistory', 'sources' => ['History']],
        'Traitor' => ['category' => 'RelationshipHistory', 'sources' => ['History']],
        'Accomplice' => ['category' => 'RelationshipHistory', 'sources' => ['History']],
        'Colleague' => ['category' => 'Relationship', 'sources' => ['Context']],
        'Family-like' => ['category' => 'Relationship', 'sources' => ['Context', 'History']],
        'Shared Intimacy' => ['category' => 'RelationshipStatus', 'sources' => ['Behaviour', 'History', 'Context']],
        'Bedmate' => ['category' => 'RelationshipStatus', 'sources' => ['Behaviour', 'History', 'Context']],
    ];

    public const DEFAULT_THRESHOLDS = [
        'foe_hostility_min' => 20,
        'secret_admirer_interest' => 80,
        'secret_admirer_open_bond' => 50,
        'enthralled_submission_above' => 20,
    ];

    /**
     * Sentiment-derived labels: weights (summing to 1) give a 0..100 strength; minimums, maximums, anyAtLeast
     * and anyBelow add the conditions the formula cannot express; descriptors name each strength range.
     */
    public const LABEL_DEFINITIONS = [
        'Ally' => [
            'minStrength' => 20,
            'weights' => ['Trust' => 0.35, 'Loyalty' => 0.35, 'Affection' => 0.10, 'Respect' => 0.10, 'Gratitude' => 0.10],
            'minimums' => ['Trust' => 15, 'Loyalty' => 15],
            'descriptors' => [
                ['min' => 20, 'max' => 39, 'name' => 'Occasional Ally', 'descriptor' => 'Occasional'],
                ['min' => 40, 'max' => 59, 'name' => 'Moderate Ally', 'descriptor' => 'Moderate'],
                ['min' => 60, 'max' => 79, 'name' => 'Close Ally', 'descriptor' => 'Close'],
                ['min' => 80, 'max' => 100, 'name' => 'Devoted Ally', 'descriptor' => 'Devoted'],
            ],
        ],
        'Protective' => [
            'minStrength' => 20,
            'weights' => ['Protectiveness' => 1.0],
            'descriptors' => [
                ['min' => 20, 'max' => 34, 'name' => 'Mildly Protective'],
                ['min' => 35, 'max' => 69, 'name' => 'Protective'],
                ['min' => 70, 'max' => 100, 'name' => 'Strongly Protective'],
            ],
        ],
        'Friend' => [
            'minStrength' => 20,
            'weights' => ['Affection' => 0.40, 'Trust' => 0.25, 'Love' => 0.15, 'Gratitude' => 0.10, 'Respect' => 0.10],
            'minimums' => ['Affection' => 15],
            'maximums' => ['Hate' => 55, 'Contempt' => 55, 'Resentment' => 55],
            'descriptors' => [
                ['min' => 20, 'max' => 34, 'name' => 'Acquaintance'],
                ['min' => 35, 'max' => 54, 'name' => 'Casual Friend'],
                ['min' => 55, 'max' => 100, 'name' => 'Good Friend'],
            ],
        ],
        'Close Friend' => [
            'minStrength' => 55,
            'weights' => ['Affection' => 0.30, 'Trust' => 0.30, 'Loyalty' => 0.30, 'Gratitude' => 0.10],
            'maximums' => ['Hate' => 55, 'Contempt' => 55],
            'descriptors' => [
                ['min' => 55, 'max' => 74, 'name' => 'Close Friend'],
                ['min' => 75, 'max' => 100, 'name' => 'Very Close Friend'],
            ],
        ],
        'Best Friend' => [
            'minStrength' => 75,
            'weights' => ['Affection' => 0.35, 'Trust' => 0.30, 'Loyalty' => 0.30, 'Love' => 0.05],
            'maximums' => ['Hate' => 55, 'Contempt' => 55],
            'descriptors' => [
                ['min' => 75, 'max' => 89, 'name' => 'Best Friend'],
                ['min' => 90, 'max' => 100, 'name' => 'Dearest Friend'],
            ],
        ],
        'Confidant' => [
            'minStrength' => 30,
            'weights' => ['Trust' => 0.50, 'Affection' => 0.20, 'Loyalty' => 0.15, 'Respect' => 0.10, 'Gratitude' => 0.05],
            'minimums' => ['Trust' => 40],
            'descriptors' => [
                ['min' => 30, 'max' => 49, 'name' => 'Trusted Contact'],
                ['min' => 50, 'max' => 74, 'name' => 'Confidant'],
                ['min' => 75, 'max' => 100, 'name' => 'Close Confidant'],
            ],
        ],
        'Rival' => [
            'minStrength' => 14,
            'weights' => ['Rivalry' => 0.70, 'Respect' => 0.15, 'Admiration' => 0.15],
            'anyAtLeast' => [
                ['Respect' => 40, 'Admiration' => 40, 'Rivalry' => 20],
                ['Rivalry' => 20, 'Resentment' => 30, 'Jealousy' => 30],
            ],
            'descriptors' => [
                ['min' => 14, 'max' => 39, 'name' => 'Competitive Rival'],
                ['min' => 40, 'max' => 64, 'name' => 'Established Rival'],
                ['min' => 65, 'max' => 100, 'name' => 'Fierce Rival'],
            ],
        ],
        'Enemy' => [
            'minStrength' => 25,
            'weights' => ['Hate' => 0.35, 'Resentment' => 0.25, 'Contempt' => 0.20, 'Distrust' => 0.20],
            'anyAtLeast' => [['Hate' => 30, 'Resentment' => 30, 'Contempt' => 30]],
            'descriptors' => [
                ['min' => 25, 'max' => 44, 'name' => 'Antagonist'],
                ['min' => 45, 'max' => 64, 'name' => 'Hostile Enemy'],
                ['min' => 65, 'max' => 84, 'name' => 'Bitter Enemy'],
                ['min' => 85, 'max' => 100, 'name' => 'Archenemy'],
            ],
        ],
        'Nemesis' => [
            'minStrength' => 60,
            'weights' => ['Hate' => 0.40, 'Resentment' => 0.30, 'Contempt' => 0.30],
            'minimums' => ['Hate' => 50],
            'descriptors' => [
                ['min' => 60, 'max' => 79, 'name' => 'Nemesis'],
                ['min' => 80, 'max' => 100, 'name' => 'Sworn Nemesis'],
            ],
        ],
        'Lover' => [
            'minStrength' => 30,
            'weights' => ['Love' => 0.40, 'Desire' => 0.25, 'Affection' => 0.20, 'Trust' => 0.10, 'Loyalty' => 0.05],
            'minimums' => ['Love' => 25, 'Desire' => 25],
            'descriptors' => [
                ['min' => 30, 'max' => 60, 'name' => 'Romantic Interest'],
                ['min' => 61, 'max' => 89, 'name' => 'Beloved'],
                ['min' => 90, 'max' => 100, 'name' => 'Deeply in Love'],
            ],
        ],
        'Crush' => [
            'minStrength' => 30,
            'weights' => ['Desire' => 0.45, 'Love' => 0.35, 'Admiration' => 0.20],
            'anyAtLeast' => [['Desire' => 35, 'Love' => 35]],
            'anyBelow' => ['Trust' => 65, 'Affection' => 65],
            'descriptors' => [
                ['min' => 30, 'max' => 54, 'name' => 'Attraction'],
                ['min' => 55, 'max' => 79, 'name' => 'Infatuation'],
                ['min' => 80, 'max' => 100, 'name' => 'Smitten'],
            ],
        ],
        'Romantic Attachment' => [
            'minStrength' => 50,
            'weights' => ['Love' => 0.50, 'Affection' => 0.25, 'Trust' => 0.25],
            'minimums' => ['Love' => 50, 'Affection' => 65, 'Trust' => 65],
            'descriptors' => [
                ['min' => 50, 'max' => 64, 'name' => 'Emerging Romantic Attachment'],
                ['min' => 65, 'max' => 79, 'name' => 'Romantic Attachment'],
                ['min' => 80, 'max' => 100, 'name' => 'Deep Romantic Attachment'],
            ],
        ],
    ];

    private const FRIEND_TIERS = ['Best Friend', 'Close Friend', 'Friend'];

    /** @var array<string, array<string, mixed>> */
    private array $labelDefinitions;

    /** @var array<string, array<string, mixed>> */
    private array $labelMetadata;

    /** @var array<string, int> */
    private array $thresholds;

    /**
     * Builds the classifier; overrides replace whole definitions, metadata entries or thresholds by key.
     *
     * @param array<string, array<string, mixed>> $labelDefinitionOverrides
     * @param array<string, array<string, mixed>> $labelMetadataOverrides
     * @param array<string, int> $thresholdOverrides
     */
    public function __construct(array $labelDefinitionOverrides = [], array $labelMetadataOverrides = [], array $thresholdOverrides = [])
    {
        $this->labelDefinitions = array_replace(self::LABEL_DEFINITIONS, $labelDefinitionOverrides);
        $this->labelMetadata = array_replace(self::LABEL_METADATA, $labelMetadataOverrides);
        $this->thresholds = array_replace(self::DEFAULT_THRESHOLDS, $thresholdOverrides);
        $this->validateMetadata();
    }

    /**
     * Returns a vector with every dimension at zero, the start of every pair.
     *
     * @return array<string, int>
     */
    public static function zeroVector(): array
    {
        return array_fill_keys(self::DIMENSIONS, 0);
    }

    /**
     * Deterministic 0..100 strength of one sentiment label, ignoring its minimum and conditions.
     *
     * @param array<string, int> $sentiments
     */
    public function strength(string $label, array $sentiments): int
    {
        self::validate($sentiments);
        $definition = $this->labelDefinitions[$label] ?? throw new InvalidArgumentException("No strength definition for label {$label}.");
        $total = 0.0;
        foreach ($definition['weights'] as $dimension => $weight) {
            $total += $sentiments[$dimension] * $weight;
        }

        return max(0, min(100, (int) round($total)));
    }

    /**
     * Labels with an internal strength and a qualitative display name; only the strongest friend tier is kept.
     *
     * $currentGameTime ({gamets, gametm}) lets labels with a decay policy fade; without it nothing decays.
     *
     * @param array<string, int> $sentiments
     * @param list<array<string, mixed>> $evidence
     * @param array{gamets: int, gametm?: int}|null $currentGameTime
     * @return list<array{type: string, category: string, source: string, strength: int|null, descriptor: string|null, displayName: string, evidence?: string, origin?: string}>
     */
    public function classify(array $sentiments, array $evidence = [], ?array $currentGameTime = null): array
    {
        self::validate($sentiments);
        $currentGameTime = self::normalizeGameTime($currentGameTime, 'Current game time');

        $labels = [];
        foreach ($this->labelDefinitions as $type => $definition) {
            if (!self::meetsConditions($definition, $sentiments)) {
                continue;
            }
            $strength = $this->strength($type, $sentiments);
            if ($strength < $definition['minStrength']) {
                continue;
            }
            foreach ($definition['descriptors'] as $range) {
                if ($strength >= $range['min'] && $strength <= $range['max']) {
                    $labels[] = [
                        'type' => $type,
                        'category' => $this->labelMetadata[$type]['category'],
                        'source' => 'Sentiment',
                        'strength' => $strength,
                        'descriptor' => $range['descriptor'] ?? $range['name'],
                        'displayName' => $range['name'],
                    ];
                    break;
                }
            }
        }

        $qualified = [];
        foreach ($this->validateEvidence($evidence) as $record) {
            $record = self::decayEvidence($record, $this->labelMetadata[$record['type']], $currentGameTime);
            if ($record === null || !$this->evidenceMeetsRequirements($record, $sentiments)) {
                continue;
            }
            $qualified[$record['type']][] = $record;
        }
        $types = array_column($labels, 'type');
        foreach ($qualified as $type => $records) {
            if (count($records) < (self::EVIDENCE_CONFIRMATION_COUNTS[$type] ?? 1) || in_array($type, $types, true)) {
                continue;
            }
            $metadata = $this->labelMetadata[$type];
            $descriptor = self::evidenceDescriptor($metadata, $records[0]['strength']);
            $label = [
                'type' => $type,
                'category' => $metadata['category'],
                'source' => $records[0]['source'],
                'strength' => $records[0]['strength'],
                'descriptor' => $descriptor,
                'displayName' => $descriptor ?? $type,
                'evidence' => implode("\n", array_column($records, 'evidence')),
            ];
            if (isset($records[0]['origin'])) {
                $label['origin'] = $records[0]['origin'];
            }
            $labels[] = $label;
        }

        $tier = null;
        foreach (self::FRIEND_TIERS as $candidate) {
            if (in_array($candidate, array_column($labels, 'type'), true)) {
                $tier = $candidate;
                break;
            }
        }

        return $tier === null ? $labels : array_values(array_filter(
            $labels,
            static fn (array $label): bool => !in_array($label['type'], self::FRIEND_TIERS, true) || $label['type'] === $tier
        ));
    }

    /**
     * Checks that a vector holds exactly the 17 dimensions, each an integer from 0 to 100.
     *
     * @param array<string, mixed> $sentiments
     */
    public static function validate(array $sentiments): void
    {
        $missing = array_diff(self::DIMENSIONS, array_keys($sentiments));
        $unexpected = array_diff(array_keys($sentiments), self::DIMENSIONS);
        if ($missing !== [] || $unexpected !== []) {
            throw new InvalidArgumentException('Invalid sentiment vector (' . implode('; ', array_filter([
                $missing === [] ? '' : 'missing: ' . implode(', ', $missing),
                $unexpected === [] ? '' : 'unexpected: ' . implode(', ', $unexpected),
            ])) . ').');
        }
        foreach ($sentiments as $dimension => $score) {
            if (!is_int($score) || $score < 0 || $score > 100) {
                throw new InvalidArgumentException("{$dimension} must be an integer from 0 to 100.");
            }
        }
    }

    /**
     * Validates evidence records; a repeated label is kept once (Enthralled keeps every record, it needs two).
     *
     * The proof of concept threw on a repeated record; a persistent history meets the same fact again, so the
     * first record is kept instead.
     *
     * @param list<array<string, mixed>> $evidence
     * @return list<array{type: string, source: string, evidence: string, strength: int|null, game_time?: array{gamets: int, gametm: int}, origin?: string}>
     */
    private function validateEvidence(array $evidence): array
    {
        $validated = [];
        $seen = [];
        foreach ($evidence as $record) {
            if (!is_array($record)) {
                throw new InvalidArgumentException('Each evidence record must be an array.');
            }
            $type = $record['type'] ?? null;
            $source = $record['source'] ?? null;
            $support = $record['evidence'] ?? null;
            if (!is_string($type) || !isset($this->labelMetadata[$type])) {
                throw new InvalidArgumentException('Evidence refers to an unknown sentiment label.');
            }
            if (!is_string($source) || $source === 'Sentiment' || !in_array($source, $this->labelMetadata[$type]['sources'], true)) {
                throw new InvalidArgumentException("Invalid information source for sentiment label {$type}.");
            }
            if (!is_string($support) || trim($support) === '') {
                throw new InvalidArgumentException("Evidence text is required for sentiment label {$type}.");
            }
            if (isset($seen[$type]) && $type !== 'Enthralled') {
                continue;
            }
            $strength = $record['strength'] ?? null;
            if ($strength !== null && (!is_int($strength) || $strength < 0 || $strength > 100 || !isset($this->labelMetadata[$type]['descriptors']))) {
                throw new InvalidArgumentException("Evidence strength for {$type} must be an integer from 0 to 100 on a label with descriptors.");
            }
            $seen[$type] = true;
            $validated[] = ['type' => $type, 'source' => $source, 'evidence' => $support, 'strength' => $strength]
                + (isset($record['game_time']) ? ['game_time' => self::normalizeGameTime($record['game_time'], "Game time for {$type}")] : [])
                + (isset($record['origin']) && is_string($record['origin']) ? ['origin' => $record['origin']] : []);
        }
        $types = array_column($validated, 'type');
        if (in_array('Mentor', $types, true) && in_array('Student', $types, true)) {
            throw new InvalidArgumentException('Mentor and Student cannot both apply in the same direction and context.');
        }

        return $validated;
    }

    /**
     * Applies a label's decay policy by in-game age; a record below the policy's minimum strength disappears.
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed> $metadata
     * @param array{gamets: int, gametm: int}|null $now
     * @return array<string, mixed>|null
     */
    private static function decayEvidence(array $record, array $metadata, ?array $now): ?array
    {
        $policy = $metadata['decay'] ?? null;
        if ($policy === null || !isset($record['game_time']) || $now === null) {
            return $record;
        }
        $initial = $record['strength'] ?? 100;
        $age = max(0, $now['gamets'] - $record['game_time']['gamets']);
        $current = $policy['type'] === 'linear'
            ? $initial * max(0.0, 1.0 - $age / $policy['duration'])
            : $initial * (0.5 ** ($age / $policy['halfLife']));
        $record['strength'] = max(0, min(100, (int) round($current)));

        return $record['strength'] < $policy['minStrength'] ? null : $record;
    }

    /**
     * Foe needs current combat hostility, Secret Admirer romantic interest that is not openly returned, and
     * Enthralled Submission above the threshold plus a dialogue or diary origin.
     *
     * @param array<string, mixed> $record
     * @param array<string, int> $s
     */
    private function evidenceMeetsRequirements(array $record, array $s): bool
    {
        $t = $this->thresholds;

        return match ($record['type']) {
            'Foe' => max($s['Distrust'], $s['Resentment'], $s['Hate'], $s['Contempt']) >= $t['foe_hostility_min'],
            'Secret Admirer' => ($s['Admiration'] >= $t['secret_admirer_interest'] || $s['Love'] >= $t['secret_admirer_interest'])
                && ($s['Trust'] < $t['secret_admirer_open_bond'] || $s['Affection'] < $t['secret_admirer_open_bond']),
            'Enthralled' => $s['Submission'] > $t['enthralled_submission_above']
                && in_array($record['origin'] ?? null, ['dialogue', 'diary'], true),
            default => true,
        };
    }

    /**
     * Returns the descriptor name of an evidence strength, or null for a categorical label.
     *
     * @param array<string, mixed> $metadata
     */
    private static function evidenceDescriptor(array $metadata, ?int $strength): ?string
    {
        if ($strength === null) {
            return null;
        }
        foreach ($metadata['descriptors'] ?? [] as $range) {
            if ($strength >= $range['min'] && $strength <= $range['max']) {
                return $range['name'];
            }
        }

        return null;
    }

    /**
     * Checks minimums, maximums, anyAtLeast groups and anyBelow of one definition.
     *
     * @param array<string, mixed> $definition
     * @param array<string, int> $s
     */
    private static function meetsConditions(array $definition, array $s): bool
    {
        foreach ($definition['minimums'] ?? [] as $dimension => $minimum) {
            if ($s[$dimension] < $minimum) {
                return false;
            }
        }
        foreach ($definition['maximums'] ?? [] as $dimension => $ceiling) {
            if ($s[$dimension] >= $ceiling) {
                return false;
            }
        }
        foreach ($definition['anyAtLeast'] ?? [] as $group) {
            $met = false;
            foreach ($group as $dimension => $minimum) {
                $met = $met || $s[$dimension] >= $minimum;
            }
            if (!$met) {
                return false;
            }
        }
        if (isset($definition['anyBelow'])) {
            $met = false;
            foreach ($definition['anyBelow'] as $dimension => $ceiling) {
                $met = $met || $s[$dimension] < $ceiling;
            }
            if (!$met) {
                return false;
            }
        }

        return true;
    }

    /**
     * Normalizes {gamets, gametm} to non-negative integers; null stays null.
     *
     * @return array{gamets: int, gametm: int}|null
     */
    private static function normalizeGameTime(mixed $value, string $description): ?array
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !array_key_exists('gamets', $value)) {
            throw new InvalidArgumentException("{$description} must contain an integer gamets value.");
        }
        $result = [];
        foreach (['gamets' => $value['gamets'], 'gametm' => $value['gametm'] ?? 0] as $key => $part) {
            if (is_string($part) && filter_var($part, FILTER_VALIDATE_INT) !== false) {
                $part = (int) $part;
            }
            if (!is_int($part) || $part < 0) {
                throw new InvalidArgumentException("{$description} {$key} must be a non-negative integer.");
            }
            $result[$key] = $part;
        }

        return $result;
    }

    /**
     * Refuses inconsistent metadata, descriptors, decay policies or a sentiment definition without metadata.
     */
    private function validateMetadata(): void
    {
        foreach ($this->labelMetadata as $label => $metadata) {
            $sources = $metadata['sources'] ?? null;
            if (!is_array($metadata) || !in_array($metadata['category'] ?? null, self::CLASSIFICATION_CATEGORIES, true)
                || !is_array($sources) || $sources === [] || array_diff($sources, self::INFORMATION_SOURCES) !== []) {
                throw new InvalidArgumentException("Invalid category or information sources for sentiment label {$label}.");
            }
            foreach ($metadata['descriptors'] ?? [] as $range) {
                if (!is_int($range['min'] ?? null) || !is_int($range['max'] ?? null) || !is_string($range['name'] ?? null)
                    || $range['min'] < 0 || $range['max'] > 100 || $range['min'] > $range['max']) {
                    throw new InvalidArgumentException("Invalid descriptor configuration for sentiment label {$label}.");
                }
            }
            if (isset($metadata['decay'])) {
                $decay = $metadata['decay'];
                $key = ($decay['type'] ?? null) === 'exponential' ? 'halfLife' : 'duration';
                if (!in_array($decay['type'] ?? null, ['linear', 'exponential'], true) || !is_numeric($decay[$key] ?? null)
                    || (float) $decay[$key] <= 0 || !is_int($decay['minStrength'] ?? null) || !isset($metadata['descriptors'])) {
                    throw new InvalidArgumentException("Invalid evidence decay configuration for sentiment label {$label}.");
                }
            }
        }
        foreach (array_keys($this->labelDefinitions) as $label) {
            if (!in_array('Sentiment', $this->labelMetadata[$label]['sources'] ?? [], true)) {
                throw new InvalidArgumentException("Strength-based sentiment label {$label} must support Sentiment.");
            }
        }
    }
}
