// Reads one CarriageSystemScript destination marker, or one Hire Ferry arrival. See
// CarriageDestinations.h. Carriage resolve, available and idle keep their previous checks.

#include "features/trading/CarriageDestinations.h"
#include "skyrim/PluginForms.h"
#include "skyrim/GameTask.h"

#include "core/LoadEpoch.h"
#include "skyrim/ActorCondition.h"

#include <array>
#include <chrono>
#include <mutex>
#include <cmath>
#include <optional>
#include <string_view>

namespace chim {
    namespace {
        // DialogueCarriageSystem, local id in Skyrim.esm.
        constexpr RE::FormID DIALOGUE_CARRIAGE_SYSTEM = 0x00017F01;
        constexpr auto CARRIAGE_SYSTEM_SCRIPT = "CarriageSystemScript";
        constexpr auto SKYRIM_FILE = "Skyrim.esm";
        // The engine's MapMarker static. A placed map marker's fast-travel landing is its linked reference.
        constexpr RE::FormID MAP_MARKER_BASE = 0x10;

        // DLC1DialogueFerrySystem, local id in Dawnguard.esm. The runtime prefix is not used.
        constexpr RE::FormID FERRY_QUEST = 0x00016848;
        constexpr auto FERRY_SYSTEM_SCRIPT = "FerrySystemScript";
        constexpr auto DAWNGUARD_FILE = "Dawnguard.esm";
        constexpr RE::FormID ICEWATER_LOCATION = 0x00012409;
        constexpr RE::FormID ICEWATER_MARKER = 0x00008E41;

        // Bittercup ferry quest and Giant's Tooth marker, local ids in the Creation Club file.
        constexpr auto BITTERCUP_FILE = "cckrtsse001_altar.esl";
        constexpr RE::FormID GIANTS_TOOTH_QUEST = 0x00000A7B;
        constexpr auto GIANTS_TOOTH_SCRIPT = "ccKRTSSE001_FerryScript";
        constexpr auto GIANTS_TOOTH_PROPERTY = "MyMapMarker";
        constexpr RE::FormID GIANTS_TOOTH_MARKER = 0x00000E7C;
        constexpr RE::FormID GIANTS_TOOTH_WORLD = 0x00000A5F;
        constexpr std::array<RE::FormID, 3> BITTERCUP_FERRY_LINES{0x00000A1B, 0x00000A7E, 0x00000AAF};
        constexpr auto STOCK_FERRY_HOLD = std::chrono::seconds(30);
        std::mutex stockFerryMutex;
        std::uint64_t stockFerryEpoch = 0;
        std::chrono::steady_clock::time_point stockFerryUntil{};

        // English wire name and the script property it selects. The property is the name with spaces
        // and apostrophes removed. GraniteHill and Heljarchen are intentionally absent.
        struct KnownDestination {
            std::string_view name;
            const char* property;
        };

        constexpr std::array<KnownDestination, 19> DESTINATIONS = {{
            {"Whiterun", "Whiterun"},
            {"Solitude", "Solitude"},
            {"Markarth", "Markarth"},
            {"Riften", "Riften"},
            {"Windhelm", "Windhelm"},
            {"Morthal", "Morthal"},
            {"Dawnstar", "Dawnstar"},
            {"Falkreath", "Falkreath"},
            {"Winterhold", "Winterhold"},
            {"Darkwater Crossing", "DarkwaterCrossing"},
            {"Dragon Bridge", "DragonBridge"},
            {"Ivarstead", "Ivarstead"},
            {"Karthwasten", "Karthwasten"},
            {"Kynesgrove", "Kynesgrove"},
            {"Old Hroldan", "OldHroldan"},
            {"Riverwood", "Riverwood"},
            {"Rorikstead", "Rorikstead"},
            {"Shor's Stone", "ShorsStone"},
            {"Stonehills", "Stonehills"},
        }};

