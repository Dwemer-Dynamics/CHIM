// The chat window, a PrismaUI web view (Data/PrismaUI/views/CHIM/chat.html). A key opens it;
// the player types a line and presses Enter; the line goes to the submit handler. Lines said by
// the player and NPCs are shown in its log. Its Soulgaze button closes the window and hands the NPC
// noted when it opened to SoulgazeHandoff. Everything PrismaUI-specific stays in src/ui.

#pragma once

#include <array>
#include <atomic>
#include <chrono>
#include <cstdint>
#include <functional>
#include <nlohmann/json_fwd.hpp>
#include <string>
#include <string_view>
#include <utility>

namespace chim {
    struct LoadSession;
    struct NarratorObjectSelection;
    // Chat methods run on the game's main thread. Cue methods and receipts use separate synchronized state.
    class ChatView {
    public:
        static constexpr auto VIEW_PATH = "CHIM/chat.html";
        // JavaScript functions: web -> native command, native -> web updates.
        static constexpr auto COMMAND_FUNCTION = "chimChatCommand";
        static constexpr auto ADD_LINE_FUNCTION = "chimChatAddLine";
        static constexpr auto ATTACH_THOUGHT_FUNCTION = "chimChatAttachThought";
        static constexpr auto SET_TARGET_FUNCTION = "chimChatSetTarget";
        static constexpr auto SET_STATUS_FUNCTION = "chimChatSetStatus";
        static constexpr auto SEND_RESULT_FUNCTION = "chimChatSendResult";
        static constexpr auto CLEAR_CONTEXT_FUNCTION = "chimChatClearContext";
        static constexpr auto SET_CONTEXT_VISIBLE_FUNCTION = "chimChatSetContextVisible";
        static constexpr auto SET_GROUP_FUNCTION = "chimChatSetGroup";
        static constexpr auto SCENE_NOTE_RESULT_FUNCTION = "chimChatSceneNoteResult";
        // The standing scene note of the playthrough: {"page", "opening", "status", "text", "director"}.
        static constexpr auto SET_STANDING_NOTE_FUNCTION = "chimChatSetStandingNote";
        static constexpr auto SET_LINE_DELIVERY_FUNCTION = "chimChatSetLineDelivery";
        static constexpr auto SET_MODEL_FUNCTION = "chimChatSetModel";
        static constexpr auto DELETE_RESULT_FUNCTION = "chimChatDeleteResult";
        static constexpr auto SET_VISUAL_CONTEXT_FUNCTION = "chimChatSetVisualContext";
        static constexpr auto SET_VANILLA_DIALOGUE_FUNCTION = "chimChatSetVanillaDialogue";
        static constexpr auto SET_SPECTATOR_FUNCTION = "chimChatSetSpectator";
        // The server setting behind the Spectator switch: NPCs act as if the player were not there.
        static constexpr auto SPECTATOR_KEY = "player.spectator";
        // The server setting behind the LLM Model control, the one the Info HUD shows as LLM mode.
        static constexpr auto MODEL_KEY = "llm.conversation_mode";
        // The server's chat modes come with the setting (its "modes" list); rotate is always offered beside them.
        static constexpr std::string_view ROTATE_MODE = "rotate";
        static constexpr std::size_t MAX_MODEL_MODES = 8;
        static constexpr std::size_t MAX_MODE_KEY_LENGTH = 32;
        static constexpr std::size_t MAX_MODE_NAME_BYTES = 80;
        // Longest rid a group command may carry; a longer one is malformed and ignored.
        static constexpr std::size_t MAX_RID_LENGTH = 16;
        static constexpr std::size_t MAX_LINE_LENGTH = 1000;
        // Longest private thought subtext shown beneath an NPC line.
        static constexpr std::size_t MAX_THOUGHT_LENGTH = 600;
        // Longest page id a send or query may carry; a longer one is malformed and ignored.
        static constexpr std::size_t MAX_PAGE_ID_LENGTH = 64;
        // Each narrator prompt text a staged web edit may carry, with its largest size in UTF-8 bytes. The same
        // limits are checked by the server, NarratorDialogue and chat.js; a longer text hides the edit, never shortened.
        static constexpr std::array<std::pair<const char*, std::size_t>, 7> PROMPT_TEXT_LIMITS{{{"prompt_head", 2000},
            {"goals", 1000}, {"oghma_knowledge_tags", 500}, {"welcome_prompt", 600}, {"random_prompt", 600},
            {"bored_prompt", 600}, {"quest_comment_prompt", 600}}};
        // Longest NPC name the Soulgaze button shows.
        static constexpr std::size_t MAX_LABEL_LENGTH = 128;
        // chat.js sets window.chimChatVersion; the plugin only opens a page with this version. The
        // check script gets the page load's generation appended when it is run. Version 19 adds the book
        // reading cadence to the web edit review. Version 21 joins the Director scene note and the random and
        // bored narration trigger review, each of which shipped alone as version 20, so a version 20 page that
        // lacks either is never opened to approve an edit. Version 22 adds the quest comment settings to the same
        // review, so a version 21 page that would hide them is never opened either. Version 23 adds the
        // books-only narrator switch to the same review, so a version 22 page that would hide it is never opened.
        // Version 24 adds the seven narrator prompt texts to the same review, so a version 23 page that would hide
        // them is never opened either. Version 25 adds the read-all-history switch to the same review, so a
        // version 24 page that would hide it is never opened. Version 26 adds the Director opening, Wait
        // Here, Halt AI Actions and the Rechat Mode control. Version 27 is the review layout: Halt asks for a
        // second press and an empty target name means nobody would answer; the commands are unchanged.
        // Version 29 brings back the original chatbox's dropdowns: Speech mode (whisper, normal, shout) and Mood
        // of the player's next line, LLM Model and Rechat Mode, plus the window position and the % and !!
        // one-line speech shortcuts. Version 30 was taken by five separate additions, each alone on its own
        // branch: Delete Events with the delete button of each Recent Context line (chimChatDeleteResult); the
        // Profile menu and Add BGL button (ChatProfilePanel); the Mode dropdown and Continue Speaking; the
        // Soulgaze menu with its stored-description dot and the per-save Vanilla Dialogue switch; and Close
        // speech, a typed Custom mood and the Group and Random Rechat modes. Version 31 joins all five in the
        // streamlined layout: the composer with Scene and Advanced drawers. A version 30 page lacks four of the
        // five, so it is never opened. Version 32 was taken by four separate Mode additions, each alone on its own
        // branch: Cheat Mode ("playerCompliance" in the target, "compliance": "obey" on a send and the cheat console),
        // Auto Chat ("autoChat" in the target and on a send), Hypnosis and Smart Wait. Version 34 joins all four; a
        // version 32 page lacks three of them, so it is never opened. Version 35 adds two fields to the target's
        // "narrator" data, "automaticProblem" (a line for the Private narrator panel while the player update hook,
        // which every automatic narrator feature needs, is missing) and "retire" (the server takes retire), plus
        // {"action": "narratorRetire", "narrator", "checkpoint"} from the panel's confirmed Retire button; Approve
        // of a web edit keeps the chat open until its outcome. A version 34 page would show neither.
        // Version 36 adds the in-game assistant: the target's "assistant" {"offered", "active", "name"}, the Assistant
        // mode tile, the "Talk to <name>" toggle, the ? shortcut, {"action": "assistantTarget", "target": "assistant" |
        // "npc"}, a send with "target": "assistant", and chat log lines of kind "assistant". A version 35 page offers none.
        // Version 38 adds the Who answers NPCs/Narrator tabs ({"action": "narratorPick"}); version 39 the standing
        // scene note ({"action": "standingNoteSave" | "standingNoteClear"}); version 41 moves Make this an NPC to the
        // CHIM menu and the scene note to the Description tab. An older page lacks them. Version 46 talks to an
        // unselected narrator in private on narratorPick: the narrator data's "object" may then name an ordinary
        // narrator, and the Talking badge follows it; an older page would mark the selected one as talking. Version 47
        // adds the narrator chorus: the narrator data's "chorus" (member ids, lead voice first; empty unless the server
        // reports narrator_group), "chorusHistory" and "group" (the whole chorus is addressed), the "Everyone in the
        // chorus" item sending narratorPick with "narrator": "group", and lines sent with "target": "group".
        // Version 48 adds a separate preview request and binds a clicked reply to its intended NPC.
        // Version 49 identifies each line by its saved event or originating turn.
        // Version 50 displays private NPC thoughts as subtext beneath NPC lines (chimChatAttachThought and thought on chimChatAddLine).
        static constexpr auto PAGE_VERSION = "50";
        static constexpr auto PAGE_CHECK_SCRIPT = "String(window.chimChatVersion) + '/' + window.chimChatPageId";

