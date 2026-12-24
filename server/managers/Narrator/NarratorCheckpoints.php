<?php

/**
 * Resolves and prepares immutable narrator checkpoints.
 *
 * `generate` and `reply` name the speaking entry in `narrator_id`. `history` is always the selected narrator's.
 * A request carrying `object` is refused.
 *
 * The player may talk privately to an ordinary narrator that is in the manifest but not selected. `input` and
 * `generate` then name it in `narrator_id` and add `addressed: true`; nothing else may carry `addressed`, and the
 * selected narrator is never addressed that way. Such a turn is only a reply to the player's line or a requested
 * commentary: never a trigger, book reading, book summary, Smart Wait, guest line or typed narrator action. It keeps
 * `selected` unchanged, writes only to that narrator's own private history, invites no guest, and reads no group
 * conversation (a read_all_history opt-in still applies). Its answers, and `resolve` with that narrator as
 * `addressed_id`, add `addressed_id` and `addressed_history`.
 *
 * The chorus is the selected narrator (the lead voice) and the ordinary narrators the playthrough's preferences
 * include. `route` {playthrough_id, session_id, parent, text} picks, read-only and without a claim, which member a
 * line to the whole chorus is for: {narrator_id, via}. `named` is the one member addressed by name at its start;
 * `decided` is the decision model's choice (purpose narrator.group_route) among the named members, or all of them;
 * `lead` is the lead voice when the model chose none, was unsure, failed or no decision connector is usable. `input`
 * and `generate` then name that member with `group: true`, never with `addressed`; such a turn only answers
 * the player, `selected` never changes, and only the lead voice may receive `narrator_actions`. Its guests are any
 * other member, the lead voice included, and its invitation carries `group: true`, so the guest's ordinary
 * join_conversation is checked against the chorus instead of the included list. A client that never sends `group`
 * sees nothing change.
 *
 * After any reply that may invite a guest, when the chance roll passes, the decision model chooses the next speaker
 * among the candidates or nobody (purpose narrator.next_speaker), outside the checkpoint lock; without a usable
 * decision connector a candidate is drawn at random as before. Decisions never ask a chat model.
 *
 * Automatic comments stay the lead voice's unless the playthrough's preferences set `automatic` to `decide`. Then a
 * welcome, random or bored `generate`, a book reading or a book summary that carries `speaker_choice: true` (the
 * plugin sends it only to a server reporting narrator_automatic_speaker), and a quest comment whose `narrator` carries
 * it, still names the lead voice and passes the lead voice's switches, but before the claim the decision model picks
 * the chorus member who speaks (purpose narrator.automatic_speaker). That member speaks with its own cue prompt,
 * persona, profile and voice, its line enters its own history, and the answer's `narrator_id` names it; `selected`
 * never changes. None, low confidence, a timeout or no usable decision connector leaves the line to the lead voice,
 * and so does a chorus of one. A book's reader is chosen when a reading starts and keeps that book: every later item
 * of it, a resume included, is read by the member the reading's state names while its definition is unchanged.
 *
 * `generate` may carry `trigger` {kind, occurrence_id}. The kind `welcome` has the selected narrator
 * greet the player once on a load, without a player line, when that narrator's welcome is enabled. Its
 * occurrence is the load itself, so occurrence_id repeats session_id, and that session must still be the
 * playthrough's current load when the work is admitted and when the reply is published. Admission also
 * takes the playthrough's welcome record, one per load and at most one per cooldown by database time; it
 * stays taken when the model then fails.
 *
 * The kinds `random` and `bored` are an ordinary narrator line the game chose to try on a conversation turn or
 * when idle; the server keeps no cooldown and rolls no chance of its own (the game already rolled the narrator's
 * random_chance or bored_chance). Each needs that kind's setting enabled and a scene, and is for the current load
 * like a welcome. Its occurrence is the request itself, so occurrence_id repeats operation_id, and a retry returns
 * the committed line instead of asking the model again. Either is refused as busy while live player, typed input,
 * companion comment, companion reading or narrator work of this playthrough is queued, or the companion's passage
 * is pending, the same work an NPC's bored line yields to; a bored line also yields to a live combat bark.
 *
 * A triggered generate the server declines answers HTTP 200 {status: skipped, reason} instead of an error, and
 * nothing is claimed, so a skipped bored moment can still go to an NPC: `disabled` (that kind is off),
 * `busy`, `combat_bark`, `cooldown` (a welcome within its cooldown or already given this load) and
 * `gate_unavailable` (the busy check itself failed). `bored_miss` is reserved for a server-side roll, which
 * this server no longer makes.
 *
 * `cancel` {playthrough_id, session_id, operation_id}, and nothing else, marks the claimed generation of that
 * operation cancelled when the claim was taken by that load: the answer is {cancelled: true}, again on a repeat,
 * and {cancelled: false} when the operation is already published or another load's, or unknown while the session is
 * not the current load. A cancel of the current load that arrives before the generate takes its claim stores the
 * claim already cancelled ({cancelled: true}), so that generate is refused (409). A cancelled operation is never
 * committed (no history line, no child, no voice), its `reply` is refused, and its operation id stays refused until
 * the claim is pruned after a day; the game uses a fresh id for every new request, and a Smart Wait, whose id is
 * the wait, is told at most once anyway.
 *
 * `retire` {playthrough_id, session_id, parent, operation_id, narrator_id} is a mutation like `select`: the child
 * leaves the narrator out of `narrators` (its history rows stay), and when it was selected the shipped narrator
 * (NarratorAuthoring::DEFAULT_ID) is selected if it is an ordinary entry of the child, else nothing. The shipped
 * narrator cannot be retired. Older checkpoints keep it, so loading an older save brings it back.
 *
 * A quest comment is not a generate request: the game's dialogue.quest_comment admits it in
 * NarratorQuestComments, and when the selected ordinary narrator wins, questNarrator(), prepareQuest() and
 * publishQuest() commit its line as an ordinary child under the occurrence UUID as operation, so `reply`
 * returns it like any generated line. The occurrence's generation claim is released once that child is
 * committed, as the child then refuses the occurrence; one that fails keeps it. When `narrator` carries
 * `speaker_choice`, questSpeaker() may hand the admitted line to another chorus member first (see above).
 *
 * `generate` may instead carry `book` {rid, op}: the selected ordinary narrator reads the open, already captured
 * book aloud (see managers/BookManager/README.md). It never comes with a trigger, scene or commentary.
 * `op` is `start`, `next` or `resume`. The reading's small state travels in the manifest under `book`, so only
 * the child the game applies after playback confirms an item; nothing else on the server points at the current
 * line. A line is the book's exact text and stays out of the narrator's history; a comment and the closing
 * remark are ordinary narrator lines. `reply` of a book child, and `resolve` of a manifest whose reading
 * belongs to its reader's current definition (see bookSummary()), add `book` {rid, status}. A book child is one whose
 * reading differs from its parent's. Like a welcome, it belongs to its load: admission, retry, publication and
 * `reply` need the session to be the playthrough's current load, and a failed one releases its claim.
 *
 * `generate` may instead carry `book_summary` {rid}: the player pressed the chat key in an open, already captured
 * book, and the selected ordinary narrator, when its definition has books_only_narrator, summarizes it in private
 * instead of an NPC (see managers/BookManager/README.md). It never comes with a trigger, scene, commentary
 * or book reading, and is refused while the companion's passage is pending. Only the exact stored book of the rid
 * reaches the prompt, bounded by BookSummary, with no private history, scene or background. The line enters the
 * narrator's history; the manifest's reading is carried over unchanged. Its child is stored under the internal
 * action `book_summary`, never sent by a client, so `reply` knows it as a summary without comparing readings, and
 * like a book item it belongs to its load: admission, retry, publication and `reply` need the session to be the
 * playthrough's current load, and a failed one releases its claim.
 *
 * `generate` may instead carry `smart_wait` {request_id}: the player described a Smart Wait in the chat, waited, and
 * the selected ordinary narrator tells only the player what happened (see SmartWaitScene). The operation_id must be
 * that request_id, so one wait is narrated at most once. It never comes with a trigger, scene, commentary,
 * book reading or book summary. Everything the prompt holds about the wait is read from the stored time.skip of this
 * load: its hours, the description the game kept with it and the people it named nearby. The line enters the
 * narrator's history like any other; it belongs to its load like a book summary, and a failed one releases its claim.
 *
 * An ordinary narrator's definition may also hold the prompt texts of CONTEXT_SETTINGS (see settings()). Every
 * manifest answer keeps each entry's `settings` exactly as a client before them knew it and adds the top-level
 * `narrator_context` {narrator_id: {key: text}}: one object per ordinary entry, holding only the prompt keys its
 * definition has, an empty text included. NarratorReply reads them from the definition;
 * nothing logs them.
 *
 * An ordinary narrator may also opt in with read_all_history, a boolean that is off when it has never been
 * stored. It is not part of the definition settings. The manifest keeps it in narrator_history_access
 * {narrator_id: bool}, and an edit that omits it leaves that narrator's entry unchanged. Checkpoint answers advertise read_all_history_supported true. The paired game merges
 * the map into its own narrators; this server does not copy it back into settings. When the opted-in narrator
 * replies to the player, or comments on a scene it was asked about, the prompt is also given every other
 * ordinary narrator's dialogue on that save, ordered and bounded by Context History. A book reading, a book summary, a welcome, a random or bored line and
 * a quest comment do not receive them. NPC dialogue and the browser's transcript are never read, and nothing
 * of those histories is logged.
 *
 * `generate` that answers the player's own line (no trigger, book, book summary, Smart Wait or commentary)
 * may also carry `narrator_actions`, the typed narrator actions the game allows on that turn. This class only keeps
 * it in the digest; after the reply is announced, the route hands the request and answer to NarratorActions.
 *
 * `sync_authored` names the playthrough, the current load, the exact parent checkpoint and a new operation.
 * It copies offline ordinary edits onto that branch once, as an immutable child, and does not change the saved
 * parent token. The same revision already recorded on that branch, or an exact retry of the operation, changes
 * nothing. The first confirmed sync copies ordinary definitions into the authoring table, and every confirmed
 * sync makes each authored row without an unapplied draft mirror this parent: its settings become the branch
 * definition's, and a retired row the parent still holds is shown again. Those copies are not added back onto
 * an older branch that lacks them. A draft targeted at this parent, or one saved while no checkpoint had been
 * reported (applied by the next witnessed sync, whatever its parent), replaces only the fields it changed, the
 * optional settings included, plus read_all_history, or retires the narrator; history, book
 * state and every other setting stay. Selection stays as it is whenever a parent checkpoint exists, even when
 * that selection is null. Only a null parent, which the installed client sends before it has applied a
 * checkpoint, selects the shipped narrator, and only once that narrator is on the branch. The shipped narrator
 * is stored on this sync when the branch has room and no other entry already owns its name, and enters the
 * branch as the Narrators page last saved it; native entries are copied into the table before that choice. Its
 * history starts empty. The narration pages remember the selection and those recorded
 * revisions from this exact parent, after the active playthrough and current load have been witnessed. They are
 * not read from the child this call prepares. A later sync names that child as its parent once the game has
 * applied it. A retry returns the committed child and does not treat that child as a new confirmation. The
 * authored writes and the child share this transaction, so a failed child keeps the previous branch and leaves
 * the shipped row unstored.
 */
declare(strict_types=1);

namespace Chim\Managers\Narrator;

use Chim\Core\DbManager\Dao\NarratorAuthoredDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\BglRun;
use Chim\Core\Entities\System\Book;
use Chim\Core\Entities\System\CombatBark;
use Chim\Core\Entities\System\NarratorBranches;
use Chim\Core\Entities\System\NarratorDiary;
use Chim\Core\Entities\System\NarratorWelcome;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\Profile;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Managers\BookManager\BookSummary;
use Chim\Managers\BookManager\CompanionReading;
use Chim\Managers\BookManager\NarratorBookSequence;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\DialogueRechat;
use Chim\Managers\ContextManager\SmartWaitScene;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\ChoiceResult;
use Chim\Managers\DecisionManager\SpeechTarget;
use Chim\Managers\DecisionManager\TypedChoice;
use Chim\Managers\PluginManager\Api\Payload\TurnCompletedEvent;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\PluginManager\DialogueTurnHooks;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use Chim\Managers\OghmaManager\OghmaNarratorKnowledge;
use Chim\Managers\PromptManager\PromptContextSelection;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\PluginManager\GameBridge;
use Chim\Managers\PluginManager\PluginNarrators;
use Chim\Managers\PluginManager\UnpromptedSpeech;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use stdClass;

