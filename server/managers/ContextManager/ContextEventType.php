<?php

/**
 * Lists the event types the context accepts; anything else is rejected instead of stored.
 *
 * A new type needs a case here, its priority below, and a normalizer in
 * ContextManager::createDefault(); a RequiredFieldsNormalizer line is enough
 * for most, and a description in EventTypeRegistry::CORE. A generic "quest"
 * type is left out on purpose. Types a plugin declares are not
 * cases here: they are named plugin.<plugin id>.<name> (EventTypeRegistry).
 * memory.recall has no normalizer on purpose: only MemoryManager records it,
 * and it is never part of the dialogue history or of the summarized memories.
 * book.read is recorded only by BookManager, from the books/read endpoint,
 * because the book has to be stored first.
 * time.skip is game time the player skipped by waiting or sleeping; time passes
 * for everyone, so every NPC's history may hold it, not only the party's.
 * bgl.thought has no normalizer either: only the bgl-life worker records it,
 * it is in its own NPC's history only, and it is never summarized into
 * memories (the diary is).
 * bgl.travel (a trip Background Life sent an NPC on: setting out, arriving,
 * giving up) and bgl.diary (the diary entry of a run) follow the same rules as
 * bgl.thought: recorded by Background Life, in their own NPC's history only.
 * bgl.conversation has no normalizer either: only Background Life records it,
 * a conversation it simulated between two NPCs while the player was away. It is
 * in the history of the NPCs who took part (characters_present, never the party)
 * and is summarized into their memories like any spoken exchange.
 * bgl.trade has no normalizer either: only Background Life records it, a
 * purchase or sale an NPC made with a merchant, once it is simulated or the
 * game carried it out. Like bgl.conversation it is in the history of the two
 * of them only (characters_present, never the party); like bgl.travel it is
 * never summarized into memories.
 * editor.event has no normalizer either: only the NPC history editor records
 * it, for the NPCs it names, and the game cannot send it. It is never
 * summarized, and diaries and biographies that ask for lasting lines leave it out.
 * quest.objective_displayed is the game showing the player a quest objective
 * as new, completed or failed. With the journal's wording it is in the history
 * and the memories of the followers who were with the player, and of nobody
 * else; without it, it is the record identity only and reaches nobody.
 * quest.journal is the player's journal quests, tracked ones marked active, as
 * those followers hold them now: the newest one is a prompt section, never a history line or a memory.
 * Both are accepted only through QuestObjectiveIngress and are in no scene's
 * history. A stored quest.objective_displayed reaches the game.event.recorded
 * plugin hook; quest.journal never reaches a plugin hook.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

enum ContextEventType: string
{
    case Dialogue = 'dialogue';
    // Game-authored lines the player did not ask for, such as NPC barks.
    case AmbientDialogue = 'ambient_dialogue';
    // Game-authored conversation between the player and an NPC through the vanilla dialogue menu.
    case MenuDialogue = 'menu_dialogue';
    case Location = 'location';
    case NpcAction = 'npc.action';
    case PlayerAction = 'player.action';
    // The player read a book, note or letter; the payload names the core_book row, never its text.
    case BookRead = 'book.read';
    // The player waited or slept, so game time jumped ahead; payload.hours says how much.
    case TimeSkip = 'time.skip';
    // A long-term memory recalled for one NPC after its reply; the server writes it, the game never sends it.
    case MemoryRecall = 'memory.recall';
    // An inner thought Background Life gave an NPC while the player was away; private to that NPC, the server writes it.
    case BglThought = 'bgl.thought';
    // An NPC set out on, finished or gave up a trip Background Life sent it on; private to that NPC, the server writes it.
    case BglTravel = 'bgl.travel';
    // The diary entry of a Background Life run; private to its author, the server writes it.
    case BglDiary = 'bgl.diary';
    // A conversation Background Life simulated between two NPCs while the player was away; only they have it, the server writes it.
    case BglConversation = 'bgl.conversation';
    // A purchase or sale Background Life carried out between an NPC and a merchant; only the two of them have it, the server writes it.
    case BglTrade = 'bgl.trade';
    // The game showed the player a quest objective; the followers with the player may learn its wording.
    case QuestObjectiveDisplayed = 'quest.objective_displayed';
    // The quests of the player's journal, tracked ones marked active, held by the followers with the player.
    case QuestJournal = 'quest.journal';
    // A note the NPC history editor wrote for the NPCs it names. The game never sends it.
    case EditorEvent = 'editor.event';

    // These events must never contribute to a stored scene summary.
    public const NEVER_SUMMARIZED = [self::MemoryRecall, self::BglThought, self::BglTravel, self::BglDiary, self::BglTrade, self::QuestJournal, self::EditorEvent];

    // Quest text from the player's journal: only QuestObjectiveIngress records it. Only the objective reaches game.event.recorded.
    public const QUEST_EVENTS = [self::QuestObjectiveDisplayed, self::QuestJournal];
}
