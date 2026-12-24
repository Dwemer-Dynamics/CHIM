// PluginTurns implementation. Turns are asked for on the game thread from the player update; the server's answer
// arrives on the API worker and only marks the turn done, due again or waiting for its reply. A turn of another load
// is dropped without a report, as the server's load is gone too. A Director scene has no answer here: once
// DirectorSceneRequest queued it, the scene's own path owns it.

#include "features/plugins/PluginTurns.h"

#include "core/Text.h"
#include "core/Uuid.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/plugins/PluginApi.h"
#include "features/rpc/RpcDispatcher.h"
#include "net/ApiClient.h"
#include "skyrim/GameTask.h"
#include "ui/ChatView.h"

#include "features/references/ReferenceResolver.h"

#include <algorithm>
#include <format>
#include <regex>

namespace chim {
    PluginTurns& PluginTurns::get() {
        static PluginTurns instance;
        return instance;
    }

    RpcOutcome PluginTurns::accept(const nlohmann::json& argParams, const PluginRpc::Push& argPush) {
        // Params besides the shared ones: turn_id (the push's request_id), length "short" or "full", speaker
        // {actor, character_id} or {narrator: true}, as_player (string or null), and for a full NPC turn line (the text to
        // send) and rechat.
        const auto turnId = argParams.value("turn_id", nlohmann::json(argPush.requestId));
        const auto length = argParams.value("length", nlohmann::json());
        const auto speaker = argParams.value("speaker", nlohmann::json());
        const auto asPlayer = argParams.value("as_player", nlohmann::json());
        const auto line = argParams.value("line", nlohmann::json());
        const auto rechat = argParams.value("rechat", nlohmann::json(true));
        const bool full = length == "full";
        // UTF-8 characters: every byte that does not continue a character starts one.
        const auto tooLong = [](const nlohmann::json& argText) {
            const auto& text = argText.get_ref<const std::string&>();
            return std::ranges::count_if(text, [](char argByte) { return (static_cast<unsigned char>(argByte) & 0xC0) != 0x80; }) >
                static_cast<std::ptrdiff_t>(MAX_AS_PLAYER_CHARACTERS);
        };
        if (turnId != argPush.requestId || (length != "short" && !full) || !speaker.is_object() || (!asPlayer.is_null() && !asPlayer.is_string()) ||
            (asPlayer.is_string() && tooLong(asPlayer)) || !rechat.is_boolean()) {
            return RpcOutcome::failure("bad_params", "turn_id, length short or full, speaker and an optional as_player text are required.");
        }
        Turn turn;
        turn.turnId = argPush.requestId;
        turn.pluginId = argPush.pluginId;
        turn.session = argPush.session;
        turn.narrator = speaker.value("narrator", nlohmann::json(false)) == true;
        // The narrator ignores as_player, as the server does.
        turn.asPlayer = asPlayer.is_string() && !turn.narrator ? asPlayer.get<std::string>() : std::string();
        if (!turn.narrator) {
            const auto characterId = speaker.value("character_id", nlohmann::json());
            auto*      actor = PluginRpc::actorOf(speaker.value("actor", nlohmann::json()));
            if (!characterId.is_number_integer() || characterId.get<std::int64_t>() <= 0) {
                return RpcOutcome::failure("bad_params", "speaker needs actor and character_id, or narrator true.");
            }
            if (full && (!line.is_string() || line.get_ref<const std::string&>().empty() || tooLong(line))) {
                return RpcOutcome::failure("bad_params", "A full turn needs its line.");
            }
            if (!actor || actor->IsPlayerRef()) {
                return RpcOutcome::failure("actor_not_found", "speaker.actor must name a loaded NPC.");
            }
            turn.actorId = actor->GetFormID();
            turn.characterId = characterId.get<std::int64_t>();
            // The server's line is the as_player text, or a marker that is never shown when as_player is null.
            turn.full = full;
            turn.line = turn.full ? line.get<std::string>() : std::string();
            turn.rechat = rechat == true;
        }
        const auto log = std::format("plugin_turn_accepted turn_id={} plugin={} speaker={} as_player={} length={}", turn.turnId,
            turn.pluginId, turn.narrator ? std::string("narrator") : std::format("{:08X}", turn.actorId), !turn.asPlayer.empty(),
            turn.full ? "full" : "short");
        if (auto refused = keep(std::move(turn))) {
            return *refused;
        }
        spdlog::info("{}", log);
        return RpcOutcome::success({{"accepted", true}});
    }