final class NarratorCheckpoints
{
    public const MAX_BODY_BYTES = 32768;
    /** How far back a sync looks for the checkpoint a draft was sent to; each narrator line is one checkpoint. */
    private const DRAFT_LINEAGE_HOPS = 256;
    public const WELCOME_COOLDOWN_MIN = 1;
    public const WELCOME_COOLDOWN_MAX = 1440;
    public const WELCOME_COOLDOWN_DEFAULT = 10;
    // The largest batch size a browser number holds exactly, so the setting crosses every approval unchanged.
    public const BOOK_LINES_PER_BATCH_MAX = 9007199254740991;
    // Automatic narrator lines the game may try: a chance on a conversation turn, with a cooldown in turns, or once when idle.
    public const TRIGGER_CHANCE_MIN = 1;
    public const TRIGGER_CHANCE_MAX = 100;
    public const RANDOM_COOLDOWN_MIN = 0;
    public const RANDOM_COOLDOWN_MAX = 10;
    // Quest comments: the narrator's chance when no NPC took the objective, and the shared cooldown in minutes.
    public const QUEST_CHANCE_MIN = 0;
    public const QUEST_CHANCE_MAX = 100;
    public const QUEST_COOLDOWN_MIN = 1;
    public const QUEST_COOLDOWN_MAX = 60;
    // The settings an edit that omits them keeps from the narrator's previous definition.
    private const WELCOME_SETTINGS = ['welcome_enabled', 'welcome_cooldown'];
    private const BOOK_SETTINGS = ['book_mode', 'book_lines_per_batch'];
    private const RANDOM_SETTINGS = ['random_enabled', 'random_chance', 'random_cooldown'];
    private const BORED_SETTINGS = ['bored_enabled', 'bored_chance'];
    private const QUEST_SETTINGS = ['quest_comment_enabled', 'quest_comment_chance', 'quest_comment_cooldown'];
    private const BOOK_SUMMARY_SETTINGS = ['books_only_narrator'];
    private const NARRATOR_ACTION_SETTINGS = ['narrator_actions_enabled'];
    // Optional authored prompt texts of an ordinary narrator, with their byte limits. Each is kept only when given,
    // an empty one included, and an edit that omits one keeps it; answers show them only in narrator_context.
    public const CONTEXT_SETTINGS = [
        'prompt_head' => 2000,
        'goals' => 1000,
        'oghma_knowledge_tags' => 500,
        'welcome_prompt' => 600,
        'random_prompt' => 600,
        'bored_prompt' => 600,
        'quest_comment_prompt' => 600,
    ];
    // The checkpoint action a book summary's child is stored under; a client still sends `generate` and reads it with `reply`.
    private const BOOK_SUMMARY_ACTION = 'book_summary';
    // Turns a generate may answer without a player line; each kind is handled by name. "plugin" is a narrator turn an
    // plugin started: its occurrence is the turn's request id, and its stored instruction is the cue.
    private const TRIGGER_KINDS = ['welcome', 'random', 'bored', 'plugin'];
    // What a book request asks: a reading (new, or the one left off), the next item, or going on after a stop.
    private const BOOK_OPS = ['start', 'next', 'resume'];
    // The automatic comments a chorus member may make instead of the lead voice, as the decision instruction names them.
    private const AUTOMATIC_EVENTS = [
        'welcome' => 'welcome back after loading a save',
        'random' => 'random remark on the scene',
        'bored' => 'bored remark while nothing happens',
        'quest' => 'comment on a quest update',
        'book' => 'reading of a book aloud',
        'book_summary' => 'summary of an open book',
    ];

    public static function handle(array $input, ?callable $accepted = null): array
    {
        $playthrough = self::id($input['playthrough_id'] ?? null);
        $session = self::id($input['session_id'] ?? null);
        $action = $input['action'] ?? null;
        if ($action === 'confirm_diary') {
            return NarratorDiary::confirm($playthrough, $session, self::id($input['operation_id'] ?? null));
        }
        if (!in_array($action, ['resolve', 'edit', 'select', 'input', 'generate', 'reply', 'sync_authored', 'cancel', 'retire', 'route', 'update_profile'], true)) {
            throw new InvalidArgumentException();
        }
        $exact = ['cancel' => ['action', 'operation_id', 'playthrough_id', 'session_id'],
            'update_profile' => ['action', 'narrator_id', 'operation_id', 'parent', 'playthrough_id', 'session_id'],
            'retire' => ['action', 'narrator_id', 'operation_id', 'parent', 'playthrough_id', 'session_id'],
            'route' => ['action', 'parent', 'playthrough_id', 'session_id', 'text']][$action] ?? null;
        if ($exact !== null && (array_diff(array_keys($input), $exact) !== [] || array_diff($exact, array_keys($input)) !== [])) {
            throw new InvalidArgumentException();
        }
        if ($action === 'cancel') {
            return ['cancelled' => self::cancel($playthrough, $session, self::id($input['operation_id']))];
        }
        if ($action === 'route') {
            $parent = self::id($input['parent']);

            return ['playthrough_id' => $playthrough, 'session_id' => $session, 'operation_id' => null, 'parent' => $parent]
                + self::route($playthrough, $session, $parent, self::text($input['text'], 4000, true));
        }

        $parent = ($input['parent'] ?? null) === null ? null : self::id($input['parent']);
        $operation = $action === 'resolve' ? null : self::id($input['operation_id'] ?? null);
        if ($action === 'sync_authored') {
            $allowed = ['action', 'operation_id', 'parent', 'playthrough_id', 'session_id'];
            if (array_diff(array_keys($input), $allowed) !== [] || array_diff($allowed, array_keys($input)) !== []) {
                throw new InvalidArgumentException();
            }
        }
        // Only a read may ask for an addressed narrator's private history; a turn names its narrator itself.
        if ($action !== 'resolve' && array_key_exists('addressed_id', $input)) {
            throw new InvalidArgumentException();
        }
        // Only a player turn may address a narrator that is not selected, and only with an explicit true.
        if (array_key_exists('addressed', $input) && (!in_array($action, ['input', 'generate'], true) || $input['addressed'] !== true)) {
            throw new InvalidArgumentException();
        }
        // A line to the whole chorus is a player turn too, never one to a narrator in private.
        if (array_key_exists('group', $input) && (!in_array($action, ['input', 'generate'], true) || $input['group'] !== true
            || array_key_exists('addressed', $input))) {
            throw new InvalidArgumentException();
        }
        // A narrator entry is never bound to an item.
        if (array_key_exists('object', $input)) {
            throw new InvalidArgumentException();
        }
        // Only a generate is ever triggered, reads a book, summarizes one or tells of a Smart Wait.
        if ($action !== 'generate' && (array_key_exists('trigger', $input) || array_key_exists('book', $input)
            || array_key_exists('book_summary', $input) || array_key_exists(SmartWaitScene::FIELD, $input)
            || array_key_exists('speaker_choice', $input))) {
            throw new InvalidArgumentException();
        }
        $digest = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
        if ($action === 'update_profile') {
            return [
                'playthrough_id' => $playthrough, 'session_id' => $session, 'operation_id' => $operation,
                'parent' => $parent, 'narrator_id' => self::id($input['narrator_id']),
            ] + NarratorDynamicProfile::update($playthrough, $session, self::id($parent), $operation, $input['narrator_id'], $digest);
        }
        if ($action === 'generate') {
            if ($parent === null) {
                throw new DomainException();
            }

            return [
                'playthrough_id' => $playthrough,
                'session_id' => $session,
                'operation_id' => $operation,
                'parent' => $parent,
            ] + self::generate($playthrough, $session, $parent, $operation, $digest, $input, $accepted);
        }
        $result = Playthrough::withActivePlaythrough($playthrough, static function () use (
            $playthrough, $session, $parent, $operation, $action, $input, $digest
        ): array {
            $dao = NarratorBranches::open($playthrough);
            if ($action === 'reply') {
                $reply = $dao->operation($operation);
                if ($reply === null || $reply['session_id'] !== $session || $reply['parent_token'] !== $parent
                    || !in_array($reply['action'], ['generate', self::BOOK_SUMMARY_ACTION], true)) {
                    throw new DomainException();
                }
                // A book summary is only read during the load that asked for it.
                if ($reply['action'] === self::BOOK_SUMMARY_ACTION && !Playthrough::companionCommentSessionMatches($playthrough, $session)) {
                    throw new DomainException();
                }

                return self::describeReply($playthrough, $dao, $reply);
            }
            if ($action === 'sync_authored' && !Playthrough::companionCommentSessionMatches($playthrough, $session)) {
                throw new DomainException();
            }
            if ($operation !== null && ($retry = $dao->operation($operation)) !== null) {
                if (!hash_equals($retry['input_digest'], $digest)) {
                    throw new DomainException();
                }

                $addressed = $action === 'input' ? self::addressedId($retry['manifest'], $input['narrator_id'] ?? null) : null;
                $view = self::describe($dao, $retry['token'], $retry['manifest'], true, $addressed);
                // The committed child is this operation's answer. Its parent was the confirmed roster.
                return $action === 'sync_authored' ? $view + self::bookSummary($retry['manifest']) : $view;
            }

            if ($operation !== null && $dao->generationClaimed($operation)) {
                throw new DomainException();
            }

            $manifest = $parent === null ? ['selected' => null, 'narrators' => []] : $dao->manifest($parent);
            if ($manifest === null) {
                throw new DomainException();
            }
            if ($action === 'resolve') {
                $addressed = null;
                if (array_key_exists('addressed_id', $input)) {
                    $addressed = self::addressedId($manifest, self::id($input['addressed_id']));
                    if ($addressed === null) {
                        throw new DomainException();
                    }
                }

                return self::describe($dao, $parent, $manifest, true, $addressed) + self::bookSummary($manifest);
            }
            if ($action === 'sync_authored') {
                $view = self::syncAuthored($dao, $playthrough, $session, $parent, $operation, $digest, $manifest);
                // A new child still awaits native application. The next sync witnesses it as the parent.
                if (isset($view['token'])) {
                    NarratorDiary::target($playthrough, $session, $view['token'], $view['token'] === $parent);
                }
                return $view;
            }

            $narrator = self::id($input['narrator_id'] ?? null);
            $previous = $manifest['narrators'][$narrator] ?? null;
            if ($action === 'edit') {
                if ($previous === null && count($manifest['narrators']) >= 32) {
                    throw new DomainException();
                }
                $definition = self::newId();
                $settings = self::settings($input['settings'] ?? null);
                // A client that predates the welcome, book, random, bored, quest, book summary or prompt settings sends none of them; the narrator keeps what it had.
                if ($previous !== null) {
                    $settings += array_intersect_key($dao->definition($narrator, $previous['definition']) ?? [],
                        array_flip([...self::WELCOME_SETTINGS, ...self::BOOK_SETTINGS, ...self::RANDOM_SETTINGS, ...self::BORED_SETTINGS, ...self::QUEST_SETTINGS,
                            ...self::BOOK_SUMMARY_SETTINGS, ...array_keys(self::CONTEXT_SETTINGS)]));
                }
                $dao->appendDefinition($narrator, $definition, $settings);
                // The boolean is kept beside the definition. Omitting it leaves the previous choice; false is an explicit off.
                if (array_key_exists('read_all_history', $input['settings'])) {
                    $access = $manifest['narrator_history_access'] ?? [];
                    if (!is_array($access) || array_is_list($access)) {
                        $access = [];
                    }
                    $access[$narrator] = $input['settings']['read_all_history'];
                    $manifest['narrator_history_access'] = $access;
                }
                $manifest['narrators'][$narrator] = ['definition' => $definition, 'head' => $previous['head'] ?? null];
                $manifest['selected'] ??= $narrator;
            } elseif ($previous === null) {
                throw new DomainException();
            } elseif ($action === 'retire') {
                // The shipped narrator stays; a retired narrator's history rows stay too, and older checkpoints still hold it.
                if ($narrator === NarratorAuthoring::DEFAULT_ID) {
                    throw new DomainException();
                }
                self::retireEntry($manifest, $narrator);
            } elseif ($action === 'select') {
                $manifest['selected'] = $narrator;
            } else {
                if (!self::addressable($manifest, $narrator, $input, NarratorConversation::read($playthrough))) {
                    throw new DomainException();
                }
                $body = self::text($input['text'] ?? null, 4000, true);
                $entry = self::newId();
                $dao->appendEntry($narrator, $entry, $previous['head'], 'player', $body);
                $manifest['narrators'][$narrator]['head'] = $entry;
            }

            $token = self::newId();
            $dao->appendManifest($token, $parent, $operation, $session, $action, $digest, $manifest);
            if ($action !== 'input' && Playthrough::companionCommentSessionMatches($playthrough, $session)) {
                NarratorDiary::target($playthrough, $session, $token, false);
            }
            // A retired narrator is no longer on the child, so its answer names no addressed narrator.
            if ($action === 'retire') {
                NarratorAuthoring::markRetiredInGame($playthrough, $narrator);
                return self::describe($dao, $token, $manifest, true);
            }

            return self::describe($dao, $token, $manifest, true, $action === 'input' ? self::addressedId($manifest, $narrator) : null);
        }, serializeDialogue: $action !== 'resolve');
        if (!isset($result['result'])) {
            throw new DomainException();
        }
        // The members of the answer's chorus, read from the playthrough's current preferences, so the game knows when to
        // offer it, and with two or more their shared dialogue up to this checkpoint, each line labelled with its speaker.
        $answer = $result['result'];
        if (in_array($action, ['edit', 'select', 'retire'], true)) {
            $answer['confirm_diary'] = true;
        }
        $narrators = isset($answer['narrators']) ? (array) $answer['narrators'] : [];
        $answer['chorus'] = $narrators === [] ? [] : self::chorus(['selected' => $answer['selected'], 'narrators' => $narrators],
            NarratorConversation::read($playthrough));
        if (count($answer['chorus']) >= 2 && is_string($answer['token'] ?? null)) {
            $names = [];
            foreach ($answer['chorus'] as $id) {
                $names[$id] = (string) ($narrators[$id]['settings']['name'] ?? '');
            }
            $answer['chorus_history'] = NarratorConversation::history($playthrough, $answer['token'], $names);
        }

        return [
            'playthrough_id' => $playthrough,
            'session_id' => $session,
            'operation_id' => $operation,
            'parent' => $parent,
        ] + $answer;
    }

    /**
     * Cancels the claimed generation of this load's operation; see the class comment. Serialized with publication by
     * the playthrough lock, so a line is either committed before the cancel (false) or never committed (true).
     * Another active playthrough, like an unknown operation, is false.
     */
    private static function cancel(string $playthrough, string $session, string $operation): bool
    {
        $result = Playthrough::withActivePlaythrough($playthrough, static function () use ($playthrough, $session, $operation): bool {
            $dao = NarratorBranches::open($playthrough);
            if ($dao->operation($operation) !== null) {
                return false;
            }
            // A cancel of this load that arrives before the generate's claim leaves a cancelled claim, so that generate is refused.
            return $dao->cancelGeneration($operation, $session, Playthrough::companionCommentSessionMatches($playthrough, $session));
        }, serializeDialogue: true);

        return ($result['result'] ?? false) === true;
    }

