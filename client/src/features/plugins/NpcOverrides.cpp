// NpcOverrides implementation. Entries carry the load epoch they began in, so a load ends them without a hook. Reports
// carry the ready load's ids and are posted on the ordered queue; the server keeps them per load session.

#include "features/plugins/NpcOverrides.h"

#include "core/AgentRegistry.h"
#include "core/LoadEpoch.h"
#include "features/plugins/ActorLocks.h"
#include "features/references/ReferenceResolver.h"
#include "features/speech/MouthBusy.h"
#include "net/ApiClient.h"

#include <algorithm>
#include <charconv>
#include <regex>
#include <utility>

namespace chim {
    namespace {
        // A whole number from argText within [argMin, argMax], or nothing.
        std::optional<int> wholeNumber(const std::string& argText, int argMin, int argMax) {
            int        value = 0;
            const auto end = argText.data() + argText.size();
            const auto [last, error] = std::from_chars(argText.data(), end, value);
            if (argText.empty() || error != std::errc() || last != end || value < argMin || value > argMax) {
                return std::nullopt;
            }
            return value;
        }

        // True when argValue is allowed for argKey (server-api.md, "Overrides").
        bool validValue(const std::string& argKey, const std::string& argValue) {
            if (argKey == NpcOverrides::KEY_MUTE || argKey == NpcOverrides::KEY_BUSY) {
                return argValue == "true";
            }
            if (argKey == NpcOverrides::KEY_LISTEN_DISTANCE) {
                return wholeNumber(argValue, NpcOverrides::MIN_LISTEN_DISTANCE, NpcOverrides::MAX_LISTEN_DISTANCE).has_value();
            }
            if (argKey == NpcOverrides::KEY_COMMENT_COOLDOWN) {
                return wholeNumber(argValue, 0, NpcOverrides::MAX_COMMENT_COOLDOWN_SECONDS).has_value();
            }
            return false;
        }

        const char* sourceName(NpcOverrides::Source argSource) {
            return argSource == NpcOverrides::Source::Papyrus ? "papyrus" : "server";
        }
    }

    NpcOverrides& NpcOverrides::get() {
        static NpcOverrides instance;
        return instance;
    }

    bool NpcOverrides::begin(std::uint32_t argActorId, const std::string& argKey, const std::string& argValue, const std::string& argScopeId,
        Source argSource) {
        // Everything is checked before anything changes. The scope rule is the server's, so every report is accepted.
        static const std::regex SCOPE_ID(R"(^[A-Za-z0-9_.:-]{1,64}$)");
        const auto refuse = [&](const char* argReason) {
            spdlog::warn("npc_override_refused source={} actor={:08X} key={} scope_id={} reason={}", sourceName(argSource), argActorId,
                argKey.substr(0, 32), argScopeId.substr(0, MAX_SCOPE_ID_BYTES), argReason);
            return false;
        };
        if (argActorId == 0) {
            return refuse("actor");
        }
        if (!std::regex_match(argScopeId, SCOPE_ID) || (argSource == Source::Papyrus &&
            (argScopeId.starts_with(MOUTH_SCOPE_PREFIX) || argScopeId.starts_with(LOCK_SCOPE_PREFIX)))) {
            return refuse("scope_id");
        }
        if (!validValue(argKey, argValue)) {
            return refuse("value");
        }
        const auto epoch = LoadEpoch::ready();
        if (!LoadEpoch::isReady(epoch)) {
            return refuse("load_not_ready");
        }
        {
            std::lock_guard lock(mutex);
            pruneStale();
            const auto same = std::find_if(entries.begin(), entries.end(), [&](const Entry& argEntry) {
                return argEntry.actorId == argActorId && argEntry.key == argKey && argEntry.scopeId == argScopeId;
            });
            if (same == entries.end() && entries.size() >= MAX_OVERRIDES) {
                return refuse("full");
            }
            Entry entry{argActorId, argKey, argValue, argScopeId, epoch, nextOrder++};
            if (same != entries.end()) {
                *same = std::move(entry);
            } else {
                entries.push_back(std::move(entry));
            }
        }
        spdlog::info("npc_override_begun source={} actor={:08X} key={} value={} scope_id={}", sourceName(argSource), argActorId, argKey, argValue,
            argScopeId);
        if (argSource == Source::Papyrus) {
            reportBegin(argActorId, argScopeId, argKey, argValue);
        }
        return true;
    }

    bool NpcOverrides::end(const std::string& argScopeId, Source argSource) {
        std::size_t ended = 0;
        {
            std::lock_guard lock(mutex);
            pruneStale();
            ended = std::erase_if(entries, [&argScopeId](const Entry& argEntry) { return argEntry.scopeId == argScopeId; });
        }
        if (ended == 0) {
            return false;
        }
        spdlog::info("npc_override_ended scope_id={} source={} overrides={}", argScopeId, sourceName(argSource), ended);
        if (argSource == Source::Papyrus) {
            report({{"op", "end"}, {"scope_id", argScopeId}});
        }
        return true;
    }

    bool NpcOverrides::isMuted(std::uint32_t argActorId) {
        if (ActorLocks::isLocked(ActorLocks::Kind::Speech, argActorId)) {
            return true;
        }
        std::lock_guard lock(mutex);
        pruneStale();
        return valueOf(argActorId, KEY_MUTE).has_value();
    }

