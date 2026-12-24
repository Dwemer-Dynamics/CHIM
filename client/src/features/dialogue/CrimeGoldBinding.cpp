// Shared guard-jurisdiction capture for crime-gold actions. GuardBounty decides whether the listener
// is a guard and whether the total is known. This file does not write crime gold.

#include "features/dialogue/CrimeGoldBinding.h"

#include "core/AgentRegistry.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GuardBounty.h"

namespace chim {
    std::string CrimeGoldBinding::text(const nlohmann::json& argObject, const char* argKey) {
        // A missing value and a non-string are both empty, so a caller cannot treat either as a name.
        if (!argObject.is_object()) {
            return {};
        }
        const auto found = argObject.find(argKey);
        return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
    }

    std::optional<std::int64_t> CrimeGoldBinding::integer(const nlohmann::json& argObject, const char* argKey) {
        // JSON true and a decimal such as 1.0 are not integers on this boundary.
        if (!argObject.is_object()) {
            return std::nullopt;
        }
        const auto found = argObject.find(argKey);
        if (found == argObject.end() || !found->is_number_integer()) {
            return std::nullopt;
        }
        return found->get<std::int64_t>();
    }

    bool CrimeGoldBinding::samePlugin(std::string_view argLeft, std::string_view argRight) {
        // Plugin file names differ only by case on Windows. Any other difference is a different file.
        if (argLeft.size() != argRight.size() || argLeft.empty() || argLeft.size() > 255) {
            return false;
        }
        for (std::size_t index = 0; index < argLeft.size(); ++index) {
            const auto left = static_cast<unsigned char>(argLeft[index]);
            const auto right = static_cast<unsigned char>(argRight[index]);
            const auto lowerLeft = left >= 'A' && left <= 'Z' ? static_cast<unsigned char>(left - 'A' + 'a') : left;
            const auto lowerRight = right >= 'A' && right <= 'Z' ? static_cast<unsigned char>(right - 'A' + 'a') : right;
            if (lowerLeft != lowerRight) {
                return false;
            }
        }
        return true;
    }

    std::optional<std::int64_t> CrimeGoldBinding::managedCharacter(const RE::Actor& argActor, const LoadSession& argSession,
        std::uint32_t argHandle) {
        // The offer is only for the agent this load is already managing, at the handle it captured.
        const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(argActor.GetFormID()));
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0 || agent->sessionId != argSession.sessionId ||
            (agent->actorHandle != 0 && agent->actorHandle != argHandle)) {
            return std::nullopt;
        }
        return agent->characterId;
    }

    std::optional<CapturedJurisdiction> CrimeGoldBinding::capture(RE::Actor& argActor, const LoadSession& argSession,
        const std::string& argChainId, std::uint64_t argConnection, RE::FormID argFactionId, const std::string& argFactionPlugin,
        std::int32_t argTotal, std::uint32_t argPlayerHandle) {
        // The caller chooses whether zero is eligible. A negative total is never a known bounty.
        if (argChainId.empty() || argConnection == 0 || argFactionId == 0 || argFactionPlugin.empty() || argFactionPlugin.size() > 255 ||
            argTotal < 0 || argPlayerHandle == 0 || !ActorCondition::onMainThread() || !LoadEpoch::matches(argSession)) {
            return std::nullopt;
        }
        const auto reading = GuardBounty::read(&argActor, argActor.GetFormID());
        auto* player = RE::PlayerCharacter::GetSingleton();
        const auto handle = argActor.GetHandle().native_handle();
        if (!reading || reading->factionId != argFactionId || !reading->total || *reading->total != argTotal || !player ||
            player->GetFormID() != 0x14 || player->GetHandle().native_handle() != argPlayerHandle || handle == 0 ||
            !samePlugin(ReferenceResolver::owningPlugin(argFactionId), argFactionPlugin)) {
            return std::nullopt;
        }
        const auto characterId = managedCharacter(argActor, argSession, handle);
        if (!characterId) {
            return std::nullopt;
        }
        CapturedJurisdiction captured;
        captured.ownerRid = ReferenceResolver::toRid(argActor.GetFormID());
        captured.actorId = argActor.GetFormID();
        captured.nativeHandle = handle;
        captured.characterId = *characterId;
        captured.playerFormId = player->GetFormID();
        captured.playerHandle = argPlayerHandle;
        captured.factionId = argFactionId;
        captured.factionPlugin = argFactionPlugin;
        captured.total = argTotal;
        return captured;
    }
}
