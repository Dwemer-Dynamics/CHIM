// The courier that collects the player's letters to Background Life NPCs. See BglLetterCourier.h.

#include "features/bgl/BglLetterCourier.h"

#include "core/LoadEpoch.h"
#include "skyrim/Papyrus.h"

#include <algorithm>
#include <cctype>
#include <format>
#include <limits>
#include <optional>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        // Gold001, the only gold the courier takes.
        constexpr RE::FormID GOLD_FORM_ID = 0xF;
        // The alias of the WICourier quest that holds the vanilla courier.
        constexpr std::string_view COURIER_ALIAS = "courier";

        // The string field argKey of argParams when it is 1 to argMax bytes long, else empty.
        std::string textOf(const nlohmann::json& argParams, const char* argKey, std::size_t argMax) {
            const auto found = argParams.find(argKey);
            if (found == argParams.end() || !found->is_string()) {
                return {};
            }
            auto value = found->get<std::string>();
            return value.size() <= argMax ? value : std::string();
        }

        // The integer field argKey of argObject within argMin to argMax, or argMin - 1 when it is missing or outside.
        std::int64_t integerOf(const nlohmann::json& argObject, const char* argKey, std::int64_t argMin, std::int64_t argMax) {
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_number_integer()) {
                return argMin - 1;
            }
            const auto value = found->get<std::int64_t>();
            return value >= argMin && value <= argMax ? value : argMin - 1;
        }

        // How many Gold001 units the player carries; 0 when there are none.
        std::int64_t playerGold(RE::PlayerCharacter& argPlayer, RE::TESBoundObject& argGold) {
            auto inventory = argPlayer.GetInventory([&argGold](RE::TESBoundObject& argCandidate) { return &argCandidate == &argGold; });
            const auto found = inventory.find(&argGold);
            return found == inventory.end() ? 0 : std::max<std::int64_t>(0, found->second.first);
        }

        // True while the player can meet a courier: alive, out of combat, and the game running with no
        // dialogue or menu that pauses it.
        bool playerFree(RE::PlayerCharacter& argPlayer) {
            auto* ui = RE::UI::GetSingleton();
            return !argPlayer.IsDead() && !argPlayer.IsInCombat() && argPlayer.GetParentCell() && ui && !ui->GameIsPaused() &&
                   !ui->IsMenuOpen(RE::DialogueMenu::MENU_NAME);
        }

        // ASCII lower case, for the alias name comparison.
        std::string lower(std::string_view argText) {
            std::string result(argText);
            std::ranges::transform(result, result.begin(), [](unsigned char argChar) { return static_cast<char>(std::tolower(argChar)); });
            return result;
        }
    }

    BglLetterCourier& BglLetterCourier::get() {
        // Heap allocated and never deleted: game tasks and Papyrus may still reference it while the process ends.
        static auto* instance = new BglLetterCourier();
        return *instance;
    }

    void BglLetterCourier::install() {
        // The player's gold and the courier are engine data, so the call runs on the game thread and keeps its connection.
        RpcDispatcher::get().add(COLLECT_METHOD, RpcDispatcher::Thread::BoundTask, collect);
    }

    RpcOutcome BglLetterCourier::collect(const nlohmann::json& argParams) {
        // 1. The whole call is checked first, so a malformed one sends no courier.
        // 2. Only the load being played may send a courier: another session is refused.
        // 3. A repeated request_id answers its trip; a walking trip past WALK_LIMIT fails. A new one starts the trip.
        Trip trip;
        trip.sessionId = textOf(argParams, "session_id", MAX_ID);
        trip.requestId = textOf(argParams, "request_id", MAX_ID);
        trip.courierName = textOf(argParams, "courier_name", MAX_NAME);
        trip.fee = integerOf(argParams, "fee", 0, MAX_FEE);
        const auto playthroughId = textOf(argParams, "playthrough_id", MAX_ID);
        const auto letters = argParams.value("letters", nlohmann::json());
        if (playthroughId.empty() || trip.sessionId.empty() || trip.requestId.empty() || trip.courierName.empty() || trip.fee < 0 ||
            !letters.is_array() || letters.empty() || letters.size() > MAX_LETTERS) {
            return RpcOutcome::failure("bad_params", "The call needs the load scope, request_id, courier_name, fee and 1 to 20 letters.");
        }
        for (const auto& letter : letters) {
            const auto letterId = letter.is_object() ? integerOf(letter, "letter_id", 1, std::numeric_limits<std::int64_t>::max()) : 0;
            if (letterId < 1 || std::ranges::find(trip.letterIds, letterId) != trip.letterIds.end()) {
                return RpcOutcome::failure("bad_params", "Each letter needs its own positive letter_id.");
            }
            trip.letterIds.push_back(letterId);
        }
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session || session->sessionId != trip.sessionId || session->playthroughId != playthroughId) {
            return RpcOutcome::failure("wrong_session", "The call is for another load than the one being played.");
        }

        auto&               courier = get();
        std::optional<Trip> known;
        {
            std::lock_guard lock(courier.tripsMutex);
            if (auto* found = courier.findTrip(trip.sessionId, trip.requestId)) {
                if (found->state == "pending" && std::chrono::steady_clock::now() - found->started > WALK_LIMIT) {
                    found->state = "failed";
                    spdlog::warn("bgl_letter_courier_failed request={} reason=walk_limit", found->requestId);
                }
                known = *found;
            }
        }
        const auto answer = known ? *known : courier.startTrip(std::move(trip));
        return RpcOutcome::success({{"playthrough_id", playthroughId}, {"session_id", answer.sessionId}, {"request_id", answer.requestId},
            {"state", answer.state}, {"letter_ids", answer.state == "collected" ? nlohmann::json(answer.letterIds) : nlohmann::json::array()},
            {"charged", answer.charged}});
    }

    BglLetterCourier::Trip BglLetterCourier::startTrip(Trip argTrip) {
        // A player who cannot meet the courier now is asked again on the server's next call; nothing
        // is remembered, so that call starts the trip afresh. A courier that cannot be sent becomes
        // a notice: the fee is taken at once.
        argTrip.state = "pending";
        argTrip.started = std::chrono::steady_clock::now();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !playerFree(*player)) {
            spdlog::info("bgl_letter_courier_waiting request={} reason=player_busy", argTrip.requestId);
            return argTrip;
        }

        auto* base = courierBase();
        if (base) {
            {
                std::lock_guard lock(tripsMutex);
                argTrip.token = std::format("letter-courier-{}", nextToken++);
                remember(argTrip);
            }
            const auto* cell = player->GetParentCell();
            const auto  distance = cell && cell->IsInteriorCell() ? SPAWN_DISTANCE_INSIDE : SPAWN_DISTANCE_OUTSIDE;
            if (Papyrus::letterCourierTrip(player, base, argTrip.courierName, distance, argTrip.token)) {
                spdlog::info("bgl_letter_courier_sent request={} token={} letters={} distance={}", argTrip.requestId, argTrip.token,
                    argTrip.letterIds.size(), distance);
                return argTrip;
            }
            spdlog::warn("bgl_letter_courier_not_sent request={} reason=helper_not_queued", argTrip.requestId);
        }

        std::lock_guard lock(tripsMutex);
        auto* trip = findTrip(argTrip.sessionId, argTrip.requestId);
        if (!trip) {
            remember(std::move(argTrip));
            trip = &trips.back();
        }
        trip->token.clear();
        charge(*trip, nullptr);
        return *trip;
    }

    void BglLetterCourier::charge(Trip& argTrip, RE::Actor* argCourier) {
        // A player short of gold pays what they have. Without a courier actor the gold simply leaves.
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* gold = RE::TESForm::LookupByID<RE::TESBoundObject>(GOLD_FORM_ID);
        if (player && gold && gold->IsGold()) {
            argTrip.charged = std::min(argTrip.fee, playerGold(*player, *gold));
            if (argTrip.charged > 0) {
                const auto reason = argCourier ? RE::ITEM_REMOVE_REASON::kStoreInContainer : RE::ITEM_REMOVE_REASON::kRemove;
                static_cast<void>(player->RemoveItem(gold, static_cast<std::int32_t>(argTrip.charged), reason, nullptr, argCourier));
            }
        }
        argTrip.state = "collected";
        const auto count = argTrip.letterIds.size();
        RE::SendHUDMessage::ShowHUDMessage(
            std::format("{} took {} letter{} for {} gold.", argTrip.courierName, count, count == 1 ? "" : "s", argTrip.charged).c_str(), nullptr, false);
        spdlog::info("bgl_letter_courier_collected request={} letters={} fee={} charged={} courier={}", argTrip.requestId, count, argTrip.fee,
            argTrip.charged, argCourier != nullptr);
    }

    bool BglLetterCourier::isWalking(const std::string& argToken) {
        // The session check drops a helper that outlived its load.
        std::lock_guard lock(tripsMutex);
        const auto* trip = findToken(argToken);
        return trip && trip->state == "pending" && std::chrono::steady_clock::now() - trip->started <= WALK_LIMIT &&
               LoadEpoch::matches(LoadEpoch::ready(), trip->sessionId);
    }

    bool BglLetterCourier::onArrived(RE::Actor* argCourier, const std::string& argToken) {
        // Only a walking trip of this load is charged, and only once.
        std::lock_guard lock(tripsMutex);
        auto* trip = findToken(argToken);
        if (!argCourier || !trip || trip->state != "pending" || !LoadEpoch::matches(LoadEpoch::ready(), trip->sessionId)) {
            spdlog::info("bgl_letter_courier_arrival_ignored token={}", argToken);
            return false;
        }
        charge(*trip, argCourier);
        return true;
    }

    void BglLetterCourier::onFailed(const std::string& argToken, const std::string& argReason) {
        // A trip that already ended keeps its answer.
        std::lock_guard lock(tripsMutex);
        auto* trip = findToken(argToken);
        if (trip && trip->state == "pending") {
            trip->state = "failed";
            spdlog::warn("bgl_letter_courier_failed request={} token={} reason={}", trip->requestId, argToken, argReason);
        }
    }

    RE::TESNPC* BglLetterCourier::courierBase() {
        // The quest is checked by its editor ID, and the alias by its name, so another mod's record at
        // that ID is never taken for the courier. The alias must hold an actor now.
        auto* data = RE::TESDataHandler::GetSingleton();
        auto* quest = data ? data->LookupForm<RE::TESQuest>(COURIER_QUEST, "Skyrim.esm") : nullptr;
        const char* editorId = quest ? quest->GetFormEditorID() : nullptr;
        if (!quest || !editorId || lower(editorId) != "wicourier") {
            spdlog::warn("bgl_letter_courier_base_missing reason=no_quest");
            return nullptr;
        }
        for (auto* alias : quest->aliases) {
            if (!alias || alias->GetVMTypeID() != RE::BGSRefAlias::VMTYPEID || lower(alias->aliasName.c_str()) != COURIER_ALIAS) {
                continue;
            }
            const RE::ObjectRefHandle handle = quest->GetAliasedRef(alias->aliasID);
            const auto reference = handle.get();
            auto*      actor = reference ? reference->As<RE::Actor>() : nullptr;
            auto*      base = actor ? actor->GetActorBase() : nullptr;
            if (base) {
                return base;
            }
            spdlog::warn("bgl_letter_courier_base_missing reason=alias_empty");
            return nullptr;
        }
        spdlog::warn("bgl_letter_courier_base_missing reason=no_alias");
        return nullptr;
    }

    BglLetterCourier::Trip* BglLetterCourier::findTrip(const std::string& argSessionId, const std::string& argRequestId) {
        // Few trips are kept, so a plain scan is enough.
        const auto found =
            std::ranges::find_if(trips, [&](const Trip& argTrip) { return argTrip.sessionId == argSessionId && argTrip.requestId == argRequestId; });
        return found == trips.end() ? nullptr : &*found;
    }

    BglLetterCourier::Trip* BglLetterCourier::findToken(const std::string& argToken) {
        // An empty token is a trip without a walking courier and never matches.
        if (argToken.empty()) {
            return nullptr;
        }
        const auto found = std::ranges::find_if(trips, [&](const Trip& argTrip) { return argTrip.token == argToken; });
        return found == trips.end() ? nullptr : &*found;
    }

    void BglLetterCourier::remember(Trip argTrip) {
        // Bounded, so a long session never grows the list.
        trips.push_back(std::move(argTrip));
        while (trips.size() > REMEMBERED_TRIPS) {
            trips.pop_front();
        }
    }
}
