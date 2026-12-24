// Stack reads, the purchase transfer, and the gold-only take of confirmed trading. See TradeTransfer.h.

#include "features/trading/TradeTransfer.h"

#include <algorithm>
#include <format>

namespace chim {
    namespace {
        // Copies one live extra-data list. Only the type ids, the count, the owner and the leveled-item
        // form are read; argTruncated is set when the list holds more types than are read.
        TradeExtraList readList(RE::ExtraDataList& argList, bool& argTruncated) {
            TradeExtraList record;
            record.count = argList.GetCount();
            const auto* owner = argList.GetOwner();
            record.ownerId = owner ? owner->GetFormID() : 0;
            record.leveledBit = argList.HasType<RE::ExtraLeveledItem>();
            if (const auto* leveled = argList.GetByType<RE::ExtraLeveledItem>()) {
                record.leveledItemId = leveled->levItem;
            }
            for (const auto& extra : argList) {
                if (record.types.size() >= TradeTransfer::MAX_EXTRA_TYPES) {
                    argTruncated = true;
                    break;
                }
                record.types.push_back(static_cast<std::uint32_t>(extra.GetType()));
            }
            std::ranges::sort(record.types);
            return record;
        }

        // Reads one object's stack in argOwner's inventory with a filtered read of that object only.
        // The entry's flags and owner are read only when the inventory returned an entry.
        TradeStack captureStack(RE::TESObjectREFR* argOwner, RE::TESBoundObject* argObject) {
            TradeStack stack;
            if (!argOwner || !argObject) {
                return stack;
            }
            auto inventory = argOwner->GetInventory([argObject](RE::TESBoundObject& argCandidate) { return &argCandidate == argObject; });
            stack.readable = true;
            const auto found = inventory.find(argObject);
            if (found == inventory.end()) {
                return stack;
            }
            stack.total = found->second.first;
            auto* entry = found->second.second.get();
            if (!entry) {
                return stack;
            }
            const auto* owner = entry->GetOwner();
            stack.entryOwnerId = owner ? owner->GetFormID() : 0;
            stack.questObject = entry->IsQuestObject();
            stack.worn = entry->IsWorn();
            stack.enchanted = entry->IsEnchanted();
            if (entry->extraLists) {
                for (auto* list : *entry->extraLists) {
                    if (!list) {
                        continue;
                    }
                    if (stack.lists.size() >= TradeTransfer::MAX_EXTRA_LISTS) {
                        stack.truncated = true;
                        break;
                    }
                    auto record = readList(*list, stack.truncated);
                    stack.listedCount += record.count;
                    stack.lists.push_back(std::move(record));
                }
            }
            std::ranges::sort(stack.lists);
            return stack;
        }

        // True when the stack was read whole and its total is within bounds.
        bool isSound(const TradeStack& argStack) {
            return argStack.readable && !argStack.truncated && argStack.total >= 0 && argStack.total <= TradeTransfer::MAX_STACK_TOTAL;
        }

        // True when argAfter is argBefore with only argDelta plain units added or removed: every list,
        // flag and owner unchanged. A stack that had no entry may gain one with no owner, and a stack
        // emptied to zero may lose its entry; nothing else is accepted.
        bool matchesPlainMove(const TradeStack& argBefore, const TradeStack& argAfter, std::int64_t argDelta) {
            const auto total = std::int64_t{argBefore.total} + argDelta;
            if (total < 0 || total > TradeTransfer::MAX_STACK_TOTAL) {
                return false;
            }
            auto expected = argBefore;
            expected.total = static_cast<std::int32_t>(total);
            if (!expected.entryOwnerId && argDelta > 0) {
                expected.entryOwnerId = 0;
            }
            if (argAfter == expected) {
                return true;
            }
            expected.entryOwnerId.reset();
            return expected.total == 0 && argAfter == expected;
        }

        // True when the stack may give argCount units that are all plain: an observed, unowned entry
        // with no flags and no extra-data list at all, because the transfer cannot be shown to take
        // only plain units from a stack that has one.
        bool canGive(const TradeStack& argStack, std::int64_t argCount) {
            return isSound(argStack) && argStack.entryOwnerId == RE::FormID{0} && !argStack.questObject && !argStack.worn &&
                   !argStack.enchanted && argStack.lists.empty() && argStack.plainCount() >= argCount;
        }