        // Receives the text the player sent and the ready epoch captured when PrismaUI delivered it,
        // before any game-thread queue; the handler resolves its load from that original epoch, never
        // from whichever is ready later. Returns true only when the line was queued for the server
        // (not that the server answered); false when nothing was sent and the player was told why.
        using SubmitHandler = std::function<bool(const std::string&, std::uint64_t, bool)>;
        // Returns who will answer, shown when the window opens ("Lydia", or a reason nobody can).
        using TargetHandler = std::function<std::string(std::uint32_t&, std::string&)>;
        // Called when the player presses Cancel reply.
        using CancelHandler = std::function<void()>;
        // Called each time the window opened, such as to check the server connection.
        using OpenHandler = std::function<void()>;

        // Creates the hidden view and listens to argToggleKey (DirectInput code; 0 disables the key) and
        // to [Chat] ContextKey. Called once at kDataLoaded. Without PrismaUI the key only shows a notification.
        static void init(SubmitHandler argOnSubmit, TargetHandler argDescribeTarget, CancelHandler argOnCancel, OpenHandler argOnOpen);

        // Game thread only. NPC speech may continue while typing, until a send cancels it.
        static bool holdsChatPause();

        // Input callbacks can check keyboard ownership without touching the page or game menus.
        static bool isVisible() { return isOpen.load(); }

