// Context events. See ContextEvents.h.

#include "features/context/ContextEvents.h"
#include "features/context/FollowerParty.h"
#include "features/context/VanillaDialogue.h"
#include "features/dialogue/ConversationRegistry.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/plugins/NpcOverrides.h"
#include "features/quests/QuestMilestones.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"

#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/locations/LocationExport.h"
#include "features/npcs/NpcRegistration.h"
#include "features/npcs/ObjectNpcs.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"
#include "skyrim/Subtitles.h"
#include "skyrim/WorldObservation.h"
#include "ui/ChatView.h"

#include <algorithm>
#include <chrono>
#include <string>
#include <system_error>
#include <thread>
#include <vector>

namespace chim {
    void ContextEvents::onPlayerLocationChanged(RE::FormID argLocationId, std::uint64_t argOriginEpoch, std::int64_t argGametm) {
        // Walking along the edge of a location switches it on and off several times a second, so a
        // change is only reported once the player has stayed in it. The newest change replaces the
        // waiting one and restarts the wait; the event keeps the time of the change itself.
        pendingLocation = {true, argLocationId, argOriginEpoch, argGametm};
        const auto settle = std::chrono::duration_cast<std::chrono::nanoseconds>(
            std::chrono::duration<float>(std::max(0.0f, Config::get().locationSettleSeconds)));
        if (settle.count() <= 0) {
            onLocationSettled();
            return;
        }
        settleDeadline = (std::chrono::steady_clock::now() + settle).time_since_epoch().count();
        if (!startSettleWaiter()) {
            // Without a thread to wait, the change is reported at once rather than lost.
            onLocationSettled();
        }
    }

    bool ContextEvents::startSettleWaiter() {
        // One thread at most: it sleeps until the deadline, sleeps again when a newer change moved it,
        // then queues the check on the game thread. It never touches the game itself.
        if (settleWaiterRunning.exchange(true)) {
            return true;
        }
        try {
            std::thread([]() {
                while (true) {
                    const auto deadline = std::chrono::steady_clock::time_point(std::chrono::nanoseconds(settleDeadline.load()));
                    const auto now = std::chrono::steady_clock::now();
                    if (now >= deadline) {
                        break;
                    }
                    std::this_thread::sleep_for(deadline - now);
                }
                settleWaiterRunning = false;
                if (const auto* tasks = SKSE::GetTaskInterface()) {
                    GameTask::add(tasks, []() { onLocationSettled(); });
                }
            }).detach();
        } catch (const std::system_error& error) {
            settleWaiterRunning = false;
            spdlog::error("location_settle_waiter_failed error={}", error.what());
            return false;
        }
        return true;
    }

    void ContextEvents::onLocationSettled() {
        // Reports the waiting change once. A change that arrived after the waiter last looked moved
        // the deadline, so the wait starts again instead.
        if (!pendingLocation.waiting) {
            return;
        }
        if (std::chrono::steady_clock::now().time_since_epoch().count() < settleDeadline.load() && startSettleWaiter()) {
            return;
        }
        const auto pending = pendingLocation;
        pendingLocation.waiting = false;

        // A change that began in an older load is dropped, never relabelled with the current epoch.
        // Readiness can still be revoked from any thread, so sendFrom checks the same token again.
        if (!LoadEpoch::isReady(pending.originEpoch)) {
            spdlog::info("location_event_dropped reason=epoch_changed location={:08X}", pending.locationId);
            return;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player) {
            spdlog::warn("location_event_dropped reason=no_player location={:08X}", pending.locationId);
            return;
        }
        // World Oghma reads house ownership and bounties when the player settles somewhere new.
        QuestMilestones::get().onPlayerLocationSettled();

        // The player's current location must still be the one the event announced (no location
        // equals no location), else this event is dropped. Only the location ID is checked; the cell
        // and the sky are whatever the game reports now.
        auto*      current = player->GetCurrentLocation();
        const auto currentId = current ? current->GetFormID() : 0;
        if (currentId != pending.locationId) {
            spdlog::info("location_event_dropped reason=superseded location={:08X} current={:08X}", pending.locationId, currentId);
            return;
        }
        // Leaving and coming back before the change settled is no change at all.
        if (lastReportedEpoch == pending.originEpoch && lastReportedLocation == currentId) {
            spdlog::info("location_event_dropped reason=unchanged location={:08X}", currentId);
            return;
        }
        // The first location of a load is where the player already was, not a place just entered.
        const bool entered = lastReportedEpoch == pending.originEpoch;
        DialogueRequests::noteLocationChange();
        if (const auto name = current ? Text::from(current->GetFullName()) : std::string(); entered && !name.empty()) {
            DialogueRequests::noteEventComment("location_entered", {{"name", Text::limit(name, 80)},
                {"location_rid", ReferenceResolver::toRid(currentId)}});
            // The Recent Context shows where the player went between the lines.
            ChatView::addLine({}, "Entered " + Text::limit(name, 80) + ".", "system");
        }
        lastReportedEpoch = pending.originEpoch;
        lastReportedLocation = currentId;

        auto payload = locationJson(WorldObservation::read(current, player->GetParentCell()));
        // The catalog learns a location the first time the player enters it, before the event names it.
        LocationExport::get().sendOnFirstEntry(current);
        sendFrom("location", {{player, "actor"}}, std::move(payload), {}, pending.originEpoch, pending.gametm);
    }

