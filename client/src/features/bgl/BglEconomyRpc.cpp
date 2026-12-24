// Merchant reads and deal transfers of Background Life's real economy. See BglEconomyRpc.h.

#include "features/bgl/BglEconomyRpc.h"
#include "skyrim/PluginForms.h"

#include "core/Text.h"
#include "features/bgl/BglDrive.h"
#include "features/bgl/BglMerchantRestock.h"
#include "features/references/ReferenceResolver.h"
#include "features/trading/TradeTransfer.h"
#include "skyrim/ActorInventory.h"

#include <algorithm>
#include <deque>
#include <format>
#include <optional>
#include <string_view>
#include <string>
#include <unordered_map>
#include <utility>
#include <vector>

namespace chim {
    namespace {
        // One object's stack in one inventory, reduced to what a transfer checks.
        struct Stack {
            std::int64_t total = 0;
            // False when the stack holds anything a transfer must not touch: a quest flag, worn or enchanted
            // units, or extra data other than a count, a leveled-item tag and ownership. Ownership is not
            // checked: what an inventory holds belongs to whoever holds it, whoever it was marked for.
            bool usable = true;
            // Why the stack is not usable, for the log; empty while it is.
            std::string why;
        };

        // The four stacks a deal touches: the item and the gold of the NPC and of the other side.
        // The other side is the merchant container, or nothing for the market (its stacks stay empty).
        struct DealStacks {
            Stack npcItem;
            Stack otherItem;
            Stack npcGold;
            Stack otherGold;
        };

        // A transfer the server already sent, with the answer it got, kept for repeated calls.
        struct RememberedTransfer {
            std::string id;
            RpcOutcome  outcome;
        };

        // The remembered transfers, oldest first. Touched only on the game thread.
        std::deque<RememberedTransfer>& remembered() {
            static std::deque<RememberedTransfer> transfers;
            return transfers;
        }

        // Transfers of one load within BglEconomyRpc::WINDOW: when each was made and the gold it moved or made.
        struct Budget {
            std::string sessionId;
            std::deque<std::pair<std::chrono::steady_clock::time_point, std::int64_t>> spent;
        };

        // The budget of the load being played. Touched only on the game thread.
        Budget& budget() {
            static Budget current;
            return current;
        }

        // True when one more transfer of argGold fits the load's rolling budget. Older entries are dropped first;
        // another load starts a new budget.
        bool budgetAllows(const std::string& argSessionId, std::int64_t argGold) {
            auto& current = budget();
            const auto now = std::chrono::steady_clock::now();
            if (current.sessionId != argSessionId) {
                current.sessionId = argSessionId;
                current.spent.clear();
            }
            while (!current.spent.empty() && now - current.spent.front().first >= BglEconomyRpc::WINDOW) {
                current.spent.pop_front();
            }
            std::int64_t total = 0;
            for (const auto& entry : current.spent) {
                total += entry.second;
            }
            return current.spent.size() < BglEconomyRpc::MAX_TRANSFERS_PER_WINDOW && total + argGold <= BglEconomyRpc::MAX_GOLD_PER_WINDOW;
        }

        // Counts one transfer that moved or may have moved something.
        void spend(std::int64_t argGold) {
            budget().spent.emplace_back(std::chrono::steady_clock::now(), argGold);
        }

        // Keeps an outcome under its id, dropping the oldest when the list is full.
        void remember(const std::string& argId, const RpcOutcome& argOutcome) {
            auto& transfers = remembered();
            transfers.push_back({argId, argOutcome});
            while (transfers.size() > BglEconomyRpc::REMEMBERED_TRANSFERS) {
                transfers.pop_front();
            }
        }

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

        // The object an item reference names ({plugin, baseid} or {rid}), or null. Gold and leveled
        // lists are never items of a deal: gold has its own field and a leveled list is not an object.
        RE::TESBoundObject* itemOf(const nlohmann::json& argReference) {
            if (!argReference.is_object()) {
                return nullptr;
            }
            RE::TESForm* form = nullptr;
            const auto plugin = argReference.value("plugin", nlohmann::json());
            const auto baseid = argReference.value("baseid", nlohmann::json());
            const auto rid = argReference.value("rid", nlohmann::json());
            if (plugin.is_string() && baseid.is_string()) {
                const auto local = ReferenceResolver::parseRid(baseid.get<std::string>());
                auto*      data = RE::TESDataHandler::GetSingleton();
                // Untyped, then As<>: the typed LookupForm<T> accepts only T's exact form type.
                form = local && data ? PluginForms::lookup(*data, *local, plugin.get<std::string>()) : nullptr;
            } else if (rid.is_string()) {
                const auto formId = ReferenceResolver::parseRid(rid.get<std::string>());
                form = formId ? RE::TESForm::LookupByID(*formId) : nullptr;
            }
            auto* object = form ? form->As<RE::TESBoundObject>() : nullptr;
            if (!object || object->IsGold() || object->Is(RE::FormType::LeveledItem) || object->IsDeleted()) {
                return nullptr;
            }
            return object;
        }

