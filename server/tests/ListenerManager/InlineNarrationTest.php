<?php

/**
 * Covers the leading direction, history, receipts and generated player voice for inline narration.
 */
declare(strict_types=1);

namespace Chim\Tests\ListenerManager;

use Chim\Managers\CharacterManager\PlayerRespeech;
use Chim\Managers\ContextManager\DialogueContext;
use Chim\Managers\ContextManager\DialogueContextRequest;
use Chim\Managers\ListenerManager\InlineNarration;
use Chim\Managers\ListenerManager\InlineNarrationAudio;
use Chim\Managers\ListenerManager\InlineNarrationReceipt;
use Chim\Managers\ListenerManager\Listener;
use Chim\Managers\ListenerManager\ReplyChunker;
use Chim\Managers\ListenerManager\ReplyLineLimits;
use Chim\Managers\PromptManager\PromptManager;
use Chim\Managers\PromptManager\PromptTemplateCatalog;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class InlineNarrationTest extends TestCase
{
    public function testOneLeadingDirectionStaysApartFromLaterEmphasis(): void
    {
        $line = "*She lowers her voice.* Stay *very* close. *She nods.* **Now.** 3*4";
        $narrator = (new InlineNarration(InlineNarration::NARRATOR, true, true))->project($line, true);
        $npc = (new InlineNarration(InlineNarration::NPC, true, false))->project($line, true);
        $text = (new InlineNarration(InlineNarration::TEXT_ONLY, true, false))->project($line, true);

        self::assertSame(['She lowers her voice.'], $narrator['narration']);
        self::assertSame(['narration', 'npc'], array_column($narrator['parts'], 'role'));
        self::assertSame(['narrator', 'npc'], array_column($narrator['parts'], 'audio'));
        self::assertSame('Stay very close. She nods. Now. 3*4', $narrator['speech']);
        self::assertStringContainsString('*She lowers her voice.*', $narrator['context']);
        self::assertStringContainsString('Stay *very* close.', $narrator['context']);

        self::assertSame(['narration', 'npc'], array_column($npc['parts'], 'role'));
        self::assertSame(['npc', 'npc'], array_column($npc['parts'], 'audio'));
        self::assertSame('', $npc['parts'][0]['history']);
        self::assertSame($npc['speech'], $npc['context']);

        self::assertNull($text['parts'][0]['speech']);
        self::assertSame('none', $text['parts'][0]['audio']);
        self::assertSame('*She lowers her voice.*', $text['parts'][0]['subtitle']);

        $later = (new InlineNarration(InlineNarration::NARRATOR, true, false))->project('*very* close.', true, false);
        self::assertSame([], $later['narration']);
        self::assertSame('very close.', $later['speech']);
    }

    public function testDirectionOnlyRemainsWhenHistoryIsOff(): void
    {
        $projected = (new InlineNarration(InlineNarration::TEXT_ONLY, true, false))->project('*She waits.*', true);

        self::assertSame('', $projected['context']);
        self::assertSame('', $projected['speech']);
        self::assertCount(1, $projected['parts']);
        self::assertSame('narration', $projected['parts'][0]['role']);
        self::assertSame('', $projected['parts'][0]['history']);
    }

    public function testUtf8DirectionIsNotCutAndBrokenUtf8IsRefused(): void
    {
        $projected = (new InlineNarration(InlineNarration::NARRATOR, true, false))->project('*她放低声音。* 靠近。', true);

        self::assertSame('她放低声音。', $projected['narration'][0]);
        self::assertSame('靠近。', $projected['speech']);
        $this->expectException(InvalidArgumentException::class);
        (new InlineNarration(InlineNarration::NARRATOR))->project("*\xC3", true);
    }

    public function testGeneratedPlayerVoiceDropsUnexpectedDirectionsOnly(): void
    {
        self::assertSame('Hello there.', InlineNarration::respeechVoice('*She leans in.* Hello there.', false));
        self::assertSame('She leans in. Hello there.', InlineNarration::respeechVoice('*She leans in.* Hello there.', true));
        self::assertSame(
            'Oh, yeah... I feel very relaxed!',
            InlineNarration::respeechVoice('Anna: **(smiles softly)** Oh, yeah... I feel very relaxed!', false, 'Anna')
        );
        self::assertSame(
            '*A shiver runs down his spine.* Sven.',
            InlineNarration::respeechText('(A shiver runs down his spine.) Rangroo: Sven.', true, 'Rangroo')
        );
        self::assertSame('Hello there.', InlineNarration::playerVoiceText('*She leans in.* Hello there.', 'skip_actions'));
        self::assertSame('Bold 3*4.', InlineNarration::playerVoiceText('**Bold** 3*4.', 'skip_actions'));
        self::assertSame('Fine.', InlineNarration::spokenOnly('*She nods.* (laughs) Fine.'));
        self::assertSame('Fine.', InlineNarration::spokenOnly('*sighs* Fine.'));
        self::assertSame('She sighs.', InlineNarration::spokenOnly('She sighs.'));
        self::assertSame('I do not trust you.', InlineNarration::spokenOnly('I do *not* trust you.'));
        self::assertSame('Never trust that agent.', InlineNarration::spokenOnly('*Never* trust that agent.'));
        self::assertSame('Not again.', InlineNarration::spokenOnly('*Not* again.'));
        self::assertSame("Well? You gonna say somethin' or just stare?", InlineNarration::spokenOnly(
            "*Let out an exasperated sigh, then say,* 'Well? You gonna say somethin' or just stare?'"
        ));
        self::assertSame('My dear, come in.', InlineNarration::spokenOnly('*My dear,* come in.'));
        self::assertStringContainsString('Do not add narration or stage directions.', PlayerRespeech::instructions(false));
        self::assertStringContainsString('one brief observable third-person direction', PlayerRespeech::instructions(true));
        self::assertStringNotContainsString('You may keep', PlayerRespeech::instructions(false));
    }

    public function testReceiptUsesServerProofAndRejectsImpossibleAudio(): void
    {
        $proof = [
            'playthrough_id' => 'play',
            'session_id' => 'save',
            'chain_id' => 'chain',
            'request_id' => 'request',
            'parts' => [
                ['index' => 0, 'role' => 'narration', 'history' => '', 'audio' => false],
                ['index' => 1, 'role' => 'npc', 'history' => 'Stay close.', 'audio' => true],
            ],
        ];
        $receipt = [
            'playthrough_id' => 'play', 'session_id' => 'save', 'chain_id' => 'chain', 'request_id' => 'request',
        ];

        $full = InlineNarrationReceipt::decide($proof, ['subtitle_completed', 'audio_completed'], $receipt + ['status' => 'spoken']);
        $fallback = InlineNarrationReceipt::decide($proof, ['subtitle_completed', 'subtitle_completed'], $receipt + ['status' => 'spoken']);
        $partial = InlineNarrationReceipt::decide($proof, ['subtitle_completed', 'none'], $receipt + ['status' => 'skipped']);
        $shown = InlineNarrationReceipt::decide($proof, ['none', 'subtitle_completed'], $receipt + ['status' => 'skipped']);
        $impossible = InlineNarrationReceipt::decide($proof, ['audio_completed', 'audio_completed'], $receipt + ['status' => 'spoken']);
        $mislabeled = InlineNarrationReceipt::decide($proof, ['subtitle_completed', 'none'], $receipt + ['status' => 'spoken']);
        $clientText = InlineNarrationReceipt::decide($proof, ['subtitle_completed', 'audio_completed'], $receipt + ['status' => 'spoken']);

        self::assertTrue($full['ok'] && $full['full'] && $full['history'] === 'Stay close.');
        self::assertTrue($fallback['ok'] && $fallback['full'] && $fallback['history'] === 'Stay close.');
        self::assertTrue($partial['ok'] && $partial['full'] === false && $partial['history'] === '');
        self::assertTrue($shown['ok'] && $shown['full'] === false && $shown['history'] === 'Stay close.');
        self::assertFalse($impossible['ok']);
        self::assertFalse($mislabeled['ok']);
        self::assertSame($full, $clientText);
        self::assertSame('Stay close.', InlineNarrationReceipt::historyText($proof));
        $proof['parts'][1]['history'] = 'Stay *very* close.';
        $proof['parts'][1]['npc_speech'] = 'Stay very close.';
        $proof['parts'][1]['npc'] = true;
        self::assertSame('Stay *very* close.', InlineNarrationReceipt::historyText($proof));
        self::assertSame('Stay very close.', InlineNarrationReceipt::npcSpeechText($proof));
        $onlyDirection = InlineNarrationReceipt::decide($proof, ['subtitle_completed', 'none'], $receipt + ['status' => 'skipped']);
        self::assertSame('', $onlyDirection['history']);
    }

    public function testNarratorSelectionIgnoresObjectsAndKeepsConnectorDefault(): void
    {
        $definitions = [
            'guide' => ['voice' => 'narrator-voice', 'profile_id' => 7],
            'door' => ['voice' => 'door-voice', 'profile_id' => null],
            'quiet' => ['voice' => '', 'profile_id' => null],
            'broken' => ['voice' => 4, 'profile_id' => null],
        ];
        $lookup = static fn (string $narrator, string $definition): ?array => $definitions[$definition] ?? null;
        $selected = [
            'selected' => 'guide',
            'narrators' => ['guide' => ['definition' => 'guide']],
        ];

        self::assertSame(
            ['profile_id' => 7, 'voice' => 'narrator-voice'],
            InlineNarrationAudio::selection($selected, $lookup)
        );
        self::assertSame(
            ['profile_id' => null, 'voice' => ''],
            InlineNarrationAudio::selection([
                'selected' => 'quiet',
                'narrators' => ['quiet' => ['definition' => 'quiet']],
            ], $lookup)
        );
        self::assertNull(InlineNarrationAudio::selection([
            'selected' => 'broken',
            'narrators' => ['broken' => ['definition' => 'broken']],
        ], $lookup));
    }

    public function testEnabledPromptAllowsOneDirectionAndOffDoesNot(): void
    {
        $context = new DialogueContext(new DialogueContextRequest('3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77', 10, 0), [], [], 0, []);
        $manager = new PromptManager();
        $off = $manager->render($context, 'Lydia')[0]['content'];
        $on = $manager->render(
            $context,
            'Lydia',
            generalInstructionsTemplate: PromptManager::INLINE_NARRATION_INSTRUCTIONS
        )[0]['content'];

        self::assertStringContainsString('never describe actions or narrate', $off);
        self::assertStringNotContainsString('never describe actions or narrate', $on);
        self::assertStringContainsString('one brief optional observable third-person direction', $on);
        self::assertStringContainsString('never a gesture or an action', $on);
        self::assertStringContainsString('Keep replies short and natural, as spoken dialogue.', $on);
        $this->expectException(InvalidArgumentException::class);
        PromptManager::generalInstructionsTemplate('../general_instructions');
    }

    public function testInlineNarrationWordingIsEditableAndFormatGuidanceStays(): void
    {
        // The existing override edits reply style and leaves the one-direction format in place.
        $detail = (new PromptTemplateCatalog())->detail(PromptManager::INLINE_NARRATION_INSTRUCTIONS);

        self::assertIsArray($detail);
        self::assertTrue($detail['editable']);
        self::assertSame('replace', $detail['wording_mode']);
        self::assertSame('Keep replies short and natural, as spoken dialogue.', $detail['source']);
        self::assertStringContainsString('one brief optional observable third-person direction', $detail['protected_format']);
        self::assertStringContainsString('never a gesture or an action', $detail['protected_format']);
        self::assertStringContainsString('Use only what {{npc}} knows', $detail['protected_format']);

        $narrator = (new PromptTemplateCatalog())->detail(PromptManager::INLINE_NARRATION_NARRATOR);
        $npc = (new PromptTemplateCatalog())->detail(PromptManager::INLINE_NARRATION_NPC);
        self::assertIsArray($narrator);
        self::assertIsArray($npc);
        self::assertTrue($narrator['editable'] && $npc['editable']);
        self::assertStringContainsString('Write the next line as prose', $narrator['source']);
        self::assertStringContainsString('Write the next spoken line', $npc['source']);
        self::assertStringContainsString('one brief optional observable third-person direction', $narrator['protected_format']);
        self::assertStringContainsString('one brief optional observable third-person direction', $npc['protected_format']);
        self::assertSame(
            PromptManager::INLINE_NARRATION_INSTRUCTIONS,
            PromptManager::preferredInlineNarrationTemplate('narrator', false, true)
        );
        self::assertSame(
            PromptManager::INLINE_NARRATION_NARRATOR,
            PromptManager::preferredInlineNarrationTemplate('narrator', true)
        );
        self::assertSame(
            PromptManager::INLINE_NARRATION_INSTRUCTIONS,
            PromptManager::preferredInlineNarrationTemplate('text_only', false, true)
        );
        self::assertSame(
            PromptManager::INLINE_NARRATION_NPC,
            PromptManager::preferredInlineNarrationTemplate('text_only', true)
        );
        self::assertSame(PromptManager::INLINE_NARRATION_NPC, PromptManager::inlineNarrationTemplate('npc'));
        self::assertSame(PromptManager::INLINE_NARRATION_NPC, PromptManager::preferredInlineNarrationTemplate('npc', false));
    }

    public function testOffDropsKnownEmotesOnlyAndLeavesOtherAsterisks(): void
    {
        // Only complete single-mark emotes are removed, so emphasis and literal text survive.
        self::assertSame('Hello there.', InlineNarration::withoutKnownEmotes('*smiles* Hello there.'));
        self::assertSame('Hello there.', InlineNarration::withoutKnownEmotes('Hello *smiles* there.'));
        self::assertSame('', InlineNarration::withoutKnownEmotes('*Smirks* *smile*'));
        self::assertSame('*SMILES* Hello.', InlineNarration::withoutKnownEmotes('*SMILES* Hello.'));
        self::assertSame('**smiles**  Hello.', InlineNarration::withoutKnownEmotes('**smiles**  Hello.'));
        self::assertSame('*She sighs.* I *really* mean it.', InlineNarration::withoutKnownEmotes('*She sighs.* I *really* mean it.'));

        self::assertSame('Hello there.', InlineNarration::withoutKnownEmotes('*smiles*, Hello there.'));
        self::assertSame('Fine, fine.', InlineNarration::withoutKnownEmotes('Fine *smiles*, fine.'));

        // A reply containing only an emote never allocates an empty playback segment.
        $listener = new Listener('Player', '00000014');
        $chunker = new ReplyChunker(static fn (): Listener => $listener, cleanLine: InlineNarration::withoutKnownEmotes(...));
        self::assertSame([], $chunker->feed('*smiles*.'));
        self::assertSame([], $chunker->finish());
    }

    public function testOffCleanupRetainsTheLastSpokenLineWhenTheReplyEndsWithAnEmote(): void
    {
        // A reply that already streamed still needs a final spoken line to close playback.
        $first = 'Welcome to my humble shop, traveler, please do come in.';
        $last = str_repeat('Take your time looking through the wares, if you will, ', 3) . 'and ask if you need anything.';
        $listener = new Listener('Player', '00000014');
        $chunker = new ReplyChunker(static fn (): Listener => $listener, cleanLine: InlineNarration::withoutKnownEmotes(...));
        $streamed = [];
        foreach (str_split("$first $last *smiles*", 7) as $fragment) {
            array_push($streamed, ...$chunker->feed($fragment));
        }
        $tail = $chunker->finish();

        self::assertNotEmpty($streamed);
        self::assertNotEmpty($tail);
        self::assertSame("$first $last", implode(' ', array_column(array_merge($streamed, $tail), 'text')));

        $plain = new ReplyChunker(
            static fn (): Listener => $listener,
            cleanLine: InlineNarration::spokenOnly(...),
            hasSpokenTail: InlineNarration::hasUnmarkedSpeech(...)
        );
        self::assertSame([$first], array_column($plain->feed("$first Come in"), 'text'));
        self::assertSame(['Come in.'], array_column(array_merge($plain->feed('. *smiles*'), $plain->finish()), 'text'));
    }

    public function testWrappedReplyKeepsSpokenWordsAndLeavesPureNarrationWhole(): void
    {
        $mixed = '*A satisfied sigh escapes her lips as she surveys the fallen undead. Indeed, my Lord. A rather efficient clearing, if I do say so myself*';
        $ready = '*My grip tightens on my bowstring, the familiar tension a welcome sensation. I am ready, my lord.*';
        $scene = "*A slight chuckle escapes me as I straighten a few more apples. 'Wow,' you say? I hope that is a good wow.*";
        $narrator = new InlineNarration(InlineNarration::NARRATOR, true, true);

        $salvaged = $narrator->project($mixed, true);
        self::assertSame(['A satisfied sigh escapes her lips as she surveys the fallen undead.'], $salvaged['narration']);
        self::assertSame('Indeed, my Lord. A rather efficient clearing, if I do say so myself', $salvaged['speech']);

        $answered = $narrator->project($ready, true);
        self::assertSame(['My grip tightens on my bowstring, the familiar tension a welcome sensation.'], $answered['narration']);
        self::assertSame('I am ready, my lord.', $answered['speech']);

        $kept = $narrator->project($scene, true);
        self::assertSame('', $kept['speech']);
        self::assertStringContainsString('you say', $kept['narration'][0]);

        $bold = $narrator->project('**She nods.** Fine. I *really* mean it.', true);
        self::assertSame([], $bold['narration']);
        self::assertSame('She nods. Fine. I really mean it.', $bold['speech']);
        self::assertStringContainsString('I *really* mean it.', $bold['context']);
        self::assertStringContainsString('**She nods.**', $bold['context']);
    }

    public function testOpenAsteriskSpanStaysOneLineUntilItCloses(): void
    {
        $listener = new Listener('Player', '00000014');
        $limits = new ReplyLineLimits(30, 30, 200, 20);
        $wrapped = '*A satisfied sigh escapes her lips as she surveys the fallen undead. Indeed, my Lord. A rather efficient clearing, if I do say so myself*';
        $held = new ReplyChunker(static fn (): Listener => $listener, $limits, true);
        self::assertSame([], $held->feed($wrapped));
        $lines = $held->finish();
        self::assertCount(1, $lines);
        self::assertSame($wrapped, $lines[0]['text']);

        $long = new ReplyChunker(static fn (): Listener => $listener, $limits, true);
        $lines = array_merge($long->feed('*' . str_repeat('An unclosed line that still has ordinary sentence ends. ', 12)), $long->finish());
        self::assertGreaterThan(1, count($lines));
        foreach ($lines as $line) {
            self::assertLessThanOrEqual(200, mb_strlen($line['text']));
        }
    }
}