    nlohmann::json ContextEvents::locationJson(const WorldSnapshot& argSnapshot) {
        // Unknown values are left out rather than sent as null or as a guess.
        nlohmann::json result = nlohmann::json::object();
        if (!argSnapshot.name.empty()) {
            result["name"] = argSnapshot.name;
        }
        if (argSnapshot.locationId != 0) {
            result["location_rid"] = ReferenceResolver::toRid(argSnapshot.locationId);
        }
        if (argSnapshot.cellId != 0) {
            result["cell_rid"] = ReferenceResolver::toRid(argSnapshot.cellId);
        }
        if (argSnapshot.interior) {
            result["interior"] = *argSnapshot.interior;
        }
        if (!argSnapshot.hold.empty()) {
            result["hold"] = argSnapshot.hold;
        }
        switch (argSnapshot.weather) {
            case WeatherKind::CLEAR:
                result["weather"] = "clear";
                break;
            case WeatherKind::CLOUDY:
                result["weather"] = "cloudy";
                break;
            case WeatherKind::RAIN:
                result["weather"] = "rain";
                break;
            case WeatherKind::SNOW:
                result["weather"] = "snow";
                break;
            case WeatherKind::UNKNOWN:
                break;
        }
        return result;
    }

    namespace {
        // Game-thread counts distinguish missing events and empty scans from filtered subtitles.
        struct VanillaScanCounts {
            unsigned topics = 0;
            unsigned menuMissing = 0;
            unsigned scans = 0;
            unsigned unready = 0;
            unsigned entries = 0;
            unsigned distance = 0;
            unsigned kind = 0;
            unsigned mark = 0;
            unsigned disabled = 0;
        };
        VanillaScanCounts vanillaCounts;
    }

    void ContextEvents::prepareDialogueEpoch(std::uint64_t argEpoch) {
        // The first topic can precede the first player update after a load.
        static std::uint64_t lastEpoch = 0;
        if (argEpoch != lastEpoch) {
            subtitlesOnScreen.clear();
            spokenTopics.clear();
            lastEpoch = argEpoch;
        }
    }

    void ContextEvents::onTopicInfo(bool argEnded, RE::FormID argSpeaker, RE::FormID argTopicInfo) {
        // Keep synchronous access to the selected response on the game thread. Worker events
        // carry only IDs and the original load to the game thread.
        const auto epoch = LoadEpoch::ready();
        auto capture = [argEnded, argSpeaker, argTopicInfo, epoch]() {
            ++vanillaCounts.topics;
            if (!LoadEpoch::isReady(epoch)) {
                ++vanillaCounts.unready;
                return;
            }
            prepareDialogueEpoch(epoch);
            const auto* menu = RE::MenuTopicManager::GetSingleton();
            const auto menuSpeaker = menu && menu->menuOpen ? menu->speaker.get() : nullptr;
            if (menuSpeaker && (!argSpeaker || menuSpeaker->GetFormID() == argSpeaker)) {
                captureMenuDialogue(menu, menuSpeaker->As<RE::Actor>(), argEnded);
                return;
            }
            // The topic is read on the game thread, before the subtitles it belongs to.
            const auto* info = !argEnded && argSpeaker && argTopicInfo ? RE::TESForm::LookupByID<RE::TESTopicInfo>(argTopicInfo) : nullptr;
            const auto* topic = info ? info->parentTopic : nullptr;
            if (topic) {
                auto* speaker = RE::TESForm::LookupByID<RE::Actor>(argSpeaker);
                const auto* scene = speaker ? speaker->GetCurrentScene() : nullptr;
                if (spokenTopics.size() > 64) {
                    spokenTopics.clear();
                }
                spokenTopics[argSpeaker] = {static_cast<std::uint16_t>(topic->data.subtype.underlying()),
                    topic->ownerQuest ? topic->ownerQuest->GetFormID() : 0, scene ? scene->GetFormID() : 0};
            }
            // Defer the scan until the engine has had a chance to publish the subtitle.
            GameTask::add(SKSE::GetTaskInterface(), [epoch]() {
                if (LoadEpoch::isReady(epoch)) {
                    scanSubtitles();
                }
            });
        };
        if (ActorCondition::onMainThread()) {
            capture();
        } else {
            GameTask::add(SKSE::GetTaskInterface(), std::move(capture));
        }
    }

