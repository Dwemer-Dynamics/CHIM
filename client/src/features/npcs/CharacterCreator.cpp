// Places an authored NPC once per save. A repeated request only retries registration.
#include "features/npcs/CharacterCreator.h"
#include "features/npcs/CharacterAssets.h"
#include "features/npcs/FaceSlots.h"
#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "ui/MasterMenuView.h"
#include "features/bgl/BglDrive.h"
#include "features/npcs/NpcRegistration.h"
#include "features/references/ReferenceResolver.h"
#include "features/rpc/RpcDispatcher.h"
#include "skyrim/PluginForms.h"

#include <algorithm>
#include <map>
#include <set>

namespace chim {
    namespace {
        using Json = nlohmann::json;
        constexpr std::size_t LIMIT = 512;
        constexpr RE::FormID FIRST_BASE = 0x900;
        constexpr RE::FormID ITEM_LIST = 0x8B4;
        struct Placement {
            RE::FormID ref;
            bool complete;
        };
        std::map<std::string, Placement> placements;
        bool invalidSave = false;
        // The one-use spawn ticket a narrator_spawn_npc Allow granted, and until when it counts. Game thread only.
        std::string narratorTicket;
        std::chrono::steady_clock::time_point narratorDeadline{};

        // Only this game's installed CSV records can extend the compiled vanilla list.
        std::map<std::string, RE::FormID> customForms;
        std::map<std::string, RE::FormID> customBases;
        Json assetCatalog;

        // Titles mirror the picker. Refuse world objects, actors, leveled lists and other technical records.
        const char* itemKind(RE::FormType type) {
            switch (type) {
                case RE::FormType::Armor: return "Apparel";
                case RE::FormType::Misc: return "Goods";
                case RE::FormType::AlchemyItem: return "Food & potions";
                case RE::FormType::Ingredient: return "Ingredients";
                case RE::FormType::SoulGem: return "Soul gems";
                case RE::FormType::Book: return "Books";
                case RE::FormType::Scroll: return "Scrolls";
                case RE::FormType::Weapon: return "Weapons";
                case RE::FormType::Ammo: return "Ammunition";
                default: return nullptr;
            }
        }

        // Quest protection can belong to an alias rather than to the object itself.
        std::set<RE::FormID> questObjects(RE::TESDataHandler& data) {
            std::set<RE::FormID> objects;
            for (auto* quest : data.GetFormArray<RE::TESQuest>()) {
                if (!quest) {
                    continue;
                }
                for (auto* alias : quest->aliases) {
                    if (!alias || alias->GetVMTypeID() != RE::BGSRefAlias::VMTYPEID || !alias->IsQuestObject()) {
                        continue;
                    }
                    auto* ref = static_cast<RE::BGSRefAlias*>(alias);
                    if (ref->fillType == RE::BGSBaseAlias::FILL_TYPE::kCreated && ref->fillData.created.object) {
                        objects.insert(ref->fillData.created.object->GetFormID());
                    }
                    if (auto* placed = ref->GetReference(); placed && placed->GetBaseObject()) {
                        objects.insert(placed->GetBaseObject()->GetFormID());
                    }
                }
            }
            return objects;
        }

        // A null reason means the item passed the shared discovery, outfit and placement checks.
        const char* itemRejection(RE::TESBoundObject* object, const std::set<RE::FormID>& blocked) {
            if (!object || object->IsDeleted()) {
                return "Missing or deleted record";
            }
            if (!itemKind(object->GetFormType()) || !object->GetPlayable() || !std::isfinite(object->GetWeight())) {
                return "Unsupported or non-playable item";
            }
            if (blocked.contains(object->GetFormID())) {
                return "Quest object";
            }
            if (auto* armor = object->As<RE::TESObjectARMO>(); armor && !armor->GetSlotMask().underlying()) {
                return "No equipment slot";
            }
            // A Papyrus handle alone does not establish that a script is attached to the base.
            auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
            auto* policy = vm ? vm->GetObjectHandlePolicy() : nullptr;
            if (!policy) {
                return "Script check unavailable";
            }
            const auto handle = policy->GetHandleForObject(object->GetFormType(), object);
            if (handle != policy->EmptyHandle()) {
                // Papyrus binds a form to the type a script was handed it as (Form, Armor...), for example in an equip
                // event. Those are the form's own type or its parents; a script attached to the record extends them.
                RE::BSTSmartPointer<RE::BSScript::ObjectTypeInfo> nativeType;
                vm->GetScriptObjectTypeNoLoad(static_cast<RE::VMTypeID>(object->GetFormType()), nativeType);
                std::set<std::string> ownTypes;
                for (const auto* type = nativeType.get(); type; type = type->GetParent()) {
                    ownTypes.insert(Text::folded(type->GetName()));
                }
                std::string script;
                {
                    RE::BSSpinLockGuard lock(vm->attachedScriptsLock);
                    if (const auto found = vm->attachedScripts.find(handle); found != vm->attachedScripts.end()) {
                        for (const auto& attached : found->second) {
                            const auto* type = attached ? attached->GetTypeInfo() : nullptr;
                            if (!type || !ownTypes.contains(Text::folded(type->GetName()))) {
                                script = type ? type->GetName() : "unknown";
                                break;
                            }
                        }
                    }
                }
                if (!script.empty()) {
                    spdlog::info("creator_item_script form={:08X} script={}", object->GetFormID(), script);
                    return "Attached script";
                }
            }
            const auto label = Text::folded(Text::from(object->GetName()));
            const auto editor = Text::folded(Text::from(object->GetFormEditorID()));
            const auto technical = editor + " " + label;
            for (const auto* term : {"quest", "dummy", "unused", "unplayable", "nonplayable", "invisible", "playeronly", "debug"}) {
                if (technical.contains(term)) {
                    return "Technical record";
                }
            }
            if (label.empty() || editor.starts_with("test") || label.starts_with("test ") ||
                label.find_first_of("\r\n\t") != std::string::npos || editor.find_first_of("\r\n\t") != std::string::npos) {
                return "Missing or technical name";
            }
            return nullptr;
        }