        // Donor order. A null property is not a FerrySystemScript dock: Icewater Jetty comes from the
        // Dawnguard location, and Giant's Tooth comes from the Creation Club script. Castle Volkihar
        // stays the quest property, not the Icewater marker.
        constexpr std::array<KnownDestination, 6> FERRY_DESTINATIONS = {{
            {"Windhelm", "Windhelm"},
            {"Dawnstar", "Dawnstar"},
            {"Solitude", "Solitude"},
            {"Icewater Jetty", nullptr},
            {"Castle Volkihar", "CastleVolkihar"},
            {"Giant's Tooth", nullptr},
        }};

        // True when argProperty is argName with spaces and apostrophes removed and nothing else changed.
        constexpr bool isNormalizedProperty(std::string_view argName, std::string_view argProperty) {
            std::size_t index = 0;
            for (const char character : argName) {
                if (character == ' ' || character == '\'') {
                    continue;
                }
                if (index >= argProperty.size() || character != argProperty[index]) {
                    return false;
                }
                ++index;
            }
            return index == argProperty.size() && !argProperty.empty();
        }

        // Compile-time proof that every stock property is only the English name with spaces and
        // apostrophes removed. A mismatched row does not compile.
        constexpr bool destinationsMatchProperties() {
            for (const auto& destination : DESTINATIONS) {
                if (!destination.property || !isNormalizedProperty(destination.name, destination.property)) {
                    return false;
                }
            }
            return !DESTINATIONS.empty();
        }

        // The four dock properties follow the same spelling rule. The two extra names stay off that script.
        constexpr bool ferryDestinationsMatchProperties() {
            bool sawIcewater = false;
            bool sawGiantsTooth = false;
            std::size_t docks = 0;
            for (const auto& destination : FERRY_DESTINATIONS) {
                if (destination.property) {
                    if (!isNormalizedProperty(destination.name, destination.property)) {
                        return false;
                    }
                    ++docks;
                    continue;
                }
                if (destination.name == "Icewater Jetty") {
                    sawIcewater = true;
                } else if (destination.name == "Giant's Tooth") {
                    sawGiantsTooth = true;
                } else {
                    return false;
                }
            }
            return docks == 4 && sawIcewater && sawGiantsTooth;
        }

        static_assert(destinationsMatchProperties());
        static_assert(ferryDestinationsMatchProperties());

        // The form argLocalId in argFile, or nullptr when the file, form, or type is missing.
        // LookupForm resolves the file by name. Callers do not supply a load-order prefix.
        template <class T>
        T* owningForm(RE::FormID argLocalId, const char* argFile) {
            auto* data = RE::TESDataHandler::GetSingleton();
            return data && argFile ? PluginForms::lookup<T>(*data, argLocalId, argFile) : nullptr;
        }

        // The runtime id of argLocalId in argFile, or 0 when that file is not loaded.
        RE::FormID owningFormId(RE::FormID argLocalId, const char* argFile) {
            auto* data = RE::TESDataHandler::GetSingleton();
            return data && argFile ? PluginForms::formId(*data, argLocalId, argFile) : 0;
        }

        // The Skyrim.esm form argLocalId as type T, or nullptr when it is missing or of another type.
        template <class T>
        T* skyrimForm(RE::FormID argLocalId) {
            return owningForm<T>(argLocalId, SKYRIM_FILE);
        }

        // The script property for an exact English name, or nothing. "ShorsStone" is not a name.
        const char* scriptProperty(std::string_view argName) {
            for (const auto& destination : DESTINATIONS) {
                if (argName == destination.name) {
                    return destination.property;
                }
            }
            return nullptr;
        }

        // True when argFormId belongs to a plugin-placed form. FF forms are created at runtime.
        bool placedForm(RE::FormID argFormId) {
            return argFormId != 0 && (argFormId >> 24) != 0xFF;
        }

        // The reference bound to one script object, or nullptr when it does not resolve to that type.
        template <class T>
        T* resolveBound(const RE::BSScript::Object& argObject) {
            return static_cast<T*>(argObject.Resolve(static_cast<RE::VMTypeID>(T::FORMTYPE)));
        }