    void ContextEvents::onDialogueMenuOpened() {
        // A new conversation: every line until the menu closes shares this chain_id, and the same
        // topic chosen again in a later conversation is reported again.
        menuChainId = Uuid::random();
        lastMenuPlayerLine.clear();
        lastMenuReply.clear();
    }

    void ContextEvents::captureMenuDialogue(const RE::MenuTopicManager* argMenu, RE::Actor* argNpc, bool argEnded) {
        // The selected node holds the player's line (topicText) and the NPC's reply (responses). The
        // reply is complete only when the topic ends. Reply lines are also marked as on screen, so
        // their subtitles are not reported a second time as ambient dialogue.
        // One switch controls both the public transcript and AI context.
        const bool report = VanillaDialogue::isEnabled();
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* node = argMenu->selectedResponseNode;
        // Falls back to the last selected dialogue when no node is selected, as the old plugin did.
        auto* dialogue = node && node->item ? node->item : argMenu->lastSelectedDialogue;
        if (!argNpc || !player || !dialogue || !SaveState::isTimelineReady()) {
            ++vanillaCounts.menuMissing;
            return;
        }
        if (report) {
            NpcRegistration::registerActor(argNpc);
        }
        if (menuChainId.empty()) {
            menuChainId = Uuid::random();
        }

        // Topic details shared by both sides of the exchange: the chosen topic text, the topic and
        // the quest that owns it.
        const auto     playerLine = Text::from(dialogue->topicText.c_str());
        nlohmann::json details = nlohmann::json::object();
        if (!playerLine.empty()) {
            details["topic"] = Text::limit(playerLine, MAX_TEXT_LENGTH);
        }
        if (const auto* topic = argMenu->currentTopicInfo ? argMenu->currentTopicInfo->parentTopic : nullptr) {
            details["topic_rid"] = ReferenceResolver::toRid(topic->GetFormID());
            if (topic->ownerQuest) {
                details["quest_rid"] = ReferenceResolver::toRid(topic->ownerQuest->GetFormID());
            }
        }

        if (!playerLine.empty() && playerLine != lastMenuPlayerLine) {
            lastMenuPlayerLine = playerLine;
            if (report) {
                spdlog::info("vanilla_line_captured kind=menu speaker={:08X} dist={:.0f}", player->GetFormID(), 0.0f);
                ChatView::addLine(Text::from(player->GetDisplayFullName()), Text::limit(playerLine, MAX_TEXT_LENGTH), "vanilla-player");
                auto payload = details;
                payload["text"] = Text::limit(playerLine, MAX_TEXT_LENGTH);
                sendSpoken("menu_dialogue", {{player, "speaker"}, {argNpc, "listener"}}, std::move(payload), menuChainId);
            }
        }
        if (!argEnded) {
            return;
        }

        std::string reply;
        const auto  npcRid = ReferenceResolver::toRid(argNpc->GetFormID());
        for (const auto* response : dialogue->responses) {
            const auto part = response ? Text::from(response->text.c_str()) : std::string();
            if (!part.empty()) {
                reply += reply.empty() ? part : " " + part;
                subtitlesOnScreen.insert(npcRid + "|" + part);
            }
        }
        if (!reply.empty() && reply != lastMenuReply) {
            lastMenuReply = reply;
            if (report) {
                spdlog::info("vanilla_line_captured kind=menu speaker={:08X} dist={:.0f}", argNpc->GetFormID(), player->GetPosition().GetDistance(argNpc->GetPosition()));
                ChatView::addLine(Text::from(argNpc->GetDisplayFullName()), Text::limit(reply, MAX_TEXT_LENGTH), "vanilla-npc");
                auto payload = details;
                payload["text"] = Text::limit(reply, MAX_TEXT_LENGTH);
                sendSpoken("menu_dialogue", {{argNpc, "speaker"}, {player, "listener"}}, std::move(payload), menuChainId);
            }
        }
    }