        // Game thread, for [Dev] TestInputFolder only: sends argText as a plain typed line, as Send would now, to whoever
        // the chat addresses (the NPCs, the narrator or the assistant), without the page. False with argReason when
        // nothing was sent.
        static bool sendTestLine(const std::string& argText, std::string& argReason);

        // Opens the chat in place of the CHIM menu, which gives up its focus first. Returns false, and
        // does nothing, unless the menu owned the keyboard.
        static bool openFromMenu();

        // VR gestures use the same toggle, target selection and confirmed order commands as chat.
        static void toggle();
        static void toggleContextFromKey();
        static void vrCommand(std::uint64_t argEpoch, bool argNarrator);

        // Game thread: what Cancel reply does, for the game of argEpoch: ends a private narrator turn and
        // runs the cancel handler given to init(). Refused, with nothing done, for any other game.
        static void cancelPlayerWork(std::uint64_t argEpoch);

        // True while the chat is still closed from the opening argOpening of the page load argGeneration:
        // no later opening, not even one closed again since, and no page load since (game thread). A
        // Soulgaze handoff from the chat goes on only while this holds.
        static bool isClosedSince(std::uint64_t argOpening, std::uint64_t argGeneration) {
            return !isOpen && argOpening == openingSequence && isCurrentPage(argGeneration);
        }

        // Whether the passive Recent Context viewer is shown. Starts from [Chat] ShowRecentContext; the
        // CHIM menu switch and [Chat] ContextKey change it in memory only, never saved.
        static bool isContextVisible() { return contextVisible; }
        // Shows or hides the passive viewer only; the focused chat always includes its Recent Context.
        static void setContextVisible(bool argVisible);
        // Empties the public Recent Context when a game ends (a load or a new game), after the new local
        // epoch started. Lines stamped with an earlier epoch are dropped by the page from then on. Also forgets a
        // web edit approval still waiting for its outcome, and an outcome not yet shown.
        static void clearContext();