        // argQuest's bound argScriptName, when argQuest is the live form argRuntimeId. The caller
        // supplies the id from the owning file. A deleted, replaced, or unbound quest is nothing.
        std::optional<RE::BSTSmartPointer<RE::BSScript::Object>> boundQuestScript(RE::TESQuest* argQuest,
            RE::FormID argRuntimeId, const char* argScriptName) {
            auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
            auto* policy = vm ? vm->GetObjectHandlePolicy() : nullptr;
            if (!argQuest || !argScriptName || argQuest->IsDeleted() || argQuest->GetFormID() != argRuntimeId ||
                RE::TESForm::LookupByID<RE::TESQuest>(argRuntimeId) != argQuest || !vm || !policy) {
                return std::nullopt;
            }
            // Same bound-object lookup PlayerFollowers uses, for this quest's own script.
            const auto handle = policy->GetHandleForObject(RE::FormType::Quest, argQuest);
            RE::BSTSmartPointer<RE::BSScript::Object> script;
            if (handle == policy->EmptyHandle() || !vm->FindBoundObject(handle, argScriptName, script) || !script ||
                !script->IsValid()) {
                return std::nullopt;
            }
            return script;
        }

        // CarriageSystemScript bound to DialogueCarriageSystem, when that quest and script are live.
        std::optional<RE::BSTSmartPointer<RE::BSScript::Object>> carriageScript() {
            return boundQuestScript(skyrimForm<RE::TESQuest>(DIALOGUE_CARRIAGE_SYSTEM), DIALOGUE_CARRIAGE_SYSTEM,
                CARRIAGE_SYSTEM_SCRIPT);
        }

        // The quest argLocalId in argFile and its bound script, or nothing when either id does not match.
        std::optional<RE::BSTSmartPointer<RE::BSScript::Object>> boundFileQuestScript(RE::FormID argLocalId,
            const char* argFile, const char* argScriptName) {
            const auto runtimeId = owningFormId(argLocalId, argFile);
            auto* quest = owningForm<RE::TESQuest>(argLocalId, argFile);
            if (runtimeId == 0 || !quest || quest->GetFormID() != runtimeId) {
                return std::nullopt;
            }
            return boundQuestScript(quest, runtimeId, argScriptName);
        }

        // FerrySystemScript bound to the Dawnguard ferry quest, when that file, quest and script are live.
        std::optional<RE::BSTSmartPointer<RE::BSScript::Object>> ferryScript() {
            return boundFileQuestScript(FERRY_QUEST, DAWNGUARD_FILE, FERRY_SYSTEM_SCRIPT);
        }

        // The placed enabled marker argReference is now, or nothing when it cannot be an arrival point.
        // The handle is created from this reference and must still resolve to it.
        std::optional<CarriageDestinations::Destination> destinationFromReference(RE::TESObjectREFR* argReference, bool argStockDock = false) {
            if (!argReference || argReference->IsDeleted() || (argReference->IsDisabled() && !argStockDock) ||
                !placedForm(argReference->GetFormID()) ||
                RE::TESForm::LookupByID<RE::TESObjectREFR>(argReference->GetFormID()) != argReference) {
                return std::nullopt;
            }
            // GetWorldspace is null indoors, so a marker without an exterior cell cannot be an arrival point.
            auto* worldspace = argReference->GetWorldspace();
            if (!worldspace || worldspace->IsDeleted() || !placedForm(worldspace->GetFormID()) ||
                RE::TESForm::LookupByID<RE::TESWorldSpace>(worldspace->GetFormID()) != worldspace) {
                return std::nullopt;
            }
            auto position = argReference->GetPosition();
            // Fast travel to a map marker lands on the marker it links to without a keyword (Riverwood's
            // map marker 000162A4 lands on 0001E614, about 3200 units away). Arrival is measured from there.
            if (argReference->GetBaseObject() && argReference->GetBaseObject()->GetFormID() == MAP_MARKER_BASE) {
                const auto* landing = argReference->GetLinkedRef(nullptr);
                const auto landingPosition = landing ? landing->GetPosition() : RE::NiPoint3{};
                if (landing && !landing->IsDeleted() && placedForm(landing->GetFormID()) && landing->GetWorldspace() == worldspace &&
                    std::isfinite(landingPosition.x) && std::isfinite(landingPosition.y) && std::isfinite(landingPosition.z)) {
                    position = landingPosition;
                }
            }
            if (!std::isfinite(position.x) || !std::isfinite(position.y) || !std::isfinite(position.z)) {
                return std::nullopt;
            }
            // The handle a later check matches. An empty handle is not this marker.
            const RE::ObjectRefHandle marker(argReference);
            const auto held = marker.get();
            if (!held || held.get() != argReference || held->GetFormID() != argReference->GetFormID()) {
                return std::nullopt;
            }
            return CarriageDestinations::Destination{
                marker, argReference->GetFormID(), worldspace->GetFormID(), position};
        }

