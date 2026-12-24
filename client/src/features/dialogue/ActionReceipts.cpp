// Action receipts. See ActionReceipts.h and docs/design/dialogue-actions.md.

#include "features/dialogue/ActionReceipts.h"
#include "skyrim/GameTask.h"

#include "core/Log.h"
#include "net/ApiClient.h"

#include <atomic>
#include <functional>
#include <memory>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        // True when every character of argText is in the small set used for ids and action names.
        bool plainText(std::string_view argText, std::size_t argMax) {
            if (argText.empty() || argText.size() > argMax) {
                return false;
            }
            for (const unsigned char character : argText) {
                const bool allowed = (character >= 'a' && character <= 'z') || (character >= 'A' && character <= 'Z') ||
                    (character >= '0' && character <= '9') || character == '_' || character == '-';
                if (!allowed) {
                    return false;
                }
            }
            return true;
        }

        // The wire word for the terminal outcome a feature observed or could not confirm.
        const char* outcomeName(ActionReceipts::Outcome argOutcome) {
            switch (argOutcome) {
                case ActionReceipts::Outcome::APPLIED:
                    return "applied";
                case ActionReceipts::Outcome::REFUSED:
                    return "refused";
                case ActionReceipts::Outcome::CANCELLED:
                    return "cancelled";
                case ActionReceipts::Outcome::EXPIRED:
                    return "expired";
                case ActionReceipts::Outcome::FAILED:
                    return "failed";
                case ActionReceipts::Outcome::UNKNOWN:
                    return "unknown";
            }
            return nullptr;
        }

        // A reason code this plugin produces, or nullptr when argReason is not one of them.
        const char* allowedReason(const char* argReason) {
            if (!argReason || argReason[0] == '\0') {
                return nullptr;
            }
            static constexpr const char* REASONS[] = {
                "actors_unavailable",
                "no_matching_offer",
                "binding_mismatch",
                "sit_unsupported",
                "stale",
                "cleanup_pending",
                "actor_unavailable",
                "actor_not_eligible",
                "no_free_order_slot",
                "in_other_order_slot",
                "no_order",
                "already_following",
                "already_sitting",
                "seated",
                "not_seated",
                "asleep",
                "already_asleep",
                "sleep_unsupported",
                "receipt_required",
                "bed_search_incomplete",
                "no_bed",
                "new_line",
                "player_cancel",
                "push_to_talk",
                "player_reset",
                "replaced",
                "cancelled",
                "lifetime",
                "transition_timeout",
                "transition_ended",
                "helper_unavailable",
                "idle_missing",
                "idles_dispatched",
                "out_of_reach",
                "interrupted",
                "apply_failed",
                "recruit_failed",
                "release_refused",
                "not_observed",
                "not_game_thread",
                "scan_unavailable",
                "observation_captured",
                "unspoken",
                "superseded",
                "order_bound",
                "released",
                "own_follower_package",
                "recruit_follower",
                "weapon_sheathed",
                "menu_opened",
                "throttled",
                "pending",
                "menu_busy",
                "menu_not_observed",
                "arrived",
                "movement_held",
                "gear_equipped",
                "gear_removed",
                "item_consumed",
                "poison_item",
                "item_not_consumable",
                "stale_item",
                "engine_refused",
                "ambiguous_stack",
                "item_absent",
                "item_unequippable",
                "quest_item",
                "item_unverified",
                "already_equipped",
                "not_equipped",
                "bounty_cleared",
                "bounty_added",
                "bounty_paid",
                "jailed",
                "resisted",
                "jail_queued",
                "dismissed",
                "bounty_overflow",
                "actor_lost",
                "unobservable",
                "gold_transferred",
                "item_transferred",
                "task_confirmed",
                "permission",
                "scene_described",
                "plugin_succeeded",
                "plugin_failed",
                "plugin_skipped",
                "plugin_unknown",
                "handler_timeout",
                "handler_unavailable",
                "registration_changed",
                "busy",
                "spell_cast",
                "cast_witnessed",
                "effect_witnessed",
                "dispatch_confirmed",
                "dispatch_not_run",
                "unknown_spell",
                "target_unreachable",
                "wrong_delivery",
                "combat",
                "bleedout",
                // Reasons the plugin already reports (Give Gold timeout, load, order queue, Follow Actor).
                "expired",
                "load",
                "order_pending",
                "follow_actor_unsupported",
                "target_unavailable",
                "self_target",
                // Vampire feed (VampireFeed).
                "fed",
                // Attack, brawl and surrender (CombatActions).
                "combat_started",
                "brawl_started",
                "surrendered",
                "player_declined",
                "already_in_combat",
                "not_in_combat",
                "confirmation_unavailable",
                // Cheat Mode console command (confirm first) and the inspect target checks.
                "command_run",
                "command_refused",
                "confirm_unavailable",
                // Typed narrator actions (NarratorActions).
                "item_spawned",
                "gold_given",
                "teleported",
                "form_invalid",
                "count_invalid",
                "amount_invalid",
                "marker_unavailable",
                "marker_undiscovered",
                "reply_cancelled",
                // set_pace (FollowPace). move_to reuses the come-closer reasons plus target_unavailable.
                "pace_set",
                "no_follow_order",
                "unchanged",
                "records_missing",
                // pick_up_item (PickUpItem) success.
                "item_picked_up",
                // go_through (GoThrough).
                "went_through",
                "entrance_unavailable",
                "no_free_slot",
                // take_held_item (TakeHeldItem): the VR hand never let go.
                "still_held",
                // end_conversation (EndConversation): ended, and whether a scene, combat or quest package kept the AI.
                "conversation_ended",
                "ended_scene",
                "ended_combat",
                "ended_quest_package",
            };
            for (const char* allowed : REASONS) {
                if (std::string_view(argReason) == allowed) {
                    return allowed;
                }
            }
            return nullptr;
        }

        // The integer at argObject[argKey], or nothing when it is missing or not a JSON integer.
        std::optional<std::int64_t> integer(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return std::nullopt;
            }
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_number_integer()) {
                return std::nullopt;
            }
            return found->get<std::int64_t>();
        }

        // The string at argObject[argKey], or empty when it is missing or not a string.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // Only concrete game failures have player-facing text. Cancellations and stale offers stay silent.
        const char* failureNotice(std::string_view argReason) {
            if (argReason == "no_bed") {
                return "CHIM: No available bed nearby.";
            }
            if (argReason == "target_unreachable" || argReason == "out_of_reach") {
                return "CHIM: The target is out of reach.";
            }
            if (argReason == "target_unavailable") {
                return "CHIM: The target is unavailable.";
            }
            if (argReason == "ambiguous_stack") {
                return "CHIM: More than one item matches.";
            }
            if (argReason == "item_absent") {
                return "CHIM: The item is missing.";
            }
            if (argReason == "item_unequippable") {
                return "CHIM: That item cannot be equipped.";
            }
            if (argReason == "quest_item") {
                return "CHIM: That item is needed for a quest.";
            }
            if (argReason == "apply_failed" || argReason == "engine_refused") {
                return "CHIM: The game could not perform that action.";
            }
            return nullptr;
        }

        // True only for a recorded receipt whose follow_up is the JSON integer 1. A bool, a string or
        // any other integer is not this option, and a body without the field is not either.
        bool recordedFollowUp(const nlohmann::json& argBody) {
            if (!argBody.is_object()) {
                return false;
            }
            const auto status = argBody.find("status");
            const auto flag = integer(argBody, "follow_up");
            return status != argBody.end() && status->is_string() && status->get<std::string>() == "recorded" && flag && *flag == 1;
        }
    }

    ActionReceipts& ActionReceipts::get() {
        static ActionReceipts instance;
        return instance;
    }

    bool ActionReceipts::requested(const nlohmann::json& argPayload) {
        // Boolean true, a string, or any integer other than 1 is not this option.
        const auto flag = integer(argPayload, "action_receipt");
        return flag && *flag == 1;
    }

    std::optional<ActionReceipt> ActionReceipts::prepare(std::int64_t argMessageId, const nlohmann::json& argPayload, const LoadSession& argSession) {
        // The message has to name the same session that fetched it, and every id the body requires.
        if (!requested(argPayload) || argMessageId <= 0 || !LoadEpoch::matches(argSession)) {
            return std::nullopt;
        }
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto origin = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto action = text(result, "action");
        // A narrator action has no NPC: it names the player as owner and no character, and its report sends character_id null.
        const bool narrator = text(result, "kind") == NARRATOR_KIND;
        const bool character = narrator ? !result.contains("character_id") && owner == PLAYER_RID : characterId && *characterId > 0;
        const bool usable = text(argPayload, "session_id") == argSession.sessionId && plainText(origin, 64) && plainText(chainId, 64) &&
            plainText(argSession.sessionId, 64) && plainText(argSession.playthroughId, 64) && plainText(owner, 16) && character &&
            plainText(action, 64);
        if (!usable) {
            spdlog::info("action_receipt_dropped message_id={} reason=incomplete", argMessageId);
            return std::nullopt;
        }
        return ActionReceipt{argMessageId, origin, chainId, argSession, owner, narrator ? 0 : *characterId, action, get().dropGeneration.load(),
            text(result, "kind") == "npc_action" && integer(argPayload, "direct_action_feedback") == 1};
    }

    void ActionReceipts::invalidate() {
        // Only grows, so a report copied earlier can never match again.
        dropGeneration.fetch_add(1);
    }

    bool ActionReceipts::current(const ActionReceipt& argReceipt) const {
        // The report's own generation, not a later load.
        return argReceipt.dropGeneration == dropGeneration.load();
    }

    void ActionReceipts::discard(const ActionReceipt& argReceipt) {
        // Local only. The server is left to settle the message on its own.
        spdlog::info("action_receipt_dropped message_id={} request_id={} chain_id={} session_id={} reason=load_or_disconnect", argReceipt.messageId,
            Log::shown(argReceipt.originRequestId), Log::shown(argReceipt.chainId), Log::shown(argReceipt.session.sessionId));
    }

    void ActionReceipts::report(const ActionReceipt& argReceipt, Outcome argOutcome, const char* argReason,
        std::function<void()> argOnRecorded, const nlohmann::json& argFields) {
        // A load or disconnect that already won, or a session that is no longer being played, never posts.
        if (argReceipt.dropGeneration != dropGeneration.load() || !LoadEpoch::matches(argReceipt.session)) {
            discard(argReceipt);
            return;
        }
        const char* outcome = outcomeName(argOutcome);
        if (!outcome) {
            return;
        }
        const char* reason = allowedReason(argReason);
        if (argReason && argReason[0] != '\0' && !reason) {
            spdlog::warn("action_receipt_reason_omitted message_id={} request_id={} chain_id={} session_id={}", argReceipt.messageId,
                Log::shown(argReceipt.originRequestId), Log::shown(argReceipt.chainId), Log::shown(argReceipt.session.sessionId));
        }
        if (argReceipt.directReply && reason && (argOutcome == Outcome::FAILED || argOutcome == Outcome::REFUSED)) {
            const auto* notice = failureNotice(reason);
            if (const auto* tasks = SKSE::GetTaskInterface(); notice && tasks) {
                GameTask::add(tasks, [receipt = argReceipt, notice]() {
                    if (ActionReceipts::get().current(receipt) && LoadEpoch::matches(receipt.session)) {
                        RE::SendHUDMessage::ShowHUDMessage(notice, nullptr, false);
                    }
                });
            }
        }
        nlohmann::json body = {{"action_message_id", argReceipt.messageId}, {"origin_request_id", argReceipt.originRequestId},
            {"chain_id", argReceipt.chainId}, {"session_id", argReceipt.session.sessionId},
            {"playthrough_id", argReceipt.session.playthroughId}, {"owner_rid", argReceipt.ownerRid},
            {"character_id", argReceipt.characterId > 0 ? nlohmann::json(argReceipt.characterId) : nlohmann::json(nullptr)},
            {"action", argReceipt.action}, {"outcome", outcome}};
        if (reason) {
            body["reason"] = reason;
        }
        // A known-spell receipt repeats the published selection. Other actions pass an empty object.
        if (argFields.is_object()) {
            for (const char* key : {"anchor_kind", "spell_rid", "target_kind", "target_rid"}) {
                const auto found = argFields.find(key);
                if (found != argFields.end() && found->is_string()) {
                    body[key] = found->get_ref<const std::string&>();
                }
            }
        }
        const auto generation = argReceipt.dropGeneration;
        const auto session = argReceipt.session;
        const auto messageId = argReceipt.messageId;
        const auto requestId = Log::shown(argReceipt.originRequestId);
        const auto chainId = Log::shown(argReceipt.chainId);
        const auto sessionId = Log::shown(argReceipt.session.sessionId);
        auto onRecorded = std::make_shared<std::function<void()>>(std::move(argOnRecorded));
        auto followUpArmed = std::make_shared<std::atomic<bool>>(false);
        // Queued once. canSend runs on the API worker just before the body is written, so a load or
        // disconnect that landed after this call still withdraws it. A failure is not posted again.
        const bool queued = ApiClient::get().post(
            PATH, std::move(body),
            [messageId, requestId, chainId, sessionId, generation, session, onRecorded, followUpArmed](const ApiResponse& argResponse) {
                if (argResponse.withdrawn) {
                    spdlog::info("action_receipt_dropped message_id={} request_id={} chain_id={} session_id={} reason=withdrawn", messageId, requestId,
                        chainId, sessionId);
                    return;
                }
                if (argResponse.status < 200 || argResponse.status >= 300) {
                    spdlog::warn("action_receipt_not_accepted message_id={} request_id={} chain_id={} session_id={} status={} {}", messageId, requestId,
                        chainId, sessionId, argResponse.status, Log::answer(argResponse.body));
                    return;
                }
                spdlog::info("action_receipt_answered message_id={} request_id={} chain_id={} session_id={} status={}", messageId, requestId, chainId,
                    sessionId, argResponse.status);
                // The body is optional. Only a recorded answer with integer follow_up 1 continues, and only once.
                if (!onRecorded || !*onRecorded || !recordedFollowUp(argResponse.body)) {
                    return;
                }
                if (followUpArmed->exchange(true)) {
                    spdlog::info("bounty_follow_up_dropped message_id={} reason=duplicate", messageId);
                    return;
                }
                const auto* tasks = SKSE::GetTaskInterface();
                if (!tasks) {
                    spdlog::info("bounty_follow_up_dropped message_id={} reason=helper_unavailable", messageId);
                    return;
                }
                GameTask::add(tasks, [messageId, generation, session, onRecorded]() {
                    ActionReceipt recorded;
                    recorded.dropGeneration = generation;
                    recorded.session = session;
                    if (!ActionReceipts::get().current(recorded) || !LoadEpoch::matches(session)) {
                        spdlog::info("bounty_follow_up_dropped message_id={} reason=load_or_disconnect", messageId);
                        return;
                    }
                    (*onRecorded)();
                });
            },
            session.localEpoch,
            [generation, session]() { return ActionReceipts::get().dropGeneration.load() == generation && LoadEpoch::matches(session); });
        // Optional speech never controls whether the outcome is posted.
        if (queued && argOutcome == Outcome::APPLIED && argReceipt.onGroupApplied) {
            argReceipt.onGroupApplied();
        }
        if (!queued) {
            spdlog::warn("action_receipt_dropped message_id={} request_id={} chain_id={} session_id={} reason=not_queued", messageId, requestId, chainId,
                sessionId);
            return;
        }
        spdlog::info("action_receipt_sent message_id={} request_id={} chain_id={} session_id={} action={} outcome={} reason={}", messageId, requestId,
            chainId, sessionId, argReceipt.action, outcome, reason ? reason : "");
    }
}
