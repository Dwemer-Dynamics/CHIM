// People near a Background Life NPC, and their registration with CHIM. See BglNearbyRpc.h.
// Nearby pairs with explicit permission also support load-bound combat outcomes and loot.

#include "features/bgl/BglNearbyRpc.h"

#include "core/Text.h"
#include "core/Uuid.h"
#include "features/bgl/BglDrive.h"
#include "features/bgl/BglEconomyRpc.h"
#include "features/bgl/BglRoster.h"
#include "features/npcs/NpcRegistration.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/PlayerFollowers.h"
#include "skyrim/PluginForms.h"

#include <algorithm>
#include <climits>
#include <cmath>
#include <deque>
#include <format>
#include <map>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    namespace {
        // One person found near the NPC, with the distance used to sort the answer.
        struct Neighbour {
            float distance = 0.0f;
            nlohmann::json entry;
        };

        // The actor a reference names ({plugin, refid} or {rid}); nullopt for a malformed reference,
        // a null pointer for one that names no actor.
        std::optional<RE::Actor*> actorOf(const nlohmann::json& argReference) {
            if (!argReference.is_object()) {
                return std::nullopt;
            }
            const auto plugin = argReference.value("plugin", nlohmann::json());
            const auto refid = argReference.value("refid", nlohmann::json());
            const auto rid = argReference.value("rid", nlohmann::json());
            if (plugin.is_string() && refid.is_string()) {
                const auto local = ReferenceResolver::parseRid(refid.get<std::string>());
                return local ? std::optional(ReferenceResolver::findActor(plugin.get<std::string>(), *local)) : std::nullopt;
            }
            if (rid.is_string()) {
                const auto formId = ReferenceResolver::parseRid(rid.get<std::string>());
                return formId ? std::optional(ReferenceResolver::findActor(*formId)) : std::nullopt;
            }
            return std::nullopt;
        }

        // What the server needs to describe and register one person: the npc.add identity fields, the
        // distance and three roles the game knows.
        nlohmann::json describe(RE::Actor& argActor, float argDistance) {
            auto*          base = argActor.GetActorBase();
            nlohmann::json entry = {
                {"rid", ReferenceResolver::toRid(argActor.GetFormID())},
                {"name", Text::limit(Text::from(argActor.GetDisplayFullName()), NpcRegistration::MAX_NAME_LENGTH)},
                {"distance", std::lround(argDistance)},
                {"loaded", argActor.Is3DLoaded()},
                {"guard", argActor.IsGuard()},
                {"merchant", BglEconomyRpc::vendorFactionOf(argActor) != nullptr},
                {"follower", PlayerFollowers::isFollower(argActor)},
            };
            if (base) {
                entry["base_rid"] = ReferenceResolver::toRid(base->GetFormID());
                entry["gender"] = base->GetSex() == RE::SEX::kFemale ? "female" : "male";
                if (base->npcClass) {
                    entry["class"] = Text::limit(base->npcClass->GetFullName(), NpcRegistration::MAX_DETAIL_LENGTH);
                }
            }
            if (const auto* race = argActor.GetRace()) {
                entry["race"] = Text::limit(race->GetFormEditorID(), NpcRegistration::MAX_DETAIL_LENGTH);
            }
            return entry;
        }

        // An actor reference as the server keys it: {plugin, refid}, or {rid} for one made at run time.
        nlohmann::json actorReference(RE::FormID argFormId) {
            if (ReferenceResolver::isRuntimeForm(argFormId)) {
                return {{"rid", ReferenceResolver::toRid(argFormId)}};
            }
            return {{"plugin", ReferenceResolver::owningPlugin(argFormId)}, {"refid", std::format("{:08X}", ReferenceResolver::localFormId(argFormId))}};
        }

        // True when argOther may talk with argNpc: a living, enabled, adult person CHIM manages the kind
        // of, not the player, not fighting and not hostile to the NPC.
        bool mayTalk(RE::Actor& argNpc, RE::Actor& argOther) {
            return &argOther != &argNpc && !argOther.IsPlayerRef() && !argOther.IsDead() && !argOther.IsDisabled() &&
                !argOther.IsDeleted() && !argOther.IsChild() && !argOther.IsInCombat() && !argOther.IsHostileToActor(&argNpc) &&
                NpcRegistration::isAllowedKind(&argOther);
        }
    }

    // A separate set of handlers for the stable, enrolled subset of nearby actors.
    namespace encounters {
        using Json = nlohmann::json;
        constexpr std::int64_t SIX_HOURS = 2'500'000;
        constexpr std::size_t MAX_OBSERVATIONS = 64;
        constexpr std::size_t MAX_RECEIPTS = 2048;

        // Keep only ids and plain values between calls. A fresh observation identifies one fight.
        struct Observation {
            std::string id;
            std::int64_t time;
            RE::FormID anchor = 0;
            std::map<RE::FormID, std::set<RE::FormID>> belongings;
            std::map<RE::FormID, std::string> outcomes;
            std::set<RE::FormID> transferred;
        };

        struct Receipt {
            Json request;
            Json result;
        };

        // No receipt eviction within a load. A full log refuses new effects until the next load.
        struct Session {
            std::string id;
            std::deque<Observation> observations;
            std::map<std::string, Receipt> receipts;
        };

        // Resolve a stable reference in both directions. Never accept a runtime form or an alias of a local id.
        RE::TESForm* resolve(const Json& key, const char* field) {
            auto* data = RE::TESDataHandler::GetSingleton();
            const auto plugin = key.at("plugin").get<std::string>();
            const auto local = ReferenceResolver::parseRid(key.at(field).get<std::string>());
            if (!data || !local || !*local || *local > 0xFFFFFF || plugin.empty() || key.size() != 2) {
                return nullptr;
            }
            auto* form = PluginForms::lookup(*data, *local, plugin);
            if (!form || form->IsDeleted() || ReferenceResolver::isRuntimeForm(form->GetFormID()) ||
                ReferenceResolver::localFormId(form->GetFormID()) != *local ||
                Text::folded(ReferenceResolver::owningPlugin(form->GetFormID())) != Text::folded(plugin)) {
                return nullptr;
            }
            return form;
        }

        // Reject quest aliases even when they do not confer essential status. Both ends must still be enrolled.
        RE::Actor* participant(const Json& key) {
            auto* form = resolve(key, "refid");
            auto* actor = form ? form->As<RE::Actor>() : nullptr;
            auto* base = actor ? actor->GetActorBase() : nullptr;
            if (!base || actor->IsPlayerRef() || actor->IsChild() || actor->IsDisabled() || !actor->Is3DLoaded() ||
                !actor->GetParentCell() || !BglRoster::contains(actor->GetFormID()) || actor->IsCommandedActor() ||
                actor->IsSummoned() || actor->IsInCombat() || actor->GetCurrentScene() || PlayerFollowers::isFollower(*actor) ||
                actor->IsEssential() || actor->IsProtected() || base->IsEssential() || base->IsProtected() ||
                actor->extraList.HasType(RE::ExtraDataType::kAliasInstanceArray)) {
                return nullptr;
            }
            return actor;
        }

        // Interior coordinates only compare within a cell. Exterior actors may straddle a cell boundary.
        bool nearby(RE::Actor& first, RE::Actor& second) {
            const bool sameWorld = first.GetWorldspace() && first.GetWorldspace() == second.GetWorldspace();
            return (first.GetParentCell() == second.GetParentCell() || sameWorld) &&
                first.GetPosition().GetDistance(second.GetPosition()) <= 4096.0f;
        }

        // Plain stacks only. Reject the entire base form if even one unit has an owner, enchantment or other extra data.
        bool plain(RE::TESBoundObject& object, RE::InventoryEntryData& entry) {
            if (!object.GetPlayable() || object.IsDeleted() || object.IsGold() || object.Is(RE::FormType::LeveledItem) ||
                object.Is(RE::FormType::KeyMaster) || entry.IsWorn() || entry.IsQuestObject() || entry.IsEnchanted()) {
                return false;
            }
            if (entry.extraLists) {
                for (auto* list : *entry.extraLists) {
                    if (!list) {
                        return false;
                    }
                    for (const auto& extra : *list) {
                        if (extra.GetType() != RE::ExtraDataType::kCount) {
                            return false;
                        }
                    }
                }
            }
            return true;
        }

        // Observe only eligible nearby actors. Dead sources can be read for loot but never acquire an initiation distance.
        Json observe(const Json& params, Session& session, std::int64_t now) {
            const auto& actors = params.at("actors");
            Observation sample{params.at("request_id").get<std::string>(), now};
            auto* anchor = participant(actors.front());
            Json rows = Json::array();
            for (const auto& key : actors) {
                auto* actor = participant(key);
                const auto health = actor ? ActorCondition::read(actor, false).health : std::nullopt;
                if (!anchor || !actor || !nearby(*anchor, *actor) || (!actor->IsDead() && (!health || health->current <= 0))) {
                    auto row = key;
                    row.update({{"status", "unavailable"}, {"reason", "not_loaded"}});
                    rows.push_back(std::move(row));
                    continue;
                }
                auto row = key;
                const auto id = actor->GetFormID();
                row.update({{"status", "observed"}, {"rid", ReferenceResolver::toRid(id)}, {"is_dead", actor->IsDead()},
                    {"in_party", false}, {"is_essential", false}, {"is_protected", false}, {"level", actor->GetLevel()}});
                if (!actor->IsDead() && !anchor->IsDead()) {
                    sample.anchor = anchor->GetFormID();
                    sample.belongings.try_emplace(id);
                    row["anchor_distance"] = actor->GetPosition().GetDistance(anchor->GetPosition());
                    row["health"] = {{"current", health->current}, {"maximum", health->maximum}};
                }

                Json items = Json::array();
                Json worn = Json::array();
                bool truncated = false;
                int gold = 0;
                for (const auto& [object, data] : actor->GetInventory()) {
                    if (!object || !data.second || data.first <= 0) {
                        continue;
                    }
                    if (object->IsGold()) {
                        gold = data.first;
                        continue;
                    }
                    const auto form = object->GetFormID();
                    const auto plugin = ReferenceResolver::owningPlugin(form);
                    auto name = Text::limit(Text::from(object->GetName()), 160);
                    if (items.size() >= 16 || plugin.empty() || name.empty() || ReferenceResolver::isRuntimeForm(form)) {
                        truncated = true;
                        continue;
                    }
                    const bool equipped = data.second->IsWorn();
                    const bool eligible = plain(*object, *data.second);
                    if (!equipped && !eligible) {
                        truncated = true;
                        continue;
                    }
                    Json item = {{"plugin", plugin}, {"base_id", std::format("{:08X}", ReferenceResolver::localFormId(form))},
                        {"count", data.first}};
                    if (equipped) {
                        worn.push_back(item);
                    } else if (sample.belongings.contains(id)) {
                        sample.belongings.at(id).insert(form);
                    }
                    item.update({{"name", name}, {"equipped", equipped}, {"is_quest_item", data.second->IsQuestObject()}});
                    items.push_back(std::move(item));
                }
                row["inventory"] = {{"items", std::move(items)}, {"gold", gold}, {"truncated", truncated}};
                row["equipment"] = std::move(worn);
                rows.push_back(std::move(row));
            }
            if (actors.size() == 2 && sample.belongings.size() == 2) {
                session.observations.push_back(std::move(sample));
                if (session.observations.size() > MAX_OBSERVATIONS) {
                    session.observations.pop_front();
                }
            }
            return {{"playthrough_id", params.at("playthrough_id")}, {"session_id", params.at("session_id")},
                {"request_id", params.at("request_id")}, {"gamets", now}, {"actors", std::move(rows)}};
        }

        // Apply the reserved injury without healing or dropping a living actor below the nonlethal floor.
        void apply(const Json& params, Observation& sample, Json& reply) {
            auto* actor = participant(params.at("actor"));
            auto* other = participant(params.at("other"));
            if (!actor || !other || actor == other || actor->IsDead() || !nearby(*actor, *other)) {
                return;
            }
            const auto id = actor->GetFormID();
            const auto peer = other->GetFormID();
            if (!sample.belongings.contains(id) || !sample.belongings.contains(peer) || sample.outcomes.contains(id) ||
                (id != sample.anchor && peer != sample.anchor) || (!sample.outcomes.empty() && !sample.outcomes.contains(peer)) ||
                other->IsDead() != (sample.outcomes.contains(peer) && sample.outcomes.at(peer) == "dead")) {
                return;
            }
            const auto health = ActorCondition::read(actor, false).health;
            if (!health || health->current <= 0 || health->current > 1'000'000) {
                return;
            }
            const auto outcome = params.at("outcome").get<std::string>();
            float target = health->current;
            if (outcome == "dead") {
                actor->KillImpl(nullptr, health->current + 1.0f, true, false);
            } else if (outcome == "minor_wound" || outcome == "serious_wound" || outcome == "incapacitated") {
                const float fraction = outcome == "minor_wound" ? 0.65f : outcome == "serious_wound" ? 0.35f : 0.1f;
                target = std::min(target, std::max(1.0f, health->maximum * fraction));
                if (target < health->current) {
                    actor->AsActorValueOwner()->ModActorValue(RE::ACTOR_VALUE_MODIFIER::kDamage, RE::ActorValue::kHealth,
                        target - health->current);
                }
            } else if (outcome != "unhurt" && outcome != "escaped" && outcome != "surrendered") {
                return;
            }
            const float after = actor->AsActorValueOwner()->GetActorValue(RE::ActorValue::kHealth);
            const bool dead = actor->IsDead();
            const bool applied = outcome == "dead" ? dead : !dead && after > 0 && std::abs(after - target) < 0.01f;
            reply["mutated"] = dead || after != health->current;
            reply["dead"] = dead;
            reply["reason"] = "not_exact";
            if (applied) {
                sample.outcomes.emplace(id, outcome);
                reply["status"] = "applied";
                reply["reason"] = nullptr;
            }
            spdlog::info("bgl_encounter_actor actor={:08X} outcome={} health_before={} health_after={} dead={} applied={}",
                id, outcome, health->current, after, dead, applied);
        }

        // Missing stacks count as zero. An ambiguous stack cannot witness either end of a transfer.
        int countOf(RE::Actor& actor, RE::TESBoundObject* item) {
            auto inventory = actor.GetInventory([item](RE::TESBoundObject& object) { return &object == item; });
            const auto found = inventory.find(item);
            if (found == inventory.end() || found->second.first == 0) {
                return 0;
            }
            return found->second.second && plain(*item, *found->second.second) ? found->second.first : -1;
        }

        // One engine transfer, never a remove followed by a grant. An uncertain result stays consumed.
        void loot(const Json& params, Observation& sample, Json& reply) {
            auto* source = participant(params.at("source"));
            auto* recipient = participant(params.at("recipient"));
            auto* form = resolve(params.at("item"), "baseid");
            auto* item = form ? form->As<RE::TESBoundObject>() : nullptr;
            if (!source || !recipient || source == recipient || !item || recipient->IsDead() || !nearby(*source, *recipient) ||
                !sample.outcomes.contains(source->GetFormID()) || !sample.outcomes.contains(recipient->GetFormID()) ||
                !sample.belongings.at(source->GetFormID()).contains(item->GetFormID())) {
                return;
            }
            const auto& outcome = sample.outcomes.at(source->GetFormID());
            if ((outcome != "dead" && outcome != "incapacitated" && outcome != "surrendered") ||
                (outcome == "dead") != source->IsDead()) {
                return;
            }
            const int count = params.at("count").get<int>();
            const int from = countOf(*source, item);
            const int to = countOf(*recipient, item);
            if (count < 1 || count > 999 || from < count || to < 0 || to > INT_MAX - count ||
                !sample.transferred.insert(item->GetFormID()).second) {
                return;
            }
            static_cast<void>(source->RemoveItem(item, count, RE::ITEM_REMOVE_REASON::kStoreInContainer, nullptr, recipient));
            const int remaining = countOf(*source, item);
            const int received = countOf(*recipient, item);
            spdlog::info("bgl_encounter_loot source={:08X} recipient={:08X} item={:08X} from={} to={} remaining={} received={}",
                source->GetFormID(), recipient->GetFormID(), item->GetFormID(), from, to, remaining, received);
            if (remaining < 0 || received < 0) {
                return;
            }
            reply["source_count"] = {{"before", from}, {"after", remaining}};
            reply["recipient_count"] = {{"before", to}, {"after", received}};
            if (from - remaining == count && received - to == count) {
                reply["applied_count"] = count;
                reply["status"] = "applied";
            }
        }

        // Only a server reservation tied to a recent native observation can change the game.
        // Reserve the reply slot before touching the actor so a lost reply never repeats an effect.
        RpcOutcome handle(const Json& params, bool read, bool transfer) {
            RpcOutcome failure;
            const auto load = BglDrive::requireLoad(params, failure);
            if (!load) {
                return failure;
            }
            static Session session;
            if (session.id != load->sessionId) {
                session = Session{load->sessionId};
            }
            const auto now = SaveState::exactGamets();
            const auto id = params.at(read ? "request_id" : "operation_id").get<std::string>();
            if (!now || !Uuid::isValid(id)) {
                return RpcOutcome::failure("bad_params", "Missing game time or operation.");
            }
            if (read) {
                const auto& actors = params.at("actors");
                if (!actors.is_array() || actors.empty() || actors.size() > 6) {
                    return RpcOutcome::failure("bad_params", "Invalid encounter roster.");
                }
                return RpcOutcome::success(observe(params, session, *now));
            }
            auto request = params;
            const auto observationId = params.at("observation_id").get<std::string>();
            const bool allowed = request.at("allowed").get<bool>();
            request.erase("allowed");
            if (auto saved = session.receipts.find(id); saved != session.receipts.end()) {
                if (request != saved->second.request) {
                    return RpcOutcome::failure("bad_params", "Operation changed.");
                }
                auto repeat = saved->second.result;
                repeat["repeat"] = true;
                return RpcOutcome::success(std::move(repeat));
            }
            auto result = request;
            result["repeat"] = false;
            result["gamets"] = *now;
            if (transfer) {
                const Json unknown = {{"before", nullptr}, {"after", nullptr}};
                result.update({{"status", "unknown"}, {"requested_count", params.at("count")}, {"applied_count", nullptr},
                    {"source_count", unknown}, {"recipient_count", unknown}});
            } else {
                result.update({{"status", "failed"}, {"reason", "target_changed"}, {"intended_outcome", params.at("outcome")},
                    {"applied_outcome", params.at("outcome")}, {"downgraded", false}, {"dead", false}, {"mutated", false}});
            }
            if (session.receipts.size() >= MAX_RECEIPTS) {
                return RpcOutcome::success(std::move(result));
            }
            auto& reply = session.receipts.emplace(id, Receipt{std::move(request), std::move(result)}).first->second.result;
            for (auto& sample : session.observations) {
                if (allowed && sample.id == observationId && *now >= sample.time && *now - sample.time <= SIX_HOURS) {
                    if (transfer) {
                        loot(params, sample, reply);
                    } else {
                        apply(params, sample, reply);
                    }
                    break;
                }
            }
            spdlog::info("bgl_encounter_receipt operation={} status={}", id, reply.at("status").get<std::string>());
            return RpcOutcome::success(reply);
        }
    }

    void BglNearbyRpc::install() {
        // Both read actors and their cells, which only the game thread may do.
        RpcDispatcher::get().add(NEARBY_METHOD, RpcDispatcher::Thread::Game, getNearby);
        RpcDispatcher::get().add(REGISTER_METHOD, RpcDispatcher::Thread::Game, registerNpc);
        RpcDispatcher::get().add(FIND_METHOD, RpcDispatcher::Thread::Game, findActors);
        // Writes and their observations expire on disconnect or load before running on a player update.
        auto& dispatcher = RpcDispatcher::get();
        dispatcher.add("bgl.encounter.observe", RpcDispatcher::Thread::BoundGame, [](const nlohmann::json& params) {
            return encounters::handle(params, true, false);
        });
        dispatcher.add("bgl.encounter.apply", RpcDispatcher::Thread::BoundGame, [](const nlohmann::json& params) {
            return encounters::handle(params, false, false);
        });
        dispatcher.add("bgl.encounter.loot", RpcDispatcher::Thread::BoundGame, [](const nlohmann::json& params) {
            return encounters::handle(params, false, true);
        });
    }

    RpcOutcome BglNearbyRpc::findActors(const nlohmann::json& argParams) {
        // 1. Every actor reference in the game's form map is read once under the map's read lock; persistent
        //    NPCs of cells far from the player are there too. The player and deleted references are left out.
        // 2. A match is a display name equal to the asked one, ignoring ASCII case and outer spaces.
        // 3. Loaded actors come first, then by FormID, at most the limit; truncated says more matched.
        const auto name = argParams.value("name", nlohmann::json());
        if (!name.is_string() || name.get<std::string>().size() > MAX_FIND_NAME || Text::folded(name.get<std::string>()).empty()) {
            return RpcOutcome::failure("bad_params", "name must be a text of 1 to 255 characters.");
        }
        std::size_t limit = DEFAULT_FIND_LIMIT;
        if (argParams.contains("limit")) {
            const auto value = argParams["limit"];
            if (!value.is_number_integer() || value.get<std::int64_t>() < 1 || value.get<std::int64_t>() > static_cast<std::int64_t>(MAX_FIND_LIMIT)) {
                return RpcOutcome::failure("bad_params", "limit must be an integer from 1 to 20.");
            }
            limit = static_cast<std::size_t>(value.get<std::int64_t>());
        }
        const auto wanted = Text::folded(name.get<std::string>());
        std::vector<RE::Actor*> matches;
        {
            const auto& [forms, lock] = RE::TESForm::GetAllForms();
            const RE::BSReadLockGuard guard(lock);
            if (forms) {
                for (const auto& [formId, form] : *forms) {
                    auto* actor = form ? form->As<RE::Actor>() : nullptr;
                    if (actor && !actor->IsPlayerRef() && !actor->IsDeleted() && Text::folded(Text::from(actor->GetDisplayFullName())) == wanted) {
                        matches.push_back(actor);
                    }
                }
            }
        }
        std::sort(matches.begin(), matches.end(), [](RE::Actor* argLeft, RE::Actor* argRight) {
            const bool leftLoaded = argLeft->Is3DLoaded();
            const bool rightLoaded = argRight->Is3DLoaded();
            return leftLoaded != rightLoaded ? leftLoaded : argLeft->GetFormID() < argRight->GetFormID();
        });
        nlohmann::json actors = nlohmann::json::array();
        for (std::size_t index = 0; index < matches.size() && index < limit; ++index) {
            auto* actor = matches[index];
            actors.push_back({
                {"actor", actorReference(actor->GetFormID())},
                {"name", Text::from(actor->GetDisplayFullName())},
                {"loaded", actor->Is3DLoaded()},
                {"dead", actor->IsDead()},
                {"disabled", actor->IsDisabled()},
            });
        }
        spdlog::info("bgl_actor_find matched={} listed={}", matches.size(), actors.size());
        return RpcOutcome::success({{"actors", std::move(actors)}, {"truncated", matches.size() > limit}});
    }

    RpcOutcome BglNearbyRpc::getNearby(const nlohmann::json& argParams) {
        // 1. The NPC and the place it is in: an interior cell, or a worldspace outdoors.
        // 2. Every actor of the four process lists, in the same interior cell, or outdoors in the same
        //    worldspace within the radius. Low-process actors are persistent NPCs in cells away from the
        //    player; their cell and position are kept by the game, so they count as well.
        // 3. The nearest first, at most the limit.
        const auto found = actorOf(argParams.value("actor", nlohmann::json()));
        if (!found) {
            return RpcOutcome::failure("bad_params", "actor needs plugin and refid, or rid.");
        }
        auto* npc = *found;
        if (!npc) {
            return RpcOutcome::failure("actor_not_found", "No actor matches the reference.");
        }
        float radius = DEFAULT_RADIUS;
        if (argParams.contains("radius")) {
            const auto value = argParams["radius"];
            if (!value.is_number() || value.get<double>() <= 0.0 || value.get<double>() > MAX_RADIUS) {
                return RpcOutcome::failure("bad_params", "radius must be a number above 0 and at most 16384.");
            }
            radius = value.get<float>();
        }
        std::size_t limit = DEFAULT_LIMIT;
        if (argParams.contains("limit")) {
            const auto value = argParams["limit"];
            if (!value.is_number_integer() || value.get<std::int64_t>() < 1 || value.get<std::int64_t>() > static_cast<std::int64_t>(MAX_LIMIT)) {
                return RpcOutcome::failure("bad_params", "limit must be an integer from 1 to 40.");
            }
            limit = static_cast<std::size_t>(value.get<std::int64_t>());
        }
        auto* cell = npc->GetParentCell();
        if (!cell) {
            return RpcOutcome::failure("no_cell", "The actor is in no cell the game knows.");
        }
        const bool  interior = cell->IsInteriorCell();
        auto*       worldspace = interior ? nullptr : npc->GetWorldspace();
        const auto  origin = npc->GetPosition();
        auto*       processLists = RE::ProcessLists::GetSingleton();
        std::vector<Neighbour> neighbours;
        std::size_t            scanned = 0;
        if (processLists) {
            for (auto* list : {&processLists->highActorHandles, &processLists->middleHighActorHandles, &processLists->middleLowActorHandles,
                     &processLists->lowActorHandles}) {
                for (const auto& handle : *list) {
                    if (++scanned > MAX_ACTORS_SCANNED) {
                        break;
                    }
                    // The counted pointer keeps the actor alive while it is read.
                    const auto other = handle.get();
                    if (!other || !mayTalk(*npc, *other)) {
                        continue;
                    }
                    auto* otherCell = other->GetParentCell();
                    if (!otherCell) {
                        continue;
                    }
                    const float distance = origin.GetDistance(other->GetPosition());
                    const bool  isNear = interior ? otherCell == cell
                                                : !otherCell->IsInteriorCell() && other->GetWorldspace() == worldspace && distance <= radius;
                    if (isNear) {
                        neighbours.push_back({distance, describe(*other, distance)});
                    }
                }
            }
        }
        std::sort(neighbours.begin(), neighbours.end(), [](const Neighbour& argLeft, const Neighbour& argRight) {
            return argLeft.distance < argRight.distance;
        });
        nlohmann::json nearby = nlohmann::json::array();
        for (std::size_t index = 0; index < neighbours.size() && index < limit; ++index) {
            nearby.push_back(std::move(neighbours[index].entry));
        }
        spdlog::info("bgl_nearby_read actor={:08X} interior={} found={} listed={} scanned={}", npc->GetFormID(), interior, neighbours.size(),
            nearby.size(), std::min(scanned, MAX_ACTORS_SCANNED));
        return RpcOutcome::success({
            {"actor", {{"rid", ReferenceResolver::toRid(npc->GetFormID())}, {"interior", interior},
                          {"cell_rid", ReferenceResolver::toRid(cell->GetFormID())},
                          {"worldspace_rid", worldspace ? nlohmann::json(ReferenceResolver::toRid(worldspace->GetFormID())) : nlohmann::json()}}},
            {"radius", radius},
            {"nearby", std::move(nearby)},
            {"truncated", neighbours.size() > limit || scanned > MAX_ACTORS_SCANNED},
        });
    }

    RpcOutcome BglNearbyRpc::registerNpc(const nlohmann::json& argParams) {
        // NpcRegistration decides whether the actor is new, and sends npc.add once the session is ready;
        // the server learns the character_id from that request, as for any NPC the player meets.
        const auto found = actorOf(argParams.value("actor", nlohmann::json()));
        if (!found) {
            return RpcOutcome::failure("bad_params", "actor needs plugin and refid, or rid.");
        }
        auto* actor = *found;
        if (!actor) {
            return RpcOutcome::failure("actor_not_found", "No actor matches the reference.");
        }
        if (actor->IsPlayerRef() || !NpcRegistration::isAllowedKind(actor)) {
            return RpcOutcome::success({{"queued", false}, {"reason", "not_managed_kind"}});
        }
        NpcRegistration::registerActor(actor);
        spdlog::info("bgl_npc_register actor={:08X}", actor->GetFormID());
        return RpcOutcome::success({{"queued", true}});
    }
}
