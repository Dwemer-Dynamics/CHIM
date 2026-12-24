// Object NPCs: saved bindings, registration, presence and the reply watch. See ObjectNpcs.h.

#include "features/npcs/ObjectNpcs.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/DialogueResults.h"
#include "features/narrator/NarratorObject.h"
#include "features/npcs/NpcRegistration.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"
#include "features/speech/SpeakerManager.h"
#include "features/voices/VoiceSampleList.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "skyrim/PluginForms.h"

#include <algorithm>
#include <cmath>

namespace chim {
    namespace {
        using Json = nlohmann::json;

        // Trims spaces and refuses control characters (line breaks only where argLines allows them), text that is
        // not valid UTF-8 and text longer than argLimit bytes. Returns nothing for a refused or empty text.
        std::optional<std::string> cleanText(std::string argText, std::size_t argLimit, bool argLines) {
            std::erase(argText, '\r');
            const auto first = argText.find_first_not_of(" \t\n");
            if (first == std::string::npos) {
                return std::nullopt;
            }
            argText = argText.substr(first, argText.find_last_not_of(" \t\n") - first + 1);
            const bool control = std::ranges::any_of(argText, [argLines](char argCharacter) {
                const auto byte = static_cast<unsigned char>(argCharacter);
                return (byte < 0x20 && !(argLines && argCharacter == '\n')) || byte == 0x7F;
            });
            if (control || argText.size() > argLimit) {
                return std::nullopt;
            }
            try {
                // The strict dump refuses text that is not valid UTF-8, which the server could not store.
                (void)Json(argText).dump();
            } catch (const Json::type_error&) {
                return std::nullopt;
            }
            return argText;
        }

        // Distance from the player to argReference in game units; 0 when either position is unusable.
        float distanceToPlayer(const RE::TESObjectREFR& argReference) {
            const auto* player = RE::PlayerCharacter::GetSingleton();
            if (!player) {
                return 0.0f;
            }
            const auto distance = player->GetPosition().GetDistance(argReference.GetPosition());
            return std::isfinite(distance) ? distance : 0.0f;
        }

        // A generic vanilla voice type the picker offers: a male or female voice of the bundled list, never a unique one.
        bool isGenericVoice(std::string_view argVoice) {
            if ((!argVoice.starts_with("male") && !argVoice.starts_with("female")) || argVoice.find("unique") != std::string_view::npos) {
                return false;
            }
            return std::ranges::any_of(VoiceSampleList::SAMPLES, [argVoice](const auto& argSample) { return argSample.first == argVoice; });
        }
    }

    std::string ObjectNpcs::create(const LoadSession& argSession, const Json& argBinding, std::string argName, std::string argBio,
        bool argPrivate, const std::string& argVoice) {
        // 1. The texts the player typed; the name is locked from now on, so it must be usable as written.
        const auto name = cleanText(std::move(argName), MAX_NAME_BYTES, false);
        if (!name) {
            return "Type a name of up to 120 characters for the new NPC.";
        }
        const bool bioTyped = argBio.find_first_not_of(" \t\r\n") != std::string::npos;
        const auto cleanedBio = cleanText(std::move(argBio), MAX_BIO_BYTES, true);
        if (bioTyped && !cleanedBio) {
            return "The bio is too long or holds characters CHIM cannot keep.";
        }
        const std::string bio = cleanedBio.value_or(std::string());
        if (!argVoice.empty() && !isGenericVoice(argVoice)) {
            return "Choose a voice from the list.";
        }
        if (!LoadEpoch::matches(argSession)) {
            return DialogueRequests::NOT_READY_NOTICE;
        }
        // 2. The exact object must still be there; its binding never changes afterwards.
        bool held = false;
        const auto found = NarratorObject::find(argBinding, held);
        if (!found) {
            return "The object is no longer available. Reopen chat while aiming at it.";
        }
        Entry entry{argBinding, *name, bio};
        entry.isPrivate = argPrivate;
        entry.voice = argVoice;
        {
            std::lock_guard lock(mutex);
            dropRefused();
            if (std::ranges::any_of(entries, [&argBinding](const Entry& argEntry) { return argEntry.binding == argBinding; })) {
                return "This object is already an NPC.";
            }
            if (entries.size() >= MAX_ENTRIES) {
                return "This save already has the most object NPCs CHIM keeps.";
            }
        }
        // 3. Registered like any NPC; activation "manual" makes the server activate it at once.
        if (!registerEntry(entry, found->reference, found->base)) {
            return "CHIM could not send the new NPC to the server. Try again.";
        }
        bool glow = false;
        if (auto* reference = held ? nullptr : RE::TESForm::LookupByID<RE::TESObjectREFR>(found->reference)) {
            // The custom name goes with the item into the inventory and back out, which is how a carried or dropped
            // object NPC is found again.
            entry.previousName = Text::from(reference->GetDisplayFullName());
            reference->SetDisplayName(RE::BSFixedString(entry.name), true);
            // A short Soul Trap glow (Skyrim.esm SoulTrapFXShader) shows which item became the NPC; nothing plays when
            // it is missing.
            constexpr RE::FormID SOUL_TRAP_SHADER = 0x0506D7;
            auto* data = RE::TESDataHandler::GetSingleton();
            if (auto* shader = data ? PluginForms::lookup<RE::TESEffectShader>(*data, SOUL_TRAP_SHADER, "Skyrim.esm") : nullptr) {
                glow = reference->ApplyEffectShader(shader, 2.0f) != nullptr;
            }
        }
        {
            std::lock_guard lock(mutex);
            entries.push_back(std::move(entry));
        }
        spdlog::info("object_npc_created reference={:08X} base={:08X} held={} private={} voice={} glow={}", found->reference, found->base, held,
            argPrivate, argVoice.empty() ? "random" : argVoice, glow);
        return {};
    }

