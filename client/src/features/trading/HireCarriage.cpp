// Hire carriage and hire ferry. One controller, one question and one trip. The question waits the
// same way pay bounty and arrest do: the closing reply is spoken, or 12 seconds pass without an
// explicit speech stop. stopAll() and holdForMicrophone() bump SpeakerManager's stop generation
// before they cut a line. A new line, cancel and push-to-talk drop the offer before that bump.
// Yes calls CarriageTravel::dispatch once the dialogue menu and the message box are gone, and only
// when no other line is still being spoken. This file does not take gold and does not call
// FastTravel. Cancel calls CarriageTravel::cancel, including after dispatch. A ferry confirmation
// uses the same path and names the ferryman, the destination and the fare.

#include "features/trading/HireCarriage.h"
#include "skyrim/GameTask.h"

#include "core/Text.h"
#include "features/connection/ServerHandshake.h"
#include "features/dialogue/CrimeGoldBinding.h"
#include "features/references/ReferenceResolver.h"
#include "features/speech/SpeakerManager.h"
#include "features/trading/CarriageTravel.h"
#include "features/trading/TradeTransfer.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/WorldObservation.h"
#include "ui/ConfirmationView.h"

#include <spdlog/spdlog.h>

#include <atomic>
#include <cmath>
#include <format>
#include <limits>
#include <memory>
#include <string_view>
#include <system_error>
#include <utility>

namespace chim {
    namespace {
        constexpr auto BUTTON_YES = "Yes";
        constexpr auto BUTTON_CANCEL = "Cancel";
        constexpr std::size_t MAX_NAME_BYTES = 96;
        constexpr auto WITHDRAWN_NOTICE = "The carriage offer was withdrawn. Nothing was paid.";
        constexpr auto FERRY_WITHDRAWN_NOTICE = "The ferry offer was withdrawn. Nothing was paid.";
        constexpr auto GIANTS_TOOTH = "Giant's Tooth";
        // Skyrim.esm Tamriel. Looked up by owning file so a load-order prefix is not assumed.
        constexpr RE::FormID TAMRIEL_LOCAL_ID = 0x0000003C;

        // Carriage log names stay hire_carriage. Ferry uses the same event with hire_ferry.
        const char* rideStem(RideKind argKind) { return argKind == RideKind::FERRY ? "hire_ferry" : "hire_carriage"; }

        // The sentence shown when a question that was already up is dropped.
        const char* withdrawnNotice(RideKind argKind) { return argKind == RideKind::FERRY ? FERRY_WITHDRAWN_NOTICE : WITHDRAWN_NOTICE; }

        // Names the ride in a short player notice. The carriage sentence is the original one.
        const char* rideText(RideKind argKind, const char* argCarriage, const char* argFerry) {
            return argKind == RideKind::FERRY ? argFerry : argCarriage;
        }

        // Receives the box's button and only stores it. The game thread applies it.
        class CarriageBoxCallback final : public RE::IMessageBoxCallback {
        public:
            // Remembers which question this is and the load it was shown in.
            CarriageBoxCallback(std::uint64_t argToken, std::uint64_t argEpoch) : token(argToken), epoch(argEpoch) { pad0C = 0; }

            // SDK override. argMessage is the index of the pressed button. Yes is the first button.
            void operator()(std::uint8_t argMessage) override { HireCarriage::get().queueAnswer(token, epoch, static_cast<std::int32_t>(argMessage) == 0); }

        private:
            std::uint64_t token;
            std::uint64_t epoch;
        };

        // The display name with spaces and apostrophes removed. "Shor's Stone" becomes "ShorsStone".
        std::string canonicalName(std::string_view argName) {
            std::string canonical;
            canonical.reserve(argName.size());
            for (const char character : argName) {
                if (character != ' ' && character != '\'') {
                    canonical.push_back(character);
                }
            }
            return canonical;
        }

        // True when the player is asleep or waking. Sitting and riding stay awake.
        bool sleeping(const RE::Actor& argActor) {
            switch (argActor.AsActorState()->GetSitSleepState()) {
                case RE::SIT_SLEEP_STATE::kWantToSleep:
                case RE::SIT_SLEEP_STATE::kWaitingForSleepAnim:
                case RE::SIT_SLEEP_STATE::kIsSleeping:
                case RE::SIT_SLEEP_STATE::kWantToWake:
                    return true;
                default:
                    return false;
            }
        }

        // True when this location, or one of its parents, is named exactly argName.
        bool locationNamed(const RE::BGSLocation* argStart, std::string_view argName) {
            if (!argStart || argName.empty()) {
                return false;
            }
            return WorldObservation::findFirst<RE::BGSLocation>(
                       argStart, [](const RE::BGSLocation* argNode) { return argNode->parentLoc; },
                       [argName](const RE::BGSLocation* argNode) { return Text::from(argNode->GetFullName()) == argName; }) != nullptr;
        }

        // The player's current worldspace is the Skyrim.esm Tamriel form, not a same-named child world.
        bool tamrielWorld(const RE::TESWorldSpace& argWorld) {
            auto* data = RE::TESDataHandler::GetSingleton();
            const auto* tamriel = data ? data->LookupForm<RE::TESWorldSpace>(TAMRIEL_LOCAL_ID, "Skyrim.esm") : nullptr;
            return tamriel && !tamriel->IsDeleted() && &argWorld == tamriel;
        }

        // Excludes a stop the player has already reached. Carriage must share the player's worldspace.
        // Ferry uses that same rule, except Giant's Tooth may be offered while the player is in Tamriel.
        // Coordinates are not compared across two worldspaces. The executor authorizes that crossing.
        bool destinationUnavailable(std::string_view argName, const CarriageDestinations::Destination& argDestination, bool argFerryList) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (!player || player->IsDeleted()) {
                return true;
            }
            if (locationNamed(player->GetCurrentLocation(), argName)) {
                return true;
            }
            auto* world = player->GetWorldspace();
            if (!world || world->IsDeleted()) {
                return true;
            }
            if (world->GetFormID() != argDestination.worldspaceId) {
                return !(argFerryList && argName == GIANTS_TOOTH && tamrielWorld(*world));
            }
            const auto distance = player->GetPosition().GetDistance(argDestination.position);
            return std::isfinite(distance) && distance <= CarriageTravel::ARRIVAL_RADIUS;
        }

