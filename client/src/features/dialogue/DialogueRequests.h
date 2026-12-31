// Sends the player's typed lines to the server as dialogue.request. Until a real listener policy
// exists, the NPC under the crosshair answers, or else the nearest NPC the plugin manages. While the player has chosen
// a group conversation in the chat, untargeted lines go to one of its members, and only members may follow up
// (see docs/design/group-conversations.md). The reply comes back through DialogueResults (message_available, then
// GET /api/v1/messages/{id}).

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <functional>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    struct ApiResponse;
    struct InventorySnapshot;
    struct RpcOutcome;

    // The NPC chosen to answer a line, kept from the moment the player starts speaking (push-to-talk)
    // until the words are known, so they reach that NPC in that game or nobody.
    struct DialogueTarget {
        RE::FormID  listenerId = 0;
        RE::ActorHandle listenerHandle;
        std::string listenerName;
        // The session when the target was chosen, copied unchanged until the line is sent; the line is
        // dropped once it is no longer the ready session (LoadEpoch::matches).
        LoadSession session;
        // routing.reason: "crosshair", "chosen" or "nearest". "crosshair" and "chosen" make a direct line to that NPC alone.
        const char* reason = "nearest";
        // The group joining (isGroupMember) of the listener when it was chosen from the group because nobody was
        // aimed at; 0 for a direct line, an outsider or no group. Such a line is only sent while that joining still holds.
        std::uint64_t groupJoined = 0;
        // The other group members named beside the listener in VR notices.
        std::size_t otherListeners = 0;
        // The rid of an object NPC (ObjectNpcs) chosen instead of an actor; listenerId is then its reference and
        // listenerHandle stays empty. Empty for an actor.
        std::string objectRid;
        // Absent outside VR voice. An empty captured handle means no unambiguous offer.
        std::optional<RE::ObjectRefHandle> heldAtStart;

        // Use the same initial listener and group count in the recording notice and on the wrist.
        std::string listenerLabel() const {
            return otherListeners ? listenerName + " + " + std::to_string(otherListeners) : listenerName;
        }
    };

    struct ObjectNpcPresence;

    // One NPC offered to the server for a quest comment: its rid and the character the server registered for it.
    struct QuestCommentCandidate {
        std::string rid;
        std::int64_t characterId = 0;
    };

    // How one turn the game asks for (CHIM_API.RequestTurn, ChimApiV1::requestTurn) is asked.
    struct PluginTurnOptions {
        // The turn may be asked for and played while the player or the speaker fights.
        bool inCombat = false;
        // Hears how the turn ended, once, on the game thread: 1 spoken, 0 skipped, -1 failed, and a reason
        // ([a-z][a-z0-9_]* or empty).
        std::function<void(int, const std::string&)> done;
    };

    // A full plugin turn (plugin.turn with length full): sent as the player's typed line to the speaker.
    struct PluginTurnLine {
        std::string turnId;
        std::int64_t characterId = 0;
        // The line the server named, sent exactly as dialogue.text. Shown as the player's line only with showLine.
        std::string line;
        bool showLine = false;
        // False sends no Rechat fields, so the turn opens no exchange.
        bool rechat = true;
        // Hears the server's answer to the request and the chain it was sent under, on the API worker (status 0 when it
        // was never answered).
        std::function<void(const ApiResponse&, const std::string&)> answer;
    };

    struct SpeechLine;

    class DialogueRequests {
    public:
        // Game thread. argActor ended the conversation and is already held out of listener selection: its VR listener
        // preference ends, and it leaves the group conversation with a chat line. True while other members remain, so
        // the group conversation goes on without it.
        static bool endConversationWith(RE::FormID argActor);
        // Game thread: observe the current encounter on the qualified player update. With argTrackPostCombat
        // false the owned comment is still validated and retired, but no encounter is tracked or commented on.
        static void pollCompanionComment(RE::PlayerCharacter& player, bool argTrackPostCombat = true);

        // Any thread: retire the owned automatic comment on new input or lifecycle changes.
        static void invalidateCompanionComment();

        // Game thread. Forgets game events still waiting for a quiet moment to be commented on.
        static void dropHeldEventComments(const char* argReason);

        // Any thread, read-only for CombatBark: true while an automatic companion comment owns its slot.
        static bool companionCommentPending();

        // API worker: bind a fetched result to its single qualified encounter.
        static bool bindCompanionComment(SpeechLine& line, const nlohmann::json& result, const std::string& argConversation);

        // Any thread: the server just made argRid an active NPC in load argEpoch. When the server takes greetings,
        // the NPC is queued and asked for dialogue.npc_greeting once it is within hearing and in sight of the player,
        // within 60 seconds and when nothing else has priority. The server decides whether it greets.
        static void noteNpcActivated(const std::string& argRid, std::uint64_t argEpoch);

        // Game thread, right after NarratorDialogue::pollIdle offered an idle moment to the NPCs: asks the
        // nearest eligible NPC to speak once, as dialogue.npc_bored with chain_id argOccurrenceId in argSession.
        // The speaker is chosen once here and never replaced; the line takes the automatic comment's single
        // place, so its reply, playback checks and cancellation are the companion comment's. Returns true
        // only when the request was queued; otherwise the occurrence ends here and nothing else is tried.
        static bool requestNpcBored(const LoadSession& argSession, const std::string& argOccurrenceId);

        // Game thread: asks argSpeaker to take one turn for a server plugin's event (dialogue.plugin_turn_request,
        // argEvent plugin.<id>.<name>, argDetails a small JSON object) under a turn id made here. The owner plugin
        // answers on the server: a short line, delivered as a companion comment, or a full turn, which the server then
        // pushes as plugin.turn under the same turn id (PluginTurns). The speaker must pass the idle speaker rules and a
        // short line takes the automatic comment's single place with the same priority rules as a bored line, so its
        // reply, playback checks and cancellation are the companion comment's. Returns true only when the request was
        // queued; nothing is retried or given to another NPC. With argOptions.inCombat the fight checks are skipped for
        // this turn alone. Every call ends with one result (PluginTurns::finish): the mod event CHIM_PluginTurnResult,
        // argOptions.done and, when the game ended the turn itself, POST plugins/turn-result.
        static bool requestPluginTurn(const LoadSession& argSession, RE::Actor* argSpeaker, const std::string& argEvent,
            nlohmann::json argDetails, PluginTurnOptions argOptions = {});

        // Game thread: the result of a requested turn that never reached requestPluginTurn (its speaker was gone when the
        // game task ran), reported the same way with status skipped.
        static void skipPluginTurn(const LoadSession& argSession, RE::FormID argSpeakerId, const std::string& argEvent,
            const PluginTurnOptions& argOptions, const char* argReason);

        // Game thread: asks argSpeaker for the waiting short plugin turn argTurnId (dialogue.plugin_turn, plugin.turn's
        // turn id) under the same rules and in the same place as requestPluginTurn. The speaker must still be
        // argCharacterId. argAnswer hears the server's answer to the request on the API worker (status 0 when it was
        // never answered). Returns true only when the request was queued; the caller may ask again later. A line the
        // server accepted but the game never played is reported failed to POST plugins/turn-result.
        static bool requestShortPluginTurn(const LoadSession& argSession, RE::Actor* argSpeaker, std::int64_t argCharacterId,
            const std::string& argTurnId, std::function<void(const ApiResponse&)> argAnswer);

        // Game thread: asks argSpeaker for the full plugin turn argTurn once the floor is free (the same rules as
        // requestShortPluginTurn): dialogue.request built as the player's typed line to argSpeaker, with argTurn.line as
        // its text and plugin_turn {turn_id, character_id}. Returns true only when the request was queued.
        static bool requestFullPluginTurn(const LoadSession& argSession, RE::Actor* argSpeaker, PluginTurnLine argTurn);

        // Game thread: nullptr when nothing holds the floor for an unprompted line now (no capture, comment, speech,
        // narrator reply or, unless argInCombat, fight), else the reason, as requestPluginLine logs it.
        static const char* unpromptedFloorBusy(const LoadSession& argSession, bool argInCombat = false);

        // Offer a grab to its witnesses and retire any unspoken remark when the object is released.
        static void noteGrabChange(const std::string& argRid, const std::string& argName, bool argGrabbed);

        // Game thread: the player just leveled up, learned a shout or a Word of Power, or fell in bleedout; argEvent
        // is an event the server lists in event_comment_types (a Word of Power is noted as shout_learned). The newest event is held for up to 90 seconds until
        // the player is out of combat and no speech, capture, narrator reply or other comment has priority. Then one
        // nearby NPC (followers first, then the nearest idle speaker) is asked once as dialogue.event_comment, in the
        // automatic comment's single place, so its playback checks and cancellation are the companion comment's.
        // Nothing is asked when the server does not report event_comments; the server decides whether it speaks.
        // argDetails is the small object sent as details (see the server's event_comment_types contract). Up to three
        // events are held at once, each for 90 seconds; the most important is asked for and the rest are dropped.
        // A Word of Power is noted as shout_learned, so a word wall's two statistics count once. When the server picks speakers
        // (event_comment_candidates), up to eight idle NPCs are offered and the reply may name any of them.
        static void noteEventComment(const char* argEvent, nlohmann::json argDetails = nlohmann::json::object());

        // Game thread: the player entered another location. A held location_entered from before is dropped, as is an
        // unplayed one, so a comment never names a place the player already left.
        static void noteLocationChange();

        // Game thread, for each new ambient subtitle of a managed NPC within hearing: remembers the line and, when it
        // answers another NPC's recent line (same scene, or a custom topic between two NPCs standing close, within
        // 20 seconds and with no player input between), holds an overheard_conversation for the followers who heard
        // both. Returns that other speaker, the line's listener, or nothing.
        static std::optional<RE::FormID> noteAmbientLine(RE::Actor* argSpeaker, std::uint16_t argSubtype, RE::FormID argScene);

        // Most NPCs one quest comment may offer, the same limit the server's speaker choice accepts.
        static constexpr std::size_t MAX_QUEST_COMMENT_CANDIDATES = 16;

        // Game thread, before the quest comment request argChain is posted: takes the automatic comment's single
        // place for argCandidates in argSession. Every candidate must be a distinct NPC that is an idle speaker now
        // (idleSpeaker) with that character and is not fighting; the list is kept unchanged and is the only set a
        // reply may be bound to. False, holding nothing, when the list is empty, too long or has a bad entry, or
        // when any speech, capture, fight or other comment has priority; the request must then not be sent.
        // argNarratorBlocks is required (null refuses): the request owner's test, called with argChain on the game
        // thread, that is true while a narrator reply other than this request's own exact occurrence is pending. It
        // is checked here and replaces the ordinary narrator test for this comment, before and after binding.
        static bool reserveQuestComment(const LoadSession& argSession, const std::string& argChain, std::int64_t argGamets,
            std::int64_t argGametm, const std::vector<QuestCommentCandidate>& argCandidates,
            bool (*argNarratorBlocks)(const std::string& argChain), const std::string& argConversation);

        // Any thread: the server chose the reserved candidate argRid with argCharacterId to speak for argChain. The
        // first choice is kept; the same pair again, after its line was already bound, is confirmed with true only
        // while that line is current or once it was delivered (spoken, or its output or text completed). False for a
        // pair that was not offered, a different pair, a bound line retired, skipped or interrupted before delivery,
        // a released or replaced reservation, or another load, input or server connection. False never cancels.
        static bool selectQuestComment(const LoadSession& argSession, const std::string& argChain, const std::string& argRid,
            std::int64_t argCharacterId);

        // Any thread: gives up the reservation for argChain after a narrator reply or a failed request. Only the
        // exact reservation, while no NPC has been chosen, is released; it never asks the server to cancel. True
        // only when this call removed that reservation from the slot while it was current, with the same load, input
        // and connection after removal, so a narrator reply may follow. False (stale, already chosen, lost the slot
        // or fenced) never authorizes the narrator reply; cancelling the request stays with its sender.
        static bool releaseQuestComment(const LoadSession& argSession, const std::string& argChain);

        static constexpr auto REQUEST_PATH = "/api/v1/dialogue/request";
        static constexpr auto OBSERVE_PATH = "/api/v1/dialogue/observe";
        // Farthest an NPC can be and still answer, in game units (about 15 metres).
        static constexpr float MAX_LISTENER_DISTANCE = 1024.0f;
        // Most NPCs the Scene drawer offers to talk to.
        static constexpr std::size_t MAX_TARGET_CHOICES = 10;
        // How far the player's next line carries, by the chat's Speech mode, as the previous CHIM's hearing did:
        // MAX_LISTENER_DISTANCE times 0.35 for a whisper, 0.2 for close talk and 2 for a shout, halved while
        // sneaking, never beyond [Context] ListenDistance. Who answers is chosen within it; a group keeps its own reach.
        static float hearingRange();
        // The Speech mode's reach multiplier used by hearingRange(), halved while sneaking. A direct
        // line's present actors hear it within [Context] ListenDistance times this.
        static float speechScale();
        // routing.source: names this routing rule for the server's records.
        static constexpr auto ROUTING_SOURCE = "chim_nearest_npc";
        static constexpr auto CANCEL_PATH = "/api/v1/dialogue/cancel";
        // input_mode of a book summary, and the request field that names the open book ({"rid": ...}).
        static constexpr auto BOOK_SUMMARY_INPUT_MODE = "book_summary";
        // input_mode of Continue Speaking. The request carries neither text nor an observation.
        static constexpr auto CONTINUE_INPUT_MODE = "continue";
        static constexpr auto BOOK_SUMMARY_FIELD = "book_summary";
        // What the player is told when no game session is ready, or the server is older than this client.
        static constexpr auto NOT_READY_NOTICE = "Not connected to a game session yet.";
        static constexpr auto SERVER_MISMATCH_NOTICE = "The server does not match this client version. Update the client and server together.";
        // A 409 auto_chat_unavailable: the server could not write the Auto Chat line, so nothing was said or recorded.
        static constexpr auto AUTO_CHAT_UNAVAILABLE_NOTICE = "Auto Chat could not write your line, so nothing was said. Try again, or send it as a normal line.";
        // A 409 auto_chat_unavailable with reason "off": Auto Chat is switched off in the server's Player settings.
        static constexpr auto AUTO_CHAT_OFF_NOTICE = "Auto Chat is turned off on the CHIM Player page, so nothing was said. Send it as a normal line.";
        // listener_inventory limits, the same ones the server checks: at most this many items, names of
        // at most this many UTF-8 bytes, and this many bytes of compact JSON for the whole snapshot.
        // Most entries in actors.nearby; a town keeps the request small.
        static constexpr std::size_t MAX_NEARBY_ACTORS = 32;
        static constexpr std::size_t INVENTORY_ITEM_LIMIT = 64;
        static constexpr std::size_t INVENTORY_NAME_BYTES = 160;
        static constexpr std::size_t INVENTORY_JSON_BYTES = 16384;
        // condition_snapshot limit, the same one the server checks, in bytes of compact JSON.
        static constexpr std::size_t CONDITION_JSON_BYTES = 1024;
        // nearby_equipped_items limits: at most this many present NPCs are read, each row keeps at most
        // this many items, and the whole field stays within this many bytes of compact JSON. The server
        // allows 16384 bytes of its own encoding, which escapes "/" and U+2028/U+2029 and so is at most
        // twice as long; half of that bound minus a margin holds whatever the text is.
        static constexpr std::size_t MAX_EQUIPMENT_READS = 8;
        static constexpr std::size_t MAX_EQUIPMENT_ITEMS = 8;
        static constexpr std::size_t EQUIPMENT_JSON_BYTES = 8000;
        // nearby_actor_factions limits: at most this many present NPCs are read. The whole field stays
        // within this many bytes of compact JSON, by the same margin as nearby_equipped_items, kept
        // separate so either bound can change alone. No ranks are sent.
        static constexpr std::size_t MAX_FACTION_READS = 8;
        static constexpr std::size_t FACTION_JSON_BYTES = 8000;

        // An ordinary typed line uses the Scene pick while that NPC can answer, otherwise Auto targeting.
        // argSession is the load captured when the line was typed. When nobody
        // can answer, or argSession is empty (that game is no longer the one being played, or no game
        // is ready yet), the chat shows why and nothing is sent. Returns true only when the request was
        // queued for the server (not that the server answered).
        static bool sendPlayerLine(const std::string& argText, const std::optional<LoadSession>& argSession);

        // Game thread. The chat's Continue Speaking: asks the NPC a typed line would reach now to keep talking,
        // without a new player line (dialogue/observe, input_mode "continue", no text). Sent only to a server
        // that reported continue_speaking. When it cannot be sent the chat shows why. Returns true only when the
        // request was queued for the server.
        // argSceneNote is the chain_id of the scene note Inject & Chat just posted: the request names it in
        // dialogue.scene_note so the NPC reacts to that note. It is sent only to a server that reported
        // continue_scene_note; an older server gets the plain Continue Speaking turn.
        static bool sendContinue(const std::optional<LoadSession>& argSession, const std::string& argSceneNote = {});

        // One NPC the player explicitly selected for the group conversation, still eligible now.
        struct DirectorSceneMember {
            RE::FormID    formId = 0;
            std::uint32_t nativeHandle = 0;
            std::string   rid;
            std::int64_t  characterId = 0;
            std::string   name;
        };

        // Game thread. Eligible members of the group the player selected, in selection order.
        // Empty when no group is selected or the session is no longer the one being played.
        static std::vector<DirectorSceneMember> explicitGroup(const LoadSession& argSession);

        // One actor this NPC may inspect: the same nearby set actorsAround reads, measured from the NPC.
        struct InspectCandidate {
            RE::FormID    formId = 0;
            std::uint32_t nativeHandle = 0;
            std::string   rid;
            std::string   name;
            bool          dead = false;
            float         distance = 0.0f;
        };

        // Game thread. Living listeners, nearby actors and the player around argActor, never argActor.
        // At most FollowActor::MAX_NPC_TARGETS rows, nearest first. The direct-line actor lists are not changed.
        static std::vector<InspectCandidate> sceneInspectTargets(RE::Actor& argActor);

        // Sends a typed instruction for the current eligible NPC, without entering dialogue.
        // A selected group of at least two eligible members uses the scene route when this connection
        // advertises director_scene. Otherwise this stays the one-actor Director instruction.
        // Sleep and action receipts are added only for the listener passed to that companion offer,
        // and only while both are the same live handshake generation. Both leave the queued request
        // when that generation changes. Follow, Wait, Release and Sit stay as they were.
        static bool sendDirectorLine(const std::string& argText, const std::optional<LoadSession>& argSession);

        // POST path, request type and longest text of a Director scene note.
        static constexpr auto DIRECTOR_NOTE_PATH = "/api/v1/dialogue/director-note";
        static constexpr auto DIRECTOR_NOTE_TYPE = "dialogue.director.note";
        static constexpr std::size_t MAX_DIRECTOR_NOTE_BYTES = 500;

        // Called on the game thread once the server answered a scene note, with "posted", "refused",
        // "unavailable" (the server has no scene notes), "unconfirmed" (no clear answer, so it may or
        // may not be stored), "not_sent" or "other_game", and a short reason for the player or "".
        using DirectorNoteSettled = std::function<void(const std::string& argOutcome, const std::string& argMessage)>;

        // Game thread. Queues a public scene note written by the Director for argSession. It is never an
        // order, a dialogue line or a narrator line: no listener is chosen and no reply is fenced. Returns
        // false, with argProblem for the player, when the text is empty or too long, the session is no
        // longer played or the queue is full; argOnSettled is then never called.
        // argNoteId, when given, receives the note's chain_id once it is queued, for Inject & Chat.
        static bool sendDirectorNote(const std::string& argText, const LoadSession& argSession, DirectorNoteSettled argOnSettled,
            std::string& argProblem, std::string* argNoteId = nullptr);

        // Name of the NPC who would answer now, or empty when nobody would.
        static std::string describeTarget(std::uint32_t& argActorHandle, std::string& argRid);

        // Game thread, as CHIM Chat opens. Remember the NPC under the crosshair for Auto targeting
        // while the menu is paused. This leaves the Scene pick and group membership unchanged.
        static void noteChatOpening();

        // The NPC who would answer a line now, chosen like sendPlayerLine does, with the session of the
        // ready epoch. Nothing when no game is ready or nobody can listen; argProblem then says why, for
        // the player. argGroup prefers group members without aim. argPushToTalk allows a direct address outside the group.
        // argObjects lets an object NPC under the crosshair or held (ObjectNpcs) be chosen first, for a spoken line,
        // and the nearest object NPC within hearing be chosen when no actor can answer.
        static std::optional<DialogueTarget> prepareTarget(std::string& argProblem, bool argPinListener = false, bool argGroup = false,
            bool argObjects = false, bool argPushToTalk = false);

        // Game thread. A reply addressed to an object NPC lost its object (unloaded, moved or its base changed
        // container): stops waiting replies like Cancel reply does, without a chat line.
        static void cancelObjectReply();

        // Group conversation: at most this many NPCs the player chose in the chat, and at most this many
        // nearby NPCs offered there to choose from. Each member keeps the number of its joining
        // (isGroupMember), and a list names the server connection and player cell it was made for.
        static constexpr std::size_t MAX_GROUP_CHOICES = 8;

        // Game thread. The chat's group list for argSession: {"limit", "choices": [{"rid", "name", "selected"}],
        // "connection", "cell"}, the members first, then other eligible NPCs nearby by distance, with the
        // conversation's connection epoch and player cell as decimal text. Members that left are dropped first,
        // and a group of another session, server connection or player cell is ended, with a chat line each.
        static nlohmann::json groupChoices(const LoadSession& argSession, bool argMembersOnly);

        // The NPCs the player can choose to talk to, nearest first and within hearingRange(): an array of {"rid",
        // "name", "distance" (game units), "chosen"}, at most MAX_TARGET_CHOICES actors plus the bounded object list. Game thread only.
        static nlohmann::json targetChoices(std::uint32_t argListenerHandle);

        // Makes the NPC argRid the one who answers, while they can still hear the player; "" goes back to the NPC
        // looked at, then the nearest. Lasts for this load. Returns false with argProblem when refused. Game thread only.
        static bool chooseTarget(const std::string& argRid, std::string& argProblem);

        // Game thread. Adds the NPC argRid to the group conversation of argSession (argSelected true) or
        // removes it. argConnection and argCell are those of the list the choice was made in; a choice from
        // the list of a replaced connection or another cell changes nothing. Adding rechecks that the NPC is
        // nearby, registered and active now. Returns false, with argProblem for the player, when the list is
        // out of date, the NPC cannot join or the group is full.
        static bool setGroupMember(const std::string& argRid, bool argSelected, const LoadSession& argSession, std::uint64_t argConnection,
            RE::FormID argCell, std::string& argProblem);

        // Game thread. True while argRid is still an eligible member of the current group conversation by
        // the joining argJoined captured with a chain; a member that left is dropped here, with a chat line.
        // A member removed or dropped and chosen again has a new joining, so it is false for that chain.
        // Membership is never saved.
        static bool isGroupMember(const std::string& argRid, std::uint64_t argJoined);

        // Sends argText (input_mode "voice") to argTarget, chosen earlier by prepareTarget. Returns false,
        // sending nothing, when another load began, that NPC can no longer listen, it is no longer the group
        // member of the captured joining, or a group conversation now leaves it out: the line is never
        // given to a different NPC or session. argTargetResolved skips local name re-matching when the server
        // already selected the spoken target.
        static bool sendPlayerLine(const std::string& argText, const DialogueTarget& argTarget, std::uint64_t argTakeId, bool argOpenMic,
            bool argTargetResolved = false);

        struct SpeechCandidate {
            RE::FormID formId;
            RE::ActorHandle handle;
            std::uint64_t joined;
            std::string registration;
            std::int64_t characterId;
            std::string name;
            float distance;
            // An object NPC (ObjectNpcs): formId is its reference, handle stays empty and joined is 0.
            bool object = false;
        };

        // Freeze the eligible identities in the original listener scope, on the game thread. Spoken names take
        // priority over crosshair/focus targets and nearest fallbacks; aimed actors are kept in the offered set.
        // Object NPCs within hearing are offered after the actors, up to the same cap, and never in a group conversation.
        static std::vector<SpeechCandidate> speechCandidates(const DialogueTarget& argOrigin);

        // Game thread. argActor as an idle speaker in argSession, by the group member rules: a living, loaded,
        // enabled NPC within the group range that the server registered and made active in this session. The
        // result carries no joining. Nothing for any other actor.
        static std::optional<SpeechCandidate> idleSpeaker(RE::Actor* argActor, const LoadSession& argSession);


        // Resolve the selected live identity, falling back to an aimed/chosen origin target when nobody was named,
        // or the nearest eligible fallback in the original scope. An object NPC is the fallback only when no actor is.
        static std::optional<DialogueTarget> resolveSpeechTarget(const DialogueTarget& argOrigin,
            const std::vector<SpeechCandidate>& argCandidates, const std::string& argSelected);

        // Queues a non-spoken scene observation for the frozen NPC and session. When argTarget has a
        // pinned actor (listenerHandle), nothing is sent unless that actor still owns the form.
        static bool sendScene(const DialogueTarget& argTarget, const std::string& argDescription);

        // Game thread. Asks the NPC who would answer a typed line now to summarize the book argBookRid
        // (dialogue/observe, input_mode "book_summary"). Only the book's runtime FormID is sent: the server
        // reads the text it stored when the book menu opened. When no game is ready or nobody can listen,
        // the player is told why and nothing is sent. Returns true only when the request was queued.
        static bool sendBookSummary(const std::string& argBookRid);

        // Game thread. Queues what argNpc saw while carrying out the dialogue.action argActionMessageId
        // (dialogue/observe, input_mode "action_result"), so it comments on it. Refused like a Soulgaze
        // scene when the NPC can no longer listen or argSession is no longer the one played.
        static bool sendActionResult(RE::Actor* argNpc, const std::string& argObservation, std::int64_t argActionMessageId,
            const LoadSession& argSession, std::string_view argActionChain = {}, bool argReadInventory = true,
            std::optional<nlohmann::json> argInventoryObservation = std::nullopt,
            std::optional<std::uint64_t> argInventoryDetailGeneration = std::nullopt, bool argFreshGuardOffer = false,
            bool argKeepSpeechOrder = false);

        // Game thread. Posts the applied bounty receipt and, only if that answer is recorded with integer
        // follow_up 1, queues one action_result comment for the same message, guard and chain. Add may
        // attach a fresh guard offer. Pay does not. An explicit speech stop, a replaced guard, a new
        // connection or a load skips the comment. The receipt itself is still posted once.
        static void armBountyFollowUp(const ActionReceipt& argReceipt, RE::FormID argActorId, std::uint32_t argNativeHandle,
            std::uint64_t argConnection, std::uint64_t argStopGeneration, bool argPay, const char* argReason);

        // The check_inventory detail object from one snapshot. InventoryDetail applies the name, count
        // and size limits. Gold is null when argGoldKnown is false, and then truncated is true.
        // Safe from any thread.
        static nlohmann::json checkInventoryDetail(const InventorySnapshot& argSnapshot, bool argGoldKnown);

        // The player pressed Cancel reply: stops any line being spoken and asks the server to drop every
        // pending reply to the player (POST /api/v1/dialogue/cancel). Game thread.
        static void cancelReplies();

        // Push-to-talk key down: asks the server, like cancelReplies() but without a chat line, to drop
        // every pending reply to the player (reason "push_to_talk"). Raises the DialogueResults reply
        // fence first; the server's 200, or a later accepted line or cancel, drops it. Local voices are
        // silenced by the push-to-talk hold, not here. Game thread; never waits.
        static void cancelRepliesForMicrophone();

        // The player entered combat: the sentence being spoken is finished, waiting lines are dropped and
        // the server is asked to drop pending replies (reason "combat_started"). Combat barks and
        // post-combat comments are not affected. Game thread.
        static void cancelRepliesForCombat();

        // Take the one-use request-time faction snapshot for this exact admitted direct turn.
        static RpcOutcome takeJournalSnapshot(const nlohmann::json& params);
        static bool bindJournalReply(SpeechLine& line, const nlohmann::json& result);
        static void pollJournalFollower(RE::PlayerCharacter& player);
        static RpcOutcome takeFactionSnapshot(const nlohmann::json& params);
        // Take the independent nearby item snapshot for the same admitted turn.
        static RpcOutcome takeNearbyItemSnapshot(const nlohmann::json& params);
        // A player or observed actor cell transition retires that scene's item sample.
        static void invalidateNearbyScene(RE::FormID actorId);

        // listener_voice_state or responder_voice_state: the state argSpeaker speaks in, read once with
        // ActorCondition right before it is asked to speak, with the session_id, chain_id, gamets and
        // gametm of the request it goes in. form is left out when the race is unknown. Null when the
        // state cannot be read or the session is no longer played; the server then keeps the saved voice
        // preset. Game thread only; the result is plain JSON that holds no game object.
        static nlohmann::json voiceState(RE::Actor* argSpeaker, const LoadSession& argSession, const std::string& argChainId,
            std::int64_t argGamets, std::int64_t argGametm);

        // listener_inventory: what argListener carries now, read once with ActorInventory and reduced to
        // owner_rid, items (name, count, equipped), gold and truncated within the INVENTORY_ limits.
        // A Rechat continuation sends the responder's for its inventory actions.
        // Game thread; the result is plain JSON that holds no game object.
        static nlohmann::json listenerInventory(RE::Actor* argListener);

    private:
        // The shared scene builder reads the same location and actor scan a direct line sends.
        friend class SceneObservation;

        // Game thread: the one path of a requested turn (argEvent set, argTurnId empty: a turn id is made here) and a
        // short turn the server pushed (argTurnId set). argCharacterId 0 accepts the speaker's registered character. Logs
        // and returns false when the line cannot be asked for now. argOptions applies to a requested turn only; its
        // refusal is reported as its result.
        static bool requestPluginLine(const LoadSession& argSession, RE::Actor* argSpeaker, const std::string& argEvent,
            nlohmann::json argDetails, const std::string& argTurnId, std::int64_t argCharacterId, std::function<void(const ApiResponse&)> argAnswer,
            PluginTurnOptions argOptions);

        // Queues POST /api/v1/dialogue/cancel with argReason. A 200 releases DialogueResults' reply
        // fence up to argTicket; any other answer leaves it up (logged). argOriginEpoch is the
        // non-zero ready epoch the caller read once; a newer load withdraws the queued cancel.
        static void postCancel(const char* argReason, std::uint64_t argTicket, std::uint64_t argOriginEpoch);

        // Builds and queues a typed (argVoiceTakeId 0) or spoken line from the player to object NPC argObject, chosen
        // for argReason (routing.reason). Nothing is read from an actor for it: no inventory, condition, gear or action
        // offer goes with the line. It opens Rechat like a line to an NPC (DialogueResults::beginRechat). Once queued,
        // the line is shown in the chat and ObjectNpcs watches its reply. Returns whether it was queued.
        static bool sendToObject(const ObjectNpcPresence& argObject, const std::string& argText, const char* argReason,
            const char* argInputMode, const LoadSession& argSession, std::uint64_t argVoiceTakeId = 0);

        // Builds the dialogue.request for argText from the player to argListener, queues it and, once
        // queued, shows it in the chat. argSession is the session the caller checked: its session_id and
        // playthrough_id go in the body, and its epoch withdraws the queued request after a new load.
        // A typed or spoken line also carries the conversation_id of the current player conversation,
        // kept on the game thread for the same session, server connection and player cell.
        // argFreshGuardOffer reads the guard bounty again for an add-bounty comment. argKeepSpeechOrder
        // leaves the current reading chain in place so that comment stays behind the guard line.
        // When that chain has already moved on, the comment returns before any observation is
        // invalidated or any offer is recorded. Returns whether the request was queued.
        // argPluginTurn makes the line a full plugin turn: plugin_turn is added, the player's whisper, Cheat Mode and
        // Auto Chat choices are left out, the line is shown only with showLine, Rechat follows its rechat, and the
        // server's answer goes to its answer instead of the chat.
        static bool sendTo(RE::Actor* argListener, const char* argReason, const std::string& argText, const char* argInputMode,
            const LoadSession& argSession, std::uint64_t argVoiceTakeId = 0,
            std::optional<RE::ObjectRefHandle> argHeldAtStart = std::nullopt, bool argOpenMic = false, std::int64_t argActionMessageId = 0,
            std::string_view argActionChain = {}, bool argReadInventory = true,
            std::optional<nlohmann::json> argInventoryObservation = std::nullopt,
            std::optional<std::uint64_t> argInventoryDetailGeneration = std::nullopt, bool argFreshGuardOffer = false,
            bool argKeepSpeechOrder = false, const PluginTurnLine* argPluginTurn = nullptr);

        // The server's answer to a request of argSession that was not accepted (API worker): logs it and
        // tells the player in the chat from the game thread, only while argSession is still the ready
        // session. The line is never resent.
        static void onRefused(const ApiResponse& argResponse, const std::string& argListenerName, const LoadSession& argSession);

        // The NPC under the crosshair when it can listen, else the nearest one; nullptr when nobody can.
        // argReason becomes "crosshair" or "nearest" (routing.reason). With argGroup and a group
        // conversation, argAddress allows an aimed outsider. The nearest fallback stays in the group.
        static RE::Actor* chooseListener(const char*& argReason, bool argGroup = false, bool argVoice = false, bool argAddress = false);

        // Nearest living, loaded NPC of a managed kind within MAX_LISTENER_DISTANCE, or nullptr.
        static RE::Actor* nearestListener();

        // actors.present and actors.companions: managed-kind actors around the player with their distance.
        // With argDirectPlayerLine (standard or voice input), each present row also carries in_combat,
        // read in the same pass as its rid; other turns leave it out, and a missing key means unknown.
        // actors.nearby: the other loaded actors within [Context] NearbyDistance (creatures, unmanaged
        // kinds, the dead, managed NPCs out of listening range), at most MAX_NEARBY_ACTORS, with name,
        // distance and dead/hostile/in_combat flags; far is true beyond [Context] ListenDistance, out of earshot.
        // If argPowerTargets is supplied, collect levels from the player speaker and up to 16 total
        // distinct targets in the scene, excluding the actor identified by argObserverRef.
        // If argEquipmentTargets is supplied, the first MAX_EQUIPMENT_READS present rows with a non-blank
        // name, other than argObserverRef, are read with NearbyEquippedItems in the same pass, and each
        // with a confirmed item adds {rid, items: [{name, base_rid, base_plugin}]}; a rid present twice
        // adds no row.
        // Equipped means equipped now: it says nothing about what is visible or covered.
        // If argFactionTargets is supplied, the first MAX_FACTION_READS distinct live named NPC rows in
        // that same pass, other than the player and argObserverRef, are read with ActorFactions. Each
        // with a confirmed allowlisted membership adds {rid, factions: [local form ID, ...]} and no rank.
        // A rid present twice adds no row. A duplicate rid is not read again.
        static nlohmann::json actorsAround(nlohmann::json* argPowerTargets, RE::FormID argObserverRef, bool argDirectPlayerLine,
            nlohmann::json* argEquipmentTargets = nullptr, nlohmann::json* argFactionTargets = nullptr);

        // location: the player's surroundings from WorldObservation, as ContextEvents::locationJson writes
        // them, plus position {worldspace_rid, x, y, z} outdoors; unknown keys are left out (game thread).
        static nlohmann::json location();


        // condition_snapshot: the player's health and stamina and argListener's health, stamina and
        // magicka, read once with ActorCondition, each as current and max, with the session_id, gamets
        // and gametm of the request it goes in. An actor with no known value is left out; null when
        // neither is known. Game thread; the result is plain JSON that holds no game object.
        static nlohmann::json conditionSnapshot(RE::Actor* argPlayer, RE::Actor* argListener, const LoadSession& argSession, std::int64_t argGamets,
            std::int64_t argGametm);
    };
}