        // Reads the stored auto property first; the VM call did not return values on SE 1.5.97.
        bool readProperty(RE::BSScript::Internal::VirtualMachine& argVm, RE::BSTSmartPointer<RE::BSScript::Object>& argScript,
            const char* argProperty, RE::BSScript::Variable& argValue) {
            if (const auto* stored = argScript->GetProperty(RE::BSFixedString(argProperty))) {
                argValue = *stored;
                return true;
            }
            return argVm.GetPropertyValue(argScript, argProperty, argValue);
        }

        // The placed enabled marker argProperty names, with the worldspace and position it has now.
        std::optional<CarriageDestinations::Destination> readMarker(RE::BSScript::Internal::VirtualMachine& argVm,
            RE::BSTSmartPointer<RE::BSScript::Object>& argScript, const char* argProperty, RE::FormID argStockDock = 0) {
            RE::BSScript::Variable markerValue;
            if (!argProperty || !readProperty(argVm, argScript, argProperty, markerValue) || !markerValue.IsObject() ||
                markerValue.IsNoneObject()) {
                return std::nullopt;
            }
            const auto markerObject = markerValue.GetObject();
            auto* reference = markerObject && markerObject->IsValid() ? resolveBound<RE::TESObjectREFR>(*markerObject) : nullptr;
            // The stock ferry itself travels to these fixed, initially disabled map markers.
            const bool stockDock = reference && argStockDock != 0 && reference->GetFormID() == argStockDock &&
                reference->GetBaseObject() && reference->GetBaseObject()->GetFormID() == MAP_MARKER_BASE;
            return destinationFromReference(reference, stockDock);
        }

        // True when currentDriver is None or an empty object. An assigned actor means the quest is busy.
        bool currentDriverClear(RE::BSScript::Internal::VirtualMachine& argVm,
            RE::BSTSmartPointer<RE::BSScript::Object>& argScript) {
            RE::BSScript::Variable driver;
            return readProperty(argVm, argScript, "currentDriver", driver) &&
                   (driver.IsNoneObject() || (driver.IsObject() && !driver.GetObject()));
        }

        // Icewater Jetty when the location's live map marker is the Dawnguard reference 00008E41.
        // This is not the Castle Volkihar property on the ferry quest.
        std::optional<CarriageDestinations::Destination> icewaterJetty() {
            const auto locationId = owningFormId(ICEWATER_LOCATION, DAWNGUARD_FILE);
            const auto markerId = owningFormId(ICEWATER_MARKER, DAWNGUARD_FILE);
            auto* location = owningForm<RE::BGSLocation>(ICEWATER_LOCATION, DAWNGUARD_FILE);
            auto* expected = owningForm<RE::TESObjectREFR>(ICEWATER_MARKER, DAWNGUARD_FILE);
            if (!location || !expected || location->IsDeleted() || expected->IsDeleted() || locationId == 0 ||
                markerId == 0 || location->GetFormID() != locationId || expected->GetFormID() != markerId ||
                RE::TESForm::LookupByID<RE::BGSLocation>(locationId) != location ||
                RE::TESForm::LookupByID<RE::TESObjectREFR>(markerId) != expected) {
                return std::nullopt;
            }
            const auto held = location->worldLocMarker.get();
            if (!held || held.get() != expected || held->GetFormID() != markerId) {
                return std::nullopt;
            }
            return destinationFromReference(expected);
        }