        std::map<std::string, RE::FormID> describedForms;
        std::optional<std::set<RE::FormID>> blockedItems;
        // Mod armour found once per process: the load order cannot change while the game runs.
        std::map<std::string, RE::FormID> detectedForms;
        std::optional<Json> detectedCatalog;
        constexpr std::size_t MAX_DETECTED_ITEMS = 16384;
        constexpr std::size_t MAX_DETECTED_OUTFITS = 4096;

        // "plugin.esp:00ABCD" with the plugin folded, or empty when the form does not resolve back to itself.
        std::string stableKey(RE::TESDataHandler& data, RE::TESForm* form) {
            const auto plugin = Text::folded(ReferenceResolver::owningPlugin(form->GetFormID()));
            const auto local = ReferenceResolver::localFormId(form->GetFormID());
            if (plugin.empty() || !local || PluginForms::lookup(data, local, plugin) != form) {
                return {};
            }
            return std::format("{}:{:06X}", plugin, local);
        }

        // A piece someone can wear: an addon for a playable race with a model for either sex.
        bool wearable(const RE::TESObjectARMO& armor) {
            for (const auto* addon : armor.armorAddons) {
                if (!addon) {
                    continue;
                }
                bool playable = addon->race && addon->race->GetPlayable();
                for (const auto* race : addon->additionalRaces) {
                    playable = playable || (race && race->GetPlayable());
                }
                const auto* male = addon->bipedModels[RE::SEXES::kMale].GetModel();
                const auto* female = addon->bipedModels[RE::SEXES::kFemale].GetModel();
                if (playable && ((male && *male) || (female && *female))) {
                    return true;
                }
            }
            return false;
        }

        // An outfit entry's armour: the piece itself, or the first armour a leveled list can give (four levels deep).
        RE::TESObjectARMO* firstArmor(RE::TESForm* form, int depth) {
            if (!form || depth > 4) {
                return nullptr;
            }
            if (auto* armor = form->As<RE::TESObjectARMO>()) {
                return armor;
            }
            auto* list = form->As<RE::TESLevItem>();
            if (!list) {
                return nullptr;
            }
            for (const auto& entry : list->entries) {
                if (auto* armor = firstArmor(entry.form, depth + 1)) {
                    return armor;
                }
            }
            return nullptr;
        }

        // Scan every armour and outfit beyond Skyrim.esm and CHIM.esp with the pack rules: playable, named, not a quest
        // or scripted item, not a skin, worn by a playable race, and outfits without overlapping slots.
        Json detectInstalled(RE::TESDataHandler& data, RE::BGSListForm& vanilla) {
            if (!blockedItems) {
                blockedItems = questObjects(data);
            }
            std::set<RE::FormID> skins;
            for (const auto* race : data.GetFormArray<RE::TESRace>()) {
                if (race && race->skin) {
                    skins.insert(race->skin->GetFormID());
                }
            }
            for (const auto* npc : data.GetFormArray<RE::TESNPC>()) {
                if (npc && npc->skin) {
                    skins.insert(npc->skin->GetFormID());
                }
            }
            const auto modded = [](const std::string& key) {
                return !key.empty() && !key.starts_with("skyrim.esm:") && !key.starts_with("chim.esp:");
            };
            Json items = Json::object();
            Json outfits = Json::object();
            std::size_t skipped = 0;
            for (auto* armor : data.GetFormArray<RE::TESObjectARMO>()) {
                if (!armor || skins.contains(armor->GetFormID()) || itemRejection(armor, *blockedItems) || !wearable(*armor)) {
                    continue;
                }
                const auto key = stableKey(data, armor);
                if (!modded(key)) {
                    continue;
                }
                if (items.size() >= MAX_DETECTED_ITEMS) {
                    ++skipped;
                    continue;
                }
                items[key] = Json::array({Text::limit(Text::from(armor->GetName()), 120), itemKind(armor->GetFormType()),
                    armor->GetSlotMask().underlying(), armor->GetWeight(), armor->GetGoldValue(),
                    Text::limit(Text::from(armor->GetFormEditorID()), 128), "", "Items"});
                detectedForms[key] = armor->GetFormID();
            }
            constexpr auto BODY = std::to_underlying(RE::BGSBipedObjectForm::BipedObjectSlot::kBody);
            for (auto* outfit : data.GetFormArray<RE::BGSOutfit>()) {
                const auto key = outfit ? stableKey(data, outfit) : std::string{};
                if (!modded(key) || outfit->outfitItems.empty() || outfit->outfitItems.size() > 32) {
                    continue;
                }
                Json pieces = Json::array();
                std::uint32_t slots = 0;
                std::string mainName;
                for (auto* entry : outfit->outfitItems) {
                    auto* armor = firstArmor(entry, 0);
                    const std::uint32_t mask = armor ? armor->GetSlotMask().underlying() : 0;
                    if (!mask || (slots & mask)) {
                        continue;
                    }
                    // Vanilla pieces keep their bare Skyrim.esm key and must be in CHIM's list, as for placement.
                    auto piece = stableKey(data, armor);
                    if (piece.starts_with("skyrim.esm:") && vanilla.HasForm(armor) && !itemRejection(armor, *blockedItems)) {
                        piece = piece.substr(11);
                    } else if (!detectedForms.contains(piece)) {
                        continue;
                    }
                    slots |= mask;
                    pieces.push_back(piece);
                    if (mainName.empty() || (mask & BODY)) {
                        mainName = Text::from(armor->GetName());
                    }
                }
                if (pieces.empty()) {
                    continue;
                }
                if (outfits.size() >= MAX_DETECTED_OUTFITS) {
                    ++skipped;
                    continue;
                }
                // Outfits have no display name; without editor IDs the main piece names the set.
                auto name = Text::from(outfit->GetFormEditorID());
                if (name.empty()) {
                    name = Text::folded(mainName).ends_with("outfit") ? mainName : mainName + " outfit";
                }
                const auto plugin = key.substr(0, key.find(':'));
                outfits[key] = Json::array({Text::limit(name, 120), std::move(pieces), Text::limit(plugin, 120)});
            }
            spdlog::info("creator_detected items={} outfits={} skipped={}", items.size(), outfits.size(), skipped);
            // Mod text is not always UTF-8; the server takes it only as valid JSON text.
            const Json result{{"items", std::move(items)}, {"outfits", std::move(outfits)}, {"skipped", skipped}};
            return Json::parse(result.dump(-1, ' ', false, Json::error_handler_t::replace));
        }