        // Game-thread borrow for immediate validation only; null outside this opening's paused focus.
        static const NarratorObjectSelection* objectSelection();

        // Appends a line to the window's log. argKind is "player", "npc", "system" or "assistant" (an answer of the
        // in-game assistant, shown only, never part of the public history).
        // History is displayed without announcing it as new dialogue.
        static void addLine(const std::string& argSpeaker, const std::string& argText, const char* argKind, bool argHistory = false,
            const std::string& argLineKey = {}, const std::string& argThought = {});
        // Game thread: attaches a private NPC thought subtext to an already-rendered NPC line matching argLineKey.
        static void attachThought(const std::string& argLineKey, const std::string& argThought);
        // Game thread, once a load is ready: reads the save's latest public lines from the server and shows them in
        // the Recent Context, oldest first, so the conversation picks up where it was saved.
        static void showRecentLines(const LoadSession& argSession);

        // Shows argText as the status line under the conversation; an empty text hides it.
        static void setStatus(const std::string& argText);
        // Shows the speech mode and mood the next ordinary line will carry (PlayerLineDelivery), such as after
        // a whispered or shouted line returned the speech mode to normal. Kept while the window is hidden.
        static void showLineDelivery();
        // Any thread: refresh only the current opening's addressed history, never its draft or target.
        static void refreshObjectHistory(std::uint64_t argEpoch, std::string argCheckpoint, std::string argObject);

        // Menu events supply names only. A turn keeps its original admission generation through playback.
        static void onNarratorMenu(std::string_view argName, bool argOpening);
        static std::uint64_t narratorAdmission();
        static bool narratorAdmissionCurrent(std::uint64_t argGeneration);
        static std::uint64_t narratorVoiceAdmission();
        // Any thread: why narratorVoiceAdmission() is 0 now ("menus:<names>", "chat_focused", "page_unavailable",
        // "menus_unknown" or "foreground"), or empty while it is admitted. Read only for diagnostic logs.
        static std::string narratorVoiceBlocker();
        static bool narratorVoiceAdmissionCurrent(std::uint64_t argGeneration);
        // Any thread: the admission generation as it is now, even while a menu blocks narration, or 0 while the
        // game window is not owned. Work frozen behind a menu compares it later: any menu that opened, focus
        // loss or load since then has changed it.
        static std::uint64_t narratorAdmissionWitness();
        static bool withNarratorAdmission(std::uint64_t argGeneration, bool argVoice, const std::function<bool()>& argWork);

        // Speaker worker only. A cue receipt attests to the page's render step, not audio output.
        enum class CueState { Unavailable, Offered, Ready, Pending, Rendered };
        static std::uint64_t offerNarratorCue(std::uint64_t argEpoch, std::uint64_t argAdmission, std::chrono::steady_clock::time_point argDeadline);
        static bool showNarratorCue(std::uint64_t argCue, const std::string& argText);
        static CueState narratorCueState(std::uint64_t argCue);
        static void admitNarratorOutput(std::uint64_t argCue, const std::function<void()>& argStart);
        static void clearNarratorCue(std::uint64_t argCue);

    private:
        static void open();
        // Builds and sends the state of a new opening (target, modes, menus) to the shown page, without
        // focusing it. open() runs it before taking focus; a target switch runs it to stay open on the new target.
        static void prepareOpening();
        static void close();
        // Game thread. Shows the closed page only while its Recent Context viewer or a narrator cue is up; on
        // Magelight a shown page keeps the MagelightOverlay menu open, which blocks loot windows and the Journal key.
        // argDroppedCue is a cue the page reports it no longer shows.
        static void showIdlePage(std::uint64_t argDroppedCue = 0);