        // Giant's Tooth when MyMapMarker is the Creation Club reference 00000E7C. Nothing when that
        // file, quest, script, or agreement is missing.
        std::optional<CarriageDestinations::Destination> giantsTooth() {
            auto script = boundFileQuestScript(GIANTS_TOOTH_QUEST, BITTERCUP_FILE, GIANTS_TOOTH_SCRIPT);
            auto* vm = script ? RE::BSScript::Internal::VirtualMachine::GetSingleton() : nullptr;
            if (!vm) {
                return std::nullopt;
            }
            auto marker = readMarker(*vm, *script, GIANTS_TOOTH_PROPERTY);
            if (!marker) {
                return std::nullopt;
            }
            const auto expectedId = owningFormId(GIANTS_TOOTH_MARKER, BITTERCUP_FILE);
            const auto expectedWorld = owningFormId(GIANTS_TOOTH_WORLD, BITTERCUP_FILE);
            auto* expected = owningForm<RE::TESObjectREFR>(GIANTS_TOOTH_MARKER, BITTERCUP_FILE);
            const auto held = marker->marker.get();
            if (!expected || expected->IsDeleted() || expectedId == 0 || expected->GetFormID() != expectedId ||
                RE::TESForm::LookupByID<RE::TESObjectREFR>(expectedId) != expected || !held || held.get() != expected ||
                marker->markerId != expectedId || expectedWorld == 0 || marker->worldspaceId != expectedWorld) {
                return std::nullopt;
            }
            return marker;
        }

        // The one ferry row for argName, or nothing when the donor set does not contain that name.
        const KnownDestination* ferryDestination(std::string_view argName) {
            for (const auto& destination : FERRY_DESTINATIONS) {
                if (argName == destination.name) {
                    return &destination;
                }
            }
            return nullptr;
        }

        // The arrival for one ferry row. Docks use the Dawnguard script already bound by the caller.
        std::optional<CarriageDestinations::Destination> readFerry(const KnownDestination& argDestination,
            RE::BSScript::Internal::VirtualMachine* argVm, RE::BSTSmartPointer<RE::BSScript::Object>* argScript) {
            if (!argDestination.property) {
                return argDestination.name == "Icewater Jetty" ? icewaterJetty() : giantsTooth();
            }
            const auto localDock = argDestination.name == "Windhelm" ? 0x16864u :
                argDestination.name == "Dawnstar" ? 0x19AA5u : argDestination.name == "Castle Volkihar" ? 0x16866u : 0u;
            const auto stockDock = localDock != 0 ? owningFormId(localDock, DAWNGUARD_FILE) : 0;
            return argVm && argScript ? readMarker(*argVm, *argScript, argDestination.property, stockDock) : std::nullopt;
        }
    }

    std::optional<CarriageDestinations::Destination> CarriageDestinations::resolve(std::string_view argName) {
        // Off the game thread the quest, script and marker are not read. An unknown name reads no property.
        if (!ActorCondition::onMainThread()) {
            return std::nullopt;
        }
        const auto* property = scriptProperty(argName);
        if (!property) {
            return std::nullopt;
        }
        auto script = carriageScript();
        auto* vm = script ? RE::BSScript::Internal::VirtualMachine::GetSingleton() : nullptr;
        return vm ? readMarker(*vm, *script, property) : std::nullopt;
    }

    std::vector<std::pair<std::string_view, CarriageDestinations::Destination>> CarriageDestinations::available() {
        if (!ActorCondition::onMainThread()) {
            return {};
        }
        auto script = carriageScript();
        auto* vm = script ? RE::BSScript::Internal::VirtualMachine::GetSingleton() : nullptr;
        if (!vm) {
            return {};
        }
        std::vector<std::pair<std::string_view, Destination>> choices;
        choices.reserve(DESTINATIONS.size());
        for (const auto& choice : DESTINATIONS) {
            if (auto marker = readMarker(*vm, *script, choice.property)) {
                choices.emplace_back(choice.name, *marker);
            }
        }
        return choices;
    }