    // The topic_kind of an ambient line: scene, hello, combat or detection by the topic's subtype, else misc.
    const char* ContextEvents::topicKind(std::uint16_t argSubtype) {
        using Subtype = RE::DIALOGUE_DATA::Subtype;
        switch (static_cast<Subtype>(argSubtype)) {
            case Subtype::kScene:
                return "scene";
            case Subtype::kHello:
            case Subtype::kGoodBye:
            case Subtype::kForceGreet:
                return "hello";
            case Subtype::kAttack:
            case Subtype::kPowerAttack:
            case Subtype::kBash:
            case Subtype::kHit:
            case Subtype::kFlee:
            case Subtype::kBleedout:
            case Subtype::kAvoidThreat:
            case Subtype::kDeath:
            case Subtype::kGroupStrategy:
            case Subtype::kBlock:
            case Subtype::kTaunt:
            case Subtype::kAllyKilled:
            case Subtype::kYield:
            case Subtype::kAcceptYield:
            case Subtype::kAlertToCombat:
            case Subtype::kNormalToCombat:
            case Subtype::kCombatToNormal:
            case Subtype::kCombatToLost:
            case Subtype::kLostToCombat:
            case Subtype::kObserveCombat:
            case Subtype::kCombatGrunt:
            case Subtype::kSwingMeleeWeapon:
            case Subtype::kShootBow:
            case Subtype::kDetectFriendDie:
                return "combat";
            case Subtype::kNormalToAlert:
            case Subtype::kAlertToNormal:
            case Subtype::kLostToNormal:
            case Subtype::kNoticeCorpse:
            case Subtype::kPursueIdleTopic:
                return "detection";
            default:
                return "misc";
        }
    }