        // The listener can be offered a carriage: managed, alive, loaded, and not fighting or sleeping.
        bool safeDriver(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId) {
            if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) || argActor.IsPlayerRef() || argActor.IsDeleted() ||
                argActor.IsDisabled() || !argActor.Is3DLoaded() || !argActor.GetParentCell() || !argActor.GetActorRuntimeData().currentProcess) {
                return false;
            }
            const auto* state = argActor.AsActorState();
            if (!state || state->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || sleeping(argActor) || argActor.IsInCombat()) {
                return false;
            }
            const auto handle = argActor.GetHandle().native_handle();
            auto* base = argActor.GetActorBase();
            if (handle == 0 || !base || base->IsDeleted() || base->GetFormID() == 0) {
                return false;
            }
            const auto character = CrimeGoldBinding::managedCharacter(argActor, argSession, handle);
            return character.has_value() && *character > 0 && (argCharacterId == 0 || *character == argCharacterId);
        }

        // Looks the captured driver up again. An empty handle is not that actor.
        RE::Actor* sameDriver(RE::FormID argActorId, std::uint32_t argHandle, RE::FormID argBaseId, const RE::ObjectRefHandle& argDriver,
            std::int64_t argCharacterId, const LoadSession& argSession) {
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(argActorId);
            if (!actor || actor->GetFormID() != argActorId || actor->GetHandle().native_handle() != argHandle ||
                !safeDriver(*actor, argSession, argCharacterId)) {
                return nullptr;
            }
            auto* base = actor->GetActorBase();
            const auto held = argDriver.get();
            if (!base || base->GetFormID() != argBaseId || !held || held.get() != actor) {
                return nullptr;
            }
            return actor;
        }

        // A JSON integer in 1..2147483647. A string, a fraction, zero and a partial token are not.
        std::optional<std::int32_t> strictCost(const nlohmann::json& argValue) {
            if (!argValue.is_number_integer()) {
                return std::nullopt;
            }
            try {
                const auto wide = argValue.get<std::int64_t>();
                constexpr auto maxGold = static_cast<std::int64_t>(std::numeric_limits<std::int32_t>::max());
                if (wide < 1 || wide > maxGold) {
                    return std::nullopt;
                }
                return static_cast<std::int32_t>(wide);
            } catch (const nlohmann::json::exception&) {
                return std::nullopt;
            }
        }

        // True when the offer object has the five fields and no others.
        bool exactOffer(const nlohmann::json& argOffer) {
            static constexpr const char* keys[] = {"chain_id", "owner_rid", "character_id", "cost_gold", "destination"};
            if (!argOffer.is_object() || argOffer.size() != 5) {
                return false;
            }
            for (const char* key : keys) {
                if (!argOffer.contains(key)) {
                    return false;
                }
            }
            return true;
        }

        // The dialogue menu and the message box both block CarriageTravel::dispatch.
        bool dispatchMenuOpen() {
            auto* ui = RE::UI::GetSingleton();
            return !ui || ui->IsMenuOpen(RE::DialogueMenu::MENU_NAME) || ui->IsMenuOpen(RE::MessageBoxMenu::MENU_NAME);
        }

        // Posts argReceipt when this load is still current. A replaced load is discarded instead.
        void finish(const std::optional<ActionReceipt>& argReceipt, ActionReceipts::Outcome argOutcome, const char* argReason) {
            if (!argReceipt) {
                return;
            }
            if (!LoadEpoch::matches(argReceipt->session)) {
                ActionReceipts::get().discard(*argReceipt);
                return;
            }
            ActionReceipts::get().report(*argReceipt, argOutcome, argReason);
        }

        // One short notice. A worker queues it; a load that has already moved on does not show it.
        void notify(const std::string& argText, const LoadSession& argSession) {
            if (!LoadEpoch::matches(argSession)) {
                return;
            }
            if (ActorCondition::onMainThread()) {
                RE::SendHUDMessage::ShowHUDMessage(argText.c_str(), nullptr, false);
                return;
            }
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                return;
            }
            GameTask::add(tasks, [argText, argSession]() {
                if (LoadEpoch::matches(argSession)) {
                    RE::SendHUDMessage::ShowHUDMessage(argText.c_str(), nullptr, false);
                }
            });
        }
    }

    HireCarriage& HireCarriage::get() {
        // One instance for the process. The offer and the question are not saved.
        static HireCarriage instance;
        return instance;
    }

    bool HireCarriage::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId,
        std::optional<std::uint64_t> argCarriageGeneration, std::optional<std::uint64_t> argFerryGeneration,
        nlohmann::json& argCarriageDestinations, nlohmann::json& argFerryDestinations) {
        // Both lists start empty. A side is filled only when that capability captures at least one stop.
        argCarriageDestinations = nlohmann::json::array();
        argFerryDestinations = nlohmann::json::array();
        const bool carriageRequested = argCarriageGeneration && *argCarriageGeneration != 0;
        const bool ferryRequested = argFerryGeneration && *argFerryGeneration != 0;
        if (argChainId.empty() || (!carriageRequested && !ferryRequested) || !ActorCondition::onMainThread() || !LoadEpoch::matches(argSession)) {
            return false;
        }
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->chainId == argChainId) {
                return false;
            }
        }
        const auto live = ServerHandshake::get().connectionGeneration();
        const auto carriageNow = ServerHandshake::get().hireCarriageGeneration();
        const auto ferryNow = ServerHandshake::get().hireFerryGeneration();
        const bool carriageGate = carriageRequested && carriageNow && *carriageNow == *argCarriageGeneration && *carriageNow == live;
        const bool ferryGate = ferryRequested && ferryNow && *ferryNow == *argFerryGeneration && *ferryNow == live;
        if (!carriageGate && !ferryGate) {
            return false;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || player->GetFormID() != 0x14 || player->GetHandle().native_handle() == 0 || !safeDriver(argActor, argSession, 0)) {
            return false;
        }
        const bool carriageOpen = carriageGate && CarriageDestinations::idle();
        const bool ferryOpen = ferryGate && CarriageDestinations::ferryIdle();
        if (!carriageOpen && !ferryOpen) {
            return false;
        }
        const auto character = CrimeGoldBinding::managedCharacter(argActor, argSession, argActor.GetHandle().native_handle());
        auto* base = argActor.GetActorBase();
        if (!character || !base) {
            return false;
        }
        // One pass per enabled route. The ferry pass is the only one that may keep Giant's Tooth from Tamriel.
        const auto appendStops = [](const std::vector<std::pair<std::string_view, CarriageDestinations::Destination>>& argAvailable,
                                     bool argFerryList, std::vector<Stop>& argStops, nlohmann::json& argNames) {
            argStops.reserve(argAvailable.size());
            for (const auto& [name, destination] : argAvailable) {
                const auto display = std::string(name);
                const auto canonical = canonicalName(display);
                if (display.empty() || display.size() > 64 || canonical.empty() || destinationUnavailable(display, destination, argFerryList)) {
                    continue;
                }
                Stop stop;
                stop.name = display;
                stop.canonical = canonical;
                stop.markerId = destination.markerId;
                stop.worldspaceId = destination.worldspaceId;
                stop.position = destination.position;
                stop.marker = destination.marker;
                argNames.push_back(display);
                argStops.push_back(std::move(stop));
            }
        };
        std::vector<Stop> carriageStops;
        std::vector<Stop> ferryStops;
        nlohmann::json carriageNames = nlohmann::json::array();
        nlohmann::json ferryNames = nlohmann::json::array();
        if (carriageOpen) {
            const auto available = CarriageDestinations::available();
            appendStops(available, false, carriageStops, carriageNames);
        }
        if (ferryOpen) {
            const auto available = CarriageDestinations::availableFerry();
            appendStops(available, true, ferryStops, ferryNames);
        }
        if (carriageStops.empty() && ferryStops.empty()) {
            return false;
        }
        Offer created;
        created.session = argSession;
        created.chainId = argChainId;
        created.ownerRid = ReferenceResolver::toRid(argActor.GetFormID());
        created.npcName = Text::limit(Text::from(argActor.GetDisplayFullName()), MAX_NAME_BYTES);
        created.actorId = argActor.GetFormID();
        created.actorHandle = argActor.GetHandle().native_handle();
        created.actorBaseId = base->GetFormID();
        created.driver = argActor.GetHandle();
        created.characterId = *character;
        created.connection = live;
        created.playerFormId = player->GetFormID();
        created.playerHandle = player->GetHandle().native_handle();
        created.stopGeneration = SpeakerManager::get().currentStopGeneration();
        created.destinations = std::move(carriageStops);
        created.ferryStops = std::move(ferryStops);
        const auto carriageCount = created.destinations.size();
        const auto ferryCount = created.ferryStops.size();
        Dropped dropped;
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->chainId == argChainId) {
                return false;
            }
            if (!LoadEpoch::matches(argSession)) {
                return false;
            }
            dropped = dropLocked(std::nullopt, 0, false, false, "new_line");
            capturedOffer = std::move(created);
        }
        argCarriageDestinations = std::move(carriageNames);
        argFerryDestinations = std::move(ferryNames);
        if (dropped.closeToken != 0) {
            closeDialog(dropped.closeToken);
        }
        if (dropped.shown && dropped.receipt && dropped.notice) {
            notify(dropped.notice, dropped.receipt->session);
        }
        finish(dropped.receipt, ActionReceipts::Outcome::CANCELLED, dropped.reason);
        if (dropped.voidFare) {
            CarriageTravel::get().cancel(dropped.reason);
        }
        wake.notify_all();
        if (carriageCount != 0) {
            spdlog::info("hire_carriage_offered chain_id={} destinations={}", argChainId, carriageCount);
        }
        if (ferryCount != 0) {
            spdlog::info("hire_ferry_offered chain_id={} destinations={}", argChainId, ferryCount);
        }
        return true;
    }

    void HireCarriage::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // The captured chain stays only while this direct line still carries the same live connection generation.
        // hire_carriage and hire_ferry both use that generation.
        Dropped dropped;
        {
            std::lock_guard lock(mutex);
            const bool newLine = !argChainId.empty() &&
                ((capturedOffer && capturedOffer->chainId != argChainId) || (waiting && waiting->chainId != argChainId) ||
                    (prompt && prompt->pending.chainId != argChainId) || (openTrip && openTrip->chainId != argChainId) ||
                    (dispatchingFare && dispatchChain != argChainId));
            const char* reason = newLine ? "new_line" : "cancelled";
            activeChain = argChainId;
            activeConnection = argConnection;
            const auto connection = argConnection.value_or(0);
            dropped = dropLocked(argChainId.empty() ? std::nullopt : std::optional<std::string>(argChainId), connection, true, false, reason);
        }
        wake.notify_all();
        if (dropped.closeToken != 0) {
            closeDialog(dropped.closeToken);
        }
        if (dropped.shown && dropped.receipt && dropped.notice) {
            notify(dropped.notice, dropped.receipt->session);
        }
        finish(dropped.receipt, ActionReceipts::Outcome::CANCELLED, dropped.reason);
        if (dropped.voidFare) {
            CarriageTravel::get().cancel(dropped.reason);
        }
    }

    void HireCarriage::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        if (argChainId.empty()) {
            return;
        }
        Dropped dropped;
        {
            std::lock_guard lock(mutex);
            const bool hit = (capturedOffer && capturedOffer->chainId == argChainId) || (waiting && waiting->chainId == argChainId) ||
                (prompt && prompt->pending.chainId == argChainId) || (openTrip && openTrip->chainId == argChainId) ||
                (dispatchingFare && dispatchChain == argChainId);
            if (!hit) {
                return;
            }
            dropped = dropLocked(argChainId, 0, false, true, "cancelled");
        }
        wake.notify_all();
        if (dropped.closeToken != 0) {
            closeDialog(dropped.closeToken);
        }
        finish(dropped.receipt, ActionReceipts::Outcome::CANCELLED, dropped.reason);
        if (dropped.voidFare) {
            CarriageTravel::get().cancel(dropped.reason);
        }
    }

    void HireCarriage::noteReplyQueued(const std::string& argChainId, const std::string& argRequestId, const std::string& argSessionId,
        std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, std::int64_t argMessageId, bool argAccepted) {
        // The closing reply is the newest NPC line this offer accepted for playback. A line that was
        // not queued leaves none, so a later action cannot ask against an older reply.
        std::lock_guard lock(mutex);
        if (!capturedOffer || capturedOffer->acceptedMessageId || capturedOffer->chainId != argChainId ||
            capturedOffer->session.sessionId != argSessionId || capturedOffer->session.localEpoch != argOriginEpoch ||
            capturedOffer->actorId != argSpeakerId || argMessageId <= 0 || argRequestId.empty()) {
            return;
        }
        if (!argAccepted) {
            capturedOffer->reply.reset();
            return;
        }
        capturedOffer->reply = Reply{argMessageId, argRequestId, argSessionId, argOriginEpoch, argSpeakerId, false, false, false};
    }

    void HireCarriage::noteReplyPlayback(std::int64_t argMessageId, const std::string& argRequestId, const std::string& argChainId,
        const std::string& argSessionId, std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, bool argSpoken) {
        // The first completion of the closing reply wins. A stop-generation change cancels the wait.
        // A skip without that change keeps the 12 second limit.
        std::optional<Pending> ready;
        std::optional<ActionReceipt> stopped;
        const char* stoppedStem = "hire_carriage";
        bool askNow = false;
        {
            std::lock_guard lock(mutex);
            if (!capturedOffer || !capturedOffer->reply || capturedOffer->reply->messageId != argMessageId || capturedOffer->chainId != argChainId ||
                capturedOffer->reply->requestId != argRequestId || capturedOffer->reply->sessionId != argSessionId ||
                capturedOffer->reply->originEpoch != argOriginEpoch || capturedOffer->reply->speakerId != argSpeakerId) {
                return;
            }
            const bool ferryOnly = capturedOffer->destinations.empty() && !capturedOffer->ferryStops.empty();
            const char* stem = waiting && waiting->closingMessageId == argMessageId ? rideStem(waiting->kind)
                                                                                     : (ferryOnly ? "hire_ferry" : "hire_carriage");
            if (capturedOffer->reply->played) {
                spdlog::info("{}_speech_replay message_id={}", stem, argMessageId);
                return;
            }
            capturedOffer->reply->played = true;
            capturedOffer->reply->spoken = argSpoken;
            capturedOffer->reply->speechStopped = SpeakerManager::get().currentStopGeneration() != capturedOffer->stopGeneration;
            if (!waiting || waiting->closingMessageId != argMessageId) {
                return;
            }
            stoppedStem = stem;
            if (capturedOffer->reply->speechStopped) {
                stopped = std::move(waiting->receipt);
                waiting.reset();
                ++waitTicket;
            } else if (argSpoken) {
                ready = takeWaitingLocked();
                askNow = true;
            }
        }
        wake.notify_all();
        if (stopped) {
            spdlog::info("{}_rejected message_id={} reason=speech_stopped", stoppedStem, argMessageId);
            finish(stopped, ActionReceipts::Outcome::CANCELLED, "cancelled");
        }
        if (askNow && ready) {
            schedule(std::move(*ready));
        }
    }

    void HireCarriage::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action names the ride, the sender, the chain, the positive fare and one offered destination.
        // The matching offer object is required. The other ride's offer object is forbidden. The closing
        // id is beside that object. The destination text has to be the captured display name for that
        // ride, and the name with spaces and apostrophes removed has to be that stop's canonical name.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto action = CrimeGoldBinding::text(result, "action");
        const bool ferryAction = action == FERRY_ACTION;
        const bool carriageAction = action == ACTION;
        const RideKind kind = ferryAction ? RideKind::FERRY : RideKind::CARRIAGE;
        const char* stem = rideStem(kind);
        const bool otherRide = ferryAction ? result.contains(RESULT_FIELD) : result.contains(FERRY_RESULT_FIELD);
        const auto offerField = (carriageAction || ferryAction) && !otherRide ? result.find(ferryAction ? FERRY_RESULT_FIELD : RESULT_FIELD)
                                                                               : result.end();
        const bool offerObject = offerField != result.end() && exactOffer(*offerField);
        const auto cost = offerObject ? strictCost(offerField->at("cost_gold")) : std::nullopt;
        const auto destination = offerObject ? CrimeGoldBinding::text(*offerField, "destination") : std::string();
        const auto canonical = canonicalName(destination);
        const auto requestId = CrimeGoldBinding::text(argPayload, "origin_request_id");
        const auto payloadChain = CrimeGoldBinding::text(argPayload, "chain_id");
        const auto offerChain = offerObject ? CrimeGoldBinding::text(*offerField, "chain_id") : std::string();
        const auto owner = CrimeGoldBinding::text(result, "owner_rid");
        const auto offerOwner = offerObject ? CrimeGoldBinding::text(*offerField, "owner_rid") : std::string();
        const auto characterId = CrimeGoldBinding::integer(result, "character_id");
        const auto offerCharacter = offerObject ? CrimeGoldBinding::integer(*offerField, "character_id") : std::nullopt;
        const auto closingId = CrimeGoldBinding::integer(result, CLOSING_FIELD);
        const auto actorId = ReferenceResolver::parseRid(owner);
        const bool bound = (carriageAction || ferryAction) && !otherRide && offerObject && cost && !destination.empty() && !canonical.empty() &&
            !requestId.empty() && !payloadChain.empty() && payloadChain == offerChain && owner == offerOwner && actorId && characterId &&
            offerCharacter && *characterId > 0 && *characterId == *offerCharacter && closingId && *closingId > 0;
        if (!bound) {
            spdlog::info("{}_rejected message_id={} reason=binding_mismatch", stem, argMessageId);
            finish(argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        const auto generation = ferryAction ? ServerHandshake::get().hireFerryGeneration() : ServerHandshake::get().hireCarriageGeneration();
        std::optional<Pending> ready;
        bool replay = false;
        bool superseded = false;
        bool mismatch = false;
        bool speechStopped = false;
        bool wait = false;
        bool busy = false;
        {
            std::lock_guard lock(mutex);
            const bool sameReply = capturedOffer && capturedOffer->reply && capturedOffer->reply->messageId == *closingId &&
                capturedOffer->reply->requestId == requestId && capturedOffer->reply->sessionId == argSession.sessionId &&
                capturedOffer->reply->originEpoch == argSession.localEpoch && capturedOffer->reply->speakerId == *actorId;
            const Stop* stop = nullptr;
            int originalHits = 0;
            int canonicalHits = 0;
            if (capturedOffer) {
                const auto& offered = kind == RideKind::FERRY ? capturedOffer->ferryStops : capturedOffer->destinations;
                for (const auto& candidate : offered) {
                    if (candidate.name == destination) {
                        ++originalHits;
                        stop = &candidate;
                    }
                    if (candidate.canonical == canonical) {
                        ++canonicalHits;
                    }
                }
            }
            const bool destinationMatches = stop && originalHits == 1 && canonicalHits == 1 && stop->canonical == canonical && stop->markerId != 0;
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (waiting || prompt || openTrip || dispatchingFare) {
                busy = true;
            } else if (!generation || activeChain != payloadChain || !activeConnection || *activeConnection != *generation || !capturedOffer ||
                capturedOffer->chainId != payloadChain || capturedOffer->connection != *generation || capturedOffer->session != argSession) {
                superseded = true;
            } else if (!sameReply || capturedOffer->acceptedMessageId || capturedOffer->ownerRid != owner || capturedOffer->actorId != *actorId ||
                capturedOffer->characterId != *characterId || !destinationMatches) {
                mismatch = true;
            } else if (capturedOffer->reply->speechStopped || SpeakerManager::get().currentStopGeneration() != capturedOffer->stopGeneration) {
                capturedOffer->acceptedMessageId = argMessageId;
                speechStopped = true;
            } else {
                capturedOffer->acceptedMessageId = argMessageId;
                Pending pending;
                pending.messageId = argMessageId;
                pending.closingMessageId = *closingId;
                pending.session = argSession;
                pending.chainId = payloadChain;
                pending.requestId = requestId;
                pending.ownerRid = owner;
                pending.npcName = capturedOffer->npcName;
                pending.destination = stop->name;
                pending.canonical = stop->canonical;
                pending.kind = kind;
                pending.actorId = capturedOffer->actorId;
                pending.actorHandle = capturedOffer->actorHandle;
                pending.actorBaseId = capturedOffer->actorBaseId;
                pending.driver = capturedOffer->driver;
                pending.characterId = capturedOffer->characterId;
                pending.connection = capturedOffer->connection;
                pending.playerFormId = capturedOffer->playerFormId;
                pending.playerHandle = capturedOffer->playerHandle;
                pending.markerId = stop->markerId;
                pending.worldspaceId = stop->worldspaceId;
                pending.markerPosition = stop->position;
                pending.marker = stop->marker;
                pending.costGold = *cost;
                pending.stopGeneration = capturedOffer->stopGeneration;
                pending.deadline = Clock::now() + SPEECH_WAIT;
                pending.receipt = std::move(argReceipt);
                if (capturedOffer->reply->played && capturedOffer->reply->spoken) {
                    ready = std::move(pending);
                } else {
                    waiting = std::move(pending);
                    ++waitTicket;
                    wait = true;
                }
            }
        }
        wake.notify_all();
        if (replay) {
            spdlog::info("{}_replay message_id={}", stem, argMessageId);
            return;
        }
        if (busy) {
            spdlog::info("{}_rejected message_id={} reason=pending", stem, argMessageId);
            finish(argReceipt, ActionReceipts::Outcome::REFUSED, "pending");
            return;
        }
        if (superseded) {
            spdlog::info("{}_rejected message_id={} reason=superseded", stem, argMessageId);
            finish(argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        if (mismatch) {
            spdlog::info("{}_rejected message_id={} reason=binding_mismatch", stem, argMessageId);
            finish(argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        if (speechStopped) {
            spdlog::info("{}_rejected message_id={} reason=speech_stopped", stem, argMessageId);
            finish(argReceipt, ActionReceipts::Outcome::CANCELLED, "cancelled");
            return;
        }
        if (wait) {
            spdlog::info("{}_waiting message_id={} closing_message_id={}", stem, argMessageId, *closingId);
            if (!ensureWaiter()) {
                std::optional<Pending> failed;
                {
                    std::lock_guard lock(mutex);
                    if (waiting && waiting->messageId == argMessageId) {
                        failed = takeWaitingLocked();
                    }
                }
                if (failed) {
                    finish(failed->receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
                }
            }
            return;
        }
        if (ready) {
            schedule(std::move(*ready));
        }
    }

    void HireCarriage::onPlayerUpdate() {
        // Returns at once when no question is up and no button has been stored.
        if (!ActorCondition::onMainThread()) {
            return;
        }
        applyAnswer();
        std::optional<ActionReceipt> dropped;
        std::uint64_t token = 0;
        LoadSession session;
        RideKind kind = RideKind::CARRIAGE;
        {
            std::lock_guard lock(mutex);
            if (answer || !prompt || prompt->settled || !prompt->shown || !prompt->inDialog) {
                return;
            }
            token = prompt->uiToken;
            kind = prompt->pending.kind;
        }
        if (token == 0 || ConfirmationView::isAnswerable(token, ConfirmationView::Kind::PAYMENT)) {
            return;
        }
        {
            std::lock_guard lock(mutex);
            if (answer || !prompt || prompt->settled || prompt->uiToken != token) {
                return;
            }
            dropped = std::move(prompt->pending.receipt);
            session = prompt->pending.session;
            kind = prompt->pending.kind;
            prompt.reset();
            ++waitTicket;
        }
        wake.notify_all();
        closeDialog(token);
        spdlog::info("{}_rejected token={} reason=interrupted", rideStem(kind), token);
        notify(withdrawnNotice(kind), session);
        finish(dropped, ActionReceipts::Outcome::CANCELLED, "interrupted");
    }

    void HireCarriage::onAnswer(std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted) {
        // The view calls this on the game thread after it has given focus back.
        get().queueAnswer(argToken, argEpoch, argAccepted);
    }

    void HireCarriage::queueAnswer(std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted) {
        // One answer is stored. The game thread applies it, including when this is already that thread.
        bool queued = false;
        {
            std::lock_guard lock(mutex);
            if (!answer) {
                answer = Answer{argToken, argEpoch, argAccepted};
                queued = true;
            }
        }
        if (!queued) {
            spdlog::info("hire_carriage_answer_dropped token={} reason=answer_pending", argToken);
            return;
        }
        if (ActorCondition::onMainThread()) {
            applyAnswer();
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            return;
        }
        GameTask::add(tasks, []() { HireCarriage::get().applyAnswer(); });
    }

    void HireCarriage::cancel(const char* argReason) {
        // Local state goes first. CarriageTravel voids a fare that has already started.
        const char* reason = argReason && argReason[0] != '\0' ? argReason : "cancelled";
        Dropped dropped;
        {
            std::lock_guard lock(mutex);
            activeChain.clear();
            activeConnection.reset();
            dropped = dropLocked(std::nullopt, 0, false, false, reason);
        }
        wake.notify_all();
        if (dropped.closeToken != 0) {
            closeDialog(dropped.closeToken);
        }
        if (dropped.shown && dropped.receipt && dropped.notice) {
            notify(dropped.notice, dropped.receipt->session);
        }
        finish(dropped.receipt, ActionReceipts::Outcome::CANCELLED, dropped.reason);
        CarriageTravel::get().cancel(reason);
    }

    void HireCarriage::clear() {
        // The load has moved on, or is about to. A receipt for the old game is not posted.
        Dropped dropped;
        {
            std::lock_guard lock(mutex);
            activeChain.clear();
            activeConnection.reset();
            dropped = dropLocked(std::nullopt, 0, false, false, "superseded");
        }
        wake.notify_all();
        if (dropped.closeToken != 0) {
            closeDialog(dropped.closeToken);
        }
        finish(dropped.receipt, ActionReceipts::Outcome::CANCELLED, dropped.reason);
        CarriageTravel::get().cancel("load");
    }

    bool HireCarriage::ensureWaiter() {
        // The waiter joins before its mutex and pending state are destroyed.
        try {
            std::call_once(waiterStarted, [this] { waiter = std::jthread([this](std::stop_token argStop) { runWaiter(argStop); }); });
            return true;
        } catch (const std::system_error& argError) {
            spdlog::error("hire_carriage_waiter_failed code={}", argError.code().value());
            return false;
        }
    }

    void HireCarriage::runWaiter(std::stop_token argStop) {
        // Sleeps until the armed speech deadline or the question deadline. A stop-generation change
        // at the speech deadline cancels. An unchanged generation opens the one question.
        std::unique_lock lock(mutex);
        while (!argStop.stop_requested()) {
            if (!wake.wait(lock, argStop, [this] { return waiting.has_value() || (prompt && prompt->shown && !prompt->settled); }) ||
                argStop.stop_requested()) {
                return;
            }
            const bool speech = waiting.has_value();
            const auto ticket = speech ? waitTicket : (prompt ? prompt->ticket : 0);
            const auto when = speech ? waiting->deadline : prompt->confirmBy;
            const bool replaced = wake.wait_until(lock, argStop, when, [this, speech, ticket] {
                if (speech) {
                    return !waiting || waitTicket != ticket;
                }
                return !prompt || prompt->settled || !prompt->shown || prompt->ticket != ticket;
            });
            if (replaced || argStop.stop_requested()) {
                continue;
            }
            if (speech) {
                if (!waiting || waitTicket != ticket) {
                    continue;
                }
                const bool stopped = SpeakerManager::get().currentStopGeneration() != waiting->stopGeneration;
                auto pending = std::move(*waiting);
                waiting.reset();
                ++waitTicket;
                lock.unlock();
                const char* stem = rideStem(pending.kind);
                if (stopped) {
                    spdlog::info("{}_rejected message_id={} reason=speech_stopped", stem, pending.messageId);
                    finish(pending.receipt, ActionReceipts::Outcome::CANCELLED, "cancelled");
                } else {
                    spdlog::info("{}_timeout message_id={}", stem, pending.messageId);
                    schedule(std::move(pending));
                }
                lock.lock();
                continue;
            }
            if (!prompt || prompt->settled || !prompt->shown || prompt->ticket != ticket) {
                continue;
            }
            auto receipt = std::move(prompt->pending.receipt);
            const auto token = prompt->uiToken;
            const auto dialog = prompt->inDialog;
            const auto session = prompt->pending.session;
            const auto kind = prompt->pending.kind;
            prompt.reset();
            answer.reset();
            ++waitTicket;
            lock.unlock();
            spdlog::info("{}_rejected token={} reason=lifetime", rideStem(kind), token);
            if (dialog) {
                closeDialog(token);
            }
            notify(withdrawnNotice(kind), session);
            finish(receipt, ActionReceipts::Outcome::CANCELLED, "lifetime");
            lock.lock();
        }
    }

    std::optional<HireCarriage::Pending> HireCarriage::takeWaitingLocked() {
        // Caller holds mutex. The ticket moves so a waiter already asleep cannot ask this one later.
        if (!waiting) {
            return std::nullopt;
        }
        auto pending = std::move(*waiting);
        waiting.reset();
        ++waitTicket;
        return pending;
    }

    HireCarriage::Dropped HireCarriage::dropLocked(const std::optional<std::string>& argChain, std::uint64_t argConnection,
        bool argRequireConnection, bool argDropMatch, const char* argReason) {
        // Caller holds mutex. A proposal the predicate selects is removed. Its receipt is returned once.
        Dropped dropped;
        dropped.reason = argReason && argReason[0] != '\0' ? argReason : "cancelled";
        const auto selected = [&](const std::string& chain, std::uint64_t connection) {
            if (!argChain) {
                return true;
            }
            const bool same = chain == *argChain && (!argRequireConnection || connection == argConnection);
            return argDropMatch ? same : !same;
        };
        if (capturedOffer && selected(capturedOffer->chainId, capturedOffer->connection)) {
            capturedOffer.reset();
        }
        if (waiting && selected(waiting->chainId, waiting->connection)) {
            dropped.receipt = std::move(waiting->receipt);
            waiting.reset();
            ++waitTicket;
        }
        if (prompt && selected(prompt->pending.chainId, prompt->pending.connection)) {
            if (!dropped.receipt && !prompt->settled) {
                dropped.receipt = std::move(prompt->pending.receipt);
            }
            if (prompt->shown && prompt->inDialog) {
                dropped.closeToken = prompt->uiToken;
            }
            dropped.shown = prompt->shown;
            if (prompt->shown) {
                dropped.notice = withdrawnNotice(prompt->pending.kind);
            }
            prompt.reset();
            answer.reset();
            ++waitTicket;
        }
        if (openTrip && selected(openTrip->chainId, openTrip->connection)) {
            dropped.voidFare = true;
            openTrip.reset();
        }
        if (dispatchingFare && selected(dispatchChain, dispatchConnection)) {
            dropped.voidFare = true;
            cancelAfterDispatch = true;
        }
        return dropped;
    }

    void HireCarriage::schedule(Pending argPending) {
        // The API worker and the waiter must not open a view. The task rechecks the captured line.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("{}_rejected message_id={} reason=helper_unavailable", rideStem(argPending.kind), argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { present(pending); });
    }

    void HireCarriage::present(Pending argPending) {
        // Game thread. One question for the ride already chosen. A failed open does not dispatch or ask again.
        const char* stem = rideStem(argPending.kind);
        const bool ferry = argPending.kind == RideKind::FERRY;
        if (!LoadEpoch::matches(argPending.session)) {
            spdlog::info("{}_unknown message_id={} reason=load", stem, argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().discard(*argPending.receipt);
            }
            return;
        }
        if (!ActorCondition::onMainThread()) {
            spdlog::info("{}_rejected message_id={} reason=actors_unavailable", stem, argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            return;
        }
        const auto generation = ferry ? ServerHandshake::get().hireFerryGeneration() : ServerHandshake::get().hireCarriageGeneration();
        bool current = false;
        {
            std::lock_guard lock(mutex);
            current = !prompt && !waiting && capturedOffer && capturedOffer->acceptedMessageId &&
                *capturedOffer->acceptedMessageId == argPending.messageId && capturedOffer->chainId == argPending.chainId &&
                capturedOffer->actorId == argPending.actorId && capturedOffer->characterId == argPending.characterId &&
                capturedOffer->connection == argPending.connection && capturedOffer->session == argPending.session &&
                capturedOffer->stopGeneration == argPending.stopGeneration && activeChain == argPending.chainId && generation &&
                activeConnection && *activeConnection == *generation && *generation == argPending.connection;
        }
        if (!current) {
            spdlog::info("{}_rejected message_id={} reason=superseded", stem, argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        if (SpeakerManager::get().currentStopGeneration() != argPending.stopGeneration) {
            spdlog::info("{}_rejected message_id={} reason=speech_stopped", stem, argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::CANCELLED, "cancelled");
            return;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        const bool routeIdle = ferry ? CarriageDestinations::ferryIdle() : CarriageDestinations::idle();
        if (!player || player->GetFormID() != argPending.playerFormId || player->GetHandle().native_handle() != argPending.playerHandle ||
            !sameDriver(argPending.actorId, argPending.actorHandle, argPending.actorBaseId, argPending.driver, argPending.characterId, argPending.session) ||
            !routeIdle || ServerHandshake::get().connectionGeneration() != argPending.connection) {
            spdlog::info("{}_rejected message_id={} reason=actors_unavailable", stem, argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            return;
        }
        auto* driver = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        auto* gold = TradeTransfer::goldForm();
        if (!driver || !gold || TradeTransfer::checkGold(TradeTransfer::captureOne(player, gold),
                TradeTransfer::captureOne(driver, gold), argPending.costGold) != TradeTransfer::Refusal::NONE) {
            notify(rideText(argPending.kind, "The carriage fare could not be paid.", "The ferry fare could not be paid."), argPending.session);
            finish(argPending.receipt, ActionReceipts::Outcome::REFUSED, "engine_refused");
            return;
        }
        const auto speaker = argPending.npcName.empty() ? (ferry ? std::string("the ferryman") : std::string("the driver")) : argPending.npcName;
        const auto body = ferry ? (argPending.npcName.empty()
                ? std::format("Pay {} gold for the ferryman to take you to {}?", argPending.costGold, argPending.destination)
                : std::format("Pay {} gold for ferryman {} to take you to {}?", argPending.costGold, argPending.npcName, argPending.destination))
                                 : std::format("Pay {} gold for {} to take you to {}?", argPending.costGold, speaker, argPending.destination);
        if (body.empty() || body.size() > ConfirmationView::MAX_MESSAGE_BYTES) {
            spdlog::info("{}_rejected message_id={} reason=helper_unavailable", stem, argPending.messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            return;
        }
        const auto epoch = argPending.session.localEpoch;
        const auto messageId = argPending.messageId;
        std::uint64_t token = 0;
        {
            std::lock_guard lock(mutex);
            const bool still = !prompt && !waiting && capturedOffer && capturedOffer->acceptedMessageId &&
                *capturedOffer->acceptedMessageId == argPending.messageId && activeChain == argPending.chainId && activeConnection &&
                *activeConnection == argPending.connection;
            if (still) {
                token = ++nextUiToken;
                Prompt opened;
                opened.pending = std::move(argPending);
                opened.uiToken = token;
                opened.ticket = ++waitTicket;
                opened.confirmBy = Clock::now() + CONFIRM_LIFETIME;
                prompt = std::move(opened);
            }
        }
        if (token == 0) {
            spdlog::info("{}_rejected message_id={} reason=superseded", stem, messageId);
            finish(argPending.receipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        const bool inDialog = !REL::Module::IsVR() && ConfirmationView::openPayment(token, epoch, body, &HireCarriage::onAnswer);
        bool boxed = false;
        if (!inDialog && !ConfirmationView::isVisible()) {
            boxed = showBox(body, token, epoch);
        }
        bool keep = false;
        std::optional<ActionReceipt> failed;
        const char* failure = nullptr;
        {
            std::lock_guard lock(mutex);
            if (prompt && prompt->uiToken == token && !prompt->settled) {
                if (inDialog || boxed) {
                    prompt->shown = true;
                    prompt->inDialog = inDialog;
                    keep = true;
                } else {
                    failed = std::move(prompt->pending.receipt);
                    prompt.reset();
                    ++waitTicket;
                    failure = ConfirmationView::isVisible() ? "menu_busy" : "helper_unavailable";
                }
            }
        }
        wake.notify_all();
        if (!keep) {
            if (inDialog) {
                closeDialog(token);
            }
            if (failure) {
                spdlog::info("{}_rejected token={} reason={}", stem, token, failure);
                const bool busy = std::string_view(failure) == "menu_busy";
                finish(failed, busy ? ActionReceipts::Outcome::REFUSED : ActionReceipts::Outcome::FAILED, failure);
            }
            return;
        }
        if (!ensureWaiter()) {
            std::optional<ActionReceipt> waiterFailed;
            {
                std::lock_guard lock(mutex);
                if (prompt && prompt->uiToken == token) {
                    waiterFailed = std::move(prompt->pending.receipt);
                    prompt.reset();
                    ++waitTicket;
                }
            }
            if (inDialog) {
                closeDialog(token);
            }
            finish(waiterFailed, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            return;
        }
        spdlog::info("{}_dialog token={} dialog={} message_id={}", stem, token, inDialog, messageId);
    }

    void HireCarriage::applyAnswer() {
        // Game thread. Decline ends the question. Yes waits until dispatch is not blocked by a menu.
        if (!ActorCondition::onMainThread()) {
            return;
        }
        std::optional<Answer> peeked;
        std::uint64_t stopGeneration = 0;
        {
            std::lock_guard lock(mutex);
            if (!answer || !prompt) {
                if (answer && !prompt) {
                    answer.reset();
                }
                return;
            }
            peeked = answer;
            stopGeneration = prompt->pending.stopGeneration;
        }
        // A yes waits, inside the question's own lifetime, while a line is still being spoken or a
        // menu still blocks departure. An explicit speech stop is not deferred; accept() cancels it.
        if (peeked->accepted && SpeakerManager::get().currentStopGeneration() == stopGeneration &&
            (SpeakerManager::get().activeSpeaker() != 0 || dispatchMenuOpen())) {
            return;
        }
        std::optional<Prompt> ready;
        bool declined = false;
        {
            std::lock_guard lock(mutex);
            if (!answer || answer->token != peeked->token || answer->epoch != peeked->epoch || answer->accepted != peeked->accepted) {
                return;
            }
            const auto taken = *answer;
            answer.reset();
            if (!prompt || prompt->settled || prompt->uiToken != taken.token || prompt->pending.session.localEpoch != taken.epoch) {
                const char* ignored = prompt ? rideStem(prompt->pending.kind) : "hire_carriage";
                spdlog::info("{}_answer_ignored token={} reason=stale", ignored, taken.token);
                return;
            }
            declined = !taken.accepted;
            ready = std::move(*prompt);
            prompt.reset();
            ++waitTicket;
        }
        wake.notify_all();
        if (!ready) {
            return;
        }
        if (declined) {
            spdlog::info("{}_declined token={}", rideStem(ready->pending.kind), ready->uiToken);
            if (ready->inDialog) {
                closeDialog(ready->uiToken);
            }
            finish(ready->pending.receipt, ActionReceipts::Outcome::CANCELLED, "dismissed");
            return;
        }
        accept(std::move(*ready));
    }

    void HireCarriage::accept(Prompt argPrompt) {
        // Game thread. The captured driver, marker and fee are handed to CarriageTravel once.
        // Another line that arrives during dispatch is cancelled again after dispatch returns.
        auto gate = std::make_shared<std::atomic_bool>(false);
        auto receipt = std::make_shared<std::optional<ActionReceipt>>(std::move(argPrompt.pending.receipt));
        const auto report = [gate, receipt](ActionReceipts::Outcome argOutcome, const char* argReason) {
            if (gate->exchange(true)) {
                return;
            }
            finish(*receipt, argOutcome, argReason);
        };
        const auto& pending = argPrompt.pending;
        const char* stem = rideStem(pending.kind);
        const auto kind = pending.kind;
        if (!LoadEpoch::matches(pending.session)) {
            spdlog::info("{}_unknown message_id={} reason=load", stem, pending.messageId);
            if (*receipt) {
                ActionReceipts::get().discard(**receipt);
                gate->store(true);
            }
            return;
        }
        {
            std::lock_guard lock(mutex);
            dispatchingFare = true;
            cancelAfterDispatch = false;
            dispatchChain = pending.chainId;
            dispatchConnection = pending.connection;
        }
        const auto generation = kind == RideKind::FERRY ? ServerHandshake::get().hireFerryGeneration() : ServerHandshake::get().hireCarriageGeneration();
        const bool speechStopped = SpeakerManager::get().currentStopGeneration() != pending.stopGeneration;
        const auto liveMarker = kind == RideKind::FERRY ? CarriageDestinations::resolveFerry(pending.destination)
                                                         : CarriageDestinations::resolve(pending.destination);
        const bool sameMarker = liveMarker && liveMarker->markerId == pending.markerId && liveMarker->worldspaceId == pending.worldspaceId &&
            liveMarker->markerId != 0;
        const bool routeIdle = kind == RideKind::FERRY ? CarriageDestinations::ferryIdle() : CarriageDestinations::idle();
        const bool identity = generation && *generation == pending.connection && ServerHandshake::get().connectionGeneration() == pending.connection &&
            sameDriver(pending.actorId, pending.actorHandle, pending.actorBaseId, pending.driver, pending.characterId, pending.session) &&
            routeIdle && sameMarker;
        auto* player = RE::PlayerCharacter::GetSingleton();
        const bool samePlayer = player && player->GetFormID() == pending.playerFormId && player->GetHandle().native_handle() == pending.playerHandle;
        bool aborted = false;
        {
            std::lock_guard lock(mutex);
            aborted = cancelAfterDispatch || !dispatchingFare || dispatchChain != pending.chainId;
        }
        const auto clearDispatch = [this, &pending]() {
            std::lock_guard lock(mutex);
            if (dispatchChain == pending.chainId) {
                dispatchingFare = false;
                cancelAfterDispatch = false;
                dispatchChain.clear();
                dispatchConnection = 0;
            }
        };
        if (aborted || speechStopped || !identity || !samePlayer) {
            clearDispatch();
            const bool cancelled = aborted || speechStopped;
            const char* reason = cancelled ? "cancelled" : "actors_unavailable";
            spdlog::info("{}_rejected message_id={} reason={}", stem, pending.messageId, reason);
            notify(withdrawnNotice(kind), pending.session);
            report(cancelled ? ActionReceipts::Outcome::CANCELLED : ActionReceipts::Outcome::REFUSED, reason);
            return;
        }
        ConfirmedFare fare;
        fare.session = pending.session;
        fare.connection = pending.connection;
        fare.driver = pending.driver;
        fare.driverId = pending.actorId;
        fare.driverNative = pending.actorHandle;
        fare.destination = pending.destination;
        fare.costGold = pending.costGold;
        fare.kind = kind;
        fare.marker = {pending.marker, pending.markerId, pending.worldspaceId, pending.markerPosition};
        const bool started = CarriageTravel::get().dispatch(fare,
            [this, report, chain = pending.chainId, session = pending.session, kind](CarriageTravel::Result argResult) {
                {
                    std::lock_guard lock(mutex);
                    if (openTrip && openTrip->chainId == chain) {
                        openTrip.reset();
                    }
                }
                switch (argResult) {
                    case CarriageTravel::Result::APPLIED:
                        report(ActionReceipts::Outcome::APPLIED, "arrived");
                        return;
                    case CarriageTravel::Result::UNPAID:
                        notify(rideText(kind, "You arrived, but the carriage fare was not paid.", "You arrived, but the ferry fare was not paid."), session);
                        report(ActionReceipts::Outcome::REFUSED, "engine_refused");
                        return;
                    case CarriageTravel::Result::REFUSED:
                        notify(rideText(kind, "The carriage could not depart. Nothing was paid.", "The ferry could not depart. Nothing was paid."), session);
                        report(ActionReceipts::Outcome::REFUSED, "engine_refused");
                        return;
                    case CarriageTravel::Result::CANCELLED:
                        notify(withdrawnNotice(kind), session);
                        report(ActionReceipts::Outcome::CANCELLED, "cancelled");
                        return;
                    case CarriageTravel::Result::UNKNOWN:
                        notify(rideText(kind, "The carriage trip or fare could not be verified.", "The ferry trip or fare could not be verified."), session);
                        report(ActionReceipts::Outcome::UNKNOWN, "not_observed");
                        return;
                }
            });
        bool followUpCancel = false;
        {
            std::lock_guard lock(mutex);
            const bool stillThis = dispatchingFare && dispatchChain == pending.chainId;
            if (stillThis && started && !cancelAfterDispatch && !gate->load()) {
                openTrip = OpenTrip{pending.chainId, pending.connection};
            } else if (stillThis) {
                followUpCancel = started || cancelAfterDispatch;
            }
            if (stillThis) {
                dispatchingFare = false;
                cancelAfterDispatch = false;
                dispatchChain.clear();
                dispatchConnection = 0;
            }
        }
        if (!started) {
            spdlog::info("{}_rejected message_id={} reason=dispatch_refused", stem, pending.messageId);
            notify(rideText(kind, "The carriage could not depart. Nothing was paid.", "The ferry could not depart. Nothing was paid."), pending.session);
            report(ActionReceipts::Outcome::REFUSED, "engine_refused");
        } else {
            spdlog::info("{}_dispatched message_id={} destination=\"{}\" cost={}", stem, pending.messageId, pending.destination, pending.costGold);
        }
        if (followUpCancel) {
            CarriageTravel::get().cancel("cancelled");
        }
    }

    void HireCarriage::closeDialog(std::uint64_t argToken) {
        // close() is a game-thread view call. A worker only queues it.
        if (argToken == 0) {
            return;
        }
        if (ActorCondition::onMainThread()) {
            ConfirmationView::close(argToken, ConfirmationView::Kind::PAYMENT);
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("hire_carriage_dialog_left token={} reason=helper_unavailable", argToken);
            return;
        }
        GameTask::add(tasks, [argToken]() { ConfirmationView::close(argToken, ConfirmationView::Kind::PAYMENT); });
    }

    bool HireCarriage::showBox(const std::string& argBody, std::uint64_t argToken, std::uint64_t argEpoch) {
        // Same factory check as confirmed trading. A box that already has buttons is not the qualified one.
        if (!ConfirmationView::supportsNativeBox()) {
            spdlog::info("hire_carriage_box_refused token={} reason=runtime_version", argToken);
            return false;
        }
        auto* factory = RE::MessageDataFactoryManager::GetSingleton();
        const auto* strings = RE::InterfaceStrings::GetSingleton();
        const auto* creator = factory && strings ? factory->GetCreator<RE::MessageBoxData>(strings->messageBoxData) : nullptr;
        auto* box = creator ? creator->Create() : nullptr;
        if (!box) {
            spdlog::error("hire_carriage_box_refused token={} reason=factory_unavailable", argToken);
            return false;
        }
        if (!box->buttonText.empty()) {
            creator->Destroy(box);
            spdlog::error("hire_carriage_box_refused token={} reason=default_buttons", argToken);
            return false;
        }
        box->bodyText = RE::BSString(argBody.c_str());
        box->buttonText.push_back(RE::BSString(BUTTON_YES));
        box->buttonText.push_back(RE::BSString(BUTTON_CANCEL));
        box->callback = RE::BSTSmartPointer<RE::IMessageBoxCallback>(new CarriageBoxCallback(argToken, argEpoch));
        RE::MessageBoxMenu::QueueMessage(box);
        return true;
    }
}
