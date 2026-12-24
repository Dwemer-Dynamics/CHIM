// Witnessed crime events. See CrimeEvents.h.

#include "features/context/CrimeEvents.h"

#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "core/Log.h"
#include "core/Text.h"
#include "features/context/ContextEvents.h"
#include "features/npcs/NpcRegistration.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"

#include <algorithm>
#include <format>
#include <limits>
#include <system_error>
#include <thread>
#include <utility>

namespace chim {
    namespace {
        // A delayed VM reply cannot establish who was detecting the player when the crime occurred.
        constexpr auto STAT_READ_TIMEOUT = std::chrono::milliseconds(1500);

        // Player updates pause in menus. A wall-clock deadline alone can expire in the console.
        constexpr auto MURDER_CHECK_INTERVAL = std::chrono::milliseconds(500);
        constexpr int MAX_MURDER_CHECKS = 10;

        // Above this many remembered repeats, entries older than the repeat window are dropped.
        constexpr std::size_t MAX_REMEMBERED_REPEATS = 64;

        // Lab only. Compare the game's knowledge lists with detection, without assigning an
        // unverified record to the current crime or sending any of these actors to the server.
        void traceCrimeKnowledge(RE::PackageNS::CRIME_TYPE argType, std::string_view argStage) {
            auto* lists = RE::ProcessLists::GetSingleton();
            auto* records = lists ? lists->globalCrimes[argType] : nullptr;
            std::size_t count = 0;
            if (records) {
                for (const auto* crime : *records) {
                    if (!crime || count == CrimeEvents::MAX_PENDING) {
                        break;
                    }
                    // Copy only handles while locked. Resolve them after releasing the record.
                    std::array<RE::ActorHandle, CrimeEvents::WITNESS_LIMIT> handles{};
                    std::size_t size = 0;
                    {
                        const RE::BSReadLockGuard guard(crime->lock);
                        for (const auto& actor : crime->actorsKnowOfCrime) {
                            if (size == handles.size()) {
                                break;
                            }
                            handles[size++] = actor;
                        }
                    }
                    std::string ids;
                    for (std::size_t i = 0; i < size; ++i) {
                        const auto actor = handles[i].get();
                        ids += actor ? std::format(" {:08X}", actor->GetFormID()) : " unloaded";
                    }
                    spdlog::info("crime_knowledge stage={} type={} record={} known={}", argStage, static_cast<int>(argType), count++, ids);
                }
            }
            if (!count) {
                spdlog::info("crime_knowledge stage={} type={} records=0", argStage, static_cast<int>(argType));
            }
        }

        // True when argSighting is from load argEpoch and happened at most argWindow before argMoment.
        // A sighting after argMoment (within the settle delay) also counts, because the game may
        // report the crime statistic before the hit, kill or activation that caused it.
        bool sightingFits(const RE::ObjectRefHandle& argReference, std::chrono::steady_clock::time_point argSeenAt, std::uint64_t argSightingEpoch,
            std::uint64_t argEpoch, std::chrono::steady_clock::time_point argMoment, std::chrono::seconds argWindow) {
            return argReference && argSightingEpoch == argEpoch && argSeenAt + argWindow >= argMoment;
        }
    }

    CrimeEvents& CrimeEvents::get() {
        // Built on first use; the waiter thread captures it, so it lives as long as the plugin.
        static CrimeEvents instance;
        return instance;
    }

    void CrimeEvents::onHit(RE::Actor* argAggressor, RE::Actor* argTarget) {
        // The hit notification can arrive after the game has charged the player for assault.
        if (!argAggressor || !argTarget || !argAggressor->IsPlayerRef() || argTarget->IsPlayerRef()) {
            return;
        }
        const auto now = std::chrono::steady_clock::now();
        const auto epoch = LoadEpoch::ready();
        if (!epoch) {
            return;
        }
        const auto target = argTarget->GetHandle();
        const bool sameFight = lastHit.reference.native_handle() == target.native_handle() && lastHit.epoch == epoch && now - lastHit.seenAt < ASSAULT_WINDOW;
        if (!sameFight) {
            // Keep the post-hit total as the baseline for a subsequent murder.
            snapshotBounties();
            lastHit = {target, 0, now, epoch};
        }
        lastHit.seenAt = now;
        if (const auto* faction = argTarget->GetCrimeFaction()) {
            // Consume the change once. Further blows before the stat reply retain the first charge.
            auto& before = violentBounties[faction->GetFormID()];
            const auto current = faction->GetCrimeGoldViolent();
            if (current > before) {
                lastHit.assaultDelta = current - before;
            }
            before = current;
        }
        // Query after the game finishes processing the hit. Legal combat leaves the count unchanged.
        GameTask::add(SKSE::GetTaskInterface(), [epoch]() {
            if (LoadEpoch::isReady(epoch)) {
                CrimeEvents::get().checkStat(CrimeKind::ASSAULT);
            }
        });
    }