        // Who the chat talks to. The narrator and the assistant each keep their own lane; at most one of them is
        // addressed, and neither while the NPCs are.
        enum class TalkTarget { NPC, NARRATOR, ASSISTANT };
        // Addresses argTarget in argSession: the NPCs, the private narrator (argObject naming an unselected narrator
        // or empty; argGroup the whole chorus) or the assistant. A push-to-talk take ends first, and the narrator or
        // assistant lane being left is cancelled.
        static void switchTarget(const LoadSession& argSession, TalkTarget argTarget, const std::string& argObject, bool argGroup = false);
        // Wait Here and Halt AI Actions from the page (game thread), for the game of argOriginEpoch.
        static void onOrderCommand(const std::string& argAction, std::uint64_t argToken, std::uint64_t argOriginEpoch);
        // Continue Speaking from the page (game thread), for the game of argOriginEpoch: the NPC a typed line would
        // reach keeps talking without a new player line. The chat stays open, as after Send, and says why when not sent.
        // argPage and argNote name the scene note Inject & Chat just posted, or are empty for plain Continue Speaking.
        static void onContinue(std::uint64_t argToken, std::uint64_t argOriginEpoch, const std::string& argPage = {},
            std::uint64_t argNote = 0);
        // Smart Wait from the page (game thread): keeps the scene for the next wait, closes the chat and opens the
        // Wait menu. Answered like a sent line; a refusal keeps the chat open, the text and says why.
        static void onSmartWait(const std::string& argPage, std::uint64_t argRequest, const std::string& argText, std::uint64_t argToken,
            std::uint64_t argOriginEpoch);
        // Perform from the page (game thread): asks the server for a song about argText and closes the chat. Answered
        // like a sent line; a refusal keeps the chat open, the text and says why.
        static void onPerform(const std::string& argPage, std::uint64_t argRequest, const std::string& argText, std::uint64_t argToken,
            std::uint64_t argOriginEpoch);
        // The Speech and Mood controls (game thread): uses each value that is valid and tells the page what is in use.
        static void onLineDeliveryCommand(const std::string& argSpeech, const std::string& argMood, const std::string& argCustomMood);
        // The LLM Model control (game thread). readModelMode asks the server for the mode in use for this
        // opening; onModelCommand changes it only while the value read is still stored; showModelMode tells
        // the page what is in use ("" when unknown) and argProblem when a change did not happen.
        static void readModelMode();
        static void onModelCommand(const std::string& argMode);
        static void showModelMode(const std::string& argProblem);
        static bool modelModeOffered(const std::string& argMode);
        // Delete Events ("deleteEvents") and a Recent Context line's delete ("deleteLine"): both need the game
        // the opening was made in, and the result is shown in the Recent Context and sent to the page.
        static void onDeleteCommand(const std::string& argAction, const nlohmann::json& argCommand, std::uint64_t argToken, std::uint64_t argOriginEpoch);
        // The Soulgaze dot (game thread). readVisualContext asks the server whether the player's location has
        // a stored visual description for this opening; showVisualContext tells the page "stored", "missing"
        // or "unknown" with the place's name.
        static void readVisualContext();
        // Preview two possible lines for the current NPC without submitting either.
        static void requestSuggestions(const LoadSession& argSession, const std::string& argRid, const std::string& argRequest,
            const std::string& argRole, const std::string& argPrevious);
        // The standing scene note (game thread): argType "scene.note.read", "scene.note.save" (with argText) or
        // "scene.note.clear" goes to the server for the opening's game, and the answer is shown to this opening.
        static void sendStandingNote(const char* argType, const std::string& argText = {});
        static void showVisualContext(const char* argState, const std::string& argLocation);
        // The Vanilla Dialogue switch (game thread): uses argEnabled when it is a boolean and a game is
        // being played, then tells the page the value in use (null without a game).
        static void onVanillaDialogue(const nlohmann::json& argEnabled);
        // The Spectator switch (game thread), a server setting like the LLM Model. readSpectator asks the server
        // for it each opening; onSpectatorCommand changes it only while the value read is still stored; showSpectator
        // tells the page the value in use (null when unknown) and argProblem when a change did not happen.
        static void readSpectator();
        static void onSpectatorCommand(const nlohmann::json& argEnabled);
        static void showSpectator(const std::string& argProblem);

