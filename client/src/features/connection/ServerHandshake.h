// Learns which CHIM server build the plugin is connected to and whether both speak a compatible
// protocol. Each time the WebSocket connects, and once when the API answers again after a failed
// request, the server's health route is asked; its "server" fields (version, protocol,
// min_client_protocol) are checked and the outcome is logged. Nothing is refused because of a
// mismatch. CHIM_Functions.getChimServerVersion() reads the version kept here. The rules are
// described in docs/design/server-version-handshake.md.

#pragma once

#include "net/ApiClient.h"

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    // Shared handshake state for the current socket connection. Safe from any thread.
    class ServerHandshake {
    public:
        // Protocol this plugin speaks with the server, and the oldest server protocol it supports.
        static constexpr int CLIENT_PROTOCOL = 1;
        static constexpr int MIN_SERVER_PROTOCOL = 1;
        // Larger protocol numbers are not believed; they point at a broken answer.
        static constexpr int MAX_PROTOCOL = 1000000;
        // Same bound as the server's build version: 1 to 64 letters, digits and . _ + -.
        static constexpr std::size_t MAX_VERSION_LENGTH = 64;
        // Returned while no valid server fields are known for the current connection.
        static constexpr auto UNKNOWN_VERSION = "unknown";

        // What the last health answer of the current connection said.
        enum class State {
            // Connected, and the health answer has not arrived yet.
            Pending,
            Compatible,
            // Valid server fields whose protocol numbers do not fit this plugin.
            Mismatch,
            // The server answered {"status":"ok"} without build fields: an older server.
            Legacy,
            // An HTTP answer that is neither a valid health answer nor a legacy one.
            Malformed,
            // No connection, an API request failed since the last answer, or the health request got
            // no HTTP answer at all.
            Offline,
        };

        // One classified health answer. version and the protocol numbers are set only for Compatible
        // and Mismatch. actorPowerObservation, nearbyEquippedItems, nearbyActorFactions and combatBark
        // are true only for Compatible with server.capabilities.actor_power_observation,
        // nearby_equipped_items, nearby_actor_factions or combat_bark respectively exactly JSON true.
        // dialogueTargetEquipment follows the same rule for
        // server.capabilities.dialogue_target_equipment, independently of the others.
        // inlineNarrationParts is server.capabilities.inline_narration_parts and
        // inlineNarrationPartReceipts is server.capabilities.inline_narration_part_receipts.
        // Each is JSON true on its own; one does not turn the other on.
        // inspectSurroundings is server.capabilities.inspect_surroundings, JSON true on its own.
        // checkInventory is server.capabilities.check_inventory, JSON true on its own.
        // checkInventoryDetail is server.capabilities.check_inventory_detail, JSON true on its own.
        // It does not turn check_inventory on, and check_inventory does not turn it on.
        // endConversation is server.capabilities.end_conversation, JSON true on its own.
        // sheatheWeapon is server.capabilities.sheathe_weapon, JSON true on its own.
        // openInventory is server.capabilities.open_inventory, JSON true on its own.
        // acceptGift is server.capabilities.accept_gift, JSON true on its own.
        // comeCloser is server.capabilities.come_closer, JSON true on its own.
        // travelTo, moveTo and setPace are server.capabilities.travel_to, move_to and set_pace, each JSON true on its own.
        // equipGear is server.capabilities.equip_gear, JSON true on its own.
        // consume is server.capabilities.consume, JSON true on its own.
        // toast is server.capabilities.toast, JSON true on its own.
        // forgiveCrime is server.capabilities.forgive_crime, JSON true on its own.
        // addBounty is server.capabilities.add_bounty, JSON true on its own.
        // payBounty is server.capabilities.pay_bounty, JSON true on its own.
        // giveGoldTo is server.capabilities.give_gold_to, JSON true on its own.
        // giveItemTo is server.capabilities.give_item_to, JSON true on its own.
        // npcTasks is server.capabilities.npc_tasks, JSON true on its own.
        // followActor is server.capabilities.follow_actor, JSON true on its own.
        // combatActions is server.capabilities.combat_actions, JSON true on its own (attack, brawl, surrender).
        // vampireFeed is server.capabilities.vampire_feed, JSON true on its own.
        // combatDecideFirst is server.capabilities.combat_decide_first, JSON true on its own (combat actions decided before the reply).
        // castSpell is server.capabilities.cast_spell, JSON true on its own. It does not turn on listener_spells.
        // takeGoldFromPlayer and rentRoom are separate JSON boolean capabilities.
        // hireCarriage is server.capabilities.hire_carriage, JSON true on its own.
        // arrestPlayer is server.capabilities.arrest_player, JSON true on its own.
        // training is server.capabilities.training, JSON true on its own.
        // useSoulGaze is server.capabilities.use_soulgaze, JSON true on its own.
        // timeSkipNearby is server.capabilities.time_skip_nearby, JSON true on its own.
        // narratorSyncAuthored is server.capabilities.narrator_sync_authored, JSON true on its own.
        struct Result {
            State       state = State::Offline;
            std::string version = UNKNOWN_VERSION;
            std::string productVersion;  // Optional release number, separate from the build stamp.
            int         protocol = 0;
            int         minClientProtocol = 0;
            bool        actorPowerObservation = false;
            bool        nearbyEquippedItems = false;
            // server.capabilities.npc_perception, JSON true on its own: the server stores an NPC's point-of-view scan.
            bool        npcPerception = false;
            // server.capabilities.scene_observation, JSON true on its own: the server reads scene_observation and the
            // state marks on actor rows.
            bool        sceneObservation = false;
            // server.capabilities.nearby_actor_factions, JSON true on its own.
            bool        nearbyActorFactions = false;
            bool        combatBark = false;
            bool        dialogueTargetEquipment = false;
            bool        directorSceneNotes = false;
            // server.capabilities.continue_speaking: dialogue/observe accepts input_mode "continue".
            bool        continueSpeaking = false;
            // server.capabilities.continue_scene_note: a Continue Speaking turn may name dialogue.scene_note.
            bool        continueSceneNote = false;
            // server.capabilities.chat_delivery_extras: dialogue.request accepts speech_mode "close",
            // player_mood_custom and a game-sent rechat_mode of "group" or "random".
            bool        chatDeliveryExtras = false;
            // server.capabilities.player_compliance: dialogue.request accepts dialogue.compliance "obey".
            bool        playerCompliance = false;
            // server.capabilities.take_held_item: a direct line may carry take_held_item and held_item.
            bool        takeHeldItem = false;
            // server.capabilities.narrator_actions: a narrator reply generate may carry narrator_actions and get one
            // narrator.action.
            bool        narratorActions = false;
            // server.capabilities.narrator_npc_actions: that list may also name narrator_teleport_npc and
            // narrator_spawn_npc.
            bool        narratorNpcActions = false;
            // server.capabilities.pick_up_item: a direct line may carry pick_up_item and pick_up_item_targets.
            bool        pickUpItem = false;
            // server.capabilities.go_through: a direct line may carry go_through and go_through_targets.
            bool        goThrough = false;
            // server.capabilities.auto_chat: dialogue.request accepts dialogue.auto_chat and answers the player
            // line the server writes from the typed instruction.
            bool        autoChat = false;
            bool        autoChatSuggestions = false;
            // server.capabilities.npc_hypnosis: POST npc/hypnosis rewrites the addressed NPC's personality and goals.
            bool        npcHypnosis = false;
            // server.capabilities.event_comments: dialogue.request accepts dialogue.event_comment for one nearby NPC's
            // comment on a player level-up, learned shout or Word of Power, or bleedout.
            bool        eventComments = false;
            // server.capabilities.event_comment_candidates: dialogue.event_comment takes up to 8 candidates and details,
            // and the server picks the speaker. event_comment_types lists the events it comments on.
            bool        eventCommentCandidates = false;
            std::vector<std::string> eventCommentTypes;
            // server.capabilities.npc_auto_greeting: dialogue.request accepts dialogue.npc_greeting, one line from an
            // opted-in NPC when the player comes back after two game days.
            bool        npcAutoGreeting = false;
            // server.capabilities.plugin_turn_requests: dialogue.request accepts dialogue.plugin_turn_request, a turn the
            // game asks a named NPC to take for a server plugin (CHIM_API.RequestTurn).
            bool        pluginTurnRequests = false;
            // server.capabilities.open_mic: GET speech/open-mic answers the open mic settings.
            bool        openMic = false;
            // server.capabilities.smart_wait: context/event accepts smart_wait {"text"} on a finished time.skip wait.
            bool        smartWait = false;
            // server.capabilities.player_song: music/perform answers the chat's Perform mode.
            bool        playerSong = false;
            bool        directorScene = false;
            bool        multichat = false;
            bool        directorSceneSleep = false;
            bool        inlineNarrationParts = false;
            bool        inlineNarrationPartReceipts = false;
            bool        actionReceipts = false;
            bool        inspectSurroundings = false;
            bool        checkInventory = false;
            bool        checkInventoryDetail = false;
            bool        endConversation = false;
            bool        sheatheWeapon = false;
            bool        openInventory = false;
            bool        acceptGift = false;
            bool        comeCloser = false;
            bool        travelTo = false;
            bool        moveTo = false;
            bool        setPace = false;
            bool        equipGear = false;
            bool        removeGear = false;
            bool        consume = false;
            bool        toast = false;
            bool        forgiveCrime = false;
            bool        addBounty = false;
            bool        payBounty = false;
            bool        arrestPlayer = false;
            bool        giveGoldTo = false;
            bool        giveItemTo = false;
            bool        npcTasks = false;
            bool        followActor = false;
            bool        combatActions = false;
            bool        vampireFeed = false;
            bool        combatDecideFirst = false;
            bool        castSpell = false;
            bool        takeGoldFromPlayer = false;
            bool        rentRoom = false;
            bool        hireCarriage = false;
            bool        hireFerry = false;
            bool        makeFollower = false;
            bool        returnBackHome = false;
            bool        seatOutcomes = false;
            bool        groupOrders = false;
            bool        sleepOrders = false;
            bool        training = false;
            bool        useSoulGaze = false;
            // server.capabilities.time_skip_nearby, JSON true on its own. A finished wait or sleep may
            // then carry diary_nearby. It does not change party or characters_present.
            bool        timeSkipNearby = false;
            // server.capabilities.interact_compositions, JSON true on its own.
            bool        interactCompositions = false;
            // server.capabilities.interact_plan, JSON true on its own.
            bool        interactPlan = false;
            bool        narratorSyncAuthored = false;
            // server.capabilities.narrator_cancel, narrator_retire, narrator_triggers, narrator_books and
            // narrator_prompt_texts, each JSON true on its own. Cancel and retire are sent only when present; the
            // other three never stop a request (older servers lack the flags) and only change a 400's wording.
            bool        narratorCancel = false;
            bool        narratorRetire = false;
            bool        narratorTriggers = false;
            bool        narratorBooks = false;
            bool        narratorPromptTexts = false;
            // server.capabilities.narrator_group, JSON true on its own: the server takes the checkpoint route's route
            // action and group turns, so the chat offers the whole narrator chorus. Without it neither is ever sent.
            bool        narratorGroup = false;
            // server.capabilities.narrator_automatic_speaker, JSON true on its own: welcome, random, bored and quest
            // comments and book work may carry speaker_choice, and the answer may name another chorus member. Without
            // it speaker_choice is never sent.
            bool        narratorAutomaticSpeaker = false;
            // server.capabilities.distro_assistant, JSON true on its own, and server.assistant: the in-game assistant
            // is offered only when the capability is true and neither server.assistant.enabled nor
            // server.assistant.in_game is false. assistantName is
            // server.assistant.name, trimmed, at most 128 bytes and without control characters, else empty.
            bool        distroAssistant = false;
            std::string assistantName;
            // server.capabilities.assistant_game_actions, JSON true on its own: the assistant/game route takes
            // game_actions and may answer with one narrator action for the plugin to run.
            bool        assistantGameActions = false;
            // server.capabilities.assistant_console, JSON true on its own: the assistant/game route takes console and
            // may answer with console commands for the plugin to run.
            bool        assistantConsole = false;
            // server.capabilities.assistant_progress, JSON true on its own: the assistant/game route takes progress
            // and may send a "waiting" message before the answer.
            bool        assistantProgress = false;
            // server.capabilities.plugin_sync, JSON true on its own: the server takes plugins/sync and uploads.
            bool        pluginSync = false;
            // server.capabilities.csv_auto_import, JSON true on its own: the server takes Data/CHIM/ imports/sync and uploads.
            bool        csvAutoImport = false;
        };

        // Whether this connection can apply web-authored narrator edits.
        // Pending: the health answer is not kept yet. Offline: no open socket, or the API is down.
        // Enabled: narrator_sync_authored is JSON true. Disabled: JSON false, a non-boolean, or a
        // missing key, legacy, mismatch or malformed answer. Only explicit true enables sync.
        enum class NarratorAuthoredSync {
            Pending,
            Offline,
            Enabled,
            Disabled,
        };

        // Returns the shared instance. It lives for the whole process.
        static ServerHandshake& get();

        // Sorts one health answer into a State without changing anything. Only valid explicit
        // fields next to "status":"ok" can give Mismatch; anything doubtful is Legacy, Malformed or
        // Offline.
        static Result classify(const ApiResponse& argResponse);

        // Socket thread: a connection opened. Forgets the previous connection's answer and asks the
        // health route once for this one.
        void onSocketConnected();

        // Socket thread: a connection attempt failed or an open link dropped. Answers still on the
        // way for the old connection are ignored when they arrive.
        void onSocketDisconnected();

        // API worker, from ConnectionNotice::onApiResult after every queued request and before that
        // request's own callback. While the socket is open, a failure forgets the version and fences
        // every health answer still on its way; the first request that reaches the server again
        // asks the health route once. argProbeGeneration, when set, is a health probe.
        // argReceiptProbe is true only for the probe recheckApiDown() queued. That probe is accepted
        // only while its generation is still current. A reachable probe's failure has the same fence,
        // and its success is accepted on the open socket even after another failure moved the generation.
        // False means the probe was ignored and the caller must stop.
        bool onApiResult(bool argReachable, std::optional<std::uint64_t> argProbeGeneration = std::nullopt, bool argReceiptProbe = false);

        // Any thread, without stateMutex. Queues one health recheck for argGeneration when that
        // generation is still current, the socket is open, and the handshake is down or offline.
        // A second call while that recheck is still queued does nothing. True only when a request was queued.
        bool recheckApiDown(std::uint64_t argGeneration);

        // Returns the current generation, for a health request made by someone else
        // (ConnectionNotice::checkNow) whose answer should be offered to onHealthAnswer().
        std::uint64_t connectionGeneration() const;

        // API worker: a health answer arrived for generation argGeneration. It is kept only while
        // that generation is still the current one and the socket is open.
        void onHealthAnswer(std::uint64_t argGeneration, const ApiResponse& argResponse);

        // Any thread: the server version for CHIM_Functions.getChimServerVersion(). Returns the
        // version only when the current connection gave valid server fields, else UNKNOWN_VERSION.
        std::string serverVersion() const;

        // Any thread: the current generation when the current connection's compatible health answer
        // accepts actor_power_observation, else nothing. A sender asks before reading levels and asks
        // again right before sending; a different answer means the field must be left out.
        std::optional<std::uint64_t> actorPowerObservationGeneration() const;

        // Any thread: the current generation when the current connection's compatible health answer
        // accepts nearby_equipped_items, else nothing. Asked before reading equipment and again right
        // before sending, as actorPowerObservationGeneration().
        std::optional<std::uint64_t> nearbyEquippedItemsGeneration() const;

        // Any thread: the current generation when the current connection's compatible health answer accepts
        // npc_perception, else nothing; as nearbyEquippedItemsGeneration().
        std::optional<std::uint64_t> npcPerceptionGeneration() const;

        // Any thread: the current generation when the current connection's compatible health answer accepts
        // scene_observation, else nothing; as nearbyEquippedItemsGeneration().
        std::optional<std::uint64_t> sceneObservationGeneration() const;

        // Any thread: the current generation when the current connection's compatible health answer
        // accepts nearby_actor_factions, else nothing. Asked before reading factions and again right
        // before sending, as nearbyEquippedItemsGeneration(). A changed load drops the field too.
        std::optional<std::uint64_t> nearbyActorFactionsGeneration() const;

        // Any thread: the current generation when the current connection's compatible health answer
        // accepts dialogue.combat_bark, else nothing. CombatBark asks before it looks for a speaker, at
        // the recheck and on the API worker right before the request is written; any other answer
        // means no bark is chosen or sent. A server may advertise combat_bark only once it binds a
        // bark result to its live speaker at playback and can cancel a bark on its own.
        std::optional<std::uint64_t> combatBarkGeneration() const;

        // Any thread: the current generation when the current connection's compatible health answer
        // accepts dialogue_target_equipment, else nothing. DialogueTargetEquipment asks before and after
        // it reads the addressed NPC's items and again right before sending, as
        // actorPowerObservationGeneration().
        std::optional<std::uint64_t> dialogueTargetEquipmentGeneration() const;

        // Identifies the current connection only if it explicitly accepts scene note text.
        std::optional<std::uint64_t> directorSceneNotesGeneration() const;

        // Identifies the current connection only if it explicitly accepts a Continue Speaking turn.
        std::optional<std::uint64_t> continueSpeakingGeneration() const;

        // Identifies the current connection only if its Continue Speaking turn also accepts dialogue.scene_note
        // (Inject & Chat). An older server ignores the field, so it is sent only on this explicit true.
        std::optional<std::uint64_t> continueSceneNoteGeneration() const;

        // True only while the current connection explicitly accepts the chat's delivery extras (close speech,
        // a typed mood, Group and Random Rechat). An older server refuses close, group and random with 400.
        bool chatDeliveryExtras() const;

        // True only while the current connection explicitly accepts dialogue.compliance "obey" (the chat's Cheat Mode).
        bool playerCompliance() const;


        // Any thread: the current generation while this connection reports narrator_actions as JSON true, else nothing.
        std::optional<std::uint64_t> narratorActionsGeneration() const;

        // Any thread: true while this connection reports both narrator_actions and narrator_npc_actions as JSON true.
        bool narratorNpcActions() const;

        // Any thread: the current generation while this connection reports take_held_item as JSON true, else nothing.
        // A direct line asks before it sets take_held_item and again right before the request is written.
        std::optional<std::uint64_t> takeHeldItemGeneration() const;

        // Any thread: the current generation while this connection reports pick_up_item as JSON true, else nothing.
        // A direct line asks before it lists nearby loose objects and again right before the request is written.
        std::optional<std::uint64_t> pickUpItemGeneration() const;

        // Any thread: the current generation while this connection reports go_through as JSON true, else nothing.
        // A direct line asks before it lists nearby entrances and again right before the request is written.
        std::optional<std::uint64_t> goThroughGeneration() const;

        // True only while the current connection explicitly accepts dialogue.auto_chat (the chat's Auto Chat).
        // An older server refuses the field with 400.
        bool autoChat() const;
        bool autoChatSuggestions() const;

        // True only while the current connection explicitly answers POST npc/hypnosis (the chat's Hypnosis and its Undo).
        bool npcHypnosis() const;

        // True only while the current connection explicitly accepts dialogue.event_comment. An older server refuses
        // the type, so no game event comment is asked for without it.
        bool eventComments() const;

        // True only while the current connection accepts candidates on dialogue.event_comment (it picks the speaker).
        bool eventCommentCandidates() const;

        // True only while the current connection accepts dialogue.npc_greeting. An older server refuses the type,
        // so no NPC greeting is asked for without it.
        bool npcAutoGreeting() const;

        // True only while the current connection accepts dialogue.plugin_turn_request.
        bool pluginTurnRequests() const;

        // Whether the current connection comments on argEvent. A server that takes event comments but lists no types
        // comments on the first four only: level_up, shout_learned, word_learned and bleedout.
        bool eventCommentType(std::string_view argEvent) const;

        // True only while the current connection reports open_mic, so open mic settings can be read.
        bool openMic() const;

        // Identifies the current connection only if it explicitly accepts a Smart Wait scene on a time.skip.
        std::optional<std::uint64_t> smartWaitGeneration() const;

        // True only while the current connection reports player_song, so the chat can offer Perform.
        bool playerSong() const;

        // Any thread: true only while the current compatible connection reports that narrator capability as JSON
        // true. narratorCancel and narratorRetire gate the checkpoint route's cancel and retire actions; the other
        // three only say whether a refused narrator request should be blamed on an outdated server.
        bool narratorCancel() const;
        bool narratorRetire() const;
        bool narratorTriggers() const;
        bool narratorBooks() const;
        bool narratorPromptTexts() const;
        // Any thread: the current compatible connection reports narrator_group (see Result).
        bool narratorGroup() const;
        // Any thread: the current compatible connection reports narrator_automatic_speaker (see Result).
        bool narratorAutomaticSpeaker() const;
        // Any thread: true only while the current compatible connection offers the in-game assistant (see Result).
        bool distroAssistant() const;
        // Any thread: the assistant name the current connection reported, or empty when it reported none or the
        // assistant is not offered.
        std::string assistantName() const;
        // Any thread: true while the in-game assistant is offered and the connection reports assistant_game_actions.
        bool assistantGameActions() const;
        // Any thread: true while the in-game assistant is offered and the connection reports assistant_console.
        bool assistantConsole() const;
        // Any thread: true while the in-game assistant is offered and the connection reports assistant_progress.
        bool assistantProgress() const;

        // Any thread: the current generation while this compatible connection reports plugin_sync as JSON true,
        // else nothing. PluginSync asks before every request of a sync and stops when the answer changes.
        std::optional<std::uint64_t> pluginSyncGeneration() const;

        // Identifies the current connection only if it explicitly accepts a multi-actor Director scene.
        std::optional<std::uint64_t> directorSceneGeneration() const;
        // A complete validated snapshot. An old or unreachable server never starts NPC conversations.
        struct Conversations {
            bool ready = false;
            bool enabled = false;
            bool sneaking = true;
            bool combat = true;
            int maxTurns = 2;
            int background = 1;
            int delay = 180;
            int volume = 40;
            int groupSize = 3;
            int members = 6;
            int orders = 5;
            int voices = 4;
            int generations = 2;
            int variation = 20;
            int overlap = 10;
            int overlapMs = 400;
            float gap = 1.0f;
        };

        // All threads read by value. A reconnect clears the previous server's tuning.
        Conversations conversations() const;
        // Fetch after negotiation and periodically while connected for external settings edits.
        void refreshConversations(bool argImmediate = false);
        // The scoped protocol is independent of support for requested scenes.
        bool multichatAvailable() const;

        // Identifies the current connection only if it explicitly accepts per-actor Go To Sleep on a Director scene roster.
        std::optional<std::uint64_t> directorSceneSleepGeneration() const;


        // Any thread: the current generation when the current connection's compatible health answer
        // accepts inline_narration_parts, else nothing. An ordinary direct line asks before it sets the
        // request flag and again right before sending, as actorPowerObservationGeneration().
        std::optional<std::uint64_t> inlineNarrationPartsGeneration() const;

        // Any thread: the current generation when this connection accepts inline_narration_part_receipts,
        // else nothing. Independent of inlineNarrationPartsGeneration(). A v2 line asks before it sets the
        // receipt flag and again right before sending.
        std::optional<std::uint64_t> inlineNarrationPartReceiptsGeneration() const;

        // Current compatible connection with an explicit action_receipts capability.
        std::optional<std::uint64_t> actionReceiptsGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.inspect_surroundings as JSON true, else nothing. A direct line asks
        // before it sets inspect_surroundings and again right before the request is written.
        std::optional<std::uint64_t> inspectSurroundingsGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.check_inventory as JSON true, else nothing. A direct line asks before
        // it sets check_inventory and again right before the request is written.
        std::optional<std::uint64_t> checkInventoryGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.check_inventory_detail as JSON true, else nothing. A check-inventory
        // action result asks before it attaches dialogue.inventory_observation and again right
        // before that request is written.
        std::optional<std::uint64_t> checkInventoryDetailGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.end_conversation as JSON true, else nothing. A direct line asks before
        // it sets end_conversation and again right before the request is written.
        std::optional<std::uint64_t> endConversationGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.sheathe_weapon as JSON true, else nothing. A direct line asks before
        // it sets sheathe_weapon and again right before the request is written.
        std::optional<std::uint64_t> sheatheWeaponGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.interact_compositions as JSON true, else nothing.
        std::optional<std::uint64_t> interactCompositionsGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.interact_plan as JSON true, else nothing.
        std::optional<std::uint64_t> interactPlanGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer offers
        // interact_compositions or interact_plan, else nothing. Interact runs and their receipts are bound to it.
        std::optional<std::uint64_t> interactRunsGeneration() const;

        // Any thread: true when this connection's health answer is compatible and has no interact_plan,
        // so the Interact power can be removed. False while the answer is pending or offline.
        bool interactPlanAbsent() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.open_inventory as JSON true, else nothing. A direct line asks before
        // it sets open_inventory and again right before the request is written.
        std::optional<std::uint64_t> openInventoryGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.accept_gift as JSON true, else nothing. A direct line asks before
        // it sets accept_gift and again right before the request is written.
        std::optional<std::uint64_t> acceptGiftGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.come_closer as JSON true, else nothing. A direct line asks before
        // it sets come_closer and again right before the request is written.
        std::optional<std::uint64_t> comeCloserGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.travel_to, move_to or set_pace as JSON true, else nothing. A direct line asks
        // before it sets that flag and again right before the request is written.
        std::optional<std::uint64_t> travelToGeneration() const;
        std::optional<std::uint64_t> moveToGeneration() const;
        std::optional<std::uint64_t> setPaceGeneration() const;
        // server.capabilities.equip_gear as JSON true, else nothing. A direct line asks before it
        // sets equip_gear and again right before the request is written.
        std::optional<std::uint64_t> equipGearGeneration() const;
        std::optional<std::uint64_t> removeGearGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.consume as JSON true, else nothing. A direct line asks before it
        // sets consume and again right before the request is written.
        std::optional<std::uint64_t> consumeGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.toast as JSON true, else nothing. A direct line asks before
        // it sets toast and again right before the request is written.
        std::optional<std::uint64_t> toastGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.forgive_crime as JSON true, else nothing. A direct line asks before
        // it sets forgive_crime and again right before the request is written.
        std::optional<std::uint64_t> forgiveCrimeGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.add_bounty as JSON true, else nothing. A direct line asks before
        // it sets add_bounty and again right before the request is written.
        std::optional<std::uint64_t> addBountyGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.pay_bounty as JSON true, else nothing. A direct line asks before
        // it sets pay_bounty and again right before the request is written.
        std::optional<std::uint64_t> payBountyGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.give_gold_to as JSON true, else nothing. A direct line asks before
        // it sets give_gold_to and again right before the request is written.
        std::optional<std::uint64_t> giveGoldToGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.give_item_to as JSON true, else nothing. A direct line asks before
        // it sets give_item_to and again right before the request is written.
        std::optional<std::uint64_t> giveItemToGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.npc_tasks as JSON true, else nothing. A direct line asks before
        // it sets npc_tasks and again right before the request is written.
        std::optional<std::uint64_t> npcTasksGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.follow_actor as JSON true, else nothing. A direct line asks before
        // it sets follow_actor and again right before the request is written.
        std::optional<std::uint64_t> followActorGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.combat_actions as JSON true, else nothing. A direct line asks before it
        // sets attack, brawl or surrender, and a combat dialogue.action is checked against it again.
        std::optional<std::uint64_t> combatActionsGeneration() const;

        // Any thread: true while this connection reports combat_decide_first as JSON true. A direct line in a fight
        // then asks the server to decide its combat actions before the reply.
        bool combatDecideFirst() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.vampire_feed as JSON true, else nothing. A direct line asks before it sets
        // vampire_feed, and a vampire_feed dialogue.action is checked against it again.
        std::optional<std::uint64_t> vampireFeedGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.cast_spell as JSON true, else nothing. A direct line asks before it
        // sets cast_spell and again right before the request is written.
        std::optional<std::uint64_t> castSpellGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.take_gold_from_player as JSON true, else nothing. A direct line asks
        // before it sets take_gold_from_player and again right before the request is written.
        std::optional<std::uint64_t> takeGoldFromPlayerGeneration() const;

        // The compatible live connection generation, when it supports confirmed room rentals.
        std::optional<std::uint64_t> rentRoomGeneration() const;

        // The compatible live connection generation, when it supports confirmed carriage trips.
        std::optional<std::uint64_t> hireCarriageGeneration() const;
        // The compatible live connection generation, when it supports confirmed ferry trips.
        std::optional<std::uint64_t> hireFerryGeneration() const;
        // The compatible live connection generation that supports explicit recruitment.
        std::optional<std::uint64_t> makeFollowerGeneration() const;
        std::optional<std::uint64_t> returnBackHomeGeneration() const;
        // Current compatible connection supporting receipt-capable Sit in single-step dialogue.
        std::optional<std::uint64_t> seatOutcomesGeneration() const;
        // Multiple orders require both the roster protocol and terminal action reports.
        std::optional<std::uint64_t> groupOrdersGeneration() const;
        // A live connection whose server supports receipt-backed sleep orders.
        std::optional<std::uint64_t> sleepOrdersGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.arrest_player as JSON true, else nothing. A direct line asks before
        // it sets arrest_player and again right before the request is written.
        std::optional<std::uint64_t> arrestPlayerGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.training as JSON true, else nothing. A direct line asks before
        // it sets training and again right before the request is written.
        std::optional<std::uint64_t> trainingGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.use_soulgaze as JSON true, else nothing. A direct line asks before
        // it sets use_soulgaze and again right before the request is written.
        std::optional<std::uint64_t> useSoulGazeGeneration() const;

        // Any thread: the current generation when this connection's compatible health answer has
        // server.capabilities.time_skip_nearby as JSON true, else nothing. A finished wait or sleep
        // asks before it reads diary_nearby and again right before the event is written.
        std::optional<std::uint64_t> timeSkipNearbyGeneration() const;

        // Any thread: how narrator_sync_authored stands on the health answer kept for this connection.
        NarratorAuthoredSync narratorAuthoredSync() const;

        // Name of argState as written in the log.
        static const char* stateName(State argState);

    private:
        ServerHandshake() = default;

        // Which health request this is. Connect is the socket's own ask. Reachable is the recovery
        // queued after an ordinary request reaches the server. Receipt is the capped probe for one
        // sealed receipt. The two probes do not share a generation fence or a callback mark.
        enum class HealthRequest : std::uint8_t { Connect, Reachable, Receipt };

        // Queues one health request whose answer counts for argGeneration. A receipt probe reports
        // the link only while its generation is current. A reachable probe reports a failure the same
        // way, and reports a success whenever the socket is still open. Call without stateMutex.
        // False when the queue refuses it.
        static bool requestHealth(std::uint64_t argGeneration, HealthRequest argRequest);

        // API worker: a reachable recovery probe did not reach the server. Clears the down mark only
        // when that probe still owns the failure it just raised. A receipt-owned mark is left set.
        // When that failure moved Pending to Offline, the sealed receipt is told after the lock is released.
        void onRecheckFailed(std::uint64_t argGeneration);

        // Writes argResult to the log when it differs from what was logged before. stateMutex held.
        void logChangeLocked(const Result& argResult);

        Conversations conversationSettings;
        std::chrono::steady_clock::time_point nextSettingsRead{};
        std::uint64_t settingsTicket = 0;
        mutable std::mutex stateMutex;
        // Raised by every connect, disconnect and API failure, so an answer can be matched to the
        // state it was asked in.
        std::uint64_t      generation = 0;
        bool               socketOpen = false;
        // An API request failed on the open socket and no request has reached the server since.
        bool               apiDown = false;
        // True while a recheckApiDown() health request is queued. Failed and finished rechecks clear it
        // only when they still name apiRecheckGeneration.
        bool               apiRecheckQueued = false;
        // Generation passed to the queued recheck. Zero when none is queued.
        std::uint64_t      apiRecheckGeneration = 0;
        // Probe generation that last marked the API down. Zero when an ordinary request did, or the mark is clear.
        std::uint64_t      apiDownProbe = 0;
        // Reachable probe that moved Pending to Offline and has not yet told the sealed receipt. Zero otherwise.
        std::uint64_t      pendingRecoveryProbe = 0;
        // True when apiDownProbe was stored by a receipt-owned probe. A reachable callback does not clear that mark.
        bool               apiDownFromReceipt = false;
        Result             current;
        // The outcome last written to the log, so a repeated check does not log it again.
        Result             logged;
        bool               anythingLogged = false;
    };
}
