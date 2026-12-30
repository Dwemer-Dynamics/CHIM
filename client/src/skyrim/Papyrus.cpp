// Registration and implementation of the native functions chim.dll offers to Papyrus.

#include "skyrim/Papyrus.h"
#include "skyrim/GameEvents.h"

#include "features/interact/InteractExecutors.h"

#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "core/Log.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/bgl/BglLetterCourier.h"
#include "features/bgl/BglLetterNotes.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ContextEvents.h"
#include "features/dialogue/ComeCloser.h"
#include "features/dialogue/GiveGoldTo.h"
#include "features/dialogue/GiveItemTo.h"
#include "features/dialogue/TakeHeldItem.h"
#include "features/dialogue/PickUpItem.h"
#include "features/dialogue/OpenInventory.h"
#include "features/schedule/NpcPlanRpc.h"
#include "features/dialogue/Training.h"
#include "features/dialogue/DialogueActions.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/DialogueResults.h"
#include "features/dialogue/ArrestPlayer.h"
#include "features/dialogue/OpenMic.h"
#include "features/dialogue/PushToTalk.h"
#include "features/trading/RoomRental.h"
#include "features/orders/MakeFollower.h"
#include "features/trading/CarriageTravel.h"
#include "features/actions/CastSpellExecute.h"
#include "features/dialogue/EquipGear.h"
#include "features/interact/InteractActions.h"
#include "features/dialogue/CombatActions.h"
#include "features/dialogue/VampireFeed.h"
#include "features/speech/BFA_API.h"
#include "features/speech/HeadTracking.h"
#include "features/speech/MouthBusy.h"
#include "features/plugins/ActorLocks.h"
#include "features/plugins/PluginApi.h"
#include "features/factions/FactionExport.h"
#include "features/init/InitializeChim.h"
#include "features/vision/AutoPortraits.h"
#include "features/voices/VoiceExport.h"
#include "features/plugins/NpcOverrides.h"
#include "ui/UiHost.h"
#include "net/ApiClient.h"
#include "net/ServerSocket.h"
#include "skyrim/ActorApproach.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "skyrim/Subtitles.h"

#ifndef NOMINMAX
#    define NOMINMAX
#endif
#include <Windows.h>

#include <algorithm>
#include <array>
#include <mutex>
#include <optional>
#include <vector>
#include <cctype>
#include <format>
#include <regex>
#include <string_view>
#include <utility>

namespace {
    // Resolve a VM actor again for an engine callback. Identity is compared before the feature
    // verifies the original handle and token. No reference is dereferenced across dispatch.
    void runActorCallback(RE::Actor* argActor, std::function<void(RE::Actor*, bool)> argWork) {
        if (chim::ActorCondition::onMainThread()) {
            argWork(argActor, false);
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::warn("papyrus_actor_callback_refused reason=no_task_interface");
            return;
        }
        const auto actorId = argActor ? argActor->GetFormID() : 0;
        const auto identity = reinterpret_cast<std::uintptr_t>(argActor);
        const auto epoch = chim::LoadEpoch::ready();
        chim::GameTask::add(tasks, [actorId, identity, epoch, work = std::move(argWork)] {
            if (!chim::LoadEpoch::isReady(epoch)) {
                return;
            }
            auto* actor = actorId ? RE::TESForm::LookupByID<RE::Actor>(actorId) : nullptr;
            const bool changed = reinterpret_cast<std::uintptr_t>(actor) != identity;
            if (changed) {
                spdlog::info("papyrus_actor_callback_refused actor={:08X} reason=actor_changed", actorId);
            }
            work(changed ? nullptr : actor, changed);
        });
    }

    // Callback of a dispatched Papyrus call: queues argReturned as a game task once the call returned, unless a load
    // came in between. The returned value is not used.
    class CallReturned final : public RE::BSScript::IStackCallbackFunctor {
    public:
        explicit CallReturned(std::function<void()> argReturned) : returned(std::move(argReturned)), epoch(chim::LoadEpoch::ready()) {}

        void operator()(RE::BSScript::Variable) override {
            if (!returned) {
                return;
            }
            chim::GameTask::add(SKSE::GetTaskInterface(), [work = std::move(returned), loaded = epoch] {
                if (chim::LoadEpoch::isReady(loaded)) {
                    work();
                }
            });
        }

        // No object is bound to this callback.
        void SetObject(const RE::BSTSmartPointer<RE::BSScript::Object>&) override {}

    private:
        std::function<void()> returned;
        std::uint64_t epoch;
    };

    // Papyrus keeps one copy of each string whatever its case, so a literal such as "actors" or "true"
    // may reach a native as "Actors" or "TRUE", the case another script used first. JSON written in
    // Papyrus is therefore lowercased outside its string values (true, false, null, numbers and
    // structure), so its literals parse; string values keep their case.
    std::string papyrusJson(const std::string& argJson) {
        std::string result = argJson;
        bool        inString = false;
        bool        escaped = false;
        for (auto& character : result) {
            if (inString) {
                if (escaped) {
                    escaped = false;
                } else if (character == '\\') {
                    escaped = true;
                } else if (character == '"') {
                    inString = false;
                }
            } else if (character == '"') {
                inString = true;
            } else {
                character = static_cast<char>(std::tolower(static_cast<unsigned char>(character)));
            }
        }
        return result;
    }

    // The keys of a payload built in Papyrus may have the wrong case for the same reason. Plugin
    // fields are snake_case, so every object key is lowercased, at any depth.
    nlohmann::json lowercaseKeys(nlohmann::json argValue) {
        if (argValue.is_array()) {
            for (auto& item : argValue) {
                item = lowercaseKeys(std::move(item));
            }
            return argValue;
        }
        if (!argValue.is_object()) {
            return argValue;
        }
        auto result = nlohmann::json::object();
        for (auto& [key, value] : argValue.items()) {
            std::string lower = key;
            std::ranges::transform(lower, lower.begin(), [](unsigned char argChar) { return static_cast<char>(std::tolower(argChar)); });
            result[lower] = lowercaseKeys(std::move(value));
        }
        return result;
    }

    // Form id and pointer identity for one proof hop. The engine pointer is not kept across the task.
    struct ProofForm {
        RE::FormID formId = 0;
        std::uintptr_t identity = 0;
    };

    // Copies the scalars the VM argument still has during this native call.
    ProofForm proofForm(const RE::TESForm* argForm) {
        if (!argForm) {
            return {};
        }
        return ProofForm{argForm->GetFormID(), reinterpret_cast<std::uintptr_t>(argForm)};
    }

    // Looks the form up on the qualified thread and keeps it only when it is still that object.
    // The feature then checks the native handle. A reused form id is not admitted.
    template <typename T>
    T* admitProofForm(ProofForm argForm) {
        if (argForm.formId == 0) {
            return nullptr;
        }
        auto* found = RE::TESForm::LookupByID<T>(argForm.formId);
        if (reinterpret_cast<std::uintptr_t>(static_cast<const RE::TESForm*>(found)) != argForm.identity) {
            return nullptr;
        }
        return found;
    }