        // Resolve a bounded batch against this opening's winning forms. No actor or inventory mutation.
        RpcOutcome resolveItems(const Json& params) {
            const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
            auto* data = RE::TESDataHandler::GetSingleton();
            if (!data || !session || !params.is_object() || !assetCatalog.contains("itemScan") ||
                params.value("session_id", "") != session->sessionId || params.value("playthrough_id", "") != session->playthroughId ||
                params.value("scan", "") != assetCatalog.at("itemScan").get_ref<const std::string&>() || !params.contains("keys") ||
                !params["keys"].is_array() || params["keys"].size() > 512) {
                return RpcOutcome::failure("bad_params", "Reopen the character creator.");
            }
            if (!blockedItems) {
                blockedItems = questObjects(*data);
            }
            Json items = Json::object();
            Json skipped = Json::object();
            for (const auto& entry : params["keys"]) {
                if (!entry.is_string() || describedForms.size() >= 8192) {
                    continue;
                }
                const auto& key = entry.get_ref<const std::string&>();
                const auto colon = key.find(':');
                if (colon < 5 || colon > 128 || key.size() != colon + 7 || customForms.contains(key)) {
                    continue;
                }
                const auto plugin = key.substr(0, colon);
                unsigned local = 0;
                const auto parsed = std::from_chars(key.data() + colon + 1, key.data() + key.size(), local, 16);
                const auto* file = PluginForms::loadedFile(*data, plugin);
                if (!file || plugin == "skyrim.esm" || plugin == "chim.esp" || !local || parsed.ec != std::errc{} ||
                    parsed.ptr != key.data() + key.size() || (file->GetCompileIndex() == 0xFE && local > 0xFFF)) {
                    skipped[key] = "Missing plugin or invalid local ID";
                    continue;
                }
                auto* form = PluginForms::lookup(*data, local, plugin);
                auto* object = form ? form->As<RE::TESBoundObject>() : nullptr;
                if (const auto* reason = itemRejection(object, *blockedItems)) {
                    skipped[key] = reason;
                    continue;
                }
                if (ReferenceResolver::localFormId(object->GetFormID()) != local ||
                    Text::folded(ReferenceResolver::owningPlugin(object->GetFormID())) != plugin) {
                    skipped[key] = "Wrong owning plugin or local ID";
                    continue;
                }
                auto* armor = object->As<RE::TESObjectARMO>();
                const auto mask = armor ? armor->GetSlotMask().underlying() : 0;
                items[key] = Json::array({Text::limit(Text::from(object->GetName()), 120), itemKind(object->GetFormType()),
                    mask, object->GetWeight(), object->GetGoldValue(), Text::limit(Text::from(object->GetFormEditorID()), 128),
                    "", "Items"});
                describedForms[key] = object->GetFormID();
            }
            return RpcOutcome::success({{"scan", assetCatalog["itemScan"]}, {"session_id", session->sessionId},
                {"playthrough_id", session->playthroughId}, {"items", std::move(items)}, {"skipped", std::move(skipped)}});
        }

        // Both dedicated bases and appearance donors must use a supported adult race.
        std::string adultRace(RE::TESNPC* npc) {
            if (!npc || !npc->race || npc->race->IsChildRace()) {
                return {};
            }
            static const std::map<std::string, std::string> races{
                {"NordRace", "Nord"}, {"ImperialRace", "Imperial"}, {"BretonRace", "Breton"}, {"RedguardRace", "Redguard"},
                {"HighElfRace", "Altmer"}, {"WoodElfRace", "Bosmer"}, {"DarkElfRace", "Dunmer"}, {"OrcRace", "Orc"},
                {"ArgonianRace", "Argonian"}, {"KhajiitRace", "Khajiit"}
            };
            const auto it = races.find(Text::from(npc->race->GetFormEditorID()));
            return it == races.end() ? "" : it->second;
        }

        // Only dedicated adult bases may be placed. Keep appearance inheritance separate from inventory and AI.
        std::string faceRace(RE::TESNPC* npc) {
            if (!npc || !npc->race || npc->IsUnique() || npc->Respawns() || npc->defaultOutfit || npc->sleepOutfit ||
                npc->numContainerObjects || (npc->UsesTemplate() && (npc->actorData.templateUseFlags.underlying() & 0x7FFF) != 1)) {
                return {};
            }
            return adultRace(npc);
        }

        FaceSlots faceSlots;
        FaceSlots::Assignments scannedFaces;
        std::array<bool, FaceSlots::COUNT> applied{};
        constexpr std::array MODES{"normal", "protected", "essential"};

        // Require a concrete adult appearance. Template chains and missing head data cannot be donors.
        std::string donorIdentity(RE::TESNPC* npc, const std::string& key) {
            const auto race = adultRace(npc);
            if (race.empty() || npc->IsDeleted() || npc->baseTemplateForm || npc->faceNPC ||
                !npc->headParts || npc->numHeadParts <= 0 || !npc->voiceType ||
                Text::folded(ReferenceResolver::owningPlugin(npc->GetFormID())) == "chim.esp") {
                throw std::invalid_argument("Expected a non-templated adult appearance donor");
            }
            return key + "|" + race + (npc->IsFemale() ? "|F" : "|M");
        }

        // Verify the actual winning record before modifying a CHIM-owned base.
        RE::TESNPC* slotBase(RE::TESDataHandler& data, unsigned local) {
            auto* base = PluginForms::lookup<RE::TESNPC>(data, local, "CHIM.esp");
            const auto mode = (local - FaceSlots::FIRST) % 3;
            if (!base || base->IsDeleted() || base->GetFile() != PluginForms::loadedFile(data, "CHIM.esp") ||
                faceRace(base).empty() || base->IsProtected() != (mode == 1) || base->IsEssential() != (mode == 2)) {
                throw std::invalid_argument("Install the matching CHIM face records without overrides");
            }
            return base;
        }