        // True for an item a work shift may produce: a misc object (ore, ingots, pelts, tools...), an
        // ingredient or a food, playable, named, not gold and not deleted. Weapons, armor, books, keys,
        // potions, scrolls and leveled lists are left out: they carry more than a count and a price.
        bool isProducible(const RE::TESBoundObject& argObject) {
            const auto* name = argObject.GetName();
            if (argObject.IsDeleted() || argObject.IsGold() || !argObject.GetPlayable() || !name || !*name) {
                return false;
            }
            if (argObject.Is(RE::FormType::Misc) || argObject.Is(RE::FormType::Ingredient)) {
                return true;
            }
            const auto* potion = argObject.As<RE::AlchemyItem>();
            return potion && potion->IsFood();
        }

        // The kind of a producible item as bgl.item.find names it: "misc", "ingredient" or "food".
        const char* producibleType(const RE::TESBoundObject& argObject) {
            if (argObject.Is(RE::FormType::Misc)) {
                return "misc";
            }
            return argObject.Is(RE::FormType::Ingredient) ? "ingredient" : "food";
        }

        // Marks a stack as not usable and keeps the first reason for the log.
        void reject(Stack& argStack, std::string argWhy) {
            if (argStack.usable) {
                argStack.why = std::move(argWhy);
            }
            argStack.usable = false;
        }

        // Reads one object's stack in argHolder's inventory; a null holder (the market) gives an empty stack.
        // Extra data may only be a count, a leveled-item tag (how generated goods and gold come out of
        // leveled lists) and ownership, whoever it names. None of them changes what the units are.
        Stack stackOf(RE::TESObjectREFR* argHolder, RE::TESBoundObject* argObject) {
            Stack stack;
            if (!argHolder || !argObject) {
                return stack;
            }
            auto       inventory = argHolder->GetInventory([argObject](RE::TESBoundObject& argCandidate) { return &argCandidate == argObject; });
            const auto found = inventory.find(argObject);
            if (found == inventory.end()) {
                return stack;
            }
            stack.total = found->second.first;
            auto* entry = found->second.second.get();
            if (!entry) {
                return stack;
            }
            if (entry->IsQuestObject() || entry->IsWorn() || entry->IsEnchanted()) {
                reject(stack, std::format("quest={} worn={} enchanted={}", entry->IsQuestObject(), entry->IsWorn(), entry->IsEnchanted()));
            }
            if (entry->extraLists) {
                std::size_t lists = 0;
                for (auto* list : *entry->extraLists) {
                    if (!list) {
                        continue;
                    }
                    if (++lists > TradeTransfer::MAX_EXTRA_LISTS) {
                        reject(stack, "too_many_lists");
                        break;
                    }
                    for (const auto& extra : *list) {
                        const auto type = extra.GetType();
                        if (type != RE::ExtraDataType::kCount && type != RE::ExtraDataType::kLeveledItem && type != RE::ExtraDataType::kOwnership) {
                            reject(stack, std::format("extra_type={:02X}", static_cast<std::uint32_t>(type)));
                        }
                    }
                }
            }
            return stack;
        }

        // Reads the four stacks of a deal at one moment.
        DealStacks capture(RE::Actor* argNpc, RE::TESObjectREFR* argOther, RE::TESBoundObject* argItem, RE::TESBoundObject* argGold) {
            return {stackOf(argNpc, argItem), stackOf(argOther, argItem), stackOf(argNpc, argGold), stackOf(argOther, argGold)};
        }

        // Short text of a deal's stacks for the log, with why a stack is not usable.
        std::string describe(const DealStacks& argStacks) {
            const auto one = [](const Stack& argStack) { return argStack.usable ? std::format("{}", argStack.total) : std::format("{}({})", argStack.total, argStack.why); };
            return std::format("npc_item={} other_item={} npc_gold={} other_gold={}", one(argStacks.npcItem), one(argStacks.otherItem),
                one(argStacks.npcGold), one(argStacks.otherGold));
        }

        // True while the player has a menu open that could show or change these inventories.
        bool inventoryMenuOpen() {
            auto* ui = RE::UI::GetSingleton();
            return ui && (ui->IsMenuOpen(RE::BarterMenu::MENU_NAME) || ui->IsMenuOpen(RE::ContainerMenu::MENU_NAME) ||
                             ui->IsMenuOpen(RE::GiftMenu::MENU_NAME));
        }

        // A reference as the server keys it: {plugin, refid} with the local FormID, or {rid} for a form made
        // at run time, which no plugin owns.
        nlohmann::json referenceJson(RE::FormID argFormId, const char* argLocalKey) {
            if (ReferenceResolver::isRuntimeForm(argFormId)) {
                return {{"rid", ReferenceResolver::toRid(argFormId)}};
            }
            return {{"plugin", ReferenceResolver::owningPlugin(argFormId)}, {argLocalKey, std::format("{:08X}", ReferenceResolver::localFormId(argFormId))}};
        }

