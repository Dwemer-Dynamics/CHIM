// Submits a Director scene for the selected group and admits the checked plan.
// Spoken lines are fetched one at a time. The next request waits until the line has played.

#include "features/dialogue/DirectorSceneRequest.h"
#include "skyrim/GameTask.h"

#include "core/Text.h"
#include "core/Config.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ContextEvents.h"
#include "features/dialogue/ConversationRegistry.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/DialogueResults.h"
#include "features/dialogue/DirectorSceneActions.h"
#include "features/dialogue/DirectorScenePlayback.h"
#include "features/orders/CompanionOrders.h"
#include "features/orders/FollowActor.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"
#include "features/trading/RoomRental.h"
#include "net/ApiClient.h"
#include "net/ServerSocket.h"
#include "skyrim/ActorCondition.h"
#include "ui/ChatView.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <array>
#include <chrono>
#include <cmath>
#include <future>
#include <mutex>
#include <optional>
#include <unordered_map>
#include <utility>

namespace chim {
    namespace {
        struct CapturedActor {
            DirectorSceneActor        actor;
            std::vector<std::string>  actions;
            // Action name to the handshake generation read when that action was advertised.
            std::unordered_map<std::string, std::uint64_t> offerGenerations;
            std::vector<DirectorSceneRequest::FrozenTarget> followTargets;
            std::vector<DirectorSceneRequest::FrozenTarget> inspectTargets;
            std::uint64_t             followConnection = 0;
        };

        struct PendingScene {
            std::string                    chainId;
            std::string                    conversationId;
            LoadSession                    session;
            std::uint64_t                  connection = 0;
            std::uint64_t                  fence = 0;
            std::uint64_t                  capability = 0;
            std::int64_t                   gamets = 0;
            DirectorSceneActor             player;
            std::vector<CapturedActor>     roster;
            std::size_t                    channel = 0;
            std::chrono::steady_clock::time_point deadline{};
            bool                           admitted = false;
            std::int64_t                   planMessageId = 0;
        };

        struct LineWait {
            std::string                  chainId;
            std::int64_t                 planMessageId = 0;
            std::uint32_t                lineIndex = 0;
            std::string                  speakerRid;
            std::int64_t                 characterId = 0;
            bool                         finished = false;
            std::shared_ptr<std::promise<std::optional<nlohmann::json>>> promise;
        };

        std::mutex mutex;
        // Guarded by mutex. Slot zero retains legacy replacement semantics.
        std::unordered_map<std::string, PendingScene> scenes;
        // Final actions may arrive after playback. Keep their tickets until the slot is reused.
        std::array<std::string, AudioManager::MAX_CHANNELS> actionOwners;
        std::array<std::optional<LineWait>, AudioManager::MAX_CHANNELS> waits;

        // Borrow only while holding mutex. A late callback must never match a reused slot.
        PendingScene* findScene(const std::string& argChain) {
            const auto it = scenes.find(argChain);
            return it == scenes.end() ? nullptr : &it->second;
        }

        // A string field, or empty when the field is missing or not a string.
        std::string textOf(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_string()) {
                return {};
            }
            return found->get<std::string>();
        }