        // Resolve by owning plugin and local ID on every startup, never by a saved load-order index.
        void applyFace(RE::TESDataHandler& data, unsigned index) {
            if (applied[index]) {
                return;
            }
            const auto& value = faceSlots.saved[index];
            const auto key = value.substr(0, value.find('|'));
            const auto colon = key.find(':');
            unsigned local = 0;
            if (colon == std::string::npos || colon < 5 || key.size() != colon + 7) {
                throw std::invalid_argument("Invalid donor binding");
            }
            const auto plugin = key.substr(0, colon);
            const auto parsed = std::from_chars(key.data() + colon + 1, key.data() + key.size(), local, 16);
            const auto* file = PluginForms::loadedFile(data, plugin);
            if (!file || plugin == "skyrim.esm" || !local || parsed.ec != std::errc{} || parsed.ptr != key.data() + key.size() ||
                (file->GetCompileIndex() == 0xFE && local > 0xFFF)) {
                throw std::invalid_argument("Restore the original face plugin");
            }
            auto* donor = PluginForms::lookup<RE::TESNPC>(data, local, plugin);
            if (!donor || ReferenceResolver::localFormId(donor->GetFormID()) != local ||
                Text::folded(ReferenceResolver::owningPlugin(donor->GetFormID())) != plugin ||
                donorIdentity(donor, key) != value) {
                throw std::invalid_argument("Restore the original appearance donor");
            }
            std::array<RE::TESNPC*, 3> bases{};
            for (unsigned i = 0; i < bases.size(); ++i) {
                bases[i] = slotBase(data, FaceSlots::FIRST + index * 3 + i);
            }
            // Only the Traits entry is populated. No Copy(), inventory, packages or script inheritance.
            std::array<RE::TESActorBase*, 16> templates{donor};
            for (auto* base : bases) {
                base->baseTemplateForm = donor;
                base->actorData.templateUseFlags = RE::ACTOR_BASE_DATA::TEMPLATE_USE_FLAG::kTraits;
                base->actorData.actorBaseFlags.set(RE::ACTOR_BASE_DATA::Flag::kUsesTemplate);
                base->CopyFromTemplateForms(templates.data());
                base->faceNPC = donor;
                base->race = donor->race;
                base->originalRace = donor->race;
                if (donor->IsFemale()) {
                    base->actorData.actorBaseFlags.set(RE::ACTOR_BASE_DATA::Flag::kFemale);
                }
            }
            // Never place a record if the engine changed its protection or inherited unrelated data.
            for (unsigned i = 0; i < bases.size(); ++i) {
                auto* base = slotBase(data, FaceSlots::FIRST + index * 3 + i);
                if (base->IsFemale() != donor->IsFemale() || !base->factions.empty() ||
                    (base->actorData.templateUseFlags.underlying() & 0x7FFF) != 1) {
                    throw std::invalid_argument("Unexpected inherited actor data");
                }
            }
            applied[index] = true;
        }