        // A location as the server's catalog keys it ({plugin, baseid}) with its name, or null when there is none.
        nlohmann::json locationJson(const RE::BGSLocation* argLocation) {
            if (!argLocation) {
                return nullptr;
            }
            auto location = referenceJson(argLocation->GetFormID(), "baseid");
            location["name"] = Text::from(argLocation->GetFullName());
            return location;
        }

        // The answer of a transfer that changed nothing, logged with its code.
        RpcOutcome refused(const std::string& argCode, const std::string& argMessage) {
            spdlog::info("bgl_transfer_refused code={} reason=\"{}\"", argCode, argMessage);
            return RpcOutcome::failure(argCode, argMessage);
        }

        // A work shift's output, the "produce" shape of bgl.transfer: argProduce {item, count} units of a
        // producible item are made from nothing in the NPC's inventory, then the pay (gold, 0 for none) is
        // made from nothing too. Each step is checked by its exact effect; when no pay arrived at all the
        // units are removed again, anything less clear is reported as uncertain.
        RpcOutcome produce(RE::Actor& argNpc, const std::string& argId, const nlohmann::json& argParams, const nlohmann::json& argProduce) {
            const auto none = nlohmann::json();
            if (!argParams.value("merchant", none).is_null() || !argParams.value("give", none).is_null() ||
                !argParams.value("take", none).is_null() || !argProduce.is_object()) {
                return RpcOutcome::failure("bad_params", "produce is an object, and a produce transfer has no merchant, give or take.");
            }
            const auto goldParam = argParams.value("gold", nlohmann::json(0));
            if (!goldParam.is_number_integer() || goldParam.get<std::int64_t>() < 0 || goldParam.get<std::int64_t>() > BglEconomyRpc::MAX_GOLD) {
                return RpcOutcome::failure("bad_params", std::format("gold must be a whole number from 0 to {} for a produce transfer.", BglEconomyRpc::MAX_GOLD));
            }
            const auto gold = static_cast<std::int32_t>(goldParam.get<std::int64_t>());
            auto*      item = itemOf(argProduce.value("item", none));
            if (!item || !isProducible(*item)) {
                return refused("bad_item", "produce.item must name a playable misc object, ingredient or food of this game.");
            }
            const auto countParam = argProduce.value("count", none);
            if (!countParam.is_number_integer() || countParam.get<std::int64_t>() < 1 || countParam.get<std::int64_t>() > BglEconomyRpc::MAX_ITEM_COUNT) {
                return refused("bad_count", std::format("produce.count must be a whole number from 1 to {}.", BglEconomyRpc::MAX_ITEM_COUNT));
            }
            const auto count = static_cast<std::int32_t>(countParam.get<std::int64_t>());
            auto*      goldForm = TradeTransfer::goldForm();
            if (!goldForm) {
                return refused("gold_unavailable", "The game's gold form is not the expected one.");
            }
            if (inventoryMenuOpen()) {
                return refused("busy", "An inventory menu is open; try again later.");
            }

            const auto before = capture(&argNpc, nullptr, item, goldForm);
            const auto seen = " Stacks: " + describe(before) + ".";
            if (!before.npcItem.usable || before.npcItem.total + count > TradeTransfer::MAX_STACK_TOTAL) {
                return refused("item_not_plain", "The NPC's stack of the item holds units a transfer must not change." + seen);
            }
            if (gold > 0 && (!before.npcGold.usable || before.npcGold.total + gold > TradeTransfer::MAX_STACK_TOTAL)) {
                return refused("gold_not_plain", "The NPC's gold stack holds units a transfer must not change." + seen);
            }
            spdlog::info("bgl_transfer_started id={} npc={:08X} produce={:08X} count={} gold={} before=({})", argId, argNpc.GetFormID(),
                item->GetFormID(), count, gold, describe(before));

            // Step 1, the item.
            argNpc.AddObjectToContainer(item, nullptr, count, nullptr);
            const auto afterItem = capture(&argNpc, nullptr, item, goldForm);
            if (afterItem.npcItem.total != before.npcItem.total + count || afterItem.npcGold.total != before.npcGold.total) {
                const bool untouched = afterItem.npcItem.total == before.npcItem.total && afterItem.npcGold.total == before.npcGold.total;
                spdlog::warn("bgl_transfer_item_not_exact id={} untouched={} before=({}) after=({})", argId, untouched, describe(before), describe(afterItem));
                return untouched ? refused("item_not_moved", "The game did not add the item.")
                                 : RpcOutcome::failure("uncertain", "The item could not be checked; nothing more was done.");
            }

            // Step 2, the pay.
            auto after = afterItem;
            if (gold > 0) {
                argNpc.AddObjectToContainer(goldForm, nullptr, gold, nullptr);
                after = capture(&argNpc, nullptr, item, goldForm);
                if (after.npcGold.total != before.npcGold.total + gold || after.npcItem.total != afterItem.npcItem.total) {
                    const bool noGold = after.npcGold.total == before.npcGold.total && after.npcItem.total == afterItem.npcItem.total;
                    spdlog::warn("bgl_transfer_gold_not_exact id={} no_gold={} before=({}) after=({})", argId, noGold, describe(before), describe(after));
                    if (!noGold) {
                        return RpcOutcome::failure("uncertain", "The pay could not be checked; the shift may be half done.");
                    }
                    static_cast<void>(argNpc.RemoveItem(item, count, RE::ITEM_REMOVE_REASON::kRemove, nullptr, nullptr));
                    const auto restored = capture(&argNpc, nullptr, item, goldForm);
                    const bool back = restored.npcItem.total == before.npcItem.total && restored.npcGold.total == before.npcGold.total;
                    return back ? refused("gold_not_moved", "No pay arrived, so the item was removed again.")
                                : RpcOutcome::failure("uncertain", "No pay arrived and the item could not be removed exactly.");
                }
            }
            spdlog::info("bgl_transfer_done id={} after=({})", argId, describe(after));
            return RpcOutcome::success({
                {"transfer_id", argId},
                {"item_count", after.npcItem.total},
                {"gold", after.npcGold.total},
                {"merchant_gold", nullptr},
                {"merchant_item_count", nullptr},
            });
        }
    }

