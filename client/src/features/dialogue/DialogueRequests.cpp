// Dialogue requests. See DialogueRequests.h. Field names follow CHIM's dialogue.request
// (api/v1/dialogue/request.php, tests/dialogue-request-example.php) as summarised in the project
// notes; optional fields whose allowed values are not known yet are left out.

#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/ConversationRegistry.h"
#include "features/dialogue/BardPerformance.h"
#include "features/speech/NamedGesture.h"
#include "features/dialogue/SceneObservation.h"
#include "features/quests/VanillaQuestDialogue.h"
#include "skyrim/GameTask.h"
#include "features/dialogue/DirectorSceneRequest.h"
#include "skyrim/ActorApproach.h"
#include "skyrim/Crosshair.h"

#include "features/dialogue/InventoryDetail.h"

#include "core/AgentRegistry.h"
#include "core/Config.h"
#include "skyrim/VrWrist.h"
#include "core/LoadEpoch.h"
#include "core/Log.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/bgl/BglDrive.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ContextEvents.h"
#include "features/dialogue/CombatBark.h"
#include "features/dialogue/ConversationManners.h"
#include "features/dialogue/ActionReceipts.h"
#include "features/dialogue/ComeCloser.h"
#include "features/bgl/TravelDestinations.h"
#include "features/orders/FollowPace.h"
#include "features/dialogue/Toast.h"
#include "features/dialogue/DialogueActions.h"
#include "features/dialogue/EndConversation.h"
#include "features/dialogue/EquipGear.h"
#include "features/dialogue/ConsumeItem.h"
#include "features/dialogue/AddBounty.h"
#include "features/dialogue/ForgiveCrime.h"
#include "features/dialogue/ArrestPlayer.h"
#include "features/dialogue/PayBounty.h"
#include "features/dialogue/GiveGoldTo.h"
#include "features/dialogue/GiveItemTo.h"
#include "features/dialogue/NpcTasks.h"
#include "features/dialogue/GoThrough.h"
#include "features/dialogue/PickUpItem.h"
#include "features/dialogue/TakeHeldItem.h"
#include "features/orders/FollowActor.h"
#include "features/dialogue/CombatActions.h"
#include "features/dialogue/VampireFeed.h"
#include "features/dialogue/OpenInventory.h"
#include "features/dialogue/Training.h"
#include "features/dialogue/SheatheWeapon.h"
#include "features/vision/UseSoulGaze.h"
#include "features/vision/NpcPerception.h"
#include "features/dialogue/DialogueResults.h"
#include "features/dialogue/DialogueTargetEquipment.h"
#include "features/narrator/NarratorActions.h"
#include "features/plugins/PluginTurns.h"
#include "features/dialogue/PlayerAttention.h"
#include "features/dialogue/PlayerLineDelivery.h"
#include "features/dialogue/PushToTalk.h"
#include "features/npcs/NpcRegistration.h"
#include "features/speech/VanillaVoiceMute.h"
#include "features/voices/VoiceExport.h"
#include "features/npcs/ObjectNpcs.h"
#include "features/orders/CompanionOrders.h"
#include "skyrim/PlayerFollowers.h"
#include "features/references/ReferenceResolver.h"
#include "features/rpc/RpcDispatcher.h"
#include "features/saves/SaveState.h"
#include "features/speech/SpeakerManager.h"
#include "features/trading/ConfirmedTrading.h"
#include "features/trading/RoomRental.h"
#include "features/orders/MakeFollower.h"
#include "features/trading/HireCarriage.h"
#include "net/ApiClient.h"
#include "net/ServerSocket.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/DrinkAnimation.h"
#include "skyrim/SpeakerEligibility.h"
#include "skyrim/ActorEffects.h"
#include "skyrim/ActorFactions.h"
#include "features/rpc/NearbyItemRpc.h"
#include "skyrim/GuardBounty.h"
#include "skyrim/ActorInventory.h"
#include "skyrim/ActorPosition.h"
#include "features/actions/CastSpellCapture.h"
#include "features/actions/CastSpellOfferRows.h"
#include "features/actions/CastSpellRequest.h"
#include "skyrim/ActorSpells.h"
#include "skyrim/ActorSkills.h"
#include "skyrim/NearbyEquippedItems.h"
#include "skyrim/PlayerGrab.h"
#include "skyrim/QuestJournal.h"
#include "skyrim/WorldObservation.h"
#include "ui/ChatView.h"

#include <algorithm>
#include <array>
#include <atomic>
#include <memory>
#include <chrono>
#include <cmath>
#include <map>
#include <mutex>
#include <thread>
#include <vector>

namespace chim {
    // Queue allocation is fixed at startup. The server capability belongs to the current connection.
    bool ConversationRegistry::enabled() {
        return ServerHandshake::get().multichatAvailable();
    }

    namespace {
        constexpr auto SEAT_OUTCOME_CAPABILITY = "seat_outcomes";
        // One request-time snapshot. The socket thread can redeem it without touching the game.
        struct ObservationTurn {
            LoadSession session;
            std::string registrationId;
            std::string socketId;
            std::uint64_t connection;
            nlohmann::json origin;
            std::chrono::steady_clock::time_point expires;
            std::uint64_t generation;
            nlohmann::json factions;
            nlohmann::json nearbyItems;
            std::uint64_t nearbyScene;
        };
        std::atomic_uint64_t observationGeneration{0};
        std::atomic_uint64_t nearbySceneGeneration{0};
        std::atomic<RE::FormID> nearbyObserver{0};
        std::mutex observationMutex;
        std::optional<ObservationTurn> observationTurn;
        using Clock = std::chrono::steady_clock;

        struct JournalTurn {
            LoadSession session;
            RE::ActorHandle follower;
            RE::FormID playerCell;
            std::string registrationId;
            std::string socketId;
            std::uint64_t connection;
            std::uint64_t generation;
            nlohmann::json origin;
            Clock::time_point captureExpires;
            std::string requestId;
            std::atomic<Clock::time_point> validatedAt{};
            std::atomic_uint64_t validationRequested{0};
            std::atomic_uint64_t validationPassed{0};
        };
        std::shared_ptr<JournalTurn> journalTurn;
        std::atomic_bool journalUpdateReady{false};

        using GroupMember = ConversationRegistry::Member;
        // Only the game thread mutates membership. Workers read a flag or a locked ID snapshot.
        ConversationRegistry::Conversation playerConversation;
        std::atomic_bool groupSelected{false};
        std::uint64_t groupJoins = 0;
        std::mutex identityMutex;
        std::string playerSession;
        std::string playerId;

        struct PollState {
            Clock::time_point nextSample{};
            std::array<ConversationRegistry::Conversation, 2> background;
            std::map<RE::FormID, Clock::time_point> stationary;
            Clock::time_point nextStart{};
            std::uint64_t epoch = 0;
            std::size_t previousCount = 0;
        };
        PollState sampling;

        // Shows argText in the chat as a system line, such as why a line was not sent.
        void tellPlayer(const std::string& argText) {
            ChatView::addLine({}, argText, "system");
        }

        // Returns the player conversation of argSession, the current server connection and the player's cell.
        // When any of them changed, a fresh conversation without an ID or members replaces the stored one, and
        // a group that was chosen is visibly ended. nullptr, with nothing stored, without a connection or cell.
        // Game thread only.
        ConversationRegistry::Conversation* liveConversation(const LoadSession& argSession, RE::PlayerCharacter& argPlayer) {
            const auto* cell = argPlayer.GetParentCell();
            const auto* world = cell && !cell->IsInteriorCell() && ConversationRegistry::enabled() ? argPlayer.GetWorldspace() : nullptr;
            RE::FormID place = 0;
            if (world) {
                place = world->GetFormID();
            } else if (cell) {
                place = cell->GetFormID();
            }
            const auto  connection = ServerSocket::get().connectionEpoch();
            const bool  usable = cell && connection != 0 && !argSession.sessionId.empty();
            auto&       current = playerConversation;
            if (usable && current.localEpoch == argSession.localEpoch && current.sessionId == argSession.sessionId &&
                current.connection == connection && current.cell == place) {
                return &current;
            }
            if (!current.group.empty()) {
                spdlog::info("dialogue_group_ended reason=scene_changed conversation_id={} members={}", current.id, current.group.size());
                tellPlayer("The group conversation ended.");
            }
            if (!current.id.empty() && current.sessionId == argSession.sessionId && current.localEpoch == argSession.localEpoch &&
                ConversationRegistry::enabled()) {
                {
                    std::lock_guard lock(identityMutex);
                    playerId.clear();
                }
                nlohmann::json cancel = {{"type", "dialogue.cancel"}, {"playthrough_id", argSession.playthroughId},
                    {"session_id", argSession.sessionId}, {"conversation_id", current.id}, {"reason", "place_changed"},
                    {"gamets", SaveState::currentGamets()}, {"gametm", ContextEvents::currentGametm()}};
                ApiClient::get().post(DialogueRequests::CANCEL_PATH, std::move(cancel), {}, argSession.localEpoch);
            }
            groupSelected = false;
            current = {};
            if (!usable) {
                return nullptr;
            }
            current.localEpoch = argSession.localEpoch;
            current.sessionId = argSession.sessionId;
            current.connection = connection;
            current.cell = place;
            return &current;
        }

        // Returns the conversation_id of a direct player line in argSession. A changed session, connection or
        // player cell starts a new conversation; with no connection or cell the line joins none and the stored
        // one is dropped. Game thread only.
        std::string conversationFor(const LoadSession& argSession, RE::PlayerCharacter& argPlayer) {
            auto* current = liveConversation(argSession, argPlayer);
            if (!current) {
                return {};
            }
            if (current->id.empty()) {
                current->id = Uuid::random();
                spdlog::info("dialogue_conversation_started conversation_id={} session_id={}", current->id, current->sessionId);
            }
            if (ConversationRegistry::enabled()) {
                std::lock_guard lock(identityMutex);
                playerSession = argSession.sessionId;
                playerId = current->id;
            }
            return current->id;
        }

        // A replacement or cancellation drops the one stored snapshot and fences queued replies.
        std::uint64_t invalidateObservation() {
            std::lock_guard lock(observationMutex);
            observationTurn.reset();
            journalTurn.reset();
            return ++observationGeneration;
        }

        // Distance from the player to argActor, in game units.
        float distanceToPlayer(RE::Actor* argActor) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            return player ? player->GetPosition().GetDistance(argActor->GetPosition()) : INFINITY;
        }

        // True for a living, loaded NPC the plugin manages (not the player).
        bool canListen(RE::Actor* argActor) {
            return argActor && !argActor->IsPlayerRef() && !argActor->IsDead() && argActor->Is3DLoaded() && NpcRegistration::isAllowedKind(argActor) &&
                !EndConversation::get().unavailable(argActor);
        }

        // True for a listener that can also reply: knocked-out NPCs are listed as present but never asked.
        bool canAnswer(RE::Actor* argActor) {
            return canListen(argActor) && SpeakerEligibility::conscious(*argActor);
        }

        // The NPC chosen in the Scene drawer and the load it was chosen in; game thread only. The handle is trusted
        // only while it resolves to the same FormID in the same load.
        RE::ActorHandle chosenTarget;
        RE::FormID      chosenTargetId = 0;
        std::uint64_t   chosenTargetEpoch = 0;

        // The chosen NPC while they can answer within argRange, or null. Game thread only.
        RE::Actor* chosenActor(float argRange) {
            if (chosenTargetId == 0 || chosenTargetEpoch != LoadEpoch::current()) {
                return nullptr;
            }
            const auto actor = chosenTarget.get();
            if (!actor || actor->GetFormID() != chosenTargetId || !canAnswer(actor.get()) || !(distanceToPlayer(actor.get()) <= argRange)) {
                return nullptr;
            }
            return actor.get();
        }

        // The NPC under the crosshair when CHIM Chat last opened, and the load it opened in; game thread only.
        // Keep the opening pick while the paused chat hides the crosshair. A Scene choice clears it.
        RE::ActorHandle chatOpenTarget;
        RE::FormID      chatOpenTargetId = 0;
        std::uint64_t   chatOpenTargetEpoch = 0;

        // Recheck the exact registered actor on the game thread and retain the original cell.
        bool journalFollowerCurrent(const JournalTurn& turn, RE::PlayerCharacter& player, float maxDistance) {
            const auto actor = turn.follower.get();
            const auto* cell = player.GetParentCell();
            if (!cell || cell->GetFormID() != turn.playerCell || !canListen(actor.get()) ||
                actor->IsDisabled() || actor->IsDeleted() || !PlayerFollowers::isFollower(*actor) ||
                actor->GetParentCell() != cell || RE::TESForm::LookupByID<RE::Actor>(actor->GetFormID()) != actor.get() ||
                !(distanceToPlayer(actor.get()) <= maxDistance)) {
                return false;
            }
            const auto rid = ReferenceResolver::toRid(actor->GetFormID());
            const auto agent = AgentRegistry::get().findRequest(rid, turn.session.sessionId, turn.registrationId);
            return rid == turn.origin["owner_rid"].get_ref<const std::string&>() && agent && agent->state == Agent::State::MANAGED &&
                agent->characterId == turn.origin["character_id"];
        }

        // Safe for the socket and speech threads. A recent player update supplies the live actor witness.
        bool journalTurnCurrent(const JournalTurn& turn) {
            return observationGeneration.load() == turn.generation && LoadEpoch::matches(turn.session) &&
                ServerSocket::get().connectionEpoch() == turn.connection &&
                Clock::now() - turn.validatedAt.load() < std::chrono::milliseconds(250);
        }

        // How far a group member may be from the player: close enough to answer a line and to be listed
        // in actors.present, so selection never names an NPC the request does not show as present.
        float groupRange() {
            return std::min(DialogueRequests::MAX_LISTENER_DISTANCE, Config::get().listenDistance);
        }

        // The larger roster is valid only on a negotiated connection.
        std::size_t memberLimit() {
            return ConversationRegistry::enabled() ? static_cast<std::size_t>(ServerHandshake::get().conversations().members) : 3;
        }

        // argActor as a group member for argSession, or nothing unless it is a loaded, living NPC within
        // groupRange() (or hearing range for an aimed address) that the server registered and made active in this session. Game thread only.
        std::optional<GroupMember> groupCandidate(RE::Actor* argActor, const LoadSession& argSession, bool argAimed = false) {
            const auto reach = argAimed ? DialogueRequests::hearingRange() : groupRange();
            if (!canListen(argActor) || argActor->IsDeleted() || argActor->IsDisabled() || !(distanceToPlayer(argActor) <= reach) ||
                (ConversationRegistry::enabled() && !ConversationRegistry::samePlace(*argActor))) {
                return std::nullopt;
            }
            RE::ActorHandle handle(argActor);
            const auto      rid = ReferenceResolver::toRid(argActor->GetFormID());
            const auto      agent = AgentRegistry::get().find(rid);
            if (!handle || !agent || !agent->active || agent->state != Agent::State::MANAGED || agent->characterId <= 0 ||
                agent->sessionId != argSession.sessionId || agent->requestId.empty()) {
                return std::nullopt;
            }
            GroupMember member{argActor->GetFormID(), handle, rid, agent->characterId, agent->requestId,
                Text::limit(Text::from(argActor->GetDisplayFullName()), 128)};
            member.aimedRange = argAimed ? reach : 0.0f;
            return member;
        }

        // Every NPC nearby that could join the group now, nearest first: only those the player's Speech mode reaches,
        // so a whisper lists fewer. Members already chosen keep groupRange(). Game thread only.
        std::vector<GroupMember> groupCandidates(const LoadSession& argSession) {
            std::vector<std::pair<float, GroupMember>> found;
            const float reach = DialogueRequests::hearingRange();
            if (auto* processLists = RE::ProcessLists::GetSingleton()) {
                for (auto& handle : processLists->highActorHandles) {
                    const auto actor = handle.get();
                    if (!actor || !(distanceToPlayer(actor.get()) <= reach)) {
                        continue;
                    }
                    if (auto member = groupCandidate(actor.get(), argSession)) {
                        found.emplace_back(distanceToPlayer(actor.get()), std::move(*member));
                    }
                }
            }
            std::sort(found.begin(), found.end(), [](const auto& argLeft, const auto& argRight) { return argLeft.first < argRight.first; });
            std::vector<GroupMember> members;
            for (auto& [distance, member] : found) {
                members.push_back(std::move(member));
            }
            return members;
        }

        // True while argMember is still the same registered, active actor, alive, loaded and within
        // groupRange() of the player. Game thread only.
        bool groupMemberCurrent(const GroupMember& argMember, const LoadSession& argSession) {
            // Keep the admission range after sending the line consumes the one-shot shout mode.
            const auto reach = std::max(groupRange(), argMember.aimedRange);
            const auto actor = argMember.handle.get();
            if (!actor || actor->GetFormID() != argMember.formId || RE::TESForm::LookupByID<RE::Actor>(argMember.formId) != actor.get() ||
                actor->IsDeleted() || actor->IsDisabled() || !canListen(actor.get()) || !(distanceToPlayer(actor.get()) <= reach) ||
                (ConversationRegistry::enabled() && !ConversationRegistry::samePlace(*actor))) {
                return false;
            }
            const auto agent = AgentRegistry::get().findRequest(argMember.rid, argSession.sessionId, argMember.registration);
            return agent && agent->active && agent->state == Agent::State::MANAGED && agent->characterId == argMember.characterId;
        }

        // The members of the group conversation still eligible in argSession. The group of another session,
        // connection or player cell is ended first, and each member that left is dropped with a chat line, so
        // one who comes back has to be chosen again. Game thread only; the result lives until the next change.
        const std::vector<GroupMember>& currentGroup(const LoadSession& argSession, RE::PlayerCharacter& argPlayer) {
            static const std::vector<GroupMember> none;
            auto* conversation = liveConversation(argSession, argPlayer);
            if (!conversation) {
                return none;
            }
            std::erase_if(conversation->group, [&](const GroupMember& argMember) {
                if (groupMemberCurrent(argMember, argSession)) {
                    return false;
                }
                spdlog::info("dialogue_group_member_left rid={} conversation_id={}", argMember.rid, conversation->id);
                tellPlayer(argMember.name + " left the group conversation.");
                return true;
            });
            groupSelected = !conversation->group.empty();
            return conversation->group;
        }

        // Only a name used as a direct form of address can override the ordinary listener.
        // A full-name match must be unique among registered actors in reach. Never infer a join from distance alone.
        std::optional<GroupMember> namedListener(const std::string& argText, const LoadSession& argSession) {
            if (!ConversationRegistry::enabled() || !ActorCondition::onMainThread() || !LoadEpoch::matches(argSession)) {
                return std::nullopt;
            }
            const auto normalize = [](std::string text) {
                const auto start = text.find_first_not_of(" \t\r\n");
                text = start == std::string::npos ? "" : text.substr(start, text.find_last_not_of(" \t\r\n") - start + 1);
                for (auto& c : text) {
                    if (c >= 'A' && c <= 'Z') {
                        c = static_cast<char>(c - 'A' + 'a');
                    }
                }
                return text;
            };
            auto address = normalize(argText);
            for (const std::string_view opener : {"hey", "hello"}) {
                if (address.size() > opener.size() && address.starts_with(opener)) {
                    const char after = address[opener.size()];
                    if (after == ' ' || after == ',' || after == '!' || after == '?' || after == '.') {
                        address.erase(0, opener.size());
                        const auto next = address.find_first_not_of(" \t\r\n,!?.");
                        address = next == std::string::npos ? "" : address.substr(next);
                        break;
                    }
                }
            }
            const auto end = address.find_first_of(",!?.:");
            if (end != std::string::npos) {
                address.resize(end);
            }
            address = normalize(address);
            if (address.empty() || address.size() > 128) {
                return std::nullopt;
            }
            std::optional<GroupMember> match;
            for (const auto& candidate : groupCandidates(argSession)) {
                if (normalize(candidate.name) != address) {
                    continue;
                }
                if (match) {
                    return std::nullopt;
                }
                match = candidate;
            }
            return match;
        }

        // VR tries the configured device first, skipping scenery and actors outside hearing.
        RE::Actor* aimedListener(bool argVr, const std::vector<GroupMember>* group = nullptr) {
            const auto* pick = RE::CrosshairPickData::GetSingleton();
            if (!argVr || !pick) {
                const auto target = Crosshair::target(pick);
                auto* actor = target ? target->As<RE::Actor>() : nullptr;
                return canAnswer(actor) && distanceToPlayer(actor) <= DialogueRequests::hearingRange() ? actor : nullptr;
            }
            const auto& config = Config::get();
            const auto mode = static_cast<int>(config.vrTargetMode);
            const bool left = mode == 3 || (mode != 2 && config.vrLeftHanded);
            // Same three device handles as Crosshair, with the headset first when requested.
            using Device = RE::VRControls::VR_DEVICE;
            const auto& targets = pick->target;
            std::array handles{left ? targets[Device::kLeftController] : targets[Device::kRightController], targets[Device::kHeadset],
                left ? targets[Device::kRightController] : targets[Device::kLeftController]};
            if (mode == 1) {
                std::swap(handles[0], handles[1]);
            }
            for (const auto& handle : handles) {
                auto ref = handle.get();
                auto* actor = ref ? ref->As<RE::Actor>() : nullptr;
                if (canAnswer(actor) && distanceToPlayer(actor) <= DialogueRequests::hearingRange() &&
                    (!group || std::ranges::any_of(*group, [actor](const auto& member) { return member.handle.get().get() == actor; }))) {
                    return actor;
                }
            }
            return {};
        }

        // A line to an NPC the player aims at or picked (routing reason "crosshair" or "chosen") goes to that NPC first. It
        // never joins or extends the player's group, and carries no group roster: its Rechat is open to whoever heard it. See
        // docs/design/group-conversations.md, "Who answers".
        bool targetedReason(std::string_view argReason) {
            return argReason == "crosshair" || argReason == "chosen";
        }

