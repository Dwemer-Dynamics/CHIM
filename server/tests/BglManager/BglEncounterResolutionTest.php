<?php

/**
 * Tests Background Life encounter normalization against server-owned roster and inventory facts.
 */
declare(strict_types=1);

namespace Chim\Tests\BglManager;

use Chim\Managers\BglManager\BglEncounterResolution;
use PHPUnit\Framework\TestCase;

final class BglEncounterResolutionTest extends TestCase
{
    /**
     * A proposal may use only the roster's characters, both sides, and at most six of them.
     */
    public function testKeepsTheRosterCharactersAndBothSidesUpToSix(): void
    {
        $roster = [];
        $proposed = [];
        for ($index = 1; $index <= BglEncounterResolution::MAX_PARTICIPANTS; $index++) {
            $refid = sprintf('0000000%d', $index);
            $roster[] = self::candidate($index, '0x' . $index, $index === 2);
            $proposed[] = [
                'refid' => $refid,
                'side' => $index === 2 ? 'defender' : 'aggressor',
                'outcome' => 'unhurt',
            ];
        }
        $before = $roster;
        $normalized = BglEncounterResolution::normalizeCombat([
            'result' => 'victory',
            'winning_side' => ' AGGRESSOR ',
            'narrative' => '  The road was held.  ',
            'participants' => $proposed,
        ], $roster, '0x1', '00000002');

        self::assertSame($before, $roster);
        self::assertNotNull($normalized);
        self::assertSame('victory', $normalized['result']);
        self::assertSame('aggressor', $normalized['winning_side']);
        self::assertSame('The road was held.', $normalized['narrative']);
        self::assertCount(BglEncounterResolution::MAX_PARTICIPANTS, $normalized['participants']);
        self::assertSame(
            ['character_id' => 1, 'refid' => '00000001', 'side' => 'aggressor', 'outcome' => 'unhurt'],
            $normalized['participants']['00000001'],
        );
        self::assertSame('defender', $normalized['participants']['00000002']['side']);
        self::assertSame(['aggressor', 'defender'], array_values(array_unique(array_column($normalized['participants'], 'side'))));

        $proposed[] = ['refid' => '00000007', 'side' => 'defender', 'outcome' => 'unhurt'];
        $roster[] = self::candidate(7, '00000007');
        self::assertNull(BglEncounterResolution::normalizeCombat([
            'result' => 'victory',
            'winning_side' => 'aggressor',
            'participants' => $proposed,
        ], $roster, '00000001', '00000002'));
        self::assertNull(BglEncounterResolution::normalizeCombat([
            'result' => 'victory',
            'winning_side' => 'aggressor',
            'participants' => [$proposed[0]],
        ], $before, '00000001', '00000002'));
    }

    /**
     * Exact sides and outcomes are required, and a copy or an outsider rejects the whole proposal.
     */
    public function testRejectsDuplicatesForeignActorsAndInexactSides(): void
    {
        $roster = [self::candidate(1, '00000001'), self::candidate(2, '00000002', true)];
        $valid = [
            ['refid' => '00000001', 'side' => 'aggressor', 'outcome' => 'unhurt'],
            ['refid' => '00000002', 'side' => 'defender', 'outcome' => 'minor_wound'],
        ];

        self::assertNull(self::combat($roster, [
            $valid[0],
            ['refid' => '00000001', 'side' => 'aggressor', 'outcome' => 'unhurt'],
        ]));
        self::assertNull(self::combat($roster, [
            $valid[0],
            ['refid' => '0000000E', 'side' => 'defender', 'outcome' => 'unhurt'],
        ]));
        self::assertNull(self::combat($roster, [
            ['refid' => '00000001', 'character_id' => 99, 'side' => 'aggressor', 'outcome' => 'unhurt'],
            $valid[1],
        ]));
        self::assertNull(self::combat($roster, [
            ['refid' => '00000001', 'side' => 'defender', 'outcome' => 'unhurt'],
            ['refid' => '00000002', 'side' => 'aggressor', 'outcome' => 'unhurt'],
        ]));
        self::assertNull(self::combat($roster, [
            $valid[0],
            ['refid' => '00000002', 'side' => 'neutral', 'outcome' => 'unhurt'],
        ]));
        self::assertNull(self::combat($roster, [
            $valid[0],
            ['refid' => '00000002', 'side' => 'defender', 'outcome' => 'killed'],
        ]));
        self::assertNull(self::combat($roster, $valid, '00000001', '00000001'));
        self::assertNull(BglEncounterResolution::normalizeCombat([
            'result' => 'victory',
            'winning_side' => 'draw',
            'participants' => $valid,
        ], $roster, '00000001', '00000002'));
        self::assertNull(BglEncounterResolution::normalizeCombat([
            'participants' => $valid,
        ], [self::candidate(1, '00000001'), self::candidate(1, '00000002')], '00000001', '00000002'));

        $inexact = BglEncounterResolution::normalizeCombat([
            'result' => 'Victory',
            'narrative' => '   ',
            'participants' => $valid,
        ], $roster, '00000001', '00000002');
        self::assertNotNull($inexact);
        self::assertSame('interrupted', $inexact['result']);
        self::assertSame('none', $inexact['winning_side']);
        self::assertSame(BglEncounterResolution::DEFAULT_NARRATIVE, $inexact['narrative']);
        self::assertSame(2, $inexact['participants']['00000002']['character_id']);
    }