        // True when the player's gold may give argCount plain units although some of its units are tagged.
        // Gold picked up from the world keeps one unowned list per pickup holding only the reference
        // handle it came from, with an optional count. Such lists are never touched: the payment passes no
        // list, so it can only take plain units, and the move is accepted afterwards only when every list,
        // flag and owner is exactly as it was (matchesPlainMove). Any other list shape is still refused.
        bool canGiveGold(const TradeStack& argStack, std::int64_t argCount) {
            if (!isSound(argStack) || argStack.entryOwnerId != RE::FormID{0} || argStack.questObject || argStack.worn || argStack.enchanted ||
                argStack.plainCount() < argCount) {
                return false;
            }
            // 0x1C is ExtraDataType::kReferenceHandle; the number is what the log prints.
            static const std::uint32_t REFERENCE_HANDLE = 0x1C;
            static const std::uint32_t COUNT = static_cast<std::uint32_t>(RE::ExtraDataType::kCount);
            return std::ranges::all_of(argStack.lists, [](const TradeExtraList& argList) {
                return argList.ownerId == 0 && argList.count > 0 && argList.leveled() == TradeExtraList::Leveled::ABSENT &&
                       std::ranges::all_of(argList.types, [](std::uint32_t argType) { return argType == REFERENCE_HANDLE || argType == COUNT; });
            });
        }

        // True when the stack may receive plain units: no list, flag or owner. An unobserved entry is
        // accepted only for an empty stack.
        bool canReceive(const TradeStack& argStack) {
            if (!isSound(argStack) || (!argStack.entryOwnerId && argStack.total != 0)) {
                return false;
            }
            return argStack.entryOwnerId.value_or(0) == 0 && argStack.lists.empty() && !argStack.questObject && !argStack.worn && !argStack.enchanted;
        }

        // True when the NPC's gold may receive the price. A plain stack follows canReceive(). The one
        // other shape accepted is the one qualified on a real merchant: tagged units in exactly one
        // unowned list holding only a count and a present leveled-item entry. That list only receives;
        // the payment must leave it identical while adding plain gold, including on later purchases.
        bool canReceiveGold(const TradeStack& argStack) {
            if (argStack.lists.empty()) {
                return canReceive(argStack);
            }
            static const std::vector<std::uint32_t> ALLOWED_TYPES = {static_cast<std::uint32_t>(RE::ExtraDataType::kCount),
                static_cast<std::uint32_t>(RE::ExtraDataType::kLeveledItem)};
            const auto& list = argStack.lists.front();
            return isSound(argStack) && argStack.entryOwnerId == RE::FormID{0} && !argStack.questObject && !argStack.worn && !argStack.enchanted &&
                   argStack.lists.size() == 1 && list.types == ALLOWED_TYPES && list.ownerId == 0 && list.leveled() == TradeExtraList::Leveled::PRESENT &&
                   list.count > 0 && argStack.listedCount == list.count && argStack.plainCount() >= 0;
        }

        // Short text of one stack for the log; every part is bounded by the read limits.
        std::string describeStack(const TradeStack& argStack) {
            std::string lists;
            for (const auto& list : argStack.lists) {
                std::string types;
                for (const auto type : list.types) {
                    types += std::format("{}{:02X}", types.empty() ? "" : ",", type);
                }
                // A missing typed entry is "absent", kept apart from a present entry holding 00000000.
                const auto leveledItem = list.leveledItemId ? std::format("{:08X}", *list.leveledItemId) : std::string("absent");
                lists += std::format("{{count={} owner={:08X} types=[{}] leveled={} leveled_bit={} leveled_item={}}}", list.count, list.ownerId, types,
                    static_cast<int>(list.leveled()), list.leveledBit, leveledItem);
            }
            const auto owner = argStack.entryOwnerId ? std::format("{:08X}", *argStack.entryOwnerId) : std::string("unobserved");
            return std::format("total={} plain={} quest={} worn={} enchanted={} truncated={} readable={} owner={} [{}]", argStack.total,
                argStack.plainCount(), argStack.questObject, argStack.worn, argStack.enchanted, argStack.truncated, argStack.readable, owner, lists);
        }
    }

    TradeExtraList::Leveled TradeExtraList::leveled() const {
        // The presence bit, the typed lookup and the type walk must all agree.
        const auto nodes = std::ranges::count(types, static_cast<std::uint32_t>(RE::ExtraDataType::kLeveledItem));
        if (!leveledBit && !leveledItemId && nodes == 0) {
            return Leveled::ABSENT;
        }
        if (leveledBit && leveledItemId && nodes == 1) {
            return Leveled::PRESENT;
        }
        return Leveled::INCONSISTENT;
    }