    RpcOutcome PluginTurns::acceptDirector(const nlohmann::json& argParams, const PluginRpc::Push& argPush) {
        // Params besides the shared ones: moment_id, roster [{actor, character_id}] in speaking order, expires_in_seconds.
        const auto moment = argParams.value("moment_id", nlohmann::json());
        const auto roster = argParams.value("roster", nlohmann::json());
        const auto expires = argParams.value("expires_in_seconds", nlohmann::json(120));
        if (!moment.is_string() || moment.get_ref<const std::string&>().empty() || moment.get_ref<const std::string&>().size() > 64 ||
            !roster.is_array() || roster.empty() || roster.size() > DirectorSceneRequest::MAX_ACTORS || !expires.is_number_integer() ||
            expires.get<std::int64_t>() < 1) {
            return RpcOutcome::failure("bad_params", "moment_id, a roster of 1-6 actors and expires_in_seconds are required.");
        }
        Turn turn;
        turn.turnId = argPush.requestId;
        turn.pluginId = argPush.pluginId;
        turn.session = argPush.session;
        turn.momentId = moment.get<std::string>();
        for (const auto& member : roster) {
            const auto characterId = member.is_object() ? member.value("character_id", nlohmann::json()) : nlohmann::json();
            auto*      actor = member.is_object() ? PluginRpc::actorOf(member.value("actor", nlohmann::json())) : nullptr;
            if (!characterId.is_number_integer() || characterId.get<std::int64_t>() <= 0) {
                return RpcOutcome::failure("bad_params", "Every roster entry needs actor and character_id.");
            }
            if (!actor || actor->IsPlayerRef() || actor->GetHandle().native_handle() == 0) {
                return RpcOutcome::failure("actor_not_found", "Every roster actor must be a loaded NPC.");
            }
            DirectorSceneRequest::MomentActor cast;
            cast.formId = actor->GetFormID();
            cast.nativeHandle = actor->GetHandle().native_handle();
            cast.rid = ReferenceResolver::toRid(cast.formId);
            cast.characterId = characterId.get<std::int64_t>();
            turn.cast.push_back(std::move(cast));
        }
        // The server keeps the moment for expires_in_seconds; the game stops asking a little earlier.
        const auto now = std::chrono::steady_clock::now();
        const auto lifetime = std::min<std::chrono::seconds>(LIFETIME, std::chrono::seconds(std::max<std::int64_t>(expires.get<std::int64_t>() - 5, 1)));
        turn.nextTry = now;
        turn.deadline = now + lifetime;
        const auto log = std::format("plugin_director_accepted turn_id={} plugin={} moment={} actors={}", turn.turnId, turn.pluginId,
            turn.momentId, turn.cast.size());
        if (auto refused = keep(std::move(turn))) {
            return *refused;
        }
        spdlog::info("{}", log);
        return RpcOutcome::success({{"accepted", true}});
    }

