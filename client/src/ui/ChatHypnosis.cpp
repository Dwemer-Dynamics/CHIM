// The chat window's Hypnosis mode. See ChatHypnosis.h. The request goes outside the ordered API queue
// (ApiClient::postHypnosis) because the server waits for a model; its answer comes back to the game thread.

#include "ui/ChatHypnosis.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "features/connection/ServerHandshake.h"
#include "features/references/ReferenceResolver.h"
#include "net/ApiClient.h"
#include "ui/ViewSupport.h"

#include <thread>
#include <utility>

namespace chim {
    namespace {
        using Json = nlohmann::json;

        constexpr std::int64_t MAX_RECORD_ID = 2147483647;

        // The text of a member; empty when it is missing or not text.
        std::string textOf(const Json& argObject, const char* argKey) {
            const auto found = argObject.is_object() ? argObject.find(argKey) : argObject.end();
            return argObject.is_object() && found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // A whole number from 1 to the largest the server's tables hold, else 0.
        std::int64_t recordId(const Json& argObject, const char* argKey) {
            const auto found = argObject.is_object() ? argObject.find(argKey) : argObject.end();
            if (!argObject.is_object() || found == argObject.end() || !found->is_number_integer()) {
                return 0;
            }
            if (found->is_number_unsigned() && found->get<std::uint64_t>() > static_cast<std::uint64_t>(MAX_RECORD_ID)) {
                return 0;
            }
            const auto id = found->get<std::int64_t>();
            return id > 0 && id <= MAX_RECORD_ID ? id : 0;
        }

        // The server ID of an actor, only for a registration this game's session was given; 0 otherwise.
        // The same test the chat's Profile menu uses.
        std::int64_t registeredId(RE::FormID argActor, const LoadSession& argSession) {
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(argActor);
            const auto agent = actor ? AgentRegistry::get().find(ReferenceResolver::toRid(argActor)) : std::nullopt;
            if (!agent || agent->state != Agent::State::MANAGED || !agent->active || agent->sessionId != argSession.sessionId ||
                (ReferenceResolver::isRuntimeForm(argActor) && agent->name != Text::from(actor->GetDisplayFullName()))) {
                return 0;
            }
            return agent->characterId;
        }
    }

    Json ChatHypnosis::open(const PageCall& argCall, const std::string& argPage, std::uint64_t argOpening,
        const std::optional<LoadSession>& argSession, RE::FormID argActor, const std::string& argName, bool argNarrator) {
        call = argCall;
        page = argPage;
        opening = argOpening;
        target.reset();
        reason.clear();
        // A kept Undo of an earlier game is never offered again, and a request of an earlier game is cancelled.
        if (lastUndo && !LoadEpoch::matches(lastUndo->target.session)) {
            lastUndo.reset();
        }
        if (inFlight && !LoadEpoch::matches(inFlightSession)) {
            inFlight->request_stop();
            inFlight.reset();
            busy = false;
        }
        const auto character = argActor && argSession && !argNarrator ? registeredId(argActor, *argSession) : 0;
        if (!ServerHandshake::get().npcHypnosis()) {
            reason = "This server does not offer Hypnosis.";
        } else if (argNarrator) {
            reason = "Hypnosis is for NPCs. Switch back to the NPCs first.";
        } else if (!argActor || !argSession) {
            reason = "Look at an AI-enabled NPC, then open the chat to hypnotise them.";
        } else if (character <= 0) {
            reason = "The server doesn't know this NPC yet. Talk to them once, then try again.";
        } else {
            target = Target{*argSession, ReferenceResolver::toRid(argActor), character, Text::limit(argName, MAX_LABEL_LENGTH)};
        }
        return state();
    }

    void ChatHypnosis::close() {
        // A new opening number is never 0, so no answer updates a closed page.
        opening = 0;
        call = nullptr;
    }

    bool ChatHypnosis::undoFits(const Undo& argUndo) {
        return target && argUndo.target.characterId == target->characterId && argUndo.target.rid == target->rid &&
               argUndo.target.session == target->session && LoadEpoch::matches(argUndo.target.session);
    }

    Json ChatHypnosis::state() {
        const bool canUndo = lastUndo && undoFits(*lastUndo);
        return {{"offered", target.has_value()}, {"reason", reason}, {"listener", target ? target->name : std::string()},
            {"undo", canUndo}, {"busy", busy}};
    }

    void ChatHypnosis::show(const std::string& argMessage) {
        if (!call || opening == 0) {
            return;
        }
        auto data = state();
        data["page"] = page;
        data["opening"] = std::to_string(opening);
        data["message"] = argMessage;
        call(SET_FUNCTION, data.dump());
    }