        // An integer field. A float or a string is not accepted.
        std::optional<std::int64_t> intOf(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return std::nullopt;
            }
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_number_integer()) {
                return std::nullopt;
            }
            return found->get<std::int64_t>();
        }

        // True when every key is one of argKeys. An array is not an object the scene route carries.
        bool onlyKeys(const nlohmann::json& argObject, std::initializer_list<const char*> argKeys) {
            if (!argObject.is_object() || argObject.is_array()) {
                return false;
            }
            for (const auto& [key, value] : argObject.items()) {
                bool allowed = false;
                for (const char* name : argKeys) {
                    if (key == name) {
                        allowed = true;
                    }
                }
                if (!allowed) {
                    return false;
                }
            }
            return true;
        }

        // Spoken text the playback controller can store: no control characters, within its byte bound.
        bool spokenText(std::string_view argText) {
            if (argText.empty() || argText.size() > DirectorScenePlayback::MAX_TEXT_BYTES) {
                return false;
            }
            for (const unsigned char character : argText) {
                if (character < 0x20) {
                    return false;
                }
            }
            return true;
        }

        // A cache file name. Empty is a text-only line. Slashes and parent segments are refused.
        bool audioName(std::string_view argText) {
            if (argText.empty()) {
                return true;
            }
            if (argText.size() > DirectorScenePlayback::MAX_AUDIO_BYTES || argText.find("..") != std::string_view::npos ||
                argText.find('/') != std::string_view::npos || argText.find('\\') != std::string_view::npos) {
                return false;
            }
            for (const unsigned char character : argText) {
                const bool digit = character >= '0' && character <= '9';
                const bool upper = character >= 'A' && character <= 'Z';
                const bool lower = character >= 'a' && character <= 'z';
                if (!digit && !upper && !lower && character != '_' && character != '-' && character != '.') {
                    return false;
                }
            }
            return true;
        }

        // A name the server target check keeps: trimmed, one space, no controls, at most 160 bytes.
        std::optional<std::string> sceneLabel(const std::string& argName) {
            std::string cleaned;
            bool gap = false;
            for (const unsigned char character : argName) {
                if (character == ' ' || character == '\t' || character == '\n' || character == '\r') {
                    gap = !cleaned.empty();
                    continue;
                }
                if (character < 0x20 || character == 0x7F) {
                    return std::nullopt;
                }
                if (gap) {
                    cleaned.push_back(' ');
                    gap = false;
                }
                cleaned.push_back(static_cast<char>(character));
            }
            if (cleaned.empty() || cleaned.size() > 160) {
                return std::nullopt;
            }
            return cleaned;
        }

        // Drops a repeated runtime id. The server treats that id as ambiguous and does not offer it.
        void dropRepeated(std::vector<DirectorSceneRequest::FrozenTarget>& argRows) {
            std::vector<std::string> ambiguous;
            std::vector<DirectorSceneRequest::FrozenTarget> kept;
            for (auto& row : argRows) {
                if (std::ranges::find(ambiguous, row.rid) != ambiguous.end()) {
                    continue;
                }
                const auto earlier = std::ranges::find_if(kept, [&](const DirectorSceneRequest::FrozenTarget& argKept) {
                    return argKept.rid == row.rid;
                });
                if (earlier != kept.end()) {
                    ambiguous.push_back(row.rid);
                    kept.erase(earlier);
                    continue;
                }
                kept.push_back(std::move(row));
            }
            argRows = std::move(kept);
        }

        // The follow rows this actor can send. Distance is an integer in the donor range. The direct-line offer is not stored.
        void collectFollow(RE::Actor& argActor, const LoadSession& argSession, CapturedActor& argCaptured) {
            argCaptured.followTargets.clear();
            argCaptured.followConnection = 0;
            const auto generation = ServerHandshake::get().followActorGeneration();
            if (!generation || !CompanionOrders::get().sceneEligible(argActor, argSession)) {
                return;
            }
            std::vector<FollowActor::SceneRow> rows;
            FollowActor::get().sceneRows(argActor, CompanionOrders::get().supportsFollowActor(), rows);
            for (const auto& row : rows) {
                if (row.formId == 0 || row.formId == argActor.GetFormID() || row.nativeHandle == 0 || row.rid.empty()) {
                    continue;
                }
                if (row.player != (row.formId == SpeechLine::PLAYER_ID)) {
                    continue;
                }
                const auto name = sceneLabel(row.name);
                const auto rounded = std::lround(row.distance);
                if (!name || rounded < 0 || rounded > static_cast<long>(FollowActor::RANGE)) {
                    continue;
                }
                DirectorSceneRequest::FrozenTarget target;
                target.formId = row.formId;
                target.nativeHandle = row.nativeHandle;
                target.rid = row.rid;
                target.name = *name;
                target.player = row.player;
                target.distance = static_cast<int>(rounded);
                target.followConnection = *generation;
                argCaptured.followTargets.push_back(std::move(target));
            }
            dropRepeated(argCaptured.followTargets);
            if (argCaptured.followTargets.size() > FollowActor::MAX_NPC_TARGETS) {
                argCaptured.followTargets.resize(FollowActor::MAX_NPC_TARGETS);
            }
            if (!argCaptured.followTargets.empty()) {
                argCaptured.followConnection = *generation;
                argCaptured.actions.emplace_back(FollowActor::ACTION);
            }
        }

        // The inspect rows this actor can send, in the shape the scene target check reads. No direct-line list is changed.
        void collectInspect(RE::Actor& argActor, CapturedActor& argCaptured) {
            argCaptured.inspectTargets.clear();
            for (const auto& row : DialogueRequests::sceneInspectTargets(argActor)) {
                if (row.formId == 0 || row.formId == argActor.GetFormID() || row.nativeHandle == 0 || row.rid.empty()) {
                    continue;
                }
                const auto name = sceneLabel(row.name);
                if (!name) {
                    continue;
                }
                DirectorSceneRequest::FrozenTarget target;
                target.formId = row.formId;
                target.nativeHandle = row.nativeHandle;
                target.rid = row.rid;
                target.name = *name;
                target.dead = row.dead;
                argCaptured.inspectTargets.push_back(std::move(target));
            }
            dropRepeated(argCaptured.inspectTargets);
            if (argCaptured.inspectTargets.size() > FollowActor::MAX_NPC_TARGETS) {
                argCaptured.inspectTargets.resize(FollowActor::MAX_NPC_TARGETS);
            }
            if (!argCaptured.inspectTargets.empty()) {
                argCaptured.actions.emplace_back("inspect");
            }
        }

        // Offer flags plus the target object this actor may send. An empty list omits both the flag and the list.
        nlohmann::json rosterRow(const CapturedActor& argActor, nlohmann::json argOffers) {
            if (!argActor.followTargets.empty()) {
                argOffers[FollowActor::CAPABILITY] = 1;
            }
            if (!argActor.inspectTargets.empty()) {
                argOffers["inspect"] = 1;
            }
            nlohmann::json row = {{"rid", argActor.actor.rid}, {"character_id", argActor.actor.characterId}};
            if (!argOffers.empty()) {
                row["offers"] = std::move(argOffers);
            }
            nlohmann::json targets = nlohmann::json::object();
            if (!argActor.followTargets.empty()) {
                nlohmann::json list = nlohmann::json::array();
                for (const auto& target : argActor.followTargets) {
                    list.push_back({{"rid", target.rid}, {"name", target.name}, {"player", target.player}, {"distance", target.distance}});
                }
                targets[FollowActor::ACTION] = std::move(list);
            }
            if (!argActor.inspectTargets.empty()) {
                nlohmann::json list = nlohmann::json::array();
                for (const auto& target : argActor.inspectTargets) {
                    list.push_back({{"rid", target.rid}, {"name", target.name}, {"dead", target.dead}});
                }
                targets["inspect"] = std::move(list);
            }
            if (!targets.empty()) {
                row["targets"] = std::move(targets);
            }
            return row;
        }

        // Drops the farthest remaining target so the scene request can stay inside its byte bound.
        bool dropFarthestTarget(std::vector<CapturedActor>& argRoster) {
            CapturedActor* chosen = nullptr;
            bool inspect = false;
            std::size_t largest = 0;
            for (auto& actor : argRoster) {
                if (actor.inspectTargets.size() > largest) {
                    largest = actor.inspectTargets.size();
                    chosen = &actor;
                    inspect = true;
                }
                if (actor.followTargets.size() > largest) {
                    largest = actor.followTargets.size();
                    chosen = &actor;
                    inspect = false;
                }
            }
            if (!chosen || largest == 0) {
                return false;
            }
            if (inspect) {
                chosen->inspectTargets.pop_back();
                if (chosen->inspectTargets.empty()) {
                    std::erase(chosen->actions, std::string("inspect"));
                }
            } else {
                chosen->followTargets.pop_back();
                if (chosen->followTargets.empty()) {
                    chosen->followConnection = 0;
                    std::erase(chosen->actions, std::string(FollowActor::ACTION));
                }
            }
            return true;
        }

        // The frozen target still held for this scene actor, or nothing.
        const DirectorSceneRequest::FrozenTarget* frozenOn(const CapturedActor& argActor, const std::string& argAction, const std::string& argRid,
            const std::string& argName) {
            const auto& rows = argAction == FollowActor::ACTION ? argActor.followTargets : argActor.inspectTargets;
            if (argAction != FollowActor::ACTION && argAction != "inspect") {
                return nullptr;
            }
            for (const auto& row : rows) {
                if (row.rid != argRid) {
                    continue;
                }
                if (argAction == "inspect" && !argName.empty() && row.name != argName) {
                    continue;
                }
                return &row;
            }
            return nullptr;
        }

        // The roster actor with this rid and character id, or nothing.
        const CapturedActor* captured(const PendingScene& argPending, const std::string& argRid, std::int64_t argCharacterId) {
            for (const auto& row : argPending.roster) {
                if (row.actor.rid == argRid && row.actor.characterId == argCharacterId) {
                    return &row;
                }
            }
            return nullptr;
        }

        // True while this request is still the one captured for the current load and connection.
        bool current(const PendingScene& argPending) {
            return (argPending.conversationId.empty() || argPending.admitted || std::chrono::steady_clock::now() < argPending.deadline) &&
                LoadEpoch::matches(argPending.session) && ServerSocket::get().connectionEpoch() == argPending.connection &&
                ServerHandshake::get().directorSceneGeneration() == argPending.capability &&
                DirectorScenePlayback::get(argPending.channel).dialogueFence() == argPending.fence;
        }

        // Shows argText when this load is still the one being played.
        void tell(const LoadSession& argSession, const std::string& argText) {
            const auto show = [argSession, argText]() {
                if (LoadEpoch::matches(argSession)) {
                    ChatView::addLine({}, argText, "system");
                }
            };
            if (ActorCondition::onMainThread()) {
                show();
                return;
            }
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, show);
            }
        }

        // Completes the one line wait, if it is still the line argBody answers. Null leaves it unfinished.
        void finishLine(const std::shared_ptr<std::promise<std::optional<nlohmann::json>>>& argExpected,
            std::optional<nlohmann::json> argBody) {
            std::shared_ptr<std::promise<std::optional<nlohmann::json>>> promise;
            {
                std::lock_guard lock(mutex);
                const auto slot = std::ranges::find_if(waits, [&](const auto& wait) {
                    return wait && !wait->finished && wait->promise == argExpected;
                });
                if (slot == waits.end()) {
                    return;
                }
                auto& waiting = *slot;
                waiting->finished = true;
                promise = waiting->promise;
                waiting.reset();
            }
            if (!promise) {
                return;
            }
            try {
                promise->set_value(std::move(argBody));
            } catch (const std::future_error&) {
            }
        }

        // True when argBody is the typed line for the wait that is open.
        bool lineEcho(const nlohmann::json& argBody, const LineWait& argWait, const PendingScene& argPending) {
            if (!onlyKeys(argBody, {"type", "playthrough_id", "session_id", "chain_id", "plan_id", "plan_message_id", "line_index",
                    "speaker_rid", "speaker_character_id", "status", "duplicate", "actions"})) {
                return false;
            }
            const auto planMessage = intOf(argBody, "plan_message_id");
            const auto lineIndex = intOf(argBody, "line_index");
            const auto characterId = intOf(argBody, "speaker_character_id");
            return textOf(argBody, "type") == DirectorSceneRequest::LINE_TYPE && textOf(argBody, "playthrough_id") == argPending.session.playthroughId &&
                textOf(argBody, "session_id") == argPending.session.sessionId && textOf(argBody, "chain_id") == argPending.chainId &&
                textOf(argBody, "plan_id") == argPending.chainId && planMessage && *planMessage == argWait.planMessageId && lineIndex &&
                *lineIndex == argWait.lineIndex && textOf(argBody, "speaker_rid") == argWait.speakerRid && characterId &&
                *characterId == argWait.characterId;
        }

        // Resolve the single-use message before allowing an executor to use its action.
        bool fetchPreparedAction(const PendingScene& argScene, std::int64_t argId, DirectorSceneAction& argAction) {
            auto received = std::make_shared<std::promise<nlohmann::json>>();
            auto response = received->get_future();
            if (!current(argScene) || !ApiClient::get().get("/api/v1/messages/" + std::to_string(argId),
                    [received](const ApiResponse& argResponse) {
                        received->set_value(!argResponse.withdrawn && argResponse.status == 200 ? argResponse.body : nlohmann::json{});
                    }, argScene.session.localEpoch)) {
                return false;
            }
            if (response.wait_for(std::chrono::seconds(5)) != std::future_status::ready || !current(argScene)) {
                return false;
            }
            const auto body = response.get();
            const auto payload = body.find("payload");
            const auto request = textOf(body, "request_id");
            if (intOf(body, "id") != argId || textOf(body, "message_type") != "dialogue.action" || request.empty() ||
                payload == body.end() || !payload->is_object() || textOf(*payload, "type") != "dialogue.action" ||
                textOf(*payload, "origin_request_id") != request ||
                textOf(*payload, "chain_id") != argScene.chainId || textOf(*payload, "session_id") != argScene.session.sessionId) {
                return false;
            }
            const auto result = payload->find("result");
            if (result == payload->end() || !result->is_object() || textOf(*result, "kind") != "npc_action" ||
                textOf(*result, "action") != argAction.name || textOf(*result, "owner_rid") != argAction.actor.rid ||
                intOf(*result, "character_id") != argAction.actor.characterId) {
                return false;
            }
            if (argAction.name == RoomRental::ACTION) {
                const auto field = result->find(RoomRental::RESULT_FIELD);
                const auto cost = field != result->end() && field->is_object() ? intOf(*field, "cost_gold") : std::nullopt;
                const auto character = field != result->end() && field->is_object() ? intOf(*field, "character_id") : std::nullopt;
                const bool shaped = field != result->end() && field->is_object() && field->size() == 4 && field->contains("chain_id") &&
                    field->contains("owner_rid") && field->contains("character_id") && field->contains("cost_gold");
                if (!shaped || !cost || *cost != argAction.costGold || !character || *character != argAction.actor.characterId ||
                    textOf(*field, "chain_id") != argScene.chainId || textOf(*field, "owner_rid") != argAction.actor.rid) {
                    spdlog::info("director_scene_action_refused action={} reason=room_offer", argAction.name);
                    return false;
                }
            }
            if (argAction.name == FollowActor::ACTION || argAction.name == "inspect") {
                const auto* speaker = captured(argScene, argAction.actor.rid, argAction.actor.characterId);
                const auto field = result->find(argAction.name);
                const bool follow = argAction.name == FollowActor::ACTION;
                const bool shaped = field != result->end() && field->is_object() &&
                    ((follow && field->size() == 1 && field->contains("target_rid")) ||
                        (!follow && onlyKeys(*field, {"target_rid", "target_name"}) && field->size() == 2));
                const auto targetRid = shaped ? textOf(*field, "target_rid") : std::string();
                const auto targetName = follow ? std::string() : textOf(*field, "target_name");
                if (!speaker || !shaped || targetRid.empty() || targetRid != argAction.targetRid ||
                    (!follow && targetName.empty()) || !frozenOn(*speaker, argAction.name, targetRid, targetName)) {
                    return false;
                }
            }
            argAction.payload = *payload;
            argAction.payload["message_id"] = argId;
            return true;
        }

        // The server may withhold an action that failed dispatch-time eligibility.
        bool bindPreparedActions(const PendingScene& argScene, DirectorSceneLine& argLine, const nlohmann::json& argBody) {
            const auto actions = argBody.find("actions");
            if (textOf(argBody, "status") != "prepared" || actions == argBody.end() || !actions->is_array()) {
                return false;
            }

            std::vector<DirectorSceneAction> prepared;
            auto expected = argLine.actions.begin();
            std::int64_t previousId = 0;
            for (const auto& row : *actions) {
                const auto id = intOf(row, "message_id");
                const auto name = textOf(row, "action");
                const auto target = textOf(row, "target_rid");
                const bool rent = name == RoomRental::ACTION;
                while (expected != argLine.actions.end() && (expected->name != name || expected->targetRid != target)) {
                    ++expected;
                }
                const bool keys = rent ? onlyKeys(row, {"action", "message_id", "cost_gold"}) && !row.contains("target_rid")
                                        : onlyKeys(row, {"action", "message_id", "target_rid"});
                const auto echoedFee = rent && row.contains("cost_gold") ? intOf(row, "cost_gold") : std::nullopt;
                if (!keys || (row.contains("target_rid") && target.empty()) || (rent && row.contains("cost_gold") &&
                    (!echoedFee || expected == argLine.actions.end() || *echoedFee != expected->costGold)) ||
                    !id || *id <= previousId || expected == argLine.actions.end()) {
                    return false;
                }
                auto action = *expected++;
                if (!fetchPreparedAction(argScene, *id, action)) {
                    return false;
                }
                prepared.push_back(std::move(action));
                previousId = *id;
            }
            argLine.actions = std::move(prepared);
            return true;
        }

        // The plan the controller can admit, or nothing when the message is not the captured roster.
        std::optional<DirectorScenePlan> planFrom(const PendingScene& argPending, std::int64_t argMessageId, const nlohmann::json& argPayload) {
            if (!onlyKeys(argPayload, {"type", "schema", "plan_id", "chain_id", "conversation_id", "playthrough_id", "session_id", "cast", "lines", "actions"})) {
                spdlog::info("director_scene_refused reason=shape");
                return std::nullopt;
            }
            if (textOf(argPayload, "type") != DirectorSceneRequest::REQUEST_TYPE || textOf(argPayload, "schema") != DirectorSceneRequest::PLAN_SCHEMA ||
                (argPending.conversationId.empty() ? argPayload.contains("conversation_id") :
                    textOf(argPayload, "conversation_id") != argPending.conversationId) ||
                textOf(argPayload, "plan_id") != argPending.chainId || textOf(argPayload, "chain_id") != argPending.chainId ||
                textOf(argPayload, "playthrough_id") != argPending.session.playthroughId ||
                textOf(argPayload, "session_id") != argPending.session.sessionId) {
                spdlog::info("director_scene_refused reason=identity");
                return std::nullopt;
            }
            const auto cast = argPayload.find("cast");
            const auto lines = argPayload.find("lines");
            const auto actions = argPayload.find("actions");
            if (cast == argPayload.end() || lines == argPayload.end() || actions == argPayload.end() || !cast->is_array() || !lines->is_array() ||
                !actions->is_array() || cast->size() != argPending.roster.size() || lines->empty() || lines->size() > 5 || actions->size() > 3) {
                spdlog::info("director_scene_refused reason=roster");
                return std::nullopt;
            }
            for (std::size_t index = 0; index < cast->size(); ++index) {
                const auto& entry = (*cast)[index];
                const auto order = intOf(entry, "order");
                const auto characterId = intOf(entry, "character_id");
                if (!onlyKeys(entry, {"order", "rid", "character_id", "name"}) || !order || *order != static_cast<std::int64_t>(index + 1) ||
                    !characterId || textOf(entry, "rid") != argPending.roster[index].actor.rid ||
                    *characterId != argPending.roster[index].actor.characterId || textOf(entry, "name").empty()) {
                    spdlog::info("director_scene_refused reason=roster index={}", index + 1);
                    return std::nullopt;
                }
            }
            DirectorScenePlan plan;
            plan.sceneId = argPending.chainId;
            plan.chainId = argPending.chainId;
            plan.session = argPending.session;
            plan.connectionEpoch = argPending.connection;
            std::uint32_t nextIndex = 1;
            for (const auto& entry : *lines) {
                const auto number = intOf(entry, "line");
                const auto speakerCharacter = intOf(entry, "speaker_character_id");
                const auto audio = entry.contains("audio_file") ? textOf(entry, "audio_file") : std::string();
                if (!onlyKeys(entry, {"line", "speaker_rid", "speaker_character_id", "speaker_name", "listener_rid", "listener_character_id",
                        "listener_name", "text", "audio_file"}) ||
                    !number || *number != nextIndex || !speakerCharacter || !spokenText(textOf(entry, "text")) ||
                    (entry.contains("audio_file") && (!entry["audio_file"].is_string() || !audioName(audio)))) {
                    spdlog::info("director_scene_refused reason=line");
                    return std::nullopt;
                }
                const auto* speaker = captured(argPending, textOf(entry, "speaker_rid"), *speakerCharacter);
                if (!speaker) {
                    spdlog::info("director_scene_refused reason=speaker line={}", nextIndex);
                    return std::nullopt;
                }
                DirectorSceneLine line;
                line.index = nextIndex;
                line.speaker = speaker->actor;
                const bool playerListener = entry.contains("listener_rid") && entry["listener_rid"].is_null() &&
                    entry.contains("listener_character_id") && entry["listener_character_id"].is_null();
                if (playerListener) {
                    line.listener = argPending.player;
                } else {
                    const auto listenerCharacter = intOf(entry, "listener_character_id");
                    const auto* listener = listenerCharacter ? captured(argPending, textOf(entry, "listener_rid"), *listenerCharacter) : nullptr;
                    if (!listener || listener->actor.rid == speaker->actor.rid) {
                        spdlog::info("director_scene_refused reason=listener line={}", nextIndex);
                        return std::nullopt;
                    }
                    line.listener = listener->actor;
                }
                DirectorSceneSpeechPart part;
                part.text = textOf(entry, "text");
                part.audioPath = audio;
                part.utteranceId = "s" + std::to_string(argMessageId) + "l" + std::to_string(nextIndex);
                line.parts.push_back(std::move(part));
                plan.lines.push_back(std::move(line));
                ++nextIndex;
            }
            for (const auto& entry : *actions) {
                const auto after = intOf(entry, "after_line");
                const auto characterId = intOf(entry, "speaker_character_id");
                const auto name = textOf(entry, "action");
                const bool rent = name == RoomRental::ACTION;
                const bool keys = rent ? onlyKeys(entry, {"after_line", "speaker_rid", "speaker_character_id", "action", "cost_gold"})
                                        : onlyKeys(entry, {"after_line", "speaker_rid", "speaker_character_id", "action", "target_rid"});
                if (!keys || !after || !characterId || name.empty() || *after < 1 || static_cast<std::size_t>(*after) > plan.lines.size()) {
                    spdlog::info("director_scene_refused reason=action");
                    return std::nullopt;
                }
                auto& line = plan.lines[static_cast<std::size_t>(*after - 1)];
                if (textOf(entry, "speaker_rid") != line.speaker.rid || *characterId != line.speaker.characterId) {
                    spdlog::info("director_scene_refused reason=action_actor line={}", line.index);
                    return std::nullopt;
                }
                const auto* speaker = captured(argPending, line.speaker.rid, line.speaker.characterId);
                const bool allowed = speaker && std::ranges::find(speaker->actions, name) != speaker->actions.end();
                if (!allowed) {
                    spdlog::info("director_scene_refused reason=action_not_offered action={}", name);
                    return std::nullopt;
                }
                const auto offered = speaker->offerGenerations.find(name);
                const bool tracked = DirectorSceneActions::requiresOfferGeneration(name);
                if (tracked && (offered == speaker->offerGenerations.end() || offered->second == 0)) {
                    spdlog::info("director_scene_refused reason=action_generation action={}", name);
                    return std::nullopt;
                }
                DirectorSceneAction action;
                action.name = name;
                if (tracked) {
                    action.offerGeneration = offered->second;
                }
                const bool targeted = name == FollowActor::ACTION || name == "inspect";
                action.targetRid = textOf(entry, "target_rid");
                if (rent) {
                    const auto cost = intOf(entry, "cost_gold");
                    if (!cost || *cost < RoomRental::MIN_COST || *cost > RoomRental::MAX_COST || entry.contains("target_rid")) {
                        spdlog::info("director_scene_refused reason=action_fee line={}", line.index);
                        return std::nullopt;
                    }
                    action.costGold = static_cast<std::int32_t>(*cost);
                } else if ((targeted && (action.targetRid.empty() || !frozenOn(*speaker, name, action.targetRid, {}))) ||
                    (!targeted && entry.contains("target_rid"))) {
                    spdlog::info("director_scene_refused reason=action_target line={}", line.index);
                    return std::nullopt;
                }
                action.actor = line.speaker;
                action.payload = nlohmann::json::object();
                line.actions.push_back(std::move(action));
            }
            // The Director decides where the scene ends. A line to the player never cuts the ones after it:
            // the user may want several NPCs to talk to them.
            return plan;
        }

        // Playback worker. Reports the completed line and binds the actions the server prepared.
        bool completeLine(const DirectorSceneWitness& argWitness, DirectorSceneLine& argLine) {
            PendingScene scene;
            auto promise = std::make_shared<std::promise<std::optional<nlohmann::json>>>();
            auto future = promise->get_future();
            {
                std::lock_guard lock(mutex);
                auto* pending = findScene(argWitness.chainId);
                if (!pending || !pending->admitted || pending->chainId != argWitness.chainId || pending->planMessageId <= 0 || !current(*pending)) {
                    return false;
                }
                if (argLine.index == 0 || argLine.parts.empty() || argLine.speaker.rid.empty()) {
                    return false;
                }
                scene = *pending;
                auto& waiting = waits[scene.channel];
                if (waiting) {
                    return false;
                }
                waiting = LineWait{scene.chainId, scene.planMessageId, argLine.index, argLine.speaker.rid, argLine.speaker.characterId, false,
                    promise};
            }
            nlohmann::json body = {{"type", DirectorSceneRequest::LINE_TYPE}, {"playthrough_id", scene.session.playthroughId},
                {"session_id", scene.session.sessionId}, {"chain_id", scene.chainId}, {"plan_id", scene.chainId},
                {"plan_message_id", scene.planMessageId}, {"line_index", argLine.index}, {"speaker_rid", argLine.speaker.rid},
                {"speaker_character_id", argLine.speaker.characterId}};
            if (!scene.conversationId.empty()) {
                body["conversation_id"] = scene.conversationId;
                body["hearers"] = argWitness.hearers;
            }
            const auto capability = scene.capability;
            const auto fence = scene.fence;
            const auto connection = scene.connection;
            const auto session = scene.session;
            const auto onAnswer = [promise](const ApiResponse& argResponse) {
                if (argResponse.withdrawn || argResponse.status == 0 || !argResponse.body.is_object()) {
                    finishLine(promise, std::nullopt);
                    return;
                }
                const auto type = textOf(argResponse.body, "type");
                if (argResponse.status == 200 && type == DirectorSceneRequest::LINE_TYPE) {
                    finishLine(promise, argResponse.body);
                    return;
                }
                if (argResponse.status == 202 || (argResponse.status == 200 && type == "dialogue.accepted")) {
                    spdlog::info("director_scene_line_queued status={}", argResponse.status);
                    return;
                }
                finishLine(promise, std::nullopt);
            };
            const auto canSend = [capability, fence, connection, session, channel = scene.channel]() {
                return ServerHandshake::get().directorSceneGeneration() == capability && DirectorScenePlayback::get(channel).dialogueFence() == fence &&
                    ServerSocket::get().connectionEpoch() == connection && LoadEpoch::matches(session);
            };
            spdlog::info("director_scene_line_requested line={} speaker={}", argLine.index, argLine.speaker.rid);
            if (!ApiClient::get().post(DirectorSceneRequest::LINE_PATH, std::move(body), onAnswer, scene.session.localEpoch, canSend)) {
                finishLine(promise, std::nullopt);
                return false;
            }
            if (future.wait_for(std::chrono::seconds(45)) != std::future_status::ready) {
                finishLine(promise, std::nullopt);
                spdlog::warn("director_scene_line_timeout line={}", argLine.index);
                return false;
            }
            const auto answered = future.get();
            if (!answered) {
                return false;
            }
            {
                std::lock_guard lock(mutex);
                auto* pending = findScene(scene.chainId);
                if (!pending || !current(*pending)) {
                    return false;
                }
                if (!lineEcho(*answered, LineWait{scene.chainId, scene.planMessageId, argLine.index, argLine.speaker.rid, argLine.speaker.characterId, true, {}},
                        *pending)) {
                    spdlog::info("director_scene_line_refused line={} reason=echo", argLine.index);
                    return false;
                }
            }
            return bindPreparedActions(scene, argLine, *answered);
        }
    }

    // Start additional workers only after negotiation. Both start methods are idempotent on reconnect.
    void DirectorSceneRequest::startMultichat() {
        if (!ConversationRegistry::enabled()) {
            return;
        }
        for (std::size_t i = 1; i < AudioManager::EXTRA_VOICE; ++i) {
            if (!SpeakerManager::get(i).start() || !DirectorScenePlayback::get(i).start()) {
                spdlog::error("multichat_queue_unavailable channel={}", i);
            }
        }
        if (!SpeakerManager::get(AudioManager::EXTRA_VOICE).start()) {
            spdlog::error("multichat_extra_voice_unavailable");
        }
    }

    void DirectorSceneRequest::install() {
        // The playback worker calls these. The line request finishes before the next line starts.
        for (std::size_t i = 0; i < AudioManager::EXTRA_VOICE; ++i) {
            DirectorScenePlayback::get(i).setLineCompletion([](const DirectorSceneWitness& argWitness, DirectorSceneLine& argLine) {
                return completeLine(argWitness, argLine);
            });
            DirectorScenePlayback::get(i).setActionDispatch([](const DirectorSceneWitness& argWitness, const DirectorSceneLine& argLine,
                                                                const DirectorSceneAction& argAction, const std::function<void(bool)>& argSettled) {
                bool prepared = false;
                try {
                    prepared = DirectorSceneActions::prepare(argWitness, argLine, argAction);
                } catch (const std::exception& argError) {
                    spdlog::error("director_scene_action_failed error={}", argError.what());
                }
                if (argSettled) {
                    argSettled(prepared);
                }
            });
        }
    }

    bool DirectorSceneRequest::eligible(const LoadSession& argSession) {
        // A selected pair is the smallest scene. One companion keeps the existing Director instruction.
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) || !ServerHandshake::get().directorSceneGeneration()) {
            return false;
        }
        const auto group = DialogueRequests::explicitGroup(argSession);
        return group.size() >= MIN_ACTORS && group.size() <= MAX_ACTORS;
    }

    namespace {
        // A server can accept a request but finish without publishing a plan.
        void expirePendingScenes() {
            if (!ConversationRegistry::enabled()) {
                return;
            }
            std::vector<std::string> expired;
            {
                std::lock_guard lock(mutex);
                const auto now = std::chrono::steady_clock::now();
                for (const auto& [id, scene] : scenes) {
                    if (!scene.admitted && scene.deadline <= now && !scene.conversationId.empty()) {
                        expired.push_back(id);
                    }
                }
            }
            // A late plan fails current(). Release captures and notify the server outside the lock.
            for (const auto& id : expired) {
                DirectorSceneRequest::abort(id);
            }
        }

        // Reserve a disjoint cast before posting. Pending generation counts against the limit too.
        bool queueScene(PendingScene scene, nlohmann::json body, const LoadSession& argSession, std::size_t argActors, bool argAutomatic) {
            if (body.contains("multichat") && std::ranges::any_of(scene.roster, [](const auto& member) {
                    return DialogueResults::reservedForPlayer(member.actor.rid) || SpeakerManager::get().hasLineFor(member.actor.formId);
                })) {
                return false;
            }
            const auto chainId = scene.chainId;
            const auto capabilityGeneration = scene.capability;
            auto channel = scene.channel;
            auto fence = scene.fence;
            const auto connection = scene.connection;
            {
                std::lock_guard lock(mutex);
                const auto now = std::chrono::steady_clock::now();
                // Physical queue zero also owns the first server reservation when voices are serialized.
                if (body.contains("multichat") && SpeakerManager::queueCount() > 1) {
                    std::array<bool, AudioManager::MAX_CHANNELS> occupied{};
                    for (std::size_t i = 1; i < occupied.size(); ++i) {
                        occupied[i] = i >= SpeakerManager::queueCount() || !ConversationRegistry::members(i).empty() || !DirectorScenePlayback::get(i).available();
                    }
                    for (const auto& [id, other] : scenes) {
                        occupied[other.channel] = true;
                        for (const auto& member : other.roster) {
                            if (std::ranges::any_of(scene.roster, [&](const auto& actor) {
                                    return member.actor.formId == actor.actor.formId || member.actor.characterId == actor.actor.characterId;
                                })) {
                                return false;
                            }
                        }
                    }
                    const auto free = std::find(occupied.begin() + 1, occupied.end(), false);
                    if (free == occupied.end() || occupied[0]) {
                        return false;
                    }
                    scene.channel = static_cast<std::size_t>(free - occupied.begin());
                    channel = scene.channel;
                    fence = DirectorScenePlayback::get(channel).dialogueFence();
                    scene.fence = fence;
                    body["multichat"] = channel;
                } else {
                    if ((!scene.conversationId.empty() && !scenes.empty()) ||
                        std::ranges::any_of(scenes, [](const auto& entry) { return entry.second.channel != 0; })) {
                        return false;
                    }
                    scenes.clear();
                }
                scene.deadline = now + std::chrono::seconds(100);
                scenes.emplace(chainId, std::move(scene));
            }
            const auto onAnswer = [session = argSession, chainId, automatic = argAutomatic](const ApiResponse& argResponse) {
                if (argResponse.withdrawn) {
                    return;
                }
                bool rejected = false;
                std::string problem = "The Director scene could not be sent.";
                {
                    std::lock_guard lock(mutex);
                    if (!scenes.contains(chainId)) {
                        return;
                    }
                    if (argResponse.status == 202) {
                        spdlog::info("director_scene_queued chain={}", chainId);
                        return;
                    }
                    scenes.erase(chainId);
                    rejected = true;
                    if (argResponse.status == 404) {
                        problem = "Update the server to use a Director scene.";
                    } else if (argResponse.status == 409 && argResponse.body.is_object()) {
                        const auto error = argResponse.body.find("error");
                        if (error != argResponse.body.end() && error->is_string()) {
                            problem = Text::limit(error->get<std::string>(), 200);
                        }
                    }
                }
                if (rejected) {
                    RoomRental::get().releaseScenes(chainId);
                    if (automatic) {
                        spdlog::info("director_moment_scene_refused chain={} status={}", chainId, argResponse.status);
                    } else {
                        tell(session, problem);
                    }
                }
            };
            const auto canSend = [capabilityGeneration, fence, connection, channel, session = argSession]() {
                return ServerHandshake::get().directorSceneGeneration() == capabilityGeneration && DirectorScenePlayback::get(channel).dialogueFence() == fence &&
                    ServerSocket::get().connectionEpoch() == connection && LoadEpoch::matches(session);
            };
            if (!ApiClient::get().post(DirectorSceneRequest::REQUEST_PATH, std::move(body), onAnswer, argSession.localEpoch, canSend)) {
                {
                    std::lock_guard lock(mutex);
                    scenes.erase(chainId);
                }
                RoomRental::get().releaseScenes(chainId);
                if (argAutomatic) {
                    spdlog::info("director_moment_scene_not_queued chain={}", chainId);
                }
                return false;
            }
            spdlog::info("director_scene_request chain={} actors={} automatic={}", chainId, argActors, argAutomatic);
            return true;
        }
    }

    bool DirectorSceneRequest::send(const std::string& argText, const LoadSession& argSession) {
        // The caller has already reset dialogue, so the fence read here is the one this request must keep.
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession)) {
            return false;
        }
        if (argText.empty() || argText.size() > 1000) {
            tell(argSession, "Keep your Director instruction under 1,000 bytes.");
            return false;
        }
        for (const unsigned char character : argText) {
            if (character < 0x20) {
                tell(argSession, "Keep your Director instruction under 1,000 bytes.");
                return false;
            }
        }
        const auto capability = ServerHandshake::get().directorSceneGeneration();
        auto* player = RE::PlayerCharacter::GetSingleton();
        const auto group = DialogueRequests::explicitGroup(argSession);
        if (!capability || !player || group.size() < MIN_ACTORS || group.size() > MAX_ACTORS) {
            tell(argSession, "Director needs at least two selected companions for a scene.");
            return false;
        }
        PendingScene scene;
        scene.chainId = Uuid::random();
        scene.session = argSession;
        scene.connection = ServerSocket::get().connectionEpoch();
        scene.fence = DirectorScenePlayback::get().dialogueFence();
        scene.capability = *capability;
        scene.gamets = SaveState::currentGamets();
        scene.player.formId = SpeechLine::PLAYER_ID;
        scene.player.nativeHandle = player->GetHandle().native_handle();
        scene.player.rid = ReferenceResolver::toRid(SpeechLine::PLAYER_ID);
        scene.player.characterId = 0;
        if (scene.connection == 0 || scene.player.nativeHandle == 0 || !current(scene)) {
            tell(argSession, "The Director scene could not be sent.");
            return false;
        }
        nlohmann::json roster = nlohmann::json::array();
        for (const auto& member : group) {
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(member.formId);
            if (!actor || actor->GetHandle().native_handle() != member.nativeHandle) {
                RoomRental::get().releaseScenes(scene.chainId);
                tell(argSession, "A selected companion is no longer here.");
                return false;
            }
            CapturedActor capturedActor;
            capturedActor.actor.formId = member.formId;
            capturedActor.actor.nativeHandle = member.nativeHandle;
            capturedActor.actor.rid = member.rid;
            capturedActor.actor.characterId = member.characterId;
            auto offers = DirectorSceneActions::offersFor(*actor, argSession, scene.chainId, capturedActor.actions,
                capturedActor.offerGenerations);
            collectFollow(*actor, argSession, capturedActor);
            collectInspect(*actor, capturedActor);
            scene.roster.push_back(std::move(capturedActor));
            roster.push_back(rosterRow(scene.roster.back(), std::move(offers)));
        }
        nlohmann::json body = {{"type", REQUEST_TYPE}, {"playthrough_id", argSession.playthroughId}, {"session_id", argSession.sessionId},
            {"chain_id", scene.chainId}, {"gamets", scene.gamets}, {"gametm", ContextEvents::currentGametm()}, {"text", argText},
            {"roster", std::move(roster)}};
        if (ConversationRegistry::enabled()) {
            scene.conversationId = Uuid::random();
            body["conversation_id"] = scene.conversationId;
            body["multichat"] = 1;
            body["connection_epoch"] = scene.connection;
            body["generations"] = static_cast<int>(ServerHandshake::get().conversations().generations);
        }
        while (true) {
            try {
                if (body.dump().size() <= 8192) {
                    break;
                }
            } catch (const nlohmann::json::type_error&) {
                RoomRental::get().releaseScenes(scene.chainId);
                tell(argSession, "The Director scene could not be sent.");
                return false;
            }
            if (!dropFarthestTarget(scene.roster)) {
                break;
            }
            nlohmann::json trimmed = nlohmann::json::array();
            for (const auto& actor : scene.roster) {
                nlohmann::json offers = nlohmann::json::object();
                const auto row = std::ranges::find_if(body["roster"], [&](const nlohmann::json& argRow) {
                    return textOf(argRow, "rid") == actor.actor.rid;
                });
                if (row != body["roster"].end() && row->contains("offers") && (*row)["offers"].is_object()) {
                    offers = (*row)["offers"];
                    offers.erase(FollowActor::CAPABILITY);
                    offers.erase("inspect");
                }
                trimmed.push_back(rosterRow(actor, std::move(offers)));
            }
            body["roster"] = std::move(trimmed);
        }
        std::size_t bytes = 0;
        try {
            bytes = body.dump().size();
        } catch (const nlohmann::json::type_error&) {
            RoomRental::get().releaseScenes(scene.chainId);
            tell(argSession, "The Director scene could not be sent.");
            return false;
        }
        if (bytes > 8192) {
            RoomRental::get().releaseScenes(scene.chainId);
            tell(argSession, "The Director scene is too large to send.");
            return false;
        }
        expirePendingScenes();
        const auto chain = scene.chainId;
        if (!queueScene(std::move(scene), std::move(body), argSession, group.size(), false)) {
            RoomRental::get().releaseScenes(chain);
            tell(argSession, SpeakerManager::queueCount() > 1 && ServerHandshake::get().multichatAvailable()
                ? "Scene unavailable. Choose a free group or try again later."
                : "The server queue is full. Try Direct again.");
            return false;
        }
        return true;
    }

    // A bystander can hear a dynamic exchange without becoming its next speaker.
    bool DirectorSceneRequest::reservedForScene(const std::string& argRid, const std::string& argExceptChain) {
        std::lock_guard lock(mutex);
        return std::ranges::any_of(scenes, [&](const auto& entry) {
            return entry.first != argExceptChain && !entry.second.conversationId.empty() && std::ranges::any_of(entry.second.roster, [&](const auto& member) {
                return member.actor.rid == argRid;
            });
        });
    }

    // Take a snapshot on the game thread before considering a free channel for NPC conversation.
    bool DirectorSceneRequest::channelReserved(std::size_t argChannel) {
        expirePendingScenes();
        std::lock_guard lock(mutex);
        return std::ranges::any_of(scenes, [&](const auto& entry) {
            return !entry.second.channel || entry.second.channel == argChannel;
        });
    }

    bool DirectorSceneRequest::sendMoment(const std::string& argMomentId, const std::vector<MomentActor>& argRoster,
        const LoadSession& argSession) {
        // A plugin scene has a stored direction and cast, so the request carries neither text nor offers,
        // and every refusal is logged instead of told to the player.
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) || argMomentId.empty() || argMomentId.size() > 64) {
            return false;
        }
        const auto capability = ServerHandshake::get().directorSceneGeneration();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!capability || !player || argRoster.empty() || argRoster.size() > MAX_ACTORS) {
            spdlog::info("director_moment_scene_skipped moment={} reason=not_eligible", argMomentId);
            return false;
        }
        expirePendingScenes();
        const bool concurrent = SpeakerManager::queueCount() > 1 && ServerHandshake::get().multichatAvailable();
        if (!concurrent) {
            std::lock_guard lock(mutex);
            // A scene the player asked for, or another plugin request, is still being planned.
            if (std::ranges::any_of(scenes, [](const auto& entry) { return entry.second.channel || !entry.second.admitted; })) {
                spdlog::info("director_moment_scene_skipped moment={} reason=scene_pending", argMomentId);
                return false;
            }
        }
        PendingScene scene;
        scene.chainId = Uuid::random();
        scene.session = argSession;
        scene.connection = ServerSocket::get().connectionEpoch();
        scene.fence = DirectorScenePlayback::get().dialogueFence();
        scene.capability = *capability;
        scene.gamets = SaveState::currentGamets();
        scene.player.formId = SpeechLine::PLAYER_ID;
        scene.player.nativeHandle = player->GetHandle().native_handle();
        scene.player.rid = ReferenceResolver::toRid(SpeechLine::PLAYER_ID);
        scene.player.characterId = 0;
        if (scene.connection == 0 || scene.player.nativeHandle == 0 || !current(scene)) {
            return false;
        }
        nlohmann::json roster = nlohmann::json::array();
        for (const auto& member : argRoster) {
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(member.formId);
            if (!actor || actor->GetHandle().native_handle() != member.nativeHandle || actor->IsDead() || member.characterId <= 0) {
                spdlog::info("director_moment_scene_skipped moment={} reason=actor_gone rid={}", argMomentId, member.rid);
                return false;
            }
            CapturedActor capturedActor;
            capturedActor.actor.formId = member.formId;
            capturedActor.actor.nativeHandle = member.nativeHandle;
            capturedActor.actor.rid = member.rid;
            capturedActor.actor.characterId = member.characterId;
            scene.roster.push_back(std::move(capturedActor));
            roster.push_back(rosterRow(scene.roster.back(), nlohmann::json::object()));
        }
        nlohmann::json body = {{"type", REQUEST_TYPE}, {"playthrough_id", argSession.playthroughId}, {"session_id", argSession.sessionId},
            {"chain_id", scene.chainId}, {"gamets", scene.gamets}, {"gametm", ContextEvents::currentGametm()}, {"moment_id", argMomentId},
            {"roster", std::move(roster)}};
        if (ConversationRegistry::enabled()) {
            scene.conversationId = Uuid::random();
            body["multichat"] = 1;
            body["conversation_id"] = scene.conversationId;
            body["connection_epoch"] = scene.connection;
            body["generations"] = static_cast<int>(ServerHandshake::get().conversations().generations);
        }
        const auto actors = argRoster.size();
        return queueScene(std::move(scene), std::move(body), argSession, actors, true);
    }

    void DirectorSceneRequest::onPlan(std::int64_t argMessageId, std::uint64_t argOriginEpoch, const nlohmann::json& argPayload) {
        // The queued plan is admitted only when it names the roster this request captured.
        PendingScene scene;
        {
            std::lock_guard lock(mutex);
            auto* pending = findScene(textOf(argPayload, "plan_id"));
            if (!pending || pending->admitted || argMessageId <= 0 || !LoadEpoch::isReady(argOriginEpoch) || pending->session.localEpoch != argOriginEpoch ||
                !current(*pending) || textOf(argPayload, "plan_id") != pending->chainId) {
                spdlog::info("director_scene_dropped message_id={} reason=not_current", argMessageId);
                return;
            }
            scene = *pending;
        }
        auto plan = planFrom(scene, argMessageId, argPayload);
        if (!plan) {
            abort(scene.chainId, !scene.conversationId.empty());
            tell(scene.session, "The Director scene was refused.");
            return;
        }
        std::string previousOwner;
        {
            std::lock_guard lock(mutex);
            auto* pending = findScene(scene.chainId);
            if (!pending || pending->admitted || !current(*pending)) {
                return;
            }
            pending->admitted = true;
            pending->planMessageId = argMessageId;
            previousOwner.swap(actionOwners[scene.channel]);
            actionOwners[scene.channel] = scene.chainId;
        }
        if (!previousOwner.empty()) {
            DirectorSceneActions::disarm(previousOwner);
            RoomRental::get().releaseScenes(previousOwner);
        }
        DirectorSceneActions::arm(*plan, argMessageId, scene.connection);
        if (!current(scene) || !DirectorScenePlayback::get(scene.channel).admit(std::move(*plan), scene.fence)) {
            abort(scene.chainId, !scene.conversationId.empty());
            spdlog::info("director_scene_dropped message_id={} reason=not_admitted", argMessageId);
            return;
        }
    }

    void DirectorSceneRequest::onLine(std::int64_t argMessageId, std::uint64_t argOriginEpoch, const nlohmann::json& argPayload) {
        // A line delivered on the queue answers the one request the playback worker is waiting on.
        std::lock_guard lock(mutex);
        auto* pending = findScene(textOf(argPayload, "chain_id"));
        if (!pending) {
            return;
        }
        auto& waiting = waits[pending->channel];
        if (!pending->admitted || !waiting || waiting->finished || !LoadEpoch::isReady(argOriginEpoch) ||
            pending->session.localEpoch != argOriginEpoch || argMessageId <= 0) {
            return;
        }
        if (!lineEcho(argPayload, *waiting, *pending)) {
            spdlog::info("director_scene_line_dropped message_id={} reason=echo", argMessageId);
            return;
        }
        auto promise = waiting->promise;
        waiting->finished = true;
        waiting.reset();
        if (!promise) {
            return;
        }
        try {
            promise->set_value(argPayload);
        } catch (const std::future_error&) {
        }
    }

    std::optional<DirectorSceneRequest::FrozenTarget> DirectorSceneRequest::frozenTarget(const std::string& argChainId, RE::FormID argActorId,
        const std::string& argAction, const std::string& argTargetRid, const std::string& argTargetName) {
        // The playback handoff reads the roster captured for this scene. A replaced scene has none.
        std::lock_guard lock(mutex);
        auto* pending = findScene(argChainId);
        if (!pending || argTargetRid.empty()) {
            return std::nullopt;
        }
        for (const auto& actor : pending->roster) {
            if (actor.actor.formId != argActorId) {
                continue;
            }
            const auto* row = frozenOn(actor, argAction, argTargetRid, argTargetName);
            if (!row) {
                return std::nullopt;
            }
            auto copy = *row;
            copy.followConnection = argAction == FollowActor::ACTION ? actor.followConnection : 0;
            return copy;
        }
        return std::nullopt;
    }

    void DirectorSceneRequest::abort(const std::string& argChainId, bool argNotifyServer) {
        std::optional<PendingScene> scene;
        {
            std::lock_guard lock(mutex);
            if (auto* pending = findScene(argChainId)) {
                scene = std::move(*pending);
                scenes.erase(argChainId);
            }
        }
        DirectorSceneActions::disarm(argChainId);
        RoomRental::get().releaseScenes(argChainId);
        if (!argNotifyServer || !scene || !LoadEpoch::matches(scene->session) || scene->connection != ServerSocket::get().connectionEpoch()) {
            return;
        }
        nlohmann::json body = {{"type", "dialogue.cancel"}, {"playthrough_id", scene->session.playthroughId},
            {"session_id", scene->session.sessionId}, {"chain_id", argChainId}, {"gamets", scene->gamets},
            {"gametm", ContextEvents::currentGametm()}, {"reason", "player_cancel"}};
        if (!scene->conversationId.empty()) {
            body["conversation_id"] = scene->conversationId;
        }
        const auto stillConnected = [session = scene->session, connection = scene->connection]() {
            return LoadEpoch::matches(session) && ServerSocket::get().connectionEpoch() == connection;
        };
        ApiClient::get().post("/api/v1/dialogue/cancel", std::move(body), {}, scene->session.localEpoch, stillConnected);
    }

    bool DirectorSceneRequest::hasConcurrentScene() {
        // Preserve the legacy reset on servers that never negotiated independent casts.
        if (!ConversationRegistry::enabled()) {
            return false;
        }
        std::lock_guard lock(mutex);
        const auto now = std::chrono::steady_clock::now();
        return std::ranges::any_of(scenes, [now](const auto& entry) {
            return !entry.second.conversationId.empty() && (entry.second.admitted || entry.second.deadline > now);
        });
    }

    // Let direct address claim the UUID first, then yield the sole playback queue to other player input.
    void DirectorSceneRequest::yieldSharedQueue() {
        if (SpeakerManager::queueCount() != 1 || !ConversationRegistry::enabled()) {
            return;
        }
        std::string chain;
        {
            std::lock_guard lock(mutex);
            if (scenes.empty() || scenes.begin()->second.conversationId.empty()) {
                return;
            }
            chain = scenes.begin()->first;
        }
        DirectorScenePlayback::get().invalidate("player_input");
        abort(chain);
    }

    void DirectorSceneRequest::finish(const std::string& argChainId) {
        // Retain the legacy scene's action bindings until the next turn, as before.
        if (!ConversationRegistry::enabled()) {
            return;
        }
        std::lock_guard lock(mutex);
        if (const auto* scene = findScene(argChainId); scene && !scene->conversationId.empty()) {
            scenes.erase(argChainId);
        }
    }

    void DirectorSceneRequest::cancel() {
        // Release every worker waiting for its own line on a session-wide reset.
        decltype(waits) cancelled;
        {
            std::lock_guard lock(mutex);
            scenes.clear();
            actionOwners = {};
            waits.swap(cancelled);
        }
        DirectorSceneActions::disarm();
        RoomRental::get().releaseScenes();
        for (auto& wait : cancelled) {
            if (wait && wait->promise && !wait->finished) {
                wait->promise->set_value(std::nullopt);
            }
        }
    }
}
