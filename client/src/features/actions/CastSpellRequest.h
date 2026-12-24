// Request fields for one known-spell offer. No game objects are read here.
// listener_spells stays a separate prompt list. This class does not choose a spell or cast one.
// A Rechat line and a Director scene roster are outside this capture. They stay on their own paths.

#pragma once

#include <nlohmann/json.hpp>

#include <cstdint>
#include <string_view>

namespace chim {
    // The capability flag and the cast_spell_offer object on a dialogue request.
    class CastSpellRequest {
    public:
        // server.capabilities.cast_spell. Only the JSON boolean true turns capture on.
        static constexpr auto CAPABILITY = "cast_spell";
        // Integer 1 on the same direct line as the offer and action receipts. The server lists the
        // cast only when this integer is present. Offer capture does not send it by itself.
        static constexpr auto EXECUTOR = "cast_spell_executor";
        // The bounded offer object. It is not the prompt list and not a chosen spell.
        static constexpr auto OFFER = "cast_spell_offer";

        // True only when argCapabilities.cast_spell is the JSON boolean true.
        static bool capabilityOn(const nlohmann::json& argCapabilities);

        // A direct typed or spoken line can carry the offer. Rechat and a Director scene cannot.
        // Those two paths are a later slice. An older server never reaches this capture.
        static bool allowsCapture(bool argDirectPlayerLine, bool argRechat, bool argDirectorScene);

        // True when the offer already names this actor, playthrough, session, chain and both clocks.
        // A display name is not compared. A missing or mistyped clock does not match.
        static bool matchesLine(const nlohmann::json& argOffer, std::string_view argOwnerRid, std::string_view argPlaythroughId,
            std::string_view argSessionId, std::string_view argChainId, std::int64_t argGamets, std::int64_t argGametm);

        // Copies that offer onto the request and sets the integer flag. Nothing is written when the
        // line does not match. listener_spells is left as it is. No spell is selected.
        static bool attach(nlohmann::json& argBody, const nlohmann::json& argOffer, std::string_view argOwnerRid,
            std::string_view argPlaythroughId, std::string_view argSessionId, std::string_view argChainId, std::int64_t argGamets,
            std::int64_t argGametm);

        // Removes the integer flag and the offer together. True when either field was present.
        // cast_spell_executor leaves with them. A line that keeps the offer but loses receipts
        // removes only the executor, through clearExecutor.
        static bool drop(nlohmann::json& argBody);

        // Integer 1 when this body already has the offer and action receipts, and is not Rechat.
        // A Director scene does not use this request. False leaves the body unchanged.
        static bool markExecutor(nlohmann::json& argBody);

        // Removes cast_spell_executor only. The offer and action receipts stay.
        static bool clearExecutor(nlohmann::json& argBody);
    };
}