    // Queues argWork once. argWork must not queue another hop or replay the stock mutation.
    // A missing task interface or an ended load drops the proof hop.
    void queueProofHop(const char* argFunction, std::function<void()> argWork) {
        const auto epoch = chim::LoadEpoch::ready();
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::warn("papyrus_proof_refused function={} reason=no_task_interface", argFunction);
            return;
        }
        chim::GameTask::add(tasks, [epoch, work = std::move(argWork)] {
            if (chim::LoadEpoch::isReady(epoch)) {
                work();
            }
        });
    }

    // The registered-query order matches CHIM_Helpers.CaptureSkyrimStats.
    constexpr std::array<const char*, 79> SKYRIM_STAT_LABELS = {
        "Mauls",
        "Werewolf Transformations",
        "Days As Werewolf",
        "Necks Bitten",
        "Days As Vampire",
        "Locations Discovered",
        "Dungeons Cleared",
        "Days Passed",
        "Hours Slept",
        "Hours Waited",
        "Standing Stones Found",
        "Gold Found",
        "Most Gold Carried",
        "Chests Looted",
        "Skill Increases",
        "Skill Books Read",
        "Food Eaten",
        "Training Sessions",
        "Books Read",
        "Horses Owned",
        "Houses Owned",
        "Stores Invested In",
        "Barters",
        "Persuasions",
        "Bribes",
        "Intimidations",
        "Diseases Contracted",
        "Dragonborn Quests Completed DB",
        "Dawnguard Quests Completed DG",
        "Quests Completed",
        "Misc Objectives Completed",
        "Main Quests Completed",
        "Side Quests Completed",
        "The Companions Quests Completed",
        "College of Winterhold Quests Completed",
        "Thieves' Guild Quests Completed",
        "The Dark Brotherhood Quests Completed",
        "Civil War Quests Completed",
        "Daedric Quests Completed",
        "Questlines Completed",
        "Spells Learned",
        "Favorite Spell",
        "Favorite School",
        "Dragon Souls Collected",
        "Words of Power Learned",
        "Words of Power Unlocked",
        "Shouts Learned",
        "Shouts Mastered",
        "Times Shouted",
        "Favorite Shout",
        "Soul Gems Used",
        "Souls Trapped",
        "Magic Items Made",
        "Weapons Improved",
        "Weapons Made",
        "Armor Improved",
        "Armor Made",
        "Potions Mixed",
        "Potions Used",
        "Poisons Mixed",
        "Poisons Used",
        "Ingredients Harvested",
        "Ingredients Eaten",
        "Nirnroots Found",
        "Wings Plucked",
        "Total Lifetime Bounty",
        "Largest Bounty",
        "Locks Picked",
        "Pockets Picked",
        "Items Pickpocketed",
        "Times Jailed",
        "Days Jailed",
        "Fines Paid",
        "Jail Escapes",
        "Items Stolen",
        "Assaults",
        "Murders",
        "Horses Stolen",
        "Trespasses",
    };
    constexpr std::array<const char*, 11> UNSOURCED_SKYRIM_STATS = {
        "Bard's College Quests Completed",
        "Blades Quests Completed",
        "Forsworn Quests Completed",
        "Imperial Legion Quests Completed",
        "Stormcloaks Quests Completed",
        "Thieves' Guild Special Jobs Completed",
        "Dark Brotherhood Contracts Completed",
        "Dawnguard Side Quests Completed",
        "Dragonborn Side Quests Completed",
        "Main Questline Quests Completed",
        "Side Questlines Completed",
    };
    std::mutex statsMutex;
    std::uint64_t statsEpoch = 0;
    std::string statsRequestId;

    // Resolves the engine's favorite reference to a bounded display name for the journal snapshot.
    nlohmann::json favoriteStat(std::string_view argLabel, std::int32_t argValue) {
        if (argLabel == "Favorite School") {
            switch (static_cast<RE::ActorValue>(argValue)) {
                case RE::ActorValue::kAlteration: return "Alteration";
                case RE::ActorValue::kConjuration: return "Conjuration";
                case RE::ActorValue::kDestruction: return "Destruction";
                case RE::ActorValue::kIllusion: return "Illusion";
                case RE::ActorValue::kRestoration: return "Restoration";
                default: return nullptr;
            }
        }
        if (argValue == 0) {
            return nullptr;
        }
        const auto id = static_cast<RE::FormID>(argValue);
        const char* name = nullptr;
        if (argLabel == "Favorite Spell") {
            const auto* spell = RE::TESForm::LookupByID<RE::SpellItem>(id);
            name = spell ? spell->GetFullName() : nullptr;
        } else {
            const auto* shout = RE::TESForm::LookupByID<RE::TESShout>(id);
            name = shout ? shout->GetFullName() : nullptr;
        }
        const auto bounded = chim::Text::limit(chim::Text::from(name), 160);
        if (bounded.empty()) {
            return nullptr;
        }
        wchar_t wide[160]{};
        const auto length = MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, bounded.data(),
            static_cast<int>(bounded.size()), wide, static_cast<int>(std::size(wide)));
        if (length == 0 || std::all_of(wide, wide + length, [](auto value) { return value == L' '; })
            || std::any_of(wide, wide + length, [](auto value) { return value < 32 || (value >= 127 && value <= 159); })) {
            return nullptr;
        }
        return bounded;
    }

    // One chim.ini setting the MCM may read: its "Section.Key" name and how to read it from Config.
    // The tables below are the whole allowlist; nothing else in Config is reachable from Papyrus.
    template <class T>
    struct ReadableSetting {
        std::string_view name;
        T (*read)(const chim::Config&);
    };

    // The keys come from Config::key, the codes in use now, which setConfigKey may have changed.
    constexpr ReadableSetting<float> NUMBER_SETTINGS[] = {
        {"Chat.ToggleKey", [](const chim::Config&) { return static_cast<float>(chim::Config::key(chim::Hotkey::ChatToggle)); }},
        {"Utilities.ToggleKey", [](const chim::Config&) { return static_cast<float>(chim::Config::key(chim::Hotkey::UtilitiesToggle)); }},
        {"Menu.ToggleKey", [](const chim::Config&) { return static_cast<float>(chim::Config::key(chim::Hotkey::MenuToggle)); }},
        {"Chat.ContextKey", [](const chim::Config&) { return static_cast<float>(chim::Config::key(chim::Hotkey::ChatContext)); }},
        {"Voice.PushToTalkKey", [](const chim::Config&) { return static_cast<float>(chim::Config::key(chim::Hotkey::PushToTalk)); }},
        {"Voice.OpenMicKey", [](const chim::Config&) { return static_cast<float>(chim::Config::key(chim::Hotkey::OpenMic)); }},
        {"Soulgaze.Key", [](const chim::Config&) { return static_cast<float>(chim::Config::key(chim::Hotkey::Soulgaze)); }},
        {"Npcs.ActivateKey", [](const chim::Config&) { return static_cast<float>(chim::Config::key(chim::Hotkey::NpcActivate)); }},
        {"Npcs.ResetKey", [](const chim::Config&) { return static_cast<float>(chim::Config::key(chim::Hotkey::NpcReset)); }},
        {"Interact.Key", [](const chim::Config&) { return static_cast<float>(chim::Config::key(chim::Hotkey::Interact)); }},
        {"VR.CancelReplyKey", [](const chim::Config&) { return static_cast<float>(chim::Config::key(chim::Hotkey::CancelReply)); }},
        {"Npcs.EditKey", [](const chim::Config&) { return static_cast<float>(chim::Config::key(chim::Hotkey::NpcEdit)); }},
        {"Audio.Volume", [](const chim::Config& argConfig) { return argConfig.audio.volume; }},
        {"Audio.HeadVoiceVolume", [](const chim::Config& argConfig) { return argConfig.audio.headVoiceVolume; }},
        {"Audio.InteriorPlaybackDropoff", [](const chim::Config& argConfig) { return argConfig.audio.interiorPlaybackDropoff; }},
        {"Audio.ExteriorPlaybackDropoff", [](const chim::Config& argConfig) { return argConfig.audio.exteriorPlaybackDropoff; }},
        {"VR.Strength", [](const chim::Config& argConfig) { return argConfig.vrStrength; }},
        {"VR.HapticHand", [](const chim::Config& argConfig) { return argConfig.vrHapticHand; }},
        {"VR.WristHand", [](const chim::Config& argConfig) { return argConfig.vrWristHand; }},
        {"VR.WristMode", [](const chim::Config& argConfig) { return argConfig.vrWristMode; }},
        {"VR.CaptionLimit", [](const chim::Config& argConfig) { return argConfig.vrCaptionLimit; }},
        {"VR.TargetMode", [](const chim::Config& argConfig) { return argConfig.vrTargetMode; }},
        {"Voice.MaxSeconds", [](const chim::Config& argConfig) { return argConfig.voice.maxSeconds; }},
        {"LipSync.Intensity", [](const chim::Config& argConfig) { return argConfig.lipSync.intensity; }},
        {"Npcs.Humanoids", [](const chim::Config& argConfig) { return argConfig.npcHumanoids; }},
        {"Npcs.Followers", [](const chim::Config& argConfig) { return argConfig.npcFollowers; }},
        {"Npcs.Undead", [](const chim::Config& argConfig) { return argConfig.npcUndead; }},
        {"Npcs.Daedra", [](const chim::Config& argConfig) { return argConfig.npcDaedra; }},
        {"Npcs.Dragons", [](const chim::Config& argConfig) { return argConfig.npcDragons; }},
        {"Npcs.Automatons", [](const chim::Config& argConfig) { return argConfig.npcAutomatons; }},
        {"Npcs.Creatures", [](const chim::Config& argConfig) { return argConfig.npcCreatures; }},
        {"Npcs.Wildlife", [](const chim::Config& argConfig) { return argConfig.npcWildlife; }},
        {"Npcs.Pets", [](const chim::Config& argConfig) { return argConfig.npcPets; }},
        {"Npcs.Children", [](const chim::Config& argConfig) { return argConfig.npcChildren; }},
        {"Npcs.Guards", [](const chim::Config& argConfig) { return argConfig.npcGuards; }},
        {"Npcs.AddDistance", [](const chim::Config& argConfig) { return argConfig.npcAddDistance; }},
        {"Context.ListenDistance", [](const chim::Config& argConfig) { return argConfig.listenDistance; }},
        {"Context.NearbyDistance", [](const chim::Config& argConfig) { return argConfig.nearbyDistance; }},
        {"Chat.ContextCorner", [](const chim::Config& argConfig) { return argConfig.contextCorner; }},
        {"Menu.InfoHudCorner", [](const chim::Config& argConfig) { return argConfig.infoHudCorner; }},
        {"Menu.UiScale", [](const chim::Config& argConfig) { return argConfig.menuUiScale; }},
        {"Seat.SearchRadius", [](const chim::Config& argConfig) { return argConfig.seat.searchRadius; }},
        {"Seat.DurationGameHours", [](const chim::Config& argConfig) { return argConfig.seat.durationGameHours; }},
    };

    constexpr ReadableSetting<bool> FLAG_SETTINGS[] = {
        {"Audio.Spatial", [](const chim::Config& argConfig) { return argConfig.audio.spatial; }},
        {"Audio.DuckMusic", [](const chim::Config& argConfig) { return argConfig.audio.duckMusic; }},
        {"Audio.Muffle", [](const chim::Config& argConfig) { return argConfig.audio.muffle; }},
        {"Audio.PauseWithMenus", [](const chim::Config& argConfig) { return argConfig.audio.pauseWithMenus; }},
        {"Dialogue.SceneSafety", [](const chim::Config& argConfig) { return argConfig.sceneSafety; }},
        {"Dialogue.BackgroundSubtitles", [](const chim::Config& argConfig) { return argConfig.backgroundSubtitles; }},
        {"LipSync.BetterFacialAnimations", [](const chim::Config& argConfig) { return argConfig.lipSync.betterFacialAnimations; }},
        {"LipSync.DCMFEmotions", [](const chim::Config& argConfig) { return argConfig.lipSync.dcmfEmotions; }},
        {"Chat.ShowRecentContext", [](const chim::Config& argConfig) { return argConfig.chatShowRecentContext; }},
        {"Menu.ShowInfoHud", [](const chim::Config& argConfig) { return argConfig.menuShowInfoHud; }},
        {"Npcs.NamedOnly", [](const chim::Config& argConfig) { return argConfig.npcNamedOnly; }},
        {"Perception.Enabled", [](const chim::Config& argConfig) { return argConfig.perceptionEnabled; }},
        {"VR.Haptics", [](const chim::Config& argConfig) { return argConfig.vrHaptics; }},
        {"VR.LeftHanded", [](const chim::Config& argConfig) { return argConfig.vrLeftHanded; }},
        {"VR.ShowTarget", [](const chim::Config& argConfig) { return argConfig.vrShowTarget; }},
        {"VR.CaptionArrows", [](const chim::Config& argConfig) { return argConfig.vrCaptionArrows; }},
        {"VR.CaptionNames", [](const chim::Config& argConfig) { return argConfig.vrCaptionNames; }},
        {"VR.Directional", [](const chim::Config& argConfig) { return argConfig.vrDirectional; }},
        {"VR.HeadGestures", [](const chim::Config& argConfig) { return argConfig.vrHeadGestures; }},
        {"VR.Wave", [](const chim::Config& argConfig) { return argConfig.vrWave; }},
        {"VR.Gestures", [](const chim::Config& argConfig) { return argConfig.vrGestures; }},
        {"Vision.AutoPortraits", [](const chim::Config& argConfig) { return argConfig.visionAutoPortraits; }},
        {"Soulgaze.Gestures", [](const chim::Config& argConfig) { return argConfig.soulgazeGestures; }},
    };

    constexpr ReadableSetting<std::string> TEXT_SETTINGS[] = {
        {"Connection.ApiUrl", [](const chim::Config& argConfig) { return argConfig.apiUrl; }},
        {"Connection.SocketUrl", [](const chim::Config& argConfig) { return argConfig.socketUrl; }},
    };

    // Optional mods the MCM reports: the name scripts pass and the DLL that mod loads.
    struct Dependency {
        std::string_view name;
        const char*      moduleName;
    };

    constexpr Dependency DEPENDENCIES[] = {
        {"VRIK", "VRIK.dll"},
        {"PrismaUI", "PrismaUI.dll"},
        {"BetterFacialAnimations", BFA_PLUGIN_NAME ".dll"},
        {"DCMF", "DCMF.dll"},
    };

    // Papyrus may hand a string back in another letter case (its string table ignores case), so
    // names are compared without case.
    bool sameName(std::string_view argLeft, std::string_view argRight) {
        return std::ranges::equal(argLeft, argRight, [](unsigned char argA, unsigned char argB) { return std::tolower(argA) == std::tolower(argB); });
    }

    // Reads argName from argTable. A name that is not allowlisted is logged and gives argFallback.
    template <class T, std::size_t N>
    T readSetting(const ReadableSetting<T> (&argTable)[N], std::string_view argName, T argFallback, std::string_view argKind) {
        for (const auto& setting : argTable) {
            if (sameName(setting.name, argName)) {
                return setting.read(chim::Config::get());
            }
        }
        spdlog::warn("papyrus_config_read_refused kind={} setting={}", argKind, argName);
        return argFallback;
    }

    // Settings the MCM saved to chim.ini this session, by allowlisted name. They apply the next time the
    // game starts; until then the getters report the saved value, so the MCM shows what was chosen.
    template <class T>
    class SavedValues {
    public:
        std::optional<T> find(std::string_view argName) {
            std::lock_guard lock(mutex);
            for (const auto& [name, value] : values) {
                if (sameName(name, argName)) {
                    return value;
                }
            }
            return std::nullopt;
        }

        void store(std::string_view argName, T argValue) {
            std::lock_guard lock(mutex);
            const auto saved = std::ranges::find_if(values, [argName](const auto& argEntry) { return argEntry.first == argName; });
            if (saved != values.end()) {
                saved->second = std::move(argValue);
            } else {
                values.emplace_back(std::string(argName), std::move(argValue));
            }
        }

    private:
        std::mutex                              mutex;
        std::vector<std::pair<std::string, T>> values;
    };

    SavedValues<bool>        savedFlags;
    SavedValues<float>       savedNumbers;
    SavedValues<std::string> savedTexts;

    // The built-in values, which chim.dll uses when chim.ini does not set a setting.
    const chim::Config& builtInConfig() {
        static const chim::Config defaults{};
        return defaults;
    }

    // Writes one allowlisted setting ("Section.Key") to chim.ini.
    bool writeSetting(std::string_view argName, std::string_view argValue) {
        const auto dot = argName.find('.');
        return chim::Config::writeIniValue(argName.substr(0, dot), argName.substr(dot + 1), argValue);
    }

    std::string trimmed(std::string_view argText) {
        const auto first = argText.find_first_not_of(" \t");
        if (first == std::string_view::npos) {
            return {};
        }
        const auto last = argText.find_last_not_of(" \t");
        return std::string(argText.substr(first, last - first + 1));
    }

    // Last check before CHIM_Helpers.RentRoomGrant changes the bed. False must leave the bed alone.
    bool beginRentRoomGrant(RE::StaticFunctionTag*, RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, std::string argToken) {
        return chim::RoomRental::get().beginRentRoomGrant(argInnkeeper, argBed, argToken);
    }

    // Queues the helper's grant report. The bed is read later, on the game thread.
    void noteRentRoomGrant(RE::StaticFunctionTag*, RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, std::string argToken, bool argProved) {
        chim::RoomRental::get().noteRentRoomGrant(argInnkeeper, argBed, argToken, argProved);
    }

    // Last check before CHIM_Helpers.RentRoomRollback restores the captured owner. False must not write the bed.
    bool beginRentRoomRollback(RE::StaticFunctionTag*, RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, std::string argToken) {
        return chim::RoomRental::get().beginRentRoomRollback(argInnkeeper, argBed, argToken);
    }

    // Queues the helper's rollback report. The restored owner is read later, on the game thread.
    void noteRentRoomRollback(RE::StaticFunctionTag*, RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, std::string argToken, bool argProved) {
        chim::RoomRental::get().noteRentRoomRollback(argInnkeeper, argBed, argToken, argProved);
    }

    // Rechecks the one-shot grant or rollback after Papyrus has yielded.
    bool canContinueRentRoomMutation(RE::StaticFunctionTag*, RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, std::string argToken, bool argRollback) {
        return chim::RoomRental::get().canContinueMutation(argInnkeeper, argBed, argToken, argRollback);
    }

    // Rechecks the actor and save immediately before the stock follower call.
    bool beginMakeFollower(RE::StaticFunctionTag*, RE::Actor* argActor, std::string argToken) {
        return chim::MakeFollower::get().begin(argActor, argToken);
    }

    // Records the exact actor's return from the stock follower call for verification.
    // An unqualified call queues one hop. The owner checks the native handle. This does not recruit again.
    void noteMakeFollower(RE::StaticFunctionTag*, RE::Actor* argActor, std::string argToken) {
        if (chim::ActorCondition::onMainThread()) {
            chim::MakeFollower::get().note(argActor, argToken);
            return;
        }
        const auto actor = proofForm(argActor);
        queueProofHop("noteMakeFollower", [actor, token = std::move(argToken)] {
            auto* resolved = admitProofForm<RE::Actor>(actor);
            chim::MakeFollower::get().note(resolved, token);
        });
    }

    // Authorizes exactly one travel call for a confirmed carriage trip in the current save.
    bool beginHireCarriageTravel(RE::StaticFunctionTag*, RE::Actor* argDriver, RE::TESObjectREFR* argDestination, std::string argToken) {
        return chim::CarriageTravel::get().beginHireCarriageTravel(argDriver, argDestination, argToken);
    }

    // Associates completion of the helper call with its exact departure request.
    // An unqualified call queues one hop. Issued is still not payment, and FastTravel is not called again.
    void noteHireCarriageTravel(RE::StaticFunctionTag*, RE::Actor* argDriver, RE::TESObjectREFR* argDestination, std::string argToken) {
        if (chim::ActorCondition::onMainThread()) {
            chim::CarriageTravel::get().noteHireCarriageTravel(argDriver, argDestination, argToken);
            return;
        }
        const auto driver = proofForm(argDriver);
        const auto destination = proofForm(argDestination);
        queueProofHop("noteHireCarriageTravel", [driver, destination, token = std::move(argToken)] {
            auto* resolvedDriver = admitProofForm<RE::Actor>(driver);
            auto* resolvedDestination = admitProofForm<RE::TESObjectREFR>(destination);
            chim::CarriageTravel::get().noteHireCarriageTravel(resolvedDriver, resolvedDestination, token);
        });
    }

}