    /**
     * Leaves a narrator out of the manifest. Its history access and applied revision go with it, and a selected
     * narrator gives the selection to the shipped narrator when that is an ordinary entry, else to nobody.
     */
    private static function retireEntry(array &$manifest, string $narrator): void
    {
        unset($manifest['narrators'][$narrator]);
        foreach (['narrator_history_access', 'authored_applied'] as $sidecar) {
            if (is_array($manifest[$sidecar] ?? null) && array_key_exists($narrator, $manifest[$sidecar])) {
                unset($manifest[$sidecar][$narrator]);
            }
        }
        if ($manifest['selected'] === $narrator) {
            $shipped = $manifest['narrators'][NarratorAuthoring::DEFAULT_ID] ?? null;
            $manifest['selected'] = is_array($shipped) ? NarratorAuthoring::DEFAULT_ID : null;
        }
    }

    /**
     * Whether live work an idle or turn line must yield to is queued: player and typed input, a companion comment,
     * a companion reading or a narrator request of this playthrough, or a companion passage that is still pending.
     */
    private static function liveWork(string $playthrough, string $session): bool
    {
        $now = new DateTimeImmutable('now', new \DateTimeZone('UTC'));

        // A completed narrator notice the game may never fetch is not live work for the narrator's own triggers.
        return QueuedMessage::hasLiveInScopes(['player', 'user_input', 'companion_comment', CompanionReading::QUEUE_SCOPE, 'narrator:' . $playthrough], $now, narratorNoticesDone: true)
            || CompanionReading::hasPendingPassage($playthrough, $session);
    }

    /** Commit the reply as an immutable child before returning presentation data. */
    private static function generate(string $playthrough, string $session, string $parent, string $operation, string $digest, array $input, ?callable $accepted): array
    {
        $narrator = self::id($input['narrator_id'] ?? null);
        $scene = self::scene($input['scene'] ?? null);
        $commentary = $input['commentary'] ?? false;
        if (!is_bool($commentary) || ($commentary && $scene === null)) {
            throw new InvalidArgumentException();
        }
        $trigger = array_key_exists('trigger', $input) ? self::trigger($input['trigger'], $session, $operation) : null;
        $turnId = $trigger === 'plugin' ? self::id($input['trigger']['occurrence_id']) : null;
        // A random or bored line describes the scene the game sent, and so does a plugin's turn.
        $ambient = $trigger === 'random' || $trigger === 'bored' || $turnId !== null;
        // A triggered line is the selected narrator's own turn, never commentary.
        if ($trigger !== null && ($commentary || ($ambient && $scene === null))) {
            throw new InvalidArgumentException();
        }
        $book = array_key_exists('book', $input) ? self::bookRequest($input['book']) : null;
        // A book reading is the selected narrator's own turn too, and the only thing it carries.
        if ($book !== null && array_intersect(['trigger', 'scene', 'commentary'], array_keys($input)) !== []) {
            throw new InvalidArgumentException();
        }
        $summaryRid = array_key_exists('book_summary', $input) ? self::bookSummaryRequest($input['book_summary']) : null;
        // A book summary is the selected narrator's own turn as well, and carries nothing else either.
        if ($summaryRid !== null && array_intersect(['trigger', 'scene', 'commentary', 'book'], array_keys($input)) !== []) {
            throw new InvalidArgumentException();
        }
        $waitId = array_key_exists(SmartWaitScene::FIELD, $input) ? SmartWaitScene::narratorRequest($input[SmartWaitScene::FIELD]) : null;
        // A Smart Wait is the selected narrator's own turn too; its operation is the wait itself, so it is told once.
        if ($waitId !== null && (array_intersect(['trigger', 'scene', 'commentary', 'book', 'book_summary'], array_keys($input)) !== []
            || $operation !== $waitId)) {
            throw new InvalidArgumentException();
        }
        // A narrator talked to without being selected only answers the player's line or comments on request.
        $addressed = ($input['addressed'] ?? false) === true;
        if ($addressed && array_intersect(['trigger', 'book', 'book_summary', 'join_conversation', 'narrator_actions', SmartWaitScene::FIELD],
            array_keys($input)) !== []) {
            throw new InvalidArgumentException();
        }
        // A line to the chorus only answers the player.
        $group = ($input['group'] ?? false) === true;
        if ($group && ($commentary || array_intersect(['trigger', 'book', 'book_summary', 'join_conversation', SmartWaitScene::FIELD],
            array_keys($input)) !== [])) {
            throw new InvalidArgumentException();
        }
        // Only a welcome, random or bored line, a book reading or a book summary of the lead voice may be handed to another member.
        $choice = array_key_exists('speaker_choice', $input);
        if ($choice && ($input['speaker_choice'] !== true || $addressed || $group || $commentary
            || array_intersect(['join_conversation', SmartWaitScene::FIELD], array_keys($input)) !== []
            || !(in_array($trigger, ['welcome', 'random', 'bored'], true) || $book !== null || $summaryRid !== null))) {
            throw new InvalidArgumentException();
        }
        $welcome = $trigger === 'welcome';
        // Overrides of nobody apply to the narrator, but dialogue.unprompted.decide may skip or claim its own lines.
        if ($trigger !== null && $turnId === null) {
            $decision = UnpromptedSpeech::decide('narration', $playthrough, (int) (BglRun::findNewestMoment($playthrough)['gamets'] ?? 0), [], null);
            if ($decision['outcome'] !== UnpromptedSpeech::SPEAK) {
                return ['status' => 'skipped', 'reason' => (string) $decision['reason']];
            }
        }
        // Asked outside the checkpoint lock and before the claim; the lead voice speaks unless a member was chosen.
        $speaker = $choice ? self::automaticSpeaker($playthrough, $session, $parent, $operation, $narrator,
            $book !== null ? ($book['op'] === 'start' ? 'book' : 'book_continue') : ($summaryRid !== null ? 'book_summary' : $trigger),
            $book['rid'] ?? $summaryRid, $scene) : $narrator;
        $prepare = Playthrough::withActivePlaythrough($playthrough, static function () use (
            $playthrough, $session, $parent, $operation, $digest, $narrator, $commentary, $welcome, $book, $summaryRid, $waitId, $input, $trigger, $ambient, $turnId,
            $addressed, $group, $speaker
        ): array {
            // A triggered line, a book item, a book summary or a Smart Wait is for the current load only, so a retry from an earlier load is refused even after it completed.
            if (($trigger !== null || $book !== null || $summaryRid !== null || $waitId !== null) && !Playthrough::companionCommentSessionMatches($playthrough, $session)) {
                throw new DomainException();
            }
            $dao = NarratorBranches::open($playthrough);
            if (($retry = $dao->operation($operation)) !== null) {
                if (!hash_equals($retry['input_digest'], $digest) || $retry['action'] !== ($summaryRid === null ? 'generate' : self::BOOK_SUMMARY_ACTION)) {
                    throw new DomainException();
                }
                return ['answer' => self::describeReply($playthrough, $dao, $retry)];
            }
            $manifest = $dao->manifest($parent);
            $joining = ($input['join_conversation'] ?? false) === true;
            $invite = $manifest['invitation'] ?? [];
            // Private correlation only. The heard checkpoint and its single-use operation still authorize each guest.
            $conversationId = isset($input['conversation_id']) ? self::id($input['conversation_id']) : null;
            $prefs = NarratorConversation::read($playthrough);
            // A chorus chain stays one: its guests may be any member, the lead voice included.
            $group = $group || ($joining && ($invite['group'] ?? false) === true);
            if ($joining && (($invite['token'] ?? null) !== $parent || $invite['session'] !== $session
                || $invite['operation'] !== $operation || $invite['speaker'] !== $narrator
                || ($invite['conversation_id'] ?? null) !== $conversationId
                || $invite['revision'] !== $prefs['revision']
                || !in_array($narrator, $group ? self::chorus($manifest, $prefs) : $prefs['included'], true)
                || !Playthrough::companionCommentSessionMatches($playthrough, $session)
                || array_intersect(array_keys($input), ['scene', 'commentary', 'book', 'book_summary', 'trigger', 'narrator_actions', SmartWaitScene::FIELD]))) {
                throw new DomainException();
            }
            // In the chorus, typed narrator actions stay with the lead voice.
            if ($manifest === null || (!$joining && !self::addressable($manifest, $narrator, $input, $prefs))
                || ($group && array_key_exists('narrator_actions', $input) && $manifest['selected'] !== $narrator)) {
                throw new DomainException();
            }

            $entry = $manifest['narrators'][$narrator];
            $settings = $dao->definition($narrator, $entry['definition']);
            $history = $entry['head'] === null ? [] : $dao->history($narrator, $entry['head']);
            if ($settings === null || ($settings['profile_id'] !== null && Profile::findById($settings['profile_id']) === null)
                || ($summaryRid !== null && ($settings['books_only_narrator'] ?? false) !== true)
                || (!$joining && !$commentary && $trigger === null && $book === null && $summaryRid === null && $waitId === null
                    && ($history[array_key_last($history)]['role'] ?? null) !== 'player')) {
                throw new DomainException();
            }
            // A trigger the narrator has turned off, or one that must yield to live work, is skipped without a claim.
            if (($welcome && ($settings['welcome_enabled'] ?? false) !== true)
                || ($ambient && $turnId === null && ($settings[$trigger . '_enabled'] ?? false) !== true)) {
                return ['skip' => 'disabled'];
            }
            if ($ambient) {
                try {
                    if (self::liveWork($playthrough, $session)) {
                        return ['skip' => 'busy'];
                    }
                    // A live combat bark of this load goes first.
                    if ($trigger === 'bored' && CombatBark::open($playthrough)->hasLive($session, new DateTimeImmutable('now', new \DateTimeZone('UTC')))) {
                        return ['skip' => 'combat_bark'];
                    }
                } catch (\Throwable $failure) {
                    \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'Narrator', 'Trigger busy check failed: ' . $failure::class);
                    return ['skip' => 'gate_unavailable'];
                }
            }
            // The lead voice's settings decided above whether the line happens. A member the decision model chose then
            // speaks with its own definition and history while it is still in a chorus that decides; else the lead voice does.
            $lead = $settings;
            $speaking = $narrator;
            if ($speaker !== $narrator && $prefs['automatic'] === 'decide' && in_array($speaker, self::chorus($manifest, $prefs), true)) {
                $chosen = $dao->definition($speaker, $manifest['narrators'][$speaker]['definition']);
                if ($chosen !== null && ($chosen['profile_id'] === null || Profile::findById($chosen['profile_id']) !== null)) {
                    $speaking = $speaker;
                    $entry = $manifest['narrators'][$speaker];
                    $settings = $chosen;
                    $history = $entry['head'] === null ? [] : $dao->history($speaker, $entry['head']);
                }
            }
            $settings = NarratorDynamicProfile::apply($dao, $entry, $speaking, $settings, $prefs);
            // Decided before the claim, so a refused reading or summary leaves the operation free.
            $reading = $book === null ? null : self::admitBook($playthrough, $session, $manifest, $speaking, $entry['definition'], $settings, $book);
            $summary = $summaryRid === null ? null : self::admitBookSummary($playthrough, $session, $summaryRid);
            $wait = $waitId === null ? null : SmartWaitScene::admit($playthrough, $session, $waitId);
            if (!$dao->claimGeneration($operation, $session)) {
                throw new DomainException();
            }
            // Taken in the generation claim's transaction, so one is never kept without the other: a welcome inside its
            // cooldown, or already given this load, gives the operation back and is skipped.
            if ($welcome && !NarratorWelcome::open($playthrough)->claim($session, $lead['welcome_cooldown'] ?? self::WELCOME_COOLDOWN_DEFAULT)) {
                $dao->releaseGeneration($operation);
                return ['skip' => 'cooldown'];
            }

            // A plugin's turn is handed out once, for this load; its instruction is the cue of a random-style line.
            if ($turnId !== null) {
                $turn = GameBridge::takeTurn($turnId, $playthrough, $session, null);
                // A turn is taken once; a stale or unknown id leaves the operation free and ends nothing.
                if ($turn === null) {
                    $dao->releaseGeneration($operation);
                    return ['skip' => 'unknown_turn'];
                }
                $settings['random_prompt'] = $turn['instruction'];
            }
            // A book reading and a book summary never read the player's biography.
            $background = $book === null && $summary === null ? self::background($playthrough, $settings) : '';
            // Share only the opted-in conversation or an existing explicit read-all permission.
            $share = $trigger === null && $book === null && $summary === null && $wait === null;

            $candidates = [];
            $about = [];
            if ($share) {
                // A narrator talked to without being selected is a one-to-one talk: no group conversation, no guests.
                $members = $addressed ? [] : [$manifest['selected'], ...$prefs['included']];
                $names = [];
                foreach ($manifest['narrators'] as $id => $member) {
                    if ($id !== $narrator && !($manifest['narrator_history_access'][$narrator] ?? false)
                        && !in_array($id, $members, true)) {
                        continue;
                    }
                    $definition = $dao->definition($id, $member['definition']);
                    $names[$id] = $definition['name'];
                    // In a chorus chain any member but the speaker may add a line, the lead voice too; otherwise only invited narrators.
                    $guest = $group ? $id !== $narrator && in_array($id, $members, true)
                        : $id !== $manifest['selected'] && in_array($id, $prefs['included'], true);
                    if (!$addressed && $guest && (!$joining || !in_array($id, $invite['spoken'], true))) {
                        $candidates[] = $id;
                        $about[$id] = is_string($definition['personality'] ?? null) ? $definition['personality'] : '';
                    }
                }
                $settings['joining'] = $joining;
                $context = NarratorConversation::history($playthrough, $parent, $names, $settings['profile_id']);
            }

            return [
                'speaker' => $speaking,
                'manifest' => $manifest,
                'settings' => $settings,
                'history' => $history,
                'context' => $context ?? $history,
                'candidates' => $candidates,
                'names' => $names ?? [],
                'about' => $about,
                'group' => $group,
                'prefs' => $prefs,
                'joining' => $joining,
                'conversation_id' => $conversationId,
                'generations' => $input['generations'] ?? 2,
                'background' => $background,
                'book' => $reading,
                'summary' => $summary,
                'wait' => $wait,
            ];
        }, serializeDialogue: true);
        $prepared = $prepare['result'] ?? throw new DomainException();
        // A declined trigger is an answer, not a failure; the caller sends it in place of the acceptance.
        if (isset($prepared['skip'])) {
            return ['status' => 'skipped', 'reason' => $prepared['skip']];
        }
        if ($accepted !== null) {
            $accepted();
        }
        if (isset($prepared['answer'])) {
            return $prepared['answer'];
        }