        // The page was loaded or reloaded (game thread): forgets the previous page, closes the window if
        // it was open and checks the new page's version. argGeneration is the page load PrismaUI reported;
        // a load already replaced by a newer one is ignored, and so is a check answered for an older page.
        static void onDomReady(std::uint64_t argGeneration);

        // True when argGeneration is the newest page load PrismaUI reported and the game thread took it in.
        static bool isCurrentPage(std::uint64_t argGeneration);

        // A command from the page (game thread): {"action":"send","text","token","page","request","opening"},
        // {"action":"query","page","request","opening"}, {"action":"cancel","token","opening"},
        // {"action":"close","opening"}, {"action":"menu","opening"} (the title: close, then the CHIM menu),
        // {"action":"group","rid","selected","token","opening","connection","cell"} (add or remove a group
        // conversation member; connection and cell are those of the list it was chosen in) or
        // {"action":"soulgaze","token","opening"} (Describe Scene), {"action":"continue","token","opening"[,"page","note"]} (Continue
        // Speaking, see onContinue), {"action":"sceneNote"|"sceneNoteQuery",...}
        // {"action":"soulgaze","kind","token","opening"} (Describe Scene, or with kind "capture" or "portrait" the
        // Capture Visual Description and Update Targeted NPC Portrait actions), {"action":"vanillaDialogue",
        // "enabled","opening"} (the per-save Vanilla Dialogue switch), {"action":"spectator","enabled","opening"}
        // (the Spectator switch), {"action":"sceneNote"|"sceneNoteQuery",...}
        // (a public Director scene note, see onSceneNote). A command of an earlier opening or page is ignored.
        // argOriginEpoch is LoadEpoch::ready() and argGeneration the newest page load when PrismaUI delivered it. Any
        // command counts only if no page load was reported since or is still waiting to be taken in; a
        // send or cancel also needs that epoch and the page's token to be the game still being played.
        static void onCommand(const std::string& argJson, std::uint64_t argOriginEpoch, std::uint64_t argGeneration);

        // Handles a Soulgaze action of a current opening: argKind "" or "describe" (Describe Scene), "capture"
        // (Capture Visual Description) or "portrait" (Update Targeted NPC Portrait). When this opening offered
        // it, the token and argOriginEpoch are the game still played and the chat holds the keyboard, closes
        // the chat and hands the NPC noted at opening (none needed for a capture) to SoulgazeHandoff. Otherwise the chat stays open and its status line says why.
        static void onSoulgaze(const std::string& argKind, std::uint64_t argToken, std::uint64_t argOriginEpoch);

        // Handles a send whose opening is current: refuses a repeated or older request, otherwise
        // decides it once, remembers the outcome and reports it to the page.
        static void onSend(const std::string& argPage, std::uint64_t argRequest, const std::string& argText, const std::string& argTarget, std::uint64_t argToken,
            std::uint64_t argOriginEpoch, bool argDirector, const std::string& argSpeech, bool argCompliance, bool argAutoChat, const std::string& argSuggestedRid);

        // Handles a query for a send the page is still waiting on. Repeats the remembered outcome; a
        // request never seen is marked not received, so it can never be sent later. Never sends a line.
        static void onQuery(const std::string& argPage, std::uint64_t argRequest);

        // Handles a Director scene note of the current opening, {"action":"sceneNote","text","token","page",
        // "request","opening"}: refuses a repeated or older request, otherwise queues the note once and
        // reports "posting", or why it was not sent. The final outcome follows from settleSceneNote.
        static void onSceneNote(const std::string& argPage, std::uint64_t argRequest, const std::string& argText, std::uint64_t argToken,
            std::uint64_t argOriginEpoch);