    RE::TESFaction* BglEconomyRpc::vendorFactionOf(RE::Actor& argActor) {
        std::unordered_map<RE::TESFaction*, std::int8_t> ranks;
        std::vector<RE::TESFaction*>                     order;
        argActor.VisitFactions([&ranks, &order](RE::TESFaction* argFaction, std::int8_t argRank) {
            if (argFaction && !ranks.contains(argFaction)) {
                order.push_back(argFaction);
            }
            if (argFaction) {
                ranks[argFaction] = argRank;
            }
            return false;
        });
        for (auto* faction : order) {
            const auto& hours = faction->vendorData.vendorValues;
            if (ranks[faction] >= 0 && faction->IsVendor() && hours.startHour != hours.endHour &&
                faction->vendorData.merchantContainer && !faction->vendorData.merchantContainer->IsDeleted()) {
                return faction;
            }
        }
        return nullptr;
    }

    void BglEconomyRpc::install() {
        // Every call reads or changes engine forms and inventories, so they run on the game thread.
        RpcDispatcher::get().add(MERCHANT_METHOD, RpcDispatcher::Thread::Game, getMerchant);
        RpcDispatcher::get().add(TRANSFER_METHOD, RpcDispatcher::Thread::Game, transfer);
        RpcDispatcher::get().add(LIST_METHOD, RpcDispatcher::Thread::Game, listMerchants);
        RpcDispatcher::get().add(ITEM_FIND_METHOD, RpcDispatcher::Thread::Game, findItems);
    }

    RpcOutcome BglEconomyRpc::findItems(const nlohmann::json& argParams) {
        // 1. Every form of the game's form map is read once under the map's read lock; only bound objects a
        //    work shift may produce (isProducible) are candidates.
        // 2. A match is a display name equal to the asked one, ignoring ASCII case and outer spaces.
        // 3. Ordered by FormID, at most the limit; truncated says more matched.
        const auto name = argParams.value("name", nlohmann::json());
        if (!name.is_string() || name.get<std::string>().size() > MAX_ITEM_FIND_NAME || Text::folded(name.get<std::string>()).empty()) {
            return RpcOutcome::failure("bad_params", "name must be a text of 1 to 255 characters.");
        }
        std::size_t limit = DEFAULT_ITEM_FIND_LIMIT;
        if (argParams.contains("limit")) {
            const auto value = argParams["limit"];
            if (!value.is_number_integer() || value.get<std::int64_t>() < 1 || value.get<std::int64_t>() > static_cast<std::int64_t>(MAX_ITEM_FIND_LIMIT)) {
                return RpcOutcome::failure("bad_params", "limit must be an integer from 1 to 20.");
            }
            limit = static_cast<std::size_t>(value.get<std::int64_t>());
        }
        const auto wanted = Text::folded(name.get<std::string>());
        std::vector<RE::TESBoundObject*> matches;
        {
            const auto& [forms, lock] = RE::TESForm::GetAllForms();
            const RE::BSReadLockGuard guard(lock);
            if (forms) {
                for (const auto& [formId, form] : *forms) {
                    auto* object = form ? form->As<RE::TESBoundObject>() : nullptr;
                    if (object && isProducible(*object) && Text::folded(Text::from(object->GetName())) == wanted) {
                        matches.push_back(object);
                    }
                }
            }
        }
        std::sort(matches.begin(), matches.end(), [](const RE::TESBoundObject* argLeft, const RE::TESBoundObject* argRight) {
            return argLeft->GetFormID() < argRight->GetFormID();
        });
        nlohmann::json items = nlohmann::json::array();
        for (std::size_t index = 0; index < matches.size() && index < limit; ++index) {
            auto*      object = matches[index];
            const auto formId = object->GetFormID();
            const bool runtime = ReferenceResolver::isRuntimeForm(formId);
            items.push_back({
                {"rid", ReferenceResolver::toRid(formId)},
                {"plugin", runtime ? nlohmann::json() : nlohmann::json(ReferenceResolver::owningPlugin(formId))},
                {"baseid", runtime ? nlohmann::json() : nlohmann::json(std::format("{:08X}", ReferenceResolver::localFormId(formId)))},
                {"name", Text::from(object->GetName())},
                {"value", object->GetGoldValue()},
                {"type", producibleType(*object)},
            });
        }
        spdlog::info("bgl_item_find matched={} listed={}", matches.size(), items.size());
        return RpcOutcome::success({{"items", std::move(items)}, {"truncated", matches.size() > limit}});
    }