    bool ChatHypnosis::onCommand(const std::string& argAction, const Json& argCommand, std::uint64_t argToken, std::uint64_t argOriginEpoch) {
        if (argAction != "hypnosis" && argAction != "hypnosisUndo") {
            return false;
        }
        if (!target || argToken != argOriginEpoch || target->session.localEpoch != argOriginEpoch || !LoadEpoch::matches(target->session)) {
            spdlog::info("chat_command_refused action={} reason={}", argAction, target ? "other_game" : "not_offered");
            show(target ? "The game changed. Open the chat again to use Hypnosis." : reason);
            return true;
        }
        if (busy) {
            show("Hypnosis is still waiting for the server.");
            return true;
        }
        const auto origin = *target;
        Json body = {{"playthrough_id", origin.session.playthroughId}, {"session_id", origin.session.sessionId}, {"rid", origin.rid},
            {"character_id", origin.characterId}};
        if (argAction == "hypnosisUndo") {
            if (!lastUndo || !undoFits(*lastUndo)) {
                show("There is no Hypnosis of " + origin.name + " to undo.");
                return true;
            }
            const auto undo = *lastUndo;
            body["type"] = "npc.hypnosis.undo";
            body["revision_id"] = undo.revisionId;
            body["expected_revision"] = undo.expectedRevision;
            body["expected_profile_hash"] = undo.expectedProfileHash;
            busy = true;
            show("Undoing the Hypnosis of " + origin.name + "...");
            send(origin.session, std::move(body), [origin](int argStatus, const Json& argBody) {
                const bool undone = argStatus == 200 && textOf(argBody, "type") == "npc.hypnosis.undone" &&
                                    recordId(argBody, "character_id") == origin.characterId;
                spdlog::info("chat_hypnosis_undo status={} undone={}", argStatus, undone);
                // An Undo is offered once: done, refused or lost, the next one would only be refused.
                if (undone || argStatus == 409 || argStatus == 404) {
                    lastUndo.reset();
                }
                show(undone ? origin.name + "'s profile is back as it was before the Hypnosis."
                            : "Undo failed: " + refusal(argBody, argStatus));
            });
            return true;
        }
        auto text = textOf(argCommand, "text");
        if (text.find_first_not_of(" \t\r\n") == std::string::npos) {
            show("Type the instruction for " + origin.name + " first.");
            return true;
        }
        // The server counts characters (at most MAX_INSTRUCTION_LENGTH); a UTF-8 character is at most 4 bytes.
        if (text.size() > MAX_INSTRUCTION_LENGTH * 4) {
            show("The instruction is too long.");
            return true;
        }
        body["type"] = "npc.hypnosis.apply";
        body["instruction"] = std::move(text);
        busy = true;
        show("Hypnotising " + origin.name + "...");
        send(origin.session, std::move(body), [origin](int argStatus, const Json& argBody) {
            const bool applied = argStatus == 200 && textOf(argBody, "type") == "npc.hypnosis.result" &&
                                 recordId(argBody, "character_id") == origin.characterId;
            spdlog::info("chat_hypnosis_applied status={} applied={}", argStatus, applied);
            if (!applied) {
                show("Hypnosis failed: " + refusal(argBody, argStatus));
                return;
            }
            const auto undo = argBody.find("undo");
            if (argBody.value("changed", false) != true || undo == argBody.end() || !undo->is_object()) {
                show(origin.name + " heard you, but their profile stayed as it was.");
                return;
            }
            const auto hash = textOf(*undo, "expected_profile_hash");
            const auto revision = recordId(*undo, "revision_id");
            const auto expected = recordId(*undo, "expected_revision");
            if (revision != 0 && expected != 0 && hash.size() == 64) {
                lastUndo = Undo{origin, revision, expected, hash};
            }
            std::string message = origin.name + " is hypnotised.";
            const auto shadowed = argBody.find("shadowed");
            if (shadowed != argBody.end() && shadowed->is_array() && !shadowed->empty()) {
                message += " Some fields keep their Dynamic Profile values.";
            }
            show(message);
        });
        return true;
    }

    void ChatHypnosis::send(const LoadSession& argSession, Json argBody, std::function<void(int, const Json&)> argOnAnswer) {
        // Raw UTF-8 keeps the body small; text that is not UTF-8 is replaced rather than refused.
        auto body = argBody.dump(-1, ' ', false, Json::error_handler_t::replace);
        auto stop = std::make_shared<std::stop_source>();
        inFlight = stop;
        inFlightSession = argSession;
        std::thread([body = std::move(body), stop, onAnswer = std::move(argOnAnswer)]() {
            ApiResponse response;
            try {
                response = ApiClient::get().postHypnosis(body, stop->get_token());
            } catch (const std::exception& error) {
                spdlog::warn("chat_hypnosis_failed reason=exception what={}", error.what());
            }
            ViewSupport::onGameThread([response = std::move(response), stop, onAnswer]() {
                // A cancelled request belongs to a game that is gone; open() already freed the state.
                if (stop->stop_requested()) {
                    spdlog::info("chat_hypnosis_dropped reason=other_game");
                    return;
                }
                if (inFlight == stop) {
                    inFlight.reset();
                }
                busy = false;
                onAnswer(response.status, response.body);
            });
        }).detach();
    }

    std::string ChatHypnosis::refusal(const Json& argBody, int argStatus) {
        // The reason is from the server's fixed list; anything else gets a generic line.
        const auto why = textOf(argBody, "reason");
        if (why == "profile_locked") {
            return "this NPC's profile is locked on the NPC page.";
        }
        if (why == "no_connector") {
            return "no usable model is chosen for profile tasks (Generate biography or Characters & World).";
        }
        if (why == "in_progress") {
            return "another Hypnosis of this NPC is still being written.";
        }
        if (why == "changed_meanwhile") {
            return "the profile was changed meanwhile, so nothing was stored.";
        }
        if (why == "nothing_to_undo") {
            return "the profile from before is no longer kept.";
        }
        if (why == "inactive_game") {
            return "the server follows another game. Load the save again and retry.";
        }
        if (why == "not_found") {
            return "the server doesn't know this NPC in the loaded game.";
        }
        if (argStatus == 0) {
            return "the server did not answer in time. Check the NPC page before trying again.";
        }
        return "the server could not change the profile. Nothing was stored.";
    }
}