    /**
     * Each victim keeps a death only when that victim's own facts allow it.
     */
    public function testConvertsADeniedDeathToIncapacitated(): void
    {
        $roster = [
            self::candidate(1, '00000001', true),
            self::candidate(2, '00000002'),
            self::candidate(3, '00000003', true, ['is_essential' => 'true']),
            self::candidate(4, '00000004', true, ['is_protected' => 1]),
            self::candidate(5, '00000005', 'on', ['is_essential' => 'false', 'is_protected' => 'off']),
            self::candidate(6, '00000006', true, ['is_essential' => false]),
        ];
        $normalized = BglEncounterResolution::normalizeCombat([
            'result' => 'victory',
            'winning_side' => 'aggressor',
            'participants' => [
                ['refid' => '00000001', 'side' => 'aggressor', 'outcome' => 'unhurt'],
                ['refid' => '00000002', 'side' => 'defender', 'outcome' => ' Dead '],
                ['refid' => '00000003', 'side' => 'defender', 'outcome' => 'dead'],
                ['refid' => '00000004', 'side' => 'aggressor', 'outcome' => 'dead'],
                ['refid' => '00000005', 'side' => 'aggressor', 'outcome' => 'dead'],
                ['refid' => '00000006', 'side' => 'aggressor', 'outcome' => 'dead'],
            ],
        ], $roster, '00000001', '00000002');

        self::assertNotNull($normalized);
        self::assertSame('incapacitated', $normalized['participants']['00000002']['outcome']);
        self::assertSame('incapacitated', $normalized['participants']['00000003']['outcome']);
        self::assertSame('incapacitated', $normalized['participants']['00000004']['outcome']);
        self::assertSame('dead', $normalized['participants']['00000005']['outcome']);
        self::assertSame('incapacitated', $normalized['participants']['00000006']['outcome']);
        self::assertSame('unhurt', $normalized['participants']['00000001']['outcome']);
    }

