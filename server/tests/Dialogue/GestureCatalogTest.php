<?php

/**
 * Tests the global vanilla gesture catalog: its 36 donor variants, the playable cues and the pick, against PostgreSQL.
 *
 * The table is built by its own migration, not the mapping, so the checks
 * that keep an untried or recordless variant from being enabled are tested too.
 */
declare(strict_types=1);

namespace Chim\Tests\Dialogue;

use Chim\Core\Entities\System\GesturePack;
use Chim\Core\Entities\System\GestureVariant;
use Chim\Core\Entities\System\GestureVariantAdmin;
use Chim\Managers\DialogueManager\ResolvedGesture;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use LogicException;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class GestureCatalogTest extends TestCase
{
    private ?PostgresTestSchema $schema = null;

    /**
     * Builds the catalog table with its migration in a temporary schema, or skips without PostgreSQL.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        // Each test opts in to the clips it exercises.
        $this->schema->connection->executeStatement('UPDATE core_gesture_variant SET enabled = FALSE');
    }
    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /** A preview cannot enable a clip. Delivery rechecks the installed mapping, gender and switch. */
    public function testCustomClipRequiresCurrentActorAndMapping(): void
    {
        $csv = "id,name,category,mod,animation,gender,enabled\n"
            . 'Nod,Nod,nod,Example,Animations\Nod.hkx,female,true';
        $preview = GesturePack::transfer(['action' => 'preview', 'value' => $csv]);
        $this->assertSame([], GesturePack::clips());
        $token = GesturePack::token($preview['rows'][0]);
        GesturePack::transfer(['action' => 'import', 'value' => $csv]);
        $input = [
            'type' => 'dialogue.request', ResolvedGesture::REQUEST_FIELD => true,
            'dialogue' => ['input_mode' => 'voice'], 'routing' => ['target_mode' => 'direct'],
        ];
        $line = static fn (array $request): ?array => ResolvedGesture::forDeliveredLine(
            $request, 'nod', 0, '00000014', '00000014', true, false, false
        );
        $this->assertNull($line($input));
        $input['custom_gestures'] = ['tokens' => [$token], 'gender' => 'male'];
        $this->assertNull($line($input));
        $input['custom_gestures']['gender'] = 'female';
        $this->assertSame(['Nod' => 'nod'], ResolvedGesture::offeredCategories($input, '00000014'));
        $this->assertSame(['cue' => 'nod', 'custom_token' => $token], $line($input));
        GestureVariantAdmin::setEnabled(['key' => 'custom:Nod', 'enabled' => false]);
        GesturePack::transfer(['action' => 'import', 'value' => $csv]);
        $this->assertNull($line($input));
    }

    /**
     * All 36 donor variants are stored once, disabled and pending, with their provenance.
     */
    public function testStoresAllDonorVariantsDisabledAndPending(): void
    {
        $variants = GestureVariant::all();

        $this->assertCount(36, $variants);
        $this->assertSame(range(1, 36), array_map(static fn (GestureVariant $v): int => $v->getDonorRow(), $variants));
        foreach ($variants as $variant) {
            $this->assertFalse($variant->isEnabled(), $variant->getDonorIdentity());
            $this->assertFalse($variant->isPlayable(), $variant->getDonorIdentity());
            $this->assertSame(GestureVariant::STATUS_PENDING, $variant->getQualificationStatus());
            $this->assertNotSame('', $variant->getQualificationNote());
        }
        $byMatch = [];
        foreach ($variants as $variant) {
            $byMatch[$variant->getRecordMatch()][] = $variant->getDonorIdentity();
        }
        $this->assertSame(['SarcasticMove', 'HappyDialogue', 'AngryDialogue'], $byMatch[GestureVariant::MATCH_EVENT_ONLY]);
        $this->assertCount(33, $byMatch[GestureVariant::MATCH_EDITOR_ID]);

        $expressive = GestureVariant::findByDonorIdentity('SarcasticMove');
        $this->assertSame('IdleDialogueExpressiveStart', $expressive->getDonorEvent());
        $this->assertSame('TalkingExpressive', $expressive->getRecordEditorId());
        $this->assertSame('Skyrim.esm', $expressive->getPlugin());
        $this->assertSame('0002A060', $expressive->getLocalFormId());
        $chin = GestureVariant::findByDonorIdentity('HandOnChinGesture');
        $this->assertSame('Dawnguard.esm', $chin->getPlugin());
        $this->assertSame('0000D287', $chin->getLocalFormId());
        $this->assertSame('IdleDialogueHandOnChinGesture', $chin->getRecordEditorId());
    }

    /**
     * The three cues the answer already allows keep their meaning, and only equivalent variants share a cue.
     */
    public function testKeepsExistingCueMeaningsAndGroupsOnlyEquivalentVariants(): void
    {
        $cues = [];
        foreach (GestureVariant::all() as $variant) {
            $cues[$variant->getCueKey()][] = $variant->getDonorIdentity();
        }

        $this->assertCount(29, $cues);
        $this->assertSame(['PointClose'], $cues['point_hand']);
        $this->assertSame(['Applause1', 'Applause2', 'Applause3', 'Applause4'], $cues['applause']);
        $this->assertSame(['ArmsRaised'], $cues['hands_up']);
        $this->assertSame(['ApplauseSarcastic'], $cues['applause_sarcastic']);
        $this->assertSame(['PointFar', 'PointFar2'], $cues['point_far']);
        $this->assertSame(['NervousDialogue', 'NervousDialogue1', 'NervousDialogue2', 'NervousDialogue3'], $cues['nervous_talk']);
        $this->assertSame(['Nervous'], $cues['nervous']);
        $shared = array_filter($cues, static fn (array $donors): bool => count($donors) > 1);
        $this->assertSame(['nervous_talk', 'applause', 'point_far'], array_keys($shared));
    }

    /**
     * Nothing can be played until an author qualifies and enables a variant.
     */
    public function testOffersNoCueBeforeQualification(): void
    {
        $this->assertSame([], GestureVariant::enabledCueKeys());
        $this->assertNull(GestureVariant::pickForCue('applause'));
        $this->assertNull(GestureVariant::pickForCue('point_hand'));

        $this->expectException(LogicException::class);
        GestureVariant::findByDonorIdentity('Applause1')->resolvedGesture();
    }

    /**
     * The database refuses to enable rejected variants.
     */
    public function testRefusesToEnableRejectedVariants(): void
    {
        $connection = $this->schema->connection;
        foreach (['Applause1', 'HandOnChinGesture'] as $donor) {
            $status = 'rejected';
            try {
                $connection->executeStatement(
                    'UPDATE core_gesture_variant SET enabled = TRUE, qualification_status = :status WHERE donor_identity = :donor',
                    ['status' => $status, 'donor' => $donor]
                );
                $this->fail("{$donor} was enabled.");
            } catch (DriverException $exception) {
                $this->assertStringContainsString('core_gesture_variant_enabled_check', $exception->getMessage());
            }
        }
        $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM core_gesture_variant WHERE enabled'));
    }

    /**
     * Once qualified and enabled, a cue is offered and one of its playable variants is picked.
     */
    public function testPicksOneQualifiedVariantOfAnEnabledCue(): void
    {
        $this->qualifyAndEnable(['Applause1', 'Applause3', 'SarcasticMove']);
        $this->schema->connection->executeStatement(
            "UPDATE core_gesture_variant SET qualification_status = 'qualified' WHERE donor_identity = 'Applause2'"
        );

        $this->assertSame(['applause', 'sarcastic_move'], GestureVariant::enabledCueKeys());
        $this->assertSame(['applause'], GestureVariant::enabledCueKeys(1));
        $picked = [];
        $randomizer = new Randomizer(new Mt19937(7));
        for ($i = 0; $i < 40; $i++) {
            $picked[GestureVariant::pickForCue('applause', $randomizer)->getDonorIdentity()] = true;
        }
        ksort($picked);
        $this->assertSame(['Applause1', 'Applause3'], array_keys($picked));

        $this->assertSame(
            ['cue' => 'applause', 'variant' => 'Applause3', 'event' => 'IdleApplaud4', 'plugin' => 'Skyrim.esm', 'form_id' => '000D8732'],
            GestureVariant::findByDonorIdentity('Applause3')->resolvedGesture()
        );
        $this->assertSame('event_only', GestureVariant::pickForCue('sarcastic_move')->getRecordMatch());
        $this->assertNull(GestureVariant::pickForCue('hands_up'));
        $this->assertNull(GestureVariant::pickForCue('Applause'));
        $this->assertNull(GestureVariant::pickForCue("applause' OR 1=1"));
    }

    /**
     * An opted-in direct audio line receives the picked record; other lines do not.
     */
    public function testDeliversAResolvedGestureOnlyForAnOptedInDirectLine(): void
    {
        $this->qualifyAndEnable(['Applause3']);
        $input = [
            'type' => 'dialogue.request',
            ResolvedGesture::REQUEST_FIELD => true,
            'dialogue' => ['input_mode' => 'voice'],
            'routing' => ['target_mode' => 'direct'],
        ];
        $line = static fn (array $request, mixed $cue, bool $audio = true, bool $multipart = false, bool $bound = false, int $index = 0): ?array =>
            ResolvedGesture::forDeliveredLine($request, $cue, $index, '00000014', '00000014', $audio, $multipart, $bound);

        $this->assertSame(
            ['cue' => 'applause', 'variant' => 'Applause3', 'event' => 'IdleApplaud4', 'plugin' => 'Skyrim.esm', 'form_id' => '000D8732'],
            $line($input, 'applause')
        );
        $silent = $input;
        unset($silent[ResolvedGesture::REQUEST_FIELD]);
        $this->assertNull($line($silent, 'applause'));
        $this->assertNull($line($input, 'applause', audio: false));
        $this->assertNull($line($input, 'applause', multipart: true));
        $this->assertNull($line($input, 'applause', bound: true));
        $this->assertNull($line($input, 'applause', bound: ResolvedGesture::actionBound('toast', false, false, false)));
        $this->assertNull($line($input, 'applause', index: 1));
        $this->assertNull($line($input, 'wave_hand'));
        $this->assertNull($line($input, 'point_hand'));
        $grouped = $input;
        $grouped['routing']['target_mode'] = 'group';
        $this->assertNull($line($grouped, 'applause'));
    }

    /**
     * Marks the given donor variants qualified and enabled, as an author would after trying them in the game.
     *
     * @param list<string> $donors
     */
    private function qualifyAndEnable(array $donors): void
    {
        foreach ($donors as $donor) {
            $this->schema->connection->executeStatement(
                "UPDATE core_gesture_variant SET qualification_status = 'qualified', enabled = TRUE, updated_at = NOW() "
                . 'WHERE donor_identity = :donor',
                ['donor' => $donor]
            );
        }
    }

}