    std::optional<RpcOutcome> PluginTurns::keep(Turn argTurn) {
        // A due time and a deadline the caller did not set start now. A requested turn the owner made full takes its
        // caller from the wait awaitFull() left.
        const auto now = std::chrono::steady_clock::now();
        if (argTurn.deadline == std::chrono::steady_clock::time_point{}) {
            argTurn.nextTry = now;
            argTurn.deadline = now + LIFETIME;
        }
        std::lock_guard lock(mutex);
        if (std::any_of(waiting.begin(), waiting.end(), [&](const Turn& argWaiting) { return argWaiting.turnId == argTurn.turnId; })) {
            return RpcOutcome::failure("duplicate_request", "This turn is already waiting.");
        }
        if (waiting.size() >= MAX_WAITING) {
            return RpcOutcome::failure("busy", "Too many plugin turns are waiting.");
        }
        const auto expected = std::find_if(live.begin(), live.end(), [&](const Live& argLive) {
            return argLive.turnId == argTurn.turnId && argLive.chainId.empty();
        });
        if (expected != live.end()) {
            argTurn.requested = std::move(expected->requested);
            live.erase(expected);
        }
        waiting.push_back(std::move(argTurn));
        return std::nullopt;
    }

    void PluginTurns::awaitFull(const LoadSession& argSession, const std::string& argTurnId, Requested argRequested) {
        // The push may have come first; otherwise the caller waits in live until it does.
        std::optional<Requested> unkept;
        {
            std::lock_guard lock(mutex);
            const auto found = std::find_if(waiting.begin(), waiting.end(), [&](const Turn& argTurn) { return argTurn.turnId == argTurnId; });
            if (found != waiting.end()) {
                found->requested = std::move(argRequested);
            } else if (live.size() < MAX_LIVE) {
                live.push_back({argTurnId, {}, argSession, std::move(argRequested), std::chrono::steady_clock::now() + LIFETIME});
            } else {
                unkept = std::move(argRequested);
            }
        }
        if (unkept) {
            finish(argSession, argTurnId, &*unkept, -1, "busy", Report::SERVER);
            return;
        }
        spdlog::info("plugin_turn_full_awaited turn_id={}", argTurnId);
    }

