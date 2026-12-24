// Background Life roster, package watcher and time skip reports. See BglRoster.h.

#include "features/bgl/BglRoster.h"
#include "skyrim/GameTask.h"

#include "core/LoadEpoch.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"
#include "net/ApiClient.h"
#include "skyrim/ActorPosition.h"

#include <algorithm>
#include <system_error>
#include <thread>

namespace chim {
    void BglRoster::synchronize() {
        // Queued in the ready handler right after save/loaded or save/created. ApiClient sends in
        // order and the server restores NPC rows before it answers save/loaded, so this normally
        // lands once the restore is done; a 409 only means the save message itself failed or lagged.
        const auto epoch = LoadEpoch::ready();
        if (epoch == 0) {
            return;
        }
        sendRoster(epoch, 1);
    }

    void BglRoster::sendRoster(std::uint64_t argOriginEpoch, int argAttempt) {
        // 1. The co-save copy goes out as {plugin, refid} pairs, as the server stores actors.
        // 2. 200: the server's roster replaces it on the game thread, if the same game still runs.
        // 3. 409: asked again after SYNC_RETRY_DELAY, at most MAX_SYNC_ATTEMPTS times in all.
        const auto     roster = actors.load();
        nlohmann::json mirror = nlohmann::json::array();
        for (const auto actorId : *roster) {
            mirror.push_back(actorKey(actorId));
        }
        nlohmann::json body = {{"type", "bgl.roster"}, {"playthrough_id", SaveState::playthroughId()}, {"npcs", std::move(mirror)}};
        const bool queued = ApiClient::get().post(ROSTER_PATH, std::move(body), [argOriginEpoch, argAttempt](const ApiResponse& argResponse) {
            if (argResponse.withdrawn) {
                return;
            }
            auto* tasks = SKSE::GetTaskInterface();
            if (argResponse.status == 200 && argResponse.body.is_object() && argResponse.body.contains("npcs") && argResponse.body["npcs"].is_array()) {
                if (argResponse.body.contains("differences")) {
                    spdlog::info("bgl_roster_synchronized attempt={} differences={}", argAttempt, argResponse.body["differences"].dump());
                }
                if (tasks) {
                    GameTask::add(tasks, [argOriginEpoch, npcs = argResponse.body["npcs"]]() {
                        if (LoadEpoch::isReady(argOriginEpoch)) {
                            applyServerRoster(npcs);
                        }
                    });
                }
                return;
            }
            if (argResponse.status == 409 && argAttempt < MAX_SYNC_ATTEMPTS && tasks) {
                spdlog::info("bgl_roster_retry attempt={} answer={}", argAttempt, argResponse.body.dump());
                try {
                    std::thread([argOriginEpoch, argAttempt, tasks]() {
                        std::this_thread::sleep_for(SYNC_RETRY_DELAY);
                        GameTask::add(tasks, [argOriginEpoch, argAttempt]() {
                            if (LoadEpoch::isReady(argOriginEpoch)) {
                                sendRoster(argOriginEpoch, argAttempt + 1);
                            }
                        });
                    }).detach();
                } catch (const std::system_error& argError) {
                    spdlog::error("bgl_roster_retry_failed code={}", argError.code().value());
                }
                return;
            }
            // The co-save copy stays in use; the next load or reconnection asks again.
            spdlog::error("bgl_roster_failed attempt={} status={} error={} answer={}", argAttempt, argResponse.status, argResponse.error,
                argResponse.body.dump());
        }, argOriginEpoch);
        if (!queued) {
            spdlog::error("bgl_roster_not_queued attempt={}", argAttempt);
        }
    }

    void BglRoster::applyServerRoster(const nlohmann::json& argNpcs) {
        // Every actor of every NPC is looked up in the current load order. An actor whose plugin is
        // not loaded is skipped and counted; it cannot raise package events in this game anyway.
        ActorSet    next;
        std::size_t missing = 0;
        for (const auto& npc : argNpcs) {
            if (!npc.is_object() || !npc.contains("actors") || !npc["actors"].is_array()) {
                continue;
            }
            for (const auto& actor : npc["actors"]) {
                const auto plugin = actor.is_object() ? actor.value("plugin", std::string()) : std::string();
                const auto refid = actor.is_object() ? actor.value("refid", std::string()) : std::string();
                const auto formId = ReferenceResolver::parseRid(refid);
                RE::Actor* found = nullptr;
                if (formId) {
                    found = plugin.empty() ? ReferenceResolver::findActor(*formId) : ReferenceResolver::findActor(plugin, *formId);
                }
                if (found) {
                    next.insert(found->GetFormID());
                } else {
                    ++missing;
                }
            }
        }
        spdlog::info("bgl_roster_applied npcs={} actors={} missing={} all_package_events={} roster_package_events={}", argNpcs.size(),
            next.size(), missing, packageEvents.load(), rosterPackageEvents.load());
        publish(std::move(next));
    }

