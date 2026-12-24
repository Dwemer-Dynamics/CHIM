// The player's followers, remembered while unloaded. See FollowerParty.h.

#include "features/context/FollowerParty.h"

#include "core/LoadEpoch.h"
#include "core/Log.h"
#include "core/Text.h"
#include "features/context/ContextEvents.h"
#include "features/npcs/NpcRegistration.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/PlayerFollowers.h"

#include <algorithm>
#include <functional>
#include <iterator>
#include <string>

namespace chim {
    namespace {
        // The followers among the actors loaded near the player, in list order.
        std::vector<RE::FormID> loadedFollowers() {
            std::vector<RE::FormID> found;
            auto*                   processLists = RE::ProcessLists::GetSingleton();
            if (!processLists) {
                return found;
            }
            for (auto& handle : processLists->highActorHandles) {
                const auto actor = handle.get();
                if (actor && PlayerFollowers::isFollower(*actor)) {
                    found.push_back(actor->GetFormID());
                }
            }
            return found;
        }

        // The actor of a remembered FormID while its reference is in memory, else nullptr.
        RE::Actor* lookUp(RE::FormID argFormId) {
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(argFormId);
            return actor && !actor->IsDeleted() ? actor : nullptr;
        }

        // "A", "A and B", "A, B and C" for the names of argFormIds; an unreadable one is "a follower".
        std::string namesOf(const std::vector<RE::FormID>& argFormIds) {
            std::string text;
            for (std::size_t i = 0; i < argFormIds.size(); ++i) {
                auto*       actor = lookUp(argFormIds[i]);
                auto        name = actor ? Text::limit(Text::from(actor->GetDisplayFullName()), 80) : std::string();
                if (i > 0) {
                    text += i + 1 == argFormIds.size() ? " and " : ", ";
                }
                text += name.empty() ? "a follower" : name;
            }
            return text;
        }
    }

    FollowerParty& FollowerParty::get() {
        // Lives for the whole process, like the player update that polls it.
        static FollowerParty instance;
        return instance;
    }

    bool FollowerParty::sameLoad() {
        const auto ready = LoadEpoch::ready();
        if (ready == 0) {
            return false;
        }
        if (ready != epoch) {
            // Another save was loaded: its followers are rebuilt from what this load shows.
            epoch = ready;
            remembered.clear();
            observed.clear();
            reported.clear();
            nextPoll = {};
            loadedAt = std::chrono::steady_clock::now();
        }
        return true;
    }

    nlohmann::json FollowerParty::members() {
        // A remembered follower is left out as soon as it can be read and is no longer one, so a dismissal
        // never waits for the next look.
        auto members = nlohmann::json::array();
        if (!sameLoad()) {
            return members;
        }
        auto listed = loadedFollowers();
        for (const auto& entry : remembered) {
            auto* actor = lookUp(entry.formId);
            if (std::ranges::find(listed, entry.formId) == listed.end() && (!actor || PlayerFollowers::isFollower(*actor))) {
                listed.push_back(entry.formId);
            }
        }
        for (const auto formId : listed) {
            members.push_back({{"rid", ReferenceResolver::toRid(formId)}});
        }
        return members;
    }

    void FollowerParty::refresh() {
        const auto* calendar = RE::Calendar::GetSingleton();
        const float now = calendar ? calendar->GetDaysPassed() : 0.0f;
        const auto  loaded = loadedFollowers();
        for (const auto formId : loaded) {
            const auto entry = std::ranges::find(remembered, formId, &Remembered::formId);
            if (entry == remembered.end()) {
                remembered.push_back({formId, now});
            } else {
                entry->seenDays = now;
            }
        }
        // An unloaded follower stays while it still carries the flags, or while it cannot be read for a bounded time.
        std::erase_if(remembered, [&](Remembered& argEntry) {
            if (std::ranges::find(loaded, argEntry.formId) != loaded.end()) {
                return false;
            }
            if (auto* actor = lookUp(argEntry.formId)) {
                if (!PlayerFollowers::isFollower(*actor)) {
                    return true;
                }
                argEntry.seenDays = now;
                return false;
            }
            return now - argEntry.seenDays > FORGET_DAYS;
        });
        if (remembered.size() > MAX_REMEMBERED) {
            // The followers seen longest ago go first.
            std::ranges::sort(remembered, std::ranges::greater{}, &Remembered::seenDays);
            spdlog::warn("follower_party_trimmed count={} kept={}", remembered.size(), MAX_REMEMBERED);
            remembered.resize(MAX_REMEMBERED);
        }
    }

    std::vector<RE::FormID> FollowerParty::membership() const {
        std::vector<RE::FormID> ids;
        ids.reserve(remembered.size());
        for (const auto& entry : remembered) {
            ids.push_back(entry.formId);
        }
        std::ranges::sort(ids);
        return ids;
    }

    void FollowerParty::poll() {
        const auto now = std::chrono::steady_clock::now();
        if (!sameLoad() || now < nextPoll || !ActorCondition::onMainThread()) {
            return;
        }
        nextPoll = now + POLL_INTERVAL;
        refresh();
        auto current = membership();
        if (now - loadedAt < LOAD_GRACE) {
            observed = current;
            reported = std::move(current);
            return;
        }
        // A burst of changes, such as a whole group recruited, is told once it has held for one look.
        if (current != observed) {
            observed = std::move(current);
            return;
        }
        if (current != reported) {
            sendChange(reported, current);
            reported = std::move(current);
        }
    }

    void FollowerParty::sendChange(const std::vector<RE::FormID>& argBefore, const std::vector<RE::FormID>& argAfter) {
        // Both lists are sorted. Who joined and who left are the targets, so their own histories have it too.
        std::vector<RE::FormID> joined;
        std::vector<RE::FormID> left;
        std::ranges::set_difference(argAfter, argBefore, std::back_inserter(joined));
        std::ranges::set_difference(argBefore, argAfter, std::back_inserter(left));
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || (joined.empty() && left.empty())) {
            return;
        }
        auto characters = nlohmann::json::array({{{"rid", ReferenceResolver::toRid(player->GetFormID())}, {"role", "actor"}}});
        for (const auto* changed : {&joined, &left}) {
            for (const auto formId : *changed) {
                if (auto* actor = lookUp(formId)) {
                    NpcRegistration::registerActor(actor);
                }
                characters.push_back({{"rid", ReferenceResolver::toRid(formId)}, {"role", "target"}});
            }
        }
        std::string description;
        if (!joined.empty()) {
            description = namesOf(joined) + " joined the player's party.";
        }
        if (!left.empty()) {
            description += (description.empty() ? "" : " ") + namesOf(left) + " left the player's party.";
        }
        spdlog::info("follower_party_changed joined={} left={} members={}", joined.size(), left.size(), argAfter.size());
        ContextEvents::sendCaptured("player.action", std::move(characters), ContextEvents::party(),
            {{"action", "party_changed"}, {"description", std::move(description)}}, LoadEpoch::ready(), ContextEvents::currentGametm());
    }
}