    void PluginTurns::poll() {
        // Copies the due turns under the lock; the requests themselves and every report are made without it.
        const auto now = std::chrono::steady_clock::now();
        std::vector<Turn> due;
        std::vector<Turn> dropped;
        std::vector<Live> lapsed;
        {
            std::lock_guard lock(mutex);
            if (waiting.empty() && live.empty()) {
                return;
            }
            std::erase_if(waiting, [&](const Turn& argTurn) {
                if (LoadEpoch::matches(argTurn.session) && now < argTurn.deadline) {
                    return false;
                }
                dropped.push_back(argTurn);
                return true;
            });
            std::erase_if(live, [&](const Live& argLive) {
                if (LoadEpoch::matches(argLive.session) && now < argLive.deadline) {
                    return false;
                }
                lapsed.push_back(argLive);
                return true;
            });
            for (auto& turn : waiting) {
                if (!turn.asked && now >= turn.nextTry) {
                    turn.asked = true;
                    due.push_back(turn);
                }
            }
        }
        for (const auto& turn : dropped) {
            // A turn of a load the game left cannot be reported; one that only found no floor in time is skipped now.
            const bool load = !LoadEpoch::matches(turn.session);
            const auto reason = load ? std::string("load") : (turn.waitReason.empty() ? std::string("no_floor") : turn.waitReason);
            spdlog::info("plugin_turn_dropped turn_id={} reason={}", turn.turnId, reason);
            if (turn.momentId.empty()) {
                finish(turn.session, turn.turnId, turn.requested ? &*turn.requested : nullptr, 0, reason, load ? Report::NONE : Report::SERVER);
            }
        }
        for (const auto& wait : lapsed) {
            // The server's own expiry ends a turn whose push or reply never came.
            spdlog::info("plugin_turn_wait_lapsed turn_id={} chain_id={}", wait.turnId, wait.chainId.empty() ? "-" : wait.chainId);
            finish(wait.session, wait.turnId, wait.requested ? &*wait.requested : nullptr, -1, wait.chainId.empty() ? "not_pushed" : "no_reply",
                Report::NONE);
        }
        for (const auto& turn : due) {
            const auto turnId = turn.turnId;
            bool queued = false;
            const char* waitReason = "not_queued";
            if (!turn.momentId.empty()) {
                // The scene's own request path owns it once queued; nothing answers here, so the turn ends.
                const auto* busy = DialogueRequests::unpromptedFloorBusy(turn.session);
                if (!busy && DirectorSceneRequest::sendMoment(turn.momentId, turn.cast, turn.session)) {
                    spdlog::info("plugin_director_requested turn_id={} moment={}", turnId, turn.momentId);
                    std::lock_guard lock(mutex);
                    std::erase_if(waiting, [&turnId](const Turn& argTurn) { return argTurn.turnId == turnId; });
                    continue;
                }
                spdlog::debug("plugin_director_waiting turn_id={} reason={}", turnId, busy ? busy : "not_queued");
            } else if (turn.narrator) {
                queued = NarratorDialogue::requestPluginTurn(turn.session, turnId, [turnId](int argStatus, const std::string& argReason) {
                    get().onAnswer(turnId, argStatus, argReason);
                });
            } else if (auto* actor = RE::TESForm::LookupByID<RE::Actor>(turn.actorId); actor && turn.full) {
                // A full turn: the player's typed line to the speaker, shown only when the plugin gave its words.
                if (const auto* busy = DialogueRequests::unpromptedFloorBusy(turn.session)) {
                    waitReason = busy;
                }
                PluginTurnLine line;
                line.turnId = turnId;
                line.characterId = turn.characterId;
                line.line = turn.line;
                line.showLine = !turn.asPlayer.empty() && !turn.shown;
                line.rechat = turn.rechat;
                line.answer = [turnId](const ApiResponse& argResponse, const std::string& argChainId) {
                    get().onFullAnswer(turnId, argResponse, argChainId);
                };
                queued = DialogueRequests::requestFullPluginTurn(turn.session, actor, std::move(line));
                if (queued && !turn.asPlayer.empty()) {
                    std::lock_guard lock(mutex);
                    for (auto& kept : waiting) {
                        if (kept.turnId == turnId) {
                            kept.shown = true;
                        }
                    }
                }
            } else if (actor) {
                if (const auto* busy = DialogueRequests::unpromptedFloorBusy(turn.session)) {
                    waitReason = busy;
                }
                queued = DialogueRequests::requestShortPluginTurn(turn.session, actor, turn.characterId, turnId, [turnId](const ApiResponse& argResponse) {
                    const bool skip = argResponse.status == 200 && argResponse.body.is_object();
                    get().onAnswer(turnId, argResponse.status, skip ? argResponse.body.value("reason", std::string()) : std::string());
                });
                // The player's line is shown once, when the turn is first really asked for.
                if (queued && !turn.shown && !turn.asPlayer.empty()) {
                    auto* player = RE::PlayerCharacter::GetSingleton();
                    ChatView::addLine(player ? Text::from(player->GetDisplayFullName()) : std::string(), turn.asPlayer, "player");
                    std::lock_guard lock(mutex);
                    for (auto& kept : waiting) {
                        if (kept.turnId == turnId) {
                            kept.shown = true;
                        }
                    }
                }
            } else {
                waitReason = "speaker_not_loaded";
            }
            if (!queued) {
                std::lock_guard lock(mutex);
                for (auto& kept : waiting) {
                    if (kept.turnId == turnId) {
                        kept.asked = false;
                        kept.waitReason = waitReason;
                        kept.nextTry = now + RETRY_DELAY;
                    }
                }
            }
        }
    }