        // Resolve winning records on the game thread, including full and light plugin ownership.
        void resolvePack(const CharacterAssets::Pack& pack, RE::TESDataHandler& data, RE::BGSListForm& vanilla) {
            Json items = Json::object();
            Json outfits = Json::object();
            Json faces = Json::object();
            auto pending = scannedFaces;
            std::map<std::string, RE::FormID> bases;
            std::map<std::string, RE::FormID> forms;
            std::map<std::string, std::uint32_t> slots;
            for (const auto& row : pack.rows) {
                auto reject = [&](const std::string& reason) {
                    throw std::invalid_argument(row.source + " (" + row.plugin + "): " + reason);
                };
                const auto* file = PluginForms::loadedFile(data, row.plugin);
                if (!file || (file->GetCompileIndex() == 0xFE && row.local > 0xFFF)) {
                    reject("missing plugin or invalid light ID");
                }
                auto* source = PluginForms::lookup(data, row.local, row.plugin);
                if (!source || source->IsDeleted() || ReferenceResolver::localFormId(source->GetFormID()) != row.local ||
                    Text::folded(ReferenceResolver::owningPlugin(source->GetFormID())) != row.plugin) {
                    reject("record not found");
                }
                if (row.face) {
                    auto* normal = source->As<RE::TESNPC>();
                    if (row.donor) {
                        if (!faceSlots.ready || row.plugin == "chim.esp" || row.plugin == "skyrim.esm" ||
                            Text::folded(row.name).empty() || faces.size() + assetCatalog["faces"].size() >= FaceSlots::COUNT) {
                            reject("unavailable donor slots or invalid face source");
                        }
                        const auto key = std::format("{}:{:06X}", row.plugin, row.local);
                        const auto identity = donorIdentity(normal, key);
                        const auto index = FaceSlots::select(pending, identity);
                        pending[index] = identity;
                        Json variants = Json::object();
                        for (unsigned i = 0; i < MODES.size(); ++i) {
                            const auto local = FaceSlots::FIRST + index * 3 + i;
                            const auto id = std::format("chim.esp:{:06X}", local);
                            auto* base = slotBase(data, local);
                            if (customBases.contains(id) || !bases.emplace(id, base->GetFormID()).second) {
                                reject("duplicate appearance donor");
                            }
                            variants[MODES[i]] = id;
                        }
                        faces["donor/" + key] = Json::array({adultRace(normal), normal->IsFemale() ? "Female" : "Male",
                            row.name, row.tags, pack.name, row.preview, variants});
                        continue;
                    }
                    const auto race = faceRace(normal);
                    if (race.empty() || row.plugin == "skyrim.esm" || row.plugin == "chim.esp" ||
                        Text::folded(row.name).empty() || faces.size() + assetCatalog["faces"].size() >= 128) {
                        reject("expected a dedicated adult NPC base from a face pack (128 faces maximum)");
                    }
                    Json variants = Json::object();
                    // Resolve every supplied protection level before publishing any part of the pack.
                    auto addBase = [&](unsigned local, const std::string& mode) {
                        if (!local) {
                            return;
                        }
                        if (file->GetCompileIndex() == 0xFE && local > 0xFFF) {
                            reject("invalid light face ID");
                        }
                        auto* npc = PluginForms::lookup<RE::TESNPC>(data, local, row.plugin);
                        const auto key = std::format("{}:{:06X}", row.plugin, local);
                        if (!npc || npc->IsDeleted() || npc->race != normal->race || npc->IsFemale() != normal->IsFemale() ||
                            faceRace(npc) != race || npc->IsProtected() != (mode == "protected") ||
                            npc->IsEssential() != (mode == "essential") ||
                            ReferenceResolver::localFormId(npc->GetFormID()) != local ||
                            Text::folded(ReferenceResolver::owningPlugin(npc->GetFormID())) != row.plugin ||
                            customBases.contains(key) || !bases.emplace(key, npc->GetFormID()).second) {
                            reject("invalid, mismatched or duplicate face base for " + mode);
                        }
                        variants[mode] = key;
                    };
                    addBase(row.local, "normal");
                    addBase(row.protectedBase, "protected");
                    addBase(row.essentialBase, "essential");
                    faces[variants.at("normal").get<std::string>()] = Json::array({
                        race, normal->IsFemale() ? "Female" : "Male", row.name, row.tags, pack.name, row.preview, variants});
                    continue;
                }
                const auto outfit = pack.name + ":" + row.id;
                auto include = [&](RE::TESForm* form) {
                    auto* object = form ? form->As<RE::TESBoundObject>() : nullptr;
                    if (!blockedItems) {
                        blockedItems = questObjects(data);
                    }
                    if (const auto* reason = itemRejection(object, *blockedItems)) {
                        reject(reason);
                    }
                    const auto runtime = object->GetFormID();
                    const auto plugin = Text::folded(ReferenceResolver::owningPlugin(runtime));
                    const auto local = ReferenceResolver::localFormId(runtime);
                    if (plugin.empty() || !local || PluginForms::lookup(data, local, plugin) != object) {
                        reject("unstable item identity");
                    }
                    const bool stock = plugin == "skyrim.esm";
                    const auto id = std::format("{:06X}", local);
                    const auto key = stock ? id : plugin + ":" + id;
                    auto* armor = object->As<RE::TESObjectARMO>();
                    const auto mask = armor ? armor->GetSlotMask().underlying() : 0;
                    if (stock && !vanilla.HasForm(object)) {
                        reject("item outside the vanilla catalog");
                    }
                    if (!stock && !items.contains(key)) {
                        const auto name = Text::from(object->GetName());
                        items[key] = Json::array({Text::limit(name, 120), itemKind(object->GetFormType()), mask,
                            object->GetWeight(), object->GetGoldValue(), Text::limit(Text::from(object->GetFormEditorID()), 128),
                            "", pack.name});
                        forms[key] = runtime;
                    }
                    if (!mask || (slots[outfit] & mask)) {
                        reject("outfit includes a non-wearable or overlapping piece");
                    }
                    slots[outfit] |= mask;
                    if (!outfits.contains(outfit)) {
                        outfits[outfit] = Json::array({row.name.empty() ? row.id : row.name, Json::array(), row.tags});
                    }
                    // Metadata can appear on any piece, but repeated values must agree.
                    auto& preset = outfits[outfit];
                    for (const auto& [index, value] : {std::pair{3u, &row.preview}, std::pair{4u, &row.description}}) {
                        if (value->empty()) {
                            continue;
                        }
                        while (preset.size() <= index) {
                            preset.push_back("");
                        }
                        if (preset[index] != "" && preset[index] != *value) {
                            reject("conflicting previews or descriptions for one outfit");
                        }
                        preset[index] = *value;
                    }
                    outfits[outfit][1].push_back(key);
                    if (customForms.size() + forms.size() > 512 || outfits.size() + assetCatalog["outfits"].size() > 128) {
                        reject("limit of 512 custom items or 128 outfits exceeded");
                    }
                };
                if (auto* preset = source->As<RE::BGSOutfit>()) {
                    if (preset->outfitItems.empty() || preset->outfitItems.size() > 32) {
                        reject("empty or oversized outfit");
                    }
                    for (auto* piece : preset->outfitItems) {
                        include(piece);
                    }
                } else {
                    include(source);
                }
            }
            // Validate text before publishing any part of this pack.
            const auto bytes = items.dump().size() + outfits.dump().size() + faces.dump().size();
            if (bytes + assetCatalog.dump().size() > 196608) {
                throw std::invalid_argument("Combined pack metadata exceeds 192 KiB");
            }
            for (auto& [key, value] : items.items()) {
                if (!customForms.contains(key)) {
                    assetCatalog["items"][key] = std::move(value);
                }
            }
            customForms.merge(forms);
            customBases.merge(bases);
            scannedFaces = std::move(pending);
            assetCatalog["faces"].update(faces);
            assetCatalog["outfits"].update(outfits);
        }


        // Apply a fixed relationship command to this reference. No user text enters the script.
        bool setDisposition(RE::Actor* actor, const std::string& disposition) {
            if (disposition == "neutral") {
                return true;
            }
            auto* factory = RE::IFormFactory::GetConcreteFormFactoryByType<RE::Script>();
            auto* form = factory ? factory->Create() : nullptr;
            std::unique_ptr<RE::Script> script(form ? form->As<RE::Script>() : nullptr);
            if (!script) {
                return false;
            }
            script->SetCommand(disposition == "friendly" ? "setrelationshiprank player 1" : "setrelationshiprank player -4");
            script->CompileAndRun(actor);
            if (disposition == "hostile") {
                script->SetCommand("startcombat player");
                script->CompileAndRun(actor);
            }
            return true;
        }