    bool NpcOverrides::isBusy(std::uint32_t argActorId) {
        std::lock_guard lock(mutex);
        pruneStale();
        return valueOf(argActorId, KEY_BUSY).has_value();
    }

    float NpcOverrides::listenDistance(std::uint32_t argActorId, float argDefault) {
        // The value was checked when it began, so it parses.
        std::lock_guard lock(mutex);
        pruneStale();
        const auto value = valueOf(argActorId, KEY_LISTEN_DISTANCE);
        const auto parsed = value ? wholeNumber(*value, MIN_LISTEN_DISTANCE, MAX_LISTEN_DISTANCE) : std::nullopt;
        return parsed ? static_cast<float>(*parsed) : argDefault;
    }

    void NpcOverrides::onLoadReady() {
        // The server keeps overrides per load session already; the clear makes the new session start empty too.
        lastPlace = playerPlace();
        report({{"op", "clear"}});
    }

    void NpcOverrides::onPlayerCellChanged() {
        // Walking between exterior cells of one worldspace keeps the place, so only a new place ends the scenes.
        const auto place = playerPlace();
        if (place == 0 || place == lastPlace) {
            return;
        }
        const auto previous = std::exchange(lastPlace, place);
        if (previous == 0) {
            return;
        }
        std::size_t ended = 0;
        {
            std::lock_guard lock(mutex);
            ended = entries.size();
            entries.clear();
        }
        spdlog::info("npc_override_cleared reason=cell_change overrides={}", ended);
        report({{"op", "clear"}});
        // The clear also ended the busy-mouth scopes on the server; a mark that is still set is reported again.
        for (const auto actorId : MouthBusy::marked()) {
            reportMouth(actorId, true);
        }
        for (const auto actorId : ActorLocks::speechLocked()) {
            reportLock(actorId, true);
        }
    }

    void NpcOverrides::reportLock(std::uint32_t argActorId, bool argLocked) {
        if (argActorId == 0) {
            return;
        }
        const auto scopeId = LOCK_SCOPE_PREFIX + ReferenceResolver::toRid(argActorId);
        if (argLocked) {
            reportBegin(argActorId, scopeId, KEY_MUTE, "true");
        } else {
            report({{"op", "end"}, {"scope_id", scopeId}});
        }
    }

    void NpcOverrides::reportMouth(std::uint32_t argActorId, bool argBusy) {
        if (argActorId == 0) {
            return;
        }
        const auto scopeId = MOUTH_SCOPE_PREFIX + ReferenceResolver::toRid(argActorId);
        if (argBusy) {
            reportBegin(argActorId, scopeId, KEY_BUSY, "true");
        } else {
            report({{"op", "end"}, {"scope_id", scopeId}});
        }
    }

    void NpcOverrides::report(nlohmann::json argBody) {
        const auto epoch = LoadEpoch::ready();
        const auto session = LoadEpoch::sessionOf(epoch);
        if (!session) {
            return;
        }
        argBody["playthrough_id"] = session->playthroughId;
        argBody["session_id"] = session->sessionId;
        const auto op = argBody.value("op", std::string());
        const bool queued = ApiClient::get().post(REPORT_PATH, std::move(argBody), [op](const ApiResponse& argResponse) {
            if (!argResponse.withdrawn && argResponse.status != 200) {
                spdlog::warn("npc_override_report_failed op={} status={} error={}", op, argResponse.status, argResponse.error);
            }
        }, epoch);
        if (!queued) {
            spdlog::warn("npc_override_report_not_queued op={}", op);
        }
    }

    void NpcOverrides::reportBegin(std::uint32_t argActorId, const std::string& argScopeId, const std::string& argKey, const std::string& argValue) {
        // The server keeps overrides by character; an NPC it has not registered cannot be picked by it anyway.
        const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(argActorId));
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0) {
            spdlog::info("npc_override_report_skipped actor={:08X} scope_id={} reason=no_character", argActorId, argScopeId);
            return;
        }
        report({{"op", "begin"}, {"scope_id", argScopeId}, {"character_id", agent->characterId}, {"key", argKey}, {"value", argValue}});
    }

    void NpcOverrides::pruneStale() {
        std::erase_if(entries, [](const Entry& argEntry) { return !LoadEpoch::isReady(argEntry.epoch); });
    }

    std::optional<std::string> NpcOverrides::valueOf(std::uint32_t argActorId, const char* argKey) const {
        // Linear: at most MAX_OVERRIDES entries.
        const Entry* newest = nullptr;
        for (const auto& entry : entries) {
            if (entry.actorId == argActorId && entry.key == argKey && (!newest || entry.order > newest->order)) {
                newest = &entry;
            }
        }
        return newest ? std::optional(newest->value) : std::nullopt;
    }

    std::uint32_t NpcOverrides::playerPlace() {
        // The same rule as a Rechat exchange's place (DialogueResults): the interior cell, else the worldspace.
        auto*       player = RE::PlayerCharacter::GetSingleton();
        const auto* cell = player ? player->GetParentCell() : nullptr;
        if (!cell) {
            return 0;
        }
        const auto* world = cell->IsInteriorCell() ? nullptr : player->GetWorldspace();
        return world ? world->GetFormID() : cell->GetFormID();
    }
}
