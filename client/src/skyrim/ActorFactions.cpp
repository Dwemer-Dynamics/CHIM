// Queries effective faction membership without traversing or mutating an actor's faction lists.
#include "skyrim/ActorFactions.h"

#include "core/Text.h"
#include "skyrim/ActorCondition.h"

#include <algorithm>
#include <iterator>
#include <unordered_map>

namespace chim {
    namespace {
        constexpr auto SKYRIM_ESM = "Skyrim.esm";
        // The load order slot (FF) the engine reserves for forms it creates while the game runs.
        constexpr RE::FormID RUNTIME_FORMS = 0xFF000000;

        // True when argActor is the expected live NPC on the game thread for this runtime.
        // The same gate read() used before nearby memberships were added.
        bool isReadableNpc(RE::Actor* argActor, RE::FormID argExpectedRef) {
            return REL::Module::get().version() == REL::Version{1, 6, 1170, 0} &&
                ActorCondition::onMainThread() && argActor && argExpectedRef && argActor->GetFormID() == argExpectedRef &&
                !argActor->IsPlayerRef() && !argActor->IsDeleted() && !argActor->IsDisabled() && !argActor->IsDead() &&
                argActor->Is3DLoaded() && argActor->GetParentCell() && argActor->GetActorRuntimeData().currentProcess &&
                argActor->GetActorBase();
        }

        // The original Skyrim.esm FACT for argLocalId, or null when that record cannot be confirmed.
        // A same-named faction from another plugin is rejected by the owning file and the local ID.
        RE::TESFaction* originalFaction(RE::TESDataHandler& argData, RE::FormID argLocalId) {
            auto* faction = argData.LookupForm<RE::TESFaction>(argLocalId, SKYRIM_ESM);
            const auto* origin = faction ? faction->GetFile(0) : nullptr;
            if (!origin || _stricmp(origin->GetFilename().data(), SKYRIM_ESM) != 0 || faction->GetLocalFormID() != argLocalId) {
                return nullptr;
            }
            return faction;
        }
    }

    std::optional<ActorFactionReading> ActorFactions::read(RE::Actor* actor, RE::FormID expectedRef) {
        // Keep the runtime and lifetime checks ahead of any actor data access.
        if (!isReadableNpc(actor, expectedRef)) {
            return std::nullopt;
        }
        auto* data = RE::TESDataHandler::GetSingleton();
        if (!data) {
            return std::nullopt;
        }

        constexpr RE::FormID GUILDS[] = {0x1F259, 0x29DA9, 0x4135B, 0x48362};
        ActorFactionReading reading;
        // Only query known original FACT records, even when another plugin uses the same display name.
        for (const auto local : GUILDS) {
            auto* faction = originalFaction(*data, local);
            if (!faction) {
                reading.complete = false;
                continue;
            }
            if (!actor->IsInFaction(faction)) {
                continue;
            }
            const auto rank = actor->GetFactionRank(faction, false);
            if (rank < 0 || rank > 127) {
                reading.complete = false;
                continue;
            }
            reading.guilds.push_back({local, rank});
        }
        return reading;
    }

    std::optional<std::vector<RE::FormID>> ActorFactions::readNearbyMemberships(RE::Actor* argActor, RE::FormID argExpectedRef) {
        // Same actor gate as read(). Membership is IsInFaction plus a current rank in 0..127.
        // The rank confirms membership and is not returned. An unconfirmed faction is left out.
        if (!isReadableNpc(argActor, argExpectedRef)) {
            return std::nullopt;
        }
        auto* data = RE::TESDataHandler::GetSingleton();
        if (!data) {
            return std::nullopt;
        }

        // College of Winterhold, Whiterun Guard, Imperial Legion, Stormcloaks, Greybeards, Companions.
        constexpr RE::FormID ALLOWED[] = {0x1F259, 0x2BE39, 0x2BF9A, 0x2BF9B, 0x2C6C8, 0x48362};
        std::vector<RE::FormID> memberships;
        memberships.reserve(std::size(ALLOWED));
        for (const auto local : ALLOWED) {
            auto* faction = originalFaction(*data, local);
            if (!faction || !argActor->IsInFaction(faction)) {
                continue;
            }
            const auto rank = argActor->GetFactionRank(faction, false);
            if (rank < 0 || rank > 127) {
                continue;
            }
            memberships.push_back(local);
        }
        return memberships;
    }

    std::vector<ActorMembership> ActorFactions::readAll(RE::Actor& argActor) {
        // 1. A change of the save comes after the base record entry of the same faction and replaces it.
        std::unordered_map<RE::TESFaction*, std::int8_t> ranks;
        std::vector<RE::TESFaction*>                     order;
        argActor.VisitFactions([&ranks, &order](RE::TESFaction* argFaction, std::int8_t argRank) {
            if (argFaction) {
                if (!ranks.contains(argFaction)) {
                    order.push_back(argFaction);
                }
                ranks[argFaction] = argRank;
            }
            return false;
        });

        // 2. Only current members of factions with a stable ID.
        const auto*                  crimeFaction = argActor.GetCrimeFaction();
        std::vector<ActorMembership> memberships;
        memberships.reserve(order.size());
        for (auto* faction : order) {
            const auto rank = ranks[faction];
            if (rank < 0) {
                continue;
            }
            // Confirm the membership still points to the registered faction before asking for its name.
            const auto formId = faction->GetFormID();
            if (formId >= RUNTIME_FORMS || RE::TESForm::LookupByID<RE::TESFaction>(formId) != faction || faction->IsDeleted()) {
                continue;
            }
            memberships.push_back({formId, rank, Text::limit(Text::from(faction->GetFullName()), MAX_NAME_LENGTH),
                faction->IsVendor(), faction == crimeFaction});
        }

        // 3. Large mod lists can exceed the bound: keep the memberships that can reach a prompt.
        if (memberships.size() > MAX_MEMBERSHIPS) {
            std::stable_partition(memberships.begin(), memberships.end(), [](const ActorMembership& argMembership) {
                return !argMembership.name.empty() || argMembership.vendor || argMembership.crime;
            });
            memberships.resize(MAX_MEMBERSHIPS);
        }
        return memberships;
    }
}