    bool ObjectNpcs::isBound(const Json& argBinding) {
        // Plain comparison of the stored binding; no game object is read.
        std::lock_guard lock(mutex);
        dropRefused();
        return std::ranges::any_of(entries, [&argBinding](const Entry& argEntry) { return argEntry.binding == argBinding; });
    }

    RE::SpellItem* ObjectNpcs::powerSpell() {
        // A lesser power whose only effect is the CHIM power effect. Anything else is not this record.
        constexpr RE::FormID POWER_LOCAL_ID = 0x8B1;
        constexpr RE::FormID POWER_EFFECT_LOCAL_ID = 0x8B2;
        auto* data = RE::TESDataHandler::GetSingleton();
        auto* spell = data ? PluginForms::lookup<RE::SpellItem>(*data, POWER_LOCAL_ID, "CHIM.esp") : nullptr;
        auto* effect = data ? PluginForms::lookup<RE::EffectSetting>(*data, POWER_EFFECT_LOCAL_ID, "CHIM.esp") : nullptr;
        if (!spell || !effect || spell->GetSpellType() != RE::MagicSystem::SpellType::kLesserPower || spell->effects.size() != 1 ||
            !spell->effects[0] || spell->effects[0]->baseEffect != effect) {
            return nullptr;
        }
        return spell;
    }