    /**
     * Winners who opted in may request eligible stacks, and one bad line rejects the selection.
     */
    public function testSelectsOptedInLootFromVerifiedUnequippedStacks(): void
    {
        $sword = self::item('00012EB7', 'Iron Sword', 2);
        $potion = self::item('00039BE5', 'Potion of Health', 1);
        $encounter = [
            'id' => 41,
            'winning_side' => 'aggressor',
            'participants' => [
                self::candidate(1, '00000001', true, allowsLoot: true),
                self::candidate(2, '00000002', true, allowsLoot: false),
                array_merge(self::candidate(3, '00000003'), [
                    'side' => 'defender',
                    'outcome' => 'incapacitated',
                    'verified' => true,
                    'equipment' => ['weapon' => '00012EB7', 'shield_baseid' => '00013955'],
                    'inventory' => [
                        $sword,
                        self::item('00013955', 'Iron Shield', 1),
                        self::item('0001B01A', 'Quest Note', 1, quest: true),
                        self::item('0003A16A', 'Marked Gem', 1, keywords: ['VendorItemGem', 'QuestGem']),
                        ['baseid' => '0000000F', 'name' => 'Worn Boots', 'count' => 1, 'keywords' => []],
                    ],
                ]),
                array_merge(self::candidate(4, '00000004'), [
                    'side' => 'defender',
                    'outcome' => 'surrendered',
                    'verified' => true,
                    'equipment' => [],
                    'inventory' => [$potion],
                ]),
            ],
        ];
        $before = $encounter;
        $selected = BglEncounterResolution::normalizeLoot($encounter, [
            'encounter_id' => '41',
            'narrative' => 'They took everything.',
            'transfers' => [
                self::transfer('00000003', '00000001', '0x12EB7', 1),
                self::transfer('00000003', '00000001', '00012EB7', 1),
                self::transfer('00000004', '00000001', '00039BE5', 1),
            ],
        ]);

        self::assertSame($before, $encounter);
        self::assertNotNull($selected);
        self::assertSame(['encounter_id', 'requests'], array_keys($selected));
        self::assertSame('41', $selected['encounter_id']);
        self::assertSame([
            [
                'source_character_id' => 3,
                'source_refid' => '00000003',
                'recipient_character_id' => 1,
                'recipient_refid' => '00000001',
                'itemid' => '00012EB7',
                'name' => 'Iron Sword',
                'count' => 2,
            ],
            [
                'source_character_id' => 4,
                'source_refid' => '00000004',
                'recipient_character_id' => 1,
                'recipient_refid' => '00000001',
                'itemid' => '00039BE5',
                'name' => 'Potion of Health',
                'count' => 1,
            ],
        ], $selected['requests']);
        self::assertArrayNotHasKey('transferred', $selected['requests'][0]);
        self::assertArrayNotHasKey('applied_count', $selected['requests'][0]);

        $eligible = BglEncounterResolution::eligibleLoot($encounter['participants'][2]);
        self::assertSame(['00012EB7' => ['itemid' => '00012EB7', 'name' => 'Iron Sword', 'count' => 2]], $eligible);

        self::assertNull(BglEncounterResolution::normalizeLoot($encounter, [
            'encounter_id' => '41',
            'transfers' => [self::transfer('00000003', '00000002', '00012EB7', 1)],
        ]));
        self::assertNull(BglEncounterResolution::normalizeLoot($encounter, [
            'encounter_id' => '41',
            'transfers' => [
                self::transfer('00000004', '00000001', '00039BE5', 1),
                self::transfer('00000003', '00000001', '0001B01A', 1),
            ],
        ]));
        self::assertNull(BglEncounterResolution::normalizeLoot($encounter, [
            'encounter_id' => '41',
            'transfers' => [
                self::transfer('00000003', '00000001', '00012EB7', 2),
                self::transfer('00000004', '00000001', '00012EB7', 1),
            ],
        ]));
        self::assertNull(BglEncounterResolution::normalizeLoot($encounter, [
            'encounter_id' => '41',
            'transfers' => [self::transfer('00000003', '00000001', '00012EB7', 3)],
        ]));
    }