    void ContextEvents::scanSubtitles() {
        // Report even empty windows so a session with no topic callbacks is diagnosable.
        const auto now = std::chrono::steady_clock::now();
        static auto nextReport = now + std::chrono::seconds(60);
        if (now >= nextReport) {
            spdlog::info("vanilla_scan topics={} menu_missing={} scans={} unready={} entries={} dropped_distance={} "
                         "dropped_kind={} dropped_mark={} dropped_disabled={}",
                vanillaCounts.topics, vanillaCounts.menuMissing, vanillaCounts.scans, vanillaCounts.unready,
                vanillaCounts.entries, vanillaCounts.distance, vanillaCounts.kind, vanillaCounts.mark, vanillaCounts.disabled);
            vanillaCounts = {};
            nextReport = now + std::chrono::seconds(60);
        }
        ++vanillaCounts.scans;
        const auto epoch = LoadEpoch::ready();
        prepareDialogueEpoch(epoch);
        const auto* player = RE::PlayerCharacter::GetSingleton();
        if (!epoch || !player) {
            ++vanillaCounts.unready;
            return;
        }
        // Copy under the subtitle lock and resolve speaker handles only after releasing it.
        auto* manager = RE::SubtitleManager::GetSingleton();
        if (!manager) {
            return;
        }
        struct Line {
            RE::ObjectRefHandle speaker;
            std::string         text;
            std::uint32_t       mark;
        };
        std::vector<Line> lines;
        {
            RE::BSSpinLockGuard lock(manager->lock);
            for (const auto& subtitle : manager->subtitles) {
                lines.push_back({subtitle.speaker, Text::from(subtitle.subtitle.c_str()), subtitle.pad04});
            }
        }

        vanillaCounts.entries += static_cast<unsigned>(lines.size());
        if (lines.empty()) {
            subtitlesOnScreen.clear();
            return;
        }
        // A menu reply is sent in full at topic end. Track its visible parts without echoing
        // them as ambient speech. With no response node or fallback, keep the subtitle.
        const auto* menu = RE::MenuTopicManager::GetSingleton();
        const auto menuSpeaker = menu && menu->menuOpen ? menu->speaker.get() : nullptr;
        const auto* node = menuSpeaker ? menu->selectedResponseNode : nullptr;
        auto* dialogue = menuSpeaker ? menu->lastSelectedDialogue : nullptr;
        if (node && node->item) {
            dialogue = node->item;
        }
        const auto            listenDistance = Config::get().listenDistance;
        std::set<std::string> onScreen;
        for (const auto& line : lines) {
            const auto reference = line.speaker.get();
            auto*      speaker = reference ? reference->As<RE::Actor>() : nullptr;
            if (line.mark == Subtitles::AI_SUBTITLE_MARK) {
                ++vanillaCounts.mark;
                continue;
            }
            if (!speaker || line.text.empty() || speaker->IsPlayerRef()) {
                continue;
            }
            auto key = ReferenceResolver::toRid(speaker->GetFormID()) + "|" + line.text;
            const bool isNew = !subtitlesOnScreen.contains(key);
            onScreen.insert(std::move(key));
            // Lines on screen are still tracked while the Vanilla Dialogue switch is off, so turning it on
            // later reports only lines that begin afterwards, never the ones already showing.
            if (!isNew) {
                continue;
            }
            // A retained selection must not hide a different greeting from this same actor.
            if (dialogue && menuSpeaker.get() == speaker &&
                std::any_of(dialogue->responses.begin(), dialogue->responses.end(), [&line](const auto* response) {
                    return response && Text::from(response->text.c_str()) == line.text;
                })) {
                continue;
            }
            // Measure world units directly. The subtitle's display distance has no documented scale.
            const auto distance = player->GetPosition().GetDistance(speaker->GetPosition());
            if (!(distance < listenDistance)) {
                ++vanillaCounts.distance;
                continue;
            }
            if (!NpcRegistration::isAllowedKind(speaker)) {
                ++vanillaCounts.kind;
                continue;
            }
            if (!VanillaDialogue::isEnabled()) {
                ++vanillaCounts.disabled;
                continue;
            }
            spdlog::info("vanilla_line_captured kind=ambient speaker={:08X} dist={:.0f}", speaker->GetFormID(), distance);
            ChatView::addLine(Text::from(speaker->GetDisplayFullName()), Text::limit(line.text, MAX_TEXT_LENGTH), "vanilla-npc");
            // Registering first (idempotent) lets the npc.add reach the server before the event.
            NpcRegistration::registerActor(speaker);
            nlohmann::json payload = {{"text", Text::limit(line.text, MAX_TEXT_LENGTH)}, {"distance", distance}};
            if (speaker->IsGhost()) {
                payload["ghost"] = true;
            }
            // What kind of line it is, from the topic the speaker began; a line without one is misc.
            const auto spoken = spokenTopics.find(speaker->GetFormID());
            const auto topic = spoken != spokenTopics.end() ? spoken->second : SpokenTopic{};
            payload["topic_kind"] = topicKind(topic.subtype);
            if (topic.scene) {
                payload["scene_rid"] = ReferenceResolver::toRid(topic.scene);
            }
            if (topic.quest) {
                payload["quest_rid"] = ReferenceResolver::toRid(topic.quest);
            }
            // The speaker's partner in a two-NPC conversation, when this line pairs with an earlier one.
            if (const auto listener = DialogueRequests::noteAmbientLine(speaker, topic.subtype, topic.scene)) {
                payload["listener_rid"] = ReferenceResolver::toRid(*listener);
            }
            sendSpoken("ambient_dialogue", {{speaker, "speaker"}}, std::move(payload));
        }
        subtitlesOnScreen = std::move(onScreen);
    }

    std::int64_t ContextEvents::currentGametm() {
        // Same value as the old plugin's "ts": high_resolution_clock in nanoseconds. On MSVC this clock
        // counts from system boot, so it orders events within a session, not across reboots.
        const auto now = std::chrono::high_resolution_clock::now().time_since_epoch();
        return std::chrono::duration_cast<std::chrono::nanoseconds>(now).count();
    }

    void ContextEvents::send(const char* argEventType, std::initializer_list<Character> argCharacters, nlohmann::json argPayload,
        const std::string& argChainId) {
        // The epoch and the event time are taken once, at the moment of the event.
        sendFrom(argEventType, argCharacters, std::move(argPayload), argChainId, LoadEpoch::ready(), currentGametm());
    }