    void CrimeEvents::onKill(RE::Actor* argKiller, RE::Actor* argVictim) {
        // Only the player's kills can be murders; whether the game calls it one is the statistic's job.
        if (!argKiller || !argVictim || !argKiller->IsPlayerRef() || argVictim->IsPlayerRef()) {
            return;
        }
        const auto epoch = LoadEpoch::ready();
        const auto victim = argVictim->GetHandle();
        // Read detection once on the game thread. A later counter rise must not add newcomers.
        if (!GameTask::add(SKSE::GetTaskInterface(), [this, epoch, victim]() {
            if (!LoadEpoch::isReady(epoch)) {
                return;
            }
            const auto now = std::chrono::steady_clock::now();
            lastKill = {victim, 0, now, epoch};
            killWitnesses = detectingActors();
            murderChecksLeft = MAX_MURDER_CHECKS;
            nextMurderCheck = now + MURDER_CHECK_INTERVAL;
            if (!Config::get().devTestInputFolder.empty()) {
                traceCrimeKnowledge(RE::PackageNS::CRIME_TYPE::kMurder, "death");
            }
            checkStat(CrimeKind::MURDER);
        })) {
            spdlog::warn("crime_stat_failed reason=death_task_rejected");
        }
    }

    void CrimeEvents::sampleViolentBounties() {
        // Only visit factions already tracked by the game. Keep theft and other nonviolent
        // charges out of the assault comparison, including when a bounty is paid or cleared.
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player) {
            return;
        }
        for (const auto& entry : crimeValue(*player).crimeGoldMap) {
            if (const auto* faction = entry.first) {
                violentBounties[faction->GetFormID()] = faction->GetCrimeGoldViolent();
            }
        }
    }

    void CrimeEvents::pollCrimeStats() {
        // The next hit needs a reading taken before the game updates the hold's bounty.
        if (LoadEpoch::ready()) {
            sampleViolentBounties();
        }
        // A dying actor can already be dead while Murders still has its old value.
        if (!lastKill.epoch || !LoadEpoch::isReady(lastKill.epoch)) {
            return;
        }
        const auto now = std::chrono::steady_clock::now();
        auto* ui = RE::UI::GetSingleton();
        if (now < nextMurderCheck || !ui || ui->GameIsPaused()) {
            return;
        }
        // Never exhaust the retry budget behind a single in-flight VM call.
        const auto& counter = counters[static_cast<std::size_t>(CrimeKind::MURDER)];
        if (counter.started != std::chrono::steady_clock::time_point{} && now - counter.started <= STAT_READ_TIMEOUT) {
            return;
        }
        if (!murderChecksLeft) {
            lastKill = {};
            killWitnesses.clear();
            return;
        }
        --murderChecksLeft;
        nextMurderCheck = now + MURDER_CHECK_INTERVAL;
        checkStat(CrimeKind::MURDER);
    }

    void CrimeEvents::onActivate(RE::TESObjectREFR* argActivator, RE::TESObjectREFR* argActivated) {
        // The owner is read now, because a picked-up item's reference is gone by the time the crime
        // is sent. An object without its own owner belongs to the owner of its cell (a shop, a house).
        if (!argActivator || !argActivated || !argActivator->IsPlayerRef() || argActivated->IsPlayerRef()) {
            return;
        }
        auto* owner = argActivated->GetOwner();
        if (!owner && !argActivated->As<RE::Actor>()) {
            auto* cell = argActivated->GetParentCell();
            owner = cell ? cell->GetOwner() : nullptr;
        }
        snapshotBounties();
        lastActivated = {argActivated->GetHandle(), owner ? owner->GetFormID() : 0, std::chrono::steady_clock::now(), LoadEpoch::ready()};
    }

    void CrimeEvents::onContainerMenu(bool argOpening) {
        // A failed attempt transfers nothing. Compare the target hold's nonviolent bounty
        // across the paused pickpocket menu, ignoring trades, looting and ordinary exits.
        const auto epoch = LoadEpoch::ready();
        if (argOpening) {
            pocket = {};
            pocketBounty = -1;
            auto* ui = RE::UI::GetSingleton();
            if (!epoch || !ui || !ui->IsMenuOpen(RE::ContainerMenu::MENU_NAME) ||
                RE::ContainerMenu::GetContainerMode() != RE::ContainerMenu::ContainerMode::kPickpocket) {
                return;
            }
            auto handle = RE::ContainerMenu::GetTargetRefHandle();
            RE::NiPointer<RE::TESObjectREFR> ref;
            if (!handle || !RE::LookupReferenceByHandle(handle, ref) || !ref) {
                return;
            }
            auto* actor = ref->As<RE::Actor>();
            if (!actor || actor->IsDead()) {
                return;
            }
            pocket = {actor->GetHandle(), 0, std::chrono::steady_clock::now(), epoch};
            lastActivated = pocket;
            if (auto* faction = actor->GetCrimeFaction()) {
                pocketBounty = faction->GetCrimeGoldNonViolent();
            }
            return;
        }
        if (pocketBounty < 0 || !epoch || pocket.epoch != epoch) {
            return;
        }
        const auto before = std::exchange(pocketBounty, -1);
        const auto ref = pocket.reference.get();
        auto* actor = ref ? ref->As<RE::Actor>() : nullptr;
        auto* faction = actor ? actor->GetCrimeFaction() : nullptr;
        if (faction && faction->GetCrimeGoldNonViolent() > before && pickedAt != pocket.seenAt) {
            lastActivated = pocket;
            recordCrime(CrimeKind::PICKPOCKET, true);
        }
    }

    // The VM returns a number on its own thread. Only the game thread touches crime state.
    class CrimeEvents::StatResult final : public RE::BSScript::IStackCallbackFunctor {
    public:
        // Bind this read to the save that requested it.
        StatResult(CrimeKind argKind, std::uint64_t argEpoch, std::chrono::steady_clock::time_point argStart) :
            kind(argKind), epoch(argEpoch), start(argStart) {}

        void operator()(RE::BSScript::Variable argValue) override {
            // Never compare counters across loads or treat a failed read as zero.
            const auto count = argValue.IsInt() ? argValue.GetSInt() : -1;
            if (!GameTask::add(SKSE::GetTaskInterface(), [stat = kind, loaded = epoch, requested = start, count]() {
                if (!LoadEpoch::isReady(loaded)) {
                    return;
                }
                auto& crimes = CrimeEvents::get();
                auto& counter = crimes.counters[static_cast<std::size_t>(stat)];
                if (counter.started != requested) {
                    return;
                }
                counter.started = {};
                if (count < 0) {
                    counter.value = -1;
                    spdlog::warn("crime_stat_failed reason=invalid_result");
                } else {
                    const auto previous = counter.value;
                    counter.value = count;
                    // Only a kill already has its own detection sample if a menu delays the reply.
                    const bool capturedKill = stat == CrimeKind::MURDER && crimes.lastKill.epoch == loaded;
                    if (!capturedKill && std::chrono::steady_clock::now() - requested > STAT_READ_TIMEOUT) {
                        spdlog::warn("crime_stat_failed reason=late_result");
                    } else if (previous >= 0 && count > previous) {
                        crimes.recordCrime(stat);
                    }
                }
                if (counter.recheck) {
                    crimes.checkStat(stat);
                }
            })) {
                spdlog::warn("crime_stat_failed reason=task_rejected");
            }
        }

        // A global function has no bound object.
        void SetObject(const RE::BSTSmartPointer<RE::BSScript::Object>&) override {}

    private:
        CrimeKind kind;
        std::uint64_t epoch;
        std::chrono::steady_clock::time_point start;
    };

    void CrimeEvents::onLoad() {
        // Counters are save-specific. Old callbacks carry their original load epoch.
        counters = {};
        lastHit = {};
        violentBounties.clear();
        sampleViolentBounties();
        murderChecksLeft = 0;
        lastKill = {};
        killWitnesses.clear();
        lastSent.clear();
        pocketBounty = -1;
        pickedAt = {};
        checkStat(CrimeKind::THEFT);
        checkStat(CrimeKind::ASSAULT);
        checkStat(CrimeKind::MURDER);
    }

    void CrimeEvents::checkStolenItems() {
        // Inventory gains and tracked notifications share a single baseline.
        checkStat(CrimeKind::THEFT);
    }

    void CrimeEvents::checkStat(CrimeKind argKind) {
        // Pockets Picked is reported directly. It has no counter slot.
        const auto epoch = LoadEpoch::ready();
        if (!epoch || argKind == CrimeKind::PICKPOCKET) {
            return;
        }
        auto& counter = counters[static_cast<std::size_t>(argKind)];
        const char* name = argKind == CrimeKind::MURDER ? "Murders" : argKind == CrimeKind::ASSAULT ? "Assaults" : "Items Stolen";
        // A lost callback must not disable this statistic for the rest of the save.
        const auto now = std::chrono::steady_clock::now();
        if (counter.started != std::chrono::steady_clock::time_point{} && now - counter.started <= STAT_READ_TIMEOUT) {
            counter.recheck = true;
            return;
        }
        if (counter.started != std::chrono::steady_clock::time_point{}) {
            counter.value = -1;
            spdlog::warn("crime_stat_failed reason=timeout");
        }
        counter.started = now;
        counter.recheck = false;
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> result{new StatResult(argKind, epoch, now)};
        if (!vm || !vm->DispatchStaticCall("Game", "QueryStat",
            RE::MakeFunctionArguments(RE::BSFixedString(name)), result)) {
            counter.started = {};
            counter.value = -1;
            spdlog::warn("crime_stat_failed reason=dispatch");
        }
    }

    void CrimeEvents::onTrackedStat(std::string_view argStat) {
        // Interned statistic names can retain the casing of the first caller.
        const auto stat = Text::folded(argStat);
        if (stat == "murders") {
            checkStat(CrimeKind::MURDER);
        } else if (stat == "assaults") {
            checkStat(CrimeKind::ASSAULT);
        } else if (stat == "items stolen") {
            checkStolenItems();
        } else if (stat == "pockets picked") {
            recordCrime(CrimeKind::PICKPOCKET);
        }
    }

    void CrimeEvents::recordCrime(CrimeKind kind, bool argAttempt) {
        // Use the saved detection sample for a kill even if the player has since moved away.
        const auto epoch = LoadEpoch::ready();
        if (epoch == 0) {
            return;
        }
        if (kind == CrimeKind::MURDER) {
            murderChecksLeft = 0;
        }
        if (!Config::get().devTestInputFolder.empty()) {
            using Type = RE::PackageNS::CRIME_TYPE;
            const auto type = kind == CrimeKind::MURDER ? Type::kMurder : kind == CrimeKind::ASSAULT ? Type::kAttack :
                kind == CrimeKind::PICKPOCKET ? Type::kPickpocket : Type::kSteal;
            // Leave the tracked-stat callback before taking a crime record's read lock.
            if (!GameTask::add(SKSE::GetTaskInterface(), [epoch, type, kind]() {
                if (LoadEpoch::isReady(epoch)) {
                    traceCrimeKnowledge(type, kindName(kind));
                }
            })) {
                spdlog::warn("crime_knowledge reason=task_rejected");
            }
        }
        // Both counters rise for one successful pickpocket. Prefer the specific signal
        // even when nobody saw it, whichever notification arrives first.
        const auto subject = kind == CrimeKind::MURDER ? lastKill : kind == CrimeKind::ASSAULT ? lastHit : lastActivated;
        if (kind == CrimeKind::PICKPOCKET && !argAttempt && subject.epoch == epoch) {
            pickedAt = subject.seenAt;
            std::erase_if(pending, [&](const PendingCrime& crime) {
                return crime.epoch == epoch && crime.subject.seenAt == pickedAt &&
                    (crime.kind == CrimeKind::THEFT || crime.attempt);
            });
        } else if (kind == CrimeKind::THEFT && subject.epoch == epoch && subject.seenAt == pickedAt) {
            return;
        }
        // Taking several items counts each one; a theft or pickpocket already waiting covers them.
        const bool perItem = kind == CrimeKind::THEFT || kind == CrimeKind::PICKPOCKET;
        if (perItem && std::ranges::any_of(pending, [kind, epoch, &subject](const PendingCrime& argCrime) {
            return argCrime.epoch == epoch && argCrime.kind == kind && argCrime.subject.seenAt == subject.seenAt;
        })) {
            return;
        }
        if (pending.size() >= MAX_PENDING) {
            spdlog::warn("crime_event_dropped reason=queue_full kind={}", kindName(kind));
            return;
        }
        if (kind == CrimeKind::ASSAULT) {
            // The pending event owns its copy even when another hit arrives during settlement.
            lastHit.assaultDelta = 0;
        }
        auto witnesses = kind == CrimeKind::MURDER && subject.epoch == epoch ? std::move(killWitnesses) : detectingActors();
        if (witnesses.empty()) {
            spdlog::info("crime_event_dropped reason=unwitnessed kind={}", kindName(kind));
            return;
        }
        // A bounty base from an earlier load means nothing here; this one is better than none.
        if (bountyBaseEpoch != epoch) {
            snapshotBounties();
        }
        const auto now = std::chrono::steady_clock::now();
        const auto moment = kind == CrimeKind::MURDER && subject.epoch == epoch ? subject.seenAt : now;
        pending.push_back({kind, moment, now + SETTLE_DELAY, epoch, ContextEvents::currentGametm(), std::move(witnesses), subject, argAttempt});
        nextSendAt = pending.front().sendAt.time_since_epoch().count();
        if (!startWaiter()) {
            // Without a waiter the crime is sent now, with whatever bounty the game has added so far.
            sendDueCrimes(true);
        }
    }

    void CrimeEvents::sendDueCrimes(bool argSendAll) {
        // Crimes are queued in time order, so the due ones are at the front. When no waiter can be
        // started for the rest, they are sent now rather than kept for a wake-up that never comes.
        const auto now = std::chrono::steady_clock::now();
        while (!pending.empty() && (argSendAll || pending.front().sendAt <= now)) {
            const auto crime = std::move(pending.front());
            pending.erase(pending.begin());
            sendCrime(crime);
        }
        if (pending.empty()) {
            return;
        }
        nextSendAt = pending.front().sendAt.time_since_epoch().count();
        if (!startWaiter()) {
            sendDueCrimes(true);
        }
    }

    void CrimeEvents::sendCrime(const PendingCrime& argCrime) {
        // Never resolve a captured reference against another save.
        if (!LoadEpoch::isReady(argCrime.epoch)) {
            spdlog::info("crime_event_dropped reason=load_changed kind={}", kindName(argCrime.kind));
            return;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player) {
            return;
        }
        const auto victim = findVictim(argCrime);
        const auto victimId = victim.actor ? victim.actor->GetFormID() : 0;

        // The victim is listed once, as the target; whether it also saw the player is in the payload.
        auto characters = nlohmann::json::array();
        characters.push_back({{"rid", ReferenceResolver::toRid(player->GetFormID())}, {"role", "actor"}});
        if (victim.actor) {
            characters.push_back({{"rid", ReferenceResolver::toRid(victimId)}, {"role", "target"}});
        }
        bool        victimSaw = false;
        std::size_t witnessCount = 0;
        for (const auto witnessId : argCrime.witnesses) {
            if (witnessId == victimId) {
                victimSaw = true;
                continue;
            }
            characters.push_back({{"rid", ReferenceResolver::toRid(witnessId)}, {"role", "witness"}});
            ++witnessCount;
        }
        if (witnessCount == 0 && !victimSaw) {
            spdlog::info("crime_event_dropped reason=unwitnessed kind={}", kindName(argCrime.kind));
            return;
        }

        // Keep a caught attempt distinct from a successful take.
        const auto now = std::chrono::steady_clock::now();
        if ((argCrime.kind == CrimeKind::THEFT || argCrime.kind == CrimeKind::PICKPOCKET) && !victim.key.empty()) {
            if (lastSent.size() > MAX_REMEMBERED_REPEATS) {
                std::erase_if(lastSent, [now](const auto& argEntry) { return now - argEntry.second > REPEAT_WINDOW; });
            }
            const auto key = std::string(kindName(argCrime.kind)) + (argCrime.attempt ? "|attempt|" : "|") + victim.key;
            const auto found = lastSent.find(key);
            if (found != lastSent.end() && now - found->second < REPEAT_WINDOW) {
                spdlog::info("crime_event_dropped reason=repeat kind={} victim={}", kindName(argCrime.kind), victim.key);
                return;
            }
            lastSent[key] = now;
        }

        const auto* faction = findCrimeFaction(victim.actor, argCrime.epoch);
        // Use the settled delta for charges posted after the hit. A charge already observed
        // at impact belongs to this assault even if the victim has since died.
        const auto impactDelta = argCrime.kind == CrimeKind::ASSAULT ? argCrime.subject.assaultDelta : 0;
        const auto delta = impactDelta > 0 ? impactDelta : bountyDelta(faction, argCrime.epoch);
        nlohmann::json payload = {
            {"action", "crime"},
            {"kind", kindName(argCrime.kind)},
            {"bounty_delta", delta},
            {"crime_faction", faction ? Text::from(faction->GetFormEditorID()) : std::string()},
            {"victim_witnessed", victimSaw},
            {"description", describe(argCrime.kind, victim.name)},
        };
        if (argCrime.attempt) {
            payload["attempt"] = true;
            payload["description"] = victim.name.empty() ? "The player was caught trying to pick a pocket." :
                std::format("The player was caught trying to pick {}'s pocket.", victim.name);
        }
        // Editor IDs are often not kept in memory by the game, so the faction's rid goes along too.
        if (faction) {
            payload["crime_faction_rid"] = ReferenceResolver::toRid(faction->GetFormID());
        }
        // The victim is registered first (idempotent), so npc.add reaches the server before the event.
        if (victim.actor) {
            NpcRegistration::registerActor(victim.actor);
        }
        spdlog::info("crime_event kind={} victim={} witnesses={} victim_saw={} bounty_delta={}", kindName(argCrime.kind),
            victim.key.empty() ? "none" : victim.key, witnessCount, victimSaw, payload["bounty_delta"].get<std::int32_t>());
        ContextEvents::sendCaptured("player.action", std::move(characters), ContextEvents::party(), std::move(payload), argCrime.epoch, argCrime.gametm);
        // An assault priced at impact already has its baseline. Preserve any later murder charge.
        if (!impactDelta) {
            snapshotBounties();
        }
    }

    CrimeEvents::Victim CrimeEvents::findVictim(const PendingCrime& argCrime) {
        // Murder and assault use the actor the player last killed or hit; theft uses the owner of what
        // the player last activated, and a pickpocket the actor whose pocket was opened.
        Victim victim;
        // Keep the target stable if another hit or activation occurs while the bounty settles.
        const auto moment = argCrime.committedAt;
        const auto& subject = argCrime.subject;
        switch (argCrime.kind) {
            case CrimeKind::MURDER:
                if (sightingFits(subject.reference, subject.seenAt, subject.epoch, argCrime.epoch, moment, MURDER_WINDOW)) {
                    victim.actor = subject.reference.get() ? subject.reference.get()->As<RE::Actor>() : nullptr;
                }
                // The death event may be missed (a kill by a spell's lingering effect); a dead hit target is next best.
                if (!victim.actor && sightingFits(lastHit.reference, lastHit.seenAt, lastHit.epoch, argCrime.epoch, moment, MURDER_WINDOW)) {
                    auto* hit = lastHit.reference.get() ? lastHit.reference.get()->As<RE::Actor>() : nullptr;
                    victim.actor = hit && hit->IsDead() ? hit : nullptr;
                }
                break;
            case CrimeKind::ASSAULT:
                if (sightingFits(subject.reference, subject.seenAt, subject.epoch, argCrime.epoch, moment, ASSAULT_WINDOW)) {
                    victim.actor = subject.reference.get() ? subject.reference.get()->As<RE::Actor>() : nullptr;
                }
                break;
            case CrimeKind::PICKPOCKET:
                if (sightingFits(subject.reference, subject.seenAt, subject.epoch, argCrime.epoch, moment, THEFT_WINDOW)) {
                    victim.actor = subject.reference.get() ? subject.reference.get()->As<RE::Actor>() : nullptr;
                }
                break;
            case CrimeKind::THEFT:
                if (subject.ownerId != 0 &&
                    sightingFits(subject.reference, subject.seenAt, subject.epoch, argCrime.epoch, moment, THEFT_WINDOW)) {
                    victim.actor = findOwnerActor(subject.ownerId);
                    // A faction or an absent owner still names the theft, so repeats can be recognised.
                    victim.key = std::format("owner:{:08X}", subject.ownerId);
                    if (!victim.actor) {
                        const auto* owner = RE::TESForm::LookupByID(subject.ownerId);
                        victim.name = owner ? Text::from(owner->GetName()) : std::string();
                    }
                }
                break;
        }
        if (victim.actor) {
            victim.name = Text::from(victim.actor->GetDisplayFullName());
            if (victim.key.empty()) {
                victim.key = ReferenceResolver::toRid(victim.actor->GetFormID());
            }
        }
        return victim;
    }

    RE::Actor* CrimeEvents::findOwnerActor(RE::FormID argOwnerId) {
        // An NPC owner is matched by its base, a faction owner by membership; the nearest loaded living
        // actor within listen distance wins, the same reach as the witnesses.
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* processLists = RE::ProcessLists::GetSingleton();
        auto* owner = RE::TESForm::LookupByID(argOwnerId);
        if (!player || !processLists || !owner) {
            return nullptr;
        }
        const auto* ownerNpc = owner->As<RE::TESNPC>();
        const auto* ownerFaction = owner->As<RE::TESFaction>();
        if (!ownerNpc && !ownerFaction) {
            return nullptr;
        }
        const auto origin = player->GetPosition();
        const auto radius = Config::get().listenDistance;
        RE::Actor* nearest = nullptr;
        float      nearestDistance = std::numeric_limits<float>::max();
        for (auto& handle : processLists->highActorHandles) {
            const auto actor = handle.get();
            if (!actor || actor->IsPlayerRef() || actor->IsDead()) {
                continue;
            }
            const auto distance = origin.GetDistance(actor->GetPosition());
            if (distance > radius || distance >= nearestDistance) {
                continue;
            }
            const bool owns = ownerNpc ? actor->GetActorBase() == ownerNpc : actor->IsInFaction(ownerFaction);
            if (owns) {
                nearest = actor.get();
                nearestDistance = distance;
            }
        }
        return nearest;
    }

    std::vector<RE::FormID> CrimeEvents::detectingActors() {
        // Distance is checked first because the detection request is the expensive part. A level
        // above zero means the actor detects the player right now, not merely that it is nearby.
        std::vector<RE::FormID> witnesses;
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* processLists = RE::ProcessLists::GetSingleton();
        if (!player || !processLists) {
            return witnesses;
        }
        const auto origin = player->GetPosition();
        const auto radius = Config::get().listenDistance;
        for (auto& handle : processLists->highActorHandles) {
            if (witnesses.size() >= WITNESS_LIMIT) {
                break;
            }
            const auto actor = handle.get();
            if (!actor || actor->IsPlayerRef() || actor->IsDead() || !actor->Is3DLoaded() || origin.GetDistance(actor->GetPosition()) > radius ||
                !NpcRegistration::isAllowedKind(actor.get())) {
                continue;
            }
            if (actor->RequestDetectionLevel(player) > 0) {
                witnesses.push_back(actor->GetFormID());
            }
        }
        return witnesses;
    }

    const RE::TESFaction* CrimeEvents::findCrimeFaction(RE::Actor* argVictim, std::uint64_t argEpoch) const {
        // The victim's own crime faction is the one its hold uses; without a victim the faction whose
        // bounty grew the most is the one the witnesses reported the crime to.
        if (argVictim) {
            if (const auto* faction = argVictim->GetCrimeFaction()) {
                return faction;
            }
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || bountyBaseEpoch != argEpoch) {
            return nullptr;
        }
        const RE::TESFaction* best = nullptr;
        std::int32_t          bestDelta = 0;
        for (const auto& entry : crimeValue(*player).crimeGoldMap) {
            const auto* faction = entry.first;
            if (!faction || !(faction->data.flags & RE::FACTION_DATA::kTrackCrime)) {
                continue;
            }
            const auto delta = bountyDelta(faction, argEpoch);
            if (delta > bestDelta) {
                best = faction;
                bestDelta = delta;
            }
        }
        return best;
    }

    std::int32_t CrimeEvents::bountyDelta(const RE::TESFaction* argFaction, std::uint64_t argEpoch) const {
        // A faction missing from the snapshot had no bounty then. A paid or cleared bounty is not a
        // negative crime, so the result never drops below zero.
        if (!argFaction || bountyBaseEpoch != argEpoch) {
            return 0;
        }
        const auto found = bountyBase.find(argFaction->GetFormID());
        const auto base = found != bountyBase.end() ? found->second : 0;
        return std::max(0, argFaction->GetCrimeGold() - base);
    }

    const RE::PlayerCharacter::CrimeValue& CrimeEvents::crimeValue(RE::PlayerCharacter& argPlayer) {
        // Skyrim 1.7.99 grew PlayerCharacter by 8 bytes ahead of the crime values, and the pinned CommonLib only
        // knows 0x3E0 and 0x3E8, so there it reads the map 8 bytes early. The flat runtimes read 0x3E0 / 0x3E8 /
        // 0x3F0 by version, as current CommonLibSSE-NG does. VR keeps CommonLib's own 0x9D0.
        if (REL::Module::IsVR()) {
            return argPlayer.GetCrimeValue();
        }
        constexpr REL::Version RUNTIME_SSE_1_7_99(1, 7, 99, 0);
        const auto version = REL::Module::get().version();
        std::ptrdiff_t offset = 0x3E0;
        if (version >= RUNTIME_SSE_1_7_99) {
            offset = 0x3F0;
        } else if (version >= SKSE::RUNTIME_SSE_1_6_629) {
            offset = 0x3E8;
        }
        return REL::RelocateMember<RE::PlayerCharacter::CrimeValue>(&argPlayer, offset);
    }

    void CrimeEvents::snapshotBounties() {
        // Every faction the player has ever had crime gold with is in the game's crime gold map.
        bountyBase.clear();
        bountyBaseEpoch = LoadEpoch::ready();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player) {
            return;
        }
        for (const auto& entry : crimeValue(*player).crimeGoldMap) {
            if (entry.first) {
                bountyBase[entry.first->GetFormID()] = entry.first->GetCrimeGold();
            }
        }
    }

    bool CrimeEvents::startWaiter() {
        // One thread at most: it sleeps until the earliest crime is due, sleeps again when that moved,
        // then queues the send on the game thread. It never touches the game itself.
        if (waiterRunning.exchange(true)) {
            return true;
        }
        try {
            std::thread([this]() {
                while (true) {
                    const auto deadline = std::chrono::steady_clock::time_point(std::chrono::nanoseconds(nextSendAt.load()));
                    const auto now = std::chrono::steady_clock::now();
                    if (now >= deadline) {
                        break;
                    }
                    std::this_thread::sleep_for(deadline - now);
                }
                waiterRunning = false;
                if (const auto* tasks = SKSE::GetTaskInterface()) {
                    GameTask::add(tasks, [this]() { sendDueCrimes(false); });
                }
            }).detach();
        } catch (const std::system_error& error) {
            waiterRunning = false;
            spdlog::error("crime_waiter_failed error={}", error.what());
            return false;
        }
        return true;
    }

    const char* CrimeEvents::kindName(CrimeKind argKind) {
        // The identifiers the server expects in the payload's kind.
        switch (argKind) {
            case CrimeKind::MURDER:
                return "murder";
            case CrimeKind::ASSAULT:
                return "assault";
            case CrimeKind::THEFT:
                return "theft";
            case CrimeKind::PICKPOCKET:
                return "pickpocket";
        }
        return "theft";
    }

    std::string CrimeEvents::describe(CrimeKind argKind, const std::string& argVictimName) {
        // The player is named by role, as in every other action description.
        if (argVictimName.empty()) {
            switch (argKind) {
                case CrimeKind::MURDER:
                    return "The player was seen committing murder.";
                case CrimeKind::ASSAULT:
                    return "The player was seen attacking someone.";
                case CrimeKind::THEFT:
                    return "The player was seen stealing.";
                case CrimeKind::PICKPOCKET:
                    return "The player was seen picking someone's pocket.";
            }
        }
        switch (argKind) {
            case CrimeKind::MURDER:
                return std::format("The player was seen murdering {}.", argVictimName);
            case CrimeKind::ASSAULT:
                return std::format("The player was seen attacking {}.", argVictimName);
            case CrimeKind::THEFT:
                return std::format("The player was seen stealing from {}.", argVictimName);
            case CrimeKind::PICKPOCKET:
                return std::format("The player was seen picking {}'s pocket.", argVictimName);
        }
        return "The player was seen committing a crime.";
    }
}