    void BglRoster::onPackageEvent(RE::FormID argActorId, RE::FormID argPackageId, std::uint32_t argType) {
        // 1. The roster lookup comes first and is lock-free: almost every event ends here.
        // 2. kEnd is followed by the next package's kStart, so only starts and changes count.
        // 3. During a wait or sleep the change is only logged; the end of the skip reports everyone.
        // 4. Otherwise one report per new package, and one per kChange of the same package (a package
        //    changes state while it runs, so the server sees it sooner), at most one per PACKAGE_DEBOUNCE
        //    per NPC. A change is not an arrival marker: in game a Travel package changed 3 s after it
        //    started. The server decides arrivals from the reported positions.
        // The counters and the first-event line show in chim.log that the sink receives events at all.
        if (packageEvents.fetch_add(1) == 0) {
            spdlog::info("bgl_package_sink_alive actor={} package={} type={}", ReferenceResolver::toRid(argActorId),
                ReferenceResolver::toRid(argPackageId), argType);
        }
        if (!contains(argActorId)) {
            return;
        }
        rosterPackageEvents.fetch_add(1);
        spdlog::info("bgl_package_event actor={} package={} type={} skipping={}", ReferenceResolver::toRid(argActorId),
            ReferenceResolver::toRid(argPackageId), argType, skippingTime.load());
        constexpr std::uint32_t CHANGE = 1;
        constexpr std::uint32_t END = 2;
        if (argType == END) {
            return;
        }
        if (skippingTime.load()) {
            skippedEvents.fetch_add(1);
            return;
        }
        const auto now = std::chrono::steady_clock::now();
        {
            std::lock_guard lock(reportsMutex);
            auto& last = lastReports[argActorId];
            if (last.packageId == argPackageId && argType != CHANGE) {
                return;
            }
            if (last.packageId != 0 && now - last.at < PACKAGE_DEBOUNCE) {
                spdlog::info("bgl_package_debounced actor={} package={}", ReferenceResolver::toRid(argActorId), ReferenceResolver::toRid(argPackageId));
                return;
            }
            last = {argPackageId, now};
        }
        const auto epoch = LoadEpoch::ready();
        auto*      tasks = SKSE::GetTaskInterface();
        if (epoch == 0 || !tasks) {
            return;
        }
        GameTask::add(tasks, [argActorId, epoch]() {
            if (LoadEpoch::isReady(epoch)) {
                reportPositions({argActorId}, "package", epoch);
            }
        });
    }

    void BglRoster::onTimeSkip(bool argStarted, const char* argKind) {
        // Most package trouble of the old system came from waits: dozens of changes in one skip.
        // They are logged, not reported; the end of the skip sends one fresh sample per roster NPC.
        const auto roster = actors.load();
        if (argStarted) {
            skippedEvents = 0;
            skippingTime = true;
            spdlog::info("bgl_time_skip_started kind={} roster={}", argKind, roster->size());
            return;
        }
        skippingTime = false;
        spdlog::info("bgl_time_skip_ended kind={} roster={} package_events={} all_package_events={} roster_package_events={}", argKind,
            roster->size(), skippedEvents.exchange(0), packageEvents.load(), rosterPackageEvents.load());
        const auto epoch = LoadEpoch::ready();
        auto*      tasks = SKSE::GetTaskInterface();
        if (roster->empty() || epoch == 0 || !tasks) {
            return;
        }
        {
            // The packages after a skip are new: the debounce starts over.
            std::lock_guard lock(reportsMutex);
            lastReports.clear();
        }
        std::vector<RE::FormID> actorIds(roster->begin(), roster->end());
        GameTask::add(tasks, [actorIds = std::move(actorIds), epoch]() {
            if (LoadEpoch::isReady(epoch)) {
                reportPositions(actorIds, "request", epoch);
            }
        });
    }

