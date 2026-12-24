// Settles one confirmed carriage or ferry fare. See CarriageTravel.h. The helper is
// CHIM_Helpers.HireCarriageTravel for both. It calls beginHireCarriageTravel and, only when that
// returns true, Game.FastTravel once on its own. Gold uses TradeTransfer's existing Gold001 read
// and its one takeGold. A fare below 1 is not taken. The driver is resolved by form id and native
// handle, not by AgentRegistry and not by whether the actor's 3D is loaded.

#include "features/trading/CarriageTravel.h"
#include "skyrim/PluginForms.h"
#include "skyrim/GameTask.h"

#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/trading/CarriageDestinations.h"
#include "features/trading/TradeTransfer.h"
#include "skyrim/ActorCondition.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <array>
#include <cmath>
#include <optional>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        constexpr auto HELPER_SCRIPT = "CHIM_Helpers";
        constexpr auto HELPER_FUNCTION = "HireCarriageTravel";
        constexpr std::size_t MAX_DESTINATION_BYTES = 64;

        // Menus that own the player or that can start another move.
        constexpr std::array<std::string_view, 24> BLOCKING_MENUS = {RE::LoadingMenu::MENU_NAME, RE::DialogueMenu::MENU_NAME, RE::Console::MENU_NAME, RE::MainMenu::MENU_NAME,
            RE::MessageBoxMenu::MENU_NAME, RE::InventoryMenu::MENU_NAME, RE::ContainerMenu::MENU_NAME, RE::BarterMenu::MENU_NAME,
            RE::GiftMenu::MENU_NAME, RE::MagicMenu::MENU_NAME, RE::FavoritesMenu::MENU_NAME, RE::CraftingMenu::MENU_NAME, RE::JournalMenu::MENU_NAME,
            RE::MapMenu::MENU_NAME, RE::TweenMenu::MENU_NAME, RE::StatsMenu::MENU_NAME, RE::LevelUpMenu::MENU_NAME, RE::SleepWaitMenu::MENU_NAME,
            RE::LockpickingMenu::MENU_NAME, RE::BookMenu::MENU_NAME, RE::TrainingMenu::MENU_NAME, RE::TutorialMenu::MENU_NAME, RE::RaceSexMenu::MENU_NAME,
            RE::CreditsMenu::MENU_NAME};

        // Short settlement name for the log.
        const char* resultName(CarriageTravel::Result argResult) {
            switch (argResult) {
                case CarriageTravel::Result::APPLIED:
                    return "applied";
                case CarriageTravel::Result::UNPAID:
                    return "unpaid";
                case CarriageTravel::Result::REFUSED:
                    return "refused";
                case CarriageTravel::Result::CANCELLED:
                    return "cancelled";
                case CarriageTravel::Result::UNKNOWN:
                    return "unknown";
            }
            return "unknown";
        }

        // True when every component can be used as a world position.
        bool finitePoint(const RE::NiPoint3& argPoint) {
            return std::isfinite(argPoint.x) && std::isfinite(argPoint.y) && std::isfinite(argPoint.z);
        }

        // Distance in units, or nothing when either point or the distance is not finite.
        std::optional<float> distanceBetween(const RE::NiPoint3& argFrom, const RE::NiPoint3& argTo) {
            if (!finitePoint(argFrom) || !finitePoint(argTo)) {
                return std::nullopt;
            }
            const float dx = argFrom.x - argTo.x;
            const float dy = argFrom.y - argTo.y;
            const float dz = argFrom.z - argTo.z;
            const float distance = std::sqrt((dx * dx) + (dy * dy) + (dz * dz));
            if (!std::isfinite(distance)) {
                return std::nullopt;
            }
            return distance;
        }

        // Game hours, or nothing when the calendar cannot be read.
        std::optional<float> calendarHours() {
            const auto* calendar = RE::Calendar::GetSingleton();
            if (!calendar) {
                return std::nullopt;
            }
            const float hours = calendar->GetHoursPassed();
            if (!std::isfinite(hours) || hours < 0.0f) {
                return std::nullopt;
            }
            return hours;
        }

        // The loading menu is up, or the UI itself cannot be read.
        bool loadingOpen() {
            auto* ui = RE::UI::GetSingleton();
            return !ui || ui->IsMenuOpen(RE::LoadingMenu::MENU_NAME);
        }

        // True when a menu in BLOCKING_MENUS is open, or an item menu owns the screen.
        bool menuBlocksTravel() {
            auto* ui = RE::UI::GetSingleton();
            if (!ui || ui->IsItemMenuOpen()) {
                return true;
            }
            for (const auto menu : BLOCKING_MENUS) {
                if (ui->IsMenuOpen(menu)) {
                    return true;
                }
            }
            return false;
        }

        // Tamriel, Skyrim.esm local 0000003C. The only world a cross-world ferry may leave.
        constexpr auto TAMRIEL_FILE = "Skyrim.esm";
        constexpr RE::FormID TAMRIEL_WORLD = 0x0000003C;
        // Giant's Tooth marker and world, local ids in the Creation Club file. Optional: a missing file
        // makes the owning-form lookup return nothing, and then no world change is approved.
        constexpr auto GIANTS_TOOTH_FILE = "cckrtsse001_altar.esl";
        constexpr RE::FormID GIANTS_TOOTH_MARKER = 0x00000E7C;
        constexpr RE::FormID GIANTS_TOOTH_WORLD = 0x00000A5F;
        constexpr auto GIANTS_TOOTH_NAME = "Giant's Tooth";

        // The live generation for this ride, or nothing when that capability is off.
        std::optional<std::uint64_t> rideGeneration(RideKind argKind) {
            return argKind == RideKind::FERRY ? ServerHandshake::get().hireFerryGeneration() : ServerHandshake::get().hireCarriageGeneration();
        }

        // An old or unsupported connection cannot authorize departure or payment.
        bool sameConnection(RideKind argKind, std::uint64_t argGeneration) {
            const auto live = rideGeneration(argKind);
            return argGeneration != 0 && live && *live == argGeneration;
        }

        // The marker reader for this ride. Carriage names stay on resolve.
        std::optional<CarriageDestinations::Destination> resolveRide(RideKind argKind, std::string_view argName) {
            return argKind == RideKind::FERRY ? CarriageDestinations::resolveFerry(argName) : CarriageDestinations::resolve(argName);
        }

        // The quest gate for this ride. A ferry does not consult the carriage driver.
        bool rideIdle(RideKind argKind) {
            return argKind == RideKind::FERRY ? CarriageDestinations::ferryIdle() : CarriageDestinations::idle();
        }

        // Runtime id of argLocalId in argFile, or 0 when that owning file is not loaded.
        RE::FormID owningRuntimeId(RE::FormID argLocalId, const char* argFile) {
            auto* data = RE::TESDataHandler::GetSingleton();
            return data && argFile ? PluginForms::formId(*data, argLocalId, argFile) : 0;
        }

        // The actor argFare names. LookupByID plus the native handle is enough; 3D loaded is not required.
        // A handle that still resolves must be that same actor. AgentRegistry is not consulted.
        RE::Actor* driverOf(const RE::ObjectRefHandle& argHandle, RE::FormID argFormId, std::uint32_t argNative) {
            if (argFormId == 0 || argNative == 0) {
                return nullptr;
            }
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(argFormId);
            if (!actor || actor->IsDeleted() || actor->IsDisabled() || actor->IsDead() || actor->IsPlayerRef() || actor->GetFormID() != argFormId ||
                actor->GetHandle().native_handle() != argNative) {
                return nullptr;
            }
            const auto held = argHandle.get();
            if (held && held.get() != actor) {
                return nullptr;
            }
            return actor;
        }

        // Where the player is standing, when that place can anchor a same-world carriage trip.
        struct PlayerPlace {
            RE::FormID worldId = 0;
            RE::NiPoint3 position{};
            bool usable = false;
        };

        // Departure also needs the same combat and carry-weight checks as a stock carriage.
        PlayerPlace playerPlace(bool argDeparture = false) {
            PlayerPlace place;
            auto* player = RE::PlayerCharacter::GetSingleton();
            const auto* state = player ? player->AsActorState() : nullptr;
            auto* world = player ? player->GetWorldspace() : nullptr;
            const auto* cell = player ? player->GetParentCell() : nullptr;
            if (!player || player->IsDeleted() || !cell || !cell->IsAttached() || !state ||
                state->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || !world || world->IsDeleted()) {
                return place;
            }
            if (argDeparture) {
                auto* values = player->AsActorValueOwner();
                if (!values || state->GetAttackState() != RE::ATTACK_STATE_ENUM::kNone || player->IsInCombat() ||
                    values->GetActorValue(RE::ActorValue::kInventoryWeight) > values->GetActorValue(RE::ActorValue::kCarryWeight)) {
                    return place;
                }
            }
            place.position = player->GetPosition();
            place.worldId = world->GetFormID();
            place.usable = place.worldId != 0 && finitePoint(place.position) && RE::TESForm::LookupByID<RE::TESWorldSpace>(place.worldId) == world;
            return place;
        }

        // True when argWorldId is the Tamriel worldspace owned by Skyrim.esm.
        bool tamrielWorld(RE::FormID argWorldId) {
            auto* world = argWorldId != 0 ? RE::TESForm::LookupByID<RE::TESWorldSpace>(argWorldId) : nullptr;
            const auto* editor = world ? world->GetFormEditorID() : nullptr;
            return world && !world->IsDeleted() && world->GetFormID() == argWorldId && owningRuntimeId(TAMRIEL_WORLD, TAMRIEL_FILE) == argWorldId &&
                editor && std::string_view(editor) == "Tamriel";
        }

        // True when argDestination is the Creation Club Giant's Tooth marker in that file's world.
        bool giantsToothTarget(const CarriageDestinations::Destination& argDestination, RE::TESObjectREFR* argMarker) {
            const auto markerId = owningRuntimeId(GIANTS_TOOTH_MARKER, GIANTS_TOOTH_FILE);
            const auto worldId = owningRuntimeId(GIANTS_TOOTH_WORLD, GIANTS_TOOTH_FILE);
            auto* marker = markerId != 0 ? RE::TESForm::LookupByID<RE::TESObjectREFR>(markerId) : nullptr;
            auto* world = worldId != 0 ? RE::TESForm::LookupByID<RE::TESWorldSpace>(worldId) : nullptr;
            return argMarker && marker && world && !marker->IsDeleted() && !marker->IsDisabled() && !world->IsDeleted() && argMarker == marker &&
                argDestination.markerId == markerId && argDestination.worldspaceId == worldId && marker->GetFormID() == markerId &&
                world->GetFormID() == worldId && marker->GetWorldspace() == world;
        }

        // The only departure that may leave its world: the Giant's Tooth ferry, from Tamriel.
        // The two positions are not compared.
        bool approvedCrossWorld(RideKind argKind, std::string_view argName, const PlayerPlace& argPlace,
            const CarriageDestinations::Destination& argDestination, RE::TESObjectREFR* argMarker) {
            return argKind == RideKind::FERRY && argName == GIANTS_TOOTH_NAME && argPlace.usable && argPlace.worldId != argDestination.worldspaceId &&
                tamrielWorld(argPlace.worldId) && giantsToothTarget(argDestination, argMarker);
        }

        // Queues CHIM_Helpers.HireCarriageTravel. Papyrus travels; this only passes the frozen references.
        bool queueHelper(RE::Actor* argDriver, RE::TESObjectREFR* argMarker, const std::string& argToken) {
            auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
            if (!vm || !argDriver || !argMarker || argToken.empty()) {
                return false;
            }
            auto* driver = argDriver;
            auto* marker = argMarker;
            RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
            auto* args = RE::MakeFunctionArguments(std::move(driver), std::move(marker), RE::BSFixedString(argToken));
            if (!vm->DispatchStaticCall(HELPER_SCRIPT, HELPER_FUNCTION, args, noResult)) {
                spdlog::warn("hire_carriage_helper_failed function={}", HELPER_FUNCTION);
                return false;
            }
            return true;
        }
    }

    using Clock = std::chrono::steady_clock;

    struct CarriageTravel::Trip {
        LoadSession session;
        RideKind kind = RideKind::CARRIAGE;
        std::uint64_t connection = 0;
        // Set only for the approved Giant's Tooth departure. Same-world proof does not read it.
        bool crossWorld = false;
        bool loadingObserved = false;
        std::string token;
        std::string destination;
        RE::ObjectRefHandle driver;
        RE::FormID driverId = 0;
        std::uint32_t driverNative = 0;
        RE::ObjectRefHandle marker;
        RE::FormID markerId = 0;
        std::uint32_t markerNative = 0;
        RE::FormID worldspaceId = 0;
        RE::NiPoint3 markerPosition{};
        std::int32_t cost = 0;
        TradeStack playerGold;
        TradeStack driverGold;
        bool beginDecided = false;
        bool begun = false;
        bool issued = false;
        bool cancelled = false;
        std::optional<float> travelHours;
        bool closing = false;
        RE::FormID originWorldId = 0;
        RE::NiPoint3 originPosition{};
        float originGap = 0.0f;
        float originHours = -1.0f;
        Clock::time_point deadline{};
        Clock::time_point loadingLimit{};
        Completion completion;
    };

    CarriageTravel::CarriageTravel() {
        // The process holds one transaction. It starts empty and is never saved.
    }

    CarriageTravel::~CarriageTravel() {
        // The trip is process memory only. Nothing is written to the save on the way out.
    }

    CarriageTravel& CarriageTravel::get() {
        // One instance for the process. The open fare is not written into the save.
        static CarriageTravel instance;
        return instance;
    }

    void CarriageTravel::deliver(Completion argCompletion, Result argResult) {
        // The controller hears the result on the game thread, after the trip has already been dropped.
        if (!argCompletion) {
            return;
        }
        if (ActorCondition::onMainThread()) {
            argCompletion(argResult);
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::error("hire_carriage_completion_dropped result={} reason=no_task_interface", resultName(argResult));
            return;
        }
        GameTask::add(tasks, [argCompletion = std::move(argCompletion), argResult]() { argCompletion(argResult); });
    }

    void CarriageTravel::finish(const std::string& argToken, Result argResult) {
        // One delivery. A late end, a timeout and a cancel may all reach here; only the claim runs it.
        Completion done;
        {
            std::lock_guard lock(mutex);
            if (!trip || trip->token != argToken) {
                return;
            }
            done = std::move(trip->completion);
            trip.reset();
            open.store(false);
        }
        spdlog::info("hire_carriage_result token={} result={}", argToken, resultName(argResult));
        deliver(std::move(done), argResult);
    }

    bool CarriageTravel::claim(const std::string& argToken) {
        // The claim is the single settlement. Payment and the callback belong to the caller that wins it.
        std::lock_guard lock(mutex);
        if (!trip || trip->token != argToken || trip->closing) {
            return false;
        }
        trip->closing = true;
        return true;
    }

    void CarriageTravel::expire(const std::string& argToken) {
        // A window that ended without a proven arrival does not take gold.
        bool due = false;
        {
            std::lock_guard lock(mutex);
            if (!trip || trip->token != argToken || trip->closing || Clock::now() < trip->deadline) {
                return;
            }
            trip->closing = true;
            due = true;
        }
        if (due) {
            spdlog::info("hire_carriage_timeout token={}", argToken);
            finish(argToken, Result::UNKNOWN);
        }
    }

    bool CarriageTravel::dispatch(const ConfirmedFare& argFare, Completion argCompletion) {
        // Game thread. The frozen stacks and handles are taken before the helper is queued. A helper
        // that calls back before this returns can settle the trip, so a nested dispatch is refused.
        if (!ActorCondition::onMainThread() || dispatching.exchange(true)) {
            return false;
        }
        struct Release {
            std::atomic_bool& flag;

            ~Release() { flag.store(false); }
        } release{dispatching};

        if (!RE::ScriptEventSourceHolder::GetSingleton() || !LoadEpoch::matches(argFare.session) || !sameConnection(argFare.kind, argFare.connection) ||
            argFare.destination.empty() || argFare.destination.size() > MAX_DESTINATION_BYTES || menuBlocksTravel() || loadingOpen()) {
            spdlog::info("hire_carriage_refused reason=not_ready");
            return false;
        }
        auto* driver = driverOf(argFare.driver, argFare.driverId, argFare.driverNative);
        if (!driver || driver->IsDisabled()) {
            spdlog::info("hire_carriage_refused reason=driver");
            return false;
        }
        const auto destination = resolveRide(argFare.kind, argFare.destination);
        const auto heldMarker = destination ? destination->marker.get() : RE::NiPointer<RE::TESObjectREFR>{};
        auto* marker = heldMarker.get();
        const auto markerNative = marker ? marker->GetHandle().native_handle() : 0u;
        const auto markerChange = destination ? distanceBetween(argFare.marker.position, destination->position) : std::nullopt;
        if (!destination || !marker || marker->IsDeleted() || (argFare.kind == RideKind::CARRIAGE && marker->IsDisabled()) || markerNative == 0 || destination->markerId != marker->GetFormID() ||
            destination->markerId != argFare.marker.markerId || destination->worldspaceId != argFare.marker.worldspaceId ||
            markerNative != argFare.marker.marker.native_handle() || !markerChange || *markerChange > MOVE_SLACK) {
            spdlog::info("hire_carriage_refused reason=destination");
            return false;
        }
        const auto place = playerPlace(true);
        const bool cross = approvedCrossWorld(argFare.kind, argFare.destination, place, *destination, marker);
        const auto gap = !cross && place.usable && place.worldId == destination->worldspaceId ? distanceBetween(place.position, destination->position) : std::nullopt;
        if (!rideIdle(argFare.kind)) {
            spdlog::info("hire_carriage_refused reason=not_idle");
            return false;
        }
        if (!cross && (!gap || *gap <= ARRIVAL_RADIUS)) {
            const bool otherWorld = argFare.kind == RideKind::FERRY && place.usable && place.worldId != destination->worldspaceId;
            spdlog::info("hire_carriage_refused reason={}", otherWorld ? "world" : "inside_radius");
            return false;
        }
        auto* gold = TradeTransfer::goldForm();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!gold || !player) {
            spdlog::info("hire_carriage_refused reason=gold_form");
            return false;
        }
        const auto playerGold = TradeTransfer::captureOne(player, gold);
        const auto driverGold = TradeTransfer::captureOne(driver, gold);
        if (TradeTransfer::checkGold(playerGold, driverGold, argFare.costGold) != TradeTransfer::Refusal::NONE) {
            spdlog::info("hire_carriage_refused reason=gold cost={} player={} driver={}", argFare.costGold, playerGold.total, driverGold.total);
            return false;
        }
        const auto hours = calendarHours();
        if (!hours) {
            spdlog::info("hire_carriage_refused reason=calendar");
            return false;
        }

        Trip created;
        created.session = argFare.session;
        created.kind = argFare.kind;
        created.crossWorld = cross;
        created.connection = argFare.connection;
        created.token = Uuid::random();
        created.destination = argFare.destination;
        created.driver = driver->GetHandle();
        created.driverId = driver->GetFormID();
        created.driverNative = driver->GetHandle().native_handle();
        created.marker = destination->marker;
        created.markerId = destination->markerId;
        created.markerNative = markerNative;
        created.worldspaceId = destination->worldspaceId;
        created.markerPosition = destination->position;
        created.cost = argFare.costGold;
        created.playerGold = playerGold;
        created.driverGold = driverGold;
        created.originWorldId = place.worldId;
        created.originPosition = place.position;
        created.originGap = cross ? 0.0f : *gap;
        created.originHours = *hours;
        created.deadline = Clock::now() + PROOF_WAIT;
        created.completion = std::move(argCompletion);
        if (!Uuid::isValid(created.token) || created.driverNative == 0) {
            spdlog::info("hire_carriage_refused reason=token");
            return false;
        }

        std::string token;
        RE::Actor* queuedDriver = nullptr;
        RE::TESObjectREFR* queuedMarker = nullptr;
        {
            std::lock_guard lock(mutex);
            if (trip) {
                spdlog::info("hire_carriage_refused reason=busy");
                return false;
            }
            token = created.token;
            queuedDriver = driverOf(created.driver, created.driverId, created.driverNative);
            const auto queuedHeld = created.marker.get();
            queuedMarker = queuedHeld.get();
            if (!queuedDriver || !queuedMarker) {
                spdlog::info("hire_carriage_refused reason=handle");
                return false;
            }
            trip = std::make_unique<Trip>(std::move(created));
            open.store(true);
        }
        spdlog::info("hire_carriage_dispatch token={} driver={:08X} marker={:08X} world={:08X} cost={} hours={:.3f}", token, driver->GetFormID(),
            marker->GetFormID(), destination->worldspaceId, argFare.costGold, *hours);
        if (!queueHelper(queuedDriver, queuedMarker, token)) {
            std::lock_guard lock(mutex);
            if (trip && trip->token == token && !trip->beginDecided && !trip->closing) {
                trip.reset();
                open.store(false);
                return false;
            }
        }
        return true;
    }

    void CarriageTravel::cancel(const char* argReason) {
        // A trip the helper has not been allowed to start is dropped. An authorized trip stays only
        // long enough to see whether the player arrived, and it cannot be paid.
        std::string token;
        bool drop = false;
        {
            std::lock_guard lock(mutex);
            if (!trip) {
                return;
            }
            trip->cancelled = true;
            spdlog::info("hire_carriage_cancel token={} begun={} reason={}", trip->token, trip->begun, argReason ? argReason : "cancelled");
            if (!trip->begun && !trip->closing) {
                trip->closing = true;
                token = trip->token;
                drop = true;
            }
        }
        if (drop) {
            finish(token, Result::CANCELLED);
        }
    }

    bool CarriageTravel::beginHireCarriageTravel(RE::Actor* argDriver, RE::TESObjectREFR* argDestination, const std::string& argToken) {
        // One acceptance of the frozen trip. On the game thread the live reads happen again before the lock.
        // Papyrus registration does not keep this native there (see EquipGear::begin). dispatch() read the driver,
        // marker, origin, calendar and menus on the game thread just before it queued the helper, so off that
        // thread only the state checks and the FormIDs are compared, and the origin it froze is kept.
        if (argToken.empty() || !argDriver || !argDestination) {
            return false;
        }
        if (!ActorCondition::onMainThread()) {
            Result result = Result::REFUSED;
            {
                std::lock_guard lock(mutex);
                if (!trip || trip->token != argToken || trip->beginDecided || trip->closing || trip->begun) {
                    return false;
                }
                trip->beginDecided = true;
                const auto now = Clock::now();
                if (!trip->cancelled && now < trip->deadline && LoadEpoch::matches(trip->session) && sameConnection(trip->kind, trip->connection) &&
                    argDriver->GetFormID() == trip->driverId && argDestination->GetFormID() == trip->markerId) {
                    trip->begun = true;
                    trip->deadline = now + PROOF_WAIT;
                    trip->loadingLimit = now + std::chrono::minutes(10);
                    spdlog::info("hire_carriage_begin_off_game_thread token={} checked_by=dispatch", argToken);
                    return true;
                }
                trip->closing = true;
                if (trip->cancelled) {
                    result = Result::CANCELLED;
                }
            }
            spdlog::info("hire_carriage_begin_refused token={} reason={}", argToken, result == Result::CANCELLED ? "cancelled" : "stale");
            finish(argToken, result);
            return false;
        }
        const auto driverId = argDriver->GetFormID();
        const auto driverNative = argDriver->GetHandle().native_handle();
        const auto markerId = argDestination->GetFormID();
        const auto markerNative = argDestination->GetHandle().native_handle();
        const bool driverLive = !argDriver->IsDeleted() && !argDriver->IsDisabled() && !argDriver->IsDead() && !argDriver->IsPlayerRef() && driverNative != 0 &&
            RE::TESForm::LookupByID<RE::Actor>(driverId) == argDriver;
        const bool markerLive = !argDestination->IsDeleted() && markerNative != 0 &&
            RE::TESForm::LookupByID<RE::TESObjectREFR>(markerId) == argDestination;
        const auto place = playerPlace(true);
        const auto hours = calendarHours();
        const bool screenClear = !menuBlocksTravel() && !loadingOpen();

        std::string destinationName;
        RideKind kind = RideKind::CARRIAGE;
        LoadSession session;
        std::uint64_t connection = 0;
        RE::FormID frozenDriver = 0;
        std::uint32_t frozenDriverNative = 0;
        RE::FormID frozenMarker = 0;
        std::uint32_t frozenMarkerNative = 0;
        RE::FormID frozenWorld = 0;
        RE::NiPoint3 frozenPosition{};
        bool cancelled = false;
        bool openTrip = false;
        {
            std::lock_guard lock(mutex);
            openTrip = trip && trip->token == argToken && !trip->beginDecided && !trip->closing && !trip->begun;
            if (!openTrip) {
                return false;
            }
            destinationName = trip->destination;
            kind = trip->kind;
            session = trip->session;
            connection = trip->connection;
            frozenDriver = trip->driverId;
            frozenDriverNative = trip->driverNative;
            frozenMarker = trip->markerId;
            frozenMarkerNative = trip->markerNative;
            frozenWorld = trip->worldspaceId;
            frozenPosition = trip->markerPosition;
            cancelled = trip->cancelled;
        }

        const bool questIdle = rideIdle(kind);
        const auto resolved = resolveRide(kind, destinationName);
        const auto resolvedHeld = resolved ? resolved->marker.get() : RE::NiPointer<RE::TESObjectREFR>{};
        const bool samePlace = resolved && place.usable && place.worldId == resolved->worldspaceId;
        const auto gap = samePlace ? distanceBetween(place.position, resolved->position) : std::nullopt;
        const auto drift = resolved ? distanceBetween(frozenPosition, resolved->position) : std::nullopt;
        const bool sameMarker = resolved && resolvedHeld.get() == argDestination && resolved->markerId == frozenMarker &&
            resolved->worldspaceId == frozenWorld && drift && *drift <= MOVE_SLACK;
        const bool outside = gap && place.worldId == frozenWorld && *gap > ARRIVAL_RADIUS;
        const bool cross = resolved && sameMarker && approvedCrossWorld(kind, destinationName, place, *resolved, argDestination);
        const bool accept = driverLive && markerLive && screenClear && questIdle && hours && sameMarker && (outside || cross) && !cancelled &&
            LoadEpoch::matches(session) && sameConnection(kind, connection) && driverId == frozenDriver && driverNative == frozenDriverNative &&
            markerId == frozenMarker && markerNative == frozenMarkerNative;

        bool refused = false;
        {
            std::lock_guard lock(mutex);
            if (!trip || trip->token != argToken || trip->beginDecided || trip->closing || trip->begun) {
                return false;
            }
            trip->beginDecided = true;
            if (accept && !trip->cancelled && Clock::now() < trip->deadline && LoadEpoch::matches(trip->session) && sameConnection(trip->kind, trip->connection)) {
                trip->begun = true;
                trip->crossWorld = cross;
                trip->originWorldId = place.worldId;
                trip->originPosition = place.position;
                trip->originGap = cross ? 0.0f : *gap;
                trip->originHours = *hours;
                trip->markerPosition = resolved->position;
                const auto now = Clock::now();
                trip->deadline = now + PROOF_WAIT;
                trip->loadingLimit = now + std::chrono::minutes(10);
                if (cross) {
                    spdlog::info("hire_carriage_armed token={} world={:08X} from={:08X} hours={:.3f}", argToken, frozenWorld, place.worldId, *hours);
                } else {
                    spdlog::info("hire_carriage_armed token={} world={:08X} gap={:.1f} hours={:.3f}", argToken, place.worldId, *gap, *hours);
                }
                return true;
            }
            trip->closing = true;
            refused = true;
        }
        if (refused) {
            spdlog::info("hire_carriage_begin_refused token={} idle={} outside={} menu={}", argToken, questIdle, outside, screenClear);
            finish(argToken, Result::REFUSED);
        }
        return false;
    }

    CarriageTravel::Result CarriageTravel::pay(const Trip& argTrip) {
        // One takeGold. A readable mismatch takes nothing. An unreadable result is not tried again.
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* driver = driverOf(argTrip.driver, argTrip.driverId, argTrip.driverNative);
        auto* gold = TradeTransfer::goldForm();
        if (!player || !driver || !gold || !argTrip.playerGold.readable || !argTrip.driverGold.readable) {
            spdlog::info("hire_carriage_unpaid token={} reason=unresolved", argTrip.token);
            return Result::UNPAID;
        }
        const auto sameParties = [&argTrip, player, driver, gold]() {
            if (loadingOpen() || !LoadEpoch::matches(argTrip.session) || !sameConnection(argTrip.kind, argTrip.connection) ||
                (argTrip.kind == RideKind::FERRY && !CarriageDestinations::ferryIdle())) {
                return false;
            }
            bool cancelled = false;
            {
                std::lock_guard lock(CarriageTravel::get().mutex);
                cancelled = !CarriageTravel::get().trip || CarriageTravel::get().trip->token != argTrip.token || CarriageTravel::get().trip->cancelled;
            }
            return !cancelled && driverOf(argTrip.driver, argTrip.driverId, argTrip.driverNative) == driver &&
                RE::PlayerCharacter::GetSingleton() == player && TradeTransfer::goldForm() == gold;
        };
        spdlog::info("hire_carriage_charge token={} cost={} player={} driver={}", argTrip.token, argTrip.cost, argTrip.playerGold.total, argTrip.driverGold.total);
        const auto moved = TradeTransfer::takeGold(player, driver, gold, argTrip.playerGold, argTrip.driverGold, argTrip.cost, sameParties);
        if (moved == TradeTransfer::Result::COMPLETED) {
            return Result::APPLIED;
        }
        if (moved == TradeTransfer::Result::REFUSED) {
            return Result::UNPAID;
        }
        spdlog::warn("hire_carriage_gold_unknown token={} take={}", argTrip.token, static_cast<int>(moved));
        return Result::UNKNOWN;
    }

    void CarriageTravel::noteHireCarriageTravel(RE::Actor* argDriver, RE::TESObjectREFR* argDestination, const std::string& argToken) {
        // One correlation for this token, driver and marker. A second call does not start another trip.
        // An unqualified call does not mark the trip issued and does not take gold. The helper's return is not payment.
        const bool qualified = ActorCondition::onMainThread();
        if (!qualified || !argDriver || !argDestination) {
            if (!qualified && !argToken.empty()) {
                spdlog::warn("hire_carriage_note_refused token={} reason=not_game_thread", argToken);
            }
            return;
        }
        const auto driverId = argDriver->GetFormID();
        const auto driverNative = argDriver->GetHandle().native_handle();
        const auto markerId = argDestination->GetFormID();
        const auto markerNative = argDestination->GetHandle().native_handle();
        std::lock_guard lock(mutex);
        if (trip && trip->begun && !trip->issued && !trip->closing && trip->token == argToken && LoadEpoch::matches(trip->session) &&
            trip->driverId == driverId && trip->driverNative == driverNative && trip->markerId == markerId && trip->markerNative == markerNative) {
            trip->issued = true;
        }
    }

    void CarriageTravel::onFastTravelEnd(float argHours) {
        // The event may arrive while the destination is still loading. Record its duration only.
        // A same-world trip still requires a positive duration. Zero is kept only for the approved crossing.
        if (!std::isfinite(argHours) || argHours < 0.0f || argHours > MAX_HOUR_ADVANCE) {
            return;
        }
        std::lock_guard lock(mutex);
        if (!trip || !trip->begun || trip->closing || trip->travelHours || !LoadEpoch::matches(trip->session)) {
            return;
        }
        if ((argHours == 0.0f && !trip->crossWorld) || !(Clock::now() < trip->deadline || loadingOpen()) || Clock::now() >= trip->loadingLimit) {
            return;
        }
        trip->travelHours = argHours;
        trip->deadline = std::min(Clock::now() + PROOF_WAIT, trip->loadingLimit);
    }

    void CarriageTravel::settleArrival(const Trip& copy) {
        // A world change is proved on its own path. This path never measures across two worlds.
        if (copy.crossWorld) {
            settleCrossWorld(copy);
            return;
        }
        const auto place = playerPlace();
        const auto nowHours = calendarHours();
        const auto resolved = resolveRide(copy.kind, copy.destination);
        const auto resolvedHeld = resolved ? resolved->marker.get() : RE::NiPointer<RE::TESObjectREFR>{};
        auto* resolvedMarker = resolvedHeld.get();
        const auto markerNative = resolvedMarker ? resolvedMarker->GetHandle().native_handle() : 0u;
        const bool samePlace = resolved && place.usable && place.worldId == resolved->worldspaceId && place.worldId == copy.originWorldId;
        const auto arrival = samePlace ? distanceBetween(place.position, resolved->position) : std::nullopt;
        const auto moved = samePlace ? distanceBetween(copy.originPosition, place.position) : std::nullopt;
        const auto markerChange = resolved ? distanceBetween(copy.markerPosition, resolved->position) : std::nullopt;
        const bool sameWorld = resolved && place.usable && place.worldId == resolved->worldspaceId && resolved->worldspaceId == copy.worldspaceId &&
            copy.originWorldId == copy.worldspaceId && markerNative == copy.markerNative && resolved->markerId == copy.markerId &&
            markerChange && *markerChange <= MOVE_SLACK;
        const float elapsed = nowHours ? *nowHours - copy.originHours : -1.0f;
        const bool hoursFit = nowHours && copy.travelHours && elapsed >= 0.0f && std::fabs(elapsed - *copy.travelHours) <= HOUR_MATCH;
        const bool reached = arrival && *arrival <= ARRIVAL_RADIUS && moved && *moved <= MAX_TRANSITION &&
            *moved + ARRIVAL_RADIUS + MOVE_SLACK >= copy.originGap && copy.originGap > ARRIVAL_RADIUS;
        if (!sameWorld || !hoursFit || !reached || !LoadEpoch::matches(copy.session) || !claim(copy.token)) {
            return;
        }
        bool cancelled = true;
        {
            std::lock_guard lock(mutex);
            if (trip && trip->token == copy.token) {
                cancelled = trip->cancelled;
            }
        }
        spdlog::info("hire_carriage_arrived token={} marker={:08X} travel_hours={:.3f}", copy.token, copy.markerId, *copy.travelHours);
        finish(copy.token, !cancelled && sameConnection(copy.kind, copy.connection) ? pay(copy) : Result::UNPAID);
    }

    void CarriageTravel::onLoadingMenuOpened() {
        // The event can arrive before the next player update during a worldspace change.
        std::lock_guard lock(mutex);
        if (trip && trip->crossWorld && trip->begun && !trip->closing && LoadEpoch::matches(trip->session)) {
            trip->loadingObserved = true;
        }
    }

    void CarriageTravel::settleCrossWorld(const Trip& copy) {
        // Giant's Tooth only, and only after the load. The recorded origin must still be Tamriel.
        // The live marker and world must be the Creation Club records resolveFerry returns now.
        // Hours may be zero when the calendar did not move. Origin coordinates are not read.
        if (copy.kind != RideKind::FERRY || !copy.crossWorld || !copy.loadingObserved || !copy.issued || !copy.travelHours ||
            copy.destination != GIANTS_TOOTH_NAME || loadingOpen()) {
            return;
        }
        const auto place = playerPlace();
        const auto nowHours = calendarHours();
        const auto resolved = CarriageDestinations::resolveFerry(copy.destination);
        const auto resolvedHeld = resolved ? resolved->marker.get() : RE::NiPointer<RE::TESObjectREFR>{};
        auto* resolvedMarker = resolvedHeld.get();
        const auto markerNative = resolvedMarker ? resolvedMarker->GetHandle().native_handle() : 0u;
        if (!resolved || !place.usable || !resolvedMarker || place.worldId != resolved->worldspaceId || resolved->worldspaceId != copy.worldspaceId ||
            copy.originWorldId == copy.worldspaceId || !tamrielWorld(copy.originWorldId) || !giantsToothTarget(*resolved, resolvedMarker)) {
            return;
        }
        const auto arrival = distanceBetween(place.position, resolved->position);
        const auto markerChange = distanceBetween(copy.markerPosition, resolved->position);
        const float elapsed = nowHours ? *nowHours - copy.originHours : -1.0f;
        const bool hoursFit = nowHours && elapsed >= 0.0f && std::fabs(elapsed - *copy.travelHours) <= HOUR_MATCH;
        const bool reached = arrival && *arrival <= ARRIVAL_RADIUS && markerChange && *markerChange <= MOVE_SLACK &&
            resolved->markerId == copy.markerId && markerNative == copy.markerNative;
        if (!hoursFit || !reached || !LoadEpoch::matches(copy.session) || !claim(copy.token)) {
            return;
        }
        bool cancelled = true;
        {
            std::lock_guard lock(mutex);
            if (trip && trip->token == copy.token) {
                cancelled = trip->cancelled;
            }
        }
        spdlog::info("hire_carriage_arrived token={} marker={:08X} travel_hours={:.3f}", copy.token, copy.markerId, *copy.travelHours);
        finish(copy.token, !cancelled && sameConnection(copy.kind, copy.connection) ? pay(copy) : Result::UNPAID);
    }

    void CarriageTravel::onGameEnding() {
        // The next save must not pay or complete this trip. The position is not read here.
        std::string token;
        {
            std::lock_guard lock(mutex);
            if (!trip) {
                return;
            }
            trip->closing = true;
            trip->cancelled = true;
            token = trip->token;
        }
        spdlog::info("hire_carriage_dropped token={} reason=load", token);
        finish(token, Result::UNKNOWN);
    }

    void CarriageTravel::onDisconnected() {
        // The connection the fare was confirmed on is gone. cancel forbids payment and drops a trip
        // the helper has not been authorized to start.
        cancel("disconnect");
    }

    void CarriageTravel::onPlayerUpdate() {
        if (!open.load() || !ActorCondition::onMainThread()) {
            return;
        }
        const bool loading = loadingOpen();
        Trip copy;
        {
            std::lock_guard lock(mutex);
            if (!trip || trip->closing) {
                return;
            }
            const auto now = Clock::now();
            if (loading && trip->begun && now < trip->loadingLimit) {
                trip->deadline = std::min(now + PROOF_WAIT, trip->loadingLimit);
                return;
            }
            if (now < trip->deadline && (!trip->issued || !trip->travelHours)) {
                return;
            }
            copy = *trip;
        }
        if (Clock::now() >= copy.deadline) {
            expire(copy.token);
        } else if (!loading) {
            settleArrival(copy);
        }
    }
}