        // Validate all records in the current load before placing anything, including winning slot masks.
        RpcOutcome spawn(const Json& params) {
            // Every refusal names its check in the log; the server only shows the code to the player.
            const auto fail = [](const char* message) {
                spdlog::info("creator_spawn_refused reason={}", message);
                return RpcOutcome::failure("bad_params", message);
            };
            const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
            if (!session || !params.is_object() || invalidSave ||
                params.value("session_id", Json(nullptr)) != session->sessionId ||
                params.value("playthrough_id", Json(nullptr)) != session->playthroughId) {
                return RpcOutcome::failure("session_mismatch", "The character placement state is not ready for this load.");
            }
            for (const auto* field : {"creation_key", "name", "disposition"}) {
                if (!params.contains(field) || !params.at(field).is_string()) {
                    return fail("Invalid character details.");
                }
            }
            const auto ticket = params.value("request_id", "");
            // The open menu's ticket, or the one the player's Allow of a narrator spawn granted; each counts once.
            const bool narratorAllowed = !ticket.empty() && ticket == narratorTicket && std::chrono::steady_clock::now() < narratorDeadline;
            if (narratorAllowed) {
                narratorTicket.clear();
            }
            if (!narratorAllowed && !MasterMenuView::consumeCreatorRequest(ticket, "spawn")) {
                return RpcOutcome::failure("menu_closed", "Spawn from Create Character in CHIM.");
            }
            const auto key = params.value("creation_key", "");
            const auto name = params.value("name", "");
            const auto disposition = params.value("disposition", "");
            auto* data = RE::TESDataHandler::GetSingleton();
            auto* player = RE::PlayerCharacter::GetSingleton();
            auto* manager = RE::ActorEquipManager::GetSingleton();
            if (!data || !manager || !player || !player->Is3DLoaded() || !Uuid::isValid(key) || name.empty() || name.size() > 240 ||
                name.find('\0') != std::string::npos || !params.contains("base") ||
                (disposition != "neutral" && disposition != "friendly" && disposition != "hostile")) {
                return fail("Check the character identity, name and disposition.");
            }
            // Custom keys must resolve through the current scan, never through an arbitrary RPC form lookup.
            RE::TESNPC* base = nullptr;
            std::optional<unsigned> donorSlot;
            const auto& requested = params.at("base");
            if (requested.is_string()) {
                const auto entry = customBases.find(requested.get<std::string>());
                if (entry != customBases.end()) {
                    base = RE::TESForm::LookupByID<RE::TESNPC>(entry->second);
                }
                if (!base || base->IsDeleted() || faceRace(base).empty()) {
                    return fail("Restore the original face pack and refresh the creator.");
                }
                if (requested.get_ref<const std::string&>().starts_with("chim.esp:")) {
                    const auto index = (ReferenceResolver::localFormId(base->GetFormID()) - FaceSlots::FIRST) / 3;
                    if (index >= FaceSlots::COUNT || scannedFaces[index].empty() ||
                        params.value("donor", "") != scannedFaces[index].substr(0, scannedFaces[index].find('|'))) {
                        return fail("Face assignment changed. Refresh the creator.");
                    }
                    donorSlot = index;
                }
            } else if (requested.is_number_unsigned()) {
                const auto id = requested.get<std::uint64_t>();
                if (id >= FIRST_BASE && id < FIRST_BASE + 39 * 3) {
                    base = PluginForms::lookup<RE::TESNPC>(*data, static_cast<RE::FormID>(id), "CHIM.esp");
                }
            }
            auto* allowed = PluginForms::lookup<RE::BGSListForm>(*data, ITEM_LIST, "CHIM.esp");
            if (!base || !allowed) {
                return fail("Install matching CHIM character records.");
            }
            auto receipt = [&](RE::Actor* actor, bool complete, bool repeated) {
                // Registration is asynchronous. The server separately checks the exact actor link.
                NpcRegistration::activateManually(actor, repeated ? NpcRegistration::ManualAction::CREATOR_RETRY
                                                                  : NpcRegistration::ManualAction::ENABLE);
                auto answer = RpcOutcome::success({{"request_id", ticket}, {"creation_key", key}, {"rid", ReferenceResolver::toRid(actor->GetFormID())},
                    {"playthrough_id", session->playthroughId}, {"complete", complete}, {"repeated", repeated}, {"session_id", session->sessionId}});
                answer.canSend = [current = *session] { return LoadEpoch::matches(current); };
                return answer;
            };
            if (const auto it = placements.find(key); it != placements.end()) {
                auto* actor = RE::TESForm::LookupByID<RE::Actor>(it->second.ref);
                if ((donorSlot && !applied[*donorSlot]) || !actor || actor->IsDeleted() || actor->GetActorBase() != base) {
                    return fail("The original placement is unavailable. No duplicate was created.");
                }
                return receipt(actor, it->second.complete, true);
            }
            if (params.value("allow_new", Json(false)) != true) {
                return fail("This save has no placement for the previously linked actor.");
            }
            if (placements.size() >= LIMIT || !params.contains("items") || !params["items"].is_array() || params["items"].size() > 64) {
                return fail("The character or item limit was reached.");
            }
            struct Item {
                RE::TESBoundObject* form;
                int count;
                bool equipped;
            };
            std::vector<Item> items;
            std::set<RE::FormID> ids;
            std::uint32_t slots = 0;
            std::optional<std::set<RE::FormID>> currentQuestItems;
            for (const auto& row : params["items"]) {
                if (!row.is_object() || !row.contains("id") || (!row.at("id").is_number_unsigned() && !row.at("id").is_string()) ||
                    !row.contains("count") || !row.at("count").is_number_unsigned() || !row.contains("equip") || !row.at("equip").is_boolean()) {
                    return fail("Invalid inventory row.");
                }
                const auto count = row["count"].get<std::uint64_t>();
                const bool equip = row["equip"].get<bool>();
                const bool custom = row["id"].is_string();
                const auto local = custom ? 0 : row["id"].get<std::uint64_t>();
                if ((!custom && (!local || local > 0xFFFFFF)) || !count || count > (local == 15 ? 1000000 : 1000)) {
                    return fail("Invalid item or quantity.");
                }
                RE::TESForm* form = nullptr;
                if (custom) {
                    const auto entry = customForms.find(row["id"].get<std::string>());
                    if (entry != customForms.end()) {
                        form = RE::TESForm::LookupByID(entry->second);
                    } else if (const auto found = describedForms.find(row["id"].get<std::string>()); found != describedForms.end()) {
                        form = RE::TESForm::LookupByID(found->second);
                    } else if (const auto seen = detectedForms.find(row["id"].get<std::string>()); seen != detectedForms.end()) {
                        form = RE::TESForm::LookupByID(seen->second);
                    }
                } else {
                    form = PluginForms::lookup(*data, static_cast<RE::FormID>(local), "Skyrim.esm");
                }
                auto* object = form ? form->As<RE::TESBoundObject>() : nullptr;
                if (!object || object->IsDeleted() || !ids.insert(object->GetFormID()).second ||
                    (custom ? !itemKind(object->GetFormType()) || !object->GetPlayable() : !allowed->HasForm(object))) {
                    return fail("An item is missing, duplicated or outside the installed catalog.");
                }
                // Recheck all mod items and worn gear against the current quest state.
                if (custom || equip) {
                    if (!currentQuestItems) {
                        currentQuestItems = questObjects(*data);
                    }
                    if (const auto* reason = itemRejection(object, *currentQuestItems)) {
                        return fail(reason);
                    }
                }
                if (equip) {
                    auto* armor = object->As<RE::TESObjectARMO>();
                    const auto mask = armor ? armor->GetSlotMask().underlying() : 0;
                    if (!mask || (slots & mask)) {
                        return fail("An equipped item is invalid or overlaps another piece.");
                    }
                    slots |= mask;
                }
                items.push_back({object, static_cast<int>(count), equip});
            }
            const auto location = params.value("location", Json(nullptr));
            const auto destination = params.value("destination", Json(nullptr));
            auto* marker = location.is_null() ? nullptr : BglDrive::creationMarker(location);
            if ((!location.is_null() && !marker) || (!destination.is_null() && !BglDrive::creationMarker(destination))) {
                return fail("That location has no usable marker.");
            }
            if (donorSlot) {
                const auto index = *donorSlot;
                if (!faceSlots.bind(index, scannedFaces[index])) {
                    return fail("Could not reserve the CHIM appearance slot.");
                }
                try {
                    applyFace(*data, index);
                } catch (const std::invalid_argument& e) {
                    return fail(e.what());
                }
            }
            const auto ref = player->PlaceObjectAtMe(base, true);
            auto* actor = ref ? ref->As<RE::Actor>() : nullptr;
            if (!actor) {
                return RpcOutcome::failure("place_failed", "Skyrim could not place this actor.");
            }
            // Reserve immediately. A partial outcome must never add another actor or issue items twice.
            auto& placement = placements.emplace(key, Placement{actor->GetFormID(), false}).first->second;
            bool complete = actor->SetDisplayName(RE::BSFixedString(name), true);
            const auto* displayed = actor->GetDisplayFullName();
            complete &= displayed && name == displayed;
            const auto before = actor->GetInventoryCounts();
            for (const auto& item : items) {
                actor->AddObjectToContainer(item.form, nullptr, item.count, nullptr);
                if (item.equipped) {
                    manager->EquipObject(actor, item.form, nullptr, 1, nullptr, false, false, true, true);
                }
            }
            const auto after = actor->GetInventoryCounts();
            for (const auto& item : items) {
                const int prior = before.contains(item.form) ? before.at(item.form) : 0;
                if (!after.contains(item.form) || after.at(item.form) - prior != item.count ||
                    (item.equipped && !actor->GetWornArmor(item.form->GetFormID()))) {
                    complete = false;
                }
            }
            if (marker) {
                actor->MoveTo(marker);
            }
            complete &= setDisposition(actor, disposition);
            if (!destination.is_null()) {
                const auto travel = BglDrive::drive({{"session_id", session->sessionId}, {"playthrough_id", session->playthroughId},
                    {"actor", {{"rid", ReferenceResolver::toRid(actor->GetFormID())}}}, {"mode", "travel"}, {"target", {{"location", destination}}}});
                complete &= travel.ok;
            }
            placement.complete = complete;
            return receipt(actor, complete, false);
        }
    }