    void ContextEvents::sendSpoken(const char* argEventType, std::initializer_list<Character> argCharacters, nlohmann::json argPayload,
        const std::string& argChainId) {
        // A spoken line reaches the history of an NPC only when that NPC is in characters_present; the
        // party does not count for spoken lines. So, as for action events, every managed NPC that hears
        // the speaker is listed as a witness (role present): a follower standing by hears the conversation.
        const auto originEpoch = LoadEpoch::ready();
        const auto gametm = currentGametm();
        if (!LoadEpoch::isReady(originEpoch) || SaveState::playthroughId().empty()) {
            return;
        }
        auto                     characters = nlohmann::json::array();
        std::vector<std::string> listed;
        RE::Actor*               speaker = nullptr;
        for (const auto& character : argCharacters) {
            if (character.actor) {
                listed.push_back(ReferenceResolver::toRid(character.actor->GetFormID()));
                characters.push_back({{"rid", listed.back()}, {"role", character.role}});
                if (std::string_view(character.role) == "speaker") {
                    speaker = character.actor;
                }
            }
        }
        for (const auto& rid : witnesses(speaker)) {
            if (std::ranges::find(listed, rid) == listed.end()) {
                characters.push_back({{"rid", rid}, {"role", "present"}});
            }
        }
        sendCaptured(argEventType, std::move(characters), party(), std::move(argPayload), originEpoch, gametm, argChainId);
    }

    void ContextEvents::sendExternal(const std::string& argEventType, const std::vector<std::pair<RE::Actor*, std::string>>& argCharacters,
        nlohmann::json argPayload) {
        // As sendSpoken: the epoch and gametm are read once, then the named actors and the witnesses.
        const auto originEpoch = LoadEpoch::ready();
        const auto gametm = currentGametm();
        if (!LoadEpoch::isReady(originEpoch) || SaveState::playthroughId().empty()) {
            spdlog::info("context_event_external_dropped event_type={} reason=not_ready", argEventType);
            return;
        }
        auto                     characters = nlohmann::json::array();
        std::vector<std::string> listed;
        for (const auto& [actor, role] : argCharacters) {
            if (actor) {
                listed.push_back(ReferenceResolver::toRid(actor->GetFormID()));
                characters.push_back({{"rid", listed.back()}, {"role", role}});
            }
        }
        for (const auto& rid : witnesses()) {
            if (std::ranges::find(listed, rid) == listed.end()) {
                characters.push_back({{"rid", rid}, {"role", "present"}});
            }
        }
        sendCaptured(argEventType.c_str(), std::move(characters), party(), std::move(argPayload), originEpoch, gametm);
    }

    void ContextEvents::sendFrom(const char* argEventType, std::initializer_list<Character> argCharacters, nlohmann::json argPayload,
        const std::string& argChainId, std::uint64_t argOriginEpoch, std::int64_t argGametm) {
        // The audience is read now, at the moment of the event.
        if (!LoadEpoch::isReady(argOriginEpoch) || SaveState::playthroughId().empty()) {
            return;
        }
        auto characters = nlohmann::json::array();
        for (const auto& character : argCharacters) {
            if (character.actor) {
                characters.push_back({{"rid", ReferenceResolver::toRid(character.actor->GetFormID())}, {"role", character.role}});
            }
        }
        sendCaptured(argEventType, std::move(characters), party(), std::move(argPayload), argOriginEpoch, argGametm, argChainId);
    }

