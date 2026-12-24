// Small gameplay events. See DetailEvents.h.

#include "features/context/DetailEvents.h"

#include "core/Log.h"
#include "core/Text.h"
#include "features/context/ActionEvents.h"
#include "features/interact/InteractPower.h"
#include "features/npcs/ObjectNpcs.h"
#include "features/references/ReferenceResolver.h"
#include "net/ApiClient.h"
#include "skyrim/GameTask.h"

#include <algorithm>
#include <cctype>
#include <format>
#include <ranges>

namespace chim {
    namespace {
        // The activators worth reporting, told apart by the words their model path holds. The model path is the
        // same in every game language, unlike the display name. Vanilla levers are NorLever01, DweLever01,
        // ImpLever... and the Nordic pull bars sit under Levers\PullBar; pull chains are NorPullChain01 and the like.
        // Puzzle pillars are RuinsPuzzlePillar01 and SkyHavenPuzzlePillar01, the claw door keyholes are
        // PuzzleDoorKeyHole*, the Divine shrines sit under Clutter\Shrines and the standing stones under
        // Clutter\PowerShrines (DLC2StandingStone* on Solstheim). Pressure plates are stepped on, never activated.
        enum class ActivatorKind { NONE, LEVER, PULL_CHAIN, PUZZLE_PILLAR, CLAW_KEYHOLE, SHRINE, STANDING_STONE, BUTTON };

        // The kind of activator argObject is, or NONE when it is any other object.
        ActivatorKind activatorKindOf(RE::TESObjectREFR* argObject) {
            // Only activators (base type ACTI) count, so a door or a chest whose model mentions a
            // lever is never taken for one.
            auto* base = argObject ? argObject->GetBaseObject() : nullptr;
            auto* activator = base ? base->As<RE::TESObjectACTI>() : nullptr;
            const char* model = activator ? activator->GetModel() : nullptr;
            if (!model) {
                return ActivatorKind::NONE;
            }
            std::string path(model);
            std::ranges::transform(path, path.begin(), [](unsigned char argChar) { return static_cast<char>(std::tolower(argChar)); });
            const auto holds = [&path](std::string_view argWord) { return path.find(argWord) != std::string::npos; };
            if (holds("puzzlepillar")) {
                return ActivatorKind::PUZZLE_PILLAR;
            }
            if (holds("puzzledoorkeyhole")) {
                return ActivatorKind::CLAW_KEYHOLE;
            }
            if (holds("powershrines\\") || holds("standingstone")) {
                return ActivatorKind::STANDING_STONE;
            }
            if (holds("\\shrines\\")) {
                return ActivatorKind::SHRINE;
            }
            if (holds("dwebutton") || holds("impbutton")) {
                return ActivatorKind::BUTTON;
            }
            if (holds("pullchain")) {
                return ActivatorKind::PULL_CHAIN;
            }
            return holds("lever") ? ActivatorKind::LEVER : ActivatorKind::NONE;
        }
    }