        // {"action":"sceneNoteQuery","page","request","opening"}: repeats the remembered scene note outcome;
        // a request never seen is marked not received, so it can never be posted later. Never posts.
        static void onSceneNoteQuery(const std::string& argPage, std::uint64_t argRequest);

        // Game thread: the server's answer to the scene note argRequest of argPage. Remembers it and tells
        // the open page, or, while the chat is closed, says it in the Recent Context instead.
        static void settleSceneNote(const std::string& argPage, std::uint64_t argRequest, const std::string& argOutcome, const std::string& argMessage);

        // Tells the page the remembered outcome of its scene note request, with the current opening.
        static void reportSceneNote(const std::string& argPage, std::uint64_t argRequest);

        // Tells the page the outcome of its request: "accepted" (queued for the server), "not_ready",
        // "not_sent", "other_game" or "not_received". A refused line may include a reason.
        static void reportOutcome(const std::string& argPage, std::uint64_t argRequest, const std::string& argOutcome,
            const std::string& argRefusal = {});

        // Sends the group conversation list of the ready game argEpoch, and who would answer now, to this
        // opening of the page (game thread). Nothing is sent once argEpoch is no longer the ready game.
        static void publishGroup(std::uint64_t argEpoch, bool argTargetsOnly = false);

        // Calls a page function with a JSON argument, once the page is ready.
        static void callPage(const char* argFunction, const std::string& argJson);

        static inline void*               prisma = nullptr;
        static inline std::uint64_t       view = 0;
        // Newest page load PrismaUI reported, counted on PrismaUI's thread the moment it reports it, so
        // a check or command of the replaced page is refused before the game thread takes the load in.
        static inline std::atomic<std::uint64_t> latestDomGeneration = 0;
        static inline std::atomic_bool    isOpen{false};
        // Page state, game thread only. domGeneration is the page load taken in last; pageChecked is
        // only set for it, and only counts while it is still the newest one reported.
        static inline bool                domReady = false;
        static inline bool                pageCompatible = false;
        static inline bool                pageChecked = false;
        static inline std::uint64_t       domGeneration = 0;
        static inline std::string         domPageId;
        // LLM Model state, game thread only: the mode the server last reported, whether it is a stored global
        // value (not the default), whether it is known at all, and whether a change is waiting for its answer.
        static inline std::string         modelMode;
        static inline bool                modelStored = false;
        static inline bool                modelKnown = false;
        static inline bool                modelWriting = false;
        // Spectator state, game thread only, kept like the LLM Model's.
        static inline bool                spectatorOn = false;
        static inline bool                spectatorStored = false;
        static inline bool                spectatorKnown = false;
        static inline bool                spectatorWriting = false;
        static inline bool                contextVisible = true;
        // Changes on each opening and page load; the page echoes it, so a command or outcome of an
        // earlier opening cannot send, close or clear anything in a newer one.
        static inline std::uint64_t       openingSequence = 0;
        // Outcome of the newest request of the newest page (one at a time: the page waits for it).
        // Requests of a page only increase, so a repeated or older one is never sent again.
        static inline std::string         receiptPage;
        static inline std::uint64_t       receiptRequest = 0;
        static inline std::string         receiptOutcome;
        // The same for Director scene notes, kept apart so a note never settles or repeats a line. The
        // outcome stays "posting" until the server answers. Game thread only.
        static inline std::string         noteReceiptPage;
        static inline std::uint64_t       noteReceiptRequest = 0;
        static inline std::string         noteReceiptOutcome;
        static inline std::string         noteReceiptMessage;
        // chain_id of the remembered note once it was queued, so Inject & Chat's Continue Speaking can name it.
        static inline std::string         noteReceiptId;
        static inline SubmitHandler       onSubmit;
        static inline TargetHandler       describeTarget;
        static inline CancelHandler       onCancel;
        static inline OpenHandler         onOpen;
    };
}