    void ContextEvents::sendCaptured(const char* argEventType, nlohmann::json argCharacters, nlohmann::json argParty, nlohmann::json argPayload,
        std::uint64_t argOriginEpoch, std::int64_t argGametm, const std::string& argChainId, const std::optional<EventIdentity>& argIdentity,
        std::optional<nlohmann::json> argDiaryNearby, ApiClient::PrepareBody argPrepareBody, std::optional<std::string> argSmartWait) {
        // The server refuses events for a playthrough it does not follow (409), so nothing is sent
        // while a save is still loading or the caller's epoch is no longer ready. That epoch is never
        // replaced, so a later revoke still withdraws the queued event, and the answer is used only
        // while the same load is played.
        const auto originEpoch = argOriginEpoch;
        if (!LoadEpoch::isReady(originEpoch) || SaveState::playthroughId().empty()) {
            return;
        }
        nlohmann::json body = {{"type", "context.event"}, {"playthrough_id", SaveState::playthroughId()}, {"event_type", argEventType},
            {"gamets", SaveState::currentGamets()}, {"gametm", argGametm}, {"characters_present", std::move(argCharacters)},
            {"party", std::move(argParty)}, {"payload", std::move(argPayload)}};
        if (!argChainId.empty()) {
            body["chain_id"] = argChainId;
        }
        // The identity is written only for the session the event began in, so a server never pairs this
        // request_id with another load or playthrough. diary_nearby follows that identity: without it the
        // list is left off, which is not the same as an empty street. argPrepareBody may still remove
        // the list on the worker if the load session or the server capability has moved on.
        bool identityWritten = false;
        if (argIdentity) {
            const auto& session = argIdentity->session;
            if (Uuid::isValid(argIdentity->requestId) && session.localEpoch == originEpoch && session.playthroughId == SaveState::playthroughId() &&
                LoadEpoch::matches(session)) {
                body["request_id"] = argIdentity->requestId;
                body["session_id"] = session.sessionId;
                identityWritten = true;
            } else {
                spdlog::info("context_event_identity_omitted event_type={} reason=session_changed", argEventType);
            }
        }
        if (argDiaryNearby && argDiaryNearby->is_array()) {
            if (identityWritten) {
                body[DIARY_NEARBY_FIELD] = std::move(*argDiaryNearby);
            } else {
                spdlog::info("time_skip_nearby_omitted reason=identity request_id={}", argIdentity ? argIdentity->requestId : "");
            }
        }
        // A Smart Wait scene is accepted only on an identified skip, so without the identity it is dropped.
        if (argSmartWait) {
            if (identityWritten) {
                body[SMART_WAIT_FIELD] = {{"text", std::move(*argSmartWait)}};
            } else {
                spdlog::info("smart_wait_omitted reason=identity request_id={}", argIdentity ? argIdentity->requestId : "");
            }
        }
        const std::string eventType = argEventType;
        const auto onAnswer = [originEpoch](const ApiResponse& argResponse) {
            if (!argResponse.withdrawn && LoadEpoch::isReady(originEpoch)) {
                onRecorded(argResponse);
            }
        };
        if (ApiClient::get().post(EVENT_PATH, std::move(body), onAnswer, originEpoch, {}, std::move(argPrepareBody))) {
            spdlog::info("context_event_queued event_type={}", eventType);
        }
    }

    nlohmann::json ContextEvents::party() {
        // PlayerFollowers::isFollower() decides who follows; FollowerParty also keeps followers that are not loaded.
        return FollowerParty::get().members();
    }

    bool ContextEvents::canHear(RE::Actor& argListener, RE::Actor& argSource, float argRadius) {
        // The cheap checks come first; a line of sight is asked only between half and the full radius.
        const auto distance = argSource.GetPosition().GetDistance(argListener.GetPosition());
        if (distance > argRadius || !ConversationRegistry::samePlace(argListener, &argSource)) {
            return false;
        }
        bool unused = false;
        return distance <= argRadius * 0.5f || argListener.HasLineOfSight(&argSource, unused);
    }

    const std::vector<std::string>& ContextEvents::witnesses(RE::Actor* argSource, float argRadius) {
        // A new load, another source or radius, or an old scan reads the list again. The kind is checked
        // last, because it compares keyword and race strings.
        auto*      player = RE::PlayerCharacter::GetSingleton();
        RE::Actor* source = argSource ? argSource : player;
        const auto radius = argRadius > 0.0f ? argRadius : Config::get().listenDistance;
        const auto sourceId = source ? source->GetFormID() : 0;
        const auto now = std::chrono::steady_clock::now();
        const auto epoch = LoadEpoch::ready();
        if (epoch == witnessesEpoch && sourceId == witnessesSource && radius == witnessesRadius &&
            now - witnessesScannedAt < WITNESS_SCAN_TTL) {
            return scannedWitnesses;
        }
        scannedWitnesses.clear();
        witnessesEpoch = epoch;
        witnessesSource = sourceId;
        witnessesRadius = radius;
        witnessesScannedAt = now;
        auto* processLists = RE::ProcessLists::GetSingleton();
        if (!source || !processLists) {
            return scannedWitnesses;
        }
        // Nearest first, so the WITNESS_LIMIT cut keeps the closest hearers.
        std::vector<std::pair<float, RE::FormID>> heard;
        for (auto& handle : processLists->highActorHandles) {
            const auto actor = handle.get();
            // A plugin's listen_distance override replaces the radius around that NPC.
            if (!actor || actor.get() == source || actor->IsPlayerRef() || actor->IsDead() || !actor->Is3DLoaded() ||
                !canHear(*actor, *source, NpcOverrides::get().listenDistance(actor->GetFormID(), radius)) ||
                !NpcRegistration::isAllowedKind(actor.get())) {
                continue;
            }
            heard.emplace_back(source->GetPosition().GetDistance(actor->GetPosition()), actor->GetFormID());
        }
        std::ranges::sort(heard);
        for (const auto& [distance, id] : heard) {
            if (scannedWitnesses.size() >= WITNESS_LIMIT) {
                break;
            }
            scannedWitnesses.push_back(ReferenceResolver::toRid(id));
        }
        // Object NPCs within the radius of the player, or held, witness events too, so they remember what they heard.
        for (const auto& object : ObjectNpcs::around(radius)) {
            if (scannedWitnesses.size() >= WITNESS_LIMIT) {
                break;
            }
            scannedWitnesses.push_back(object.rid);
        }
        return scannedWitnesses;
    }

