<?php

/**
 * Tests who each sentence of an NPC reply is spoken to.
 */
declare(strict_types=1);

namespace Chim\Tests\ListenerManager;

use Chim\Managers\ListenerManager\Listener;
use Chim\Managers\ListenerManager\ListenerRouter;
use Chim\Managers\ListenerManager\ReplyChunker;
use PHPUnit\Framework\TestCase;

final class ListenerRouterTest extends TestCase
{
    /**
     * Rule 1: one listener hears the whole reply as one line.
     */
    public function testSingleListenerGetsTheWholeReply(): void
    {
        $varek = new Listener('Varek', '00000014');
        $segments = $this->route(new ListenerRouter(), 'Hi. Lydia? How are you?', [$varek]);

        $this->assertSame([['text' => 'Hi. Lydia? How are you?', 'listener' => $varek]], $segments);
    }

    /**
     * Rule 2: sentences rotate through the group, cycling back to the first.
     */
    public function testSentencesRotateThroughTheGroup(): void
    {
        [$varek, $lydia, $faendal] = $this->group();
        $segments = $this->route(new ListenerRouter(), 'First one. Second one! Third one? Fourth one.', [$varek, $lydia, $faendal]);

        $this->assertSame(
            [['First one.', 'Varek'], ['Second one!', 'Lydia'], ['Third one?', 'Faendal the Archer'], ['Fourth one.', 'Varek']],
            $this->summary($segments)
        );
    }

    /**
     * Rule 3: a named listener overrides the rotation for that sentence; first names count.
     */
    public function testNamedListenerOverridesTheRotation(): void
    {
        [$varek, $lydia, $faendal] = $this->group();
        $segments = $this->route(new ListenerRouter(), 'Faendal, stay back. You too. Varek, follow me.', [$varek, $lydia, $faendal]);

        $this->assertSame(
            [['Faendal, stay back.', 'Faendal the Archer'], ['You too.', 'Lydia'], ['Varek, follow me.', 'Varek']],
            $this->summary($segments)
        );
    }

    /**
     * Rule 4: an alias counts as naming its actor, only when that actor is in the group.
     */
    public function testAliasResolvesToAListenerOfTheGroup(): void
    {
        [$varek, $lydia] = $this->group();
        $router = new ListenerRouter(['my love' => 'Varek', 'mi amor' => 'Varek', 'old friend' => 'Belethor']);
        $segments = $this->route($router, '¿Qué haces aquí, mi amor? Y tú, vete. Come, My Love. Hello, old friend.', [$varek, $lydia]);

        // "old friend" maps to Belethor, who is not in the group, so the fourth sentence follows the rotation.
        $this->assertSame(
            [['¿Qué haces aquí, mi amor?', 'Varek'], ['Y tú, vete.', 'Lydia'], ['Come, My Love.', 'Varek'], ['Hello, old friend.', 'Lydia']],
            $this->summary($segments)
        );
    }

    /**
     * A name inside another word is not a mention, and consecutive lines to the same listener are joined.
     */
    public function testOnlyWholeWordsAreMentions(): void
    {
        [$varek, $lydia] = $this->group();
        $segments = $this->route(new ListenerRouter(), 'Lydianne said so. Right, Lydia? Yes, Lydia...', [$varek, $lydia]);

        $this->assertSame([['Lydianne said so.', 'Varek'], ['Right, Lydia? Yes, Lydia...', 'Lydia']], $this->summary($segments));
    }

    /**
     * The listener field may name several actors in English or Spanish; unknown names and the speaker are left out.
     */
    public function testGroupComesFromTheListenerField(): void
    {
        [$varek, $lydia, $faendal] = $this->group();
        $router = new ListenerRouter(['my love' => 'Varek']);
        $candidates = [$varek, $lydia, $faendal, new Listener('Camilla', 'FF000099')];

        $this->assertSame([$lydia, $faendal], $router->resolveGroup('Lydia, Faendal and Nobody', $candidates, null));
        $this->assertSame([$varek, $faendal], $router->resolveGroup('my love y Faendal the Archer', $candidates, null));
        $this->assertSame([$lydia], $router->resolveGroup('Camilla & Lydia', $candidates, 'ff000099'));
        $this->assertSame([], $router->resolveGroup('', $candidates, null));
    }

    /**
     * Cuts a reply with the router's picker, as the dialogue endpoint does.
     *
     * @param array<int, Listener> $group
     * @return array<int, array{text: string, listener: Listener}>
     */
    private function route(ListenerRouter $router, string $text, array $group): array
    {
        $chunker = new ReplyChunker($router->listenerPicker($group));

        return array_merge($chunker->feed($text), $chunker->finish());
    }

    /**
     * @return array{0: Listener, 1: Listener, 2: Listener}
     */
    private function group(): array
    {
        return [new Listener('Varek', '00000014'), new Listener('Lydia', 'FF000014'), new Listener('Faendal the Archer', 'FF000015')];
    }

    /**
     * @param array<int, array{text: string, listener: Listener}> $segments
     * @return array<int, array{0: string, 1: string}>
     */
    private function summary(array $segments): array
    {
        return array_map(static fn (array $segment): array => [$segment['text'], $segment['listener']->name], $segments);
    }
}