    void ObjectNpcs::grantPower() {
        if (!ActorCondition::onMainThread()) {
            return;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* power = powerSpell();
        if (!player) {
            return;
        }
        if (!power) {
            spdlog::warn("object_npc_power_unavailable reason=records_missing");
            return;
        }
        if (!player->HasSpell(power)) {
            player->AddSpell(power);
            spdlog::info("object_npc_power_granted spell={:08X}", power->GetFormID());
        }
    }

    void ObjectNpcs::registerAll() {
        // Each load starts with an empty agent registry, so every resolvable object NPC is registered again. One that
        // does not resolve yet keeps its entry and is registered once it loads (addressed, around).
        if (!ActorCondition::onMainThread()) {
            return;
        }
        std::lock_guard lock(mutex);
        std::size_t registered = 0;
        for (auto& entry : entries) {
            entry.rid.clear();
            if (resolve(entry)) {
                ++registered;
            }
        }
        if (!entries.empty()) {
            spdlog::info("object_npcs_registered count={} saved={}", registered, entries.size());
        }
    }

    void ObjectNpcs::refreshNames() {
        // Re-resolve the saved plugin/local IDs and base after cell loads. Never rename an entire base record.
        if (!ActorCondition::onMainThread() || !LoadEpoch::ready()) {
            return;
        }
        std::lock_guard lock(mutex);
        for (auto entry = entries.begin(); entry != entries.end();) {
            resolve(*entry);
            const auto agent = AgentRegistry::get().find(entry->rid);
            const bool removed = agent && agent->state == Agent::State::REJECTED && agent->reason == "object_removed";
            if (!agent || (!removed && agent->state != Agent::State::MANAGED)) {
                ++entry;
                continue;
            }
            const auto object = presence(*entry);
            // A carried object keeps its name on the inventory item; only a world reference is renamed here.
            auto* reference = object && object->location != 0 ? RE::TESForm::LookupByID<RE::TESObjectREFR>(object->location) : nullptr;
            if (!reference) {
                ++entry;
                continue;
            }
            const auto current = Text::from(reference->GetDisplayFullName());
            if (removed && current != entry->name) {
                entry = entries.erase(entry);
                continue;
            }
            if (entry->previousName.empty()) {
                entry->previousName = current == entry->name ? Text::from(reference->GetBaseObject()->GetName()) : current;
            }
            const auto& wanted = removed ? entry->previousName : entry->name;
            // SetDisplayName uses the reference's extra text data. Retry a failed restoration on the next check.
            if (current != wanted && !reference->SetDisplayName(RE::BSFixedString(wanted), true)) {
                ++entry;
                continue;
            }
            if (removed) {
                entry = entries.erase(entry);
            } else {
                entry->characterId = agent->characterId;
                ++entry;
            }
        }
    }

    bool ObjectNpcs::registerEntry(Entry& argEntry, RE::FormID argReference, RE::FormID argBase) {
        // The stored name is always sent, never the item's display name, so a runtime reference keeps its NPC.
        Agent agent;
        agent.rid = ReferenceResolver::toRid(argReference);
        agent.baseRid = ReferenceResolver::toRid(argBase);
        if (!ReferenceResolver::isRuntimeForm(argReference)) {
            agent.plugin = ReferenceResolver::owningPlugin(argReference);
        }
        agent.name = argEntry.name;
        agent.characterId = argEntry.characterId;
        if (const auto* base = RE::TESForm::LookupByID<RE::TESBoundObject>(argBase)) {
            agent.className = Text::limit(Text::from(base->GetName()), 96);
        }
        agent.kind = NpcRegistration::OBJECT_KIND;
        agent.bio = argEntry.bio;
        agent.isPrivate = argEntry.isPrivate;
        // A picked voice is stored once on the server before any random one; later registrations keep the stored voice.
        agent.voiceId = argEntry.voice;
        agent.activation = NpcRegistration::MANUAL_ACTIVATION;
        agent.gamets = SaveState::currentGamets();
        argEntry.rid = agent.rid;
        if (const auto known = AgentRegistry::get().find(agent.rid); known && known->kind == NpcRegistration::OBJECT_KIND &&
            known->state != Agent::State::REJECTED) {
            return true;
        }
        return NpcRegistration::registerObject(agent);
    }

    bool ObjectNpcs::resolve(Entry& argEntry) {
        // An entry registers at most once per load: registerEntry fills rid even when the queue refuses it.
        if (!argEntry.rid.empty()) {
            return true;
        }
        // The server knows the NPC by its original reference, wherever the item is now.
        const auto identity = NarratorObject::identity(argEntry.binding);
        bool held = false;
        return identity && NarratorObject::find(place(argEntry), held, argEntry.name) &&
               registerEntry(argEntry, identity->reference, identity->base);
    }

    const Json& ObjectNpcs::place(const Entry& argEntry) {
        return argEntry.moved.is_null() ? argEntry.binding : argEntry.moved;
    }

    void ObjectNpcs::dropRefused() {
        // Only an entry the server never accepted is dropped; one it accepted before keeps its NPC through a failed
        // request, which is retried next load.
        std::erase_if(entries, [](const Entry& argEntry) {
            if (argEntry.rid.empty() || argEntry.characterId > 0) {
                return false;
            }
            const auto agent = AgentRegistry::get().find(argEntry.rid);
            if (!agent || agent->state != Agent::State::REJECTED) {
                return false;
            }
            spdlog::info("object_npc_dropped rid={} reason=refused", argEntry.rid);
            return true;
        });
    }

    std::optional<ObjectNpcPresence> ObjectNpcs::presence(const Entry& argEntry) {
        // Only an entry registered in this load, found on its world reference or carried by the player, is present.
        const auto identity = ReferenceResolver::parseRid(argEntry.rid);
        if (!identity) {
            return std::nullopt;
        }
        bool held = false;
        const auto found = NarratorObject::find(place(argEntry), held, argEntry.name);
        if (!found) {
            return std::nullopt;
        }
        if (held && !argEntry.talkWhileCarried) {
            return std::nullopt;
        }
        auto* world = held ? nullptr : RE::TESForm::LookupByID<RE::TESObjectREFR>(found->reference);
        if (!held && !world) {
            return std::nullopt;
        }
        return ObjectNpcPresence{*identity, found->base, argEntry.rid, argEntry.name, held, world ? distanceToPlayer(*world) : 0.0f,
            argEntry.isPrivate, world ? found->reference : 0};
    }

    std::optional<ObjectNpcPresence> ObjectNpcs::addressed(const NarratorObjectSelection* argSelection, bool argAllowHeld) {
        std::optional<ObjectNpcPresence> held;
        // The binding rules decide: the crosshair, the one held entry, or the paused chat's own object.
        if (!ActorCondition::onMainThread()) {
            return std::nullopt;
        }
        std::lock_guard lock(mutex);
        for (auto& entry : entries) {
            resolve(entry);
            auto found = presence(entry);
            if (!found) {
                continue;
            }
            if (!found->held) {
                if (NarratorObject::locate(place(entry), argSelection, entry.name)) {
                    return found;
                }
                continue;
            }
            // Keep looking for an aimed item even when a held item registered first.
            if (argAllowHeld && !held) {
                held = std::move(found);
            }
        }
        return held;
    }

    std::vector<ObjectNpcPresence> ObjectNpcs::around(float argRadius) {
        // A held object is always within hearing; a world object only within argRadius.
        std::vector<ObjectNpcPresence> found;
        if (!ActorCondition::onMainThread()) {
            return found;
        }
        std::lock_guard lock(mutex);
        for (auto& entry : entries) {
            resolve(entry);
            if (auto object = presence(entry); object && (object->held || object->distance <= argRadius)) {
                found.push_back(std::move(*object));
            }
        }
        return found;
    }

    RE::TESObjectREFR* ObjectNpcs::speaker(RE::FormID argSpeakerId, std::string& argName) {
        // Matched by this load's rid first, so only the one entry is located for each spoken frame.
        if (!ActorCondition::onMainThread() || argSpeakerId == 0) {
            return nullptr;
        }
        const auto rid = ReferenceResolver::toRid(argSpeakerId);
        std::lock_guard lock(mutex);
        const auto entry = std::ranges::find(entries, rid, &Entry::rid);
        if (entry == entries.end()) {
            return nullptr;
        }
        const auto found = presence(*entry);
        if (!found) {
            return nullptr;
        }
        argName = entry->name;
        if (found->held) {
            return RE::PlayerCharacter::GetSingleton();
        }
        return RE::TESForm::LookupByID<RE::TESObjectREFR>(found->location);
    }

    void ObjectNpcs::watchReply(const ObjectNpcPresence& argObject, const LoadSession& argSession) {
        // One watch at a time, as only the newest player line is answered.
        std::lock_guard lock(mutex);
        watch = Watch{argObject.reference, argObject.base, argObject.location, argSession.localEpoch, std::chrono::steady_clock::now() + REPLY_WATCH};
    }

    void ObjectNpcs::onObjectChanged(RE::FormID argReference, RE::FormID argBase) {
        // The exact reference leaving, or any container change of its base, ends the reply. A Rechat
        // exchange the object takes part in ends by the same rule.
        DialogueResults::onObjectChanged(argReference, argBase);
        RE::FormID reference = 0;
        {
            std::lock_guard lock(mutex);
            if (!watch || ((argReference == 0 || (argReference != watch->reference && argReference != watch->location)) &&
                              (argBase == 0 || argBase != watch->base))) {
                return;
            }
            const bool current = watch->epoch == LoadEpoch::ready() && std::chrono::steady_clock::now() < watch->deadline;
            reference = watch->reference;
            watch.reset();
            if (!current) {
                return;
            }
        }
        SpeakerManager::get().stopSpeaker(reference);
        // The server is asked from the game thread, as every other reply cancel is.
        if (const auto* tasks = SKSE::GetTaskInterface()) {
            GameTask::add(tasks, []() { DialogueRequests::cancelObjectReply(); });
        }
        spdlog::info("object_npc_reply_cancelled reference={:08X} reason=object_changed", reference);
    }

    void ObjectNpcs::onDropped(RE::RefHandle argHandle, RE::FormID argBase) {
        // The drop is still running when its event arrives, so the dropped item is looked for in the next task: the
        // event's reference, else the references of the base near the player.
        GameTask::add(SKSE::GetTaskInterface(), [argHandle, argBase, epoch = LoadEpoch::ready()] {
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (!LoadEpoch::isReady(epoch) || !player) {
                return;
            }
            std::vector<RE::NiPointer<RE::TESObjectREFR>> candidates;
            if (RE::NiPointer<RE::TESObjectREFR> dropped; argHandle != 0 && RE::TESObjectREFR::LookupByHandle(argHandle, dropped) && dropped) {
                candidates.push_back(std::move(dropped));
            }
            auto* cell = player->GetParentCell();
            if (candidates.empty() && cell) {
                // The visitor holds the cell's lock, so the references are only collected there. Outdoors a persistent
                // reference belongs to the world's persistent cell.
                const auto collect = [&candidates, argBase](RE::TESObjectREFR* argReference) {
                    const auto* base = argReference ? argReference->GetBaseObject() : nullptr;
                    if (base && base->GetFormID() == argBase && !argReference->IsDeleted()) {
                        candidates.emplace_back(argReference);
                    }
                    return candidates.size() < MAX_ENTRIES ? RE::BSContainer::ForEachResult::kContinue : RE::BSContainer::ForEachResult::kStop;
                };
                const auto origin = player->GetPosition();
                cell->ForEachReferenceInRange(origin, DROP_DISTANCE, collect);
                const auto* world = cell->IsInteriorCell() ? nullptr : player->GetWorldspace();
                if (world && world->persistentCell && world->persistentCell != cell) {
                    world->persistentCell->ForEachReferenceInRange(origin, DROP_DISTANCE, collect);
                }
            }
            std::lock_guard lock(mutex);
            for (auto& entry : entries) {
                const auto identity = NarratorObject::identity(entry.binding);
                if (!identity || identity->base != argBase) {
                    continue;
                }
                // An entry still carried, or lying somewhere in the world, was not the item dropped.
                bool held = false;
                if (NarratorObject::find(place(entry), held, entry.name)) {
                    continue;
                }
                const auto dropped = std::ranges::find_if(candidates, [&entry](const auto& argCandidate) {
                    return Text::from(argCandidate->GetDisplayFullName()) == entry.name;
                });
                if (dropped == candidates.end()) {
                    const auto seen = candidates.empty() ? std::string() : Text::limit(Text::from(candidates.front()->GetDisplayFullName()), 64);
                    spdlog::info("object_npc_drop_unmatched rid={} handle={:08X} candidates={} first_name=\"{}\"", entry.rid, argHandle,
                        candidates.size(), seen);
                    continue;
                }
                const auto droppedId = (*dropped)->GetFormID();
                if (identity->reference == droppedId) {
                    entry.moved = nullptr;
                } else if (ReferenceResolver::isRuntimeForm(droppedId)) {
                    entry.moved = {{"ref_plugin", nullptr}, {"ref_id", ReferenceResolver::toRid(droppedId)},
                        {"base_plugin", entry.binding["base_plugin"]}, {"base_id", entry.binding["base_id"]}};
                } else {
                    continue;
                }
                spdlog::info("object_npc_moved rid={} reference={:08X} from_event={}", entry.rid, droppedId, argHandle != 0);
                return;
            }
        });
    }

    void ObjectNpcs::onLineEnded(RE::FormID argSpeakerId) {
        // The reply was heard (or stopped); later moves of the object no longer cancel anything.
        std::lock_guard lock(mutex);
        if (watch && watch->reference == argSpeakerId) {
            watch.reset();
        }
    }

    void ObjectNpcs::write(SKSE::SerializationInterface& argInterface) {
        // One JSON text: [{binding, name, bio, character_id, previous_name, private, talk_while_carried, voice}]. Nothing is written while the
        // save has no object NPC.
        Json saved = Json::array();
        {
            std::lock_guard lock(mutex);
            dropRefused();
            for (auto& entry : entries) {
                if (const auto agent = entry.rid.empty() ? std::nullopt : AgentRegistry::get().find(entry.rid);
                    agent && agent->state == Agent::State::MANAGED && agent->characterId > 0) {
                    entry.characterId = agent->characterId;
                }
                saved.push_back({{"binding", entry.binding}, {"name", entry.name}, {"bio", entry.bio}, {"character_id", entry.characterId},
                    {"previous_name", entry.previousName}, {"private", entry.isPrivate}, {"talk_while_carried", entry.talkWhileCarried},
                    {"voice", entry.voice}});
                if (!entry.moved.is_null()) {
                    saved.back()["moved"] = entry.moved;
                }
            }
        }
        if (saved.empty()) {
            return;
        }
        const auto text = saved.dump();
        const auto length = static_cast<std::uint32_t>(text.size());
        if (!argInterface.OpenRecord(RECORD_TYPE, RECORD_VERSION) || !argInterface.WriteRecordData(&length, sizeof(length)) ||
            !argInterface.WriteRecordData(text.data(), length)) {
            spdlog::error("object_npcs_write_failed count={}", saved.size());
        }
    }

    void ObjectNpcs::read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength) {
        // A malformed record loads no object NPC rather than a guessed one.
        std::lock_guard lock(mutex);
        entries.clear();
        watch.reset();
        std::uint32_t length = 0;
        if (argVersion != RECORD_VERSION || argLength < sizeof(length) || argInterface.ReadRecordData(&length, sizeof(length)) != sizeof(length) ||
            length > MAX_RECORD_BYTES || argLength != sizeof(length) + length) {
            spdlog::warn("object_npcs_record_skipped version={} length={}", argVersion, argLength);
            return;
        }
        std::string text(length, '\0');
        if (argInterface.ReadRecordData(text.data(), length) != length) {
            spdlog::error("object_npcs_read_failed length={}", length);
            return;
        }
        const auto saved = Json::parse(text, nullptr, false);
        if (!saved.is_array()) {
            spdlog::warn("object_npcs_record_skipped reason=not_a_list");
            return;
        }
        for (const auto& row : saved) {
            if (entries.size() >= MAX_ENTRIES || !row.is_object() || !row.contains("binding") || !row["binding"].is_object() ||
                !row.value("name", Json()).is_string() || !row.value("bio", Json()).is_string() || !row.value("character_id", Json()).is_number_integer()) {
                continue;
            }
            entries.push_back(Entry{row["binding"], row["name"].get<std::string>(), row["bio"].get<std::string>(), row["character_id"].get<std::int64_t>()});
            if (row.contains("previous_name") && row["previous_name"].is_string()) {
                entries.back().previousName = row["previous_name"].get<std::string>();
            }
            // A save made before private and voice existed has neither: the object is public with the voice it has.
            entries.back().isPrivate = row.value("private", Json()).is_boolean() && row["private"].get<bool>();
            // A save made before Talk while carried existed lets it talk while carried.
            entries.back().talkWhileCarried = !row.value("talk_while_carried", Json()).is_boolean() || row["talk_while_carried"].get<bool>();
            if (row.contains("voice") && row["voice"].is_string() && isGenericVoice(row["voice"].get<std::string>())) {
                entries.back().voice = row["voice"].get<std::string>();
            }
            // Only a save whose object was dropped after being carried has one; NarratorObject checks its shape.
            if (row.contains("moved") && row["moved"].is_object()) {
                entries.back().moved = row["moved"];
            }
        }
        spdlog::info("object_npcs_loaded count={}", entries.size());
    }