    RpcOutcome BglEconomyRpc::listMerchants(const nlohmann::json& argParams) {
        // 1. Every actor reference in the game's form map, persistent NPCs of cells far from the player
        //    included, is read once under the map's read lock; only references are kept, never bases.
        // 2. A merchant is an actor whose vendor faction has a merchant container (vendorFactionOf, the
        //    same rule as bgl.merchant.get). Dead and disabled merchants are listed with a flag.
        // 3. The list is ordered by FormID, so offset and limit page through it the same way every time.
        std::size_t limit = DEFAULT_LIST_LIMIT;
        std::size_t offset = 0;
        for (const auto* name : {"limit", "offset"}) {
            if (!argParams.contains(name)) {
                continue;
            }
            const auto value = argParams[name];
            const bool isLimit = std::string_view(name) == "limit";
            if (!value.is_number_integer() || value.get<std::int64_t>() < (isLimit ? 1 : 0) ||
                (isLimit && value.get<std::int64_t>() > static_cast<std::int64_t>(MAX_LIST_LIMIT))) {
                return RpcOutcome::failure("bad_params", "limit must be an integer from 1 to 500 and offset an integer from 0.");
            }
            (isLimit ? limit : offset) = static_cast<std::size_t>(value.get<std::int64_t>());
        }
        std::vector<RE::Actor*> merchants;
        {
            const auto& [forms, lock] = RE::TESForm::GetAllForms();
            const RE::BSReadLockGuard guard(lock);
            if (forms) {
                for (const auto& [formId, form] : *forms) {
                    auto* actor = form ? form->As<RE::Actor>() : nullptr;
                    if (actor && !actor->IsPlayerRef() && !actor->IsDeleted() && vendorFactionOf(*actor)) {
                        merchants.push_back(actor);
                    }
                }
            }
        }
        std::sort(merchants.begin(), merchants.end(), [](const RE::Actor* argLeft, const RE::Actor* argRight) {
            return argLeft->GetFormID() < argRight->GetFormID();
        });
        nlohmann::json list = nlohmann::json::array();
        for (std::size_t index = offset; index < merchants.size() && list.size() < limit; ++index) {
            auto* actor = merchants[index];
            auto* faction = vendorFactionOf(*actor);
            if (!faction) {
                continue;
            }
            const auto values = faction->vendorData.vendorValues;
            // Where the merchant lives: its editor location, the one its persistent reference was placed in,
            // or else where it is now.
            const auto* home = actor->GetEditorLocation1();
            list.push_back({
                {"actor", referenceJson(actor->GetFormID(), "refid")},
                {"name", Text::from(actor->GetDisplayFullName())},
                {"faction", {{"rid", ReferenceResolver::toRid(faction->GetFormID())}, {"name", Text::from(faction->GetName())}}},
                {"container", {{"rid", ReferenceResolver::toRid(faction->vendorData.merchantContainer->GetFormID())}}},
                {"location", locationJson(home ? home : actor->GetCurrentLocation())},
                {"hours", {{"start", values.startHour}, {"end", values.endHour}}},
                {"buys_stolen", values.buysStolen},
                {"buys_non_stolen", values.buysNonStolen},
                {"loaded", actor->Is3DLoaded()},
                {"dead", actor->IsDead()},
                {"disabled", actor->IsDisabled()},
            });
        }
        const auto next = offset + list.size();
        spdlog::info("bgl_merchant_list total={} offset={} listed={}", merchants.size(), offset, list.size());
        return RpcOutcome::success({
            {"merchants", std::move(list)},
            {"truncated", next < merchants.size()},
            {"total", merchants.size()},
            {"offset", offset},
            {"next_offset", next < merchants.size() ? nlohmann::json(next) : nlohmann::json()},
        });
    }