namespace chim {
    // Hands registerFunctions to SKSE, which calls it once the Papyrus virtual machine exists.
    bool Papyrus::install() {
        const auto* papyrus = SKSE::GetPapyrusInterface();
        if (!papyrus) {
            spdlog::error("papyrus_unavailable reason=no_papyrus_interface");
            return false;
        }
        if (!papyrus->Register(registerFunctions)) {
            spdlog::error("papyrus_unavailable reason=register_failed");
            return false;
        }
        return true;
    }

    // Binds each native to its script name. False requests normal VM scheduling, which can be
    // overridden. Engine reads still require a qualified context.
    bool Papyrus::registerFunctions(RE::BSScript::IVirtualMachine* argVm) {
        if (!argVm) {
            spdlog::error("papyrus_functions_not_registered reason=no_virtual_machine");
            return false;
        }
        argVm->RegisterFunction("reportSkyrimStats", SCRIPT_NAME, reportSkyrimStats, false);
        argVm->RegisterFunction("getChimServerVersion", SCRIPT_NAME, getChimServerVersion, false);
        argVm->RegisterFunction("completeInspect", SCRIPT_NAME, completeInspect, false);
        argVm->RegisterFunction("sendActionObservation", SCRIPT_NAME, sendActionObservation, false);
        argVm->RegisterFunction("requestActionDialogue", SCRIPT_NAME, requestActionDialogue, false);
        argVm->RegisterFunction("notifyInspectFailed", SCRIPT_NAME, notifyInspectFailed, false);
        argVm->RegisterFunction("beginApproachIssue", SCRIPT_NAME, beginApproachIssue, false);
        argVm->RegisterFunction("noteApproachIssued", SCRIPT_NAME, noteApproachIssued, false);
        argVm->RegisterFunction("approachOwned", SCRIPT_NAME, approachOwned, false);
        argVm->RegisterFunction("beginApproachClear", SCRIPT_NAME, beginApproachClear, false);
        argVm->RegisterFunction("finishApproachClear", SCRIPT_NAME, finishApproachClear, false);
        argVm->RegisterFunction("notifyComeCloser", SCRIPT_NAME, notifyComeCloser, false);
        argVm->RegisterFunction("notifyCombatAction", SCRIPT_NAME, notifyCombatAction, false);
        argVm->RegisterFunction("notifyVampireFeed", SCRIPT_NAME, notifyVampireFeed, false);
        argVm->RegisterFunction("comeCloserCurrent", SCRIPT_NAME, comeCloserCurrent, false);
        argVm->RegisterFunction("notifyGiveGold", SCRIPT_NAME, notifyGiveGold, false);
        argVm->RegisterFunction("giveGoldCurrent", SCRIPT_NAME, giveGoldCurrent, false);
        argVm->RegisterFunction("notifyTakeHeldItem", SCRIPT_NAME, notifyTakeHeldItem, false);
        argVm->RegisterFunction("takeHeldItemCurrent", SCRIPT_NAME, takeHeldItemCurrent, false);
        argVm->RegisterFunction("notifyPickUpItem", SCRIPT_NAME, notifyPickUpItem, false);
        argVm->RegisterFunction("pickUpItemCurrent", SCRIPT_NAME, pickUpItemCurrent, false);
        argVm->RegisterFunction("letterCourierCurrent", SCRIPT_NAME, letterCourierCurrent, false);
        argVm->RegisterFunction("letterCourierArrived", SCRIPT_NAME, letterCourierArrived, false);
        argVm->RegisterFunction("letterCourierFailed", SCRIPT_NAME, letterCourierFailed, false);
        argVm->RegisterFunction("letterNoteHandedOff", SCRIPT_NAME, letterNoteHandedOff, false);
        argVm->RegisterFunction("letterNoteFailed", SCRIPT_NAME, letterNoteFailed, false);
        argVm->RegisterFunction("inspectApproachCurrent", SCRIPT_NAME, inspectApproachCurrent, false);
        argVm->RegisterFunction("beginEquipGear", SCRIPT_NAME, beginEquipGear, false);
        argVm->RegisterFunction("beginRemoveGear", SCRIPT_NAME, beginRemoveGear, false);
        argVm->RegisterFunction("beginOpenInventory", SCRIPT_NAME, beginOpenInventory, false);
        argVm->RegisterFunction("beginTraining", SCRIPT_NAME, beginTraining, false);
        // Room callbacks may run on a VM thread. The notes only queue proof for the player update.
        argVm->RegisterFunction("beginRentRoomGrant", SCRIPT_NAME, beginRentRoomGrant, false);
        argVm->RegisterFunction("noteRentRoomGrant", SCRIPT_NAME, noteRentRoomGrant, false);
        argVm->RegisterFunction("beginRentRoomRollback", SCRIPT_NAME, beginRentRoomRollback, false);
        argVm->RegisterFunction("noteRentRoomRollback", SCRIPT_NAME, noteRentRoomRollback, false);
        argVm->RegisterFunction("canContinueRentRoomMutation", SCRIPT_NAME, canContinueRentRoomMutation, false);
        argVm->RegisterFunction("beginMakeFollower", SCRIPT_NAME, beginMakeFollower, false);
        argVm->RegisterFunction("noteMakeFollower", SCRIPT_NAME, noteMakeFollower, false);
        argVm->RegisterFunction("beginHireCarriageTravel", SCRIPT_NAME, beginHireCarriageTravel, false);
        argVm->RegisterFunction("noteHireCarriageTravel", SCRIPT_NAME, noteHireCarriageTravel, false);
        argVm->RegisterFunction("beginResistArrest", SCRIPT_NAME, beginResistArrest, false);
        argVm->RegisterFunction("noteResistArrest", SCRIPT_NAME, noteResistArrest, false);
        argVm->RegisterFunction("noteEquipGear", SCRIPT_NAME, noteEquipGear, false);
        argVm->RegisterFunction("noteRemoveGear", SCRIPT_NAME, noteRemoveGear, false);
        argVm->RegisterFunction("beginCastSpell", SCRIPT_NAME, beginCastSpell, false);
        argVm->RegisterFunction("noteCastSpell", SCRIPT_NAME, noteCastSpell, false);
        // The MCM readers only read Config, the socket's locked client ID and loaded DLLs, never game
        // state, so they run without waiting for the main thread and a page opens without delay.
        argVm->RegisterFunction("microphoneSetup", SCRIPT_NAME, OpenMic::microphoneSetup, false);
        argVm->RegisterFunction("microphoneChoices", SCRIPT_NAME, OpenMic::microphoneChoices, false);
        argVm->RegisterFunction("vrStatus", SCRIPT_NAME, GameEvents::vrStatus, false);
        argVm->RegisterFunction("vrGesture", SCRIPT_NAME, GameEvents::vrGesture, false);
        argVm->RegisterFunction("getConfigNumber", SCRIPT_NAME, getConfigNumber, true);
        argVm->RegisterFunction("getConfigFlag", SCRIPT_NAME, getConfigFlag, true);
        argVm->RegisterFunction("getConfigText", SCRIPT_NAME, getConfigText, true);
        // Writers run on the game thread, like the input sinks and the views they change.
        argVm->RegisterFunction("setConfigKey", SCRIPT_NAME, setConfigKey, false);
        argVm->RegisterFunction("getConfigKeyDefault", SCRIPT_NAME, getConfigKeyDefault, true);
        argVm->RegisterFunction("setConfigFlag", SCRIPT_NAME, setConfigFlag, false);
        argVm->RegisterFunction("getConfigFlagDefault", SCRIPT_NAME, getConfigFlagDefault, true);
        argVm->RegisterFunction("setConfigNumber", SCRIPT_NAME, setConfigNumber, false);
        argVm->RegisterFunction("getConfigNumberDefault", SCRIPT_NAME, getConfigNumberDefault, true);
        argVm->RegisterFunction("setConfigText", SCRIPT_NAME, setConfigText, false);
        argVm->RegisterFunction("getConfigTextDefault", SCRIPT_NAME, getConfigTextDefault, true);
        argVm->RegisterFunction("getChimVersion", SCRIPT_NAME, getChimVersion, true);
        argVm->RegisterFunction("isServerConnected", SCRIPT_NAME, isServerConnected, true);
        argVm->RegisterFunction("isDependencyLoaded", SCRIPT_NAME, isDependencyLoaded, true);
        // The faction export's state is kept on the game thread, so these are not callable from tasklets.
        argVm->RegisterFunction("startInitialize", SCRIPT_NAME, startInitialize, false);
        argVm->RegisterFunction("startVoiceExport", SCRIPT_NAME, startVoiceExport, false);
        argVm->RegisterFunction("startFactionExport", SCRIPT_NAME, startFactionExport, false);
        argVm->RegisterFunction("getFactionExportProgress", SCRIPT_NAME, getFactionExportProgress, false);
        argVm->RegisterFunction("getFactionExportMessage", SCRIPT_NAME, getFactionExportMessage, false);
        // The plugin natives of CHIM_API that live here. Context events and turns from other mods hop to the game thread
        // themselves; busy-mouth marks only touch MouthBusy and queue a post.
        argVm->RegisterFunction("SendContextEvent", PluginApi::SCRIPT_NAME, sendContextEvent, false);
        argVm->RegisterFunction("RequestTurn", PluginApi::SCRIPT_NAME, requestTurn, false);
        argVm->RegisterFunction("SetMouthBusy", PluginApi::SCRIPT_NAME, setMouthBusy, true);
        argVm->RegisterFunction("IsMouthBusy", PluginApi::SCRIPT_NAME, isMouthBusy, true);
        argVm->RegisterFunction("SetAnimationBusy", PluginApi::SCRIPT_NAME, setAnimationBusy, true);
        argVm->RegisterFunction("IsAnimationBusy", PluginApi::SCRIPT_NAME, isAnimationBusy, true);
        argVm->RegisterFunction("SetLocked", PluginApi::SCRIPT_NAME, setLocked, true);
        argVm->RegisterFunction("IsLocked", PluginApi::SCRIPT_NAME, isLocked, true);
        argVm->RegisterFunction("headTrackingCurrent", SCRIPT_NAME, headTrackingCurrent, true);
        // The rest of CHIM_API (overrides, release, confirmation, plugin status, actor state, action results).
        PluginApi::bind(argVm);
        // The Interact chooser's actions, also bound under CHIM_API.
        InteractActions::get().bind(argVm);
        // The free-text Interact executors' engine helpers are their own script.
        InteractExecutors::bind(argVm);
        spdlog::info("papyrus_functions_registered script={}", SCRIPT_NAME);
        return true;
    }