    bool CarriageDestinations::idle() {
        if (!ActorCondition::onMainThread()) {
            return false;
        }
        auto script = carriageScript();
        auto* vm = script ? RE::BSScript::Internal::VirtualMachine::GetSingleton() : nullptr;
        return vm && currentDriverClear(*vm, *script);
    }

    std::optional<CarriageDestinations::Destination> CarriageDestinations::resolveFerry(std::string_view argName) {
        // Off the game thread no file, script, location, or marker is read. An unknown name selects nothing.
        if (!ActorCondition::onMainThread()) {
            return std::nullopt;
        }
        const auto* destination = ferryDestination(argName);
        if (!destination) {
            return std::nullopt;
        }
        auto script = ferryScript();
        auto* vm = script ? RE::BSScript::Internal::VirtualMachine::GetSingleton() : nullptr;
        return readFerry(*destination, vm, script ? &(*script) : nullptr);
    }

    std::vector<std::pair<std::string_view, CarriageDestinations::Destination>> CarriageDestinations::availableFerry() {
        // One Dawnguard script binding serves every dock. The two special rows bind their own records.
        if (!ActorCondition::onMainThread()) {
            return {};
        }
        auto script = ferryScript();
        auto* vm = script ? RE::BSScript::Internal::VirtualMachine::GetSingleton() : nullptr;
        std::vector<std::pair<std::string_view, Destination>> choices;
        choices.reserve(FERRY_DESTINATIONS.size());
        for (const auto& choice : FERRY_DESTINATIONS) {
            if (auto marker = readFerry(choice, vm, script ? &(*script) : nullptr)) {
                choices.emplace_back(choice.name, *marker);
            }
        }
        return choices;
    }

    void CarriageDestinations::noteStockFerryActivity(RE::FormID argFormId, std::optional<std::uint16_t> argStage) {
        // The direction global outlives the ride. Use the compiled quest's travel stages and dialogue instead.
        if (argFormId == 0) {
            return;
        }
        if (!ActorCondition::onMainThread()) {
            // Queued once. The task never queues itself again: if the thread is still refused there,
            // the note is dropped (a self-queuing task kept the SKSE queue from emptying and froze the game).
            const auto epoch = LoadEpoch::current();
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, [argFormId, argStage, epoch]() {
                    if (LoadEpoch::current() == epoch && ActorCondition::onMainThread()) {
                        noteStockFerryActivity(argFormId, argStage);
                    }
                });
            }
            return;
        }
        bool matched = false;
        if (argStage) {
            matched = (*argStage == 25 || *argStage == 99) && argFormId == owningFormId(GIANTS_TOOTH_QUEST, BITTERCUP_FILE);
        } else {
            for (const auto localId : BITTERCUP_FERRY_LINES) {
                if (argFormId == owningFormId(localId, BITTERCUP_FILE)) {
                    matched = true;
                    break;
                }
            }
        }
        if (matched) {
            std::lock_guard lock(stockFerryMutex);
            stockFerryEpoch = LoadEpoch::current();
            stockFerryUntil = std::chrono::steady_clock::now() + STOCK_FERRY_HOLD;
        }
    }

    bool CarriageDestinations::ferryIdle() {
        // Off the game thread the driver is not read, so the gate stays closed. currentDriver is only
        // the Dawnguard quest's stock wait and ride. Icewater Jetty and Giant's Tooth are not in it.
        if (!ActorCondition::onMainThread()) {
            return false;
        }
        {
            std::lock_guard lock(stockFerryMutex);
            if (stockFerryEpoch == LoadEpoch::current() && std::chrono::steady_clock::now() < stockFerryUntil) {
                return false;
            }
        }
        auto script = ferryScript();
        auto* vm = script ? RE::BSScript::Internal::VirtualMachine::GetSingleton() : nullptr;
        return vm && currentDriverClear(*vm, *script);
    }
}