    void CharacterCreator::restoreFaces() {
        auto* data = RE::TESDataHandler::GetSingleton();
        const auto folder = SKSE::log::log_directory();
        if (!folder || !data) {
            return;
        }
        try {
            faceSlots.open(folder->parent_path() / "CHIM" / "FaceSlots");
        } catch (const std::exception& e) {
            spdlog::error("creator_face_slots_unavailable: {}", e.what());
            return;
        }
        for (unsigned i = 0; i < FaceSlots::COUNT; ++i) {
            if (!faceSlots.saved[i].empty()) {
                try {
                    applyFace(*data, i);
                } catch (const std::invalid_argument& e) {
                    spdlog::warn("creator_face_unavailable slot={} reason={}", i, e.what());
                }
            }
        }
    }

    void CharacterCreator::resolveAssets(const std::vector<CharacterAssets::Pack>& packs) {
        // Replace both halves together on the same game task. Never carry a stale ID into a new scan.
        customForms.clear();
        describedForms.clear();
        blockedItems.reset();
        customBases.clear();
        scannedFaces = faceSlots.saved;
        assetCatalog = {{"faces", Json::object()}, {"items", Json::object()}, {"outfits", Json::object()}, {"packs", Json::array()}};
        auto* data = RE::TESDataHandler::GetSingleton();
        auto* vanilla = data ? PluginForms::lookup<RE::BGSListForm>(*data, ITEM_LIST, "CHIM.esp") : nullptr;
        assetCatalog["itemScan"] = Uuid::random();
        for (const auto& pack : packs) {
            auto error = pack.error;
            if (error.empty() && data && vanilla) {
                try {
                    resolvePack(pack, *data, *vanilla);
                } catch (const std::invalid_argument& e) {
                    error = e.what();
                } catch (const Json::exception&) {
                    error = "Use UTF-8 text in CSV files.";
                }
            } else if (error.empty()) {
                error = "Missing creator records.";
            }
            // A malformed filename or plugin must not make the rest of the menu unserializable.
            const auto status = Json{{"name", pack.name}, {"error", error}};
            assetCatalog["packs"].push_back(Json::parse(status.dump(-1, ' ', false, Json::error_handler_t::replace)));
        }
    }