    RE::TESBoundObject* TradeTransfer::goldForm() {
        // Gold001 is a misc item; any other form under that id is not traded with.
        auto* gold = RE::TESForm::LookupByID<RE::TESBoundObject>(GOLD_FORM_ID);
        return gold && gold->Is(RE::FormType::Misc) && gold->IsGold() ? gold : nullptr;
    }

    TradeStack TradeTransfer::captureOne(RE::TESObjectREFR* argOwner, RE::TESBoundObject* argObject) {
        // Same filtered read as a purchase. A missing owner or object is not readable.
        return captureStack(argOwner, argObject);
    }

    bool TradeTransfer::canGivePlain(const TradeStack& argStack, std::int32_t argCount) {
        // Zero is not a gift. The purchase rule refuses any stack that is not entirely plain.
        return argCount > 0 && canGive(argStack, argCount);
    }

    bool TradeTransfer::canReceivePlain(const TradeStack& argStack, std::int32_t argCount) {
        // The receiver's total is added in 64 bits, the same bound a purchase uses before it moves an item.
        return argCount > 0 && std::int64_t{argStack.total} + argCount <= MAX_STACK_TOTAL && canReceive(argStack);
    }

    bool TradeTransfer::plainMoveExact(const TradeStack& argBefore, const TradeStack& argAfter, std::int64_t argDelta) {
        // Lists, flags and owner must be unchanged. Only the plain count may move.
        return matchesPlainMove(argBefore, argAfter, argDelta);
    }

    TradeStacks TradeTransfer::capture(const TradeParties& argParties) {
        // Four filtered reads, each of a single object, never a whole inventory.
        return {captureStack(argParties.player, argParties.item), captureStack(argParties.npc, argParties.item),
            captureStack(argParties.player, argParties.gold), captureStack(argParties.npc, argParties.gold)};
    }

    TradeTransfer::Refusal TradeTransfer::check(const TradeStacks& argStacks, std::int32_t argPrice) {
        // Funds come first, so the player hears about them before any shape problem. Totals are added in
        // 64 bits, so an absurd stack can never wrap into range.
        if (argPrice <= 0 || std::int64_t{argStacks.npcGold.total} + argPrice > MAX_STACK_TOTAL ||
            std::int64_t{argStacks.playerItem.total} + ITEM_COUNT > MAX_STACK_TOTAL) {
            return Refusal::TOO_MUCH;
        }
        if (argStacks.playerGold.readable && argStacks.playerGold.total < argPrice) {
            return Refusal::NO_FUNDS;
        }
        if (!canGive(argStacks.playerGold, argPrice) || !canReceiveGold(argStacks.npcGold)) {
            return Refusal::GOLD_NOT_PLAIN;
        }
        if (!canGive(argStacks.npcItem, ITEM_COUNT)) {
            return Refusal::ITEM_NOT_PLAIN;
        }
        if (!canReceive(argStacks.playerItem)) {
            return Refusal::PLAYER_ITEM_NOT_PLAIN;
        }
        return Refusal::NONE;
    }