    void PluginTurns::onAnswer(const std::string& argTurnId, int argStatus, const std::string& argReason) {
        // No answer (status 0) is treated like busy: the turn is still the server's until it is handed out.
        std::optional<Turn> ended;
        {
            std::lock_guard lock(mutex);
            const auto found = std::find_if(waiting.begin(), waiting.end(), [&](const Turn& argTurn) { return argTurn.turnId == argTurnId; });
            if (found == waiting.end()) {
                return;
            }
            if (argStatus == 0 || (argStatus == 200 && argReason == "busy")) {
                found->asked = false;
                found->waitReason = "server_busy";
                found->nextTry = std::chrono::steady_clock::now() + RETRY_DELAY;
                spdlog::info("plugin_turn_waiting turn_id={} reason=server_busy status={}", argTurnId, argStatus);
                return;
            }
            ended = std::move(*found);
            waiting.erase(found);
        }
        spdlog::info("plugin_turn_done turn_id={} status={} reason={}", argTurnId, argStatus, argReason.empty() ? "-" : argReason);
        // 202 and a 200 skip are the server's own ending; a refusal is reported failed. A short line's playback reports
        // for itself (DialogueRequests::requestShortPluginTurn).
        if (argStatus != 202 && argStatus != 200) {
            finish(ended->session, argTurnId, nullptr, -1, "refused", Report::SERVER);
        }
    }

    void PluginTurns::onFullAnswer(const std::string& argTurnId, const ApiResponse& argResponse, const std::string& argChainId) {
        // Only 202 "accepted" takes the turn; "ignored" (unknown_turn) left it with the server, which ends it now.
        std::optional<Turn> ended;
        int result = -1;
        std::string reason = "refused";
        bool accepted = false;
        {
            std::lock_guard lock(mutex);
            const auto found = std::find_if(waiting.begin(), waiting.end(), [&](const Turn& argTurn) { return argTurn.turnId == argTurnId; });
            if (found == waiting.end()) {
                return;
            }
            if (!argResponse.withdrawn && argResponse.status == 0) {
                found->asked = false;
                found->waitReason = "no_answer";
                found->nextTry = std::chrono::steady_clock::now() + RETRY_DELAY;
                spdlog::info("plugin_turn_waiting turn_id={} reason=no_answer length=full", argTurnId);
                return;
            }
            const auto status = argResponse.body.is_object() ? argResponse.body.value("status", std::string()) : std::string();
            accepted = argResponse.status == 202 && status != "ignored";
            if (accepted && live.size() < MAX_LIVE) {
                // The reply follows under argChainId; the turn ends when it does, or when the game cancels it first.
                live.push_back({argTurnId, argChainId, found->session, std::move(found->requested), std::chrono::steady_clock::now() + LIFETIME});
                spdlog::info("plugin_turn_done turn_id={} status=202 length=full chain_id={}", argTurnId, argChainId);
                waiting.erase(found);
                return;
            }
            if (accepted) {
                // Too many replies are awaited to follow this one. The server owns the accepted turn; a RequestTurn caller
                // still hears once, below.
                reason = "busy";
            } else if (argResponse.status == 202) {
                result = 0;
                reason = argResponse.body.value("reason", std::string("unknown_turn"));
            } else if (argResponse.withdrawn) {
                reason = "withdrawn";
            }
            ended = std::move(*found);
            waiting.erase(found);
        }
        spdlog::info("plugin_turn_done turn_id={} status={} length=full reason={}", argTurnId, argResponse.status, reason);
        finish(ended->session, argTurnId, ended->requested ? &*ended->requested : nullptr, result, reason,
            argResponse.withdrawn || accepted ? Report::NONE : Report::SERVER);
    }

    void PluginTurns::onReplyEnded(const std::string& argChainId, bool argSpoken) {
        std::optional<Live> ended;
        {
            std::lock_guard lock(mutex);
            if (live.empty() || argChainId.empty()) {
                return;
            }
            const auto found = std::find_if(live.begin(), live.end(), [&](const Live& argLive) { return argLive.chainId == argChainId; });
            if (found == live.end()) {
                return;
            }
            ended = std::move(*found);
            live.erase(found);
        }
        // The server ended the turn as spoken when it wrote the reply; a reply that did not play is still reported.
        finish(ended->session, ended->turnId, ended->requested ? &*ended->requested : nullptr, argSpoken ? 1 : -1, argSpoken ? "" : "not_played",
            argSpoken ? Report::NONE : Report::SERVER);
    }

