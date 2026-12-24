// Request binding for a known-spell offer. See CastSpellRequest.h.

#include "features/actions/CastSpellRequest.h"

namespace chim {
    namespace {
        // The string at argOffer[argKey], when it is exactly argExpected.
        bool sameText(const nlohmann::json& argOffer, const char* argKey, std::string_view argExpected) {
            if (!argOffer.is_object()) {
                return false;
            }
            const auto found = argOffer.find(argKey);
            return found != argOffer.end() && found->is_string() && found->get_ref<const std::string&>() == argExpected;
        }

        // The integer clock at argOffer[argKey], when it is exactly argExpected. A float does not match.
        bool sameClock(const nlohmann::json& argOffer, const char* argKey, std::int64_t argExpected) {
            if (!argOffer.is_object()) {
                return false;
            }
            const auto found = argOffer.find(argKey);
            return found != argOffer.end() && found->is_number_integer() && found->get<std::int64_t>() == argExpected;
        }
    }

    bool CastSpellRequest::capabilityOn(const nlohmann::json& argCapabilities) {
        // A missing field, a number, or a string leaves the offer off. An older server omits the field.
        if (!argCapabilities.is_object()) {
            return false;
        }
        const auto found = argCapabilities.find(CAPABILITY);
        return found != argCapabilities.end() && found->is_boolean() && found->get<bool>();
    }

    bool CastSpellRequest::allowsCapture(bool argDirectPlayerLine, bool argRechat, bool argDirectorScene) {
        // The opening player line of a Rechat exchange is a direct player line and is captured; callers pass argRechat
        // only for a Rechat continuation.
        // DirectorSceneActions::offersFor does not advertise this capability.
        return argDirectPlayerLine && !argRechat && !argDirectorScene;
    }

    bool CastSpellRequest::matchesLine(const nlohmann::json& argOffer, std::string_view argOwnerRid, std::string_view argPlaythroughId,
        std::string_view argSessionId, std::string_view argChainId, std::int64_t argGamets, std::int64_t argGametm) {
        // The six identity fields have to be the line's own values. Another actor or clock is refused whole.
        return sameText(argOffer, "owner_rid", argOwnerRid) && sameText(argOffer, "playthrough_id", argPlaythroughId) &&
            sameText(argOffer, "session_id", argSessionId) && sameText(argOffer, "chain_id", argChainId) &&
            sameClock(argOffer, "gamets", argGamets) && sameClock(argOffer, "gametm", argGametm);
    }

    bool CastSpellRequest::attach(nlohmann::json& argBody, const nlohmann::json& argOffer, std::string_view argOwnerRid,
        std::string_view argPlaythroughId, std::string_view argSessionId, std::string_view argChainId, std::int64_t argGamets,
        std::int64_t argGametm) {
        // The flag is the integer 1 used by the other direct-line capabilities. The object is copied unchanged.
        if (!argBody.is_object() || !matchesLine(argOffer, argOwnerRid, argPlaythroughId, argSessionId, argChainId, argGamets, argGametm)) {
            return false;
        }
        argBody[CAPABILITY] = 1;
        argBody[OFFER] = argOffer;
        return true;
    }

    bool CastSpellRequest::drop(nlohmann::json& argBody) {
        // A generation change removes both fields. The prompt list is a different key and stays.
        if (!argBody.is_object()) {
            return false;
        }
        const bool hadFlag = argBody.erase(CAPABILITY) > 0;
        const bool hadOffer = argBody.erase(OFFER) > 0;
        const bool hadExecutor = argBody.erase(EXECUTOR) > 0;
        return hadFlag || hadOffer || hadExecutor;
    }

    bool CastSpellRequest::markExecutor(nlohmann::json& argBody) {
        // The server reads only the integer 1, on the line that still has both the offer and receipts. The line that
        // opens a Rechat is marked too.
        if (!argBody.is_object() || !argBody.contains(OFFER) || !argBody.contains("action_receipts")) {
            return false;
        }
        argBody[EXECUTOR] = 1;
        return true;
    }

    bool CastSpellRequest::clearExecutor(nlohmann::json& argBody) {
        // Receipts left this line. The offer can stay; the cast must not be listed.
        if (!argBody.is_object()) {
            return false;
        }
        return argBody.erase(EXECUTOR) > 0;
    }
}