    // Only the native menu attaches this metadata to a request.
    const nlohmann::json& CharacterCreator::assets() {
        return assetCatalog;
    }

    const nlohmann::json& CharacterCreator::detected() {
        // Game thread. Without the data handler or CHIM's item list nothing is detected, and the next call tries again.
        if (detectedCatalog) {
            return *detectedCatalog;
        }
        static const Json none = {{"items", Json::object()}, {"outfits", Json::object()}, {"skipped", 0}};
        auto* data = RE::TESDataHandler::GetSingleton();
        auto* vanilla = data ? PluginForms::lookup<RE::BGSListForm>(*data, ITEM_LIST, "CHIM.esp") : nullptr;
        if (!data || !vanilla) {
            return none;
        }
        detectedCatalog = detectInstalled(*data, *vanilla);
        return *detectedCatalog;
    }

    void CharacterCreator::approveNarratorSpawn(const std::string& ticket) {
        // A newer Allow replaces an unused older ticket; NARRATOR_TICKET_WAIT covers the server's import and the call back.
        narratorTicket = ticket;
        narratorDeadline = std::chrono::steady_clock::now() + NARRATOR_TICKET_WAIT;
    }

    void CharacterCreator::install() {
        // Never schedule placement on the socket worker.
        RpcDispatcher::get().add("character.items", RpcDispatcher::Thread::BoundTask, resolveItems);
        RpcDispatcher::get().add("character.spawn", RpcDispatcher::Thread::BoundTask, spawn);
    }

    std::string CharacterCreator::keyOf(RE::FormID actor) {
        if (invalidSave || !actor) {
            return {};
        }
        // Find the authored identity even when two actors share both a name and a face.
        for (const auto& [key, placement] : placements) {
            if (placement.ref == actor) {
                return key;
            }
        }
        return {};
    }

    RE::TESObjectARMO* CharacterCreator::catalogArmor(const std::string& key) {
        // Game thread. Never an arbitrary form lookup: a mod key must come from this scan, a vanilla one from CHIM's list.
        RE::TESForm* form = nullptr;
        if (key.find(':') != std::string::npos) {
            if (const auto entry = customForms.find(key); entry != customForms.end()) {
                form = RE::TESForm::LookupByID(entry->second);
            } else if (const auto found = describedForms.find(key); found != describedForms.end()) {
                form = RE::TESForm::LookupByID(found->second);
            } else if (const auto seen = detectedForms.find(key); seen != detectedForms.end()) {
                form = RE::TESForm::LookupByID(seen->second);
            }
        } else {
            unsigned local = 0;
            const auto parsed = std::from_chars(key.data(), key.data() + key.size(), local, 16);
            auto* data = RE::TESDataHandler::GetSingleton();
            auto* allowed = data ? PluginForms::lookup<RE::BGSListForm>(*data, ITEM_LIST, "CHIM.esp") : nullptr;
            if (key.size() == 6 && local && parsed.ec == std::errc{} && parsed.ptr == key.data() + key.size() && allowed) {
                form = PluginForms::lookup(*data, static_cast<RE::FormID>(local), "Skyrim.esm");
                form = form && allowed->HasForm(form) ? form : nullptr;
            }
        }
        auto* armor = form ? form->As<RE::TESObjectARMO>() : nullptr;
        return armor && !armor->IsDeleted() && armor->GetPlayable() && armor->GetSlotMask().underlying() ? armor : nullptr;
    }

    void CharacterCreator::write(SKSE::SerializationInterface& stream) {
        // Serialize explicit fields without compiler padding. Preserve a failed read across subsequent saves.
        if (placements.empty() && !invalidSave) {
            return;
        }
        if (!stream.OpenRecord(RECORD_TYPE, invalidSave ? 0 : 1)) {
            spdlog::error("creator_record_open_failed");
            return;
        }
        const auto count = static_cast<std::uint32_t>(placements.size());
        if (!stream.WriteRecordData(&count, sizeof(count))) {
            spdlog::error("creator_record_count_failed");
            return;
        }
        for (const auto& [key, placement] : placements) {
            const std::uint8_t done = placement.complete;
            if (!stream.WriteRecordData(key.data(), 36) || !stream.WriteRecordData(&placement.ref, 4) || !stream.WriteRecordData(&done, 1)) {
                spdlog::error("creator_record_write_failed");
                return;
            }
        }
    }

    void CharacterCreator::read(SKSE::SerializationInterface& stream, std::uint32_t version, std::uint32_t length) {
        // Fail closed on malformed data. A missing actor remains reserved.
        invalidSave = true;
        std::uint32_t count = 0;
        if (version != 1 || length < 4 || stream.ReadRecordData(&count, 4) != 4 || !count || count > LIMIT || length != 4 + count * 41) {
            return;
        }
        for (std::uint32_t i = 0; i < count; ++i) {
            std::string key(36, ' ');
            RE::FormID saved = 0;
            RE::FormID resolved = 0;
            std::uint8_t done = 0;
            if (stream.ReadRecordData(key.data(), 36) != 36 || !Uuid::isValid(key) || placements.contains(key) ||
                stream.ReadRecordData(&saved, 4) != 4 || stream.ReadRecordData(&done, 1) != 1 || done > 1) {
                return;
            }
            if (saved && !stream.ResolveFormID(saved, resolved)) {
                resolved = 0;
            }
            if (resolved && std::any_of(placements.begin(), placements.end(), [resolved](const auto& entry) { return entry.second.ref == resolved; })) {
                return;
            }
            placements.emplace(key, Placement{resolved, done != 0});
        }
        invalidSave = false;
    }

    void CharacterCreator::reset() {
        // LoadEpoch owns the surrounding load transition.
        placements.clear();
        narratorTicket.clear();
        describedForms.clear();
        blockedItems.reset();
        assetCatalog = Json();
        invalidSave = false;
    }
}