        try {
            $answer = self::publishReply($playthrough, $session, $parent, $operation, $digest, $prepared['speaker'], $prepared, $scene, $commentary, $trigger === 'plugin' ? 'random' : $trigger,
                $turnId === null ? TurnKind::NARRATOR : TurnKind::PLUGIN_TURN);
            // A plugin's narrator turn ends with its line; one that failed is ended by the expiry sweep.
            if ($turnId !== null) {
                GameBridge::completeTurn($turnId, TurnCompletedEvent::SPOKEN);
            }
        } catch (\Throwable $failure) {
            // The welcome record, kept for this load, already refuses the operation, so its reservation is not left behind.
            // A book item or summary that failed or lost its load is released too; a later load refuses it, and this load may ask again.
            $yielded = $ambient && $failure instanceof \Chim\Drivers\Llm\Exception\ModelDeferred;
            if ($yielded || $welcome || $prepared['book'] !== null || $prepared['summary'] !== null || $prepared['wait'] !== null) {
                try {
                    Playthrough::withActivePlaythrough($playthrough, static function () use ($playthrough, $operation): array {
                        NarratorBranches::open($playthrough)->releaseGeneration($operation);
                        return [];
                    });
                } catch (\Throwable $release) {
                    \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'Narrator', ($welcome ? 'Welcome' : ($prepared['summary'] !== null ? 'Book summary' : 'Book'))
                        . ' reservation kept: ' . $release::class);
                }
            }
            if ($yielded) {
                if ($turnId !== null) {
                    GameBridge::completeTurn($turnId, TurnCompletedEvent::SKIPPED, 'busy');
                }
                return ['status' => 'skipped', 'reason' => 'busy'];
            }
            throw $failure;
        }
        // The committed text and its checkpoint remain usable when optional voice generation fails.
        try {
            NarratorAudio::prepare($answer['token'], $prepared['settings'], $answer['reply']);
        } catch (\Throwable $failure) {
            \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'Narrator', 'Reply sent without audio: ' . $failure::class);
        }

        return $answer;
    }

    /** Generate the reply admitted by generate() and commit it as an immutable child. */
    private static function publishReply(string $playthrough, string $session, string $parent, string $operation, string $digest, string $narrator, array $prepared, ?array $scene, bool $commentary, ?string $trigger, string $turnKind = TurnKind::NARRATOR): array
    {
        $reading = $prepared['book'];
        $item = $reading['item'] ?? null;
        $summary = $prepared['summary'];
        $wait = $prepared['wait'];
        // The narrator request carries no game time, so the plugin hooks get the playthrough's newest one.
        $turnHooks = new DialogueTurnHooks($turnKind, $playthrough, (int) (BglRun::findNewestMoment($playthrough)['gamets'] ?? 0), null,
            is_string($prepared['settings']['name'] ?? null) ? $prepared['settings']['name'] : null, $operation);
        // A book line is read exactly as written; a comment or the closing remark sees only the title and what was heard.
        // A book summary sees only the narrator, the bounded book and its request.
        if ($summary !== null) {
            $text = NarratorReply::generate($prepared['settings'], [], null, '', false, summary: $summary, turnHooks: $turnHooks, requestId: $operation);
        } elseif ($item === null) {
            // Only a narrator's reply or requested commentary may read Skyrim knowledge; a welcome, random or bored cue
            // keeps only its own sources.
            $knowledge = $trigger !== null || $wait !== null ? [] : self::knowledge($prepared['settings'], $prepared['history'], $scene, $commentary);
            // Share only the generation budget with other casts, outside both checkpoint transactions.
            $release = null;
            if ($prepared['conversation_id'] !== null) {
                $branch = NarratorBranches::open($playthrough);
                $release = DialogueRechat::acquireGeneration([
                    'multichat' => true,
                    'playthrough_id' => $playthrough,
                    'conversation_id' => $prepared['conversation_id'],
                    'generations' => $prepared['generations'],
                ], static fn (): bool => !Playthrough::companionCommentSessionMatches($playthrough, $session)
                    || $branch->generationCancelled($operation));
            }
            try {
                $text = NarratorReply::generate($prepared['settings'], $prepared['context'], $scene, $prepared['background'], $commentary, $trigger,
                    knowledge: $knowledge, wait: $wait, turnHooks: $turnHooks, requestId: $operation);
            } finally {
                if ($release !== null) {
                    $release();
                }
            }
        } elseif ($item['kind'] === 'line') {
            $text = $item['text'];
        } else {
            $text = NarratorReply::generate($prepared['settings'], [], null, '', false, null,
                ['title' => $reading['title'], 'heard' => $item['heard'], 'end' => $item['kind'] === 'end'], turnHooks: $turnHooks, requestId: $operation);
        }
        // Each extra line, the first or a later one, rolls the chance to join on its own; the roll only gates the decision.
        $spoken = $prepared['joining'] ? $prepared['manifest']['invitation']['spoken'] : [];
        $prefs = $prepared['prefs'];
        $guest = null;
        if ($prepared['candidates'] && count($spoken) < $prefs['limit'] && random_int(1, 100) <= $prefs['chance']) {
            $guest = self::nextSpeaker($playthrough, $session, $operation, $narrator, $prepared, $text);
        }
        $publish = Playthrough::withActivePlaythrough($playthrough, static function () use (
            $playthrough, $session, $parent, $operation, $digest, $narrator, $prepared, $text, $reading, $item, $summary, $spoken, $prefs, $guest, $wait
        ): array {
            // Every line is for the load that asked; once another load or none is current it is dropped, and so is one the game cancelled.
            $dao = NarratorBranches::open($playthrough);
            if (!Playthrough::companionCommentSessionMatches($playthrough, $session) || $dao->generationCancelled($operation)) {
                throw new DomainException();
            }
            $manifest = $prepared['manifest'];
            // Book lines stay out of the narrator's private history.
            if ($item === null || $item['kind'] !== 'line') {
                $entry = self::newId();
                $dao->appendEntry($narrator, $entry, $manifest['narrators'][$narrator]['head'], 'narrator', $text);
                $manifest['narrators'][$narrator]['head'] = $entry;
            }
            // A Smart Wait's operation is the wait itself; the people who were nearby remember how it was spent.
            if ($wait !== null) {
                SmartWaitScene::tell($playthrough, $operation, $text);
            }
            // The child holds the reading as it will be once this item has played; applying the child confirms it.
            if ($reading !== null) {
                $manifest['book'] = $reading['book'];
            }
            $token = self::newId();
            // A single-use operation is valid only on this exact child and load. Each guest can speak once.
            unset($manifest['invitation']);
            // The chosen guest is invited only while the conversation settings it was chosen under still hold.
            if ($guest !== null && in_array($guest, $prepared['candidates'], true)
                && NarratorConversation::read($playthrough)['revision'] === $prefs['revision']) {
                $manifest['invitation'] = ['token' => $token, 'session' => $session, 'operation' => self::newId(),
                    'speaker' => $guest, 'spoken' => [...$spoken, $guest], 'revision' => $prefs['revision']];
                if ($prepared['conversation_id'] !== null) {
                    $manifest['invitation']['conversation_id'] = $prepared['conversation_id'];
                }
                if ($prepared['group']) {
                    $manifest['invitation']['group'] = true;
                }
            }
            // A summary carries the parent's reading over unchanged; only its action tells it apart, and its
            // answer repeats that reading so the game can match it to the applied parent.
            $dao->appendManifest($token, $parent, $operation, $session, $summary === null ? 'generate' : self::BOOK_SUMMARY_ACTION, $digest, $manifest);
            // The committed child now refuses the operation, so the claim is no longer needed.
            $dao->releaseGeneration($operation);

            // A guest is not addressed by the player, so only a narrator talked to directly adds its history.
            return self::describe($dao, $token, $manifest, true, $prepared['joining'] ? null : self::addressedId($manifest, $narrator))
                + ['narrator_id' => $narrator, 'reply' => $text]
                + ($reading === null && $summary === null ? [] : self::bookSummary($manifest));
        }, serializeDialogue: true);
        if (!isset($publish['result'])) {
            throw new DomainException();
        }
        // A book line read as written is not an AI turn.
        if ($item === null || $item['kind'] !== 'line') {
            $turnHooks->completed($operation, $text);
        }

        return $publish['result'];
    }

    /**
     * The selected ordinary narrator of $parent whose approved definition may answer a quest comment, read inside the
     * caller's active-playthrough lock; null when the parent is unknown, $narrator is not its selected ordinary
     * narrator, or the definition's profile is gone, and then no narrator rolls.
     *
     * @return array{manifest: array, definition: string, settings: array}|null
     */
    public static function questNarrator(string $playthrough, string $parent, string $narrator): ?array
    {
        $dao = NarratorBranches::open($playthrough);
        $manifest = $dao->manifest($parent);
        $entry = $manifest['narrators'][$narrator] ?? null;
        if ($entry === null || $manifest['selected'] !== $narrator) {
            return null;
        }
        $settings = $dao->definition($narrator, $entry['definition']);
        if ($settings === null || ($settings['profile_id'] !== null && Profile::findById($settings['profile_id']) === null)) {
            return null;
        }

        if (isset($entry['dynamic'])) {
            $settings = NarratorDynamicProfile::apply($dao, $entry, $narrator, $settings, NarratorConversation::read($playthrough));
        }
        return ['manifest' => $manifest, 'definition' => $entry['definition'], 'settings' => $settings];
    }

    /**
     * Adds the private history and the player background an admitted quest narrator's line is written from,
     * inside the same lock as its admission.
     *
     * @param array{manifest: array, definition: string, settings: array} $selected From questNarrator().
     */
    public static function prepareQuest(string $playthrough, string $narrator, array $selected): array
    {
        $head = $selected['manifest']['narrators'][$narrator]['head'];

        return $selected + [
            'history' => $head === null ? [] : NarratorBranches::open($playthrough)->history($narrator, $head),
            'background' => self::background($playthrough, $selected['settings']),
        ];
    }

    /**
     * Commits an admitted quest narrator line, $narrator's or that of the chorus member questSpeaker() put in
     * $prepared, as the child of $parent under the occurrence $operation, then prepares its optional voice; null, with nothing committed, unless $inTime() holds and the load is still current, $parent
     * still has $narrator selected with the same definition opted in, and the game has not cancelled the occurrence.
     * A committed line releases the occurrence claim, as its child now refuses the occurrence; otherwise it stays taken.
     * $inTime() runs last, inside the publishing transaction, so database work it does (ending the admission and
     * starting the shared cooldown) commits only with the line, and a false answer commits nothing.
     *
     * @param array{definition: string, settings: array} $prepared From prepareQuest().
     * @param callable(): bool $inTime
     * @return array{token: string}|null
     */
    public static function publishQuest(string $playthrough, string $session, string $parent, string $operation, string $digest, string $narrator, array $prepared, string $text, callable $inTime): ?array
    {
        $publish = Playthrough::withActivePlaythrough($playthrough, static function () use (
            $playthrough, $session, $parent, $operation, $digest, $narrator, $prepared, $text, $inTime
        ): ?string {
            if (!Playthrough::companionCommentSessionMatches($playthrough, $session)) {
                return null;
            }
            $dao = NarratorBranches::open($playthrough);
            $current = self::questNarrator($playthrough, $parent, $narrator);
            if ($current === null || $current['definition'] !== $prepared['definition'] || $dao->operation($operation) !== null
                || ($current['settings']['quest_comment_enabled'] ?? false) !== true || $dao->generationCancelled($operation)) {
                return null;
            }
            $manifest = $current['manifest'];
            // A chorus member questSpeaker() chose speaks only while it is still in the chorus on the same definition.
            $speaker = $prepared['speaker'] ?? $narrator;
            if ($speaker !== $narrator && (($manifest['narrators'][$speaker]['definition'] ?? null) !== $prepared['speaker_definition']
                || !in_array($speaker, self::chorus($manifest, NarratorConversation::read($playthrough)), true))) {
                return null;
            }
            // Last, and in this transaction: the caller's deadline and admission ticket, which starts the shared
            // cooldown only together with the committed line.
            if (!$inTime()) {
                return null;
            }
            $entry = self::newId();
            $dao->appendEntry($speaker, $entry, $manifest['narrators'][$speaker]['head'], 'narrator', $text);
            $manifest['narrators'][$speaker]['head'] = $entry;
            $token = self::newId();
            $dao->appendManifest($token, $parent, $operation, $session, 'generate', $digest, $manifest);
            // The committed child refuses the occurrence from now on.
            $dao->releaseGeneration($operation);

            return $token;
        }, serializeDialogue: true);
        $token = $publish['result'] ?? null;
        if (!is_string($token)) {
            return null;
        }
        // The committed text and its checkpoint remain usable when optional voice generation fails.
        try {
            NarratorAudio::prepare($token, $prepared['settings'], $text);
        } catch (\Throwable $failure) {
            \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'Narrator', 'Reply sent without audio: ' . $failure::class);
        }

        return ['token' => $token];
    }

    /**
     * The player's biography for an ordinary narrator's line: kept, private or known to all, unless the prompt selection
     * of its profile, else the global one, leaves out nearby actors or their summary.
     */
    private static function background(string $playthrough, array $settings): string
    {
        $selection = self::promptSelection($settings);
        if ($selection->excludes('nearby_actors') || $selection->excludes('nearby_actors.basic_summary')) {
            return '';
        }

        return Playthrough::readBackground($playthrough)['background'] ?? '';
    }

    /**
     * The prompt sections the narrator's profile, else the global setting, leaves out; NarratorReply reads it for goals.
     */
    public static function promptSelection(array $settings): PromptContextSelection
    {
        $config = new ConfigManager();
        $key = ConfigManager::CONTEXT_PROMPT_EXCLUDED_SECTIONS;
        $metadata = $settings['profile_id'] === null ? null : Profile::findById($settings['profile_id'])?->getMetadata();
        // Checked again with the setting's validation, as PromptContextSelection does; a malformed value leaves nothing out.
        $sections = $config->appliedOverride($key, [ConfigManager::OVERRIDES_FIELD => [$key => $config->explainProfile($key, $settings['profile_id'], $metadata)['value']]]);

        return new PromptContextSelection(is_array($sections) ? $sections : []);
    }

    /**
     * The Skyrim knowledge articles, as {topic, content}, an ordinary narrator's oghma_knowledge_tags allow for this turn;
     * without tags it knows all.
     *
     * Only for a reply or a requested commentary, never a cue. Topics come only from the scene's place and, on a reply,
     * the player's own latest private line; no model is
     * asked. Nothing is read when the profile leaves out the knowledge section, and
     * a lookup that fails, a catalog never imported included, gives no articles rather than stopping the reply.
     *
     * @param list<array{role: string, body: string}> $history The narrator's private history, oldest first.
     * @return list<array{topic: string, content: string}>
     */
    private static function knowledge(array $settings, array $history, ?array $scene, bool $withoutPlayerLine): array
    {
        $tags = $settings['oghma_knowledge_tags'] ?? null;
        if (self::promptSelection($settings)->excludes('knowledge')) {
            return [];
        }
        $last = $history === [] ? null : $history[array_key_last($history)];
        $line = !$withoutPlayerLine && ($last['role'] ?? null) === 'player' ? $last['body'] : null;
        try {
            $articles = OghmaNarratorKnowledge::knowledgeFor(is_string($tags) ? $tags : null, $settings['profile_id'], $scene['name'] ?? null, $line);
        } catch (\Throwable $failure) {
            \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'Narrator', 'Reply sent without knowledge: ' . $failure::class);
            return [];
        }

        return array_map(static fn (array $article): array => ['topic' => $article['topic'], 'content' => $article['content']], $articles);
    }

    /**
     * The stored opt-in of each ordinary narrator on this manifest, for the paired game to merge. An absent entry stays
     * off, and only a stored boolean is passed on.
     */
    private static function historyAccess(array $manifest): stdClass
    {
        $access = new stdClass();
        $stored = $manifest['narrator_history_access'] ?? null;
        if (!is_array($stored)) {
            return $access;
        }
        foreach ($manifest['narrators'] as $id => $entry) {
            $id = (string) $id;
            if (!is_array($entry) || !array_key_exists($id, $stored) || !is_bool($stored[$id])) {
                continue;
            }
            $access->{$id} = $stored[$id];
        }

        return $access;
    }

    /**
     * Describe a committed reply as spoken by the one entry whose head moved since the parent checkpoint.
     * The selection is not consulted, so a reply of an addressed narrator is never attributed to the selected one.
     * A book child, one whose reading differs from its parent's, is only described during the load that asked for it.
     */
    private static function describeReply(string $playthrough, NarratorBranches $dao, array $reply): array
    {
        $before = $reply['parent_token'] === null ? null : $dao->manifest($reply['parent_token']);
        $after = $reply['manifest'];
        if ($before === null || $before['selected'] !== $after['selected'] || count($before['narrators']) !== count($after['narrators'])) {
            throw new DomainException();
        }
        $speaker = null;
        foreach ($after['narrators'] as $id => $entry) {
            $previous = $before['narrators'][$id] ?? null;
            if ($previous === null || $previous['definition'] !== $entry['definition']) {
                throw new DomainException();
            }
            if ($previous['head'] !== $entry['head']) {
                if ($speaker !== null) {
                    throw new DomainException();
                }
                $speaker = (string) $id;
            }
        }
        // A book child moved the reading; its line is read again from the book, as it never entered a history.
        if (($before['book'] ?? null) !== ($after['book'] ?? null)) {
            if (!Playthrough::companionCommentSessionMatches($playthrough, $reply['session_id'])) {
                throw new DomainException();
            }
            $item = self::bookItem($before, $after);
            // The reader is the lead voice, or the chorus member chosen when the reading started.
            $reader = $after['book']['state']['narrator_id'];
            if (!is_array($after['narrators'][$reader] ?? null)
                || $speaker !== ($item['kind'] === 'line' ? null : $reader)) {
                throw new DomainException();
            }
            if ($item['kind'] === 'line') {
                return self::describe($dao, $reply['token'], $after, true)
                    + ['narrator_id' => $reader, 'reply' => $item['text']] + self::bookSummary($after);
            }
        }
        $history = $speaker === null ? [] : $dao->history($speaker, $after['narrators'][$speaker]['head']);
        $last = $history === [] ? null : $history[array_key_last($history)];
        if ($last === null || $last['role'] !== 'narrator') {
            throw new DomainException();
        }

        // A guest line is told apart by the invitation its parent issued, and adds no addressed history.
        $guest = ($before['invitation']['token'] ?? null) === $reply['parent_token'] && ($before['invitation']['speaker'] ?? null) === $speaker;

        return self::describe($dao, $reply['token'], $after, true, $guest ? null : self::addressedId($after, $speaker))
            + ['narrator_id' => $speaker, 'reply' => $last['body']]
            + (($after['invitation']['token'] ?? null) === $reply['token']
                ? ['guest_id' => $after['invitation']['speaker'], 'guest_operation' => $after['invitation']['operation']] : [])
            + (($before['book'] ?? null) !== ($after['book'] ?? null) || $reply['action'] === self::BOOK_SUMMARY_ACTION
                ? self::bookSummary($after) : []);
    }

    /**
     * Present a manifest; the history stays the selected narrator's, and one addressed narrator's is added on request.
     * Each entry's settings are exactly what a client before the prompt settings knew; an ordinary narrator's prompt
     * settings are given apart, in narrator_context under its id, holding only the keys its definition has.
     */
    private static function describe(NarratorBranches $dao, ?string $token, array $manifest, bool $includeHistory, ?string $addressed = null): array
    {
        $selected = $manifest['selected'];
        $entries = $manifest['narrators'];
        $narrators = new stdClass();
        $context = new stdClass();
        foreach ($entries as $id => $entry) {
            $definition = $dao->definition($id, $entry['definition']);
            if ($definition === null) {
                throw new DomainException();
            }
            $narrators->{$id} = ['definition_id' => $entry['definition'], 'settings' => array_diff_key($definition, self::CONTEXT_SETTINGS)];
            $context->{$id} = (object) array_intersect_key($definition, self::CONTEXT_SETTINGS);
        }

        $head = $selected === null ? null : $entries[$selected]['head'];
        $described = [
            'token' => $token,
            'selected' => $selected,
            'narrators' => $narrators,
            'history' => $includeHistory && $head !== null ? $dao->history($selected, $head) : [],
            'narrator_context' => $context,
            'read_all_history_supported' => true,
            'narrator_history_access' => self::historyAccess($manifest),
        ];
        if (isset($entries[$selected]['dynamic'])) {
            $described['dynamic_profile'] = (object) NarratorDynamicProfile::values($dao, $entries[$selected], $selected);
        }
        if ($token !== null && ($manifest['selection_token'] ?? null) === $token) {
            $described['authored_selection'] = $selected;
        }
        if ($addressed !== null) {
            $addressedHead = $entries[$addressed]['head'];
            $described['addressed_id'] = $addressed;
            $described['addressed_history'] = $addressedHead === null ? [] : $dao->history($addressed, $addressedHead);
        }

        return $described;
    }

    /**
     * The entry id when it names a narrator that is not selected in this manifest: the entries the player talks to
     * apart from the selected narrator. Otherwise null.
     */
    private static function addressedId(array $manifest, mixed $narrator): ?string
    {
        if (!is_string($narrator) || !isset($manifest['narrators'][$narrator]) || $manifest['selected'] === $narrator) {
            return null;
        }

        return $narrator;
    }

    /**
     * A turn must address the selected narrator, with `addressed` another narrator of the manifest, or with `group`
     * any member of the chorus.
     */
    private static function addressable(array $manifest, string $narrator, array $input, array $prefs): bool
    {
        if (!isset($manifest['narrators'][$narrator])) {
            return false;
        }
        if (($input['group'] ?? false) === true) {
            return in_array($narrator, self::chorus($manifest, $prefs), true);
        }
        $addressed = ($input['addressed'] ?? false) === true;

        return $addressed ? $manifest['selected'] !== $narrator : $manifest['selected'] === $narrator;
    }

    /** The chorus of this manifest: the lead voice (selected) first, then each invited ordinary narrator still on it; empty without a lead. */
    private static function chorus(array $manifest, array $prefs): array
    {
        $lead = $manifest['selected'];
        if ($lead === null) {
            return [];
        }
        $members = [$lead];
        foreach ($prefs['included'] as $id) {
            if ($id !== $lead && is_array($manifest['narrators'][$id] ?? null)) {
                $members[] = $id;
            }
        }

        return array_values(array_unique($members));
    }

    /**
     * The chorus member a line to the whole chorus is meant for, read-only: the one member named at its start, else the
     * decision model's choice among the named members, or all of them, else the lead voice. Nothing is claimed or written,
     * and the model is asked outside any lock while the load stays current.
     *
     * @return array{narrator_id: string, via: 'named'|'decided'|'lead'}
     */
    private static function route(string $playthrough, string $session, string $parent, string $text): array
    {
        $read = Playthrough::withActivePlaythrough($playthrough, static function () use ($playthrough, $session, $parent): array {
            $dao = NarratorBranches::open($playthrough);
            $manifest = $dao->manifest($parent);
            if ($manifest === null || $manifest['selected'] === null || !Playthrough::companionCommentSessionMatches($playthrough, $session)) {
                throw new DomainException();
            }
            $members = [];
            foreach (self::chorus($manifest, NarratorConversation::read($playthrough)) as $id) {
                $definition = $dao->definition($id, $manifest['narrators'][$id]['definition']) ?? throw new DomainException();
                $members[] = ['id' => $id, 'name' => (string) $definition['name'],
                    'about' => is_string($definition['personality'] ?? null) ? $definition['personality'] : ''];
            }

            return ['lead' => $manifest['selected'], 'members' => $members];
        });
        $chorus = $read['result'] ?? throw new DomainException();
        // A narrator's name often carries a title ("Brother Ivo", "Old Tam"), so each capitalised word of it also
        // counts as its name; several members answering to one word stay ambiguous.
        $candidates = [];
        foreach ($chorus['members'] as $member) {
            $candidates[] = ['id' => $member['id'], 'name' => $member['name']];
            foreach (preg_split('/\s+/u', trim($member['name']), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                if (mb_strlen($word) >= 3 && preg_match('/^\p{Lu}/u', $word) === 1 && $word !== $member['name']) {
                    $candidates[] = ['id' => $member['id'], 'name' => $word];
                }
            }
        }
        $named = array_values(array_unique(SpeechTarget::candidatesNamedAtStart(['text' => $text, 'candidates' => $candidates])));
        if (count($named) === 1) {
            return ['narrator_id' => $named[0], 'via' => 'named'];
        }
        $pool = $named === [] ? $chorus['members']
            : array_values(array_filter($chorus['members'], static fn (array $member): bool => in_array($member['id'], $named, true)));
        $connector = count($pool) >= 2 ? self::decisionConnector() : null;
        $chosen = $connector === null ? null : self::askNarrator($connector, 'narrator.group_route',
            'The player wrote one line to a private chorus of narrators only the player hears. Choose the narrator the line is meant for, '
                . 'by name, title, role or what is asked of them. Choose none when it is for the whole chorus or nobody in particular.',
            'The line is for the whole chorus or nobody in particular, so the lead voice answers.', ['player_line' => mb_substr($text, 0, 1000)],
            $pool, 1500, [], static fn (): bool => !Playthrough::companionCommentSessionMatches($playthrough, $session));
        if (!Playthrough::companionCommentSessionMatches($playthrough, $session)) {
            throw new DomainException();
        }

        return $chosen === null ? ['narrator_id' => $chorus['lead'], 'via' => 'lead'] : ['narrator_id' => $chosen, 'via' => 'decided'];
    }

    /**
     * The guest invited to add a line after $text: the decision model's choice among the candidates, or nobody when it
     * chose none or gave no usable answer. Without a usable decision connector a candidate is drawn at random, as before.
     */
    private static function nextSpeaker(string $playthrough, string $session, string $operation, string $narrator, array $prepared, string $text): ?string
    {
        $candidates = $prepared['candidates'];
        $connector = self::decisionConnector();
        if ($connector === null) {
            return $candidates[array_rand($candidates)];
        }
        $name = $prepared['names'][$narrator] ?? (string) ($prepared['settings']['name'] ?? 'The narrator');
        // The last lines of the exchange, this one included, each cut short; a compact history is one text of lines.
        $lines = [];
        foreach ($prepared['context'] as $line) {
            foreach (is_array($line) ? [($line['speaker'] ?? $name) . ': ' . $line['body']] : explode("\n", (string) $line) as $one) {
                $lines[] = $one;
            }
        }
        $lines[] = $name . ': ' . $text;
        $members = array_map(static fn (string $id): array => ['id' => $id, 'name' => (string) ($prepared['names'][$id] ?? ''),
            'about' => $prepared['about'][$id] ?? ''], $candidates);
        $branch = NarratorBranches::open($playthrough);

        return self::askNarrator($connector, 'narrator.next_speaker',
            $name . ' just spoke the last line of a private exchange with the player. Choose the one other narrator who would naturally add a brief '
                . 'reaction now: the player spoke to several of them, the line invites a reply, or that narrator has a clear reason to chime in. '
                . 'Choose none when the exchange feels complete or nobody has a reason to speak.',
            'Nobody adds a line: the exchange is complete or nothing invites a reaction.',
            ['last_lines' => array_map(static fn (string $one): string => mb_substr($one, 0, 300), array_slice($lines, -6))],
            $members, 2500, ['request_id' => $operation],
            static fn (): bool => !Playthrough::companionCommentSessionMatches($playthrough, $session) || $branch->generationCancelled($operation));
    }

    /**
     * The chorus member who makes an automatic comment the lead voice $lead of $parent is due to make, else $lead.
     * $event is a key of AUTOMATIC_EVENTS, or book_continue for a later item or a resume of a reading. Read-only and
     * asked outside the lock: nothing is claimed. The lead voice keeps the comment when the playthrough leaves automatic
     * comments to it, its own switch for the event is off, the chorus has one member, or the decision model chose none,
     * was unsure, failed or timed out, or no decision connector is usable. A book whose unfinished reading a chorus
     * member holds stays with that reader, and the model is not asked.
     */
    private static function automaticSpeaker(string $playthrough, string $session, string $parent, string $operation, string $lead, string $event,
        ?string $rid, ?array $scene, ?string $quest = null): string
    {
        $read = Playthrough::withActivePlaythrough($playthrough, static function () use ($playthrough, $session, $parent, $operation, $lead, $event, $rid): ?array {
            $dao = NarratorBranches::open($playthrough);
            $manifest = $dao->manifest($parent);
            $prefs = NarratorConversation::read($playthrough);
            $entry = $manifest['narrators'][$lead] ?? null;
            // A retry is answered from its committed child, so it asks nothing either.
            if ($manifest === null || $manifest['selected'] !== $lead || !is_array($entry) || $prefs['automatic'] !== 'decide'
                || $dao->operation($operation) !== null || !Playthrough::companionCommentSessionMatches($playthrough, $session)) {
                return null;
            }
            $settings = $dao->definition($lead, $entry['definition']);
            $switch = ['welcome' => 'welcome_enabled', 'random' => 'random_enabled', 'bored' => 'bored_enabled',
                'quest' => 'quest_comment_enabled', 'book_summary' => 'books_only_narrator'][$event] ?? null;
            if ($settings === null || ($switch !== null && ($settings[$switch] ?? false) !== true)) {
                return null;
            }
            $chorus = self::chorus($manifest, $prefs);
            $title = null;
            if ($rid !== null) {
                try {
                    $stored = BookSummary::createDefault()->storedBook($rid);
                } catch (InvalidArgumentException) {
                    return null;
                }
                $title = (string) $stored->getTitle();
                // The reader of this book's unfinished reading keeps it; admitBook still checks its definition and text.
                $state = $manifest['book']['state'] ?? null;
                $reader = is_array($state) ? ($state['narrator_id'] ?? null) : null;
                if (($event === 'book' || $event === 'book_continue') && in_array($reader, $chorus, true)
                    && ($state['book_id'] ?? null) === (int) $stored->getId() && ($state['finished'] ?? null) !== true) {
                    return ['reader' => $reader];
                }
            }
            if ($event === 'book_continue' || count($chorus) < 2) {
                return null;
            }
            $members = [];
            foreach ($chorus as $id) {
                $definition = $dao->definition($id, $manifest['narrators'][$id]['definition']);
                if ($definition !== null) {
                    $members[] = ['id' => $id, 'name' => (string) $definition['name'],
                        'about' => is_string($definition['personality'] ?? null) ? $definition['personality'] : ''];
                }
            }

            return ['members' => $members, 'title' => $title];
        });
        $chorus = $read['result'] ?? null;
        if (isset($chorus['reader'])) {
            return $chorus['reader'];
        }
        $connector = count($chorus['members'] ?? []) >= 2 ? self::decisionConnector() : null;
        if ($connector === null) {
            return $lead;
        }
        // The moment as the game described it, each part bounded.
        $context = ['event' => self::AUTOMATIC_EVENTS[$event]];
        $place = array_filter([$scene['name'] ?? null, $scene['hold'] ?? null, $scene['weather'] ?? null], 'is_string');
        if ($place !== []) {
            $context['scene'] = mb_substr(implode(', ', $place), 0, 300);
        }
        if ($chorus['title'] !== null) {
            $context['book_title'] = mb_substr($chorus['title'], 0, 200);
        }
        if ($quest !== null) {
            $context['quest'] = mb_substr($quest, 0, 200);
        }
        $branch = NarratorBranches::open($playthrough);
        $chosen = self::askNarrator($connector, 'narrator.automatic_speaker',
            'A ' . self::AUTOMATIC_EVENTS[$event] . ' is due from a private chorus of narrators only the player hears. '
                . 'Choose the narrator who fits this moment best, by personality and what they care about.',
            'No narrator stands out for this moment, so the lead voice speaks.', $context, $chorus['members'], 2000,
            ['request_id' => $operation],
            static fn (): bool => !Playthrough::companionCommentSessionMatches($playthrough, $session) || $branch->generationCancelled($operation));
        \Chim\Lib\Logger::log(\Chim\Lib\Logger::INFO, 'Narrator', 'Automatic ' . $event . ' speaker: ' . ($chosen === null ? 'lead' : 'decided'));

        return $chosen ?? $lead;
    }

    /**
     * Hands an admitted quest comment of the lead voice $lead to the chorus member the decision model picks (see
     * automaticSpeaker()), with that member's own settings, history and player background; $prepared, from
     * prepareQuest(), is returned unchanged when the lead voice keeps it. publishQuest() checks the member again.
     *
     * @param array{manifest: array, definition: string, settings: array, history: array, background: string} $prepared
     */
    public static function questSpeaker(string $playthrough, string $session, string $parent, string $operation, string $lead, array $prepared, string $quest): array
    {
        $speaker = self::automaticSpeaker($playthrough, $session, $parent, $operation, $lead, 'quest', null, null, $quest);
        if ($speaker === $lead) {
            return $prepared;
        }
        $read = Playthrough::withActivePlaythrough($playthrough, static function () use ($playthrough, $parent, $lead, $speaker, $prepared): ?array {
            $current = self::questNarrator($playthrough, $parent, $lead);
            $entry = $current['manifest']['narrators'][$speaker] ?? null;
            if ($current === null || $current['definition'] !== $prepared['definition']
                || !in_array($speaker, self::chorus($current['manifest'], NarratorConversation::read($playthrough)), true)) {
                return null;
            }
            $dao = NarratorBranches::open($playthrough);
            $settings = $dao->definition($speaker, $entry['definition']);
            if ($settings === null || ($settings['profile_id'] !== null && Profile::findById($settings['profile_id']) === null)) {
                return null;
            }

            $settings = NarratorDynamicProfile::apply($dao, $entry, $speaker, $settings, NarratorConversation::read($playthrough));
            return ['speaker' => $speaker, 'speaker_definition' => $entry['definition'], 'settings' => $settings,
                'history' => $entry['head'] === null ? [] : $dao->history($speaker, $entry['head']),
                'background' => self::background($playthrough, $settings)] + $prepared;
        });

        return $read['result'] ?? $prepared;
    }

    /** The saved decision connector while decisions are on, else null. Narrator choices never fall back to a chat model. */
    private static function decisionConnector(): ?int
    {
        $config = new ConfigManager();
        return $config->decisionConnectorId();
    }

    /**
     * Asks the decision model for one of $members ({id, name, about}) or none. Null when it chose none, was unsure,
     * timed out, failed or was cancelled.
     */
    private static function askNarrator(int $connector, string $purpose, string $instruction, string $none, array $context, array $members, int $timeoutMs, array $meta, \Closure $cancelWhen): ?string
    {
        $options = [];
        foreach (array_slice($members, 0, ChoiceQuestion::EXTENDED_MAX_OPTIONS) as $index => $member) {
            $about = trim($member['about']);
            // ChoiceQuestion refuses a description with a line break, so whitespace is collapsed first.
            $options['n' . ($index + 1)] = ['id' => 'n' . ($index + 1), 'member' => $member['id'], 'description' => mb_substr((string) preg_replace('/\s+/u', ' ',
                $member['name'] . ($about !== '' ? ': ' . mb_substr($about, 0, 200) : '')), 0, 300)];
        }
        try {
            $result = TypedChoice::forDecisionConnector($connector)->choose(new ChoiceQuestion(
                purpose: $purpose,
                instruction: $instruction,
                context: $context,
                options: array_map(static fn (array $option): array => ['id' => $option['id'], 'description' => $option['description']], array_values($options)),
                fallback: ChoiceQuestion::NONE,
                allowNone: true,
                timeoutMs: $timeoutMs,
                cancelWhen: $cancelWhen,
                meta: $meta,
                maxOptions: ChoiceQuestion::EXTENDED_MAX_OPTIONS,
                noneDescription: $none,
            ));
        } catch (\Throwable $failure) {
            \Chim\Lib\Logger::log(\Chim\Lib\Logger::WARN, 'Narrator', 'Decision ' . $purpose . ' failed: ' . $failure::class);
            return null;
        }
        if ($result->source !== ChoiceResult::SOURCE_MODEL) {
            return null;
        }

        return $options[$result->chosen]['member'] ?? null;
    }

    /**
     * The kind of a generate trigger. A welcome's occurrence is the load it was sent for, so it must repeat the
     * session; a random or bored line's is the request itself, so it must repeat the operation.
     */
    private static function trigger(mixed $input, string $session, string $operation): string
    {
        if (!is_array($input) || array_is_list($input) || count($input) !== 2
            || !in_array($input['kind'] ?? null, self::TRIGGER_KINDS, true)
            || ($input['kind'] === 'plugin' ? self::id($input['occurrence_id'] ?? null) === $operation
                : self::id($input['occurrence_id'] ?? null) !== ($input['kind'] === 'welcome' ? $session : $operation))) {
            throw new InvalidArgumentException();
        }

        return $input['kind'];
    }

    /** A book request: the open book's runtime FormID exactly as the game writes it, and what to do with the reading. */
    private static function bookRequest(mixed $input): array
    {
        if (!is_array($input) || array_is_list($input) || count($input) !== 2 || !in_array($input['op'] ?? null, self::BOOK_OPS, true)
            || !is_string($input['rid'] ?? null) || RuntimeId::tryParse($input['rid'])?->value !== $input['rid']) {
            throw new InvalidArgumentException();
        }

        return ['rid' => $input['rid'], 'op' => $input['op']];
    }

    /** A book summary request: only the open book's runtime FormID, exactly as the game writes it. */
    private static function bookSummaryRequest(mixed $input): string
    {
        if (!is_array($input) || array_is_list($input) || count($input) !== 1
            || !is_string($input['rid'] ?? null) || RuntimeId::tryParse($input['rid'])?->value !== $input['rid']) {
            throw new InvalidArgumentException();
        }

        return $input['rid'];
    }

    /**
     * Admits one private book summary: the exact stored book of the rid, bounded by BookSummary, and the request
     * that asks the narrator for it. Refused while the companion's passage is pending, which stays untouched, and
     * for a book never captured, of no loaded plugin or without text.
     *
     * @return array{book_id: int, title: string, text: string, truncated: bool, turn: string}
     */
    private static function admitBookSummary(string $playthrough, string $session, string $rid): array
    {
        if (CompanionReading::hasPendingPassage($playthrough, $session)) {
            throw new DomainException();
        }
        try {
            return BookSummary::createDefault()->narratorSummary($rid);
        } catch (InvalidArgumentException) {
            throw new DomainException();
        }
    }

    /**
     * Admits one book item for its reader (the selected narrator, or the chorus member chosen to read it) and returns
     * it with the reading as the child keeps it.
     *
     * `start` continues this narrator definition's unfinished reading of the same book while its text is
     * unchanged, resuming it when it waits, and otherwise begins a new one with the definition's cadence.
     * The book is its core_book row, so a remapped runtime FormID still finds the reading. `next` and `resume`
     * only continue that reading, and `next` never passes a wait. A `resume` with no reading of this definition,
     * after the narrator's settings changed, starts the book again. Every op is refused while the companion's
     * passage is pending. The returned state already counts the item, so it is confirmed only when the game
     * applies the child after playing it.
     */
    private static function admitBook(string $playthrough, string $session, array $manifest, string $narrator, string $definition, array $settings, array $book): array
    {
        // The companion's passage keeps playing undisturbed; the narrator waits until it has been heard.
        if (CompanionReading::hasPendingPassage($playthrough, $session)) {
            throw new DomainException();
        }
        try {
            $stored = BookSummary::createDefault()->storedBook($book['rid']);
            $text = $stored->getPlainText();
            $sequence = self::ownReading($manifest['book'] ?? null, (int) $stored->getId(), $narrator, $definition, $text);
            // A resume with no reading of this definition to continue, after the narrator's settings changed, starts
            // the book again with the new settings rather than leaving it stuck.
            if ($book['op'] === 'start' || ($book['op'] === 'resume' && $sequence === null)) {
                if ($sequence === null || $sequence->status() === 'finished') {
                    $sequence = NarratorBookSequence::start((int) $stored->getId(), $text, self::newId(), $narrator, $definition,
                        $settings['book_mode'] ?? NarratorBookSequence::MODE_AUTO,
                        $settings['book_lines_per_batch'] ?? NarratorBookSequence::DEFAULT_LINES_PER_BATCH);
                } elseif ($sequence->status() === 'waiting') {
                    // An explicit start of the same book resumes it, so a client that lost the waiting state can go on.
                    $sequence = $sequence->resume();
                }
            } elseif ($sequence !== null && $book['op'] === 'resume') {
                $sequence = $sequence->resume();
            }
        } catch (InvalidArgumentException) {
            // A book never captured, of no loaded plugin or without text is a refusal, not a bad request.
            throw new DomainException();
        }
        $item = $sequence?->next() ?? throw new DomainException();
        $after = $sequence->accept(['status' => 'completed', 'key' => $item['key'], 'digest' => $item['digest']]) ?? throw new DomainException();

        return ['item' => $item, 'title' => $stored->getTitle(), 'book' => ['rid' => $book['rid'], 'state' => $after->toArray()]];
    }

    /**
     * The manifest's reading when it is this narrator definition's reading of this book and still matches the
     * book's text, otherwise null: a reading by another narrator, definition or book, or a damaged one, is never continued.
     */
    private static function ownReading(mixed $entry, int $bookId, string $narrator, string $definition, string $text): ?NarratorBookSequence
    {
        $state = is_array($entry) ? ($entry['state'] ?? null) : null;
        if (!is_array($state) || ($state['book_id'] ?? null) !== $bookId || ($state['narrator_id'] ?? null) !== $narrator
            || ($state['definition_id'] ?? null) !== $definition) {
            return null;
        }
        try {
            return NarratorBookSequence::restore($state, $text);
        } catch (InvalidArgumentException|DomainException) {
            return null;
        }
    }

    /**
     * Reads again the book item a committed child confirms, from the child's reading and its parent's.
     *
     * The child must hold exactly the reading its parent's (or a new one's first line) reaches after that item,
     * so a damaged or foreign state is refused rather than described.
     */
    private static function bookItem(array $before, array $after): array
    {
        $state = $after['book']['state'] ?? null;
        $book = is_int($state['book_id'] ?? null) ? Book::find($state['book_id']) : null;
        if ($book === null || !is_string($after['book']['rid'] ?? null)) {
            throw new DomainException();
        }
        $text = $book->getPlainText();
        try {
            $child = NarratorBookSequence::restore($state, $text)->toArray();
            $previous = $before['book']['state'] ?? null;
            $sequence = is_array($previous) && ($previous['reading_id'] ?? null) === $child['reading_id']
                ? NarratorBookSequence::restore($previous, $text)
                : NarratorBookSequence::start($child['book_id'], $text, $child['reading_id'], $child['narrator_id'], $child['definition_id'],
                    $child['mode'], $child['lines_per_batch']);
            if ($sequence->status() === 'waiting') {
                $sequence = $sequence->resume();
            }
        } catch (InvalidArgumentException) {
            throw new DomainException();
        }
        $item = $sequence->next() ?? throw new DomainException();
        $accepted = $sequence->accept(['status' => 'completed', 'key' => $item['key'], 'digest' => $item['digest']]);
        if ($accepted === null || $accepted->toArray() !== $child) {
            throw new DomainException();
        }

        return $item;
    }

    /**
     * The manifest's reading as {book: {rid, status}} when its reader, the selected narrator or the chorus member
     * chosen to read it, is an ordinary entry still on its current definition, otherwise nothing; status is reading,
     * waiting (for an explicit resume) or finished.
     */
    private static function bookSummary(array $manifest): array
    {
        $book = $manifest['book'] ?? null;
        $state = $book['state'] ?? null;
        $reader = is_array($state) && is_string($state['narrator_id'] ?? null) ? $manifest['narrators'][$state['narrator_id']] ?? null : null;
        if (($manifest['selected'] ?? null) === null || !is_array($reader)
            || ($state['definition_id'] ?? null) !== ($reader['definition'] ?? null)) {
            return [];
        }
        $status = ($state['finished'] ?? null) === true ? 'finished' : (($state['waiting'] ?? null) === true ? 'waiting' : 'reading');

        return ['book' => ['rid' => $book['rid'], 'status' => $status]];
    }

    /** Only named location, region, weather and interior state may enter this prompt. */
    private static function scene(mixed $input): ?array
    {
        if ($input === null) {
            return null;
        }
        if (!is_array($input) || array_is_list($input)) {
            throw new InvalidArgumentException();
        }

        $scene = [];
        foreach (['name', 'hold'] as $key) {
            if (isset($input[$key])) {
                $scene[$key] = self::text($input[$key], 256, true);
            }
        }
        if (is_bool($input['interior'] ?? null)) {
            $scene['interior'] = $input['interior'];
        }
        if (in_array($input['weather'] ?? null, ['clear', 'cloudy', 'rain', 'snow'], true)) {
            $scene['weather'] = $input['weather'];
        }
        return $scene === [] ? null : $scene;
    }

    /**
     * Applies authored ordinary narrators onto this exact manifest.
     *
     * Observes the exact checkpoint, makes each authored row without an unapplied draft mirror that checkpoint
     * (its settings, and whether it is still on the branch), then folds the drafts targeted at this parent, and
     * the drafts saved for the next load, into an immutable child. A prepared child is returned again after
     * response loss. A later native sync naming it as its parent acknowledges game application, which is
     * separate from Skyrim save capture.
     *
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    private static function syncAuthored(
        NarratorBranches $dao,
        string $playthrough,
        string $session,
        ?string $parent,
        string $operation,
        string $digest,
        array $manifest,
    ): array {
        $store = new NarratorAuthoredDAO(Database::getEntityManager()->getConnection(), $playthrough);
        $applied = NarratorAuthoring::confirmedApplied($manifest);
        $store->rememberConfirmed(
            $applied,
            is_string($manifest['selected'] ?? null) ? $manifest['selected'] : null,
        );
        $observed = $store->authoringTarget();
        if ($parent === null) {
            $store->observeTarget(null, null, $session);
        } else {
            $store->acknowledgeDrafts($parent, $applied);
            if ($observed === null || ($observed['parent_token'] !== $parent || $observed['observed_session'] !== $session)) {
                $store->observeTarget($parent, self::newId(), $session);
            }
        }
        self::mirrorBranch($dao, $store, $manifest);
        self::seedAuthored($dao, $store, $manifest);
        // Narrators enabled plugins ship (content.narrators) join, leave or come back as next-load drafts.
        PluginNarrators::sync($store, Database::getEntityManager()->getConnection());
        $changed = false;
        $prepared = [];
        if ($parent === null) {
            $id = NarratorAuthoring::DEFAULT_ID;
            $builtin = NarratorAuthoring::materializeDefault($store);
            if ($builtin === 'inserted' || $builtin === 'present') {
                // The shipped narrator starts as the Narrators page last saved it, or as shipped when it was never edited.
                $row = null;
                foreach ($store->rows() as $stored) {
                    if ($stored['id'] === $id) {
                        $row = $stored;
                    }
                }
                $settings = $row['settings'] ?? NarratorAuthoring::defaultSettings();
                $definition = self::newId();
                $dao->appendDefinition($id, $definition, NarratorAuthoring::definitionSettings($settings));
                $manifest['narrators'][$id] = ['definition' => $definition, 'head' => null];
                self::setHistoryBit($manifest, $id, $settings['read_all_history'] === true);
                self::markApplied($manifest, $id, $row['revision'] ?? NarratorAuthoring::VIRTUAL_REVISION);
                NarratorAuthoring::selectShippedDefault($parent, $manifest);
                $changed = true;
                // A draft of that row is now in this child, so it is prepared here and acknowledged like any other.
                $draft = $row === null ? null : $store->draft($id);
                if ($draft !== null && !$draft['applied'] && $draft['revision'] === $row['revision']) {
                    if ($draft['prepared_token'] !== null) {
                        $store->resetPrepared($id);
                    }
                    $prepared[$id] = $row['revision'];
                }
            }
        }
        // This parent and its ancestors, nearest first. A draft sent to a checkpoint applies on any later checkpoint
        // that continues from it, such as the welcome line that can land between the load and this sync.
        $lineage = [];
        for ($token = $parent, $hops = 0; is_string($token) && $hops < self::DRAFT_LINEAGE_HOPS; ++$hops) {
            $lineage[] = $token;
            $token = $dao->checkpointParent($token);
        }
        $matching = [];
        foreach ($store->rows() as $row) {
            $draft = $store->draft($row['id']);
            if ($draft === null || $draft['applied'] || $draft['revision'] !== $row['revision'] || isset($prepared[$row['id']])) {
                continue;
            }
            // A next-load draft goes to whichever parent this sync names; a targeted one to its own checkpoint or a later one.
            $nextLoad = $draft['next_sync'] && $draft['parent_token'] === null;
            if (!$nextLoad && !in_array($draft['parent_token'], $lineage, true)) {
                continue;
            }
            if ($draft['prepared_token'] !== null) {
                $preparedOn = $dao->checkpointParent($draft['prepared_token']);
                $moved = $preparedOn === false || $preparedOn !== $parent;
                if ($draft['prepared_session'] !== $session || $moved) {
                    if (!$nextLoad && !$moved) {
                        continue;
                    }
                    // Another load, or another parent, had it prepared and never applied it, so it is prepared again on this parent.
                    $store->resetPrepared($row['id']);
                } else {
                    $existing = $dao->manifest($draft['prepared_token']);
                    if ($existing === null) {
                        throw new DomainException();
                    }

                    return self::describe($dao, $draft['prepared_token'], $existing, true) + self::bookSummary($existing);
                }
            }
            $matching[] = [$row, $draft['changes']];
        }
        foreach ($matching as [$row, $changes]) {
            if (self::applyAuthored($dao, $manifest, $row, $changes)) {
                $changed = true;
                $prepared[$row['id']] = $row['revision'];
            }
        }
        // A web selection is a one-shot edit. Never force it again after a later in-game switch.
        $prefs = NarratorConversation::read($playthrough);
        $original = $prefs;
        $switched = false;
        $pending = $prefs['pending'] ?? null;
        if ($pending !== null) {
            // Recover a switch queued by the earlier menu while its original target is still known.
            if (isset($prefs['target']) && $prefs['target'] === ($observed['target_id'] ?? null)) {
                $prefs['pending_parent'] = $observed['parent_token'];
                unset($prefs['target']);
            }
            // A later checkpoint that continues from the one the switch was sent to takes it too, such as the welcome
            // line that can land first on load, unless the player chose another narrator in game since.
            $from = $prefs['pending_parent'] ?? null;
            $followed = is_string($from) && $from !== $parent && in_array($from, $lineage, true)
                && ($dao->manifest($from)['selected'] ?? null) === ($manifest['selected'] ?? null);
            $matches = !isset($prefs['target']) && ($from === null || $from === $parent || $followed);
            $acknowledged = isset($manifest['selection_revision'])
                && $manifest['selection_revision'] === ($prefs['pending_revision'] ?? null);
            if ($acknowledged || ($matches && $manifest['selected'] === $pending)) {
                unset($prefs['pending'], $prefs['pending_parent'], $prefs['pending_revision'], $prefs['target']);
            } elseif ($matches && isset($manifest['narrators'][$pending])) {
                $manifest['selected'] = $pending;
                $manifest['selection_revision'] = $prefs['pending_revision'] ??= $prefs['revision'];
                $switched = true;
                $changed = true;
            }
        }
        // A shared edit is a one-time patch. Keep it until the game reports the child, then let
        // later edits made in Skyrim stand, even if the player loads another save.
        if ($prefs['behavior']) {
            $revision = $prefs['behavior_revision'] ??= $prefs['revision'];
            if (($manifest['behavior_revision'] ?? null) === $revision) {
                $prefs['behavior'] = [];
                unset($prefs['behavior_revision']);
            } else {
                foreach ($manifest['narrators'] as $id => $entry) {
                    $definition = $dao->definition($id, $entry['definition']);
                    $updated = array_replace($definition, $prefs['behavior']);
                    if ($updated !== $definition) {
                        $definitionId = self::newId();
                        $dao->appendDefinition($id, $definitionId, $updated);
                        $manifest['narrators'][$id]['definition'] = $definitionId;
                    }
                }
                $manifest['behavior_revision'] = $revision;
                $changed = true;
            }
        }
        if ($prefs !== $original) {
            ++$prefs['revision'];
            Database::getEntityManager()->getConnection()->update('core_playthrough',
                ['narrator_preferences' => json_encode($prefs, JSON_THROW_ON_ERROR)], ['playthrough_id' => $playthrough]);
        }
        if (!$changed) {
            return self::describe($dao, $parent, $manifest, true) + self::bookSummary($manifest);
        }
        $token = self::newId();
        if ($switched) {
            $manifest['selection_token'] = $token;
        }
        $dao->appendManifest($token, $parent, $operation, $session, 'sync_authored', $digest, $manifest);
        foreach ($prepared as $id => $revision) {
            $store->recordPrepared($id, $revision, $token, $session);
        }

        return self::describe($dao, $token, $manifest, true) + self::bookSummary($manifest);
    }

    /**
     * Makes each authored row whose last change, if any, this checkpoint already holds mirror it: its settings become the
     * branch definition's (with a new revision, so an editor still holding the old one is refused as stale), a
     * row already equal is marked as mirroring it, and a retired row that the checkpoint still holds, as after
     * loading an older save, is shown again while the cap allows.
     *
     * @param array<string, mixed> $manifest
     */
    private static function mirrorBranch(NarratorBranches $dao, NarratorAuthoredDAO $store, array $manifest): void
    {
        $narrators = $manifest['narrators'] ?? null;
        if (!is_array($narrators)) {
            throw new DomainException();
        }
        foreach ($store->rows() as $row) {
            $entry = $narrators[$row['id']] ?? null;
            if (!is_array($entry) || !is_string($entry['definition'] ?? null)) {
                continue;
            }
            // A pending change waits for its checkpoint.
            $draft = $store->draft($row['id']);
            if ($draft !== null && !$draft['applied']) {
                continue;
            }
            if ($row['retired']) {
                if ($store->count() >= NarratorAuthoring::MAX_NARRATORS) {
                    continue;
                }
                $store->markRetired($row['id'], false);
            }
            // A change applied on another branch stays shown, so it can be reapplied here.
            if ($draft !== null && self::appliedRevision($manifest, $row['id']) !== $draft['revision']) {
                continue;
            }
            $definition = $dao->definition($row['id'], $entry['definition']);
            $branch = $definition === null ? null : NarratorAuthoring::snapshot($definition, self::historyBit($manifest, $row['id']));
            if ($branch === null) {
                continue;
            }
            if ($branch == $row['settings']) {
                if ($row['branch_revision'] !== $row['revision']) {
                    $store->markBranchSynced($row['id'], $row['revision']);
                }
                continue;
            }
            $store->refreshFromBranch($row['id'], $row['revision'], $branch);
        }
    }

    /**
     * Copies this branch's ordinary narrators into the authoring table until it holds 32.
     *
     * An entry that is already authored or missing the six base fields is left out.
     * On a later confirmed load, copy any newly encountered ordinary IDs without changing existing rows.
     *
     * @param array<string, mixed> $manifest
     */
    private static function seedAuthored(NarratorBranches $dao, NarratorAuthoredDAO $store, array $manifest): void
    {
        $narrators = $manifest['narrators'] ?? null;
        if (!is_array($narrators)) {
            throw new DomainException();
        }
        $room = min(NarratorAuthoring::MAX_NARRATORS - $store->count(), NarratorAuthoring::MAX_STORED - $store->totalCount());
        foreach ($narrators as $id => $entry) {
            if ($room < 1) {
                break;
            }
            $id = (string) $id;
            if (!is_array($entry) || preg_match(MessageRequest::REQUEST_ID_PATTERN, $id) !== 1
                || $store->exists($id)) {
                continue;
            }
            $definitionId = $entry['definition'] ?? null;
            if (!is_string($definitionId)) {
                throw new DomainException();
            }
            $definition = $dao->definition($id, $definitionId);
            if ($definition === null) {
                throw new DomainException();
            }
            $settings = NarratorAuthoring::snapshot($definition, self::historyBit($manifest, $id));
            if ($settings === null) {
                continue;
            }
            $store->insert($id, 1, $settings);
            $room--;
        }
    }

    /**
     * Folds the changed fields of a targeted or next-load authoring revision into its parent: the base fields, the
     * optional settings and read_all_history, or a retirement, which leaves the narrator out of the child. The
     * shipped narrator's retirement and a retired row's creation change nothing.
     *
     * @param array<string, mixed> $manifest
     * @param array{id: string, revision: int, imported_revision: ?int, settings: array<string, mixed>} $row
     * @param array<string, mixed> $fields
     */
    private static function applyAuthored(NarratorBranches $dao, array &$manifest, array $row, array $fields): bool
    {
        $narrators = $manifest['narrators'] ?? null;
        if (!is_array($narrators)) {
            throw new DomainException();
        }
        $id = $row['id'];
        $entry = $narrators[$id] ?? null;
        if (($fields[NarratorAuthoring::RETIRE_CHANGE] ?? false) === true) {
            if (!is_array($entry) || $id === NarratorAuthoring::DEFAULT_ID) {
                return false;
            }
            self::retireEntry($manifest, $id);

            return true;
        }
        $imported = $row['imported_revision'];
        $created = $imported === null;
        if (!is_array($entry)) {
            if (!$created || $row['retired'] || count($narrators) >= NarratorAuthoring::MAX_NARRATORS) {
                return false;
            }
            $definitionId = self::newId();
            $dao->appendDefinition($id, $definitionId, NarratorAuthoring::definitionSettings($row['settings']));
            $manifest['narrators'][$id] = ['definition' => $definitionId, 'head' => null];
            self::setHistoryBit($manifest, $id, $row['settings']['read_all_history'] === true);
            self::markApplied($manifest, $id, $row['revision']);

            return true;
        }
        $applied = self::appliedRevision($manifest, $id);
        if ($applied !== null && $applied >= $row['revision']) {
            return false;
        }
        $definitionId = $entry['definition'] ?? null;
        if (!is_string($definitionId)) {
            throw new DomainException();
        }
        $previous = $dao->definition($id, $definitionId);
        if ($previous === null) {
            throw new DomainException();
        }
        $changed = false;
        $merged = array_replace($previous, array_intersect_key($fields, array_flip([...NarratorAuthoring::BASE_FIELDS, ...NarratorAuthoring::EXTRA_FIELDS])));
        if ($merged !== $previous) {
            $next = self::newId();
            $dao->appendDefinition($id, $next, $merged);
            $manifest['narrators'][$id]['definition'] = $next;
            $changed = true;
        }
        if (array_key_exists('read_all_history', $fields) && self::setHistoryBit($manifest, $id, $fields['read_all_history'])) {
            $changed = true;
        }
        if (self::markApplied($manifest, $id, $row['revision'])) {
            $changed = true;
        }

        return $changed;
    }

    /** The stored reader bit, off when this manifest has never recorded one for the narrator. */
    private static function historyBit(array $manifest, string $id): bool
    {
        $access = $manifest['narrator_history_access'] ?? null;
        if (!is_array($access) || array_is_list($access) || !is_bool($access[$id] ?? null)) {
            return false;
        }

        return $access[$id];
    }

    /** Records the reader bit. False when the manifest already stores this boolean. */
    private static function setHistoryBit(array &$manifest, string $id, bool $value): bool
    {
        $access = $manifest['narrator_history_access'] ?? null;
        if (is_array($access) && !array_is_list($access) && array_key_exists($id, $access) && $access[$id] === $value) {
            return false;
        }
        if (!is_array($access) || array_is_list($access)) {
            $access = [];
        }
        $access[$id] = $value;
        $manifest['narrator_history_access'] = $access;

        return true;
    }

    /** The authored revision already folded into this manifest, when it was recorded as an integer. */
    private static function appliedRevision(array $manifest, string $id): ?int
    {
        $applied = $manifest['authored_applied'] ?? null;
        if (!is_array($applied) || array_is_list($applied) || !is_int($applied[$id] ?? null)) {
            return null;
        }

        return $applied[$id];
    }

    /** Records the authored revision on the manifest. False when that revision is already recorded. */
    private static function markApplied(array &$manifest, string $id, int $revision): bool
    {
        if (self::appliedRevision($manifest, $id) === $revision) {
            return false;
        }
        $applied = $manifest['authored_applied'] ?? null;
        if (!is_array($applied) || array_is_list($applied)) {
            $applied = [];
        }
        $applied[$id] = $revision;
        $manifest['authored_applied'] = $applied;

        return true;
    }

    /**
     * An ordinary narrator may also carry welcome_enabled (a boolean, off when absent) and welcome_cooldown
     * (whole minutes from 1 to 1440, 10 when absent). Each is kept only when given, so a definition without
     * them stays exactly as before. An edit keeps an omitted one from
     * the narrator's previous definition. The book settings follow the same rules: book_mode (auto or stop,
     * auto when absent) and book_lines_per_batch (a whole number from 1 to 9007199254740991, 8 when absent).
     * So do the automatic line settings the game reads: random_enabled (off when absent), random_chance (percent,
     * 1 to 100, 15 when absent), random_cooldown (conversation turns, 0 to 10, 2 when absent), bored_enabled (off
     * when absent) and bored_chance (percent, 1 to 100, 25 when absent). So do the quest comment settings the server
     * reads: quest_comment_enabled (off when absent), quest_comment_chance (percent, 0 to 100, 10 when absent) and
     * quest_comment_cooldown (minutes, 1 to 60, 3 when absent), whose cooldown NPC and narrator comments share.
     * So does books_only_narrator (off when absent): the narrator, not an NPC, summarizes the open book on the chat key.
     * So does narrator_actions_enabled (on when absent): false keeps every narrator action from this narrator, even one
     * the Actions page turns on (NarratorActions::narratorAllows()).
     * So does read_all_history (off when absent): a boolean for an ordinary narrator only. It is checked here and
     * stored on the manifest sidecar by the edit, not in the definition this method returns; null or any other
     * type is refused.
     * So do the prompt texts of CONTEXT_SETTINGS, each a string within its byte limit and trimmed: prompt_head and goals
     * for the narrator's own turns, oghma_knowledge_tags for its Skyrim knowledge, and welcome_prompt, random_prompt,
     * bored_prompt and quest_comment_prompt for that one cue. An empty one is stored empty and reads as absent, so it
     * clears an earlier value; null or any other type is refused.
     */
    private static function settings(mixed $input): array
    {
        if (!is_array($input)) {
            throw new InvalidArgumentException();
        }
        $optional = [];
        if (array_key_exists('welcome_enabled', $input)) {
            if (!is_bool($input['welcome_enabled'])) {
                throw new InvalidArgumentException();
            }
            $optional['welcome_enabled'] = $input['welcome_enabled'];
        }
        if (array_key_exists('welcome_cooldown', $input)) {
            $cooldown = $input['welcome_cooldown'];
            if (!is_int($cooldown) || $cooldown < self::WELCOME_COOLDOWN_MIN || $cooldown > self::WELCOME_COOLDOWN_MAX) {
                throw new InvalidArgumentException();
            }
            $optional['welcome_cooldown'] = $cooldown;
        }
        if (array_key_exists('book_mode', $input)) {
            if (!in_array($input['book_mode'], [NarratorBookSequence::MODE_AUTO, NarratorBookSequence::MODE_STOP], true)) {
                throw new InvalidArgumentException();
            }
            $optional['book_mode'] = $input['book_mode'];
        }
        if (array_key_exists('book_lines_per_batch', $input)) {
            $batch = $input['book_lines_per_batch'];
            if (!is_int($batch) || $batch < 1 || $batch > self::BOOK_LINES_PER_BATCH_MAX) {
                throw new InvalidArgumentException();
            }
            $optional['book_lines_per_batch'] = $input['book_lines_per_batch'];
        }
        $ranges = [
            'random_chance' => [self::TRIGGER_CHANCE_MIN, self::TRIGGER_CHANCE_MAX],
            'random_cooldown' => [self::RANDOM_COOLDOWN_MIN, self::RANDOM_COOLDOWN_MAX],
            'bored_chance' => [self::TRIGGER_CHANCE_MIN, self::TRIGGER_CHANCE_MAX],
            'quest_comment_chance' => [self::QUEST_CHANCE_MIN, self::QUEST_CHANCE_MAX],
            'quest_comment_cooldown' => [self::QUEST_COOLDOWN_MIN, self::QUEST_COOLDOWN_MAX],
        ];
        foreach ([...self::RANDOM_SETTINGS, ...self::BORED_SETTINGS, ...self::QUEST_SETTINGS, ...self::BOOK_SUMMARY_SETTINGS, ...self::NARRATOR_ACTION_SETTINGS] as $key) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            $range = $ranges[$key] ?? null;
            if ($range === null ? !is_bool($value) : (!is_int($value) || $value < $range[0] || $value > $range[1])) {
                throw new InvalidArgumentException();
            }
            $optional[$key] = $value;
        }
        // A prompt text is a string within its limit, trimmed; an empty one is kept, so it clears the narrator's value.
        foreach (self::CONTEXT_SETTINGS as $key => $maxBytes) {
            if (array_key_exists($key, $input)) {
                $optional[$key] = self::text($input[$key], $maxBytes);
            }
        }
        if (array_key_exists('read_all_history', $input) && !is_bool($input['read_all_history'])) {
            throw new InvalidArgumentException();
        }
        $profile = $input['profile_id'] ?? null;
        if ($profile !== null && (!is_int($profile) || $profile < 1 || $profile > 2147483647)) {
            throw new InvalidArgumentException();
        }

        if ($profile !== null && Profile::findById($profile) === null) {
            throw new DomainException();
        }

        return [
            'name' => self::text($input['name'] ?? null, 120, true),
            'personality' => self::text($input['personality'] ?? '', 4000),
            'background' => self::text($input['background'] ?? '', 8000),
            'style' => self::text($input['style'] ?? '', 4000),
            'voice' => self::text($input['voice'] ?? '', 256),
            'profile_id' => $profile,
        ] + $optional;
    }

    private static function text(mixed $value, int $maxBytes, bool $required = false): string
    {
        if (!is_string($value) || strlen($value) > $maxBytes || str_contains($value, "\0")) {
            throw new InvalidArgumentException();
        }
        $text = trim($value);
        if ($required && $text === '') {
            throw new InvalidArgumentException();
        }

        return $text;
    }

    private static function id(mixed $value): string
    {
        if (!is_string($value) || preg_match(MessageRequest::REQUEST_ID_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException();
        }

        return $value;
    }

    private static function newId(): string
    {
        return MessageRequest::generate('narrator', new DateTimeImmutable())->requestId;
    }
}