    void BglRoster::reportPositions(const std::vector<RE::FormID>& argActorIds, const char* argSource, std::uint64_t argOriginEpoch) {
        // Actors are looked up again here, on the game thread; one that is gone is left out. Each
        // reported package is logged, so package trouble can be followed in chim.log.
        const auto     gamets = SaveState::currentGamets();
        nlohmann::json samples = nlohmann::json::array();
        auto           flush = [&]() {
            if (samples.empty()) {
                return;
            }
            const auto count = samples.size();
            nlohmann::json body = {{"type", "bgl.positions"}, {"playthrough_id", SaveState::playthroughId()}, {"source", argSource},
                {"samples", std::move(samples)}};
            samples = nlohmann::json::array();
            const std::string source = argSource;
            const bool queued = ApiClient::get().post(POSITIONS_PATH, std::move(body), [source](const ApiResponse& argResponse) {
                if (argResponse.withdrawn) {
                    return;
                }
                if (argResponse.status != 200) {
                    spdlog::error("bgl_positions_failed source={} status={} error={} answer={}", source, argResponse.status, argResponse.error,
                        argResponse.body.dump());
                } else if (argResponse.body.is_object() && argResponse.body.contains("refused") && !argResponse.body["refused"].empty()) {
                    spdlog::warn("bgl_positions_refused source={} answer={}", source, argResponse.body.dump());
                }
            }, argOriginEpoch);
            if (!queued) {
                spdlog::error("bgl_positions_not_queued source={} samples={}", argSource, count);
            }
        };
        for (const auto actorId : argActorIds) {
            const auto* actor = RE::TESForm::LookupByID<RE::Actor>(actorId);
            if (!actor) {
                continue;
            }
            auto sample = ActorPosition::read(*actor, gamets);
            spdlog::info("bgl_position_read source={} actor={} package={} cell={} location={}", argSource, sample["rid"].get<std::string>(),
                sample["package"].dump(), sample["cell_rid"].dump(), sample["location_rid"].dump());
            samples.push_back(std::move(sample));
            if (samples.size() >= MAX_SAMPLES_PER_POST) {
                flush();
            }
        }
        flush();
    }

    nlohmann::json BglRoster::actorKey(RE::FormID argActorId) {
        // A light plugin (FE prefix) keeps only the last three digits; a regular one the last six.
        if (ReferenceResolver::isRuntimeForm(argActorId)) {
            return {{"plugin", ""}, {"refid", ReferenceResolver::toRid(argActorId)}};
        }
        const auto localId = (argActorId >> 24) == 0xFE ? (argActorId & 0xFFF) : (argActorId & 0xFFFFFF);
        return {{"plugin", ReferenceResolver::owningPlugin(argActorId)}, {"refid", ReferenceResolver::toRid(localId)}};
    }

    bool BglRoster::contains(RE::FormID argActorId) {
        // One atomic load and one hash lookup.
        return argActorId != 0 && actors.load()->contains(argActorId);
    }

    bool BglRoster::active() {
        // One atomic load; the set is replaced whole, never changed in place.
        return !actors.load()->empty();
    }

    void BglRoster::publish(ActorSet argActors) {
        // Readers keep the set they loaded until they are done with it.
        actors.store(std::make_shared<const ActorSet>(std::move(argActors)));
    }

    void BglRoster::write(SKSE::SerializationInterface& argInterface) {
        // Load-order FormIDs; SKSE's ResolveFormID fixes them if the load order changes. Nothing is
        // written for an empty roster, and an older plugin skips the record type.
        const auto roster = actors.load();
        if (roster->empty()) {
            return;
        }
        std::vector<RE::FormID> saved(roster->begin(), roster->end());
        if (saved.size() > MAX_RECORD_ACTORS) {
            saved.resize(MAX_RECORD_ACTORS);
        }
        const auto count = static_cast<std::uint32_t>(saved.size());
        if (!argInterface.OpenRecord(RECORD_TYPE, RECORD_VERSION) || !argInterface.WriteRecordData(&count, sizeof(count)) ||
            !argInterface.WriteRecordData(saved.data(), static_cast<std::uint32_t>(saved.size() * sizeof(RE::FormID)))) {
            spdlog::error("bgl_roster_write_failed count={}", count);
        }
    }

    void BglRoster::read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength) {
        // The copy is published at once, so package events are filtered before the server answers.
        // An actor whose plugin was removed is dropped.
        std::uint32_t count = 0;
        if (argVersion != RECORD_VERSION || argLength < sizeof(count) || argInterface.ReadRecordData(&count, sizeof(count)) != sizeof(count) ||
            count > MAX_RECORD_ACTORS || argLength != sizeof(count) + count * sizeof(RE::FormID)) {
            spdlog::warn("bgl_roster_record_skipped version={} length={}", argVersion, argLength);
            return;
        }
        ActorSet loaded;
        for (std::uint32_t index = 0; index < count; ++index) {
            RE::FormID savedId = 0;
            RE::FormID actorId = 0;
            if (argInterface.ReadRecordData(&savedId, sizeof(savedId)) != sizeof(savedId)) {
                spdlog::error("bgl_roster_read_failed index={}", index);
                break;
            }
            if (argInterface.ResolveFormID(savedId, actorId)) {
                loaded.insert(actorId);
            }
        }
        spdlog::info("bgl_roster_loaded count={} resolved={}", count, loaded.size());
        publish(std::move(loaded));
    }

    void BglRoster::reset() {
        // A new game or a load starts with no roster until the co-save or the server gives one.
        publish({});
        skippingTime = false;
        skippedEvents = 0;
        std::lock_guard lock(reportsMutex);
        lastReports.clear();
    }
}