    RpcOutcome BglEconomyRpc::getMerchant(const nlohmann::json& argParams) {
        // 1. The actor, then its vendor faction and that faction's merchant container.
        // 2. The container is refilled first when the game would have refilled it by now: the game only does
        //    that when the container's cell loads, which a merchant the player never visits never sees.
        // 3. The container is read like an actor's inventory; leveled lists the game has not rolled
        //    yet are counted apart, because they are not goods until the container is generated.
        const auto found = actorOf(argParams.value("actor", nlohmann::json()));
        if (!found) {
            return RpcOutcome::failure("bad_params", "actor needs plugin and refid, or rid.");
        }
        auto* actor = *found;
        if (!actor) {
            return RpcOutcome::failure("actor_not_found", "No actor matches the reference.");
        }
        auto* faction = vendorFactionOf(*actor);
        if (!faction) {
            return RpcOutcome::failure("not_a_merchant", "The actor belongs to no vendor faction with a merchant container.");
        }
        auto*      container = faction->vendorData.merchantContainer;
        const auto values = faction->vendorData.vendorValues;
        const auto restock = BglMerchantRestock::restockIfDue(*container);
        std::int32_t unrolled = 0;
        for (const auto& [object, data] : container->GetInventory()) {
            if (object && object->Is(RE::FormType::LeveledItem) && data.first > 0) {
                unrolled += data.first;
            }
        }
        auto goods = ActorInventory::toJson(ActorInventory::read(container, MERCHANT_ITEM_LIMIT));
        spdlog::info("bgl_merchant_read actor={:08X} faction={:08X} container={:08X} items={} gold={} unrolled={} restock={}", actor->GetFormID(),
            faction->GetFormID(), container->GetFormID(), goods["items"].size(), goods["gold"].get<std::int32_t>(), unrolled,
            BglMerchantRestock::name(restock));
        return RpcOutcome::success({
            {"actor", {{"rid", ReferenceResolver::toRid(actor->GetFormID())}, {"name", Text::from(actor->GetDisplayFullName())}}},
            {"faction", {{"rid", ReferenceResolver::toRid(faction->GetFormID())}, {"name", Text::from(faction->GetName())}}},
            {"container", {{"rid", ReferenceResolver::toRid(container->GetFormID())}}},
            {"hours", {{"start", values.startHour}, {"end", values.endHour}}},
            {"buys_stolen", values.buysStolen},
            {"buys_non_stolen", values.buysNonStolen},
            {"unrolled_leveled", unrolled},
            {"restock", BglMerchantRestock::name(restock)},
            {"items", std::move(goods["items"])},
            {"gold", goods["gold"]},
            {"truncated", goods["truncated"]},
        });
    }