    void ObjectNpcs::applySettings(std::int64_t argCharacterId, const std::string& argRid, const Json& argSettings) {
        if (!argSettings.is_object() || !argSettings.value("private", Json()).is_boolean() ||
            !argSettings.value("talk_while_carried", Json()).is_boolean()) {
            spdlog::warn("object_npc_settings_ignored character_id={} rid={} reason=malformed", argCharacterId, argRid);
            return;
        }
        std::lock_guard lock(mutex);
        const auto entry = std::ranges::find_if(entries, [argCharacterId, &argRid](const Entry& argEntry) {
            return (argCharacterId > 0 && argEntry.characterId == argCharacterId) || (!argRid.empty() && argEntry.rid == argRid);
        });
        if (entry == entries.end()) {
            spdlog::info("object_npc_settings_ignored character_id={} rid={} reason=not_in_save", argCharacterId, argRid);
            return;
        }
        entry->isPrivate = argSettings["private"].get<bool>();
        entry->talkWhileCarried = argSettings["talk_while_carried"].get<bool>();
        spdlog::info("object_npc_settings character_id={} rid={} private={} talk_while_carried={}", argCharacterId, entry->rid, entry->isPrivate,
            entry->talkWhileCarried);
    }

    void ObjectNpcs::reset() {
        // The entries belong to the game being left.
        std::lock_guard lock(mutex);
        entries.clear();
        watch.reset();
    }
}