    void DetailEvents::onLoadReady(const LoadSession& argSession) {
        // Every load starts with the defaults, so an old server (404) or a lost answer keeps every event on.
        policySession = argSession;
        policy = Policy{};
        craftedItems.clear();
        craftStation.clear();
        knownSpellsEpoch = 0;
        onPlayerSpellsChanged();
        // The answer comes on the API worker and is carried to the game thread, which owns the policy.
        const auto origin = argSession;
        const bool queued = ApiClient::get().get(POLICY_PATH, [origin](const ApiResponse& argResponse) {
            if (argResponse.withdrawn) {
                return;
            }
            auto parsed = parsePolicy(argResponse.status, argResponse.body);
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                return;
            }
            GameTask::add(tasks, [origin, parsed = std::move(parsed), status = argResponse.status]() {
                if (origin != policySession || !LoadEpoch::matches(origin)) {
                    return;
                }
                if (!parsed) {
                    spdlog::info("detail_events_policy_default status={}", status);
                    return;
                }
                policy = *parsed;
                const auto on = std::ranges::count(policy.events, true);
                spdlog::info("detail_events_policy enabled={} events_on={}/{} skill_step={}", policy.enabled, on, EVENT_COUNT, policy.skillStep);
            });
        }, origin.localEpoch);
        if (!queued) {
            spdlog::warn("detail_events_policy_not_queued");
        }
    }

    std::optional<DetailEvents::Policy> DetailEvents::parsePolicy(int argStatus, const nlohmann::json& argBody) {
        // The shape is checked whole: a number out of range refuses the answer rather than being clamped.
        if (argStatus != 200 || !argBody.is_object()) {
            return std::nullopt;
        }
        const auto type = argBody.find("type");
        const auto enabled = argBody.find("enabled");
        const auto events = argBody.find("events");
        if (type == argBody.end() || !type->is_string() || type->get_ref<const std::string&>() != "context.detail_events" ||
            enabled == argBody.end() || !enabled->is_boolean() || events == argBody.end() || !events->is_object()) {
            return std::nullopt;
        }
        const auto number = [&argBody](const char* argKey, std::int64_t argMinimum, std::int64_t argMaximum) -> std::optional<int> {
            const auto found = argBody.find(argKey);
            if (found == argBody.end() || !found->is_number_integer()) {
                return std::nullopt;
            }
            const auto value = found->is_number_unsigned() ? static_cast<std::int64_t>(std::min<std::uint64_t>(found->get<std::uint64_t>(), INT64_MAX))
                                                           : found->get<std::int64_t>();
            return value >= argMinimum && value <= argMaximum ? std::optional<int>(static_cast<int>(value)) : std::nullopt;
        };
        // The windows stay within the longest one ActionEvents remembers repeats for.
        const auto skillStep = number("skill_step", 1, 100);
        const auto consumeRepeat = number("consume_repeat_seconds", 0, 60);
        const auto harvestRepeat = number("harvest_repeat_seconds", 0, 60);
        if (!skillStep || !consumeRepeat || !harvestRepeat) {
            return std::nullopt;
        }
        Policy parsed;
        parsed.enabled = enabled->get<bool>();
        for (std::size_t index = 0; index < EVENT_COUNT; ++index) {
            const auto found = events->find(std::string(EVENT_KEYS[index]));
            parsed.events[index] = found == events->end() || !found->is_boolean() || found->get<bool>();
        }
        parsed.skillStep = *skillStep;
        parsed.consumeRepeat = std::chrono::seconds(*consumeRepeat);
        parsed.harvestRepeat = std::chrono::seconds(*harvestRepeat);
        return parsed;
    }

    const DetailEvents::Policy& DetailEvents::currentPolicy() {
        // The policy of an earlier load is never applied; the defaults stand in until this load's answer.
        static const Policy defaults{};
        return LoadEpoch::matches(policySession) ? policy : defaults;
    }

    bool DetailEvents::allows(Event argEvent) {
        return currentPolicy().enabled && currentPolicy().events[static_cast<std::size_t>(argEvent)];
    }

    bool DetailEvents::onActivate(RE::TESObjectREFR* argActivator, RE::TESObjectREFR* argActivated) {
        // Levers and pull chains open gates and spring traps, pillars and keyholes solve Nordic puzzles, shrines
        // and standing stones bless: the NPCs around may comment on any of them. Whether a gate opened or which
        // face a pillar now shows lives in the object's script, so the text only says what was done.
        const auto kind = activatorKindOf(argActivated);
        if (kind == ActivatorKind::NONE) {
            return false;
        }
        auto*      actor = argActivator ? argActivator->As<RE::Actor>() : nullptr;
        const auto objectRid = ReferenceResolver::toRid(argActivated->GetFormID());
        const auto objectName = ActionEvents::nameOf(argActivated);
        const auto actorName = ActionEvents::nameOf(actor);
        const auto named = [&objectName](const char* argFallback) { return objectName.empty() ? std::string(argFallback) : "the " + objectName; };
        Event                event = Event::PULL_LEVER;
        std::string_view     action;
        std::string          description;
        std::chrono::seconds window = ACTIVATOR_REPEAT;
        nlohmann::json       details = {{"object_rid", objectRid}};
        switch (kind) {
        case ActivatorKind::LEVER:
        case ActivatorKind::PULL_CHAIN: {
            // The lever payload keeps its own field names, which the server and older contexts already know.
            const bool chain = kind == ActivatorKind::PULL_CHAIN;
            action = "pull_lever";
            description = std::format("{} pulls {}.", actorName, named(chain ? "a chain" : "a lever"));
            details = {{"lever_kind", chain ? "pull_chain" : "lever"}, {"lever_rid", objectRid}};
            if (!objectName.empty()) {
                details["lever_name"] = objectName;
            }
            break;
        }
        case ActivatorKind::PUZZLE_PILLAR:
            event = Event::ROTATE_PILLAR;
            action = "rotate_pillar";
            description = std::format("{} turns a puzzle pillar to show another symbol.", actorName);
            window = PILLAR_REPEAT;
            break;
        case ActivatorKind::CLAW_KEYHOLE:
            event = Event::USE_CLAW_DOOR;
            // The activation comes before the door's script checks for the claw, so the text never claims one was set.
            action = "use_claw_door";
            description = std::format("{} tries the dragon claw keyhole of a sealed Nordic door.", actorName);
            break;
        case ActivatorKind::SHRINE:
            event = Event::PRAY_SHRINE;
            action = "pray_shrine";
            description = std::format("{} prays at {}.", actorName, named("a shrine"));
            window = BLESSING_REPEAT;
            break;
        case ActivatorKind::STANDING_STONE:
            event = Event::STANDING_STONE;
            action = "standing_stone";
            description = std::format("{} touches {} and takes its blessing.", actorName, objectName.empty() ? std::string("a standing stone") : objectName);
            window = BLESSING_REPEAT;
            break;
        case ActivatorKind::BUTTON:
            event = Event::PRESS_BUTTON;
            action = "press_button";
            description = std::format("{} presses {}.", actorName, named("a button"));
            break;
        case ActivatorKind::NONE:
            return false;
        }
        if (!objectName.empty() && event != Event::PULL_LEVER) {
            details["object_name"] = Text::limit(objectName, 80);
        }
        // Activating twice in a row (pressing E again while the object moves) is one use.
        if (!allows(event) || !ActionEvents::isTracked(actor) || ActionEvents::isRepeat(actor, std::format("{}:{}", action, objectRid), window)) {
            return true;
        }
        ActionEvents::sendAction(actor, std::string(action), description, std::move(details));
        return true;
    }

    void DetailEvents::onPlayerFurniture(bool argEntered, const std::string& argFurnitureName) {
        // Items crafted at a station are told together once the player steps away from it.
        if (argEntered) {
            craftStation = argFurnitureName;
            craftedItems.clear();
            craftedEpoch = LoadEpoch::ready();
        } else {
            flushCrafted();
            craftStation.clear();
        }
    }

    void DetailEvents::onTrackedStat(std::string_view argStat) {
        // The engine's statistic names, the same in every game language.
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player) {
            return;
        }
        if (argStat == "Persuasions" || argStat == "Intimidations" || argStat == "Bribes") {
            if (!allows(Event::SPEECH)) {
                return;
            }
            // The NPC talked round is the dialogue menu's speaker, still set when the statistic counts.
            const auto* topics = RE::MenuTopicManager::GetSingleton();
            const auto  speakerRef = topics ? topics->speaker.get() : RE::NiPointer<RE::TESObjectREFR>();
            auto*       speaker = speakerRef ? speakerRef->As<RE::Actor>() : nullptr;
            const auto  whom = speaker ? ActionEvents::nameOf(speaker) : std::string("someone");
            if (argStat == "Persuasions") {
                ActionEvents::sendAction(player, "persuade", std::format("The player persuades {}.", whom), nlohmann::json::object(), speaker);
            } else if (argStat == "Intimidations") {
                ActionEvents::sendAction(player, "intimidate", std::format("The player intimidates {}.", whom), nlohmann::json::object(), speaker);
            } else {
                ActionEvents::sendAction(player, "bribe", std::format("The player bribes {}.", whom), nlohmann::json::object(), speaker);
            }
        } else if ((argStat == "Times Jailed" || argStat == "Jail Escapes") && allows(Event::JAIL)) {
            const bool jailed = argStat == "Times Jailed";
            ActionEvents::sendAction(player, jailed ? "jailed" : "jail_escape", jailed ? "The player is thrown in jail." : "The player escapes from jail.");
        }
    }

    void DetailEvents::onLocationDiscovered(const std::string& argPlace) {
        // A marker without a name tells the NPCs nothing.
        if (argPlace.empty() || !allows(Event::LOCATION_DISCOVERED)) {
            return;
        }
        const auto place = Text::limit(argPlace, 80);
        ActionEvents::sendAction(RE::PlayerCharacter::GetSingleton(), "location_discovered", std::format("The player discovers {}.", place), {{"place", place}});
    }

    void DetailEvents::onPlayerSpellsChanged() {
        // The list is compared with the last reading of the same load. The first reading of a load only
        // remembers it, so the spells a save already holds are never reported as new. The list is followed
        // even while both switches are off, so turning one on later does not report old spells.
        auto*      player = RE::PlayerCharacter::GetSingleton();
        const auto epoch = LoadEpoch::ready();
        if (!player || epoch == 0) {
            return;
        }
        const auto&             spells = player->GetActorRuntimeData().addedSpells;
        std::vector<RE::FormID> current;
        current.reserve(spells.size());
        for (const auto* spell : spells) {
            if (spell) {
                current.push_back(spell->GetFormID());
            }
        }
        std::ranges::sort(current);
        if (knownSpellsEpoch != epoch) {
            knownSpells = std::move(current);
            knownSpellsEpoch = epoch;
            return;
        }
        if (current == knownSpells) {
            return;
        }
        for (auto* spell : spells) {
            // CHIM gives the player its own powers (Interact, Make this an NPC) after a load; they are not learned.
            if (!spell || std::ranges::binary_search(knownSpells, spell->GetFormID()) || InteractPower::isPower(spell->GetFormID()) ||
                spell == ObjectNpcs::powerSpell()) {
                continue;
            }
            const auto name = Text::limit(Text::from(spell->GetName()), 80);
            if (name.empty()) {
                continue;
            }
            const auto type = spell->GetSpellType();
            const auto spellRid = ReferenceResolver::toRid(spell->GetFormID());
            if (type == RE::MagicSystem::SpellType::kDisease && allows(Event::DISEASE_CONTRACTED)) {
                ActionEvents::sendAction(player, "disease_contracted", std::format("The player has caught {}.", name),
                    {{"disease", name}, {"disease_rid", spellRid}});
            } else if (type == RE::MagicSystem::SpellType::kSpell && allows(Event::SPELL_LEARNED)) {
                ActionEvents::sendAction(player, "spell_learned", std::format("The player learns the spell {}.", name), {{"spell", name}, {"spell_rid", spellRid}});
            } else if ((type == RE::MagicSystem::SpellType::kPower || type == RE::MagicSystem::SpellType::kLesserPower) && allows(Event::SPELL_LEARNED)) {
                ActionEvents::sendAction(player, "spell_learned", std::format("The player gains the power {}.", name), {{"spell", name}, {"spell_rid", spellRid}});
            }
        }
        knownSpells = std::move(current);
    }

    void DetailEvents::onSoulTrapped(RE::Actor* argVictim) {
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !argVictim || !allows(Event::SOUL_TRAPPED)) {
            return;
        }
        const auto victim = ActionEvents::nameOf(argVictim);
        ActionEvents::sendAction(player, "soul_trapped",
            std::format("The player traps the soul of {} in a soul gem.", victim.empty() ? std::string("a creature") : victim), nlohmann::json::object(), argVictim);
    }

    void DetailEvents::onItemCrafted(RE::TESForm* argItem) {
        // Counted by name for the station in use; an item made away from any named station is told at once.
        const auto name = argItem ? Text::limit(Text::from(argItem->GetName()), 80) : std::string();
        if (name.empty() || !allows(Event::CRAFT_ITEMS)) {
            return;
        }
        const auto epoch = LoadEpoch::ready();
        if (craftedEpoch != epoch) {
            craftedItems.clear();
            craftStation.clear();
            craftedEpoch = epoch;
        }
        const auto found = std::ranges::find(craftedItems, name, &std::pair<std::string, int>::first);
        if (found != craftedItems.end()) {
            ++found->second;
        } else if (craftedItems.size() < MAX_CRAFTED_NAMES) {
            craftedItems.emplace_back(name, 1);
        }
        if (craftStation.empty()) {
            flushCrafted();
        }
    }

    void DetailEvents::flushCrafted() {
        // Items counted in an earlier load are dropped, never told in this one.
        const auto items = std::exchange(craftedItems, {});
        if (items.empty() || craftedEpoch != LoadEpoch::ready() || !allows(Event::CRAFT_ITEMS)) {
            return;
        }
        std::string    list;
        nlohmann::json made = nlohmann::json::array();
        for (const auto& [name, count] : items) {
            if (!list.empty()) {
                list += ", ";
            }
            list += count > 1 ? std::format("{} x{}", name, count) : name;
            made.push_back({{"item_name", name}, {"count", count}});
        }
        nlohmann::json details = {{"items", std::move(made)}};
        std::string    description = std::format("The player makes {}.", list);
        if (!craftStation.empty()) {
            details["station"] = Text::limit(craftStation, 80);
            description = std::format("The player makes {} at the {}.", list, craftStation);
        }
        ActionEvents::sendAction(RE::PlayerCharacter::GetSingleton(), "craft_items", description, std::move(details));
    }

    void DetailEvents::onLockChanged(RE::TESObjectREFR* argObject) {
        // A lock that opened next to the player while the lockpicking menu was closed, with a key the player
        // carries, was opened with that key. Locks changed by scripts far away, or locked again, are not.
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* lock = argObject ? argObject->GetLock() : nullptr;
        auto* key = lock ? lock->key : nullptr;
        auto* ui = RE::UI::GetSingleton();
        if (!player || !key || lock->IsLocked() || !allows(Event::UNLOCK_WITH_KEY) || (ui && ui->IsMenuOpen(RE::LockpickingMenu::MENU_NAME)) ||
            player->GetPosition().GetDistance(argObject->GetPosition()) > KEY_UNLOCK_REACH || player->GetItemCount(key) <= 0) {
            return;
        }
        const auto objectRid = ReferenceResolver::toRid(argObject->GetFormID());
        if (ActionEvents::isRepeat(player, "unlock_with_key:" + objectRid, ACTIVATOR_REPEAT)) {
            return;
        }
        const auto     objectName = ActionEvents::nameOf(argObject);
        const auto     keyName = Text::limit(Text::from(key->GetName()), 80);
        nlohmann::json details = {{"object_rid", objectRid}, {"key_name", keyName}};
        if (!objectName.empty()) {
            details["object_name"] = Text::limit(objectName, 80);
        }
        const auto what = objectName.empty() ? std::string("a lock") : "the " + objectName;
        const auto with = keyName.empty() ? std::string("a key") : "the " + keyName;
        ActionEvents::sendAction(player, "unlock_with_key", std::format("The player unlocks {} with {}.", what, with), std::move(details));
    }

    void DetailEvents::onSkillIncreased(RE::ActorValue argSkill) {
        // Low skills rise every few minutes, so by default only the milestones reach the NPCs.
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !allows(Event::SKILL_INCREASE)) {
            return;
        }
        const auto  step = currentPolicy().skillStep;
        const auto  level = static_cast<int>(player->AsActorValueOwner()->GetBaseActorValue(argSkill));
        const auto* info = RE::ActorValueList::GetActorValueInfo(argSkill);
        const auto  skill = info ? Text::from(info->GetFullName()) : std::string();
        if (level <= 0 || level % step != 0 || skill.empty()) {
            return;
        }
        ActionEvents::sendAction(player, "skill_increase", std::format("The player's {} skill reaches {}.", skill, level), {{"skill", skill}, {"level", level}});
    }

    void DetailEvents::onPlayerEquipped(RE::FormID argItemId) {
        // Food, potions and poisons are alchemy items; equipping one is using it up.
        auto*      player = RE::PlayerCharacter::GetSingleton();
        auto*      item = RE::TESForm::LookupByID<RE::AlchemyItem>(argItemId);
        const auto name = item ? Text::limit(Text::from(item->GetName()), 80) : std::string();
        const auto window = currentPolicy().consumeRepeat;
        if (!player || name.empty() || !allows(Event::CONSUME_ITEM) || ActionEvents::isRepeat(player, "consume_item:" + name, window)) {
            return;
        }
        std::string_view kind = "potion";
        std::string      description = std::format("The player drinks {}.", name);
        if (item->IsPoison()) {
            kind = "poison";
            description = std::format("The player coats their weapon with {}.", name);
        } else if (item->IsFood()) {
            kind = "food";
            description = std::format("The player consumes {}.", name);
        }
        ActionEvents::sendAction(player, "consume_item", description, {{"item_name", name}, {"item_rid", ReferenceResolver::toRid(argItemId)}, {"kind", kind}});
    }

    void DetailEvents::onHarvested(RE::TESBoundObject* argProduce) {
        // A field of flowers is many harvests; the same produce within the window is one.
        auto*      player = RE::PlayerCharacter::GetSingleton();
        const auto name = argProduce ? Text::limit(Text::from(argProduce->GetName()), 80) : std::string();
        const auto window = currentPolicy().harvestRepeat;
        if (!player || name.empty() || !allows(Event::HARVEST) || ActionEvents::isRepeat(player, "harvest:" + name, window)) {
            return;
        }
        ActionEvents::sendAction(player, "harvest", std::format("The player gathers {}.", name),
            {{"item_name", name}, {"item_rid", ReferenceResolver::toRid(argProduce->GetFormID())}});
    }
}