    RpcOutcome BglEconomyRpc::transfer(const nlohmann::json& argParams) {
        // 1. A transfer id already answered gets that answer again: the server may repeat a call whose
        //    answer it lost, and the deal must not happen twice.
        // 2. The parties, the item and the shape of the deal are checked; nothing has moved yet. A
        //    "produce" transfer (a work shift's output) has no other side and goes to produce().
        // 3. The four stacks are read and the deal is checked against them.
        // 4. The item moves, then the gold, each checked by its exact effect; a deal whose gold did not
        //    move at all gets its item back, anything less clear is reported as uncertain.
        // Before all of that, the call must name the load being played; repeats are answered only within it.
        RpcOutcome failure;
        const auto session = BglDrive::requireLoad(argParams, failure);
        if (!session) {
            spdlog::info("bgl_transfer_refused code={} reason=\"{}\"", failure.errorCode, failure.errorMessage);
            return failure;
        }
        const auto id = argParams.value("transfer_id", nlohmann::json());
        if (!id.is_string() || id.get<std::string>().empty() || id.get<std::string>().size() > MAX_TRANSFER_ID) {
            return RpcOutcome::failure("bad_params", "transfer_id must be a text of 1 to 64 characters.");
        }
        const auto transferId = id.get<std::string>();
        for (const auto& known : remembered()) {
            if (known.id == transferId) {
                auto repeated = known.outcome;
                if (repeated.ok) {
                    repeated.result["repeat"] = true;
                }
                spdlog::info("bgl_transfer_repeated id={} ok={}", transferId, repeated.ok);
                repeated.canSend = [session = *session] { return LoadEpoch::matches(session); };
                return repeated;
            }
        }
        // A new transfer must fit the load's rolling budget. Nothing is counted for a call that is then refused.
        const auto goldField = argParams.value("gold", nlohmann::json());
        const std::int64_t goldAsked = goldField.is_number_integer() ? goldField.get<std::int64_t>() : 0;
        const std::int64_t goldSize = goldAsked < 0 ? -goldAsked : goldAsked;
        if (!budgetAllows(session->sessionId, goldSize)) {
            return refused("busy", "Too many Background Life transfers in the last minute; try again later.");
        }
        const auto outcome = [&]() -> RpcOutcome {
            const auto foundNpc = actorOf(argParams.value("actor", nlohmann::json()));
            if (!foundNpc) {
                return RpcOutcome::failure("bad_params", "actor needs plugin and refid, or rid.");
            }
            auto* npc = *foundNpc;
            if (!npc) {
                return refused("actor_not_found", "No actor matches the reference.");
            }
            if (npc->IsPlayerRef() || npc->IsDeleted() || npc->IsDead()) {
                return refused("actor_unavailable", "The actor is the player, dead or deleted.");
            }
            const auto produceParam = argParams.value("produce", nlohmann::json());
            if (!produceParam.is_null()) {
                return produce(*npc, transferId, argParams, produceParam);
            }
            RE::TESObjectREFR* container = nullptr;
            RE::Actor*         merchant = nullptr;
            const auto         merchantParam = argParams.value("merchant", nlohmann::json());
            if (!merchantParam.is_null()) {
                const auto foundMerchant = actorOf(merchantParam);
                if (!foundMerchant) {
                    return RpcOutcome::failure("bad_params", "merchant needs plugin and refid, or rid.");
                }
                merchant = *foundMerchant;
                if (!merchant) {
                    return refused("merchant_not_found", "No actor matches the merchant reference.");
                }
                auto* faction = vendorFactionOf(*merchant);
                if (!faction) {
                    return refused("not_a_merchant", "The merchant belongs to no vendor faction with a merchant container.");
                }
                container = faction->vendorData.merchantContainer;
            }

            const auto give = argParams.value("give", nlohmann::json());
            const auto take = argParams.value("take", nlohmann::json());
            const auto goldParam = argParams.value("gold", nlohmann::json());
            if (!goldParam.is_number_integer() || (!give.is_null() && !take.is_null())) {
                return RpcOutcome::failure("bad_params", "gold must be a whole number, and a deal gives or takes one item at most.");
            }
            const auto gold = goldParam.get<std::int64_t>();
            const auto& line = give.is_null() ? take : give;
            RE::TESBoundObject* item = nullptr;
            std::int32_t        count = 0;
            if (!line.is_null()) {
                item = itemOf(line.value("item", nlohmann::json()));
                const auto countParam = line.value("count", nlohmann::json());
                if (!item || !countParam.is_number_integer() || countParam.get<std::int64_t>() < 1 || countParam.get<std::int64_t>() > MAX_ITEM_COUNT) {
                    return RpcOutcome::failure(item ? "bad_params" : "item_not_found",
                        std::format("The item must name an object of this game, with a count of 1 to {}.", MAX_ITEM_COUNT));
                }
                count = countParam.get<std::int32_t>();
            }
            // The accepted shapes: a wage (gold only), a sale to the market or a merchant (give, gold
            // received), and a purchase from a merchant (take, gold paid).
            const bool wage = line.is_null() && !container && gold > 0;
            const bool sale = !give.is_null() && gold > 0;
            const bool purchase = !take.is_null() && container && gold < 0;
            if ((!wage && !sale && !purchase) || gold == 0 || gold > MAX_GOLD || gold < -MAX_GOLD) {
                return RpcOutcome::failure("bad_params", "Not a wage, a sale or a purchase, or the gold is out of range.");
            }
            auto* goldForm = TradeTransfer::goldForm();
            if (!goldForm) {
                return refused("gold_unavailable", "The game's gold form is not the expected one.");
            }
            if (inventoryMenuOpen()) {
                return refused("busy", "An inventory menu is open; try again later.");
            }

            const auto before = capture(npc, container, item, goldForm);
            const auto amount = gold > 0 ? gold : -gold;
            // Every refusal names the stacks it saw, so the log says which stack held what.
            const auto seen = " Stacks: " + describe(before) + ".";
            if (sale && (before.npcItem.total < count || !before.npcItem.usable)) {
                return refused(before.npcItem.total < count ? "no_item" : "item_not_plain", "The NPC cannot give that many plain units of the item." + seen);
            }
            if (purchase && (before.otherItem.total < count || !before.otherItem.usable)) {
                return refused(before.otherItem.total < count ? "merchant_no_item" : "item_not_plain", "The merchant cannot give that many plain units." + seen);
            }
            if (item && (!(sale ? before.otherItem : before.npcItem).usable)) {
                return refused("item_not_plain", "The receiving stack holds units a transfer must not change." + seen);
            }
            if (purchase && (before.npcGold.total < amount || !before.npcGold.usable)) {
                return refused(before.npcGold.total < amount ? "no_funds" : "gold_not_plain", "The NPC cannot pay that much plain gold." + seen);
            }
            if (container && sale && (before.otherGold.total < amount || !before.otherGold.usable)) {
                return refused(before.otherGold.total < amount ? "merchant_no_funds" : "gold_not_plain", "The merchant cannot pay that much gold." + seen);
            }
            if (!before.npcGold.usable || (container && !before.otherGold.usable) || before.npcGold.total + amount > TradeTransfer::MAX_STACK_TOTAL) {
                return refused("gold_not_plain", "A gold stack holds units a transfer must not change." + seen);
            }
            spdlog::info("bgl_transfer_started id={} npc={:08X} container={:08X} item={:08X} count={} gold={} before=({})", transferId,
                npc->GetFormID(), container ? container->GetFormID() : 0, item ? item->GetFormID() : 0, count, gold, describe(before));

            // Step 1, the item. A sale to the market removes it from the game; anything else moves it.
            if (item) {
                if (sale && !container) {
                    static_cast<void>(npc->RemoveItem(item, count, RE::ITEM_REMOVE_REASON::kRemove, nullptr, nullptr));
                } else if (sale) {
                    static_cast<void>(npc->RemoveItem(item, count, RE::ITEM_REMOVE_REASON::kStoreInContainer, nullptr, container));
                } else {
                    static_cast<void>(container->RemoveItem(item, count, RE::ITEM_REMOVE_REASON::kStoreInContainer, nullptr, npc));
                }
                const auto afterItem = capture(npc, container, item, goldForm);
                const std::int64_t npcDelta = sale ? -count : count;
                const bool exact = afterItem.npcItem.total == before.npcItem.total + npcDelta &&
                                   (!container || afterItem.otherItem.total == before.otherItem.total - npcDelta) &&
                                   afterItem.npcGold.total == before.npcGold.total && afterItem.otherGold.total == before.otherGold.total;
                if (!exact) {
                    const bool untouched = afterItem.npcItem.total == before.npcItem.total && afterItem.otherItem.total == before.otherItem.total;
                    spdlog::warn("bgl_transfer_item_not_exact id={} untouched={} before=({}) after=({})", transferId, untouched, describe(before),
                        describe(afterItem));
                    return untouched ? refused("item_not_moved", "The game did not move the item.")
                                     : RpcOutcome::failure("uncertain", "The item move could not be checked; nothing more was done.");
                }
            }

            // Step 2, the gold. A wage or a market sale creates it; otherwise it moves between the sides.
            const auto amount32 = static_cast<std::int32_t>(amount);
            if (!container) {
                npc->AddObjectToContainer(goldForm, nullptr, amount32, nullptr);
            } else if (sale) {
                static_cast<void>(container->RemoveItem(goldForm, amount32, RE::ITEM_REMOVE_REASON::kStoreInContainer, nullptr, npc));
            } else {
                static_cast<void>(npc->RemoveItem(goldForm, amount32, RE::ITEM_REMOVE_REASON::kStoreInContainer, nullptr, container));
            }
            const auto after = capture(npc, container, item, goldForm);
            const std::int64_t goldDelta = gold;
            const bool paid = after.npcGold.total == before.npcGold.total + goldDelta && (!container || after.otherGold.total == before.otherGold.total - goldDelta);
            if (!paid) {
                const bool noGold = after.npcGold.total == before.npcGold.total && after.otherGold.total == before.otherGold.total;
                spdlog::warn("bgl_transfer_gold_not_exact id={} no_gold={} before=({}) after=({})", transferId, noGold, describe(before), describe(after));
                if (!noGold || !item || (sale && !container)) {
                    // Partial gold, or an item already removed from the game: never repaired by guessing.
                    return RpcOutcome::failure("uncertain", "The gold move could not be checked; the deal may be half done.");
                }
                // No gold moved: the item goes back with the mirror call, and only an exact return counts.
                if (sale) {
                    static_cast<void>(container->RemoveItem(item, count, RE::ITEM_REMOVE_REASON::kStoreInContainer, nullptr, npc));
                } else {
                    static_cast<void>(npc->RemoveItem(item, count, RE::ITEM_REMOVE_REASON::kStoreInContainer, nullptr, container));
                }
                const auto restored = capture(npc, container, item, goldForm);
                const bool back = restored.npcItem.total == before.npcItem.total && restored.otherItem.total == before.otherItem.total &&
                                  restored.npcGold.total == before.npcGold.total && restored.otherGold.total == before.otherGold.total;
                return back ? refused("gold_not_moved", "No gold moved, so the item was given back.")
                            : RpcOutcome::failure("uncertain", "No gold moved and the item could not be given back exactly.");
            }
            spdlog::info("bgl_transfer_done id={} after=({})", transferId, describe(after));
            return RpcOutcome::success({
                {"transfer_id", transferId},
                {"item_count", item ? nlohmann::json(after.npcItem.total) : nlohmann::json(nullptr)},
                {"gold", after.npcGold.total},
                {"merchant_gold", container ? nlohmann::json(after.otherGold.total) : nlohmann::json(nullptr)},
                {"merchant_item_count", container && item ? nlohmann::json(after.otherItem.total) : nlohmann::json(nullptr)},
            });
        }();
        // Only outcomes that changed or may have changed inventories are remembered. A refusal moved
        // nothing, so the same id may safely run again later (after a menu closed, for example).
        if (outcome.ok || outcome.errorCode == "uncertain") {
            remember(transferId, outcome);
            spend(goldSize);
        }
        auto answered = outcome;
        answered.canSend = [session = *session] { return LoadEpoch::matches(session); };
        return answered;
    }
}