    void ContextEvents::onRecorded(const ApiResponse& argResponse) {
        // A stored event may name actors the server does not know yet; registering them afterwards lets
        // the server link them. An ignored event stored nothing, so it never starts that registration.
        // A 200 that is neither shape is only logged. Actor lookups must run on the game thread.
        if (argResponse.status != 200 || !argResponse.body.is_object()) {
            spdlog::warn("context_event_failed status={} error={} answer={}", argResponse.status, argResponse.error, argResponse.body.dump());
            return;
        }
        const auto& body = argResponse.body;
        const auto type = body.find("type");
        const auto eventType = body.find("event_type");
        if (type != body.end() && type->is_string() && type->get_ref<const std::string&>() == "context.event.ignored") {
            // event_type is a string and may be empty when a plugin drops the event. Nothing was stored.
            if (eventType != body.end() && eventType->is_string()) {
                spdlog::info("context_event_ignored event_type={}", eventType->dump());
                return;
            }
        }
        const auto eventId = body.find("event_id");
        const auto unresolved = body.find("unresolved_references");
        // A positive id that fits in a signed 64-bit integer. A float, zero, or a larger unsigned value is not one.
        bool eventIdOk = false;
        if (eventId != body.end() && eventId->is_number_integer() &&
            (!eventId->is_number_unsigned() || eventId->get<std::uint64_t>() <= static_cast<std::uint64_t>(INT64_MAX))) {
            eventIdOk = eventId->is_number_unsigned() ? eventId->get<std::uint64_t>() > 0 : eventId->get<std::int64_t>() > 0;
        }
        const bool eventTypeOk = eventType != body.end() && eventType->is_string() && !eventType->get_ref<const std::string&>().empty();
        // Missing unresolved_references means every reference was known. Any other shape is not a receipt.
        const bool unresolvedOk = unresolved == body.end() || unresolved->is_array();
        if (type == body.end() || !type->is_string() || type->get_ref<const std::string&>() != "context.event.recorded" || !eventIdOk || !eventTypeOk ||
            !unresolvedOk) {
            spdlog::warn("context_event_malformed status={} error={} answer={}", argResponse.status, argResponse.error, body.dump());
            return;
        }
        spdlog::info("context_event_recorded event_id={} event_type={}", eventId->dump(), eventType->dump());

        std::vector<RE::FormID> unknown;
        if (unresolved != body.end()) {
            for (const auto& reference : *unresolved) {
                const auto rid = reference.is_object() ? reference.value("rid", nlohmann::json()) : nlohmann::json();
                const auto reason = reference.is_object() ? reference.value("reason", nlohmann::json()) : nlohmann::json();
                const auto field = reference.is_object() ? reference.value("field", nlohmann::json()) : nlohmann::json();
                // A location the server does not know yet is not an actor; the export or the next upsert fills it in.
                if (rid.is_string() && reason == "unknown_reference" && field != "location") {
                    try {
                        unknown.push_back(static_cast<RE::FormID>(std::stoul(rid.get<std::string>(), nullptr, 16)));
                    } catch (const std::exception&) {
                        spdlog::warn("context_unresolved_ignored rid={}", rid.dump());
                    }
                }
            }
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (unknown.empty() || !tasks) {
            return;
        }
        GameTask::add(tasks, [unknown]() {
            for (const auto formId : unknown) {
                NpcRegistration::registerActor(RE::TESForm::LookupByID<RE::Actor>(formId));
            }
        });
    }
}