    // The call is queued on the VM, which takes ownership of the arguments; no result is awaited.
    void Papyrus::fakeDialogueWith(RE::Actor* argNpc, RE::Actor* argListener) {
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (argListener == argNpc) {
            argListener = RE::PlayerCharacter::GetSingleton();
        }
        if (!vm || !argNpc || !argListener) {
            return;
        }
        constexpr std::int32_t NO_ANIMATION = 0;
        // HeadTracking owns the look-at, so the helper leaves the head alone.
        constexpr std::int32_t MOVE_HEAD = 0;
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        // MakeFunctionArguments takes values, not const references, so the constants are copied.
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), std::move(argListener), std::int32_t{NO_ANIMATION}, std::int32_t{MOVE_HEAD});
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "FakeDialogueWith", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=FakeDialogueWith", HELPERS_SCRIPT);
        }
    }

    void Papyrus::endDialogue(RE::Actor* argNpc) {
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc) {
            return;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "EndDialogue", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=EndDialogue", HELPERS_SCRIPT);
        }
    }

    bool Papyrus::clearLookAt(RE::Actor* argNpc) {
        // Let the caller retry when the request could not be queued.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || argNpc->IsPlayerRef()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "ClearLookAt", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=ClearLookAt", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    void Papyrus::lookAtTracked(RE::Actor* argNpc, RE::Actor* argTarget, std::int32_t argToken) {
        // The VM takes the arguments; the helper checks the token again when it runs.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || !argTarget || argNpc->IsPlayerRef()) {
            return;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), std::move(argTarget), std::int32_t{argToken});
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "LookAtTracked", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=LookAtTracked", HELPERS_SCRIPT);
        }
    }

    bool Papyrus::inspectTarget(RE::Actor* argNpc, RE::Actor* argTarget, const std::string& argActionId, const std::string& argHelperToken) {
        // The VM takes the arguments. A false return means the helper will not call back.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || !argTarget || argHelperToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), std::move(argTarget), RE::BSFixedString(argActionId), RE::BSFixedString(argHelperToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "InspectTarget", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=InspectTarget", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::equipOwnedItem(RE::Actor* argNpc, RE::TESForm* argItem, const std::string& argToken, bool argRemoving) {
        // The helper accepts the token and only then calls EquipItem. False means that call will not happen.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || !argItem || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), std::move(argItem), RE::BSFixedString(argToken));
        const auto helper = argRemoving ? "UnequipOwnedItem" : "EquipOwnedItem";
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, helper, args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function={}", HELPERS_SCRIPT, helper);
            return false;
        }
        return true;
    }

    bool Papyrus::giveGoldApproach(RE::Actor* argNpc, RE::Actor* argRecipient, const std::string& argToken) {
        // The helper measures or walks, then calls notifyGiveGold. False means that call will not happen.
        // A queued call does not mean gold moved.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || !argRecipient || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), std::move(argRecipient), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "GiveGoldApproach", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=GiveGoldApproach", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::takeHeldItemFromPlayer(RE::Actor* argNpc, RE::Actor* argPlayer, const std::string& argToken) {
        // The helper walks if needed, plays IdleTake, then calls notifyTakeHeldItem. False means that call will not happen.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || !argPlayer || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), std::move(argPlayer), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "TakeHeldItemFromPlayer", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=TakeHeldItemFromPlayer", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::pickUpLooseItem(RE::Actor* argNpc, RE::TESObjectREFR* argItem, const std::string& argToken) {
        // The helper walks if needed, plays IdleTake, then calls notifyPickUpItem. False means that call will not happen.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || !argItem || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), std::move(argItem), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "PickUpLooseItem", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=PickUpLooseItem", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::letterCourierTrip(RE::Actor* argPlayer, RE::TESNPC* argBase, const std::string& argName, float argDistance, const std::string& argToken) {
        // The helper places, walks and removes the courier, and reports back through the letterCourier natives.
        // False means no report will come, so the caller charges without a courier.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argPlayer || !argBase || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argPlayer), std::move(argBase), RE::BSFixedString(argName), std::move(argDistance),
            RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "LetterCourierTrip", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=LetterCourierTrip", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::letterNoteToCourier(RE::TESObjectBOOK* argNote, const std::string& argTitle, const std::string& argToken) {
        // The helper places and hands over the note, and reports back through the letterNote natives.
        // False means no report will come.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNote || argTitle.empty() || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNote), RE::BSFixedString(argTitle), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "LetterNoteToCourier", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=LetterNoteToCourier", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::questAssetGive(RE::TESBoundObject* argBase, std::int32_t argCount, const std::string& argName) {
        // The helper gives the item; nothing reports back. False means it will not run.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argBase || argCount < 1) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* form = static_cast<RE::TESForm*>(argBase);
        auto* args = RE::MakeFunctionArguments(std::move(form), std::int32_t{argCount}, RE::BSFixedString(argName));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "QuestAssetGive", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=QuestAssetGive", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::questAssetDelete(RE::TESObjectREFR* argReference) {
        // Papyrus Delete keeps the reference until it is no longer seen, so nothing vanishes in view.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argReference) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argReference));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "QuestAssetDelete", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=QuestAssetDelete", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::combatAction(const char* argFunction, RE::Actor* argNpc, RE::Actor* argTarget, const std::string& argToken) {
        // The helper changes the game and calls notifyCombatAction. False means that call will not happen.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argFunction || !argNpc || !argTarget || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), std::move(argTarget), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, argFunction, args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function={}", HELPERS_SCRIPT, argFunction);
            return false;
        }
        return true;
    }

    bool Papyrus::vampireFeed(RE::Actor* argNpc, RE::Actor* argVictim, RE::TESIdleForm* argIdle, const std::string& argToken) {
        // The helper walks, plays the idle and calls notifyVampireFeed. False means that call will not happen.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || !argVictim || !argIdle || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), std::move(argVictim), std::move(argIdle), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "VampireFeed", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=VampireFeed", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::comeCloser(RE::Actor* argNpc, RE::Actor* argPlayer, const std::string& argToken) {
        // The helper measures or walks, then calls notifyComeCloser. False means that call will not happen.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || !argPlayer || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), std::move(argPlayer), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "ComeCloser", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=ComeCloser", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::holdForConversation(RE::Actor* argNpc, RE::Actor* argPlayer, const std::string& argToken) {
        // The helper issues the offset only when beginApproachIssue still accepts argToken.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || !argPlayer || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), std::move(argPlayer), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "HoldForConversation", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=HoldForConversation", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::openInventoryMenu(RE::Actor* argNpc, std::int32_t argKind, const std::string& argToken) {
        // The helper accepts the token and only then calls the donor menu. False means that call will not happen.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || argToken.empty() || argKind < OpenInventory::KIND_BARTER || argKind > OpenInventory::KIND_GIFT) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), std::move(argKind), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "OpenInventoryMenu", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=OpenInventoryMenu", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::beginEquipGear(RE::StaticFunctionTag*, RE::Actor* argNpc, RE::TESForm* argItem, std::string argToken) {
        // Registered on the game thread so the live stack is the one EquipItem is about to use.
        return EquipGear::get().begin(argNpc, argItem, argToken);
    }

    bool Papyrus::beginRemoveGear(RE::StaticFunctionTag*, RE::Actor* argNpc, RE::TESForm* argItem, std::string argToken) {
        // Accept only the removal watch token before the helper calls UnequipItem.
        return EquipGear::remover().begin(argNpc, argItem, argToken);
    }

    bool Papyrus::beginOpenInventory(RE::StaticFunctionTag*, RE::Actor* argNpc, std::int32_t argKind, std::string argToken) {
        // Registered on the game thread so the claim is the last check before the donor menu call.
        return OpenInventory::get().begin(argNpc, argKind, argToken);
    }

    bool Papyrus::showTrainingMenu(RE::Actor* argNpc, const std::string& argToken) {
        // The helper accepts the token and only then calls Game.ShowTrainingMenu. False means that call will not happen.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "ShowTrainingMenu", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=ShowTrainingMenu", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::beginTraining(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argToken) {
        // Any thread. The claim is the last check before Game.ShowTrainingMenu.
        return Training::get().begin(argNpc, argToken);
    }

    bool Papyrus::resistOwnedArrest(RE::Actor* argGuard, RE::Actor* argPlayer, RE::TESFaction* argFaction, const std::string& argToken) {
        // The helper accepts the token and only then calls SetPlayerEnemy and StartCombat.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argGuard || !argPlayer || !argFaction || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argGuard), std::move(argPlayer), std::move(argFaction), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "ResistOwnedArrest", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=ResistOwnedArrest", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::beginResistArrest(RE::StaticFunctionTag*, RE::Actor* argGuard, RE::Actor* argPlayer, RE::TESFaction* argFaction,
        std::string argToken) {
        // Any thread. The claim is the last check before SetPlayerEnemy.
        return ArrestPlayer::get().beginResist(argGuard, argPlayer, argFaction, argToken);
    }

    void Papyrus::noteResistArrest(RE::StaticFunctionTag*, RE::Actor* argGuard, RE::Actor* argPlayer, RE::TESFaction* argFaction,
        std::string argToken) {
        // The helper calls this immediately after StartCombat returns.
        // An unqualified call queues one hop. The owner reads hostility only after that, and combat is not started again.
        if (ActorCondition::onMainThread()) {
            ArrestPlayer::get().noteResist(argGuard, argPlayer, argFaction, argToken);
            return;
        }
        const auto guard = proofForm(argGuard);
        const auto player = proofForm(argPlayer);
        const auto faction = proofForm(argFaction);
        queueProofHop("noteResistArrest", [guard, player, faction, token = std::move(argToken)] {
            auto* resolvedGuard = admitProofForm<RE::Actor>(guard);
            auto* resolvedPlayer = admitProofForm<RE::Actor>(player);
            auto* resolvedFaction = admitProofForm<RE::TESFaction>(faction);
            ArrestPlayer::get().noteResist(resolvedGuard, resolvedPlayer, resolvedFaction, token);
        });
    }

    bool Papyrus::castOwnedSpell(RE::Actor* argCaster, RE::SpellItem* argSpell, RE::Actor* argTarget, const std::string& argToken) {
        // The helper accepts the token and only then calls Spell.Cast. False means that call will not happen.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argCaster || !argSpell || !argTarget || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argCaster), std::move(argSpell), std::move(argTarget), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "CastOwnedSpell", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=CastOwnedSpell", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::beginCastSpell(RE::StaticFunctionTag*, RE::Actor* argCaster, RE::SpellItem* argSpell, RE::Actor* argTarget,
        std::string argToken) {
        // Any thread. The claim is the last check before Spell.Cast.
        return CastSpellExecute::get().begin(argCaster, argSpell, argTarget, argToken);
    }

    void Papyrus::noteCastSpell(RE::StaticFunctionTag*, RE::Actor* argCaster, RE::SpellItem* argSpell, RE::Actor* argTarget,
        std::string argToken) {
        // The helper calls this immediately after Spell.Cast returns, before a later cast can be credited.
        // An unqualified call queues one hop. The return is not a witnessed cast, and Spell.Cast is not called again.
        if (ActorCondition::onMainThread()) {
            CastSpellExecute::get().note(argCaster, argSpell, argTarget, argToken);
            return;
        }
        const auto caster = proofForm(argCaster);
        const auto spell = proofForm(argSpell);
        const auto target = proofForm(argTarget);
        queueProofHop("noteCastSpell", [caster, spell, target, token = std::move(argToken)] {
            auto* resolvedCaster = admitProofForm<RE::Actor>(caster);
            auto* resolvedSpell = admitProofForm<RE::SpellItem>(spell);
            auto* resolvedTarget = admitProofForm<RE::Actor>(target);
            CastSpellExecute::get().note(resolvedCaster, resolvedSpell, resolvedTarget, token);
        });
    }

    void Papyrus::noteEquipGear(RE::StaticFunctionTag*, RE::Actor* argNpc, RE::TESForm* argItem, std::string argToken) {
        // The helper calls this immediately after EquipItem returns, before any later event can be credited.
        // An unqualified call queues one hop. The owner checks the worn stack, and EquipItem is not called again.
        if (ActorCondition::onMainThread()) {
            EquipGear::get().note(argNpc, argItem, argToken);
            return;
        }
        const auto actor = proofForm(argNpc);
        const auto item = proofForm(argItem);
        queueProofHop("noteEquipGear", [actor, item, token = std::move(argToken)] {
            auto* resolvedActor = admitProofForm<RE::Actor>(actor);
            auto* resolvedItem = admitProofForm<RE::TESForm>(item);
            EquipGear::get().note(resolvedActor, resolvedItem, token);
        });
    }

    void Papyrus::noteRemoveGear(RE::StaticFunctionTag*, RE::Actor* argNpc, RE::TESForm* argItem, std::string argToken) {
        // Only the inventory read after UnequipItem can prove removal. Hop to the game thread once if needed.
        if (ActorCondition::onMainThread()) {
            EquipGear::remover().note(argNpc, argItem, argToken);
            return;
        }
        const auto actor = proofForm(argNpc);
        const auto item = proofForm(argItem);
        queueProofHop("noteRemoveGear", [actor, item, token = std::move(argToken)] {
            auto* resolvedActor = admitProofForm<RE::Actor>(actor);
            auto* resolvedItem = admitProofForm<RE::TESForm>(item);
            EquipGear::remover().note(resolvedActor, resolvedItem, token);
        });
    }

    bool Papyrus::planApproach(RE::Actor* argNpc, RE::Actor* argTarget, const std::string& argToken, std::function<void()> argReturned) {
        // The helper issues the offset and returns; NpcPlanRpc measures arrival and clears it.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || !argTarget || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> returned{new CallReturned(std::move(argReturned))};
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), std::move(argTarget), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "PlanApproach", args, returned)) {
            spdlog::warn("papyrus_call_failed script={} function=PlanApproach", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::planWalkTo(RE::Actor* argNpc, RE::TESObjectREFR* argTarget, const std::string& argToken, std::function<void()> argReturned) {
        // The helper walks the NPC there and returns; NpcPlanRpc measures arrival.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || !argTarget || argToken.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> returned{new CallReturned(std::move(argReturned))};
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), std::move(argTarget), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "PlanWalkTo", args, returned)) {
            spdlog::warn("papyrus_call_failed script={} function=PlanWalkTo", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    bool Papyrus::planNoteGive(RE::Actor* argRecipient, RE::TESObjectBOOK* argNote, const std::string& argTitle) {
        // The helper places and hands over the named copy; NpcPlanRpc then looks for it in the recipient's inventory.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argRecipient || !argNote || argTitle.empty()) {
            return false;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argRecipient), std::move(argNote), RE::BSFixedString(argTitle));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "PlanNoteGive", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=PlanNoteGive", HELPERS_SCRIPT);
            return false;
        }
        return true;
    }

    void Papyrus::releaseOwnedApproach(RE::Actor* argNpc, const std::string& argToken) {
        // The helper clears only when beginApproachClear still accepts this token.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argNpc || argToken.empty()) {
            return;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(std::move(argNpc), RE::BSFixedString(argToken));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "ReleaseOwnedApproach", args, noResult)) {
            spdlog::warn("papyrus_call_failed script={} function=ReleaseOwnedApproach", HELPERS_SCRIPT);
        }
    }

    void Papyrus::captureSkyrimStats() {
        const auto epoch = LoadEpoch::ready();
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !LoadEpoch::sessionOf(epoch)) {
            return;
        }
        auto requestId = Uuid::random();
        {
            std::lock_guard lock(statsMutex);
            statsEpoch = epoch;
            statsRequestId = requestId;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
        auto* args = RE::MakeFunctionArguments(RE::BSFixedString(requestId));
        if (!vm->DispatchStaticCall(HELPERS_SCRIPT, "CaptureSkyrimStats", args, noResult)) {
            std::lock_guard lock(statsMutex);
            if (statsRequestId == requestId) {
                statsRequestId.clear();
            }
            spdlog::warn("skyrim_stats_capture_not_queued");
        }
    }

    void Papyrus::reportSkyrimStats(RE::StaticFunctionTag*, std::string argRequestId, std::vector<std::int32_t> argValues) {
        if (argValues.size() != SKYRIM_STAT_LABELS.size()) {
            return;
        }
        // Favorite spell and shout names require form lookup. The captured counters are plain values.
        auto report = [requestId = std::move(argRequestId), values = std::move(argValues)] {
            std::lock_guard lock(statsMutex);
            if (statsRequestId.empty() || requestId != statsRequestId) {
                return;
            }
            const auto session = LoadEpoch::sessionOf(statsEpoch);
            statsRequestId.clear();
            if (!session) {
                return;
            }
            nlohmann::json counters = nlohmann::json::object();
            for (std::size_t index = 0; index < values.size(); ++index) {
                const std::string_view label = SKYRIM_STAT_LABELS[index];
                if (label.starts_with("Favorite ")) {
                    counters[label] = favoriteStat(label, values[index]);
                } else {
                    if (values[index] < 0) {
                        return;
                    }
                    counters[label] = values[index];
                }
            }
            for (const auto* label : UNSOURCED_SKYRIM_STATS) {
                counters[label] = nullptr;
            }
            nlohmann::json body = {{"type", "skyrim.stats"}, {"playthrough_id", session->playthroughId},
                {"session_id", session->sessionId}, {"counters", std::move(counters)}};
            const bool queued = ApiClient::get().post("/api/v1/skyrim/stats", std::move(body), [](const ApiResponse& argResponse) {
                if (!argResponse.withdrawn && argResponse.status != 200 && argResponse.status != 404) {
                    spdlog::warn("skyrim_stats_report_failed status={}", argResponse.status);
                }
            }, statsEpoch);
            if (!queued) {
                spdlog::warn("skyrim_stats_report_not_queued");
            }
        };
        if (ActorCondition::onMainThread()) {
            report();
        } else {
            queueProofHop("reportSkyrimStats", std::move(report));
        }
    }

    // Registered with the game-thread flag, so the target is read where the NPC stands now.
    bool Papyrus::sendActionObservation(RE::StaticFunctionTag*, RE::Actor* argNpc, RE::Actor* argTarget, std::string argActionId) {
        return DialogueActions::get().sendObservation(argNpc, argTarget, argActionId);
    }

    bool Papyrus::requestActionDialogue(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argActionId) {
        return DialogueActions::get().requestDialogue(argNpc, argActionId);
    }

    void Papyrus::completeInspect(RE::StaticFunctionTag*, RE::Actor* argNpc, RE::Actor* argTarget,
        std::string argActionId, std::string argHelperToken) {
        // Keeps the observation read and its follow-up in one qualified context.
        DialogueActions::get().completeInspect(argNpc, argTarget, std::move(argActionId), std::move(argHelperToken));
    }

    bool Papyrus::notifyInspectFailed(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argActionId, std::string argHelperToken,
        std::string argReason) {
        // Forwards the helper's failure. DialogueActions checks the token before it removes the pending inspect.
        return DialogueActions::get().notifyInspectFailed(argNpc, argActionId, argHelperToken, argReason);
    }

    bool Papyrus::beginApproachIssue(RE::StaticFunctionTag*, RE::Actor* actor, RE::Actor* target, std::string token, std::string actionId) {
        // Check the feature's request and the shared slot immediately before the engine call.
        if (actionId == GiveGoldTo::ACTION || actionId == GiveItemTo::ACTION) {
            // Give item uses the gold helper, so that helper's action id also names an item walk.
            const bool current = GiveGoldTo::get().isCurrent(actor, token) || GiveItemTo::get().isCurrent(actor, token);
            return current && ActorApproach::beginIssue(actor, target, token);
        }
        if (actionId == TakeHeldItem::ACTION) {
            return TakeHeldItem::get().isCurrent(actor, token) && ActorApproach::beginIssue(actor, target, token);
        }
        if (actionId == NpcPlanRpc::WALK_ACTION) {
            // An NPC plan step: the slot granted to the step's token (purpose Plan) is the whole check.
            return ActorApproach::beginIssue(actor, target, token);
        }
        const bool current = actionId.empty() ? ComeCloser::get().isCurrent(actor, token) :
            DialogueActions::get().isInspectCurrent(actor, actionId, token);
        return current && ActorApproach::beginIssue(actor, target, token);
    }

    bool Papyrus::noteApproachIssued(RE::StaticFunctionTag*, RE::Actor* argActor, std::string argToken) {
        // Marks the offset this token just issued so a later clear can prove it is ours.
        return ActorApproach::noteIssued(argActor, argToken);
    }

    bool Papyrus::approachOwned(RE::StaticFunctionTag*, RE::Actor* argActor, std::string argToken) {
        // The bounded wait stops when this token no longer owns the actor.
        return ActorApproach::owns(argActor, argToken);
    }

    bool Papyrus::beginApproachClear(RE::StaticFunctionTag*, RE::Actor* argActor, std::string argToken) {
        // True only for the token that still owns an offset on the current load and chain.
        return ActorApproach::beginClear(argActor, argToken);
    }

    void Papyrus::finishApproachClear(RE::StaticFunctionTag*, RE::Actor* argActor, std::string argToken) {
        // The script calls this immediately after ClearKeepOffsetFromActor and EvaluatePackage.
        ActorApproach::finishClear(argActor, argToken);
    }

    void Papyrus::notifyComeCloser(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argToken, std::string argReason) {
        // Arrival is decided from the distance read in ComeCloser, not from this string alone.
        runActorCallback(argNpc, [token = std::move(argToken), reason = std::move(argReason)](RE::Actor* actor, bool changed) {
            ComeCloser::get().onResult(actor, token, changed ? "actors_unavailable" : reason);
        });
    }

    void Papyrus::notifyCombatAction(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argToken, std::string argReason) {
        // The receipt is decided by CombatActions from the token it issued. A changed actor reports no outcome.
        runActorCallback(argNpc, [token = std::move(argToken), reason = std::move(argReason)](RE::Actor* actor, bool) {
            CombatActions::get().onHelperResult(actor, token, reason);
        });
    }

    void Papyrus::notifyVampireFeed(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argToken, std::string argReason) {
        // The receipt is decided by VampireFeed from the token it issued. A changed actor reports no outcome.
        runActorCallback(argNpc, [token = std::move(argToken), reason = std::move(argReason)](RE::Actor* actor, bool) {
            VampireFeed::get().onHelperResult(actor, token, reason);
        });
    }

    bool Papyrus::comeCloserCurrent(RE::StaticFunctionTag*, RE::Actor* actor, std::string token) {
        // Rechecks the bound walk without changing the movement slot.
        return ComeCloser::get().isCurrent(actor, token);
    }

    void Papyrus::notifyGiveGold(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argToken, std::string argReason) {
        // Arrival is decided from the distance read by the walk that owns this token.
        runActorCallback(argNpc, [token = std::move(argToken), reason = std::move(argReason)](RE::Actor* actor, bool changed) {
            const auto outcomeReason = changed ? "actors_unavailable" : reason;
            if (GiveItemTo::get().ownsWalk(token)) {
                GiveItemTo::get().onResult(actor, token, outcomeReason);
            } else {
                GiveGoldTo::get().onResult(actor, token, outcomeReason);
            }
        });
    }

    bool Papyrus::letterCourierCurrent(RE::StaticFunctionTag*, std::string argToken) {
        // Reads the trip under its own lock; no engine object is touched.
        return BglLetterCourier::get().isWalking(argToken);
    }

    void Papyrus::letterCourierArrived(RE::StaticFunctionTag*, RE::Actor* argCourier, std::string argToken) {
        // The gold moves on the game thread; a courier that changed identity on the way is not charged into.
        runActorCallback(argCourier, [token = std::move(argToken)](RE::Actor* actor, bool changed) {
            if (changed || !BglLetterCourier::get().onArrived(actor, token)) {
                BglLetterCourier::get().onFailed(token, "courier_changed");
            }
        });
    }

    void Papyrus::letterCourierFailed(RE::StaticFunctionTag*, std::string argToken, std::string argReason) {
        // Marks the trip under its lock; the server then sends the letters without the fee.
        BglLetterCourier::get().onFailed(argToken, argReason);
    }

    void Papyrus::letterNoteHandedOff(RE::StaticFunctionTag*, std::string argToken) {
        // Marks the letter under its lock; no engine object is touched.
        BglLetterNotes::get().onHandedOff(argToken);
    }

    void Papyrus::letterNoteFailed(RE::StaticFunctionTag*, std::string argToken, std::string argReason) {
        // Marks the letter under its lock, so the server's next queue call places the note again.
        BglLetterNotes::get().onHandOffFailed(argToken, argReason);
    }

    bool Papyrus::giveGoldCurrent(RE::StaticFunctionTag*, RE::Actor* actor, std::string token) {
        // Rechecks the bound gift walk without changing the movement slot. An item walk uses the same helper.
        return GiveGoldTo::get().isCurrent(actor, token) || GiveItemTo::get().isCurrent(actor, token);
    }

    void Papyrus::notifyTakeHeldItem(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argToken, std::string argReason) {
        // "arrived" only means the animation played. TakeHeldItem measures again before the item moves.
        runActorCallback(argNpc, [token = std::move(argToken), reason = std::move(argReason)](RE::Actor* actor, bool changed) {
            TakeHeldItem::get().onResult(actor, token, changed ? "actors_unavailable" : reason);
        });
    }

    bool Papyrus::takeHeldItemCurrent(RE::StaticFunctionTag*, RE::Actor* actor, std::string token) {
        // Rechecks the bound take without changing the movement slot.
        return TakeHeldItem::get().isCurrent(actor, token);
    }

    void Papyrus::notifyPickUpItem(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argToken, std::string argReason) {
        // "arrived" only means the walk ended and the animation played. PickUpItem measures again before the item moves.
        runActorCallback(argNpc, [token = std::move(argToken), reason = std::move(argReason)](RE::Actor* actor, bool changed) {
            PickUpItem::get().onResult(actor, token, changed ? "actors_unavailable" : reason);
        });
    }

    bool Papyrus::pickUpItemCurrent(RE::StaticFunctionTag*, RE::Actor* actor, std::string token) {
        // Rechecks the bound pick-up. It holds no movement slot.
        return PickUpItem::get().isCurrent(actor, token);
    }

    bool Papyrus::inspectApproachCurrent(RE::StaticFunctionTag*, RE::Actor* actor, std::string actionId, std::string token) {
        // A superseded helper may still release its own offset but cannot keep walking.
        return DialogueActions::get().isInspectCurrent(actor, actionId, token);
    }

    // The version the current connection's server reported in its health answer; "unknown" while
    // offline, before the answer, or when the server is older or answered something invalid.
    std::string Papyrus::getChimServerVersion(RE::StaticFunctionTag*) {
        return ServerHandshake::get().serverVersion();
    }

    // Config is loaded before the virtual machine exists and never written afterwards, so any thread
    // may read it; keys are read from Config::key, whose codes are atomics. The allowlist keeps the MCM
    // from reaching anything else.
    float Papyrus::getConfigNumber(RE::StaticFunctionTag*, std::string argSetting) {
        if (const auto saved = savedNumbers.find(argSetting)) {
            return *saved;
        }
        return readSetting(NUMBER_SETTINGS, argSetting, UNKNOWN_SETTING_NUMBER, "number");
    }

    bool Papyrus::getConfigFlag(RE::StaticFunctionTag*, std::string argSetting) {
        if (const auto saved = savedFlags.find(argSetting)) {
            return *saved;
        }
        return readSetting(FLAG_SETTINGS, argSetting, false, "flag");
    }

    // Game thread (registered without tasklets). The input sinks read Config::key on every event batch, so
    // the new key works at once. Push-to-talk and open mic start their workers only when a key is set at
    // load, so binding one of them for the first time starts its worker and the player update's voice polling here.
    std::int32_t Papyrus::setConfigKey(RE::StaticFunctionTag*, std::string argSetting, std::int32_t argKeyCode) {
        const auto key = chim::Config::hotkeyNamed(argSetting);
        if (!key) {
            spdlog::warn("papyrus_config_write_refused kind=key setting={} reason=not_allowlisted", argSetting);
            return -1;
        }
        // SkyUI reports an unmapped key as -1.
        const auto code = argKeyCode < 0 ? 0u : static_cast<std::uint32_t>(argKeyCode);
        const auto change = chim::Config::setKey(*key, code);
        if (!change.applied) {
            return -1;
        }
        if (code != 0 && change.previous == 0) {
            if (*key == chim::Hotkey::PushToTalk) {
                if (chim::PushToTalk::get().start(chim::OpenMic::get().installed())) {
                    chim::GameEvents::enableVoicePolling();
                }
            } else if (*key == chim::Hotkey::OpenMic && !chim::OpenMic::get().installed() && chim::OpenMic::get().start()) {
                if (chim::PushToTalk::get().start(true)) {
                    chim::GameEvents::enableVoicePolling();
                }
                chim::OpenMic::get().refreshSettings("mcm_key_bound");
            }
        }
        return change.saved ? 1 : 0;
    }

    std::int32_t Papyrus::getConfigKeyDefault(RE::StaticFunctionTag*, std::string argSetting) {
        const auto key = chim::Config::hotkeyNamed(argSetting);
        if (!key) {
            spdlog::warn("papyrus_config_read_refused kind=key_default setting={}", argSetting);
            return -1;
        }
        return static_cast<std::int32_t>(chim::Config::defaultKey(*key));
    }

    // Writes one allowlisted on/off setting to chim.ini. Automatic portraits and background subtitles apply immediately.
    bool Papyrus::setConfigFlag(RE::StaticFunctionTag*, std::string argSetting, bool argValue) {
        const auto found = std::ranges::find_if(FLAG_SETTINGS, [&argSetting](const auto& argEntry) { return sameName(argEntry.name, argSetting); });
        if (found == std::end(FLAG_SETTINGS)) {
            spdlog::warn("papyrus_config_write_refused kind=flag setting={} reason=not_allowlisted", argSetting);
            return false;
        }
        const auto name = found->name;
        if (!writeSetting(name, argValue ? "1" : "0")) {
            return false;
        }
        savedFlags.store(name, argValue);
        const bool autoPortraits = sameName(name, "Vision.AutoPortraits");
        const bool backgroundSubtitles = sameName(name, "Dialogue.BackgroundSubtitles");
        const bool live = autoPortraits || backgroundSubtitles;
        if (autoPortraits) {
            AutoPortraits::get().setAutomatic(argValue);
        } else if (backgroundSubtitles) {
            chim::Config::setBackgroundSubtitlesEnabled(argValue);
            if (!argValue) {
                chim::Subtitles::clearBackground();
            }
        }
        spdlog::info("papyrus_config_flag_saved setting={} value={} applies={}", name, argValue, live ? "now" : "next_start");
        return true;
    }

    bool Papyrus::getConfigFlagDefault(RE::StaticFunctionTag*, std::string argSetting) {
        for (const auto& setting : FLAG_SETTINGS) {
            if (sameName(setting.name, argSetting)) {
                return setting.read(builtInConfig());
            }
        }
        spdlog::warn("papyrus_config_read_refused kind=flag_default setting={}", argSetting);
        return false;
    }

    // Saves one editable number to chim.ini for the next start. Config stays as loaded: worker threads
    // (speech, push-to-talk, registration) read it without a lock.
    std::int32_t Papyrus::setConfigNumber(RE::StaticFunctionTag*, std::string argSetting, float argValue) {
        const auto* setting = chim::Config::numberSetting(argSetting);
        if (!setting) {
            spdlog::warn("papyrus_config_write_refused kind=number setting={} reason=not_allowlisted", argSetting);
            return -1;
        }
        const auto value = chim::Config::checkedNumber(*setting, argValue);
        if (!value) {
            spdlog::warn("papyrus_config_write_refused kind=number setting={} value={} allowed={}..{} step={}", setting->name, argValue, setting->min,
                setting->max, setting->step);
            return -1;
        }
        if (!writeSetting(setting->name, chim::Config::numberText(*setting, *value))) {
            return 0;
        }
        savedNumbers.store(setting->name, *value);
        const bool uiScale = setting->name == "Menu.UiScale";
        if (uiScale) {
            chim::UiHost::applyUiScale();
        }
        const bool live = uiScale || argSetting == "Chat.ContextCorner" || argSetting == "Menu.InfoHudCorner";
        spdlog::info("papyrus_config_number_saved setting={} value={} applies={}", setting->name, *value, live ? "now" : "next_start");
        return 1;
    }

    float Papyrus::getConfigNumberDefault(RE::StaticFunctionTag*, std::string argSetting) {
        const auto* setting = chim::Config::numberSetting(argSetting);
        if (!setting) {
            spdlog::warn("papyrus_config_read_refused kind=number_default setting={}", argSetting);
            return UNKNOWN_SETTING_NUMBER;
        }
        for (const auto& readable : NUMBER_SETTINGS) {
            if (readable.name == setting->name) {
                return readable.read(builtInConfig());
            }
        }
        return UNKNOWN_SETTING_NUMBER;
    }

    std::string Papyrus::getConfigText(RE::StaticFunctionTag*, std::string argSetting) {
        if (const auto saved = savedTexts.find(argSetting)) {
            return *saved;
        }
        return readSetting(TEXT_SETTINGS, argSetting, std::string{}, "text");
    }

    // Save connection addresses for the next start.
    std::int32_t Papyrus::setConfigText(RE::StaticFunctionTag*, std::string argSetting, std::string argValue) {
        const auto value = trimmed(argValue);
        const bool apiUrl = sameName(argSetting, "Connection.ApiUrl");
        const bool socketUrl = sameName(argSetting, "Connection.SocketUrl");
        if (!apiUrl && !socketUrl) {
            spdlog::warn("papyrus_config_write_refused kind=text setting={} reason=not_allowlisted", argSetting);
            return -1;
        }
        // TLS is not built into chim.dll: the API client speaks plain http, the socket plain ws (an http
        // address is read as ws). An empty SocketUrl is made from ApiUrl again at the next start.
        const bool valid = apiUrl ? chim::Config::validServerUrl(value, {"http"})
                                  : value.empty() || chim::Config::validServerUrl(value, {"http", "ws"});
        if (!valid) {
            const bool secure = chim::Config::validServerUrl(value, {"https", "wss"});
            spdlog::warn("papyrus_config_write_refused kind=text setting={} reason={}", apiUrl ? "Connection.ApiUrl" : "Connection.SocketUrl",
                secure ? "tls_not_supported" : "invalid_address");
            return secure ? -2 : -1;
        }
        const std::string_view name = apiUrl ? "Connection.ApiUrl" : "Connection.SocketUrl";
        if (!writeSetting(name, value)) {
            return 0;
        }
        savedTexts.store(name, value);
        spdlog::info("papyrus_config_text_saved setting={} transport={} applies=next_start", name, value.empty() ? std::string_view("from_api_url") : Log::transport(value));
        return 1;
    }

    std::string Papyrus::getConfigTextDefault(RE::StaticFunctionTag*, std::string argSetting) {
        if (sameName(argSetting, "Connection.ApiUrl")) {
            return builtInConfig().apiUrl;
        }
        if (sameName(argSetting, "Connection.SocketUrl")) {
            // Empty: made from ApiUrl.
            return {};
        }
        spdlog::warn("papyrus_config_read_refused kind=text_default setting={}", argSetting);
        return {};
    }

    // Version from the plugin declaration as players see it ("4.0.0"); the startup log keeps the commit.
    std::string Papyrus::getChimVersion(RE::StaticFunctionTag*) {
        const auto* plugin = SKSE::PluginDeclaration::GetSingleton();
        if (!plugin) {
            return "unknown";
        }
        const auto version = plugin->GetVersion();
        return std::format("{}.{}.{}", version.major(), version.minor(), version.patch());
    }

    // The client ID is set only once the server's welcome arrived on the open socket and is cleared
    // when the link drops, so it is the plugin's own signal of a live connection.
    bool Papyrus::isServerConnected(RE::StaticFunctionTag*) {
        return !ServerSocket::get().clientId().empty();
    }

    // The same module lookup PrismaUI's API header and FacialAnimation make before using those mods.
    bool Papyrus::isDependencyLoaded(RE::StaticFunctionTag*, std::string argDependency) {
        if (sameName(argDependency, "VR")) {
            return chim::Config::get().vr;
        }
        for (const auto& dependency : DEPENDENCIES) {
            if (sameName(dependency.name, argDependency)) {
                return GetModuleHandleA(dependency.moduleName) != nullptr;
            }
        }
        spdlog::warn("papyrus_dependency_check_refused dependency={}", argDependency);
        return false;
    }

    std::string Papyrus::startInitialize(RE::StaticFunctionTag*) {
        // The shared run handles repeat presses and notifies the player when it ends.
        auto& initialize = InitializeChim::get();
        initialize.start();
        return initialize.getProgress().message;
    }

    std::string Papyrus::startVoiceExport(RE::StaticFunctionTag*) {
        // The shared exporter handles repeat clicks and notifies the player when uploads finish.
        auto& voiceExport = VoiceExport::get();
        voiceExport.start();
        return voiceExport.getProgress().message;
    }

    std::int32_t Papyrus::startFactionExport(RE::StaticFunctionTag*) {
        auto& factionExport = FactionExport::get();
        factionExport.start();
        const auto& progress = factionExport.getProgress();
        return progress.running ? static_cast<std::int32_t>(progress.total) : 0;
    }

    std::vector<std::int32_t> Papyrus::getFactionExportProgress(RE::StaticFunctionTag*) {
        const auto& progress = FactionExport::get().getProgress();
        const auto  count = [](std::size_t argValue) { return static_cast<std::int32_t>(std::min<std::size_t>(argValue, INT32_MAX)); };
        return {progress.running ? 1 : 0, count(progress.total), count(progress.sent), count(progress.stored), count(progress.refused),
            progress.succeeded ? 1 : 0};
    }

    std::string Papyrus::getFactionExportMessage(RE::StaticFunctionTag*) {
        return FactionExport::get().getProgress().message;
    }
    // Checks everything the mod can get wrong here, so a bad call is logged at its source; the server
    // checks the payload against the plugin's declaration. The actors are read again on the game thread.
    bool Papyrus::sendContextEvent(RE::StaticFunctionTag*, std::string argEventType, std::vector<RE::Actor*> argActors,
        std::vector<std::string> argRoles, std::string argPayloadJson) {
        static const std::regex EVENT_TYPE(R"(^plugin\.[a-z0-9]+(-[a-z0-9]+)*\.[a-z][a-z0-9_]{0,31}$)");
        static const std::regex ROLE(R"(^[a-z][a-z0-9_]{0,31}$)");
        // Papyrus may hand back a string in another case, so names are lowered first (game-api.md, "Value rules").
        argEventType = Text::folded(argEventType);
        for (auto& role : argRoles) {
            role = Text::folded(role);
        }
        if (argEventType.size() > 128 || !std::regex_match(argEventType, EVENT_TYPE)) {
            spdlog::warn("papyrus_context_event_refused event_type={} reason=event_type", argEventType.substr(0, 128));
            return false;
        }
        if (argActors.size() != argRoles.size() || argActors.size() > MAX_EVENT_ACTORS) {
            spdlog::warn("papyrus_context_event_refused event_type={} reason=actors actors={} roles={}", argEventType, argActors.size(),
                argRoles.size());
            return false;
        }
        for (const auto& role : argRoles) {
            if (!std::regex_match(role, ROLE)) {
                spdlog::warn("papyrus_context_event_refused event_type={} reason=role", argEventType);
                return false;
            }
        }
        if (argPayloadJson.size() > MAX_EVENT_PAYLOAD_BYTES) {
            spdlog::warn("papyrus_context_event_refused event_type={} reason=payload_size bytes={}", argEventType, argPayloadJson.size());
            return false;
        }
        auto payload = nlohmann::json::parse(papyrusJson(argPayloadJson), nullptr, false);
        if (payload.is_discarded() || !payload.is_object()) {
            spdlog::warn("papyrus_context_event_refused event_type={} reason=payload_not_object", argEventType);
            return false;
        }
        payload = lowercaseKeys(std::move(payload));
        const auto epoch = LoadEpoch::ready();
        if (!LoadEpoch::isReady(epoch)) {
            spdlog::info("papyrus_context_event_refused event_type={} reason=load_not_ready", argEventType);
            return false;
        }
        // Form IDs and pointer identities only; no actor is dereferenced on the game thread unless it is
        // still the same object.
        std::vector<std::pair<ProofForm, std::string>> named;
        named.reserve(argActors.size());
        for (std::size_t index = 0; index < argActors.size(); ++index) {
            named.emplace_back(proofForm(argActors[index]), std::move(argRoles[index]));
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::warn("papyrus_context_event_refused event_type={} reason=no_task_interface", argEventType);
            return false;
        }
        GameTask::add(tasks, [epoch, type = std::move(argEventType), named = std::move(named), payload = std::move(payload)]() mutable {
            if (!LoadEpoch::isReady(epoch)) {
                spdlog::info("papyrus_context_event_dropped event_type={} reason=load_changed", type);
                return;
            }
            std::vector<std::pair<RE::Actor*, std::string>> characters;
            characters.reserve(named.size());
            for (auto& [form, role] : named) {
                if (auto* actor = admitProofForm<RE::Actor>(form)) {
                    characters.emplace_back(actor, std::move(role));
                }
            }
            ContextEvents::sendExternal(type, characters, std::move(payload));
        });
        return true;
    }

    nlohmann::json Papyrus::parsePapyrusJson(const std::string& argJson) {
        auto parsed = nlohmann::json::parse(papyrusJson(argJson), nullptr, false);
        return parsed.is_discarded() ? parsed : lowercaseKeys(std::move(parsed));
    }

    bool Papyrus::requestTurn(RE::StaticFunctionTag*, RE::Actor* argSpeaker, std::string argEventType, std::string argDetailsJson, bool argInCombat) {
        // The turn's result goes to the mod event and, when the game ends it itself, to the server.
        PluginTurnOptions options;
        options.inCombat = argInCombat;
        return queuePluginTurn(std::move(argEventType), argSpeaker, std::move(argDetailsJson), std::move(options));
    }

    bool Papyrus::queuePluginTurn(std::string argEventType, RE::Actor* argSpeaker, std::string argDetailsJson, PluginTurnOptions argOptions) {
        static const std::regex EVENT_TYPE(R"(^plugin\.[a-z0-9]+(-[a-z0-9]+)*\.[a-z][a-z0-9_]{0,31}$)");
        argEventType = Text::folded(argEventType);
        if (argEventType.size() > 128 || !std::regex_match(argEventType, EVENT_TYPE)) {
            spdlog::warn("papyrus_plugin_turn_refused event_type={} reason=event_type", argEventType.substr(0, 128));
            return false;
        }
        if (!argSpeaker || argSpeaker->IsPlayerRef()) {
            spdlog::warn("papyrus_plugin_turn_refused event_type={} reason=speaker", argEventType);
            return false;
        }
        if (argDetailsJson.size() > MAX_TURN_DETAILS_BYTES) {
            spdlog::warn("papyrus_plugin_turn_refused event_type={} reason=details_size bytes={}", argEventType, argDetailsJson.size());
            return false;
        }
        auto details = argDetailsJson.empty() ? nlohmann::json::object() : nlohmann::json::parse(papyrusJson(argDetailsJson), nullptr, false);
        if (details.is_discarded() || !details.is_object()) {
            spdlog::warn("papyrus_plugin_turn_refused event_type={} reason=details_not_object", argEventType);
            return false;
        }
        details = lowercaseKeys(std::move(details));
        const auto epoch = LoadEpoch::ready();
        const auto session = LoadEpoch::sessionOf(epoch);
        if (!session) {
            spdlog::info("papyrus_plugin_turn_refused event_type={} reason=load_not_ready", argEventType);
            return false;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::warn("papyrus_plugin_turn_refused event_type={} reason=no_task_interface", argEventType);
            return false;
        }
        GameTask::add(tasks, [session = *session, type = std::move(argEventType), form = proofForm(argSpeaker), details = std::move(details),
                                 options = std::move(argOptions), speakerId = argSpeaker->GetFormID()]() mutable {
            auto* speaker = admitProofForm<RE::Actor>(form);
            if (!speaker) {
                DialogueRequests::skipPluginTurn(session, speakerId, type, options, "speaker_gone");
                return;
            }
            DialogueRequests::requestPluginTurn(session, speaker, type, std::move(details), std::move(options));
        });
        return true;
    }

    void Papyrus::setMouthBusy(RE::StaticFunctionTag*, RE::Actor* argNpc, bool argBusy) {
        if (!argNpc) {
            return;
        }
        MouthBusy::set(argNpc->GetFormID(), argBusy);
        NpcOverrides::get().reportMouth(argNpc->GetFormID(), argBusy);
    }

    bool Papyrus::isMouthBusy(RE::StaticFunctionTag*, RE::Actor* argNpc) {
        return argNpc && MouthBusy::isBusy(argNpc->GetFormID());
    }

    void Papyrus::setAnimationBusy(RE::StaticFunctionTag*, RE::Actor* argNpc, bool argBusy) {
        if (!argNpc) {
            return;
        }
        ActorLocks::set(ActorLocks::Kind::Animation, argNpc->GetFormID(), argBusy);
    }

    bool Papyrus::isAnimationBusy(RE::StaticFunctionTag*, RE::Actor* argNpc) {
        return argNpc && ActorLocks::isLocked(ActorLocks::Kind::Animation, argNpc->GetFormID());
    }

    void Papyrus::setLocked(RE::StaticFunctionTag*, RE::Actor* argNpc, bool argLocked) {
        if (!argNpc || argNpc->IsPlayerRef()) {
            spdlog::warn("actor_lock_refused kind=speech reason=actor");
            return;
        }
        ActorLocks::set(ActorLocks::Kind::Speech, argNpc->GetFormID(), argLocked);
        NpcOverrides::get().reportLock(argNpc->GetFormID(), argLocked);
    }

    bool Papyrus::isLocked(RE::StaticFunctionTag*, RE::Actor* argNpc) {
        return argNpc && ActorLocks::isLocked(ActorLocks::Kind::Speech, argNpc->GetFormID());
    }

    bool Papyrus::headTrackingCurrent(RE::StaticFunctionTag*, RE::Actor* argNpc, std::int32_t argToken) {
        // Only the FormID is read, so any VM thread may ask.
        return argNpc && HeadTracking::isCurrent(argNpc->GetFormID(), argToken);
    }
}