        // Opening the chat only previews the target. Commit the address when the player sends a line.
        RE::Actor* chatOpenActor(const LoadSession& argSession) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (!player || chatOpenTargetId == 0 || chatOpenTargetEpoch != argSession.localEpoch || !LoadEpoch::matches(argSession)) {
                return nullptr;
            }
            if (chosenActor(DialogueRequests::hearingRange())) {
                // Let chooseListener route both preview and typed speech to the Scene pick as "chosen".
                return nullptr;
            } else {
                // Auto follows a new aim unless a paused menu hides the crosshair.
                if (auto* aimed = aimedListener(Config::get().vr)) {
                    return aimed;
                }
                auto* ui = RE::UI::GetSingleton();
                if (!ui || !ui->GameIsPaused() || Crosshair::target(RE::CrosshairPickData::GetSingleton())) {
                    return nullptr;
                }
            }
            const auto actor = chatOpenTarget.get();
            if (!actor || actor->GetFormID() != chatOpenTargetId || !canAnswer(actor.get()) ||
                !(distanceToPlayer(actor.get()) <= DialogueRequests::hearingRange())) {
                return nullptr;
            }
            return actor.get();
        }

        // The joining of argActor in the group conversation of argSession, or 0 when it is not an eligible
        // member now (or no group is chosen). Game thread only.
        std::uint64_t groupJoinOf(RE::Actor* argActor, const LoadSession& argSession, RE::PlayerCharacter& argPlayer) {
            for (const auto& member : currentGroup(argSession, argPlayer)) {
                if (argActor && member.handle.get().get() == argActor) {
                    return member.joined;
                }
            }
            return 0;
        }

        // Bytes argJson takes once ApiClient writes it: compact, with invalid UTF-8 replaced.
        std::size_t compactSize(const nlohmann::json& argJson) {
            return argJson.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace).size();
        }

        // An item name as the server accepts it. Invalid UTF-8, control characters and the length cut
        // are InventoryDetail::cleanName. A name left empty becomes "Unnamed item".
        std::string inventoryName(const std::string& argName) {
            auto clean = InventoryDetail::cleanName(argName, DialogueRequests::INVENTORY_NAME_BYTES);
            return clean.empty() ? std::string("Unnamed item") : clean;
        }

        // Match the registration checks for a nearest listener before offering a manual choice.
        std::vector<ObjectNpcPresence> objectChoices() {
            const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
            if (!session) {
                return {};
            }
            auto objects = ObjectNpcs::around(DialogueRequests::hearingRange());
            std::erase_if(objects, [&session](const auto& argObject) {
                const auto agent = AgentRegistry::get().find(argObject.rid);
                return !agent || !agent->active || agent->state != Agent::State::MANAGED || agent->characterId <= 0 ||
                    agent->sessionId != session->sessionId || agent->requestId.empty();
            });
            return objects;
        }

        // Object choices have no actor handle. Recheck the exact binding and hearing distance on each use.
        std::optional<ObjectNpcPresence> selectedObject() {
            if (chosenTargetId && !chosenTarget && chosenTargetEpoch == LoadEpoch::current()) {
                for (auto& object : objectChoices()) {
                    if (object.reference == chosenTargetId) {
                        return object;
                    }
                }
            }
            return std::nullopt;
        }

        // Game thread. The nearest managed object NPC within hearing, or held, for a line no actor can answer. Objects
        // are never group members, so a group conversation never falls back to one.
        std::optional<ObjectNpcPresence> nearestObject(const LoadSession& argSession) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (!player || !LoadEpoch::matches(argSession) || !currentGroup(argSession, *player).empty()) {
                return std::nullopt;
            }
            std::optional<ObjectNpcPresence> nearest;
            for (auto& object : ObjectNpcs::around(DialogueRequests::MAX_LISTENER_DISTANCE)) {
                const auto agent = AgentRegistry::get().find(object.rid);
                if (agent && agent->active && agent->state == Agent::State::MANAGED && agent->characterId > 0 &&
                    agent->sessionId == argSession.sessionId && !agent->requestId.empty() &&
                    (!nearest || object.distance < nearest->distance)) {
                    nearest = std::move(object);
                }
            }
            return nearest;
        }
    }

    // Treat adjacent exterior cells as one place. Interiors never share members through a door.
    bool ConversationRegistry::samePlace(RE::Actor& argActor, RE::Actor* argOther) {
        RE::Actor* reference = argOther ? argOther : RE::PlayerCharacter::GetSingleton();
        const auto* cell = reference ? reference->GetParentCell() : nullptr;
        const auto* other = argActor.GetParentCell();
        return cell && other && (cell == other || (!cell->IsInteriorCell() && !other->IsInteriorCell() &&
            reference->GetWorldspace() && reference->GetWorldspace() == argActor.GetWorldspace()));
    }

    // A queued line can speak only for the joining that received the original turn. Game thread only.
    bool ConversationRegistry::currentPlayerTurn(const std::string& argChain) {
        const auto& current = playerConversation;
        if (argChain.empty() || current.rootChain != argChain) {
            return false;
        }
        return !current.rootJoined || DialogueRequests::isGroupMember(
            ReferenceResolver::toRid(current.addressed), current.rootJoined);
    }

    // Workers never need access to the game-thread roster to reject retired conversation replies.
    bool ConversationRegistry::ownsConversation(const std::string& argSession, const std::string& argId) {
        std::lock_guard lock(identityMutex);
        return argSession == playerSession && argId == playerId;
    }

    // Sample a bounded slice on the game thread. Only stable, mutually audible pairs can trigger generation.
    // Accessed only on the game thread. Each slot owns a different group.
    const std::vector<ConversationRegistry::Member>& ConversationRegistry::members(std::size_t argChannel) {
        return argChannel ? sampling.background.at(argChannel - 1).group : playerConversation.group;
    }

    void ConversationRegistry::poll() {
        if (!ActorCondition::onMainThread()) {
            return;
        }
        auto& player = playerConversation;
        auto& [nextSample, background, stationary, nextStart, epoch, previousCount] = sampling;
        const auto now = Clock::now();
        if (now < nextSample) {
            return;
        }
        nextSample = now + std::chrono::milliseconds(150);
        ServerHandshake::get().refreshConversations();
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        auto* listener = RE::PlayerCharacter::GetSingleton();
        auto* processes = RE::ProcessLists::GetSingleton();
        auto* ui = RE::UI::GetSingleton();
        if (!session || !enabled() || !listener || !processes || !ui || ui->GameIsPaused()) {
            return;
        }
        // Recheck the frozen pair before input or combat can suppress recruitment.
        const auto policy = ServerHandshake::get().conversations();
        const bool quiet = (policy.sneaking && listener->IsSneaking()) || (policy.combat && listener->IsInCombat());
        std::vector<RE::FormID> reserved;
        std::size_t freeChannel = 0;
        for (std::size_t channel = 1; channel <= background.size(); ++channel) {
            auto& group = background[channel - 1];
            const bool allowed = policy.enabled && channel < SpeakerManager::queueCount() && !quiet && !listener->IsDead() &&
                !DirectorSceneRequest::channelReserved(channel);
            if (!group.id.empty()) {
                std::erase_if(group.group, [&](const Member& member) {
                    const auto actor = member.handle.get();
                    if (!actor || actor->IsInCombat() || SpeakerEligibility::busyInGame(*actor) || !groupMemberCurrent(member, *session) ||
                        DirectorSceneRequest::reservedForScene(member.rid) || player.focusId == member.formId ||
                        std::ranges::find(player.group, member.rid, &Member::rid) != player.group.end()) {
                        spdlog::info("background_leave rid={} joined={} conversation_id={}", member.rid, member.joined, group.id);
                        return true;
                    }
                    return false;
                });
                // A pair on opposite sides of the player can leave mutual hearing before either leaves the room.
                const auto withinReach = [&](const Member& member) {
                    const auto actor = member.handle.get();
                    return actor && std::ranges::any_of(group.group, [&](const Member& other) {
                        const auto peer = other.handle.get();
                        return peer && other.formId != member.formId &&
                            actor->GetPosition().GetDistance(peer->GetPosition()) <= groupRange();
                    });
                };
                std::vector<RE::FormID> isolated;
                for (const auto& member : group.group) {
                    if (!withinReach(member)) {
                        isolated.push_back(member.formId);
                    }
                }
                std::erase_if(group.group, [&](const Member& member) {
                    return std::ranges::find(isolated, member.formId) != isolated.end();
                });
                const bool current = allowed && group.localEpoch == session->localEpoch && group.group.size() >= 2 &&
                    group.connection == ServerSocket::get().connectionEpoch();
                if (maintainBackground(group, channel, current)) {
                    for (const auto& member : group.group) {
                        reserved.push_back(member.formId);
                    }
                    continue;
                }
                spdlog::info("background_ended conversation_id={} delay={}", group.id, policy.delay);
                group = {};
                nextStart = now + std::chrono::seconds(policy.delay);
            }
            if (allowed && !freeChannel) {
                freeChannel = channel;
            }
        }
        if (listener->IsInCombat() || listener->IsDead() || PushToTalk::get().busyForCombatBark()) {
            return;
        }
        static_cast<void>(currentGroup(*session, *listener));
        if (player.reservedUntil != Clock::time_point{} && player.reservedUntil <= now) {
            if (releaseIdleExchange(player.id)) {
                player.reservedUntil = {};
                player.rootChain.clear();
                player.addressed = 0;
                player.voiceFocus = {};
                player.focusId = 0;
                std::erase_if(player.group, [](const Member& member) { return member.automatic; });
                groupSelected = !player.group.empty();
            } else {
                player.reservedUntil = now + std::chrono::seconds(90);
            }
        }
        // The player's group is only what the player chose in the chat: an NPC walking up never joins it.
        if (epoch != session->localEpoch) {
            stationary.clear();
            previousCount = 0;
            epoch = session->localEpoch;
            nextStart = now + std::chrono::seconds(6);
            spdlog::info("multichat_ready channels={}", SpeakerManager::queueCount());
        }
        const bool available = freeChannel != 0;
        const bool expanding = std::ranges::any_of(background, [&](const Conversation& group) {
            return !group.group.empty() && group.group.size() < static_cast<std::size_t>(policy.groupSize);
        });
        if (!available && !expanding) {
            stationary.clear();
            return;
        }
        std::map<RE::FormID, Clock::time_point> idle;
        std::vector<Member> candidates;
        std::size_t checked = 0;
        for (const auto& handle : processes->highActorHandles) {
            if (++checked > 48 || candidates.size() >= 12) {
                break;
            }
            const auto actor = handle.get();
            if (!actor || actor->IsPlayerRef() || actor->IsInCombat() || actor->IsInKillMove() ||
                actor->IsHostileToActor(listener) || !canAnswer(actor.get()) || !SpeakerEligibility::mayVolunteer(*actor)) {
                continue;
            }
            const auto id = actor->GetFormID();
            if (std::ranges::find(reserved, id) != reserved.end() || player.focusId == id ||
                (player.addressed == id && player.reservedUntil > now) ||
                std::ranges::any_of(player.group, [id](const auto& member) { return member.formId == id; })) {
                continue;
            }
            const bool moving = actor->IsMoving();
            if (moving || (!available && !expanding) || candidates.size() >= 12) {
                continue;
            }
            auto member = groupCandidate(actor.get(), *session);
            if (!member || DirectorSceneRequest::reservedForScene(member->rid) || DialogueResults::reservedForPlayer(member->rid) || SpeakerManager::get().hasLineFor(id)) {
                continue;
            }
            const auto prior = stationary.find(id);
            idle[id] = prior == stationary.end() ? now : prior->second;
            if (now - idle[id] < std::chrono::seconds(3)) {
                continue;
            }
            // A newcomer must stay close to the group, not merely stand somewhere near the player.
            bool joined = false;
            for (auto& group : background) {
                if (group.group.empty() || group.group.size() >= static_cast<std::size_t>(policy.groupSize)) {
                    continue;
                }
                const bool closeToGroup = std::ranges::all_of(group.group, [&](const Member& other) {
                    const auto peer = other.handle.get();
                    return peer && !actor->IsHostileToActor(peer.get()) &&
                        actor->GetPosition().GetDistance(peer->GetPosition()) <= std::min(groupRange(), 300.0f);
                });
                if (closeToGroup) {
                    member->joined = ++groupJoins;
                    spdlog::info("background_join rid={} joined={} conversation_id={}", member->rid, member->joined, group.id);
                    group.group.push_back(std::move(*member));
                    joined = true;
                    break;
                }
            }
            if (!joined && available) {
                candidates.push_back(std::move(*member));
            }
        }
        if (previousCount != candidates.size()) {
            previousCount = candidates.size();
            spdlog::info("multichat_idle candidates={} reserved={}", previousCount, reserved.size());
        }
        stationary.swap(idle);
        if (!available || now < nextStart) {
            return;
        }
        for (std::size_t i = 0; i < candidates.size(); ++i) {
            const auto& a = candidates[i];
            for (std::size_t j = i + 1; j < candidates.size(); ++j) {
                const auto& b = candidates[j];
                const auto first = a.handle.get();
                const auto second = b.handle.get();
                if (!first || !second || first->IsHostileToActor(second.get()) ||
                    first->GetPosition().GetDistance(second->GetPosition()) > std::min(groupRange(), 425.0f)) {
                    continue;
                }
                nextStart = now + std::chrono::seconds(2);
                auto& group = background[freeChannel - 1];
                group.id = Uuid::random();
                group.rootChain = Uuid::random();
                group.localEpoch = session->localEpoch;
                group.connection = ServerSocket::get().connectionEpoch();
                group.sessionId = session->sessionId;
                group.group = {a, b};
                for (auto& member : group.group) {
                    member.joined = ++groupJoins;
                }
                if (!startBackground(*session, group, freeChannel)) {
                    group = {};
                }
                return;
            }
        }
    }

    bool DialogueRequests::sendPlayerLine(const std::string& argText, const std::optional<LoadSession>& argSession) {
        invalidateCompanionComment();
        CombatBark::get().invalidate("typed_line");
        // A typed line goes to whoever would answer right now, in the session it was typed for. The
        // chat keeps the player's text unless this returns true.
        DialogueResults::resetRechat(true, true);
        if (!argSession) {
            tellPlayer(NOT_READY_NOTICE);
            return false;
        }
        // An object NPC the player aims at, holds or opened the chat on answers before any actor.
        const auto selected = selectedObject();
        if (const auto object = ObjectNpcs::addressed(ChatView::objectSelection(), !selected && !chosenActor(hearingRange()))) {
            return sendToObject(*object, argText, "crosshair", "standard", *argSession);
        }
        if (selected) {
            return sendToObject(*selected, argText, "chosen", "standard", *argSession);
        }
        // A name used as a direct form of address picks that NPC, as aiming at it does.
        if (auto named = namedListener(argText, *argSession)) {
            const auto actor = named->handle.get();
            return actor && sendTo(actor.get(), "chosen", argText, "standard", *argSession);
        }
        const char* reason = "crosshair";
        auto* listener = chatOpenActor(*argSession);
        if (!listener) {
            listener = chooseListener(reason, true, true, true);
        }
        if (listener && targetedReason(reason)) {
            spdlog::info("dialogue_target listener={:08X} reason={} direct=true", listener->GetFormID(), reason);
        }
        if (!listener) {
            // Only when no actor can answer does the nearest object NPC within hearing take the line.
            if (const auto object = nearestObject(*argSession)) {
                return sendToObject(*object, argText, "nearest", "standard", *argSession);
            }
            tellPlayer("Nobody is close enough to hear you.");
            return false;
        }
        return sendTo(listener, reason, argText, "standard", *argSession);
    }

    bool DialogueRequests::sendToObject(const ObjectNpcPresence& argObject, const std::string& argText, const char* argReason,
        const char* argInputMode, const LoadSession& argSession, std::uint64_t argVoiceTakeId) {
        DirectorSceneRequest::yieldSharedQueue();
        // Like a player line to an NPC, but nothing is read from an actor: the object hears the scene around it and
        // is offered no action or observation of its own. Its reply may open Rechat, so the NPCs and object NPCs who
        // heard it can answer. Older player replies give way as usual.
        invalidateObservation();
        invalidateCompanionComment();
        VanillaQuestDialogue::get().invalidate("new_request");
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !LoadEpoch::matches(argSession)) {
            return false;
        }
        const auto playerName = Text::from(player->GetDisplayFullName());
        const auto chainId = Uuid::random();
        nlohmann::json body = {{"type", "dialogue.request"}, {"playthrough_id", argSession.playthroughId}, {"session_id", argSession.sessionId},
            {"gamets", SaveState::currentGamets()}, {"gametm", ContextEvents::currentGametm()}, {"chain_id", chainId}, {"location", location()},
            {"actors", actorsAround(nullptr, argObject.reference, true)},
            {"dialogue", {{"speaker_rid", ReferenceResolver::toRid(player->GetFormID())}, {"speaker_name", playerName}, {"text", argText},
                             {"input_mode", argInputMode}}},
            {"routing", {{"target_mode", "direct"}, {"listener_rid", argObject.rid}, {"listener_name", argObject.name},
                            {"audience_radius_units", MAX_LISTENER_DISTANCE}, {"source", ROUTING_SOURCE}, {"reason", argReason}}}};
        // Only the player hears a private object: the actors around it stay listed for its reply, but none of them
        // keeps the line in its history, followers do not see it through the party and it opens no Rechat below.
        if (argObject.isPrivate) {
            for (auto& row : body["actors"]["present"]) {
                row["hears"] = false;
            }
            body["actors"]["companions"] = nlohmann::json::array();
        }
        // A group conversation keeps its members as the only ones who may answer; the object is never one of them,
        // so its line then opens no Rechat (beginRechat refuses a responder outside the group).
        std::map<std::string, std::uint64_t> groupRids;
        for (const auto& member : currentGroup(argSession, *player)) {
            groupRids.emplace(member.rid, member.joined);
        }
        // A private line joins no shared conversation either.
        if (ConversationRegistry::enabled() && !argObject.isPrivate) {
            if (const auto id = conversationFor(argSession, *player); !id.empty()) {
                playerConversation.rootChain = chainId;
                playerConversation.rootJoined = 0;
                playerConversation.reservedUntil = Clock::now() + std::chrono::seconds(90);
                body["conversation_id"] = id;
                body["multichat"] = true;
                body["generations"] = static_cast<int>(ServerHandshake::get().conversations().generations);
            }
        }
        if (argObject.isPrivate) {
            DialogueResults::resetRechat(false, false);
        } else {
            DialogueResults::beginRechat(body, argSession, nullptr, groupRids, std::nullopt, &argObject);
        }
        const auto repliesTicket = DialogueResults::olderRepliesTicket();
        const auto onAnswer = [listenerName = argObject.name, repliesTicket, session = argSession, chainId](const ApiResponse& argResponse) {
            // 202 of the session still played releases older replies, as for an NPC; a refusal is told, never resent.
            if (argResponse.withdrawn) {
                return;
            }
            if (argResponse.status == 202) {
                if (LoadEpoch::matches(session)) {
                    DialogueResults::releaseOlderReplies(repliesTicket);
                    spdlog::info("object_npc_request_accepted listener={} chain_id={}", listenerName, Log::shown(chainId));
                }
                return;
            }
            onRefused(argResponse, listenerName, session);
        };
        bool queued = false;
        if (argVoiceTakeId != 0) {
            queued = PushToTalk::get().postVoice(argVoiceTakeId, std::move(body), onAnswer, argSession, chainId).value_or(false);
        } else {
            SpeakerManager::get().setReadingChain(chainId);
            queued = ApiClient::get().post(REQUEST_PATH, std::move(body), onAnswer, argSession.localEpoch);
        }
        if (!queued) {
            tellPlayer("The server queue is full; try again.");
            return false;
        }
        ObjectNpcs::watchReply(argObject, argSession);
        spdlog::info("object_npc_request_queued reference={:08X} held={} chain_id={}", argObject.reference, argObject.held, Log::shown(chainId));
        ChatView::addLine(playerName, argText, "player", false, "player:" + chainId);
        if (std::string_view(argInputMode) == "standard") {
            SpeakerManager::showTypedLine(player, argText, chainId);
        }
        ChatView::setStatus("Waiting for " + argObject.name + "...");
        return true;
    }

    bool DialogueRequests::sendContinue(const std::optional<LoadSession>& argSession, const std::string& argSceneNote) {
        // Chosen like a typed line, in the session the chat was opened for, but nothing is said for the player:
        // the server writes the turn itself. Earlier automatic lines and Rechat give way to it as to a typed line.
        invalidateCompanionComment();
        CombatBark::get().invalidate("continue_speaking");
        DialogueResults::resetRechat(true, true);
        if (!argSession) {
            tellPlayer(NOT_READY_NOTICE);
            return false;
        }
        // An older server refuses the input mode, so nothing is sent until this connection reported it.
        if (!ServerHandshake::get().continueSpeakingGeneration()) {
            tellPlayer("This server cannot continue a conversation. Update the server to use Continue Speaking.");
            return false;
        }
        const char* reason = "nearest";
        auto*       listener = chooseListener(reason, true);
        if (!listener) {
            tellPlayer("Nobody is close enough to keep talking.");
            return false;
        }
        // Inject & Chat: the note's chain_id travels in argText and becomes dialogue.scene_note (see sendTo).
        const bool namesNote = !argSceneNote.empty() && ServerHandshake::get().continueSceneNoteGeneration().has_value();
        if (!argSceneNote.empty() && !namesNote) {
            spdlog::info("continue_scene_note_skipped reason=server_capability");
        }
        return sendTo(listener, reason, namesNote ? argSceneNote : std::string(), CONTINUE_INPUT_MODE, *argSession);
    }

    std::vector<DialogueRequests::DirectorSceneMember> DialogueRequests::explicitGroup(const LoadSession& argSession) {
        // Selection order is the order the scene roster keeps. A member who left is already gone.
        std::vector<DirectorSceneMember> members;
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !ActorCondition::onMainThread() || !LoadEpoch::matches(argSession)) {
            return members;
        }
        for (const auto& member : currentGroup(argSession, *player)) {
            const auto actor = member.handle.get();
            if (!actor || actor->GetFormID() != member.formId) {
                continue;
            }
            DirectorSceneMember row;
            row.formId = member.formId;
            row.nativeHandle = actor->GetHandle().native_handle();
            row.rid = member.rid;
            row.characterId = member.characterId;
            row.name = member.name;
            if (row.nativeHandle == 0 || row.rid.empty() || row.characterId <= 0) {
                continue;
            }
            members.push_back(std::move(row));
        }
        return members;
    }

    bool DialogueRequests::sendDirectorLine(const std::string& argText, const std::optional<LoadSession>& argSession) {
        if (!argSession || !ActorCondition::onMainThread() || !LoadEpoch::matches(*argSession)) {
            return false;
        }
        if (argText.empty() || argText.size() > 1000) {
            tellPlayer("Keep your Director instruction under 1,000 bytes.");
            return false;
        }
        if (DirectorSceneRequest::eligible(*argSession)) {
            invalidateCompanionComment();
            CombatBark::get().invalidate("director_scene");
            invalidateObservation();
            // An independent cast leaves the player and any other cast in progress.
            if (!ConversationRegistry::enabled()) {
                DialogueResults::resetRechat(true);
                ConfirmedTrading::get().cancelPending("director_order");
                RoomRental::get().cancelPending("director_order");
                HireCarriage::get().cancel("new_line");
                MakeFollower::get().cancel("new_line");
            }
            return DirectorSceneRequest::send(argText, *argSession);
        }
        const char* reason = "nearest";
        auto* listener = chooseListener(reason, true);
        const auto chainId = Uuid::random();
        // One listener, read on this thread before the offer. Sleep is stored on that offer only when
        // action receipts and sleep orders are the same live generation. Otherwise the offer is unchanged.
        std::optional<std::uint64_t> actionReceiptsGeneration;
        std::optional<std::uint64_t> sleepOrdersGeneration;
        if (listener) {
            actionReceiptsGeneration = ServerHandshake::get().actionReceiptsGeneration();
            if (actionReceiptsGeneration && CompanionOrders::get().canOfferSleep(*listener)) {
                sleepOrdersGeneration = ServerHandshake::get().sleepOrdersGeneration();
            }
        }
        const auto sleepOffer = actionReceiptsGeneration && sleepOrdersGeneration == actionReceiptsGeneration ? sleepOrdersGeneration : std::nullopt;
        if (!listener || !CompanionOrders::get().offer(*listener, *argSession, chainId, sleepOffer)) {
            tellPlayer("Director Mode needs an eligible companion nearby.");
            return false;
        }
        auto& orders = CompanionOrders::get();
        const auto rid = ReferenceResolver::toRid(listener->GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        if (!agent || agent->characterId <= 0 || !LoadEpoch::matches(*argSession)) {
            orders.withdrawOffer(chainId);
            return false;
        }
        invalidateCompanionComment();
        CombatBark::get().invalidate("director_line");
        invalidateObservation();
        DialogueResults::resetRechat(true, true);
        ConfirmedTrading::get().cancelPending("director_order");
        // A director line is not a room request. A grant already started on this save is rolled back.
        RoomRental::get().cancelPending("director_order");
        HireCarriage::get().cancel("new_line");
        MakeFollower::get().cancel("new_line");
        nlohmann::json body = {{"type", "dialogue.director"}, {"playthrough_id", argSession->playthroughId},
            {"session_id", argSession->sessionId}, {"chain_id", chainId}, {"gamets", SaveState::currentGamets()},
            {"gametm", ContextEvents::currentGametm()}, {"listener_rid", rid}, {"listener_character_id", agent->characterId}, {"text", argText}};
        if (ConversationRegistry::enabled()) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            const auto id = player ? conversationFor(*argSession, *player) : std::string{};
            if (id.empty()) {
                orders.withdrawOffer(chainId);
                return false;
            }
            body["multichat"] = true;
            body["generations"] = static_cast<int>(ServerHandshake::get().conversations().generations);
            body["conversation_id"] = id;
        }
        if (orders.supportsSit()) {
            body["seat_orders"] = 1;
        }
        if (sleepOffer) {
            body[ActionReceipts::CAPABILITY] = 1;
            body[CompanionOrders::SLEEP_CAPABILITY] = 1;
        }
        const auto ticket = DialogueResults::olderRepliesTicket();
        const auto onAnswer = [chainId, ticket, session = *argSession](const ApiResponse& argResponse) {
            if (!LoadEpoch::matches(session) || argResponse.withdrawn) {
                return;
            }
            if (argResponse.status == 202) {
                DialogueResults::releaseOlderReplies(ticket);
                return;
            }
            if (!CompanionOrders::get().withdrawOffer(chainId)) {
                return;
            }
            std::string problem = "The Director instruction could not be sent.";
            if (argResponse.status == 404) {
                problem = "Update the server to use Director Mode.";
            } else if (argResponse.status == 409 && argResponse.body.is_object()) {
                const auto error = argResponse.body.find("error");
                if (error != argResponse.body.end() && error->is_string()) {
                    problem = Text::limit(error->get<std::string>(), 200);
                }
            }
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, [session, problem = std::move(problem)]() {
                    if (LoadEpoch::matches(session)) {
                        tellPlayer(problem);
                    }
                });
            }
        };
        // The worker rechecks the two flags on the body already queued. A changed generation removes
        // both and leaves seat_orders and the rest of the Director request as they were.
        ApiClient::PrepareBody recheckSleep;
        if (sleepOffer) {
            recheckSleep = [actionReceiptsGeneration, sleepOrdersGeneration](nlohmann::json& argBody) {
                if (ServerHandshake::get().actionReceiptsGeneration() != actionReceiptsGeneration ||
                    ServerHandshake::get().sleepOrdersGeneration() != sleepOrdersGeneration) {
                    argBody.erase(ActionReceipts::CAPABILITY);
                    argBody.erase(CompanionOrders::SLEEP_CAPABILITY);
                }
            };
        }
        if (ApiClient::get().post("/api/v1/dialogue/director", std::move(body), onAnswer, argSession->localEpoch, {}, std::move(recheckSleep))) {
            return true;
        }
        orders.withdrawOffer(chainId);
        tellPlayer("The server queue is full. Try Direct again.");
        return false;
    }

    bool DialogueRequests::sendDirectorNote(const std::string& argText, const LoadSession& argSession, DirectorNoteSettled argOnSettled,
        std::string& argProblem, std::string* argNoteId) {
        // A scene note belongs to the game it was written in, and is checked here before anything is queued.
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession)) {
            argProblem = "The game changed since the chat opened.";
            return false;
        }
        if (argText.empty() || argText.size() > MAX_DIRECTOR_NOTE_BYTES) {
            argProblem = "Scene note is too long. Shorten it.";
            return false;
        }
        if (!argOnSettled) {
            argProblem = "The scene note could not be sent.";
            return false;
        }
        const auto connection = ServerHandshake::get().directorSceneNotesGeneration();
        if (!connection) {
            argProblem = "The server has not confirmed scene note support.";
            return false;
        }
        const auto noteId = Uuid::random();
        nlohmann::json body = {{"type", DIRECTOR_NOTE_TYPE}, {"playthrough_id", argSession.playthroughId},
            {"session_id", argSession.sessionId}, {"chain_id", noteId}, {"text", argText}};

        // The answer arrives on the API worker. Only a 2xx answer counts as posted; an answer that never
        // clearly arrived is reported as unconfirmed, so the page never claims success it cannot know.
        const auto onAnswer = [session = argSession, onSettled = std::move(argOnSettled)](const ApiResponse& argResponse) {
            std::string outcome = "unconfirmed";
            std::string message;
            if (argResponse.withdrawn) {
                outcome = "not_sent";
                message = "The game or server connection changed before the note was sent.";
            } else if (argResponse.status >= 200 && argResponse.status < 300) {
                outcome = "posted";
            } else if (argResponse.status == 404) {
                outcome = "unavailable";
                message = "Update the server to use scene notes.";
            } else if (argResponse.status >= 400 && argResponse.status < 500) {
                outcome = "refused";
                if (argResponse.body.is_object()) {
                    const auto error = argResponse.body.find("error");
                    if (error != argResponse.body.end() && error->is_string()) {
                        message = Text::limit(error->get<std::string>(), 200);
                    }
                }
            }
            spdlog::info("director_note_answer status={} outcome={} connected={}", argResponse.status, outcome, argResponse.connected);
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                spdlog::warn("director_note_answer_dropped reason=no_task_interface");
                return;
            }
            GameTask::add(tasks, [session, onSettled, outcome = std::move(outcome), message = std::move(message)]() {
                // A note of a game no longer played is settled quietly, so the new game hears nothing of it.
                if (LoadEpoch::matches(session)) {
                    onSettled(outcome, message);
                } else {
                    onSettled("other_game", std::string());
                }
            });
        };
        const auto canSend = [connection]() {
            return ServerHandshake::get().directorSceneNotesGeneration() == connection;
        };
        if (!ApiClient::get().post(DIRECTOR_NOTE_PATH, std::move(body), onAnswer, argSession.localEpoch, canSend)) {
            argProblem = "The server queue is full. Try posting the scene note again.";
            return false;
        }
        spdlog::info("director_note_queued bytes={}", argText.size());
        if (argNoteId) {
            *argNoteId = noteId;
        }
        return true;
    }

    std::optional<DialogueTarget> DialogueRequests::prepareTarget(std::string& argProblem, bool argPinListener, bool argGroup, bool argObjects, bool argPushToTalk) {
        // Same choice and wording as a typed line, kept with the session it was made in.
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session) {
            argProblem = NOT_READY_NOTICE;
            return std::nullopt;
        }
        DialogueTarget target;
        if (argPinListener && argObjects && Config::get().vr) {
            target.heldAtStart = TakeHeldItem::captureHeldItem();
        }
        // A spoken line goes to an object NPC under the crosshair or held, outside the chat, before any actor.
        const auto selected = argObjects ? selectedObject() : std::nullopt;
        const auto aimedObject = argObjects ? ObjectNpcs::addressed(nullptr, !selected && !chosenActor(hearingRange())) : std::nullopt;
        if (const auto object = aimedObject ? aimedObject : selected) {
            target.listenerId = object->reference;
            target.listenerName = object->name;
            target.objectRid = object->rid;
            target.reason = aimedObject ? "crosshair" : "chosen";
            target.session = *session;
            return target;
        }
        auto*          listener = chooseListener(target.reason, argGroup, argObjects, argPushToTalk || !argPinListener);
        // Only when no actor can answer does the nearest object NPC within hearing take the spoken line.
        if (!listener && argObjects) {
            if (const auto object = nearestObject(*session)) {
                target.listenerId = object->reference;
                target.listenerName = object->name;
                target.objectRid = object->rid;
                target.reason = "nearest";
                target.session = *session;
                return target;
            }
        }
        if (!listener) {
            argProblem = "Nobody is close enough to hear you.";
            return std::nullopt;
        }
        target.listenerId = listener->GetFormID();
        if (argPinListener) {
            target.listenerHandle = RE::ActorHandle(listener);
            if (!target.listenerHandle) {
                argProblem = "Nobody is close enough to hear you.";
                return std::nullopt;
            }
        }
        target.listenerName = Text::from(listener->GetDisplayFullName());
        target.session = *session;
        // Keep the membership check for open mic and untargeted lines. A deliberate address goes directly to the NPC.
        if (auto* player = RE::PlayerCharacter::GetSingleton(); argGroup && player && ((!argPushToTalk && argPinListener) || !targetedReason(target.reason))) {
            target.groupJoined = groupJoinOf(listener, *session, *player);
            if (target.groupJoined && Config::get().vr) {
                target.otherListeners = playerConversation.group.size() - 1;
            }
        }
        return target;
    }

    bool DialogueRequests::sendPlayerLine(const std::string& argText, const DialogueTarget& argTarget, std::uint64_t argTakeId, bool argOpenMic,
        bool argTargetResolved) {
        if (!ActorCondition::onMainThread() || argTakeId == 0 || !PushToTalk::get().isCurrent(argTakeId)) {
            return true;
        }
        // The session and the NPC must still be the ones chosen when the player started speaking. The
        // stored session is compared with the ready one (epoch and session_id), never replaced by it.
        if (!LoadEpoch::matches(argTarget.session)) {
            spdlog::info("dialogue_request_dropped reason=load_changed listener={:08X} epoch={}", argTarget.listenerId, argTarget.session.localEpoch);
            return false;
        }
        if (!argTargetResolved && !argOpenMic && argTarget.objectRid.empty()) {
            if (auto named = namedListener(argText, argTarget.session)) {
                const auto actor = named->handle.get();
                if (!actor) {
                    return false;
                }
                return sendTo(actor.get(), "chosen", argText, "voice", argTarget.session, argTakeId, argTarget.heldAtStart);
            }
        }
        // An object NPC must still be the same reference within hearing or held; looking away does not matter. An object
        // picked only as the nearest fallback never answers inside a group conversation started since the take began.
        if (!argTarget.objectRid.empty()) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (!player || (std::string_view(argTarget.reason) == "nearest" && !currentGroup(argTarget.session, *player).empty())) {
                spdlog::info("dialogue_request_dropped reason=group_started listener={:08X}", argTarget.listenerId);
                return false;
            }
            for (const auto& object : objectChoices()) {
                if (object.rid == argTarget.objectRid && object.reference == argTarget.listenerId) {
                    sendToObject(object, argText, argTarget.reason, "voice", argTarget.session, argTakeId);
                    return true;
                }
            }
            spdlog::info("dialogue_request_dropped reason=object_unavailable listener={:08X}", argTarget.listenerId);
            return false;
        }
        const bool aimed = !argOpenMic && std::string_view(argTarget.reason) == "crosshair";
        const auto listener = argTarget.listenerHandle.get();
        if (!listener || listener->GetFormID() != argTarget.listenerId ||
            RE::TESForm::LookupByID<RE::Actor>(argTarget.listenerId) != listener.get() || listener->IsDeleted() || listener->IsDisabled() ||
            !canAnswer(listener.get()) || distanceToPlayer(listener.get()) > (aimed ? hearingRange() : MAX_LISTENER_DISTANCE)) {
            spdlog::info("dialogue_request_dropped reason=listener_unavailable listener={:08X}", argTarget.listenerId);
            return false;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player) {
            return false;
        }
        // An aimed or picked NPC is spoken to directly, group or not. A listener chosen from the group must still be the
        // member of that very joining; one chosen without a group is refused if a group chosen since leaves it out.
        const auto rid = ReferenceResolver::toRid(argTarget.listenerId);
        if (!argOpenMic && targetedReason(argTarget.reason)) {
            spdlog::info("dialogue_target listener={:08X} reason={} direct=true", argTarget.listenerId, argTarget.reason);
        } else if (argTarget.groupJoined != 0 ? !isGroupMember(rid, argTarget.groupJoined)
                                       : !currentGroup(argTarget.session, *player).empty() &&
                                             groupJoinOf(listener.get(), argTarget.session, *player) == 0) {
            spdlog::info("dialogue_request_dropped reason=group_member_unavailable listener={:08X} joined={}", argTarget.listenerId,
                argTarget.groupJoined);
            return false;
        }
        // A full queue is already told in the chat by sendTo; false here would wrongly say the NPC can
        // no longer hear the player, so the voice path keeps returning true.
        if (sendTo(listener.get(), argTarget.reason, argText, "voice", argTarget.session, argTakeId, argTarget.heldAtStart, argOpenMic) &&
            Config::get().vr && Config::get().vrTargetMode == 4 && !argTarget.groupJoined) {
            // Only an accepted line establishes focus. The conversation owns load, connection and cell expiry.
            if (auto* conversation = liveConversation(argTarget.session, *player)) {
                conversation->voiceFocus = listener->GetHandle();
                conversation->focusId = argTarget.listenerId;
            }
        }
        return true;
    }

    std::optional<DialogueRequests::SpeechCandidate> DialogueRequests::idleSpeaker(RE::Actor* argActor, const LoadSession& argSession) {
        // The same eligibility and identity a group member needs, so an idle line never names an NPC that
        // actors.present would leave out. The form must still resolve to this exact actor.
        auto member = groupCandidate(argActor, argSession);
        if (!member || RE::TESForm::LookupByID<RE::Actor>(member->formId) != argActor || !SpeakerEligibility::mayVolunteer(*argActor)) {
            return std::nullopt;
        }
        return SpeechCandidate{member->formId, member->handle, 0, std::move(member->registration), member->characterId, std::move(member->name),
            distanceToPlayer(argActor)};
    }

    std::vector<DialogueRequests::SpeechCandidate> DialogueRequests::speechCandidates(const DialogueTarget& argOrigin) {
        auto* player = RE::PlayerCharacter::GetSingleton();
        const bool targeted = targetedReason(argOrigin.reason);
        if (!player || !LoadEpoch::matches(argOrigin.session) || (!argOrigin.objectRid.empty() && targeted)) {
            return {};
        }
        const auto& group = currentGroup(argOrigin.session, *player);
        if (argOrigin.groupJoined != 0) {
            if (group.empty() || !isGroupMember(ReferenceResolver::toRid(argOrigin.listenerId), argOrigin.groupJoined)) {
                return {};
            }
        } else if (!targeted && !group.empty()) {
            return {};
        }

        constexpr std::size_t MAX_CANDIDATES = 8;
        struct RankedCandidate {
            SpeechCandidate candidate;
            bool isOrigin = false;
            bool isTeammate = false;
        };
        std::vector<RankedCandidate> ranked;
        const auto hasId = [&](RE::FormID argId) {
            return std::ranges::any_of(ranked, [argId](const RankedCandidate& argEntry) { return argEntry.candidate.formId == argId; });
        };
        const auto add = [&](RE::Actor* argActor, std::uint64_t argJoined, bool argAllowOrigin) {
            // Non-aimed sleepers are not offered; an explicitly aimed origin stays eligible so it can fall back cleanly.
            if (!argActor || argActor->IsDeleted() || argActor->IsDisabled()) {
                return;
            }
            const bool isOrigin = argAllowOrigin && argActor->GetFormID() == argOrigin.listenerId;
            if (isOrigin ? !canAnswer(argActor) : (!canListen(argActor) || !SpeakerEligibility::awake(*argActor))) {
                return;
            }
            const float limit = isOrigin ? std::max(MAX_LISTENER_DISTANCE, hearingRange()) : MAX_LISTENER_DISTANCE;
            const auto distance = distanceToPlayer(argActor);
            if (!(distance <= limit)) {
                return;
            }
            const auto id = argActor->GetFormID();
            if (RE::TESForm::LookupByID<RE::Actor>(id) != argActor || hasId(id)) {
                return;
            }
            RE::ActorHandle handle(argActor);
            if (!handle) {
                return;
            }
            const auto readiness = NpcRegistration::readiness(argActor);
            const bool ready = readiness.ready && LoadEpoch::matches(readiness.session);
            if (!ready && !isOrigin) {
                return;
            }
            ranked.push_back({SpeechCandidate{id, handle, argJoined, ready ? readiness.requestId : std::string{},
                ready ? readiness.characterId : 0, Text::limit(Text::from(argActor->GetDisplayFullName()), 96), distance},
                isOrigin, argActor->IsPlayerTeammate()});
        };
        if (argOrigin.groupJoined != 0) {
            // The group roster stays below the candidate cap.
            for (const auto& member : group) {
                add(member.handle.get().get(), member.joined, targeted);
            }
        } else if (auto* processes = RE::ProcessLists::GetSingleton()) {
            for (const auto& handle : processes->highActorHandles) {
                add(handle.get().get(), 0, targeted);
            }
            // Keep an aimed actor in the offered set even when unregistered or reached by shout range.
            if (targeted && argOrigin.objectRid.empty() && !hasId(argOrigin.listenerId)) {
                add(argOrigin.listenerHandle.get().get(), 0, true);
            }
            if (ranked.size() > MAX_CANDIDATES) {
                // In crowds keep the aimed actor and followers ahead of distant bystanders, then trim to the cap.
                std::sort(ranked.begin(), ranked.end(), [](const RankedCandidate& argLeft, const RankedCandidate& argRight) {
                    if (argLeft.isOrigin != argRight.isOrigin) {
                        return argLeft.isOrigin;
                    }
                    if (argLeft.isTeammate != argRight.isTeammate) {
                        return argLeft.isTeammate;
                    }
                    return argLeft.candidate.distance < argRight.candidate.distance;
                });
                ranked.resize(MAX_CANDIDATES);
            }
            std::sort(ranked.begin(), ranked.end(), [](const RankedCandidate& argLeft, const RankedCandidate& argRight) {
                return argLeft.candidate.distance < argRight.candidate.distance;
            });
        }
        std::vector<SpeechCandidate> candidates;
        candidates.reserve(MAX_CANDIDATES);
        for (auto& entry : ranked) {
            candidates.push_back(std::move(entry.candidate));
        }
        if (argOrigin.groupJoined == 0 && group.empty()) {
            // Object NPCs within hearing, or held, take the places the actors left, so the player can name one. They
            // are never group members, so a group conversation offers none.
            for (const auto& object : ObjectNpcs::around(MAX_LISTENER_DISTANCE)) {
                if (candidates.size() >= MAX_CANDIDATES) {
                    break;
                }
                const auto agent = AgentRegistry::get().find(object.rid);
                if (agent && agent->active && agent->state == Agent::State::MANAGED && agent->characterId > 0 &&
                    agent->sessionId == argOrigin.session.sessionId && !agent->requestId.empty()) {
                    candidates.push_back({object.reference, {}, 0, agent->requestId, agent->characterId, Text::limit(object.name, 96),
                        object.distance, true});
                }
            }
        }
        return candidates;
    }

    std::optional<DialogueTarget> DialogueRequests::resolveSpeechTarget(const DialogueTarget& argOrigin,
        const std::vector<SpeechCandidate>& argCandidates, const std::string& argSelected) {
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !LoadEpoch::matches(argOrigin.session)) {
            return std::nullopt;
        }
        const bool targeted = targetedReason(argOrigin.reason);
        const auto& group = currentGroup(argOrigin.session, *player);
        if (argOrigin.groupJoined == 0 && !targeted && !group.empty()) {
            return std::nullopt;
        }

        std::optional<DialogueTarget> nearest;
        auto nearestDistance = MAX_LISTENER_DISTANCE;
        // An object NPC answers when it is the one named, or, the nearest one, when no actor is left to fall back to.
        std::optional<DialogueTarget> objectFallback;
        auto objectFallbackDistance = MAX_LISTENER_DISTANCE;
        std::vector<ObjectNpcPresence> objects;
        if (std::ranges::any_of(argCandidates, &SpeechCandidate::object)) {
            objects = ObjectNpcs::around(MAX_LISTENER_DISTANCE);
        }
        for (const auto& candidate : argCandidates) {
            if (candidate.object) {
                const auto rid = ReferenceResolver::toRid(candidate.formId);
                const auto object = std::ranges::find(objects, rid, &ObjectNpcPresence::rid);
                const auto agent = AgentRegistry::get().find(rid);
                if (object == objects.end() || object->reference != candidate.formId || !agent || !agent->active ||
                    agent->state != Agent::State::MANAGED || agent->requestId != candidate.registration ||
                    agent->characterId != candidate.characterId) {
                    continue;
                }
                auto target = argOrigin;
                target.listenerId = candidate.formId;
                target.listenerHandle = {};
                target.listenerName = object->name;
                target.objectRid = rid;
                target.groupJoined = 0;
                target.otherListeners = 0;
                if (rid == argSelected) {
                    target.reason = "chosen";
                    return target;
                }
                if (!objectFallback || object->distance < objectFallbackDistance) {
                    objectFallbackDistance = object->distance;
                    objectFallback = std::move(target);
                }
                continue;
            }
            const bool isOrigin = targeted && candidate.formId == argOrigin.listenerId;
            const auto actor = candidate.handle.get();
            if (!actor || actor->GetFormID() != candidate.formId ||
                RE::TESForm::LookupByID<RE::Actor>(candidate.formId) != actor.get() ||
                actor->IsDeleted() || actor->IsDisabled() ||
                (isOrigin ? !canAnswer(actor.get()) : (!canListen(actor.get()) || !SpeakerEligibility::awake(*actor)))) {
                continue;
            }
            const auto distance = distanceToPlayer(actor.get());
            const float limit = isOrigin ? std::max(MAX_LISTENER_DISTANCE, hearingRange()) : MAX_LISTENER_DISTANCE;
            if (!(distance <= limit) ||
                (candidate.joined != 0 && groupJoinOf(actor.get(), argOrigin.session, *player) != candidate.joined)) {
                continue;
            }
            if (candidate.registration.empty()) {
                if (!isOrigin) {
                    continue;
                }
                if (ReferenceResolver::toRid(candidate.formId) == argSelected) {
                    return argOrigin;
                }
                continue;
            }
            const auto readiness = NpcRegistration::readiness(actor.get());
            if (!readiness.ready || !LoadEpoch::matches(readiness.session) ||
                readiness.requestId != candidate.registration || readiness.characterId != candidate.characterId) {
                continue;
            }
            auto target = argOrigin;
            // The origin may have been an object NPC fallback; an actor target never carries its rid.
            target.objectRid.clear();
            target.listenerId = candidate.formId;
            target.listenerHandle = candidate.handle;
            target.listenerName = candidate.name;
            target.groupJoined = candidate.joined;
            // The NPC the player named is spoken to directly, like one aimed at. Inside the player's group the line stays
            // a group line, so the group keeps hearing it.
            if (ReferenceResolver::toRid(candidate.formId) == argSelected) {
                if (isOrigin) {
                    return argOrigin;
                }
                if (candidate.joined == 0) {
                    target.reason = "chosen";
                    target.otherListeners = 0;
                } else {
                    target.reason = "nearest";
                }
                return target;
            }
            if (distance < nearestDistance || (!nearest && distance <= nearestDistance)) {
                nearestDistance = distance;
                nearest = std::move(target);
            }
        }
        // When nobody was named, an aimed or chosen target stays priority #2 ahead of the nearest fallback.
        if (targeted) {
            return argOrigin;
        }
        if (argOrigin.groupJoined == 0) {
            // Ordinary voice retains the existing nearest scan on fallback.
            auto* actor = nearestListener();
            if (actor && !actor->IsDeleted() && !actor->IsDisabled()) {
                auto target = argOrigin;
                target.objectRid.clear();
                target.listenerId = actor->GetFormID();
                target.listenerHandle = RE::ActorHandle(actor);
                target.listenerName = Text::from(actor->GetDisplayFullName());
                if (target.listenerHandle) {
                    return target;
                }
            }
        }
        return nearest ? nearest : objectFallback;
    }

    bool DialogueRequests::sendScene(const DialogueTarget& argTarget, const std::string& argDescription) {
        auto* listener = RE::TESForm::LookupByID<RE::Actor>(argTarget.listenerId);
        // A target that carries a pinned actor is only served while that very actor still owns the
        // form; one that cannot be resolved is refused. A target without a pin is found by its form.
        const auto pinned = argTarget.listenerHandle.get();
        if (argTarget.listenerHandle && (!pinned || pinned.get() != listener)) {
            spdlog::info("dialogue_request_dropped reason=listener_replaced listener={:08X}", argTarget.listenerId);
            return false;
        }
        return LoadEpoch::matches(argTarget.session) && canAnswer(listener) && distanceToPlayer(listener) <= MAX_LISTENER_DISTANCE &&
               sendTo(listener, argTarget.reason, argDescription, "soulgaze", argTarget.session);
    }

    bool DialogueRequests::sendBookSummary(const std::string& argBookRid) {
        // Chosen like a typed line, in the session being played now; the book menu pauses the game, so
        // the player cannot have moved since the book was opened.
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (argBookRid.empty() || !session) {
            tellPlayer(NOT_READY_NOTICE);
            RE::SendHUDMessage::ShowHUDMessage(NOT_READY_NOTICE, nullptr, false);
            return false;
        }
        const char* reason = "nearest";
        auto*       listener = chooseListener(reason);
        if (!listener) {
            RE::SendHUDMessage::ShowHUDMessage("Nobody is close enough to summarize this book.", nullptr, false);
            return false;
        }
        if (!sendTo(listener, reason, argBookRid, BOOK_SUMMARY_INPUT_MODE, *session)) {
            return false;
        }
        const auto notice = Text::from(listener->GetDisplayFullName()) + " will summarize this book.";
        RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
        return true;
    }

    // Reads the listener's live bounty and offers forgive, add, pay and arrest from that read.
    // The same helper serves a direct player line and a fresh add-bounty comment. Pay comments do not call it.
    static void attachGuardOffer(nlohmann::json& body, RE::Actor* argListener, RE::FormID argListenerId, const LoadSession& argSession,
        const std::string& argChainId, std::int64_t argGamets, std::int64_t argGametm, RE::Actor* argPlayer,
        std::optional<std::uint64_t> argForgive, std::optional<std::uint64_t> argAdd, std::optional<std::uint64_t> argPay,
        std::optional<std::uint64_t> argArrest) {
        if (LoadEpoch::matches(argSession)) {
            if (const auto bounty = GuardBounty::read(argListener, argListenerId)) {
                nlohmann::json snapshot = {{"is_guard", true}, {"player_rid", body["dialogue"]["speaker_rid"]},
                    {"owner_rid", body["routing"]["listener_rid"]}, {"session_id", argSession.sessionId},
                    {"chain_id", argChainId}, {"gamets", argGamets}, {"gametm", argGametm}, {"total", nullptr}};
                RE::FormID factionId = 0;
                std::string factionPlugin;
                std::int32_t knownTotal = 0;
                if (bounty->factionId != 0) {
                    const auto plugin = ReferenceResolver::owningPlugin(bounty->factionId);
                    if (!plugin.empty() && plugin.size() <= 255) {
                        try {
                            // Invalid plugin text cannot establish the faction's provenance.
                            (void)nlohmann::json(plugin).dump();
                            snapshot["faction_rid"] = ReferenceResolver::toRid(bounty->factionId);
                            snapshot["faction_plugin"] = plugin;
                            if (bounty->total) {
                                snapshot["total"] = *bounty->total;
                            }
                            factionId = bounty->factionId;
                            factionPlugin = plugin;
                            if (bounty->total && *bounty->total > 0) {
                                knownTotal = *bounty->total;
                            }
                        } catch (const nlohmann::json::type_error&) {
                            // Send the explicit unknown reading without faction provenance.
                        }
                    }
                }
                body["guard_bounty"] = std::move(snapshot);
                // The flag uses this same read.
                // offer() reads the live faction again and keeps the flag only when it still matches.
                const auto playerHandle = argPlayer->GetHandle().native_handle();
                if (knownTotal > 0 && factionId != 0 && argForgive &&
                    ForgiveCrime::get().offer(*argListener, argSession, argChainId, *argForgive, factionId, factionPlugin, knownTotal, playerHandle)) {
                    body[ForgiveCrime::CAPABILITY] = 1;
                }
                const auto observedTotal = bounty->total;
                if (observedTotal && factionId != 0 && argAdd &&
                    AddBounty::get().offer(*argListener, argSession, argChainId, *argAdd, factionId, factionPlugin, *observedTotal, playerHandle)) {
                    body[AddBounty::CAPABILITY] = 1;
                }
                if (knownTotal > 0 && factionId != 0 && argPay &&
                    PayBounty::get().offer(*argListener, argSession, argChainId, *argPay, factionId, factionPlugin, knownTotal, playerHandle)) {
                    body[PayBounty::CAPABILITY] = 1;
                }
                if (observedTotal && factionId != 0 && argArrest &&
                    ArrestPlayer::get().offer(*argListener, argSession, argChainId, *argArrest, factionId, factionPlugin, *observedTotal,
                        playerHandle)) {
                    body[ArrestPlayer::CAPABILITY] = 1;
                }
            }
        }
        ForgiveCrime::get().noteDirectLine(argChainId, body.contains(ForgiveCrime::CAPABILITY) ? argForgive : std::nullopt);
        AddBounty::get().noteDirectLine(argChainId, body.contains(AddBounty::CAPABILITY) ? argAdd : std::nullopt);
        PayBounty::get().noteDirectLine(argChainId, body.contains(PayBounty::CAPABILITY) ? argPay : std::nullopt);
        ArrestPlayer::get().noteDirectLine(argChainId, body.contains(ArrestPlayer::CAPABILITY) ? argArrest : std::nullopt);
    }

    bool DialogueRequests::sendActionResult(RE::Actor* argNpc, const std::string& argObservation, std::int64_t argActionMessageId,
        const LoadSession& argSession, std::string_view argActionChain, bool argReadInventory,
        std::optional<nlohmann::json> argInventoryObservation, std::optional<std::uint64_t> argInventoryDetailGeneration,
        bool argFreshGuardOffer, bool argKeepSpeechOrder) {
        if (argActionMessageId <= 0 || argObservation.empty() || !LoadEpoch::matches(argSession)) {
            return false;
        }
        if (!canAnswer(argNpc) || distanceToPlayer(argNpc) > MAX_LISTENER_DISTANCE) {
            spdlog::info("dialogue_action_result_dropped message_id={} reason=npc_cannot_answer distance={:.0f}", argActionMessageId, distanceToPlayer(argNpc));
            return false;
        }
        return sendTo(argNpc, "action", argObservation, DialogueActions::RESULT_INPUT_MODE, argSession, 0, std::nullopt, false, argActionMessageId, argActionChain,
            argReadInventory, std::move(argInventoryObservation), argInventoryDetailGeneration, argFreshGuardOffer, argKeepSpeechOrder);
    }

    void DialogueRequests::armBountyFollowUp(const ActionReceipt& argReceipt, RE::FormID argActorId, std::uint32_t argNativeHandle,
        std::uint64_t argConnection, std::uint64_t argStopGeneration, bool argPay, const char* argReason) {
        // The receipt is posted either way. The comment is armed only for the applied bounty reason.
        const bool add = !argPay && argReason && std::string_view(argReason) == "bounty_added" && argReceipt.action == AddBounty::ACTION;
        const bool pay = argPay && argReason && std::string_view(argReason) == "bounty_paid" && argReceipt.action == PayBounty::ACTION;
        if (!add && !pay) {
            ActionReceipts::get().report(argReceipt, ActionReceipts::Outcome::APPLIED, argReason);
            return;
        }
        const auto reason = std::string(argReason);
        auto sent = std::make_shared<std::atomic<bool>>(false);
        ActionReceipts::get().report(argReceipt, ActionReceipts::Outcome::APPLIED, argReason,
            [receipt = argReceipt, argActorId, argNativeHandle, argConnection, argStopGeneration, argPay, reason, sent]() {
                // One comment for this answer. A second task, or a task whose guard has changed, does not send.
                if (sent->exchange(true)) {
                    spdlog::info("bounty_follow_up_dropped message_id={} reason=duplicate", receipt.messageId);
                    return;
                }
                if (!ActionReceipts::get().current(receipt) || !LoadEpoch::matches(receipt.session) || receipt.messageId <= 0 ||
                    receipt.chainId.empty()) {
                    spdlog::info("bounty_follow_up_dropped message_id={} reason=load_or_message", receipt.messageId);
                    return;
                }
                const auto generation = argPay ? ServerHandshake::get().payBountyGeneration() : ServerHandshake::get().addBountyGeneration();
                if (argConnection == 0 || !generation || *generation != argConnection) {
                    spdlog::info("bounty_follow_up_dropped message_id={} reason=connection", receipt.messageId);
                    return;
                }
                if (SpeakerManager::get().currentStopGeneration() != argStopGeneration) {
                    spdlog::info("bounty_follow_up_dropped message_id={} reason=speech_stopped", receipt.messageId);
                    return;
                }
                auto* actor = RE::TESForm::LookupByID<RE::Actor>(argActorId);
                if (!actor || actor->IsDeleted() || argNativeHandle == 0 || actor->GetHandle().native_handle() != argNativeHandle ||
                    actor->GetFormID() != argActorId) {
                    spdlog::info("bounty_follow_up_dropped message_id={} reason=guard_handle", receipt.messageId);
                    return;
                }
                const bool queued = sendActionResult(actor, reason, receipt.messageId, receipt.session, receipt.chainId, false, std::nullopt,
                    std::nullopt, !argPay, true);
                if (!queued) {
                    spdlog::info("bounty_follow_up_dropped message_id={} reason=not_queued", receipt.messageId);
                }
            });
    }

    nlohmann::json DialogueRequests::checkInventoryDetail(const InventorySnapshot& argSnapshot, bool argGoldKnown) {
        // The named-stack reader already ordered these. This only applies the wire limits.
        std::vector<InventoryDetail::Stack> stacks;
        stacks.reserve(argSnapshot.items.size());
        for (const auto& item : argSnapshot.items) {
            stacks.push_back(InventoryDetail::Stack{item.name, item.formId, item.count, item.equipped});
        }
        const auto gold = argGoldKnown && argSnapshot.gold >= 0 ? std::optional<std::int32_t>(argSnapshot.gold) : std::nullopt;
        auto       observation = InventoryDetail::build(stacks, gold, argSnapshot.truncated);
        const bool goldKnown = observation["gold"].is_number_integer();
        spdlog::info("check_inventory_detail_built items={} truncated={} gold_known={} bytes={}", observation["items"].size(),
            observation["truncated"].get<bool>(), goldKnown, compactSize(observation));
        return observation;
    }

    bool DialogueRequests::sendTo(RE::Actor* argListener, const char* argReason, const std::string& argText, const char* argInputMode,
        const LoadSession& argSession, std::uint64_t argVoiceTakeId, std::optional<RE::ObjectRefHandle> argHeldAtStart, bool argOpenMic,
        std::int64_t argActionMessageId, std::string_view argActionChain, bool argReadInventory,
        std::optional<nlohmann::json> argInventoryObservation, std::optional<std::uint64_t> argInventoryDetailGeneration, bool argFreshGuardOffer,
        bool argKeepSpeechOrder, const PluginTurnLine* argPluginTurn) {
        if (!argKeepSpeechOrder && !argPluginTurn) {
            DirectorSceneRequest::yieldSharedQueue();
        }
        if (ConversationRegistry::enabled() && DirectorSceneRequest::reservedForScene(ReferenceResolver::toRid(argListener->GetFormID()))) {
            tellPlayer("This NPC is busy in a scene right now.");
            return false;
        }
        // A comment whose chain has moved on must not cancel another observation, retire a companion
        // comment, or record an offer. The chain and its epoch stay as they are.
        if (argKeepSpeechOrder && !SpeakerManager::get().retainReadingChain(std::string(argActionChain))) {
            spdlog::info("bounty_follow_up_dropped message_id={} reason=speech_order", argActionMessageId);
            return false;
        }
        const auto observationTicket = invalidateObservation();
        invalidateCompanionComment();
        // A new player line ends any vanilla quest decision still in flight for an earlier reply.
        VanillaQuestDialogue::get().invalidate("new_request");
        // The request is queued after the npc.add for the listener, so the server knows them both.
        // argSession is the session the caller checked; it is not read again here. The world fields
        // are sampled now, on the game thread, within that session.
        auto*      player = RE::PlayerCharacter::GetSingleton();
        const auto playerName = Text::from(player->GetDisplayFullName());
        const auto listenerName = Text::from(argListener->GetDisplayFullName());
        const auto listenerRef = argListener->GetFormID();
        NpcRegistration::registerActor(argListener);
        // Every player line starts a new chain: the NPC replies, and later rechat lines between NPCs
        // (player -> NPC1 -> NPC2 -> NPC1...), share it. A bound surroundings result answers that chain.
        const auto chainId = argActionChain.empty() ? Uuid::random() : std::string(argActionChain);
        // Read once, so the condition snapshot carries exactly the request's game times.
        const auto gamets = SaveState::currentGamets();
        const auto gametm = ContextEvents::currentGametm();

        const std::string_view inputMode(argInputMode);
        const bool directPlayerLine = inputMode == "standard" || inputMode == "voice";
        // A direct line to an NPC aimed at or picked; it never joins or extends the player's group.
        const bool targeted = directPlayerLine && !argPluginTurn && !argOpenMic && targetedReason(argReason);
        // An NPC talking with others nearby answers a spoken line, or a typed one aimed at it, which takes it out of that
        // conversation.
        const bool addressesBackground = targeted || (inputMode == "voice" && !argPluginTurn);
        if (ConversationRegistry::enabled() && ActorCondition::onMainThread()) {
            for (std::size_t slot = 0; slot < sampling.background.size(); ++slot) {
                auto& nearby = sampling.background[slot];
                if (std::ranges::find(nearby.group, listenerRef, &GroupMember::formId) == nearby.group.end()) {
                    continue;
                }
                if (!addressesBackground) {
                    tellPlayer("Aim at this NPC to talk to them.");
                    return false;
                }
                spdlog::info("background_ended reason=player_address conversation_id={} listener={:08X}", nearby.id, listenerRef);
                ConversationRegistry::maintainBackground(nearby, slot + 1, false);
                nearby = {};
                sampling.nextStart = Clock::now() + std::chrono::seconds(ServerHandshake::get().conversations().delay);
                break;
            }
        }
        // An add-bounty comment may carry a fresh guard offer. A pay comment and every other observation do not.
        const bool freshGuardOffer = argFreshGuardOffer && inputMode == DialogueActions::RESULT_INPUT_MODE;
        const bool guardLine = directPlayerLine || freshGuardOffer;
        // Levels are read only while the current server has confirmed it accepts them; an older
        // server would keep the unknown field. The same answer is checked again just before sending.
        const auto powerGeneration = directPlayerLine ? ServerHandshake::get().actorPowerObservationGeneration() : std::nullopt;
        const auto observerLevel = powerGeneration && LoadEpoch::matches(argSession) ?
            ActorCondition::readLevel(argListener) : std::nullopt;
        auto powerTargets = nlohmann::json::array();
        // Equipped gear of other present NPCs is read only for a direct line of the session still played,
        // and only while the current server has confirmed nearby_equipped_items, checked again before sending.
        const auto equipmentGeneration = directPlayerLine ? ServerHandshake::get().nearbyEquippedItemsGeneration() : std::nullopt;
        const bool readEquipment = equipmentGeneration && ActorCondition::onMainThread() && LoadEpoch::matches(argSession);
        auto equipmentTargets = nlohmann::json::array();
        // Allowlisted faction membership of other present NPCs, only for that same direct line, and
        // only while the current server has confirmed nearby_actor_factions. Checked again before sending.
        const auto factionGeneration = directPlayerLine ? ServerHandshake::get().nearbyActorFactionsGeneration() : std::nullopt;
        const bool readFactions = factionGeneration && ActorCondition::onMainThread() && LoadEpoch::matches(argSession);
        auto factionTargets = nlohmann::json::array();
        // A typed or spoken line asks for narration parts from a server that advertises them. The receipt
        // flag and checkpoint are sent only when both capabilities return the same generation.
        const auto narrationPartsGeneration = directPlayerLine ? ServerHandshake::get().inlineNarrationPartsGeneration() : std::nullopt;
        const auto narrationReceiptsGeneration = directPlayerLine ? ServerHandshake::get().inlineNarrationPartReceiptsGeneration() : std::nullopt;
        const bool narrationV2 = narrationPartsGeneration && narrationReceiptsGeneration && *narrationPartsGeneration == *narrationReceiptsGeneration;

        nlohmann::json body = {{"type", "dialogue.request"}, {"playthrough_id", argSession.playthroughId}, {"session_id", argSession.sessionId},
            {"gamets", gamets}, {"gametm", gametm},
            {"chain_id", chainId}, {"location", location()}, {"actors", actorsAround(observerLevel ? &powerTargets : nullptr, listenerRef, directPlayerLine,
                readEquipment ? &equipmentTargets : nullptr, readFactions ? &factionTargets : nullptr)},
            {"dialogue", {{"speaker_rid", ReferenceResolver::toRid(player->GetFormID())}, {"speaker_name", playerName}, {"text", argText}, {"input_mode", argInputMode}}},
            {"routing",
                {{"target_mode", "direct"}, {"listener_rid", ReferenceResolver::toRid(listenerRef)}, {"listener_name", listenerName},
                    {"audience_radius_units", MAX_LISTENER_DISTANCE}, {"source", ROUTING_SOURCE}, {"reason", argReason}}}};
        if (argReadInventory) {
            body["listener_inventory"] = listenerInventory(argListener);
        }
        // A full plugin turn: the server takes the turn it pushed only when this text and NPC match it.
        if (argPluginTurn) {
            body["plugin_turn"] = {{"turn_id", argPluginTurn->turnId}, {"character_id", argPluginTurn->characterId}};
        }
        if (narrationPartsGeneration) {
            body["inline_narration_parts"] = true;
        }
        if (narrationV2) {
            body["inline_narration_part_receipts"] = true;
            // The checkpoint is the live ordinary narrator, read again for each request.
            if (const auto checkpoint = DialogueResults::inlineNarrationCheckpoint(argSession)) {
                body["inline_narration_checkpoint"] = *checkpoint;
            }
        }
        // A Soulgaze scene, an action's result and a book summary are observations the NPC comments on,
        // never player speech. A book summary names the book; the server reads its stored text.
        const bool bookSummary = std::string_view(argInputMode) == BOOK_SUMMARY_INPUT_MODE;
        // Continue Speaking is a turn without words: like a book summary it carries no observation either.
        const bool continueTurn = std::string_view(argInputMode) == CONTINUE_INPUT_MODE;
        const bool scene = bookSummary || continueTurn || std::string_view(argInputMode) == "soulgaze" ||
            std::string_view(argInputMode) == DialogueActions::RESULT_INPUT_MODE;
        if (scene) {
            body["dialogue"].erase("text");
        }
        if (bookSummary) {
            body[BOOK_SUMMARY_FIELD] = {{"rid", argText}};
        } else if (scene && !continueTurn) {
            body["dialogue"]["observation"] = argText;
        } else if (continueTurn && !argText.empty()) {
            // Inject & Chat: argText is the chain_id of the scene note the NPC reacts to, never words.
            body["dialogue"]["scene_note"] = argText;
        }
        // How the player spoke and their mood go only with an ordinary typed or spoken line, never with an
        // observation, a book summary, Rechat or a scene. A whisper or shout is for this line alone, so the
        // chat shows Normal again once it is taken.
        // A plugin turn is not the player's typed line, so none of the player's choices for that line go with it.
        const bool playerChoices = directPlayerLine && !argPluginTurn;
        if (playerChoices && PlayerLineDelivery::attach(body, ServerHandshake::get().chatDeliveryExtras())) {
            ChatView::showLineDelivery();
        }
        // A Cheat Mode line asks the NPC to go along with it; the server offers no action for it beyond this turn's.
        if (playerChoices) {
            PlayerLineDelivery::attachCompliance(body, ServerHandshake::get().playerCompliance());
        }
        const bool typedLine = playerChoices && inputMode == "standard";
        const bool autoChat = typedLine && PlayerLineDelivery::attachAutoChat(body, ServerHandshake::get().autoChat());
        // A Cheat Mode line is a direction nobody says in the story, so it is never shown as the player's subtitle.
        const bool showTyped = typedLine && !body["dialogue"].contains(PlayerLineDelivery::COMPLIANCE_FIELD);
        if (playerChoices && argListener && ActorCondition::onMainThread()) {
            offerBardPerformance(body, *argListener);
        }
        // The structured inventory belongs only to the check that captured this generation. Any other
        // observe request leaves the argument empty, so it cannot attach the field.
        const bool detailCurrent = argInventoryObservation && argInventoryObservation->is_object() && argInventoryDetailGeneration &&
            ServerHandshake::get().checkInventoryDetailGeneration() == argInventoryDetailGeneration;
        std::optional<std::uint64_t> inventoryDetailGeneration;
        if (detailCurrent) {
            body["dialogue"]["inventory_observation"] = *argInventoryObservation;
            inventoryDetailGeneration = argInventoryDetailGeneration;
        } else if (argInventoryObservation) {
            spdlog::info("inventory_observation_dropped reason=server_capability_changed");
        }
        if (argActionMessageId > 0) {
            body[DialogueActions::MESSAGE_FIELD] = argActionMessageId;
        }
        if (auto condition = conditionSnapshot(player, argListener, argSession, gamets, gametm); !condition.is_null()) {
            body["condition_snapshot"] = std::move(condition);
        }
        if (observerLevel && !powerTargets.empty()) {
            body["actor_power_observation"] = {{"owner_rid", ReferenceResolver::toRid(listenerRef)},
                {"session_id", argSession.sessionId}, {"chain_id", chainId}, {"gamets", gamets}, {"gametm", gametm},
                {"observer_level", *observerLevel}, {"targets", std::move(powerTargets)}};
        }
        // nearby_equipped_items carries the same stamps as actor_power_observation. Rows are added whole
        // while the compact JSON stays within EQUIPMENT_JSON_BYTES; a row that does not fit is skipped
        // and the rows already added stay valid.
        if (readEquipment && !equipmentTargets.empty() && LoadEpoch::matches(argSession)) {
            nlohmann::json equipment = {{"owner_rid", ReferenceResolver::toRid(listenerRef)},
                {"session_id", argSession.sessionId}, {"chain_id", chainId}, {"gamets", gamets}, {"gametm", gametm},
                {"targets", nlohmann::json::array()}};
            auto& targets = equipment["targets"];
            auto bytes = compactSize(equipment);
            std::size_t skipped = 0;
            for (auto& target : equipmentTargets) {
                const auto rowBytes = compactSize(target) + (targets.empty() ? 0 : 1);
                if (bytes + rowBytes > EQUIPMENT_JSON_BYTES) {
                    ++skipped;
                    continue;
                }
                bytes += rowBytes;
                targets.push_back(std::move(target));
            }
            spdlog::debug("nearby_equipped_items targets={} skipped={} bytes={}", targets.size(), skipped, bytes);
            if (!targets.empty()) {
                body["nearby_equipped_items"] = std::move(equipment);
            }
        }
        // nearby_actor_factions uses the same stamps as nearby_equipped_items. Rows are added whole
        // while the compact JSON stays within FACTION_JSON_BYTES. Membership values are not logged.
        if (readFactions && !factionTargets.empty() && LoadEpoch::matches(argSession)) {
            nlohmann::json factions = {{"owner_rid", ReferenceResolver::toRid(listenerRef)},
                {"session_id", argSession.sessionId}, {"chain_id", chainId}, {"gamets", gamets}, {"gametm", gametm},
                {"targets", nlohmann::json::array()}};
            auto& targets = factions["targets"];
            auto bytes = compactSize(factions);
            std::size_t skipped = 0;
            for (auto& target : factionTargets) {
                const auto rowBytes = compactSize(target) + (targets.empty() ? 0 : 1);
                if (bytes + rowBytes > FACTION_JSON_BYTES) {
                    ++skipped;
                    continue;
                }
                bytes += rowBytes;
                targets.push_back(std::move(target));
            }
            spdlog::debug("nearby_actor_factions targets={} skipped={} bytes={}", targets.size(), skipped, bytes);
            if (!targets.empty()) {
                body["nearby_actor_factions"] = std::move(factions);
            }
        }
        // The equipped gear of the NPC this direct line is routed to, by its exact RID and this line's
        // stamps; DialogueTargetEquipment checks its own capability, thread and load.
        std::optional<DialogueTargetEquipment::Turn> targetEquipment;
        if (directPlayerLine) {
            targetEquipment = DialogueTargetEquipment::attach(body, argListener, listenerRef, argSession, chainId, gamets, gametm);
        }
        // Only ordinary typed and spoken lines join the player conversation; a Soulgaze scene never does.
        // The group members still eligible now are captured for this chain alone: a member added later
        // joins from the next line, and one that leaves can no longer follow up.
        std::string                          conversationId;
        std::map<std::string, std::uint64_t> groupRids;
        if ((directPlayerLine || (continueTurn && ConversationRegistry::enabled())) &&
            ActorCondition::onMainThread() && LoadEpoch::matches(argSession)) {
            conversationId = conversationFor(argSession, *player);
            if (!conversationId.empty()) {
                body["conversation_id"] = conversationId;
                if (ConversationRegistry::enabled()) {
                    body["multichat"] = true;
                    body["generations"] = static_cast<int>(ServerHandshake::get().conversations().generations);
                    playerConversation.addressed = listenerRef;
                    playerConversation.reservedUntil = Clock::now() + std::chrono::seconds(90);
                }
                // A direct line captures no group: it is for its listener alone.
                if (!targeted) {
                    for (const auto& member : currentGroup(argSession, *player)) {
                        groupRids.emplace(member.rid, member.joined);
                    }
                }
                if (ConversationRegistry::enabled() && directPlayerLine) {
                    playerConversation.rootChain = chainId;
                    const auto target = groupRids.find(ReferenceResolver::toRid(listenerRef));
                    playerConversation.rootJoined = target == groupRids.end() ? 0 : target->second;
                }
            }
        }
        // Every dialogue.request asks the listener for a reply, so it carries what the listener can see from its own eyes.
        if (ActorCondition::onMainThread() && LoadEpoch::matches(argSession)) {
            if (auto perception = NpcPerception::get().forReply(argListener)) {
                body["npc_perception"] = std::move(*perception);
            }
        }
        // Every dialogue.request asks the listener for a reply, so it also says what the listener is doing and what the
        // player looks like, read now. The location, actors, condition and inventory are already on the body.
        if (LoadEpoch::matches(argSession)) {
            if (auto scene = SceneObservation::forLine(argListener); !scene.is_null()) {
                body[SceneObservation::FIELD] = std::move(scene);
            }
        }
        if (directPlayerLine) {
            body["player_presentation_receipt"] = 1;
            if (ActorCondition::onMainThread() && LoadEpoch::matches(argSession)) {
                const auto rid = ReferenceResolver::toRid(listenerRef);
                const auto agent = AgentRegistry::get().find(rid);
                const auto connection = ServerSocket::get().connectionEpoch();
                auto socketId = ServerSocket::get().clientId();
                const auto pinnedActor = RE::ActorHandle(argListener).get();
                if (player->GetParentCell() && pinnedActor.get() == argListener &&
                    RE::TESForm::LookupByID<RE::Actor>(listenerRef) == argListener &&
                    distanceToPlayer(argListener) <= MAX_LISTENER_DISTANCE && agent &&
                    agent->state == Agent::State::MANAGED && agent->sessionId == argSession.sessionId &&
                    agent->characterId > 0 && !agent->requestId.empty() && !socketId.empty()) {
                    nlohmann::json factions;
                    if (const auto reading = ActorFactions::read(pinnedActor.get(), listenerRef)) {
                        auto entries = nlohmann::json::array();
                        for (const auto& guild : reading->guilds) {
                            entries.push_back({{"plugin", "Skyrim.esm"}, {"local_id", ReferenceResolver::toRid(guild.localId)}, {"rank", guild.rank}});
                        }
                        factions = {{"complete", reading->complete}, {"entries", std::move(entries)}};
                    }
                    nlohmann::json nearbyItems;
                    nearbyObserver.store(listenerRef);
                    const auto nearbyScene = nearbySceneGeneration.load();
                    const auto* cell = player->GetParentCell();
                    const auto& present = body["actors"]["present"];
                    if (cell && std::ranges::any_of(present, [&rid](const auto& actor) { return actor["rid"] == rid; })) {
                        auto reading = NearbyItemRpc::capture(pinnedActor.get(), listenerRef, cell->GetFormID());
                        if (reading.ok && nearbySceneGeneration.load() == nearbyScene &&
                            reading.result["cell_rid"] == body["location"]["cell_rid"]) {
                            nearbyItems = std::move(reading.result);
                        }
                    }
                    std::lock_guard lock(observationMutex);
                    const bool journal = journalUpdateReady.load() && QuestJournal::supported() && connection && cell &&
                        PlayerFollowers::isFollower(*argListener) && argListener->GetParentCell() == cell;
                    if ((journal || !factions.is_null() || !nearbyItems.is_null()) &&
                        observationGeneration.load() == observationTicket && LoadEpoch::matches(argSession) &&
                        ServerSocket::get().connectionEpoch() == connection && ServerSocket::get().clientId() == socketId) {
                        if (journal) {
                            auto turn = std::make_shared<JournalTurn>();
                            turn->session = argSession;
                            turn->follower = RE::ActorHandle(argListener);
                            turn->playerCell = cell->GetFormID();
                            turn->registrationId = agent->requestId;
                            turn->socketId = socketId;
                            turn->connection = connection;
                            turn->generation = observationTicket;
                            turn->origin = {{"owner_rid", rid}, {"character_id", agent->characterId},
                                {"session_id", argSession.sessionId}, {"playthrough_id", argSession.playthroughId},
                                {"input_mode", inputMode}, {"chain_id", chainId}, {"gamets", gamets}, {"gametm", gametm},
                                {"cell_rid", ReferenceResolver::toRid(turn->playerCell)}};
                            turn->captureExpires = Clock::now() + std::chrono::seconds(10);
                            turn->validatedAt = Clock::now();
                            journalTurn = std::move(turn);
                            body["listener_journal_rpc"] = 1;
                        }
                        if (!factions.is_null()) {
                            body["listener_faction_rpc"] = 1;
                        }
                        if (!nearbyItems.is_null()) {
                            body["nearby_item_rpc"] = 1;
                        }
                        observationTurn = ObservationTurn{argSession, agent->requestId, std::move(socketId), connection,
                            {{"owner_rid", rid}, {"character_id", agent->characterId}, {"session_id", argSession.sessionId},
                                {"playthrough_id", argSession.playthroughId}, {"input_mode", inputMode},
                                {"chain_id", chainId}, {"gamets", gamets}, {"gametm", gametm}},
                            std::chrono::steady_clock::now() + std::chrono::seconds(10), observationTicket,
                            std::move(factions), std::move(nearbyItems), nearbyScene};
                    }
                }
            }
        }
        // The plugin reads dialogue.action messages, so the server may resolve this line's action in two steps.
        // An add-bounty comment sends the same flag so a fresh guard action can still be reported.
        const auto actionReceiptsGeneration = guardLine ? ServerHandshake::get().actionReceiptsGeneration() : std::nullopt;
        // Look-around is offered only while this connection's health answer still has the capability.
        // The same generation is required again immediately before the POST is written.
        const auto inspectSurroundingsGeneration = directPlayerLine ? ServerHandshake::get().inspectSurroundingsGeneration() : std::nullopt;
        // Own-inventory check is offered only while this connection's health answer still has the capability.
        // The same generation is required again immediately before the POST is written.
        const auto checkInventoryGeneration = directPlayerLine ? ServerHandshake::get().checkInventoryGeneration() : std::nullopt;
        // Ending the exchange is offered only while this connection's health answer still has the capability.
        // The same generation is required again immediately before the POST is written.
        const auto endConversationGeneration = directPlayerLine ? ServerHandshake::get().endConversationGeneration() : std::nullopt;
        // Sheathing is offered only while this connection's health answer still has the capability,
        // and only for a drawn active follower who is awake and conscious. The same generation is
        // required again immediately before the POST is written.
        const auto sheatheWeaponGeneration = directPlayerLine ? ServerHandshake::get().sheatheWeaponGeneration() : std::nullopt;
        // Soulgaze is offered only on the original direct line, and only while the local permission and
        // this connection's health answer still allow it. The same generation is required again
        // immediately before the POST is written.
        const auto useSoulGazeGeneration = directPlayerLine ? ServerHandshake::get().useSoulGazeGeneration() : std::nullopt;
        // Opening a trade menu is offered only while this connection's health answer still has that
        // capability, and only for a managed living listener within 1000 units. Each flag is its own.
        // The same generation is required again immediately before the POST is written.
        const auto openInventoryGeneration = directPlayerLine ? ServerHandshake::get().openInventoryGeneration() : std::nullopt;
        const auto acceptGiftGeneration = directPlayerLine ? ServerHandshake::get().acceptGiftGeneration() : std::nullopt;
        // Training is offered only while this connection's health answer still has that capability,
        // and only after the listener's class is read as a trainer. Distance is not part of that read.
        // The same generation is required again immediately before the POST is written.
        const auto trainingGeneration = directPlayerLine ? ServerHandshake::get().trainingGeneration() : std::nullopt;
        // Come closer is offered only while this connection's health answer still has the capability,
        // and only for a loaded, awake, managed listener who is not in combat. The same generation is
        // required again immediately before the POST is written.
        const auto comeCloserGeneration = directPlayerLine ? ServerHandshake::get().comeCloserGeneration() : std::nullopt;
        // Move to, set pace and travel to follow the same rule, each with its own capability. The same generation is
        // required again immediately before the POST is written.
        const auto moveToGeneration = directPlayerLine ? ServerHandshake::get().moveToGeneration() : std::nullopt;
        const auto setPaceGeneration = directPlayerLine ? ServerHandshake::get().setPaceGeneration() : std::nullopt;
        const auto travelToGeneration = directPlayerLine ? ServerHandshake::get().travelToGeneration() : std::nullopt;
        // Equipping is offered only while this connection's health answer still has the capability,
        // and only on a direct line that already carries the listener inventory. The same generation
        // is required again immediately before the POST is written.
        const auto equipGearGeneration = directPlayerLine && body.contains("listener_inventory") ? ServerHandshake::get().equipGearGeneration() : std::nullopt;
        const auto removeGearGeneration = directPlayerLine && body.contains("listener_inventory") ? ServerHandshake::get().removeGearGeneration() : std::nullopt;
        // Consuming is offered only while this connection's health answer still has the capability,
        // and only on a direct line that already carries the listener inventory. The same generation
        // is required again immediately before the POST is written.
        const auto consumeGeneration = directPlayerLine && body.contains("listener_inventory") ? ServerHandshake::get().consumeGeneration() : std::nullopt;
        // Toast is offered only while this connection's health answer still has the capability,
        // and only for a loaded managed listener who is not seated. The same generation is
        // required again immediately before the POST is written.
        const auto toastGeneration = directPlayerLine ? ServerHandshake::get().toastGeneration() : std::nullopt;
        // The held item is offered only on the original direct line, while the player grabs it right now.
        const auto takeHeldItemGeneration = directPlayerLine ? ServerHandshake::get().takeHeldItemGeneration() : std::nullopt;
        // Loose objects near the answering NPC are listed only on the original direct line.
        const auto pickUpItemGeneration = directPlayerLine ? ServerHandshake::get().pickUpItemGeneration() : std::nullopt;
        // Doors near the answering NPC are listed only on the original direct line.
        const auto goThroughGeneration = directPlayerLine ? ServerHandshake::get().goThroughGeneration() : std::nullopt;
        // Forgiveness is offered only while this connection's health answer still has the capability.
        // The integer flag is added from the guard bounty read below, and only for a known positive
        // total. The same generation is required again immediately before the POST is written.
        const auto forgiveCrimeGeneration = guardLine ? ServerHandshake::get().forgiveCrimeGeneration() : std::nullopt;
        // Adding a bounty is offered only while this connection's health answer still has the capability.
        // The integer flag is added from the guard bounty read below, including a known zero. The same
        // generation is required again immediately before the POST is written.
        const auto addBountyGeneration = guardLine ? ServerHandshake::get().addBountyGeneration() : std::nullopt;
        const auto payBountyGeneration = guardLine ? ServerHandshake::get().payBountyGeneration() : std::nullopt;
        // Arrest is offered only while this connection's health answer still has the capability.
        // The integer flag is added from the guard bounty read below, including a known zero. The same
        // generation is required again immediately before the POST is written.
        const auto arrestPlayerGeneration = guardLine ? ServerHandshake::get().arrestPlayerGeneration() : std::nullopt;
        // Gold is offered only on the original direct line, and only from the gold already on that line.
        const auto giveGoldGeneration = directPlayerLine && body.contains("listener_inventory") ? ServerHandshake::get().giveGoldToGeneration() : std::nullopt;
        // An item gift is offered only on the original direct line, from plain stacks read on this actor.
        const auto giveItemGeneration = directPlayerLine && body.contains("listener_inventory") ? ServerHandshake::get().giveItemToGeneration() : std::nullopt;
        // NPC tasks are offered only on the original direct line, and only while this connection's
        // generation for them is the action-receipts generation: a task is written only after a receipt.
        const auto npcTasksGeneration = directPlayerLine && actionReceiptsGeneration &&
            ServerHandshake::get().npcTasksGeneration() == actionReceiptsGeneration ? actionReceiptsGeneration : std::nullopt;
        // Targeted follow is offered only on the original direct line, and only while this connection
        // still advertises it. The same generation is required again immediately before the POST.
        const auto followActorGeneration = directPlayerLine ? ServerHandshake::get().followActorGeneration() : std::nullopt;
        // A known spell is offered only on the original direct line, and only while this connection
        // still advertises cast_spell. The same generation is required again immediately before the POST.
        // Rechat and a Director scene do not use this generation.
        const auto castSpellGeneration = directPlayerLine ? ServerHandshake::get().castSpellGeneration() : std::nullopt;
        const auto returnBackHomeGeneration = directPlayerLine && ActorCondition::onMainThread() && BglDrive::get().readyForDialogue()
            ? ServerHandshake::get().returnBackHomeGeneration() : std::nullopt;
        // The fresh add-bounty comment advertises dialogue actions so the server can publish the guard
        // flags on this observe. Pay and every other observation stay on the single-call path.
        if (directPlayerLine || freshGuardOffer) {
            body[DialogueActions::CAPABILITY] = 1;
        }
        if (returnBackHomeGeneration) {
            body["return_back_home"] = 1;
        }
        if (actionReceiptsGeneration) {
            body[ActionReceipts::CAPABILITY] = 1;
        }
        if (inspectSurroundingsGeneration) {
            body[DialogueActions::SURROUNDINGS_ACTION] = 1;
        }
        if (checkInventoryGeneration) {
            body[DialogueActions::CHECK_INVENTORY_ACTION] = 1;
        }
        if (endConversationGeneration) {
            body[EndConversation::CAPABILITY] = 1;
        }
        if (sheatheWeaponGeneration && SheatheWeapon::get().offer(*argListener, argSession, chainId, *sheatheWeaponGeneration)) {
            body[SheatheWeapon::CAPABILITY] = 1;
        }
        if (openInventoryGeneration && OpenInventory::get().offer(*argListener, argSession, chainId, *openInventoryGeneration, false)) {
            body[OpenInventory::OPEN_CAPABILITY] = 1;
        }
        // Right after taking the held item the NPC usually thanks the player, and models then "accept the gift" again.
        const bool justTookHeldItem = directPlayerLine && TakeHeldItem::get().consumeJustTook(listenerRef);
        if (justTookHeldItem) {
            spdlog::info("accept_gift_withheld chain_id={} reason=held_item_just_taken", chainId);
        }
        if (!justTookHeldItem && acceptGiftGeneration && OpenInventory::get().offer(*argListener, argSession, chainId, *acceptGiftGeneration, true)) {
            body[OpenInventory::GIFT_CAPABILITY] = 1;
        }
        if (trainingGeneration && Training::get().offer(*argListener, argSession, chainId, *trainingGeneration)) {
            body[Training::CAPABILITY] = 1;
        }
        if (comeCloserGeneration && ComeCloser::get().offer(*argListener, argSession, chainId, *comeCloserGeneration)) {
            body[ComeCloser::CAPABILITY] = 1;
        }
        if (moveToGeneration) {
            nlohmann::json targets = nlohmann::json::array();
            if (ComeCloser::get().offerMove(*argListener, argSession, chainId, *moveToGeneration, targets)) {
                body[ComeCloser::MOVE_CAPABILITY] = 1;
                body[ComeCloser::MOVE_TARGETS] = std::move(targets);
            }
        }
        if (setPaceGeneration) {
            nlohmann::json paces = nlohmann::json::array();
            if (FollowPace::get().offer(*argListener, argSession, chainId, *setPaceGeneration, paces)) {
                body[FollowPace::CAPABILITY] = 1;
                body[FollowPace::OPTIONS] = std::move(paces);
            }
        }
        if (travelToGeneration) {
            nlohmann::json places = nlohmann::json::array();
            if (TravelDestinations::collect(*argListener, places)) {
                body[TravelDestinations::CAPABILITY] = 1;
                body[TravelDestinations::DESTINATIONS] = std::move(places);
            }
        }
        if (giveGoldGeneration) {
            nlohmann::json recipients = nlohmann::json::array();
            if (GiveGoldTo::get().offer(*argListener, argSession, chainId, *giveGoldGeneration, body["listener_inventory"], recipients)) {
                body[GiveGoldTo::CAPABILITY] = 1;
                body[GiveGoldTo::RECIPIENTS] = std::move(recipients);
            }
        }
        if (giveItemGeneration) {
            nlohmann::json recipients = nlohmann::json::array();
            nlohmann::json stacks = nlohmann::json::array();
            if (GiveItemTo::get().offer(*argListener, argSession, chainId, *giveItemGeneration, body["listener_inventory"], recipients, stacks)) {
                body[GiveItemTo::CAPABILITY] = 1;
                body[GiveItemTo::RECIPIENTS] = std::move(recipients);
                body[GiveItemTo::STACKS] = std::move(stacks);
            }
        }
        if (npcTasksGeneration && NpcTasks::get().offer(*argListener, argSession, chainId, *npcTasksGeneration)) {
            body[NpcTasks::CAPABILITY] = 1;
            body["npc_schedules"] = 1;
            body["skyrim_routines"] = ActorPosition::routines(*argListener);
        }
        if (takeHeldItemGeneration) {
            nlohmann::json held;
            if (TakeHeldItem::get().offer(*argListener, argSession, chainId, *takeHeldItemGeneration, argHeldAtStart, held)) {
                body[TakeHeldItem::CAPABILITY] = 1;
                body[TakeHeldItem::FIELD] = std::move(held);
            }
        }
        if (pickUpItemGeneration) {
            nlohmann::json targets;
            if (PickUpItem::get().offer(*argListener, argSession, chainId, *pickUpItemGeneration, targets)) {
                body[PickUpItem::CAPABILITY] = 1;
                body[PickUpItem::TARGETS] = std::move(targets);
            }
        }
        if (goThroughGeneration) {
            nlohmann::json targets;
            if (GoThrough::get().offer(*argListener, argSession, chainId, *goThroughGeneration, targets)) {
                body[GoThrough::CAPABILITY] = 1;
                body[GoThrough::TARGETS] = std::move(targets);
            }
        }
        if (toastGeneration && Toast::get().offer(*argListener, argSession, chainId, *toastGeneration)) {
            body[Toast::CAPABILITY] = 1;
        }
        // A direct typed or spoken line is the only request that may receive one named gesture.
        // The flag is the JSON boolean true. Book, scene and action requests do not send it.
        if (directPlayerLine) {
            body["supports_resolved_gesture"] = true;
            NamedGesture::offer(*argListener, body);
        }
        if (equipGearGeneration && EquipGear::get().offer(*argListener, argSession, chainId, *equipGearGeneration, body["listener_inventory"])) {
            body[EquipGear::CAPABILITY] = 1;
        }
        if (removeGearGeneration && EquipGear::remover().offer(*argListener, argSession, chainId, *removeGearGeneration, body["listener_inventory"])) {
            body[EquipGear::REMOVE] = 1;
        }
        if (consumeGeneration && ConsumeItem::get().offer(*argListener, argSession, chainId, *consumeGeneration, body["listener_inventory"])) {
            body[ConsumeItem::CAPABILITY] = 1;
        }
        // Follow, Wait and Release are offered only while this NPC may take one now; Sit too, only when
        // the selected order records include the Sit package. Sleep is separate: sleep_orders is sent
        // only when the exact-bed records qualified and this actor can be sent to bed.
        const auto seatOutcomesGeneration = actionReceiptsGeneration ? ServerHandshake::get().seatOutcomesGeneration() : std::nullopt;
        const auto sleepOrdersGeneration = directPlayerLine && actionReceiptsGeneration && CompanionOrders::get().canOfferSleep(*argListener)
            ? ServerHandshake::get().sleepOrdersGeneration() : std::nullopt;
        const auto sleepOffer = sleepOrdersGeneration == actionReceiptsGeneration ? sleepOrdersGeneration : std::nullopt;
        std::uint64_t groupTicket = 0;
        if (directPlayerLine && CompanionOrders::get().offer(*argListener, argSession, chainId, sleepOffer, &groupTicket)) {
            body[CompanionOrders::CAPABILITY] = 1;
            const bool seatOffered = CompanionOrders::get().supportsSit() && SeatOrder::canStart(*argListener);
            const auto occupied = argListener->GetOccupiedFurniture().get();
            // Logged when Sit is left out, and when it is offered to an NPC with furniture recorded.
            if (!seatOffered || occupied) {
                const auto* state = argListener->AsActorState();
                spdlog::info("seat_offer npc={:08X} offered={} supported={} posture={} furniture={:08X} chain_id={}", argListener->GetFormID(), seatOffered,
                    CompanionOrders::get().supportsSit(), state ? static_cast<int>(state->GetSitSleepState()) : -1, occupied ? occupied->GetFormID() : 0, chainId);
            }
            if (seatOffered) {
                body[CompanionOrders::SEAT_CAPABILITY] = 1;
                if (seatOutcomesGeneration == actionReceiptsGeneration && seatOutcomesGeneration) {
                    body[SEAT_OUTCOME_CAPABILITY] = 1;
                }
            }
            if (sleepOffer) {
                body[CompanionOrders::SLEEP_CAPABILITY] = 1;
            }
        }
        // A line to an NPC the player aims at or picked (crosshair, Scene drawer, spoken name) is for that NPC alone: it carries
        // no group roster, so the server makes no group_plan call and any order stays the listener's own. A group order is
        // given without aiming at anyone (docs: server/managers/ActionsManager/README.md, "Multiple companions").
        if (groupTicket && targeted) {
            spdlog::info("group_orders_skipped reason=targeted listener={:08X} chain_id={}", argListener->GetFormID(), chainId);
        }
        if (groupTicket && !targeted && actionReceiptsGeneration && ServerHandshake::get().groupOrdersGeneration() == actionReceiptsGeneration) {
            // An explicit group is a hard boundary. Without one only active followers hear collective orders.
            const auto& selected = currentGroup(argSession, *player);
            const auto nearby = selected.empty() ? groupCandidates(argSession) : std::vector<GroupMember>{};
            const auto& candidates = selected.empty() ? nearby : selected;
            const auto& present = body["actors"]["present"];
            auto& orders = CompanionOrders::get();
            const auto beds = ServerHandshake::get().sleepOrdersGeneration();
            std::vector<GroupOrderMember> members;
            auto rows = nlohmann::json::array();
            bool overflow = false;
            for (const auto& member : candidates) {
                const auto actor = member.handle.get();
                if (!actor || ((selected.empty() || member.automatic) && PlayerFollowers::standingOf(*actor) != PlayerFollowers::Standing::ACTIVE)) {
                    continue;
                }
                // A sleeping companion hears only what is said to it: it stays out of a collective order unless it is the listener.
                if (actor.get() != argListener) {
                    const auto* state = actor->AsActorState();
                    const auto sleep = state ? state->GetSitSleepState() : RE::SIT_SLEEP_STATE::kNormal;
                    if (sleep == RE::SIT_SLEEP_STATE::kIsSleeping || sleep == RE::SIT_SLEEP_STATE::kWantToSleep
                        || sleep == RE::SIT_SLEEP_STATE::kWaitingForSleepAnim) {
                        continue;
                    }
                }
                const auto limit = ConversationRegistry::enabled() ? static_cast<std::size_t>(ServerHandshake::get().conversations().orders) : OrderQuest::GROUP_LIMIT;
                // With group orders limited to one, still send two names for scope detection. Overflow
                // disables the entire actionable roster, so a collective order asks for clarification.
                if (members.size() >= limit) {
                    overflow = true;
                }
                if (members.size() >= std::clamp<std::size_t>(limit, 2, OrderQuest::GROUP_LIMIT) || !std::ranges::any_of(present, [&](const auto& row) {
                        return row.contains("rid") && row.at("rid") == member.rid;
                    })) {
                    overflow = true;
                    continue;
                }
                const bool eligible = orders.sceneEligible(*actor, argSession);
                const bool seat = eligible && orders.supportsSit() && SeatOrder::canStart(*actor) && seatOutcomesGeneration == actionReceiptsGeneration;
                const bool sleep = eligible && beds == actionReceiptsGeneration && orders.canOfferSleep(*actor);
                const bool follow = eligible && followActorGeneration == actionReceiptsGeneration && orders.supportsFollowActor();
                members.push_back({RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(actor.get())), member.formId,
                    member.rid, member.characterId, member.registration, member.joined, eligible, seat, sleep, follow, member.automatic});
                rows.push_back({{"rid", member.rid}, {"character_id", member.characterId}, {"name", member.name},
                    {"orders", eligible}, {"seat", seat}, {"sleep", sleep}, {"follow", follow}});
            }
            if (members.size() >= 2 && orders.bindGroup(*argListener, argSession, chainId, std::move(members), *actionReceiptsGeneration, groupTicket)) {
                // "selected": a group the player chose in the chat, where an unnamed order may be for everyone. Without one the
                // roster is only the active followers nearby. This line was aimed at nobody, so the server reads an unnamed
                // order for all of them (it keeps one for the listener only when routing.reason is crosshair or chosen).
                body["group_orders"] = {{"members", std::move(rows)}, {"overflow", overflow}, {"selected", !selected.empty()}};
                if (!overflow && ConversationRegistry::enabled() && SpeakerManager::extraVoiceAvailable()) {
                    body["group_orders"]["acknowledgements"] = true;
                }
            }
        }
        // Attack, brawl and surrender are offered only on the original direct line with action receipts, while this
        // connection still advertises combat_actions. The same generation is required again before the POST.
        const auto combatActionsGeneration = directPlayerLine && actionReceiptsGeneration ? ServerHandshake::get().combatActionsGeneration() : std::nullopt;
        if (combatActionsGeneration && combatActionsGeneration == actionReceiptsGeneration) {
            CombatActions::get().offer(*argListener, argSession, chainId, *combatActionsGeneration, body);
        }
        // Vampire feed follows the same rule: the original direct line with action receipts, while this connection
        // still advertises vampire_feed. The same generation is required again before the POST.
        const auto vampireFeedGeneration = directPlayerLine && actionReceiptsGeneration ? ServerHandshake::get().vampireFeedGeneration() : std::nullopt;
        if (vampireFeedGeneration && vampireFeedGeneration == actionReceiptsGeneration) {
            VampireFeed::get().offer(*argListener, argSession, chainId, *vampireFeedGeneration, body);
        }
        // In a fight the server may then decide attack, surrender, potions, gear and spells before the reply.
        if (directPlayerLine && actionReceiptsGeneration && ServerHandshake::get().combatDecideFirst()) {
            body[CombatActions::DECIDE_FIRST] = 1;
        }
        if (followActorGeneration && body.contains(CompanionOrders::CAPABILITY)) {
            nlohmann::json targets = nlohmann::json::array();
            if (FollowActor::get().offer(*argListener, argSession, chainId, *followActorGeneration, CompanionOrders::get().supportsFollowActor(),
                    targets)) {
                body[FollowActor::CAPABILITY] = 1;
                body[FollowActor::TARGETS] = std::move(targets);
            }
        }
        // A room is offered only on this exact typed or spoken line, and only while this connection
        // still advertises rent_room. The same generation is required again before the POST is written.
        const auto rentRoomGeneration = directPlayerLine ? ServerHandshake::get().rentRoomGeneration() : std::nullopt;
        if (rentRoomGeneration && RoomRental::get().offer(*argListener, argSession, chainId, *rentRoomGeneration)) {
            body[RoomRental::CAPABILITY] = 1;
        }
        const auto makeFollowerGeneration = directPlayerLine ? ServerHandshake::get().makeFollowerGeneration() : std::nullopt;
        if (makeFollowerGeneration && MakeFollower::get().offer(*argListener, argSession, chainId, *makeFollowerGeneration)) {
            body[MakeFollower::CAPABILITY] = 1;
        }
        const auto hireCarriageGeneration = directPlayerLine ? ServerHandshake::get().hireCarriageGeneration() : std::nullopt;
        const auto hireFerryGeneration = directPlayerLine ? ServerHandshake::get().hireFerryGeneration() : std::nullopt;
        nlohmann::json carriageDestinations;
        nlohmann::json ferryDestinations;
        if ((hireCarriageGeneration || hireFerryGeneration) && HireCarriage::get().offer(
                *argListener, argSession, chainId, hireCarriageGeneration, hireFerryGeneration, carriageDestinations, ferryDestinations)) {
            if (!carriageDestinations.empty()) {
                body[HireCarriage::CAPABILITY] = 1;
                body[HireCarriage::DESTINATIONS] = std::move(carriageDestinations);
            }
            if (!ferryDestinations.empty()) {
                body[HireCarriage::FERRY_CAPABILITY] = 1;
                body[HireCarriage::FERRY_DESTINATIONS] = std::move(ferryDestinations);
            }
        }
        // A sale is offered only while this NPC may trade now; any other line withdraws a pending one.
        // take_gold_from_player uses that same offer, only while the server still advertises it.
        // Book, scene and action lines never reach this offer.
        const auto goldRequestGeneration = directPlayerLine ? ServerHandshake::get().takeGoldFromPlayerGeneration() : std::nullopt;
        if (directPlayerLine && ConfirmedTrading::get().offer(*argListener, argSession, chainId, goldRequestGeneration)) {
            body[ConfirmedTrading::CAPABILITY] = 1;
            body[ConfirmedTrading::TWO_STEP_CAPABILITY] = 1;
            if (goldRequestGeneration && body.contains(DialogueActions::CAPABILITY)) {
                body[ConfirmedTrading::GOLD_CAPABILITY] = 1;
            } else {
                ConfirmedTrading::get().disallowGold(chainId);
            }
        } else if (!directPlayerLine) {
            ConfirmedTrading::get().cancelPending("new_line");
            // A book, scene or action line replaces the player line. A grant already started still rolls back.
            RoomRental::get().cancelPending("new_line");
            HireCarriage::get().cancel("new_line");
            MakeFollower::get().cancel("new_line");
        }
        // A plugin turn started with rechat false carries no Rechat fields, so it opens no exchange.
        // Every player line can open Rechat. A direct line (an NPC aimed at or picked) captured no group, so its
        // follow-ups are open to the NPCs who heard it, as with no group chosen.
        if (directPlayerLine && (!argPluginTurn || argPluginTurn->rechat)) {
            DialogueResults::beginRechat(body, argSession, argListener, groupRids, narrationV2 ? narrationPartsGeneration : std::nullopt);
        } else {
            DialogueResults::resetRechat(false, ConversationRegistry::enabled());
        }
        // The player line that opens a Rechat (rechat_mode) keeps every action offer: the NPC who answers it first may act.
        // The server keeps that Rechat closed when the action it publishes ends the talk or opens a menu. Rechat
        // continuations are separate requests and carry none of these offers.
        EndConversation::get().trackTurn(chainId, body.contains(EndConversation::CAPABILITY) ? endConversationGeneration : std::nullopt);
        if (directPlayerLine) {
            DialogueActions::get().noteDirectLine(chainId, "superseded");
            DialogueActions::get().freezeInspectCandidates(chainId, body.value("actors", nlohmann::json::object()));
            SheatheWeapon::get().noteDirectLine(chainId, body.contains(SheatheWeapon::CAPABILITY) ? sheatheWeaponGeneration : std::nullopt);
            OpenInventory::get().noteDirectLine(chainId,
                body.contains(OpenInventory::OPEN_CAPABILITY) ? openInventoryGeneration : std::nullopt,
                body.contains(OpenInventory::GIFT_CAPABILITY) ? acceptGiftGeneration : std::nullopt);
            Training::get().noteDirectLine(chainId, body.contains(Training::CAPABILITY) ? trainingGeneration : std::nullopt);
            ComeCloser::get().noteDirectLine(chainId, body.contains(ComeCloser::CAPABILITY) ? comeCloserGeneration : std::nullopt,
                body.contains(ComeCloser::MOVE_CAPABILITY) ? moveToGeneration : std::nullopt);
            FollowPace::get().noteDirectLine(chainId, body.contains(FollowPace::CAPABILITY) ? setPaceGeneration : std::nullopt);
            GiveGoldTo::get().noteDirectLine(chainId, body.contains(GiveGoldTo::CAPABILITY) ? giveGoldGeneration : std::nullopt);
            GiveItemTo::get().noteDirectLine(chainId, body.contains(GiveItemTo::CAPABILITY) ? giveItemGeneration : std::nullopt);
            NpcTasks::get().noteDirectLine(chainId, body.contains(NpcTasks::CAPABILITY) ? npcTasksGeneration : std::nullopt);
            TakeHeldItem::get().noteDirectLine(chainId, body.contains(TakeHeldItem::CAPABILITY) ? takeHeldItemGeneration : std::nullopt);
            PickUpItem::get().noteDirectLine(chainId, body.contains(PickUpItem::CAPABILITY) ? pickUpItemGeneration : std::nullopt);
            GoThrough::get().noteDirectLine(chainId, body.contains(GoThrough::CAPABILITY) ? goThroughGeneration : std::nullopt);
            FollowActor::get().noteDirectLine(chainId, body.contains(FollowActor::CAPABILITY) ? followActorGeneration : std::nullopt);
            CombatActions::get().noteDirectLine(chainId,
                body.contains(CombatActions::ATTACK) || body.contains(CombatActions::BRAWL) || body.contains(CombatActions::SURRENDER)
                    ? ServerHandshake::get().combatActionsGeneration() : std::nullopt);
            VampireFeed::get().noteDirectLine(chainId, body.contains(VampireFeed::CAPABILITY) ? vampireFeedGeneration : std::nullopt);
            EquipGear::get().noteDirectLine(chainId, body.contains(EquipGear::CAPABILITY) ? equipGearGeneration : std::nullopt);
            EquipGear::remover().noteDirectLine(chainId, body.contains(EquipGear::REMOVE) ? removeGearGeneration : std::nullopt);
            ConsumeItem::get().noteDirectLine(chainId, body.contains(ConsumeItem::CAPABILITY) ? consumeGeneration : std::nullopt);
            Toast::get().noteDirectLine(chainId, body.contains(Toast::CAPABILITY) ? toastGeneration : std::nullopt);
            // An NPC line ends any narrator action still waiting for the player.
            NarratorActions::get().noteDirectLine("new_line");
            if (useSoulGazeGeneration && !body.contains(UseSoulGaze::CAPABILITY) &&
                UseSoulGaze::get().offer(*argListener, argSession, chainId, *useSoulGazeGeneration)) {
                body[UseSoulGaze::CAPABILITY] = 1;
            }
            UseSoulGaze::get().noteDirectLine(chainId, body.contains(UseSoulGaze::CAPABILITY) ? useSoulGazeGeneration : std::nullopt);
            // An empty generation drops that line's room offer.
            RoomRental::get().noteDirectLine(chainId, body.contains(RoomRental::CAPABILITY) ? rentRoomGeneration : std::nullopt);
            const auto rideGeneration = body.contains(HireCarriage::CAPABILITY) ? hireCarriageGeneration
                : (body.contains(HireCarriage::FERRY_CAPABILITY) ? hireFerryGeneration : std::nullopt);
            HireCarriage::get().noteDirectLine(chainId, rideGeneration);
            MakeFollower::get().noteDirectLine(chainId, body.contains(MakeFollower::CAPABILITY) ? makeFollowerGeneration : std::nullopt);
        }
        if (directPlayerLine && LoadEpoch::matches(argSession)) {
            if (const auto reading = ActorSkills::read(argListener, listenerRef)) {
                auto values = nlohmann::json::object();
                for (const auto& skill : reading->skills) {
                    auto pair = nlohmann::json::object();
                    if (skill.base) {
                        pair["base"] = *skill.base;
                    }
                    if (skill.current) {
                        pair["current"] = *skill.current;
                    }
                    if (!pair.empty()) {
                        values[skill.name] = std::move(pair);
                    }
                }
                body["listener_skills"] = {{"owner_rid", body["routing"]["listener_rid"]},
                    {"session_id", argSession.sessionId}, {"chain_id", chainId}, {"gamets", gamets},
                    {"gametm", gametm}, {"level", reading->level}, {"skills", std::move(values)}};
            }
        }

        // Freeze the actual listener's spells before the direct request leaves the game thread.
        // The prompt list is unchanged. The offer, when this server asks for it, uses the same reading
        // and the same actor, playthrough, session, chain and clocks. It does not choose a spell.
        if (directPlayerLine && LoadEpoch::matches(argSession)) {
            if (auto reading = ActorSpells::read(argListener)) {
                const bool spellsComplete = reading->complete;
                constexpr std::size_t SPELL_JSON_BYTES = 24 * 1024;
                nlohmann::json snapshot = {{"owner_rid", ReferenceResolver::toRid(argListener->GetFormID())},
                    {"session_id", argSession.sessionId}, {"gamets", gamets}, {"gametm", gametm},
                    {"complete", false}, {"spells", nlohmann::json::array()}};
                auto bytes = compactSize(snapshot);
                auto& spells = snapshot["spells"];
                for (const auto& spell : reading->spells) {
                    nlohmann::json entry = {{"rid", ReferenceResolver::toRid(spell.formId)}, {"name", spell.name}};
                    if (!spell.plugin.empty()) {
                        entry["plugin"] = spell.plugin;
                    }
                    try {
                        const auto entryBytes = entry.dump().size() + (spells.empty() ? 0 : 1);
                        if (bytes + entryBytes > SPELL_JSON_BYTES) {
                            reading->complete = false;
                            break;
                        }
                        bytes += entryBytes;
                        spells.push_back(std::move(entry));
                    } catch (const nlohmann::json::type_error&) {
                        // Invalid game text cannot identify a spell in the prompt.
                        reading->complete = false;
                    }
                }
                snapshot["complete"] = reading->complete;
                body["listener_spells"] = std::move(snapshot);
                const auto listenerRid = body["routing"]["listener_rid"].get_ref<const std::string&>();
                if (castSpellGeneration && CastSpellRequest::allowsCapture(true, false, false)) {
                    const auto spellRows = CastSpellOfferRows::fromReading(*reading);
                    auto offered = CastSpellCapture::get().offer(*argListener, argSession, chainId, *castSpellGeneration, gamets, gametm, spellRows,
                        spellsComplete);
                    if (offered && !CastSpellRequest::attach(body, *offered, listenerRid, argSession.playthroughId, argSession.sessionId, chainId,
                                      gamets, gametm)) {
                        CastSpellCapture::get().withdrawOffer(chainId);
                    } else if (body.contains(ActionReceipts::CAPABILITY)) {
                        // The cast is listed only when this same line can post the receipt.
                        CastSpellRequest::markExecutor(body);
                    }
                }
            }
        }
        if (directPlayerLine) {
            CastSpellCapture::get().noteDirectLine(chainId, body.contains(CastSpellRequest::OFFER) ? castSpellGeneration : std::nullopt);
        }

        if (directPlayerLine && LoadEpoch::matches(argSession)) {
            if (auto reading = ActorEffects::read(argListener, listenerRef)) {
                nlohmann::json snapshot = {{"owner_rid", body["routing"]["listener_rid"]},
                    {"session_id", argSession.sessionId}, {"chain_id", chainId}, {"gamets", gamets}, {"gametm", gametm},
                    {"complete", false}, {"effects", nlohmann::json::array()}};
                // Leave room under the server's 8 KiB bound for PHP's extra slash escaping.
                constexpr std::size_t EFFECT_JSON_BYTES = 4096;
                auto bytes = snapshot.dump(-1, ' ', true).size();
                auto& effects = snapshot["effects"];
                for (const auto& effect : reading->effects) {
                    const char* kind = "effect";
                    if (effect.kind == ActorEffectKind::Disease) {
                        kind = "disease";
                    } else if (effect.kind == ActorEffectKind::Poison) {
                        kind = "poison";
                    }
                    nlohmann::json entry = {{"source_rid", ReferenceResolver::toRid(effect.sourceId)},
                        {"effect_rid", ReferenceResolver::toRid(effect.effectId)}, {"kind", kind}, {"name", effect.name}};
                    try {
                        const auto entryBytes = entry.dump(-1, ' ', true).size() + (effects.empty() ? 0 : 1);
                        if (bytes + entryBytes > EFFECT_JSON_BYTES) {
                            reading->complete = false;
                            break;
                        }
                        bytes += entryBytes;
                        effects.push_back(std::move(entry));
                    } catch (const nlohmann::json::type_error&) {
                        // An invalid game name cannot identify an effect in the server prompt.
                        reading->complete = false;
                    }
                }
                snapshot["complete"] = reading->complete;
                body["listener_effects"] = std::move(snapshot);
            }
        }

        if (guardLine) {
            attachGuardOffer(body, argListener, listenerRef, argSession, chainId, gamets, gametm, player, forgiveCrimeGeneration,
                addBountyGeneration, payBountyGeneration, arrestPlayerGeneration);
        }

        // The state the listener answers in, read once for this line; older servers ignore the key.
        if (directPlayerLine) {
            if (auto state = voiceState(argListener, argSession, chainId, gamets, gametm); !state.is_null()) {
                body["listener_voice_state"] = std::move(state);
            }
        }

        // What the player holds with the grab key is told to whoever answers, whether or not the NPC may take it
        // (TakeHeldItem); older servers ignore the key.
        if (directPlayerLine && ActorCondition::onMainThread()) {
            if (auto held = PlayerGrab::describeHeld(); !held.is_null()) {
                body["player_held_object"] = std::move(held);
            }
        }

        if (auto* pick = RE::CrosshairPickData::GetSingleton()) {
            if (const auto target = Crosshair::target(pick)) {
                const auto* base = target->GetBaseObject();
                body["crosshair_target"] = {{"rid", ReferenceResolver::toRid(target->GetFormID())}, {"name", Text::from(target->GetDisplayFullName())},
                    {"form_type", base ? std::string(RE::FormTypeToString(base->GetFormType())) : std::string()},
                    {"distance", player->GetPosition().GetDistance(target->GetPosition())}};
                // Capture the base and its loaded owner together on the game thread. The server checks
                // the owner against its manifest before using the base to find a description.
                if (base) {
                    const auto baseFormId = base->GetFormID();
                    const auto basePlugin = ReferenceResolver::owningPlugin(baseFormId);
                    if (baseFormId != 0 && !basePlugin.empty()) {
                        body["crosshair_target"]["base_rid"] = ReferenceResolver::toRid(baseFormId);
                        body["crosshair_target"]["base_plugin"] = basePlugin;
                    }
                }
            }
        }

        // The server cancels older undelivered player replies before it answers 202, so acceptance also
        // confirms any push-to-talk cancel queued before this request.
        const auto repliesTicket = DialogueResults::olderRepliesTicket();
        // A plugin turn's owner hears every answer; a refusal is its to log, not the player's to read.
        std::function<void(const ApiResponse&, const std::string&)> turnAnswer = argPluginTurn ? argPluginTurn->answer : nullptr;
        const auto fillerTicket = SpeakerManager::get().cancelFiller();
        const auto submitted = Clock::now();
        const auto socketEpoch = ServerSocket::get().connectionEpoch();
        const bool allowFiller = directPlayerLine && !argPluginTurn && argActionChain.empty() && socketEpoch != 0;
        if (allowFiller) {
            body["filler_voices"] = true;
        }
        const bool trackVrTurn = Config::get().vr && directPlayerLine && !argPluginTurn && argActionChain.empty();
        const auto onAnswer = [listenerName, repliesTicket, trackVrTurn, session = argSession, chainId, turnAnswer,
                                  fillerTicket, submitted, socketEpoch, allowFiller](const ApiResponse& argResponse) {
            if (turnAnswer) {
                turnAnswer(argResponse, chainId);
            }
            // 202 means accepted; the reply comes later over the WebSocket. Only a 202 of the session
            // still being played releases the older-replies ticket; a superseded answer has no effect,
            // and a refusal never resends the line.
            if (argResponse.withdrawn) {
                if (const auto* tasks = SKSE::GetTaskInterface(); trackVrTurn && tasks) {
                    GameTask::add(tasks, [chainId]() { VrWrist::cancel(chainId); });
                }
                return;
            }
            if (argResponse.status == 202) {
                if (!LoadEpoch::matches(session)) {
                    spdlog::info("dialogue_request_accepted_superseded listener={} epoch={} chain_id={} session_id={} {}", listenerName, session.localEpoch,
                        Log::shown(chainId), Log::shown(session.sessionId), Log::correlation(argResponse.body).format());
                    return;
                }
                DialogueResults::releaseOlderReplies(repliesTicket);
                // The server cancelled older undelivered player replies, so a full plugin turn still waiting for one is
                // cut off; the plugin turn's own request is the reply it waits for.
                if (!turnAnswer) {
                    PluginTurns::get().onRepliesCancelled("superseded");
                }
                spdlog::info("dialogue_request_accepted listener={} chain_id={} session_id={} {}", listenerName, Log::shown(chainId),
                    Log::shown(session.sessionId), Log::correlation(argResponse.body).format());
                // A plugin skipped the line (status "ignored"): no reply follows, so the waiting status goes now.
                const auto status = argResponse.body.is_object() ? argResponse.body.find("status") : argResponse.body.end();
                if (status != argResponse.body.end() && status->is_string() && status->get_ref<const std::string&>() == "ignored") {
                    if (const auto* tasks = SKSE::GetTaskInterface()) {
                        GameTask::add(tasks, [session, chainId]() {
                            VrWrist::cancel(chainId);
                            if (LoadEpoch::matches(session)) {
                                ChatView::setStatus({});
                            }
                        });
                    }
                    return;
                }
                RE::FormID responderId = 0;
                // The server names the NPC that will answer (after its plugins): it turns to the
                // player now, before the reply is generated. Older servers send no responder_rid.
                if (argResponse.body.is_object()) {
                    if (const auto rid = argResponse.body.find("responder_rid"); rid != argResponse.body.end() && rid->is_string()) {
                        if (const auto responder = ReferenceResolver::parseRid(rid->get<std::string>())) {
                            responderId = *responder;
                            PlayerAttention::request(*responder, session.localEpoch);
                            const auto clips = argResponse.body.find("filler_clips");
                            if (allowFiller && clips != argResponse.body.end() && clips->is_array() && clips->size() <= 6) {
                                std::vector<std::pair<std::string, std::string>> bank;
                                for (const auto& clip : *clips) {
                                    const auto file = clip.find("file");
                                    const auto text = clip.find("text");
                                    if (file != clip.end() && file->is_string() && text != clip.end() && text->is_string()) {
                                        bank.emplace_back(file->get<std::string>(), text->get<std::string>());
                                    }
                                }
                                SpeakerManager::get().offerFiller(fillerTicket, submitted, socketEpoch, session.localEpoch,
                                    chainId, *responder, std::move(bank));
                            }
                        }
                    }
                }
                if (const auto* tasks = SKSE::GetTaskInterface(); trackVrTurn && tasks) {
                    GameTask::add(tasks, [chainId, responderId]() { VrWrist::accepted(chainId, responderId); });
                }
                return;
            }
            ConversationManners::onRequestRefused(chainId);
            if (turnAnswer) {
                spdlog::info("plugin_turn_refused chain_id={} status={}", Log::shown(chainId), argResponse.status);
                // No reply follows and onRefused is not told, so the waiting status goes here.
                if (const auto* tasks = SKSE::GetTaskInterface()) {
                    GameTask::add(tasks, [session]() {
                        if (LoadEpoch::matches(session)) {
                            ChatView::setStatus({});
                        }
                    });
                }
                return;
            }
            onRefused(argResponse, listenerName, session);
        };
        // A reconnect, disconnect or API failure while the line waits in the queue changes the
        // generation; the line is then still sent, only without the levels.
        // nearby_equipped_items is dropped when its capability answer changes. nearby_actor_factions is
        // dropped when its capability answer or the captured load changes. The parts flag leaves when
        // its own generation changes. Receipts and the checkpoint leave when either v2 generation changes.
        ApiClient::PrepareBody preparePower;
        const bool sendsPower = body.contains("actor_power_observation");
        const bool sendsEquipment = body.contains("nearby_equipped_items");
        const bool sendsFactions = body.contains("nearby_actor_factions");
        const bool sendsNarration = narrationPartsGeneration.has_value();
        if (sendsPower || sendsEquipment || sendsFactions || sendsNarration || actionReceiptsGeneration || inspectSurroundingsGeneration ||
            checkInventoryGeneration || endConversationGeneration || sheatheWeaponGeneration || comeCloserGeneration || equipGearGeneration || removeGearGeneration ||
            moveToGeneration || setPaceGeneration || travelToGeneration || consumeGeneration || takeHeldItemGeneration || pickUpItemGeneration || goThroughGeneration ||
            toastGeneration || forgiveCrimeGeneration || addBountyGeneration || payBountyGeneration || arrestPlayerGeneration || giveGoldGeneration || giveItemGeneration || npcTasksGeneration || followActorGeneration || castSpellGeneration || goldRequestGeneration || rentRoomGeneration || hireCarriageGeneration || hireFerryGeneration || makeFollowerGeneration || inventoryDetailGeneration || openInventoryGeneration ||
            acceptGiftGeneration || trainingGeneration || useSoulGazeGeneration || returnBackHomeGeneration) {
            preparePower = [powerGeneration = sendsPower ? powerGeneration : std::nullopt,
                               equipmentGeneration = sendsEquipment ? equipmentGeneration : std::nullopt,
                               factionGeneration = sendsFactions ? factionGeneration : std::nullopt,
                               factionSession = argSession,
                               narrationPartsGeneration = sendsNarration ? narrationPartsGeneration : std::nullopt,
                               narrationReceiptsGeneration = narrationV2 ? narrationReceiptsGeneration : std::nullopt,
                               actionReceiptsGeneration, inspectSurroundingsGeneration, checkInventoryGeneration,
                               endConversationGeneration, sheatheWeaponGeneration, comeCloserGeneration, moveToGeneration, setPaceGeneration,
                               travelToGeneration, equipGearGeneration, removeGearGeneration, consumeGeneration, toastGeneration, takeHeldItemGeneration, pickUpItemGeneration, goThroughGeneration,
                               forgiveCrimeGeneration, addBountyGeneration, payBountyGeneration, arrestPlayerGeneration, giveGoldGeneration, giveItemGeneration, npcTasksGeneration, followActorGeneration, combatActionsGeneration, vampireFeedGeneration, castSpellGeneration, goldRequestGeneration, rentRoomGeneration, hireCarriageGeneration, hireFerryGeneration, makeFollowerGeneration, chainId, inventoryDetailGeneration, openInventoryGeneration,
                               acceptGiftGeneration, trainingGeneration, useSoulGazeGeneration, returnBackHomeGeneration, seatOutcomesGeneration,
                               sleepOrdersGeneration](nlohmann::json& argBody) {
                if (returnBackHomeGeneration && ServerHandshake::get().returnBackHomeGeneration() != returnBackHomeGeneration) {
                    argBody.erase("return_back_home");
                }
                if (actionReceiptsGeneration && ServerHandshake::get().actionReceiptsGeneration() != actionReceiptsGeneration) {
                    argBody.erase(ActionReceipts::CAPABILITY);
                    argBody.erase("group_orders");
                    argBody.erase(SEAT_OUTCOME_CAPABILITY);
                    argBody.erase(CompanionOrders::SLEEP_CAPABILITY);
                    if (CastSpellRequest::clearExecutor(argBody)) {
                        spdlog::info("cast_spell_executor_dropped reason=action_receipts");
                    }
                }
                if (sleepOrdersGeneration && ServerHandshake::get().sleepOrdersGeneration() != sleepOrdersGeneration) {
                    argBody.erase(CompanionOrders::SLEEP_CAPABILITY);
                }
                if (seatOutcomesGeneration && ServerHandshake::get().seatOutcomesGeneration() != seatOutcomesGeneration) {
                    argBody.erase(SEAT_OUTCOME_CAPABILITY);
                }
                if (inspectSurroundingsGeneration && ServerHandshake::get().inspectSurroundingsGeneration() != inspectSurroundingsGeneration) {
                    if (argBody.erase(DialogueActions::SURROUNDINGS_ACTION) > 0) {
                        spdlog::info("inspect_surroundings_dropped reason=server_capability_changed");
                    }
                }
                if (checkInventoryGeneration && ServerHandshake::get().checkInventoryGeneration() != checkInventoryGeneration) {
                    if (argBody.erase(DialogueActions::CHECK_INVENTORY_ACTION) > 0) {
                        spdlog::info("check_inventory_dropped reason=server_capability_changed");
                    }
                }
                if (inventoryDetailGeneration && ServerHandshake::get().checkInventoryDetailGeneration() != inventoryDetailGeneration) {
                    auto dialogue = argBody.find("dialogue");
                    if (dialogue != argBody.end() && dialogue->is_object() && dialogue->erase("inventory_observation") > 0) {
                        spdlog::info("inventory_observation_dropped reason=server_capability_changed");
                    }
                }
                if (endConversationGeneration && ServerHandshake::get().endConversationGeneration() != endConversationGeneration) {
                    if (argBody.erase(EndConversation::CAPABILITY) > 0) {
                        spdlog::info("end_conversation_dropped reason=server_capability_changed");
                    }
                }
                if (sheatheWeaponGeneration && ServerHandshake::get().sheatheWeaponGeneration() != sheatheWeaponGeneration) {
                    if (argBody.erase(SheatheWeapon::CAPABILITY) > 0) {
                        spdlog::info("sheathe_weapon_dropped reason=server_capability_changed");
                    }
                }
                if (openInventoryGeneration && ServerHandshake::get().openInventoryGeneration() != openInventoryGeneration) {
                    if (argBody.erase(OpenInventory::OPEN_CAPABILITY) > 0) {
                        spdlog::info("open_inventory_dropped reason=server_capability_changed");
                    }
                }
                if (acceptGiftGeneration && ServerHandshake::get().acceptGiftGeneration() != acceptGiftGeneration) {
                    if (argBody.erase(OpenInventory::GIFT_CAPABILITY) > 0) {
                        spdlog::info("accept_gift_dropped reason=server_capability_changed");
                    }
                }
                if (useSoulGazeGeneration && ServerHandshake::get().useSoulGazeGeneration() != useSoulGazeGeneration) {
                    if (argBody.erase(UseSoulGaze::CAPABILITY) > 0) {
                        spdlog::info("use_soulgaze_dropped reason=server_capability_changed");
                    }
                }
                if (trainingGeneration && ServerHandshake::get().trainingGeneration() != trainingGeneration) {
                    if (argBody.erase(Training::CAPABILITY) > 0) {
                        spdlog::info("training_dropped reason=server_capability_changed");
                    }
                }
                if (equipGearGeneration && ServerHandshake::get().equipGearGeneration() != equipGearGeneration) {
                    if (argBody.erase(EquipGear::CAPABILITY) > 0) {
                        spdlog::info("equip_gear_dropped reason=server_capability_changed");
                    }
                }
                if (removeGearGeneration && ServerHandshake::get().removeGearGeneration() != removeGearGeneration) {
                    if (argBody.erase(EquipGear::REMOVE) > 0) {
                        spdlog::info("remove_gear_dropped reason=server_capability_changed");
                    }
                }
                if (consumeGeneration && ServerHandshake::get().consumeGeneration() != consumeGeneration) {
                    if (argBody.erase(ConsumeItem::CAPABILITY) > 0) {
                        spdlog::info("consume_dropped reason=server_capability_changed");
                    }
                }
                if (comeCloserGeneration && ServerHandshake::get().comeCloserGeneration() != comeCloserGeneration) {
                    if (argBody.erase(ComeCloser::CAPABILITY) > 0) {
                        spdlog::info("come_closer_dropped reason=server_capability_changed");
                    }
                }
                if (moveToGeneration && ServerHandshake::get().moveToGeneration() != moveToGeneration) {
                    const bool hadFlag = argBody.erase(ComeCloser::MOVE_CAPABILITY) > 0;
                    const bool hadTargets = argBody.erase(ComeCloser::MOVE_TARGETS) > 0;
                    if (hadFlag || hadTargets) {
                        spdlog::info("move_to_dropped reason=server_capability_changed");
                    }
                }
                if (setPaceGeneration && ServerHandshake::get().setPaceGeneration() != setPaceGeneration) {
                    const bool hadFlag = argBody.erase(FollowPace::CAPABILITY) > 0;
                    const bool hadOptions = argBody.erase(FollowPace::OPTIONS) > 0;
                    if (hadFlag || hadOptions) {
                        spdlog::info("set_pace_dropped reason=server_capability_changed");
                    }
                }
                if (travelToGeneration && ServerHandshake::get().travelToGeneration() != travelToGeneration) {
                    const bool hadFlag = argBody.erase(TravelDestinations::CAPABILITY) > 0;
                    const bool hadPlaces = argBody.erase(TravelDestinations::DESTINATIONS) > 0;
                    if (hadFlag || hadPlaces) {
                        spdlog::info("travel_to_dropped reason=server_capability_changed");
                    }
                }
                if (toastGeneration && ServerHandshake::get().toastGeneration() != toastGeneration) {
                    if (argBody.erase(Toast::CAPABILITY) > 0) {
                        spdlog::info("toast_dropped reason=server_capability_changed");
                    }
                }
                if (forgiveCrimeGeneration && ServerHandshake::get().forgiveCrimeGeneration() != forgiveCrimeGeneration) {
                    if (argBody.erase(ForgiveCrime::CAPABILITY) > 0) {
                        spdlog::info("forgive_crime_dropped reason=server_capability_changed");
                    }
                }
                if (addBountyGeneration && ServerHandshake::get().addBountyGeneration() != addBountyGeneration) {
                    if (argBody.erase(AddBounty::CAPABILITY) > 0) {
                        spdlog::info("add_bounty_dropped reason=server_capability_changed");
                    }
                }
                if (payBountyGeneration && ServerHandshake::get().payBountyGeneration() != payBountyGeneration) {
                    if (argBody.erase(PayBounty::CAPABILITY) > 0) {
                        spdlog::info("pay_bounty_dropped reason=server_capability_changed");
                    }
                }
                if (giveGoldGeneration && ServerHandshake::get().giveGoldToGeneration() != giveGoldGeneration) {
                    if (argBody.erase(GiveGoldTo::CAPABILITY) > 0) {
                        argBody.erase(GiveGoldTo::RECIPIENTS);
                        spdlog::info("give_gold_to_dropped reason=server_capability_changed");
                    }
                }
                if (takeHeldItemGeneration && ServerHandshake::get().takeHeldItemGeneration() != takeHeldItemGeneration) {
                    const bool hadFlag = argBody.erase(TakeHeldItem::CAPABILITY) > 0;
                    const bool hadItem = argBody.erase(TakeHeldItem::FIELD) > 0;
                    if (hadFlag || hadItem) {
                        spdlog::info("take_held_item_dropped reason=server_capability_changed");
                    }
                }
                if (pickUpItemGeneration && ServerHandshake::get().pickUpItemGeneration() != pickUpItemGeneration) {
                    const bool hadFlag = argBody.erase(PickUpItem::CAPABILITY) > 0;
                    const bool hadTargets = argBody.erase(PickUpItem::TARGETS) > 0;
                    if (hadFlag || hadTargets) {
                        spdlog::info("pick_up_item_dropped reason=server_capability_changed");
                    }
                }
                if (goThroughGeneration && ServerHandshake::get().goThroughGeneration() != goThroughGeneration) {
                    const bool hadFlag = argBody.erase(GoThrough::CAPABILITY) > 0;
                    const bool hadTargets = argBody.erase(GoThrough::TARGETS) > 0;
                    if (hadFlag || hadTargets) {
                        spdlog::info("go_through_dropped reason=server_capability_changed");
                    }
                }
                if (giveItemGeneration && ServerHandshake::get().giveItemToGeneration() != giveItemGeneration) {
                    const bool hadFlag = argBody.erase(GiveItemTo::CAPABILITY) > 0;
                    const bool hadRecipients = argBody.erase(GiveItemTo::RECIPIENTS) > 0;
                    const bool hadStacks = argBody.erase(GiveItemTo::STACKS) > 0;
                    if (hadFlag || hadRecipients || hadStacks) {
                        spdlog::info("give_item_to_dropped reason=server_capability_changed");
                    }
                }
                if (npcTasksGeneration && (ServerHandshake::get().npcTasksGeneration() != npcTasksGeneration ||
                    ServerHandshake::get().actionReceiptsGeneration() != npcTasksGeneration)) {
                    if (argBody.erase(NpcTasks::CAPABILITY) > 0) {
                        argBody.erase("npc_schedules");
                        argBody.erase("skyrim_routines");
                        NpcTasks::get().withdrawOffer(chainId);
                        spdlog::info("npc_tasks_dropped reason=server_capability_changed");
                    }
                }
                if (goldRequestGeneration && ServerHandshake::get().takeGoldFromPlayerGeneration() != goldRequestGeneration &&
                    argBody.erase(ConfirmedTrading::GOLD_CAPABILITY) > 0) {
                    ConfirmedTrading::get().disallowGold(chainId);
                    spdlog::info("take_gold_from_player_dropped reason=server_capability_changed");
                }
                if (rentRoomGeneration && ServerHandshake::get().rentRoomGeneration() != rentRoomGeneration &&
                    argBody.erase(RoomRental::CAPABILITY) > 0) {
                    RoomRental::get().withdrawOffer(chainId);
                    spdlog::info("rent_room_dropped reason=server_capability_changed");
                }
                if (makeFollowerGeneration && ServerHandshake::get().makeFollowerGeneration() != makeFollowerGeneration &&
                    argBody.erase(MakeFollower::CAPABILITY) > 0) {
                    MakeFollower::get().withdrawOffer(chainId);
                }
                const bool carriageLost = hireCarriageGeneration && ServerHandshake::get().hireCarriageGeneration() != hireCarriageGeneration &&
                    argBody.erase(HireCarriage::CAPABILITY) > 0;
                const bool ferryLost = hireFerryGeneration && ServerHandshake::get().hireFerryGeneration() != hireFerryGeneration &&
                    argBody.erase(HireCarriage::FERRY_CAPABILITY) > 0;
                if (carriageLost) {
                    argBody.erase(HireCarriage::DESTINATIONS);
                }
                if (ferryLost) {
                    argBody.erase(HireCarriage::FERRY_DESTINATIONS);
                }
                if ((carriageLost || ferryLost) && !argBody.contains(HireCarriage::CAPABILITY) && !argBody.contains(HireCarriage::FERRY_CAPABILITY)) {
                    HireCarriage::get().withdrawOffer(chainId);
                }
                if (combatActionsGeneration && ServerHandshake::get().combatActionsGeneration() != combatActionsGeneration) {
                    bool hadAny = false;
                    for (const char* key : {CombatActions::ATTACK, CombatActions::BRAWL, CombatActions::SURRENDER, CombatActions::TARGETS}) {
                        hadAny = argBody.erase(key) > 0 || hadAny;
                    }
                    if (hadAny) {
                        CombatActions::get().withdrawOffer(chainId);
                        spdlog::info("combat_actions_dropped reason=server_capability_changed");
                    }
                }
                if (vampireFeedGeneration && ServerHandshake::get().vampireFeedGeneration() != vampireFeedGeneration) {
                    const bool hadFlag = argBody.erase(VampireFeed::CAPABILITY) > 0;
                    const bool hadTargets = argBody.erase(VampireFeed::TARGETS) > 0;
                    if (hadFlag || hadTargets) {
                        VampireFeed::get().withdrawOffer(chainId);
                        spdlog::info("vampire_feed_dropped reason=server_capability_changed");
                    }
                }
                if (followActorGeneration && ServerHandshake::get().followActorGeneration() != followActorGeneration) {
                    const bool hadFlag = argBody.erase(FollowActor::CAPABILITY) > 0;
                    const bool hadTargets = argBody.erase(FollowActor::TARGETS) > 0;
                    if (hadFlag || hadTargets) {
                        spdlog::info("follow_actor_dropped reason=server_capability_changed");
                    }
                }
                if (castSpellGeneration && ServerHandshake::get().castSpellGeneration() != castSpellGeneration &&
                    CastSpellRequest::drop(argBody)) {
                    CastSpellCapture::get().withdrawOffer(chainId);
                    spdlog::info("cast_spell_dropped reason=server_capability_changed");
                }
                if (arrestPlayerGeneration && ServerHandshake::get().arrestPlayerGeneration() != arrestPlayerGeneration) {
                    if (argBody.erase(ArrestPlayer::CAPABILITY) > 0) {
                        spdlog::info("arrest_player_dropped reason=server_capability_changed");
                    }
                }
                if (powerGeneration && ServerHandshake::get().actorPowerObservationGeneration() != powerGeneration) {
                    argBody.erase("actor_power_observation");
                    spdlog::info("actor_power_observation_dropped reason=server_capability_changed");
                }
                if (equipmentGeneration && ServerHandshake::get().nearbyEquippedItemsGeneration() != equipmentGeneration) {
                    argBody.erase("nearby_equipped_items");
                    spdlog::info("nearby_equipped_items_dropped reason=server_capability_changed");
                }
                if (factionGeneration) {
                    // Only this field is removed. The reason names the first check that failed.
                    const char* reason = nullptr;
                    if (ServerHandshake::get().nearbyActorFactionsGeneration() != factionGeneration) {
                        reason = "server_capability_changed";
                    } else if (!LoadEpoch::matches(factionSession)) {
                        reason = "load_changed";
                    }
                    if (reason) {
                        argBody.erase("nearby_actor_factions");
                        spdlog::info("nearby_actor_factions_dropped reason={}", reason);
                    }
                }
                if (narrationPartsGeneration && ServerHandshake::get().inlineNarrationPartsGeneration() != narrationPartsGeneration) {
                    if (argBody.erase("inline_narration_parts") > 0) {
                        spdlog::info("inline_narration_parts_dropped reason=server_capability_changed");
                    }
                }
                if (narrationReceiptsGeneration) {
                    const auto parts = ServerHandshake::get().inlineNarrationPartsGeneration();
                    const auto receipts = ServerHandshake::get().inlineNarrationPartReceiptsGeneration();
                    if (!parts || !receipts || *parts != *narrationPartsGeneration || *receipts != *narrationReceiptsGeneration) {
                        const bool hadReceipts = argBody.erase("inline_narration_part_receipts") > 0;
                        const bool hadCheckpoint = argBody.erase("inline_narration_checkpoint") > 0;
                        if (hadReceipts || hadCheckpoint) {
                            spdlog::info("inline_narration_part_receipts_dropped reason=server_capability_changed");
                        }
                    }
                }
            };
        }
        // dialogue_target_equipment has its own check, run after the ones above on the same worker step.
        if (targetEquipment) {
            preparePower = [previous = std::move(preparePower), turn = std::move(*targetEquipment)](nlohmann::json& argBody) {
                if (previous) {
                    previous(argBody);
                }
                DialogueTargetEquipment::prepare(argBody, turn);
            };
        }
        std::optional<bool> queued;
        if (argVoiceTakeId != 0) {
            queued = PushToTalk::get().postVoice(argVoiceTakeId, std::move(body), onAnswer, argSession, chainId, std::move(preparePower));
            if (!queued) {
                CompanionOrders::get().withdrawOffer(chainId);
                ConfirmedTrading::get().withdrawOffer(chainId);
                RoomRental::get().withdrawOffer(chainId);
                HireCarriage::get().withdrawOffer(chainId);
                MakeFollower::get().withdrawOffer(chainId);
                SheatheWeapon::get().withdrawOffer(chainId);
                UseSoulGaze::get().withdrawOffer(chainId);
                OpenInventory::get().withdrawOffer(chainId);
                Training::get().withdrawOffer(chainId);
                ComeCloser::get().withdrawOffer(chainId);
                FollowPace::get().withdrawOffer(chainId);
                EquipGear::get().withdrawOffer(chainId);
                EquipGear::remover().withdrawOffer(chainId);
                ConsumeItem::get().withdrawOffer(chainId);
                Toast::get().withdrawOffer(chainId);
                ForgiveCrime::get().withdrawOffer(chainId);
                AddBounty::get().withdrawOffer(chainId);
                PayBounty::get().withdrawOffer(chainId);
                ArrestPlayer::get().withdrawOffer(chainId);
                GiveGoldTo::get().withdrawOffer(chainId);
                GiveItemTo::get().withdrawOffer(chainId);
                NpcTasks::get().withdrawOffer(chainId);
                TakeHeldItem::get().withdrawOffer(chainId);
                PickUpItem::get().withdrawOffer(chainId);
                GoThrough::get().withdrawOffer(chainId);
                FollowActor::get().withdrawOffer(chainId);
                CombatActions::get().withdrawOffer(chainId);
                VampireFeed::get().withdrawOffer(chainId);
                CastSpellCapture::get().withdrawOffer(chainId);
                auto ticket = observationTicket;
                observationGeneration.compare_exchange_strong(ticket, observationTicket + 1);
                spdlog::info("push_to_talk_discarded take={} reason=invalidated_before_queue", argVoiceTakeId);
                return false;
            }
        } else {
            if (!argKeepSpeechOrder) {
                SpeakerManager::get().setReadingChain(chainId);
            }
            queued = ApiClient::get().post(scene ? OBSERVE_PATH : REQUEST_PATH, std::move(body), onAnswer, argSession.localEpoch, {},
                std::move(preparePower));
        }
        // The player's line is shown only once it is really on its way, so a refused line never
        // appears as said and a retry never shows it twice.
        if (*queued) {
            // Only the player's own turns: an observation the NPC comments on was not said to it.
            if (directPlayerLine || continueTurn) {
                ConversationManners::giveAttention(*argListener, chainId);
                if (trackVrTurn) {
                    VrWrist::queued(chainId, *argListener);
                } else if (Config::get().vr) {
                    VrWrist::cancel();
                }
            }
            spdlog::info("dialogue_request_queued listener={:08X} chain_id={} conversation_id={} session_id={} message_id={} group={}",
                argListener->GetFormID(), Log::shown(chainId), conversationId, Log::shown(argSession.sessionId),
                argActionMessageId > 0 ? std::to_string(argActionMessageId) : std::string("-"), groupRids.size());
            // A full plugin turn shows its line only when the plugin gave the player's words (never the marker).
            // Auto Chat sends an instruction. Only the server's rewritten line belongs in the transcript and subtitles.
            if (!scene && !autoChat && (!argPluginTurn || argPluginTurn->showLine)) {
                ChatView::addLine(playerName, argText, "player", false, directPlayerLine ? "player:" + chainId : std::string());
                if (showTyped) {
                    SpeakerManager::showTypedLine(player, argText, chainId);
                }
            }
            ChatView::setStatus("Waiting for " + listenerName + "...");
        } else {
            CompanionOrders::get().withdrawOffer(chainId);
            ConfirmedTrading::get().withdrawOffer(chainId);
            RoomRental::get().withdrawOffer(chainId);
            HireCarriage::get().withdrawOffer(chainId);
            MakeFollower::get().withdrawOffer(chainId);
            SheatheWeapon::get().withdrawOffer(chainId);
            UseSoulGaze::get().withdrawOffer(chainId);
            OpenInventory::get().withdrawOffer(chainId);
            Training::get().withdrawOffer(chainId);
            ComeCloser::get().withdrawOffer(chainId);
            FollowPace::get().withdrawOffer(chainId);
            EquipGear::get().withdrawOffer(chainId);
            EquipGear::remover().withdrawOffer(chainId);
            ConsumeItem::get().withdrawOffer(chainId);
            Toast::get().withdrawOffer(chainId);
            ForgiveCrime::get().withdrawOffer(chainId);
            AddBounty::get().withdrawOffer(chainId);
            PayBounty::get().withdrawOffer(chainId);
            ArrestPlayer::get().withdrawOffer(chainId);
            GiveGoldTo::get().withdrawOffer(chainId);
            GiveItemTo::get().withdrawOffer(chainId);
            NpcTasks::get().withdrawOffer(chainId);
            TakeHeldItem::get().withdrawOffer(chainId);
            PickUpItem::get().withdrawOffer(chainId);
            GoThrough::get().withdrawOffer(chainId);
            FollowActor::get().withdrawOffer(chainId);
            CombatActions::get().withdrawOffer(chainId);
            VampireFeed::get().withdrawOffer(chainId);
            CastSpellCapture::get().withdrawOffer(chainId);
            auto ticket = observationTicket;
            observationGeneration.compare_exchange_strong(ticket, observationTicket + 1);
            tellPlayer("The server queue is full; try again.");
        }
        return *queued;
    }

    static RpcOutcome takeObservationSnapshot(const nlohmann::json& params, nlohmann::json ObservationTurn::*field) {
        // Only the admitted turn can take the snapshot, once. This handler runs on the socket thread.
        const auto unavailable = RpcOutcome::failure("observation_unavailable", "The dialogue observation is no longer available.");
        std::lock_guard lock(observationMutex);
        if (!observationTurn) {
            return unavailable;
        }
        auto& turn = *observationTurn;
        const auto turnIsCurrent = [generation = turn.generation, epoch = turn.session.localEpoch, expires = turn.expires] {
            return observationGeneration.load() == generation && LoadEpoch::isReady(epoch) &&
                std::chrono::steady_clock::now() < expires;
        };
        const auto current = [turnIsCurrent, nearby = field == &ObservationTurn::nearbyItems, scene = turn.nearbyScene] {
            return turnIsCurrent() && (!nearby || nearbySceneGeneration.load() == scene);
        };
        if (!turnIsCurrent() || !LoadEpoch::matches(turn.session) ||
            ServerSocket::get().connectionEpoch() != turn.connection || ServerSocket::get().clientId() != turn.socketId) {
            observationTurn.reset();
            return unavailable;
        }
        if (!current()) {
            return unavailable;
        }
        for (auto field = turn.origin.begin(); field != turn.origin.end(); ++field) {
            const auto supplied = params.find(field.key());
            if (supplied == params.end() || *supplied != field.value()) {
                return unavailable;
            }
        }
        const auto requestId = params.find("request_id");
        if (requestId == params.end() || !requestId->is_string() || requestId->get_ref<const std::string&>().empty() ||
            requestId->get_ref<const std::string&>().size() > 128) {
            return unavailable;
        }
        const auto agent = AgentRegistry::get().findRequest(turn.origin["owner_rid"].get_ref<const std::string&>(),
            turn.session.sessionId, turn.registrationId);
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId != turn.origin["character_id"] || !turnIsCurrent()) {
            observationTurn.reset();
            return unavailable;
        }
        auto& snapshot = turn.*field;
        if (!current() || snapshot.is_null() || (field == &ObservationTurn::nearbyItems &&
            (!params.contains("cell_rid") || params["cell_rid"] != snapshot["cell_rid"]))) {
            return unavailable;
        }
        auto result = std::exchange(snapshot, nullptr);
        result.update(turn.origin);
        result["capture_gamets"] = turn.origin["gamets"];
        result["capture_gametm"] = turn.origin["gametm"];
        result["request_id"] = *requestId;
        if (turn.factions.is_null() && turn.nearbyItems.is_null()) {
            observationTurn.reset();
        }
        auto outcome = RpcOutcome::success(std::move(result));
        outcome.canSend = current;
        return outcome;
    }

    void DialogueRequests::pollJournalFollower(RE::PlayerCharacter& player) {
        // Use the qualified player update to keep a worker-safe witness for this exact turn.
        journalUpdateReady = true;
        std::lock_guard lock(observationMutex);
        const auto ticket = journalTurn ? journalTurn->validationRequested.load() : 0;
        if (journalTurn && ((journalTurn->requestId.empty() && Clock::now() >= journalTurn->captureExpires) ||
            Clock::now() >= journalTurn->captureExpires + std::chrono::minutes(2) ||
            !LoadEpoch::matches(journalTurn->session) ||
            !journalFollowerCurrent(*journalTurn, player, MAX_LISTENER_DISTANCE))) {
            journalTurn->validatedAt = Clock::time_point{};
            journalTurn.reset();
        }
        if (journalTurn) {
            journalTurn->validatedAt = Clock::now();
            journalTurn->validationPassed = ticket;
        }
    }

    RpcOutcome DialogueRequests::takeJournalSnapshot(const nlohmann::json& params) {
        // Only the exact admitted request can consume this turn. Copy the witness before reading Skyrim.
        // An invalidated turn cannot queue a result after capture.
        const auto unavailable = RpcOutcome::failure("journal_unavailable", "The follower journal is unavailable.");
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !ActorCondition::onMainThread()) {
            return unavailable;
        }
        std::shared_ptr<JournalTurn> turn;
        {
            std::lock_guard lock(observationMutex);
            turn = journalTurn;
            const auto request = params.find("request_id");
            if (!turn || !journalTurnCurrent(*turn) || Clock::now() >= turn->captureExpires ||
                !turn->requestId.empty() || ServerSocket::get().clientId() != turn->socketId ||
                request == params.end() || !request->is_string() || request->get_ref<const std::string&>().empty() ||
                request->get_ref<const std::string&>().size() > 128) {
                return unavailable;
            }
            for (auto field = turn->origin.begin(); field != turn->origin.end(); ++field) {
                const auto supplied = params.find(field.key());
                if (supplied == params.end() || *supplied != field.value()) {
                    return unavailable;
                }
            }
            turn->requestId = request->get<std::string>();
        }
        if (!journalFollowerCurrent(*turn, *player, MAX_LISTENER_DISTANCE)) {
            return unavailable;
        }
        auto snapshot = QuestJournal::read(*player);
        if (!snapshot || !journalTurnCurrent(*turn) || !journalFollowerCurrent(*turn, *player, MAX_LISTENER_DISTANCE)) {
            return unavailable;
        }
        auto result = turn->origin;
        result["request_id"] = turn->requestId;
        result["complete"] = snapshot->complete;
        result["objectives"] = std::move(snapshot->objectives);
        auto outcome = RpcOutcome::success(std::move(result));
        outcome.canSend = [turn] { return journalTurnCurrent(*turn); };
        return outcome;
    }

    bool DialogueRequests::bindJournalReply(SpeechLine& line, const nlohmann::json& result) {
        // Keep grounded speech tied to the exact admitted actor and request through output.
        std::lock_guard lock(observationMutex);
        const auto turn = journalTurn;
        if (!turn || turn->requestId.empty() || line.requestId != turn->requestId ||
            line.chainId != turn->origin["chain_id"].get_ref<const std::string&>() || line.listenerId != SpeechLine::PLAYER_ID ||
            ReferenceResolver::toRid(line.speakerId) != turn->origin["owner_rid"].get_ref<const std::string&>() ||
            result.value("speaker_character_id", nlohmann::json()) != turn->origin["character_id"] ||
            !journalTurnCurrent(*turn)) {
            return false;
        }
        line.journalCurrent = [turn] { return journalTurnCurrent(*turn); };
        line.journalActorsCurrent = [turn] {
            // Only the speech worker waits. Skyrim's qualified update supplies a fresh actor witness.
            const auto ticket = ++turn->validationRequested;
            const auto deadline = Clock::now() + std::chrono::milliseconds(250);
            while (journalTurnCurrent(*turn) && Clock::now() < deadline) {
                if (turn->validationPassed.load() == ticket) {
                    return true;
                }
                std::this_thread::sleep_for(std::chrono::milliseconds(5));
            }
            return false;
        };
        const auto report = std::move(line.onEnded);
        line.onEnded = [turn, report](SpeechOutcome outcome) {
            {
                std::lock_guard lock(observationMutex);
                if (journalTurn == turn) {
                    turn->validatedAt = Clock::time_point{};
                    journalTurn.reset();
                }
            }
            if (report) {
                report(outcome);
            }
        };
        return true;
    }

    RpcOutcome DialogueRequests::takeFactionSnapshot(const nlohmann::json& params) {
        // Consume the faction value independently of the nearby item sample.
        return takeObservationSnapshot(params, &ObservationTurn::factions);
    }

    RpcOutcome DialogueRequests::takeNearbyItemSnapshot(const nlohmann::json& params) {
        // Consume only the exact turn's nearby item sample without calling into Skyrim.
        return takeObservationSnapshot(params, &ObservationTurn::nearbyItems);
    }

    void DialogueRequests::invalidateNearbyScene(RE::FormID actorId) {
        // Cell event payloads invalidate only nearby objects. The faction snapshot remains usable.
        if (actorId == SpeechLine::PLAYER_ID || (actorId != 0 && actorId == nearbyObserver.load())) {
            ++nearbySceneGeneration;
        }
        // A change of place ends a group. This signal may arrive off the game thread,
        // so the group is checked, and visibly ended when the cell really changed, in a game-thread task.
        if (actorId == SpeechLine::PLAYER_ID && groupSelected.load()) {
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, []() {
                    auto*      player = RE::PlayerCharacter::GetSingleton();
                    const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
                    if (player && session) {
                        static_cast<void>(currentGroup(*session, *player));
                    }
                });
            }
        }
    }

    nlohmann::json DialogueRequests::groupChoices(const LoadSession& argSession, bool argMembersOnly) {
        // Members first, so a full list still shows every one of them, then the nearest other candidates.
        auto          choices = nlohmann::json::array();
        auto*         player = RE::PlayerCharacter::GetSingleton();
        std::uint64_t connection = 0;
        RE::FormID    cell = 0;
        if (player) {
            const auto& group = currentGroup(argSession, *player);
            // The conversation the list belongs to: a choice from it counts only while both stay the same.
            connection = playerConversation.connection;
            cell = playerConversation.cell;
            for (const auto& member : group) {
                if (const auto actor = member.handle.get()) {
                    choices.push_back({{"rid", member.rid}, {"name", member.name}, {"selected", true},
                        {"distance", static_cast<std::int64_t>(distanceToPlayer(actor.get()))}});
                }
            }
            // A distance refresh already checks eligibility on the visible actors.
            if (!argMembersOnly) {
                for (const auto& candidate : groupCandidates(argSession)) {
                    if (choices.size() >= MAX_GROUP_CHOICES) {
                        break;
                    }
                    if (std::ranges::none_of(group, [&candidate](const GroupMember& argMember) { return argMember.rid == candidate.rid; })) {
                        choices.push_back({{"rid", candidate.rid}, {"name", candidate.name}, {"selected", false}});
                    }
                }
            }
        }
        return {{"limit", memberLimit()}, {"choices", std::move(choices)}, {"connection", std::to_string(connection)},
            {"cell", std::to_string(cell)}};
    }

    bool DialogueRequests::setGroupMember(const std::string& argRid, bool argSelected, const LoadSession& argSession, std::uint64_t argConnection,
        RE::FormID argCell, std::string& argProblem) {
        // A choice made in the chat is checked again here: the list it came from may be out of date, or
        // belong to a server connection or player cell that has since been replaced.
        auto*       player = RE::PlayerCharacter::GetSingleton();
        const auto* conversation = player ? liveConversation(argSession, *player) : nullptr;
        if (!conversation) {
            argProblem = "A group conversation needs a connected game.";
            return false;
        }
        if (conversation->connection != argConnection || conversation->cell != argCell) {
            spdlog::info("chat_command_refused action=group reason=other_conversation rid={}", argRid);
            argProblem = "The group list was out of date. Choose again.";
            return false;
        }
        static_cast<void>(currentGroup(argSession, *player));
        playerConversation.voiceFocus = {};
        playerConversation.focusId = 0;
        auto&      group = playerConversation.group;
        const auto found = std::ranges::find(group, argRid, &GroupMember::rid);
        if (!argSelected) {
            if (found != group.end()) {
                spdlog::info("dialogue_group_member_removed rid={} conversation_id={}", argRid, playerConversation.id);
                if (ConversationRegistry::enabled()) {
                    playerConversation.excluded.insert(found->formId);
                }
                group.erase(found);
            }
            groupSelected = !group.empty();
            return true;
        }
        if (found != group.end()) {
            return true;
        }
        if (group.size() >= memberLimit()) {
            argProblem = ConversationRegistry::enabled() ? "This group is full. Remove a member first." : "A group conversation has at most three NPCs.";
            return false;
        }
        auto       candidates = groupCandidates(argSession);
        const auto candidate = std::ranges::find(candidates, argRid, &GroupMember::rid);
        if (candidate == candidates.end()) {
            argProblem = "That NPC can no longer join the conversation.";
            return false;
        }
        spdlog::info("dialogue_group_member_added rid={} conversation_id={} members={}", argRid, playerConversation.id, group.size() + 1);
        if (DirectorSceneRequest::reservedForScene(argRid) || std::ranges::any_of(sampling.background, [&](const auto& nearby) {
            return std::ranges::find(nearby.group, argRid, &GroupMember::rid) != nearby.group.end();
        })) {
            argProblem = DirectorSceneRequest::reservedForScene(argRid) ? "This NPC is busy in a scene right now."
                                                                        : "This NPC is talking with others. Aim at it and talk to it first.";
            return false;
        }
        playerConversation.excluded.erase(candidate->formId);
        candidate->joined = ++groupJoins;
        group.push_back(std::move(*candidate));
        groupSelected = true;
        return true;
    }

    bool DialogueRequests::isGroupMember(const std::string& argRid, std::uint64_t argJoined) {
        // Read against the game being played now; a group of an earlier game or cell is ended here. Only the
        // same joining counts, so a member removed and chosen again mid-chain stays out of that chain.
        auto*      player = RE::PlayerCharacter::GetSingleton();
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!player || !session) {
            return false;
        }
        return std::ranges::any_of(currentGroup(*session, *player), [&](const GroupMember& argMember) {
            return argMember.rid == argRid && argMember.joined == argJoined;
        });
    }

    void DialogueRequests::onRefused(const ApiResponse& argResponse, const std::string& argListenerName, const LoadSession& argSession) {
        // API worker: reads only the answer and its own copy of the session. The chat is told from the
        // game thread, and only while that session is still the one being played. A 409
        // origin_required comes from a server older than this client (it wants the old load identity),
        // so the player is told to update both together. Nothing is resent.
        const auto& body = argResponse.body;
        const bool  serverTooOld = argResponse.status == 409 && body.is_object() && body.value("error", nlohmann::json()) == "origin_required";
        // Auto Chat could not write the player's line; the server recorded and answered nothing.
        const bool  autoChatUnavailable = argResponse.status == 409 && body.is_object() && body.value("error", nlohmann::json()) == "auto_chat_unavailable";
        // The server's Auto Chat setting is off (reason "off"); older servers send no reason.
        const bool  autoChatOff = autoChatUnavailable && body.value("reason", nlohmann::json()) == "off";
        spdlog::warn("dialogue_request_failed status={} server_too_old={} auto_chat_unavailable={} epoch={} session_id={} {}", argResponse.status, serverTooOld,
            autoChatUnavailable, argSession.localEpoch, Log::shown(argSession.sessionId), Log::correlation(body).format());
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::error("dialogue_refusal_undelivered epoch={} error=no_task_interface", argSession.localEpoch);
            return;
        }
        try {
            GameTask::add(tasks, [argListenerName, argSession, serverTooOld, autoChatUnavailable, autoChatOff]() {
                if (!LoadEpoch::matches(argSession)) {
                    return;
                }
                ChatView::setStatus({});
                if (autoChatUnavailable) {
                    tellPlayer(autoChatOff ? AUTO_CHAT_OFF_NOTICE : AUTO_CHAT_UNAVAILABLE_NOTICE);
                    return;
                }
                tellPlayer(serverTooOld ? std::string(SERVER_MISMATCH_NOTICE) : argListenerName + " did not get your words (server error).");
            });
        } catch (const std::exception& argError) {
            spdlog::error("dialogue_refusal_undelivered epoch={} error={}", argSession.localEpoch, argError.what());
        } catch (...) {
            spdlog::error("dialogue_refusal_undelivered epoch={} error=unknown", argSession.localEpoch);
        }
    }

    void DialogueRequests::cancelReplies() {
        SpeakerManager::get().cancelFiller();
        VanillaQuestDialogue::get().invalidate("player_cancel");
        ConversationManners::releaseAttention("player_cancel");
        EndConversation::get().trackTurn({}, std::nullopt);
        DialogueActions::get().noteDirectLine({}, "player_cancel");
        SheatheWeapon::get().noteDirectLine({}, std::nullopt);
        UseSoulGaze::get().cancel("player_cancel");
        UseSoulGaze::get().noteDirectLine({}, std::nullopt);
        OpenInventory::get().noteDirectLine({}, std::nullopt, std::nullopt);
        Training::get().noteDirectLine({}, std::nullopt);
        ComeCloser::get().noteDirectLine({}, std::nullopt);
        FollowPace::get().noteDirectLine({}, std::nullopt);
        EquipGear::get().noteDirectLine({}, std::nullopt);
        EquipGear::remover().noteDirectLine({}, std::nullopt);
        ConsumeItem::get().noteDirectLine({}, std::nullopt);
        Toast::get().noteDirectLine({}, std::nullopt);
        NarratorActions::get().noteDirectLine("player_cancel");
        ForgiveCrime::get().noteDirectLine({}, std::nullopt);
        AddBounty::get().noteDirectLine({}, std::nullopt);
        PayBounty::get().noteDirectLine({}, std::nullopt);
        ArrestPlayer::get().noteDirectLine({}, std::nullopt);
        GiveGoldTo::get().noteDirectLine({}, std::nullopt);
        GiveItemTo::get().noteDirectLine({}, std::nullopt);
        NpcTasks::get().noteDirectLine({}, std::nullopt);
        TakeHeldItem::get().noteDirectLine({}, std::nullopt);
        PickUpItem::get().noteDirectLine({}, std::nullopt);
        GoThrough::get().noteDirectLine({}, std::nullopt);
        FollowActor::get().noteDirectLine({}, std::nullopt);
        CombatActions::get().noteDirectLine({}, std::nullopt);
        VampireFeed::get().noteDirectLine({}, std::nullopt);
        CastSpellCapture::get().noteDirectLine({}, std::nullopt);
        invalidateCompanionComment();
        invalidateObservation();
        // An order not yet applied is dropped; one already applied stays.
        CompanionOrders::get().cancelPending("player_cancel");
        ConfirmedTrading::get().cancelPending("player_cancel");
        // Same save: a room whose grant has started is rolled back here, not discarded.
        RoomRental::get().cancelPending("player_cancel");
        HireCarriage::get().cancel("player_cancel");
        MakeFollower::get().cancel("player_cancel");
        // Hold replies before stopping playback so an in-flight fetch cannot bring back the old turn.
        const auto ticket = DialogueResults::holdOlderReplies();
        SpeakerManager::get().stopAll(!ConversationRegistry::enabled());
        ChatView::setStatus({});
        tellPlayer("Reply cancelled.");
        const auto originEpoch = LoadEpoch::ready();
        if (originEpoch == 0) {
            return;
        }
        postCancel("player_cancel", ticket, originEpoch);
    }

    void DialogueRequests::cancelObjectReply() {
        // Hold replies before asking the server, so an in-flight fetch cannot bring the lost object's reply back.
        const auto originEpoch = LoadEpoch::ready();
        if (originEpoch == 0) {
            return;
        }
        const auto ticket = DialogueResults::holdOlderReplies();
        ChatView::setStatus({});
        postCancel("object_changed", ticket, originEpoch);
    }

    void DialogueRequests::cancelRepliesForMicrophone() {
        SpeakerManager::get().cancelFiller();
        ConversationManners::releaseAttention("push_to_talk");
        EndConversation::get().trackTurn({}, std::nullopt);
        DialogueActions::get().noteDirectLine({}, "push_to_talk");
        SheatheWeapon::get().noteDirectLine({}, std::nullopt);
        UseSoulGaze::get().cancel("push_to_talk");
        UseSoulGaze::get().noteDirectLine({}, std::nullopt);
        OpenInventory::get().noteDirectLine({}, std::nullopt, std::nullopt);
        Training::get().noteDirectLine({}, std::nullopt);
        ComeCloser::get().noteDirectLine({}, std::nullopt);
        FollowPace::get().noteDirectLine({}, std::nullopt);
        EquipGear::get().noteDirectLine({}, std::nullopt);
        EquipGear::remover().noteDirectLine({}, std::nullopt);
        ConsumeItem::get().noteDirectLine({}, std::nullopt);
        Toast::get().noteDirectLine({}, std::nullopt);
        NarratorActions::get().noteDirectLine("push_to_talk");
        ForgiveCrime::get().noteDirectLine({}, std::nullopt);
        AddBounty::get().noteDirectLine({}, std::nullopt);
        PayBounty::get().noteDirectLine({}, std::nullopt);
        ArrestPlayer::get().noteDirectLine({}, std::nullopt);
        GiveGoldTo::get().noteDirectLine({}, std::nullopt);
        GiveItemTo::get().noteDirectLine({}, std::nullopt);
        NpcTasks::get().noteDirectLine({}, std::nullopt);
        TakeHeldItem::get().noteDirectLine({}, std::nullopt);
        PickUpItem::get().noteDirectLine({}, std::nullopt);
        GoThrough::get().noteDirectLine({}, std::nullopt);
        FollowActor::get().noteDirectLine({}, std::nullopt);
        CombatActions::get().noteDirectLine({}, std::nullopt);
        VampireFeed::get().noteDirectLine({}, std::nullopt);
        CastSpellCapture::get().noteDirectLine({}, std::nullopt);
        invalidateCompanionComment();
        CombatBark::get().invalidate("push_to_talk");
        invalidateObservation();
        CompanionOrders::get().cancelPending("push_to_talk");
        ConfirmedTrading::get().cancelPending("push_to_talk");
        // Same save: a room whose grant has started is rolled back here, not discarded.
        RoomRental::get().cancelPending("push_to_talk");
        HireCarriage::get().cancel("push_to_talk");
        MakeFollower::get().cancel("push_to_talk");
        // Until a session is ready no line of this game was sent, so there is no reply to cancel.
        ChatView::setStatus({});
        const auto originEpoch = LoadEpoch::ready();
        if (originEpoch == 0) {
            return;
        }
        postCancel("push_to_talk", DialogueResults::holdOlderReplies(), originEpoch);
    }

    void DialogueRequests::cancelRepliesForCombat() {
        SpeakerManager::get().cancelFiller();
        // The speaker is told first, so the sentence being heard survives the cancellation that follows.
        // Combat barks and post-combat comments use their own server scopes and are not touched.
        SpeakerManager::get().dropWaitingLines();
        // A voice take in progress cancelled the older replies when it began. Cancelling again now would
        // throw away the words the player is saying.
        auto& ptt = PushToTalk::get();
        {
            std::lock_guard lock(ptt.mutex);
            if (ptt.queuedPress || ptt.pending || ptt.transcript || ptt.heldTake || ptt.activeTake) {
                return;
            }
        }
        ConversationManners::releaseAttention("combat");
        ChatView::setStatus({});
        if (const auto originEpoch = LoadEpoch::ready()) {
            postCancel("combat_started", DialogueResults::holdOlderReplies(), originEpoch);
        }
    }

    void DialogueRequests::postCancel(const char* argReason, std::uint64_t argTicket, std::uint64_t argOriginEpoch) {
        // Queued behind earlier requests and ahead of later fetches, so once it is answered no fetch
        // can return a reply it cancelled. A full queue or failed answer leaves the fence up.
        // argOriginEpoch is the non-zero epoch the caller checked, so a newer load withdraws it.
        const auto session = LoadEpoch::sessionOf(argOriginEpoch);
        if (!session) {
            return;
        }
        SpeakerManager::get().setReadingChain({});
        // A full plugin turn whose reply this cancel stops ends now, not at the server's turn expiry.
        PluginTurns::get().onRepliesCancelled(argReason);
        nlohmann::json body = {{"type", "dialogue.cancel"}, {"playthrough_id", session->playthroughId}, {"session_id", session->sessionId},
            {"gamets", SaveState::currentGamets()}, {"gametm", ContextEvents::currentGametm()}, {"reason", argReason}};
        const auto sessionId = session->sessionId;
        if (ConversationRegistry::enabled()) {
            std::lock_guard lock(identityMutex);
            if (playerSession != sessionId || playerId.empty()) {
                // There was no player exchange on this load. Never widen that to a global cancel.
                DialogueResults::releaseOlderReplies(argTicket);
                return;
            }
            body["conversation_id"] = playerId;
        }
        const auto onAnswer = [argReason, argTicket, sessionId](const ApiResponse& argResponse) {
            if (argResponse.status == 200) {
                DialogueResults::releaseOlderReplies(argTicket);
                spdlog::info("dialogue_cancelled reason={} session_id={} {}", argReason, Log::shown(sessionId), Log::answer(argResponse.body));
            } else {
                spdlog::warn("dialogue_cancel_failed reason={} status={} error_code={} session_id={} {}", argReason, argResponse.status,
                    Log::shown(argResponse.error), Log::shown(sessionId), Log::answer(argResponse.body));
            }
        };
        const bool queued = ApiClient::get().post(CANCEL_PATH, std::move(body), onAnswer, argOriginEpoch);
        if (!queued) {
            spdlog::warn("dialogue_cancel_failed reason={} status=0 error=not_queued session_id={}", argReason, Log::shown(sessionId));
        }
    }

    std::string DialogueRequests::describeTarget(std::uint32_t& argActorHandle, std::string& argRid) {
        // Resolve the name, portrait and Scene row from the same typed-line listener. Objects and absent listeners have no actor texture.
        argActorHandle = 0;
        argRid.clear();
        // Shown in the chat header when it opens; empty when nobody would answer, which the chat shows as
        // No target with Send and Direct disabled. An object NPC aimed at or held answers first, as a typed line does.
        const auto selected = selectedObject();
        if (const auto object = ObjectNpcs::addressed(ChatView::objectSelection(), !selected && !chosenActor(hearingRange()))) {
            argRid = object->rid;
            return object->name;
        }
        if (selected) {
            argRid = selected->rid;
            return selected->name;
        }
        const auto  session = LoadEpoch::sessionOf(LoadEpoch::ready());
        const char* reason = "crosshair";
        auto*       listener = session ? chatOpenActor(*session) : nullptr;
        if (!listener) {
            listener = chooseListener(reason, true, true, true);
        }
        if (listener) {
            argActorHandle = listener->GetHandle().native_handle();
            argRid = ReferenceResolver::toRid(listener->GetFormID());
            auto name = Text::from(listener->GetDisplayFullName());
            // Say before the line is sent whether it goes to one NPC (aimed at or picked) or to the group: the chosen
            // members, or else whoever nearby hears it, with the named NPC answering first.
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (targetedReason(reason) || !session || !player) {
                return name;
            }
            const auto& group = currentGroup(*session, *player);
            if (group.empty()) {
                return name + " (group: nearby)";
            }
            std::string members;
            for (const auto& member : group) {
                members += (members.empty() ? "" : ", ") + member.name;
            }
            return "Group: " + members;
        }
        const auto object = session ? nearestObject(*session) : std::nullopt;
        if (object) {
            argRid = object->rid;
            return object->name;
        }
        return {};
    }

    void DialogueRequests::noteChatOpening() {
        chatOpenTarget = {};
        chatOpenTargetId = 0;
        chatOpenTargetEpoch = 0;
        auto* actor = aimedListener(Config::get().vr);
        if (!actor) {
            return;
        }
        chatOpenTarget = actor->GetHandle();
        chatOpenTargetId = actor->GetFormID();
        chatOpenTargetEpoch = LoadEpoch::current();
        // Start the existing once-per-voice upload while the player is typing.
        if (const auto* base = actor->GetActorBase()) {
            if (const auto* voice = VanillaVoiceMute::originalVoice(base)) {
                const auto voiceId = Text::from(voice->GetFormEditorID());
                const auto registration = NpcRegistration::readiness(actor);
                VoiceExport::get().warmListener(voiceId, registration.ready ? registration.characterId : 0);
                VoiceExport::get().sendForNpc(voiceId, chatOpenTargetId);
            }
        }
        spdlog::info("chat_opened_on listener={:08X} reason=crosshair joined_group=false", chatOpenTargetId);
    }

    bool DialogueRequests::endConversationWith(RE::FormID argActor) {
        if (playerConversation.focusId == argActor) {
            playerConversation.voiceFocus = {};
            playerConversation.focusId = 0;
        }
        // The hold already makes the actor fail canListen, so reading the group drops it here and says so in the chat.
        auto*      player = RE::PlayerCharacter::GetSingleton();
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        return player && session && !currentGroup(*session, *player).empty();
    }

    RE::Actor* DialogueRequests::chooseListener(const char*& argReason, bool argGroup, bool argVoice, bool argAddress) {
        // A Scene pick directs typed and push-to-talk lines even when a group is selected.
        if (argAddress) {
            if (auto* chosen = chosenActor(hearingRange())) {
                argReason = "chosen";
                return chosen;
            }
        }
        auto*      player = RE::PlayerCharacter::GetSingleton();
        const auto session = argGroup ? LoadEpoch::sessionOf(LoadEpoch::ready()) : std::nullopt;
        const auto& config = Config::get();
        const bool vrVoice = argVoice && config.vr;
        if (player && session) {
            const auto& group = currentGroup(*session, *player);
            if (!group.empty()) {
                auto* looked = aimedListener(vrVoice, argAddress ? nullptr : &group);
                if (argAddress && looked) {
                    argReason = "crosshair";
                    return looked;
                }
                RE::Actor*  nearest = nullptr;
                for (const auto& member : group) {
                    const auto actor = member.handle.get();
                    if (looked && looked == actor.get()) {
                        argReason = "crosshair";
                        return actor.get();
                    }
                    if (actor && SpeakerEligibility::awake(*actor) &&
                        (!nearest || distanceToPlayer(actor.get()) < distanceToPlayer(nearest))) {
                        nearest = actor.get();
                    }
                }
                argReason = "nearest";
                return nearest;
            }
        }
        // The NPC chosen in the Scene drawer answers while they can hear the player.
        if (auto* chosen = chosenActor(hearingRange())) {
            argReason = "chosen";
            return chosen;
        }
        if (auto* actor = aimedListener(vrVoice)) {
            argReason = "crosshair";
            return actor;
        }
        if (vrVoice && config.vrTargetMode == 4 && player && session) {
            if (auto* conversation = liveConversation(*session, *player)) {
                const auto actor = conversation->voiceFocus.get();
                if (actor && actor->GetFormID() == conversation->focusId && canAnswer(actor.get()) &&
                    distanceToPlayer(actor.get()) <= hearingRange()) {
                    argReason = "chosen";
                    return actor.get();
                }
                conversation->voiceFocus = {};
                conversation->focusId = 0;
            }
        }
        argReason = "nearest";
        return nearestListener();
    }

    nlohmann::json DialogueRequests::targetChoices(std::uint32_t argListenerHandle) {
        auto        choices = nlohmann::json::array();
        auto*       processLists = RE::ProcessLists::GetSingleton();
        const float reach = hearingRange();
        if (!processLists) {
            return choices;
        }
        const auto* chosen = chosenActor(reach);
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        const auto* aimed = session && !chosen ? chatOpenActor(*session) : nullptr;
        if (!aimed) {
            aimed = aimedListener(Config::get().vr);
        }
        // Keep room for the nearest actors even when the save has many object NPCs.
        const auto objects = objectChoices();
        std::vector<std::pair<float, RE::Actor*>> found;
        for (auto& handle : processLists->highActorHandles) {
            const auto actor = handle.get();
            if (!canAnswer(actor.get())) {
                continue;
            }
            if (const auto distance = distanceToPlayer(actor.get()); distance <= reach) {
                found.emplace_back(distance, actor.get());
            }
        }
        std::sort(found.begin(), found.end(), [](const auto& argLeft, const auto& argRight) { return argLeft.first < argRight.first; });
        for (const auto& [distance, actor] : found) {
            // In a crowd, keep a place for the listener even when ten others are closer.
            if (choices.size() >= MAX_TARGET_CHOICES) {
                if (!argListenerHandle || actor->GetHandle().native_handle() != argListenerHandle) {
                    continue;
                }
                choices.erase(choices.end() - 1);
            }
            const auto* base = actor->GetActorBase();
            const auto role = base && base->npcClass ? Text::limit(base->npcClass->GetFullName(), 64) : std::string();
            choices.push_back({{"rid", ReferenceResolver::toRid(actor->GetFormID())}, {"name", Text::limit(Text::from(actor->GetDisplayFullName()), 128)},
                {"role", role}, {"looking", actor == aimed}, {"eligible", session && groupCandidate(actor, *session).has_value()}, {"handle", actor->GetHandle().native_handle()},
                {"distance", static_cast<std::int64_t>(distance)}, {"chosen", actor == chosen}});
        }
        for (const auto& object : objects) {
            choices.push_back({{"rid", object.rid}, {"name", object.name}, {"object", true},
                {"distance", static_cast<std::int64_t>(object.distance)},
                {"chosen", chosenTargetEpoch == LoadEpoch::current() && chosenTargetId == object.reference}});
        }
        std::stable_sort(choices.begin(), choices.end(), [](const auto& argLeft, const auto& argRight) {
            return argLeft.at("distance") < argRight.at("distance");
        });
        return choices;
    }

    bool DialogueRequests::chooseTarget(const std::string& argRid, std::string& argProblem) {
        // A choice in the Scene drawer replaces the NPC the chat opened on.
        chatOpenTarget = {};
        chatOpenTargetId = 0;
        chatOpenTargetEpoch = 0;
        if (argRid.empty()) {
            chosenTarget = {};
            chosenTargetId = 0;
            chosenTargetEpoch = 0;
            return true;
        }
        for (const auto& object : objectChoices()) {
            if (object.rid == argRid) {
                playerConversation.voiceFocus = {};
                playerConversation.focusId = 0;
                chosenTarget = {};
                chosenTargetId = object.reference;
                chosenTargetEpoch = LoadEpoch::current();
                return true;
            }
        }
        const auto formId = ReferenceResolver::parseRid(argRid);
        auto*      actor = formId ? RE::TESForm::LookupByID<RE::Actor>(*formId) : nullptr;
        if (!canAnswer(actor) || !(distanceToPlayer(actor) <= hearingRange())) {
            argProblem = "That NPC can no longer hear you.";
            return false;
        }
        playerConversation.voiceFocus = {};
        playerConversation.focusId = 0;
        chosenTarget = actor->GetHandle();
        chosenTargetId = actor->GetFormID();
        chosenTargetEpoch = LoadEpoch::current();
        return true;
    }

    float DialogueRequests::speechScale() {
        const auto mode = PlayerLineDelivery::speechMode();
        float      scale = 1.0f;
        if (mode == "whisper") {
            scale = 0.35f;
        } else if (mode == "close") {
            scale = 0.2f;
        } else if (mode == "shout") {
            scale = 2.0f;
        }
        auto*       player = RE::PlayerCharacter::GetSingleton();
        if (player && player->IsSneaking()) {
            scale *= 0.5f;
        }
        return scale;
    }

    float DialogueRequests::hearingRange() {
        return (std::min)(MAX_LISTENER_DISTANCE * speechScale(), (std::max)(MAX_LISTENER_DISTANCE, Config::get().listenDistance));
    }

    RE::Actor* DialogueRequests::nearestListener() {
        // highActorHandles holds the actors fully processed near the player. Sleepers answer only when
        // looked at. An NPC in a scene is taken only when no awake NPC outside one is in reach.
        auto*      processLists = RE::ProcessLists::GetSingleton();
        RE::Actor* nearest = nullptr;
        RE::Actor* nearestBusy = nullptr;
        float      nearestDistance = hearingRange();
        float      busyDistance = nearestDistance;
        if (!processLists) {
            return nullptr;
        }
        for (auto& handle : processLists->highActorHandles) {
            const auto actor = handle.get();
            if (!canListen(actor.get()) || !SpeakerEligibility::awake(*actor)) {
                continue;
            }
            const auto distance = distanceToPlayer(actor.get());
            if (SpeakerEligibility::mayVolunteer(*actor)) {
                if (distance <= nearestDistance) {
                    nearestDistance = distance;
                    nearest = actor.get();
                }
            } else if (distance <= busyDistance) {
                busyDistance = distance;
                nearestBusy = actor.get();
            }
        }
        return nearest ? nearest : nearestBusy;
    }

    nlohmann::json DialogueRequests::actorsAround(nlohmann::json* argPowerTargets, RE::FormID argObserverRef, bool argDirectPlayerLine,
        nlohmann::json* argEquipmentTargets, nlohmann::json* argFactionTargets) {
        // Every managed-kind actor within the listen distance; companions are the player's teammates.
        // nearby holds the other loaded actors within [Context] NearbyDistance (creatures, other kinds,
        // the dead, managed NPCs too far to listen), so a player line can name one, such as a giant to
        // attack. Sent only with player input, where the scan is paid once per line, never with events.
        nlohmann::json present = nlohmann::json::array();
        nlohmann::json companions = nlohmann::json::array();
        nlohmann::json nearby = nlohmann::json::array();
        auto*          processLists = RE::ProcessLists::GetSingleton();
        auto*          player = RE::PlayerCharacter::GetSingleton();
        const auto     radius = Config::get().listenDistance;
        const auto     nearbyRadius = Config::get().nearbyDistance;
        if (!processLists || !player) {
            return {{"present", std::move(present)}, {"companions", std::move(companions)}, {"nearby", std::move(nearby)}};
        }
        // The direct player speaker is first, followed by sent scene rows in process-list order.
        const auto addPowerTarget = [argPowerTargets, argObserverRef](RE::Actor* argActor) {
            constexpr std::size_t MAX_POWER_TARGETS = 16;
            if (!argPowerTargets || argPowerTargets->size() >= MAX_POWER_TARGETS) {
                return;
            }
            const auto ref = argActor->GetFormID();
            if (ref == 0 || ref == argObserverRef) {
                return;
            }
            const auto rid = ReferenceResolver::toRid(ref);
            if (std::ranges::any_of(*argPowerTargets, [&rid](const auto& argRow) { return argRow["rid"] == rid; })) {
                return;
            }
            if (const auto level = ActorCondition::readLevel(argActor)) {
                argPowerTargets->push_back({{"rid", rid}, {"level", *level}});
            }
        };
        addPowerTarget(player);
        std::size_t equipmentReads = 0;
        std::size_t factionReads = 0;
        std::array<RE::FormID, MAX_FACTION_READS> factionRefs{};
        for (auto& handle : processLists->highActorHandles) {
            const auto actor = handle.get();
            if (!actor || actor->IsPlayerRef() || !actor->Is3DLoaded()) {
                continue;
            }
            const auto distance = distanceToPlayer(actor.get());
            if (distance > radius && distance > nearbyRadius) {
                continue;
            }
            if (distance > radius || !canListen(actor.get())) {
                if (distance > nearbyRadius) {
                    continue;
                }
                const char* name = actor->GetDisplayFullName();
                if (nearby.size() < MAX_NEARBY_ACTORS && name && *name) {
                    nearby.push_back({{"rid", ReferenceResolver::toRid(actor->GetFormID())}, {"name", Text::from(name)},
                        {"distance", std::round(distance * 100.0f) / 100.0f}, {"is_creature", !actor->HasKeywordString("ActorTypeNPC")},
                        {"dead", actor->IsDead()}, {"hostile", actor->IsHostileToActor(player)}, {"in_combat", actor->IsInCombat()},
                        {"far", distance > radius}});
                    SceneObservation::markActor(nearby.back(), actor.get(), player);
                    addPowerTarget(actor.get());
                }
                continue;
            }
            const auto ref = actor->GetFormID();
            const auto rid = ReferenceResolver::toRid(ref);
            const auto agent = AgentRegistry::get().find(rid);
            auto actorName = Text::from(actor->GetDisplayFullName());
            // An actor whose name is blank, such as a house mannequin, cannot be told apart in the prompt, so it is
            // not listed. A managed one stays, as the server checks the addressed NPC here, but its gear is not read.
            const bool namedActor = actorName.find_first_not_of(" \t\r\n") != std::string::npos;
            if (!namedActor && !(agent && agent->state == Agent::State::MANAGED)) {
                continue;
            }
            const bool isCreature = !actor->HasKeywordString("ActorTypeNPC");
            nlohmann::json row = {{"rid", rid}, {"name", std::move(actorName)}, {"distance", std::round(distance * 100.0f) / 100.0f},
                {"is_creature", isCreature}, {"managed", agent && agent->state == Agent::State::MANAGED}};
            // A direct player line also says whether this actor is fighting, read here with its rid so
            // the two always describe the same actor at the same moment. Other turns leave the key out.
            // It also marks an actor out of earshot by the Speech mode, so the line stays out of its history
            // while it is still listed as present. The key is left out when the actor hears the line.
            if (argDirectPlayerLine) {
                row["in_combat"] = actor->IsInCombat();
                if (!ContextEvents::canHear(*actor, *player, radius * speechScale())) {
                    row["hears"] = false;
                }
            }
            // Busy, restrained, unconscious, sleeping and hostile, so the NPC does not talk to a sleeper as if awake.
            SceneObservation::markActor(row, actor.get(), player);
            present.push_back(std::move(row));
            addPowerTarget(actor.get());
            // The equipped gear of this same row's actor, read in the same pass, never of the responder.
            // Every attempted read counts against the limit, whether or not it yields a row.
            if (argEquipmentTargets && namedActor && ref != argObserverRef && equipmentReads < MAX_EQUIPMENT_READS) {
                ++equipmentReads;
                if (const auto reading = NearbyEquippedItems::read(actor.get(), ref)) {
                    auto items = nlohmann::json::array();
                    for (const auto& item : *reading) {
                        // A name the cleanup leaves empty is skipped rather than given a placeholder.
                        const auto name = inventoryName(item.name);
                        if (items.size() >= MAX_EQUIPMENT_ITEMS || name == "Unnamed item" || item.plugin.size() > 255) {
                            continue;
                        }
                        nlohmann::json entry = {{"name", name}, {"base_rid", ReferenceResolver::toRid(item.baseId)},
                            {"base_plugin", item.plugin}};
                        try {
                            // The strict dump refuses plugin text that is not valid UTF-8.
                            (void)entry.dump();
                        } catch (const nlohmann::json::type_error&) {
                            continue;
                        }
                        items.push_back(std::move(entry));
                    }
                    // An actor with no confirmed item gets no row, so absence never reads as wearing nothing.
                    if (!items.empty()) {
                        argEquipmentTargets->push_back({{"rid", rid}, {"items", std::move(items)}});
                    }
                }
            }
            // Allowlisted membership of this same present NPC, never the player or the responder.
            // A rid already attempted is skipped, and every attempt counts whether or not it yields a row.
            const auto factionEnd = factionRefs.begin() + factionReads;
            if (argFactionTargets && namedActor && !isCreature && ref != argObserverRef && factionReads < MAX_FACTION_READS &&
                std::find(factionRefs.begin(), factionEnd, ref) == factionEnd) {
                factionRefs[factionReads] = ref;
                ++factionReads;
                if (const auto memberships = ActorFactions::readNearbyMemberships(actor.get(), ref)) {
                    auto factions = nlohmann::json::array();
                    for (const auto localId : *memberships) {
                        factions.push_back(static_cast<std::int64_t>(localId));
                    }
                    // No confirmed membership adds no row, so absence never reads as belonging to nothing.
                    if (!factions.empty()) {
                        argFactionTargets->push_back({{"rid", rid}, {"factions", std::move(factions)}});
                    }
                }
            }
            if (PlayerFollowers::isFollower(*actor)) {
                companions.push_back({{"rid", rid}, {"name", Text::from(actor->GetDisplayFullName())}});
            }
        }
        // A rid present twice cannot name one actor, so its equipment row is dropped. Only the at most
        // MAX_EQUIPMENT_READS sampled rids are counted, against each present row once.
        if (argEquipmentTargets && !argEquipmentTargets->empty()) {
            std::array<std::size_t, MAX_EQUIPMENT_READS> seen{};
            const auto sampled = std::min(argEquipmentTargets->size(), MAX_EQUIPMENT_READS);
            for (const auto& row : present) {
                const auto& rid = row.at("rid").get_ref<const std::string&>();
                for (std::size_t index = 0; index < sampled; ++index) {
                    if ((*argEquipmentTargets)[index].at("rid").get_ref<const std::string&>() == rid) {
                        ++seen[index];
                    }
                }
            }
            auto kept = nlohmann::json::array();
            for (std::size_t index = 0; index < sampled; ++index) {
                if (seen[index] == 1) {
                    kept.push_back(std::move((*argEquipmentTargets)[index]));
                }
            }
            *argEquipmentTargets = std::move(kept);
        }
        // A rid present twice cannot name one actor, so its faction row is dropped. Only rows from the
        // attempted reads are counted, against each present row once.
        if (argFactionTargets && !argFactionTargets->empty()) {
            std::array<std::size_t, MAX_FACTION_READS> seen{};
            const auto sampled = std::min(argFactionTargets->size(), MAX_FACTION_READS);
            for (const auto& row : present) {
                const auto& presentRid = row.at("rid").get_ref<const std::string&>();
                for (std::size_t index = 0; index < sampled; ++index) {
                    if ((*argFactionTargets)[index].at("rid").get_ref<const std::string&>() == presentRid) {
                        ++seen[index];
                    }
                }
            }
            auto kept = nlohmann::json::array();
            for (std::size_t index = 0; index < sampled; ++index) {
                if (seen[index] == 1) {
                    kept.push_back(std::move((*argFactionTargets)[index]));
                }
            }
            *argFactionTargets = std::move(kept);
        }
        // Object NPCs within listening range, or held, are present too, so NPCs know they are there and they hear the line.
        // A private one is never listed: only the player knows it is there.
        for (const auto& object : ObjectNpcs::around(radius)) {
            if (object.isPrivate) {
                continue;
            }
            const auto agent = AgentRegistry::get().find(object.rid);
            present.push_back({{"rid", object.rid}, {"name", object.name}, {"distance", std::round(object.distance * 100.0f) / 100.0f},
                {"is_creature", false}, {"managed", agent && agent->state == Agent::State::MANAGED}});
        }
        return {{"present", std::move(present)}, {"companions", std::move(companions)}, {"nearby", std::move(nearby)}};
    }

    std::vector<DialogueRequests::InspectCandidate> DialogueRequests::sceneInspectTargets(RE::Actor& argActor) {
        // The same loaded actors a direct line names, measured from this NPC instead of the player.
        // The direct-line present and nearby arrays are not written here.
        std::vector<InspectCandidate> found;
        auto* processLists = RE::ProcessLists::GetSingleton();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!processLists || !player) {
            return found;
        }
        const auto listenRadius = Config::get().listenDistance;
        const auto nearbyRadius = Config::get().nearbyDistance;
        const auto ownerId = argActor.GetFormID();
        const auto consider = [&](RE::Actor& argTarget, bool argDead) {
            if (argTarget.GetFormID() == 0 || argTarget.GetFormID() == ownerId || argTarget.IsDisabled() || argTarget.IsDeleted() ||
                !argTarget.Is3DLoaded()) {
                return;
            }
            const auto* ownerCell = argActor.GetParentCell();
            const auto* targetCell = argTarget.GetParentCell();
            if (!ownerCell || !targetCell || !ownerCell->IsAttached() || !targetCell->IsAttached()) {
                return;
            }
            const float gap = ActorApproach::distance(&argActor, &argTarget);
            // A living actor, including the player, uses the wider of the two dialogue radii.
            // A body stays inside the nearby radius the direct line already uses for the dead.
            const float limit = argDead ? nearbyRadius : std::max(listenRadius, nearbyRadius);
            if (!std::isfinite(gap) || gap < 0.0f || gap > limit) {
                return;
            }
            const char* display = argTarget.GetDisplayFullName();
            auto name = display && *display ? Text::from(display) : std::string();
            if (name.empty() && argTarget.IsPlayerRef()) {
                name = "Player";
            }
            if (name.empty()) {
                return;
            }
            InspectCandidate row;
            row.formId = argTarget.GetFormID();
            row.nativeHandle = argTarget.GetHandle().native_handle();
            row.rid = ReferenceResolver::toRid(row.formId);
            row.name = std::move(name);
            row.dead = argDead;
            row.distance = gap;
            if (row.rid.empty() || row.nativeHandle == 0) {
                return;
            }
            found.push_back(std::move(row));
        };
        consider(*player, player->IsDead());
        for (auto& handle : processLists->highActorHandles) {
            const auto actor = handle.get();
            if (!actor || actor->IsPlayerRef()) {
                continue;
            }
            const bool listener = canListen(actor.get());
            const float gap = ActorApproach::distance(&argActor, actor.get());
            const float reach = std::max(listenRadius, nearbyRadius);
            if (!std::isfinite(gap) || gap > reach) {
                continue;
            }
            if (!listener && gap > nearbyRadius) {
                continue;
            }
            consider(*actor, actor->IsDead());
        }
        std::sort(found.begin(), found.end(), [](const InspectCandidate& argLeft, const InspectCandidate& argRight) {
            if (argLeft.distance != argRight.distance) {
                return argLeft.distance < argRight.distance;
            }
            return argLeft.formId < argRight.formId;
        });
        std::vector<std::string> ambiguous;
        std::vector<InspectCandidate> unique;
        for (auto& row : found) {
            if (std::ranges::find(ambiguous, row.rid) != ambiguous.end()) {
                continue;
            }
            const auto earlier = std::ranges::find_if(unique, [&](const InspectCandidate& argKept) { return argKept.rid == row.rid; });
            if (earlier != unique.end()) {
                ambiguous.push_back(row.rid);
                unique.erase(earlier);
                continue;
            }
            unique.push_back(std::move(row));
        }
        if (unique.size() > FollowActor::MAX_NPC_TARGETS) {
            unique.resize(FollowActor::MAX_NPC_TARGETS);
        }
        return unique;
    }

    nlohmann::json DialogueRequests::location() {
        // Same reader and same JSON as the location event, so both describe a place the same way.
        // Without a player nothing is known and the object stays empty.
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player) {
            return nlohmann::json::object();
        }
        auto result = ContextEvents::locationJson(WorldObservation::read(player->GetCurrentLocation(), player->GetParentCell()));
        // Outdoors the player's position goes along, so the server can say which named place or
        // location the scene is at or near. An older server ignores the key.
        if (auto position = ActorPosition::mapPosition(*player); !position.is_null()) {
            result["position"] = std::move(position);
        }
        return result;
    }

    nlohmann::json DialogueRequests::listenerInventory(RE::Actor* argListener) {
        // One read per player line, here on the game thread; GetInventory builds the whole engine
        // inventory first, so its cost grows with what the NPC carries. The reader stops at 500 stacks:
        // then the gold and some worn items may be among those left out, so gold is sent as null
        // (unknown) and truncated is true. A negative gold count, which the server would refuse, is
        // sent as unknown too.
        auto       snapshot = ActorInventory::read(argListener);
        const bool goldKnown = !snapshot.truncated && snapshot.gold >= 0;
        bool       truncated = snapshot.truncated || !goldKnown;
        for (auto& item : snapshot.items) {
            item.name = inventoryName(item.name);
        }
        // GetInventory's order changes between runs, so the list is sorted: equipped items first, so
        // they survive the limits, then by name and FormID.
        std::sort(snapshot.items.begin(), snapshot.items.end(), [](const InventoryItem& argLeft, const InventoryItem& argRight) {
            if (argLeft.equipped != argRight.equipped) {
                return argLeft.equipped;
            }
            if (argLeft.name != argRight.name) {
                return argLeft.name < argRight.name;
            }
            return argLeft.formId < argRight.formId;
        });

        // The size starts with truncated false, the longer of its two values, and grows by each item
        // and its comma, so the snapshot ApiClient sends never exceeds INVENTORY_JSON_BYTES.
        nlohmann::json inventory = {{"owner_rid", ReferenceResolver::toRid(argListener->GetFormID())}, {"items", nlohmann::json::array()},
            {"gold", goldKnown ? nlohmann::json(snapshot.gold) : nlohmann::json(nullptr)}, {"truncated", false}};
        auto& items = inventory["items"];
        auto  bytes = compactSize(inventory);
        for (const auto& item : snapshot.items) {
            nlohmann::json entry = {{"name", item.name}, {"count", item.count}, {"equipped", item.equipped}};
            const auto     entryBytes = compactSize(entry) + (items.empty() ? 0 : 1);
            if (items.size() >= INVENTORY_ITEM_LIMIT || bytes + entryBytes > INVENTORY_JSON_BYTES) {
                truncated = true;
                break;
            }
            bytes += entryBytes;
            items.push_back(std::move(entry));
        }

        // Only then may each listed item carry its base form and the plugin that owns it, read here on
        // the game thread, while the bytes left allow. Identity never costs a listed item its place.
        // An object with no FormID, one created while the game runs (FF), or one whose owner is unknown
        // or not valid text goes without it; an item is never matched to a form by its name.
        const bool consumeSupported = ServerHandshake::get().consumeGeneration().has_value();
        std::size_t identified = 0;
        for (std::size_t index = 0; index < items.size(); ++index) {
            const auto formId = snapshot.items[index].formId;
            if (formId == 0 || ReferenceResolver::isRuntimeForm(formId)) {
                continue;
            }
            const auto plugin = ReferenceResolver::owningPlugin(formId);
            if (plugin.empty() || plugin.size() > 255) {
                continue;
            }
            try {
                auto withIdentity = items[index];
                withIdentity["base_rid"] = ReferenceResolver::toRid(formId);
                withIdentity["base_plugin"] = plugin;
                // The strict dump refuses invalid plugin text, which cannot establish the item's owner.
                const auto extraBytes = withIdentity.dump().size() - compactSize(items[index]);
                if (bytes + extraBytes > INVENTORY_JSON_BYTES) {
                    continue;
                }
                bytes += extraBytes;
                items[index] = std::move(withIdentity);
                ++identified;
            } catch (const nlohmann::json::type_error&) {
                // Send the item as before, without a base form.
            }
        }
        // Preserve the full base identity budget for existing inventory consumers.
        if (consumeSupported) {
            for (std::size_t index = 0; index < items.size(); ++index) {
                auto& item = items[index];
                if (!item.contains("base_rid")) {
                    continue;
                }
                const auto* alchemy = RE::TESForm::LookupByID<RE::AlchemyItem>(snapshot.items[index].formId);
                if (!alchemy || alchemy->IsPoison()) {
                    continue;
                }
                const auto* kind = DrinkAnimation::isDrink(*alchemy) ? "drink" : alchemy->IsFood() ? "food" : alchemy->IsMedicine() ? "potion" : nullptr;
                if (!kind) {
                    continue;
                }
                auto withKind = item;
                withKind["consume_kind"] = kind;
                const auto markerBytes = compactSize(withKind) - compactSize(item);
                if (bytes + markerBytes <= INVENTORY_JSON_BYTES) {
                    bytes += markerBytes;
                    item = std::move(withKind);
                }
            }
        }
        // The body slots a piece of clothing or armor covers, for equip_gear. They tell the server which pieces
        // can be worn together, and that this plugin puts on several of them for one action (EquipGear, "also").
        // A server that does not know wear_slots drops it.
        for (std::size_t index = 0; index < items.size(); ++index) {
            auto& item = items[index];
            if (!item.contains("base_rid")) {
                continue;
            }
            const auto* armor = RE::TESForm::LookupByID<RE::TESObjectARMO>(snapshot.items[index].formId);
            const auto  slots = armor && armor->GetPlayable() ? armor->GetSlotMask().underlying() : 0U;
            if (slots == 0) {
                continue;
            }
            auto withSlots = item;
            withSlots["wear_slots"] = slots;
            const auto extraBytes = compactSize(withSlots) - compactSize(item);
            if (bytes + extraBytes > INVENTORY_JSON_BYTES) {
                continue;
            }
            bytes += extraBytes;
            item = std::move(withSlots);
        }
        // Books and notes say so, so the prompt can tell "The Dreamstride (book)" from any other item. It uses only the
        // bytes left after identities, Consume hints and wear slots. A server that does not know item_kind drops it.
        for (std::size_t index = 0; index < items.size(); ++index) {
            const auto* book = RE::TESForm::LookupByID<RE::TESObjectBOOK>(snapshot.items[index].formId);
            if (!book) {
                continue;
            }
            auto& item = items[index];
            auto withKind = item;
            withKind["item_kind"] = book->IsNoteScroll() ? "note" : "book";
            const auto markerBytes = compactSize(withKind) - compactSize(item);
            if (bytes + markerBytes <= INVENTORY_JSON_BYTES) {
                bytes += markerBytes;
                item = std::move(withKind);
            }
        }
        inventory["truncated"] = truncated;
        spdlog::info("dialogue_inventory_attached listener={:08X} items={} read={} truncated={} gold_known={} identified={} bytes={}",
            argListener->GetFormID(), items.size(), snapshot.items.size(), truncated, goldKnown, identified, compactSize(inventory));
        return inventory;
    }

    nlohmann::json DialogueRequests::conditionSnapshot(RE::Actor* argPlayer, RE::Actor* argListener, const LoadSession& argSession,
        std::int64_t argGamets, std::int64_t argGametm) {
        // One read per player line, meant for the game thread. ActorCondition reads nothing off the main
        // thread or from an actor that is gone, so such an actor, and any value it could not trust, is
        // left out: the server treats a missing value as unknown, never as healthy or empty.
        const auto actorJson = [](RE::Actor* argActor, bool argWithMagicka) {
            const auto     reading = ActorCondition::read(argActor, argWithMagicka);
            nlohmann::json entry = nlohmann::json::object();
            const auto     put = [&entry](const char* argName, const std::optional<ConditionValue>& argValue) {
                if (argValue) {
                    entry[argName] = {{"current", argValue->current}, {"max", argValue->maximum}};
                }
            };
            put("health", reading.health);
            put("stamina", reading.stamina);
            put("magicka", reading.magicka);
            if (!entry.empty()) {
                entry["owner_rid"] = ReferenceResolver::toRid(argActor->GetFormID());
            }
            return entry;
        };

        auto player = actorJson(argPlayer, false);
        auto listener = actorJson(argListener, true);
        if (player.empty() && listener.empty()) {
            return nullptr;
        }
        nlohmann::json snapshot = {{"session_id", argSession.sessionId}, {"gamets", argGamets}, {"gametm", argGametm}};
        if (!player.empty()) {
            snapshot["player"] = std::move(player);
        }
        if (!listener.empty()) {
            snapshot["listener"] = std::move(listener);
        }
        // Five finite floats, two rids, a UUID and two times stay far below the limit; the check only
        // keeps a request the server would refuse from being sent if that ever changes.
        if (compactSize(snapshot) > CONDITION_JSON_BYTES) {
            spdlog::warn("dialogue_condition_dropped reason=too_large bytes={}", compactSize(snapshot));
            return nullptr;
        }
        return snapshot;
    }

    nlohmann::json DialogueRequests::voiceState(RE::Actor* argSpeaker, const LoadSession& argSession, const std::string& argChainId,
        std::int64_t argGamets, std::int64_t argGametm) {
        // Read only on the main thread and within the session the request belongs to; anything else
        // sends no state, which leaves the speaker on its saved voice preset.
        if (!ActorCondition::onMainThread() || !argSpeaker || !LoadEpoch::matches(argSession)) {
            return nullptr;
        }
        const auto ownerRid = ReferenceResolver::toRid(argSpeaker->GetFormID());
        const auto reading = ActorCondition::readVoiceState(argSpeaker);
        if (!reading || argSpeaker->GetFormID() == 0 || ownerRid.empty() || argChainId.empty()) {
            return nullptr;
        }
        nlohmann::json state = {{"owner_rid", ownerRid}, {"session_id", argSession.sessionId}, {"chain_id", argChainId},
            {"gamets", argGamets}, {"gametm", argGametm}, {"in_combat", reading->inCombat}, {"sneaking", reading->sneaking},
            {"resting", reading->resting}};
        if (reading->form == ActorForm::Werewolf) {
            state["form"] = "werewolf";
        } else if (reading->form == ActorForm::VampireLord) {
            state["form"] = "vampire_lord";
        } else if (reading->form == ActorForm::Normal) {
            state["form"] = "normal";
        }
        return state;
    }
}
