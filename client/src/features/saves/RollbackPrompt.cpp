// Keep/Delete question of an archived save rollback. See RollbackPrompt.h.

#include "features/saves/RollbackPrompt.h"

#include "core/Log.h"
#include "features/dialogue/PushToTalk.h"
#include "features/saves/SaveState.h"
#include "net/ApiClient.h"
#include "ui/ChatView.h"
#include "ui/ViewSupport.h"

#include <cmath>
#include <format>
#include <string_view>

namespace chim {
    namespace {
        // Message box buttons, in the view's order: Later first, so the box's default answers
        // nothing. Any other index answers nothing too.
        constexpr auto BUTTON_LATER = "Decide Later";
        constexpr auto BUTTON_DELETE = "Delete";
        constexpr auto BUTTON_KEEP = "Keep History";
        constexpr std::int32_t INDEX_DELETE = 1;
        constexpr std::int32_t INDEX_KEEP = 2;

        // Longest branch_id taken from the server; a real one is a UUID.
        constexpr std::size_t MAX_BRANCH_ID = 64;

        // A whole count of argKey, or nothing when it is missing or not a non-negative integer.
        std::optional<std::int64_t> countOf(const nlohmann::json& argObject, const char* argKey) {
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_number_integer()) {
                return std::nullopt;
            }
            const auto value = found->get<std::int64_t>();
            return value < 0 ? std::nullopt : std::optional(value);
        }

        // Show the game time rewound, including partial days.
        std::string daysText(double argDays) {
            if (argDays < 0.95) {
                return "less than an in-game day";
            }
            const double rounded = std::round(argDays * 10.0) / 10.0;
            if (rounded == std::floor(rounded)) {
                const auto whole = static_cast<long long>(rounded);
                return whole == 1 ? std::string("1 in-game day") : std::format("{} in-game days", whole);
            }
            return std::format("{:.1f} in-game days", rounded);
        }

        // "1 event", "41 events".
        std::string countText(std::int64_t argCount, const char* argOne, const char* argMany) {
            return std::format("{} {}", argCount, argCount == 1 ? argOne : argMany);
        }

        // Runs Run() of the game's message box on the game thread with the pressed button.
        class RollbackBoxCallback final : public RE::IMessageBoxCallback {
        public:
            RollbackBoxCallback(std::uint64_t argToken, std::uint64_t argEpoch, void (*argOnAnswer)(std::uint64_t, std::uint64_t, std::int32_t)) :
                token(argToken), epoch(argEpoch), onAnswer(argOnAnswer) {
                pad0C = 0;
            }

            // SDK override: argMessage is the index of the pressed button.
            void operator()(std::uint8_t argMessage) override {
                const auto button = static_cast<std::int32_t>(argMessage);
                ViewSupport::onGameThread([token = token, epoch = epoch, onAnswer = onAnswer, button]() { onAnswer(token, epoch, button); });
            }