    TradeTransfer::Result TradeTransfer::buy(const TradeParties& argParties, const TradeStacks& argBefore, std::int32_t argPrice,
        const std::function<bool()>& argSameParties) {
        // Step 1, the item: the NPC's stack has no extra data, so passing no list can only take a plain
        // unit. Nothing after this call is trusted until the participants are checked again.
        if (!argSameParties()) {
            spdlog::warn("trade_purchase_refused reason=parties_changed_before_item");
            return Result::REFUSED;
        }
        static_cast<void>(argParties.npc->RemoveItem(argParties.item, ITEM_COUNT, RE::ITEM_REMOVE_REASON::kStoreInContainer, nullptr, argParties.player));
        if (!argSameParties()) {
            spdlog::critical("trade_purchase_blocked reason=parties_changed_after_item before=({})", describe(argBefore));
            return Result::BLOCKED;
        }
        const auto afterItem = capture(argParties);
        const bool itemExact = matchesPlainMove(argBefore.npcItem, afterItem.npcItem, -ITEM_COUNT) &&
                               matchesPlainMove(argBefore.playerItem, afterItem.playerItem, ITEM_COUNT) && afterItem.playerGold == argBefore.playerGold &&
                               afterItem.npcGold == argBefore.npcGold;
        spdlog::info("trade_item_moved exact={} after=({})", itemExact, describe(afterItem));
        if (!itemExact) {
            spdlog::critical("trade_purchase_blocked reason=item_move_not_exact before=({}) after=({})", describe(argBefore), describe(afterItem));
            return Result::BLOCKED;
        }

        // Step 2, the payment from the player's plain gold, which also has no extra data. The item has
        // already moved, so a change of participants here blocks without paying or repairing.
        if (!argSameParties()) {
            spdlog::critical("trade_purchase_blocked reason=parties_changed_before_payment before=({}) after=({})", describe(argBefore), describe(afterItem));
            return Result::BLOCKED;
        }
        static_cast<void>(argParties.player->RemoveItem(argParties.gold, argPrice, RE::ITEM_REMOVE_REASON::kStoreInContainer, nullptr, argParties.npc));
        if (!argSameParties()) {
            spdlog::critical("trade_purchase_blocked reason=payment_uncertain_parties_changed before=({})", describe(argBefore));
            return Result::BLOCKED;
        }
        const auto afterPayment = capture(argParties);
        // What was paid is read from the player's actual decrease; the NPC must show the same plain rise.
        const auto paid = std::int64_t{argBefore.playerGold.total} - std::int64_t{afterPayment.playerGold.total};
        const bool balanced = paid >= 0 && paid <= argPrice && afterPayment.playerItem == afterItem.playerItem && afterPayment.npcItem == afterItem.npcItem &&
                              matchesPlainMove(argBefore.playerGold, afterPayment.playerGold, -paid) && matchesPlainMove(argBefore.npcGold, afterPayment.npcGold, paid);
        spdlog::info("trade_gold_moved balanced={} paid={} price={} after=({})", balanced, paid, argPrice, describe(afterPayment));
        if (balanced && paid == argPrice) {
            return Result::COMPLETED;
        }
        if (!balanced || paid != 0) {
            // A partial or unproven payment is never repaired: no gold is moved back or created.
            spdlog::critical("trade_purchase_blocked reason={} paid={} price={} before=({}) after=({})", balanced ? "verified_partial_payment" : "payment_uncertain",
                paid, argPrice, describe(argBefore), describe(afterPayment));
            return Result::BLOCKED;
        }

        // No gold moved at all: the item goes back once with the mirror call, and only an exact
        // return of all four stacks counts as undone.
        if (!argSameParties()) {
            spdlog::critical("trade_purchase_blocked reason=parties_changed_before_return");
            return Result::BLOCKED;
        }
        static_cast<void>(argParties.player->RemoveItem(argParties.item, ITEM_COUNT, RE::ITEM_REMOVE_REASON::kStoreInContainer, nullptr, argParties.npc));
        if (!argSameParties()) {
            spdlog::critical("trade_purchase_blocked reason=parties_changed_after_return");
            return Result::BLOCKED;
        }
        const auto restored = capture(argParties);
        if (restored != argBefore) {
            spdlog::critical("trade_purchase_blocked reason=return_not_exact before=({}) after=({})", describe(argBefore), describe(restored));
            return Result::BLOCKED;
        }
        spdlog::warn("trade_purchase_undone reason=payment_not_applied after=({})", describe(restored));
        return Result::UNDONE;
    }

    TradeTransfer::Refusal TradeTransfer::checkGold(const TradeStack& argPlayerGold, const TradeStack& argNpcGold, std::int32_t argAmount) {
        // Funds and the read limit come before shape. Totals are added in 64 bits so a large stack cannot
        // wrap into range. The player must be able to give plain gold, and the NPC must be able to receive it.
        if (argAmount <= 0 || std::int64_t{argAmount} > MAX_STACK_TOTAL || std::int64_t{argNpcGold.total} + argAmount > MAX_STACK_TOTAL) {
            return Refusal::TOO_MUCH;
        }
        if (argPlayerGold.readable && argPlayerGold.total < argAmount) {
            return Refusal::NO_FUNDS;
        }
        if (!canGiveGold(argPlayerGold, argAmount) || !canReceiveGold(argNpcGold)) {
            return Refusal::GOLD_NOT_PLAIN;
        }
        return Refusal::NONE;
    }