    void PluginTurns::onRepliesCancelled(const char* argReason) {
        // Only full turns already asked for wait on a reply; a requested turn still waiting for its push is not touched.
        std::vector<Live> ended;
        {
            std::lock_guard lock(mutex);
            std::erase_if(live, [&](const Live& argLive) {
                if (argLive.chainId.empty()) {
                    return false;
                }
                ended.push_back(argLive);
                return true;
            });
        }
        for (const auto& turn : ended) {
            spdlog::info("plugin_turn_cut_off turn_id={} chain_id={} reason={}", turn.turnId, turn.chainId, argReason ? argReason : "-");
            finish(turn.session, turn.turnId, turn.requested ? &*turn.requested : nullptr, -1, "cancelled", Report::SERVER);
        }
    }

    void PluginTurns::finish(const LoadSession& argSession, const std::string& argTurnId, const Requested* argRequested, int argResult,
        std::string argReason, Report argReport) {
        static const std::regex REASON(R"(^[a-z][a-z0-9_]{0,39}$)");
        if (!std::regex_match(argReason, REASON)) {
            argReason.clear();
        }
        const char* status = argResult > 0 ? "spoken" : (argResult == 0 ? "skipped" : "failed");
        // The server decides "spoken" itself; it hears only what the game ended, for a load it still plays.
        if (argReport != Report::NONE && argResult <= 0 && Uuid::isValid(argTurnId) && LoadEpoch::matches(argSession)) {
            nlohmann::json body = {{"playthrough_id", argSession.playthroughId}, {"session_id", argSession.sessionId}, {"turn_id", argTurnId},
                {"status", status}};
            if (!argReason.empty()) {
                body["reason"] = argReason;
            }
            const bool named = argReport == Report::BEFORE_ASKING && argRequested && argRequested->characterId > 0 && argResult == 0;
            if (named) {
                body["event"] = argRequested->event;
                body["speaker_character_id"] = argRequested->characterId;
            }
            if (argReport != Report::BEFORE_ASKING || named) {
                ApiClient::get().post(RESULT_PATH, std::move(body), [argTurnId](const ApiResponse& argResponse) {
                    if (!argResponse.withdrawn && argResponse.status != 200) {
                        spdlog::info("plugin_turn_result_not_recorded turn_id={} status={}", argTurnId, argResponse.status);
                    }
                }, argSession.localEpoch);
            }
        }
        if (argRequested) {
            // plugin.<id>.<name>: the id is the part between the first two dots.
            const auto& event = argRequested->event;
            constexpr std::size_t PREFIX = 7;
            const auto idEnd = event.find('.', PREFIX);
            const auto pluginId = event.size() > PREFIX && idEnd != std::string::npos ? event.substr(PREFIX, idEnd - PREFIX) : std::string();
            const nlohmann::json text = {{"plugin_id", pluginId}, {"event", event}, {"turn_id", argTurnId},
                {"speaker_character_id", argRequested->characterId}, {"status", status}, {"reason", argReason},
                {"in_combat", argRequested->options.inCombat}};
            PluginApi::sendModEvent(PluginApi::TURN_RESULT_EVENT, text.dump(), static_cast<float>(argResult), argRequested->speakerId);
            if (argRequested->options.done) {
                GameTask::add(SKSE::GetTaskInterface(), [done = argRequested->options.done, argResult, argReason]() { done(argResult, argReason); });
            }
        }
        spdlog::info("plugin_turn_result turn_id={} status={} reason={} requested={} report={}", argTurnId, status, argReason.empty() ? "-" : argReason,
            argRequested != nullptr, static_cast<int>(argReport));
    }
}