    /**
     * Missing inventory is not an empty inventory, and another encounter's actor or item cannot be requested.
     */
    public function testWithholdsUnverifiedFactsAndCrossEncounterSelections(): void
    {
        self::assertNull(BglEncounterResolution::eligibleLoot([]));
        self::assertNull(BglEncounterResolution::eligibleLoot([
            'verified' => 'true',
            'equipment' => [],
            'inventory' => [self::item('00012EB7', 'Iron Sword', 1)],
        ]));
        self::assertSame([], BglEncounterResolution::eligibleLoot([
            'verified' => true,
            'equipment' => [],
            'inventory' => [self::item('00012EB7', 'Iron Sword', 1, equipped: true)],
        ]));
        self::assertSame([], BglEncounterResolution::eligibleLoot([
            'verified' => true,
            'equipment' => [],
            'inventory' => [
                self::item('00012EB7', 'Iron Sword', 2),
                self::item('00012EB7', 'Iron Sword', 9),
            ],
        ]));

        $verified = array_merge(self::candidate(3, '00000003'), [
            'side' => 'defender',
            'outcome' => 'dead',
            'verified' => true,
            'equipment' => [],
            'inventory' => [self::item('00012EB7', 'Iron Sword', 1)],
        ]);
        $unverified = array_merge(self::candidate(4, '00000004'), [
            'side' => 'defender',
            'outcome' => 'dead',
            'inventory' => [self::item('0000000A', 'Gold', 50)],
        ]);
        $encounter = [
            'id' => 'enc-a',
            'winning_side' => 'aggressor',
            'participants' => [
                self::candidate(1, '00000001', allowsLoot: true),
                $verified,
                $unverified,
            ],
        ];
        $other = [
            'id' => 'enc-b',
            'winning_side' => 'aggressor',
            'participants' => [
                self::candidate(9, '00000009', allowsLoot: true),
                array_merge(self::candidate(8, '00000008'), [
                    'side' => 'defender',
                    'outcome' => 'dead',
                    'verified' => true,
                    'equipment' => [],
                    'inventory' => [self::item('0000000B', 'Foreign Dagger', 1)],
                ]),
            ],
        ];

        self::assertNotNull(BglEncounterResolution::normalizeLoot($encounter, [
            'encounter_id' => 'enc-a',
            'transfers' => [self::transfer('00000003', '00000001', '00012EB7', 1)],
        ]));
        self::assertNull(BglEncounterResolution::normalizeLoot($encounter, [
            'encounter_id' => 'enc-a',
            'transfers' => [self::transfer('00000004', '00000001', '0000000A', 1)],
        ]));
        self::assertNull(BglEncounterResolution::normalizeLoot($encounter, [
            'encounter_id' => 'enc-b',
            'transfers' => [self::transfer('00000003', '00000001', '00012EB7', 1)],
        ]));
        self::assertNull(BglEncounterResolution::normalizeLoot($encounter, [
            'encounter_id' => 'enc-a',
            'transfers' => [self::transfer('00000008', '00000009', '0000000B', 1)],
        ]));
        self::assertNull(BglEncounterResolution::normalizeLoot($other, [
            'encounter_id' => 'enc-b',
            'transfers' => [self::transfer('00000003', '00000009', '00012EB7', 1)],
        ]));
        self::assertNull(BglEncounterResolution::normalizeLoot($encounter, [
            'encounter_id' => 'enc-a',
            'transfers' => [],
        ]));
    }

    /**
     * Builds one server-owned character. Combat fixtures default the first ref to the aggressor.
     *
     * @param array<string, mixed> $stats
     * @return array<string, mixed>
     */
    private static function candidate(
        int $characterId,
        string $refid,
        mixed $allowsLethal = false,
        array $stats = [],
        mixed $allowsLoot = false,
        string $side = 'aggressor',
        string $outcome = 'unhurt',
    ): array {
        $candidate = [
            'character_id' => $characterId,
            'refid' => $refid,
            'allows_lethal' => $allowsLethal,
            'allows_loot' => $allowsLoot,
            'side' => $side,
            'outcome' => $outcome,
        ];
        if ($stats !== []) {
            $candidate['stats'] = $stats;
        }

        return $candidate;
    }

    /**
     * @param list<array<string, mixed>> $roster
     * @param list<array<string, mixed>> $participants
     */
    private static function combat(array $roster, array $participants, string $initiator = '00000001', string $target = '00000002'): ?array
    {
        return BglEncounterResolution::normalizeCombat([
            'result' => 'victory',
            'winning_side' => 'aggressor',
            'participants' => $participants,
        ], $roster, $initiator, $target);
    }

    /**
     * @param list<string> $keywords
     * @return array<string, mixed>
     */
    private static function item(
        string $baseid,
        string $name,
        int $count,
        bool $equipped = false,
        bool $quest = false,
        array $keywords = [],
    ): array {
        return [
            'baseid' => $baseid,
            'name' => $name,
            'count' => $count,
            'equipped' => $equipped,
            'is_quest_item' => $quest,
            'keywords' => $keywords,
        ];
    }

    /**
     * @return array{source_refid: string, recipient_refid: string, itemid: string, count: int}
     */
    private static function transfer(string $source, string $recipient, string $itemid, int $count): array
    {
        return [
            'source_refid' => $source,
            'recipient_refid' => $recipient,
            'itemid' => $itemid,
            'count' => $count,
        ];
    }
}