    TradeTransfer::Result TradeTransfer::takeGold(RE::PlayerCharacter* argPlayer, RE::Actor* argNpc, RE::TESBoundObject* argGold,
        const TradeStack& argPlayerGold, const TradeStack& argNpcGold, std::int32_t argAmount, const std::function<bool()>& argSameParties) {
        // Nothing in this function adds gold, moves it back, or calls the engine transfer twice.
        if (!argPlayer || !argNpc || argPlayer == argNpc) {
            spdlog::warn("trade_take_gold_refused reason=parties");
            return Result::REFUSED;
        }
        const auto* expectedGold = goldForm();
        if (!argGold || argGold != expectedGold) {
            spdlog::warn("trade_take_gold_refused reason=gold_form");
            return Result::REFUSED;
        }
        const auto refusal = checkGold(argPlayerGold, argNpcGold, argAmount);
        if (refusal != Refusal::NONE) {
            const char* refusalText = "unknown";
            switch (refusal) {
                case Refusal::NO_FUNDS:
                    refusalText = "no_funds";
                    break;
                case Refusal::GOLD_NOT_PLAIN:
                    refusalText = "gold_not_plain";
                    break;
                case Refusal::TOO_MUCH:
                    refusalText = "too_much";
                    break;
                default:
                    break;
            }
            spdlog::warn("trade_take_gold_refused reason=preflight refusal={}", refusalText);
            return Result::REFUSED;
        }
        if (!argSameParties || !argSameParties()) {
            spdlog::warn("trade_take_gold_refused reason=parties_changed_before");
            return Result::REFUSED;
        }
        const auto playerNow = captureOne(argPlayer, argGold);
        const auto npcNow = captureOne(argNpc, argGold);
        if (playerNow != argPlayerGold || npcNow != argNpcGold) {
            spdlog::warn("trade_take_gold_refused reason=stacks_changed amount={} confirmed_player=({}) confirmed_npc=({}) player=({}) npc=({})", argAmount,
                describeStack(argPlayerGold), describeStack(argNpcGold), describeStack(playerNow), describeStack(npcNow));
            return Result::REFUSED;
        }
        if (!argSameParties()) {
            spdlog::warn("trade_take_gold_refused reason=parties_changed_before");
            return Result::REFUSED;
        }

        // No list is passed, so only plain units can be taken; the check below proves every list stayed as it was.
        static_cast<void>(argPlayer->RemoveItem(argGold, argAmount, RE::ITEM_REMOVE_REASON::kStoreInContainer, nullptr, argNpc));
        if (!argSameParties()) {
            spdlog::critical("trade_take_gold_blocked reason=parties_changed_after amount={} player=({}) npc=({})", argAmount, describeStack(argPlayerGold),
                describeStack(argNpcGold));
            return Result::BLOCKED;
        }
        const auto afterPlayer = captureOne(argPlayer, argGold);
        const auto afterNpc = captureOne(argNpc, argGold);
        const bool exact = matchesPlainMove(argPlayerGold, afterPlayer, -std::int64_t{argAmount}) && matchesPlainMove(argNpcGold, afterNpc, argAmount);
        spdlog::info("trade_take_gold_moved exact={} amount={} player=({}) npc=({})", exact, argAmount, describeStack(afterPlayer), describeStack(afterNpc));
        if (exact) {
            return Result::COMPLETED;
        }
        // A call that left both stacks on an exact plain move of zero is a no-op, so nothing is retried.
        const bool unchanged = matchesPlainMove(argPlayerGold, afterPlayer, 0) && matchesPlainMove(argNpcGold, afterNpc, 0);
        if (unchanged) {
            spdlog::warn("trade_take_gold_refused reason=not_applied amount={} player=({}) npc=({})", argAmount, describeStack(afterPlayer), describeStack(afterNpc));
            return Result::REFUSED;
        }
        const auto removed = std::int64_t{argPlayerGold.total} - std::int64_t{afterPlayer.total};
        const auto gained = std::int64_t{afterNpc.total} - std::int64_t{argNpcGold.total};
        const bool partial = removed > 0 && removed < argAmount && removed == gained && matchesPlainMove(argPlayerGold, afterPlayer, -removed) &&
                             matchesPlainMove(argNpcGold, afterNpc, gained);
        spdlog::critical(
            "trade_take_gold_blocked reason={} removed={} gained={} amount={} before_player=({}) before_npc=({}) after_player=({}) after_npc=({})",
            partial ? "partial" : "uncertain", removed, gained, argAmount, describeStack(argPlayerGold), describeStack(argNpcGold),
            describeStack(afterPlayer), describeStack(afterNpc));
        return Result::BLOCKED;
    }

    std::string TradeTransfer::describe(const TradeStacks& argStacks) {
        // Same order as TradeStacks.
        return std::format("player_item=({}) npc_item=({}) player_gold=({}) npc_gold=({})", describeStack(argStacks.playerItem),
            describeStack(argStacks.npcItem), describeStack(argStacks.playerGold), describeStack(argStacks.npcGold));
    }

    std::string TradeTransfer::describeGold(const TradeStack& argPlayerGold, const TradeStack& argNpcGold) {
        // Only the two stacks a gold request reads, in the order the transfer moves them.
        return std::format("player_gold=({}) npc_gold=({})", describeStack(argPlayerGold), describeStack(argNpcGold));
    }
}