        private:
            std::uint64_t token;
            std::uint64_t epoch;
            void (*onAnswer)(std::uint64_t, std::uint64_t, std::int32_t);
        };
    }

    std::optional<RollbackPrompt::Offer> RollbackPrompt::parse(const nlohmann::json& argBody, const LoadSession& argSession) {
        // Absent on every ordinary save answer and on servers without timeline branches.
        if (!argBody.is_object()) {
            return std::nullopt;
        }
        const auto found = argBody.find("rollback");
        if (found == argBody.end() || found->is_null()) {
            return std::nullopt;
        }
        const auto& rollback = *found;
        const auto branch = rollback.is_object() ? rollback.find("branch_id") : rollback.end();
        const auto status = rollback.is_object() ? rollback.find("status") : rollback.end();
        const auto days = rollback.is_object() ? rollback.find("days") : rollback.end();
        const auto events = rollback.is_object() ? countOf(rollback, "events") : std::nullopt;
        const auto memories = rollback.is_object() ? countOf(rollback, "memories") : std::nullopt;
        if (!rollback.is_object() || branch == rollback.end() || !branch->is_string() || branch->get_ref<const std::string&>().empty() ||
            branch->get_ref<const std::string&>().size() > MAX_BRANCH_ID || days == rollback.end() || !days->is_number() || !events || !memories) {
            spdlog::warn("rollback_prompt_ignored reason=malformed");
            return std::nullopt;
        }
        // Only a pending branch asks anything; one already answered on the Control Panel does not.
        if (status != rollback.end() && (!status->is_string() || status->get_ref<const std::string&>() != "pending")) {
            spdlog::info("rollback_prompt_ignored reason=not_pending branch_id={}", Log::shown(branch->get<std::string>()));
            return std::nullopt;
        }
        const auto dayCount = days->get<double>();
        if (!std::isfinite(dayCount) || dayCount < 0.0) {
            spdlog::warn("rollback_prompt_ignored reason=bad_days");
            return std::nullopt;
        }
        if (const auto path = rollback.find("decision_path"); path != rollback.end() && (!path->is_string() || *path != DECISION_PATH)) {
            // The plugin always answers its own known path; another one is only noted.
            spdlog::warn("rollback_prompt_path_unexpected path={}", path->is_string() ? path->get<std::string>() : std::string("?"));
        }
        return Offer{argSession, branch->get<std::string>(), dayCount, *events, *memories};
    }

    void RollbackPrompt::offer(Offer argOffer) {
        // Logged here on the API worker; the state itself is only touched on the game thread.
        spdlog::info("rollback_prompt_offered branch_id={} days={} events={} memories={} epoch={}", Log::shown(argOffer.branchId), argOffer.days,
            argOffer.events, argOffer.memories, argOffer.session.localEpoch);
        ViewSupport::onGameThread([offer = std::move(argOffer)]() mutable {
            if (!LoadEpoch::matches(offer.session)) {
                spdlog::info("rollback_prompt_dropped branch_id={} reason=other_game", Log::shown(offer.branchId));
                return;
            }
            if (pending) {
                // A question still on screen is closed without an answer; its branch stays pending.
                if (stage == Stage::IN_VIEW) {
                    ConfirmationView::close(token, question);
                }
                spdlog::info("rollback_prompt_dropped branch_id={} reason=replaced", Log::shown(pending->branchId));
            }
            pending = std::move(offer);
            question = ConfirmationView::Kind::ROLLBACK;
            stage = Stage::WAITING;
            token = 0;
            openings = 0;
            offeredAt = std::chrono::steady_clock::now();
            clearSince.reset();
        });
    }

    std::string RollbackPrompt::message(const Offer& argOffer) {
        // Plain text: the view shows it as text and the message box as its body.
        return std::format("You went back {}.\n{} · {} came after this save.\n"
            "Keep or delete them? NPCs follow your save either way.",
            daysText(argOffer.days), countText(argOffer.events, "event", "events"), countText(argOffer.memories, "memory", "memories"));
    }

    bool RollbackPrompt::playerBusy() {
        // A missing player counts as busy, so nothing is asked before the world exists.
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player) {
            return true;
        }
        const auto* state = player->AsActorState();
        return player->IsInCombat() || player->IsDead() || (state && state->IsBleedingOut());
    }

    bool RollbackPrompt::worldClear() {
        // The narrator welcome's closed world, without its voice lane, plus a calm player: nothing on
        // screen may own the keyboard, and a fight, a scene that took the controls or a bleedout is
        // never interrupted by a question that opens on its own.
        auto* ui = RE::UI::GetSingleton();
        auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* controls = RE::ControlMap::GetSingleton();
        return ui && player && controls && player->Is3DLoaded() && !playerBusy() && controls->IsMovementControlsEnabled() &&
            controls->IsActivateControlsEnabled() && !ui->GameIsPaused() && !ViewSupport::isGameMenuBlocking() &&
            !ConfirmationView::isInterruptingMenuOpen() && PushToTalk::gameInForeground() && !ChatView::isVisible() && !ConfirmationView::isVisible();
    }

    void RollbackPrompt::poll() {
        // Order: drop what no longer belongs to the game, leave an open question alone, take back an
        // interrupted one, then wait for SETTLE_TIME of clear world before asking.
        if (!pending) {
            return;
        }
        // A load or new game since the offer: the question belonged to the old game. A box still on
        // screen then answers nothing, because its epoch no longer matches.
        if (!LoadEpoch::matches(pending->session)) {
            spdlog::info("rollback_prompt_dropped branch_id={} reason=game_ended", Log::shown(pending->branchId));
            pending.reset();
            return;
        }
        // Checked before an open box is left alone: a box the game dropped never answers, and the
        // question must still end. A box still on screen then answers nothing (stale token).
        const auto now = std::chrono::steady_clock::now();
        if (now - offeredAt >= GIVE_UP_AFTER) {
            const char* shownIn = "nothing";
            if (stage == Stage::IN_VIEW) {
                ConfirmationView::close(token, question);
                shownIn = "view";
            } else if (stage == Stage::IN_BOX) {
                shownIn = "message_box";
            }
            spdlog::info("rollback_prompt_dropped branch_id={} reason=expired shown_in={}", Log::shown(pending->branchId), shownIn);
            pending.reset();
            return;
        }
        if (stage == Stage::IN_BOX) {
            return;
        }
        if (stage == Stage::IN_VIEW) {
            // A fight, death or bleedout that starts under the open dialog takes it away at once; the
            // question waits for the next clear world without counting an answer.
            if (playerBusy()) {
                ConfirmationView::close(token, question);
                // Not an interruption by the player: it does not use up one of the MAX_OPENINGS.
                --openings;
                spdlog::info("rollback_prompt_withdrawn branch_id={} reason=player_busy", Log::shown(pending->branchId));
            } else if (ConfirmationView::isAnswerable(token, question)) {
                return;
            }
            // An interrupted confirmation must never reopen directly on the destructive step.
            question = ConfirmationView::Kind::ROLLBACK;
            stage = Stage::WAITING;
            clearSince.reset();
            if (openings >= MAX_OPENINGS) {
                spdlog::info("rollback_prompt_dropped branch_id={} reason=interrupted", Log::shown(pending->branchId));
                pending.reset();
                return;
            }
        }
        if (worldSettled(question == ConfirmationView::Kind::ROLLBACK_DELETE)) {
            ask();
        }
    }

    bool RollbackPrompt::worldSettled(bool argImmediate) {
        // Only the second delete question can skip the delay after a clear frame.
        if (!worldClear()) {
            clearSince.reset();
            return false;
        }
        const auto now = std::chrono::steady_clock::now();
        if (!clearSince) {
            clearSince = now;
            return false;
        }
        return argImmediate || now - *clearSince >= SETTLE_TIME;
    }

    void RollbackPrompt::ask() {
        // ConfirmationView first; when it refuses (gamepad, missing page, focus taken) the game's own
        // message box asks the same question, with the safe choice first.
        // Every opening gets a new token, so an answer of an earlier opening finds nothing.
        token = ++nextToken;
        const bool confirming = question == ConfirmationView::Kind::ROLLBACK_DELETE;
        if (!confirming) {
            ++openings;
        }
        const auto epoch = pending->session.localEpoch;
        const auto text = confirming ?
            "This cannot be undone.\nYour game save is not affected." : message(*pending);
        if (ConfirmationView::openRollback(question, token, epoch, text, &RollbackPrompt::onViewAnswer)) {
            stage = Stage::IN_VIEW;
            spdlog::info("rollback_prompt_shown branch_id={} via=view opening={}", Log::shown(pending->branchId), openings);
            return;
        }
        // The dialog refused (gamepad, page missing, screen in use): the game's own message box asks.
        auto* factory = RE::MessageDataFactoryManager::GetSingleton();
        const auto* strings = RE::InterfaceStrings::GetSingleton();
        const auto* creator = factory && strings ? factory->GetCreator<RE::MessageBoxData>(strings->messageBoxData) : nullptr;
        auto* box = creator ? creator->Create() : nullptr;
        if (box && !box->buttonText.empty()) {
            creator->Destroy(box);
            box = nullptr;
        }
        if (!box) {
            spdlog::error("rollback_prompt_dropped branch_id={} reason=no_message_box", Log::shown(pending->branchId));
            pending.reset();
            return;
        }
        box->bodyText = RE::BSString(text.c_str());
        box->buttonText.push_back(RE::BSString(confirming ? "Cancel" : BUTTON_LATER));
        box->buttonText.push_back(RE::BSString(confirming ? BUTTON_DELETE : "Delete History"));
        if (!confirming) {
            box->buttonText.push_back(RE::BSString(BUTTON_KEEP));
        }
        box->callback = RE::BSTSmartPointer<RE::IMessageBoxCallback>(new RollbackBoxCallback(token, epoch, &RollbackPrompt::onBoxAnswer));
        RE::MessageBoxMenu::QueueMessage(box);
        stage = Stage::IN_BOX;
        spdlog::info("rollback_prompt_shown branch_id={} via=message_box opening={}", Log::shown(pending->branchId), openings);
    }

    void RollbackPrompt::onViewAnswer(std::uint64_t argToken, std::uint64_t argEpoch, ConfirmationView::RollbackAnswer argAnswer) {
        // Later, Escape, the close control and a click that no longer counts all arrive as DISMISS.
        const char* decision = nullptr;
        if (argAnswer == ConfirmationView::RollbackAnswer::KEEP) {
            decision = "keep";
        } else if (argAnswer == ConfirmationView::RollbackAnswer::DISCARD) {
            decision = "delete";
        }
        finish(argToken, argEpoch, decision);
    }

    void RollbackPrompt::onBoxAnswer(std::uint64_t argToken, std::uint64_t argEpoch, std::int32_t argButton) {
        // Decide Later, Cancel and any index the box did not offer answer nothing.
        const char* decision = nullptr;
        if (argButton == INDEX_KEEP && question == ConfirmationView::Kind::ROLLBACK) {
            decision = "keep";
        } else if (argButton == INDEX_DELETE) {
            decision = "delete";
        }
        finish(argToken, argEpoch, decision);
    }

    void RollbackPrompt::finish(std::uint64_t argToken, std::uint64_t argEpoch, const char* argDecision) {
        // Only the open question of the game still played may answer.
        if (!pending || stage == Stage::WAITING || argToken != token || argEpoch != pending->session.localEpoch ||
            !LoadEpoch::matches(pending->session)) {
            spdlog::info("rollback_prompt_answer_ignored token={} reason=stale", argToken);
            return;
        }
        // Wait for the first dialog to release focus. The follow-up gets its own token and safe default.
        if (argDecision && std::string_view(argDecision) == "delete" && question == ConfirmationView::Kind::ROLLBACK) {
            stage = Stage::WAITING;
            question = ConfirmationView::Kind::ROLLBACK_DELETE;
            clearSince.reset();
            return;
        }
        const auto answered = std::move(*pending);
        pending.reset();
        if (!argDecision) {
            spdlog::info("rollback_prompt_dismissed branch_id={}", Log::shown(answered.branchId));
            return;
        }
        send(answered, argDecision);
    }

    void RollbackPrompt::send(const Offer& argOffer, const char* argDecision) {
        // Sent once and never retried: a lost answer leaves the branch pending, which keeps it, and
        // the Control Panel can still answer. The epoch withdraws it if a newer load starts first.
        nlohmann::json body = {{"type", "save.rollback_decision"}, {"playthrough_id", argOffer.session.playthroughId},
            {"branch_id", argOffer.branchId}, {"decision", argDecision}};
        const std::string decision = argDecision;
        const auto branchId = argOffer.branchId;
        const bool queued = ApiClient::get().post(DECISION_PATH, std::move(body), [decision, branchId](const ApiResponse& argResponse) {
            if (argResponse.withdrawn) {
                spdlog::info("rollback_decision_withdrawn branch_id={} decision={}", Log::shown(branchId), decision);
            } else if (argResponse.status == 200) {
                spdlog::info("rollback_decision_saved branch_id={} decision={} {}", Log::shown(branchId), decision, Log::answer(argResponse.body));
            } else {
                // 404: not this playthrough's branch; 409: a deleted branch cannot be kept. Nothing to retry.
                spdlog::warn("rollback_decision_failed branch_id={} decision={} status={} error_code={} {}", Log::shown(branchId), decision,
                    argResponse.status, Log::shown(argResponse.error), Log::answer(argResponse.body));
            }
        }, argOffer.session.localEpoch);
        spdlog::info("rollback_decision_{} branch_id={} decision={}", queued ? "queued" : "not_queued", Log::shown(branchId), decision);
    }
}
