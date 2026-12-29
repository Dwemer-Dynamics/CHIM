// Read, change and display chat model, spectator, vanilla dialogue and line delivery settings.

#include "ui/ChatView.h"
#include "ui/ChatViewInternal.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "features/context/VanillaDialogue.h"
#include "features/dialogue/PlayerLineDelivery.h"
#include "net/ApiClient.h"
#include "ui/ViewSupport.h"

#include <nlohmann/json.hpp>
#include <algorithm>
#include <utility>

namespace chim {
    using chatViewDetail::modelModes;

    void ChatView::onLineDeliveryCommand(const std::string& argSpeech, const std::string& argMood, const std::string& argCustomMood) {
        if (!argSpeech.empty() && !PlayerLineDelivery::setSpeechMode(argSpeech)) {
            spdlog::warn("chat_command_ignored action=lineDelivery reason=unknown_speech_mode");
        }
        // A typed mood comes as mood "custom" with its text; one the server would refuse keeps the mood in use.
        if (argMood == PlayerLineDelivery::CUSTOM_MOOD) {
            if (!PlayerLineDelivery::setCustomMood(argCustomMood)) {
                spdlog::warn("chat_command_ignored action=lineDelivery reason=invalid_custom_mood");
            }
        } else if (!argMood.empty() && !PlayerLineDelivery::setMood(argMood)) {
            spdlog::warn("chat_command_ignored action=lineDelivery reason=unknown_mood");
        }
        spdlog::info("player_line_delivery_chosen speech_mode={} player_mood={}", PlayerLineDelivery::speechMode(), PlayerLineDelivery::mood());
        showLineDelivery();
        // The Speech mode sets how far the line carries, so who answers (with Wait Here and Follow Me) and the group
        // list are worked out and shown again, as a target change does; the chat stays open.
        if (isOpen) {
            prepareOpening();
        }
        publishGroup(LoadEpoch::current());
    }

    void ChatView::showLineDelivery() {
        // Sent even while the window is hidden, so the next opening never shows a whisper already used.
        callPage(SET_LINE_DELIVERY_FUNCTION, nlohmann::json{{"page", domPageId}, {"opening", std::to_string(openingSequence)},
                                                 {"speech", std::string(PlayerLineDelivery::speechMode())},
                                                 {"mood", std::string(PlayerLineDelivery::mood())},
                                                 {"customMood", PlayerLineDelivery::customMood()}}
                                                 .dump());
    }

    void ChatView::readModelMode() {
        // Asked once per opening. The answer counts only for the page load it was asked for; the mode is
        // a server-wide setting, so it is kept even when the window closed meanwhile.
        const auto page = domGeneration;
        const bool queued = ApiClient::get().get(std::string("/api/v1/edit/config/") + MODEL_KEY, [page](const ApiResponse& argResponse) {
            ViewSupport::onGameThread([page, status = argResponse.status, body = argResponse.body]() {
                if (page != domGeneration || modelWriting) {
                    return;
                }
                const auto item = body.is_object() ? body.value("item", nlohmann::json()) : nlohmann::json();
                const auto value = item.is_object() ? item.value("value", nlohmann::json()) : nlohmann::json();
                // Only well-formed entries are kept: the page builds its tiles from them.
                const auto listed = body.is_object() ? body.value("modes", nlohmann::json()) : nlohmann::json();
                modelModes = nlohmann::json::array();
                for (const auto& mode : listed.is_array() ? listed : nlohmann::json::array()) {
                    const auto text = [&mode](const char* argKey) {
                        const auto found = mode.is_object() ? mode.find(argKey) : mode.end();
                        return mode.is_object() && found != mode.end() && found->is_string() ? found->get<std::string>() : std::string();
                    };
                    const auto key = text("key");
                    if (key.empty() || key.size() > MAX_MODE_KEY_LENGTH || key == ROTATE_MODE || modelModes.size() >= MAX_MODEL_MODES) {
                        continue;
                    }
                    modelModes.push_back({{"key", key}, {"name", Text::limit(text("name"), MAX_MODE_NAME_BYTES)},
                        {"icon", Text::limit(text("icon"), MAX_MODE_KEY_LENGTH)}, {"color", Text::limit(text("color"), 7)}});
                }
                modelKnown = status == 200 && item.value("key", std::string()) == MODEL_KEY && value.is_string() &&
                    modelModeOffered(value.get<std::string>());
                if (modelKnown) {
                    modelMode = value.get<std::string>();
                    modelStored = item.value("source", std::string()) == "global";
                } else {
                    spdlog::warn("chat_model_mode_unknown status={}", status);
                }
                showModelMode({});
            });
        });
        if (!queued) {
            modelKnown = false;
            showModelMode({});
        }
    }

    void ChatView::onModelCommand(const std::string& argMode) {
        // The server changes the mode only while the value this opening read is still stored, so two
        // editors never overwrite each other unseen.
        if (!modelModeOffered(argMode)) {
            spdlog::warn("chat_command_ignored action=llmMode reason=unknown_mode");
            showModelMode({});
            return;
        }
        if (!modelKnown || modelWriting) {
            showModelMode(modelWriting ? "The last LLM Model change is still waiting for the server." : "The server has not reported the LLM Model yet.");
            return;
        }
        if (argMode == modelMode) {
            showModelMode({});
            return;
        }
        nlohmann::json body = {{"present", true}, {"value", argMode},
            {"expected", {{"present", modelStored}, {"value", modelStored ? nlohmann::json(modelMode) : nlohmann::json()}}}};
        modelWriting = true;
        const bool queued = ApiClient::get().patch(std::string("/api/v1/edit/config/") + MODEL_KEY, std::move(body),
            [argMode](const ApiResponse& argResponse) {
                const auto& answer = argResponse.body;
                const auto item = answer.is_object() ? answer.value("item", nlohmann::json()) : nlohmann::json();
                const bool saved = argResponse.status == 200 && item.is_object() && item.value("key", std::string()) == MODEL_KEY &&
                    item.value("value", nlohmann::json()) == argMode && item.value("source", std::string()) == "global";
                ViewSupport::onGameThread([argMode, saved, status = argResponse.status]() {
                    modelWriting = false;
                    spdlog::info("chat_model_mode_saved mode={} saved={} status={}", argMode, saved, status);
                    if (saved) {
                        modelMode = argMode;
                        modelStored = true;
                        showModelMode({});
                        return;
                    }
                    // A refused or unclear answer: what the server now holds is read again and shown.
                    showModelMode("The server did not change the LLM Model.");
                    readModelMode();
                });
            },
            // A load withdraws the change before it is sent; the answer then reads the mode again.
            LoadEpoch::current(), []() { return true; });
        if (!queued) {
            modelWriting = false;
            showModelMode("The LLM Model change could not be sent. Try again.");
        }
    }

    void ChatView::showModelMode(const std::string& argProblem) {
        // "" tells the page the mode is unknown, so the control stays disabled rather than guessing.
        callPage(SET_MODEL_FUNCTION, nlohmann::json{{"page", domPageId}, {"opening", std::to_string(openingSequence)},
                                         {"mode", modelKnown ? modelMode : std::string()}, {"modes", modelModes}, {"problem", argProblem}}
                                         .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }

    bool ChatView::modelModeOffered(const std::string& argMode) {
        // Rotate, or one of the chat modes the server last listed.
        return argMode == ROTATE_MODE ||
               std::ranges::any_of(modelModes, [&argMode](const nlohmann::json& argEntry) { return argEntry.value("key", std::string()) == argMode; });
    }

    void ChatView::readSpectator() {
        // Asked once per opening and kept for the page load it was asked for, like the LLM Model.
        const auto page = domGeneration;
        const bool queued = ApiClient::get().get(std::string("/api/v1/edit/config/") + SPECTATOR_KEY, [page](const ApiResponse& argResponse) {
            ViewSupport::onGameThread([page, status = argResponse.status, body = argResponse.body]() {
                if (page != domGeneration || spectatorWriting) {
                    return;
                }
                const auto item = body.is_object() ? body.value("item", nlohmann::json()) : nlohmann::json();
                const auto value = item.is_object() ? item.value("value", nlohmann::json()) : nlohmann::json();
                spectatorKnown = status == 200 && item.value("key", std::string()) == SPECTATOR_KEY && value.is_boolean();
                if (spectatorKnown) {
                    spectatorOn = value.get<bool>();
                    spectatorStored = item.value("source", std::string()) == "global";
                } else {
                    spdlog::warn("chat_spectator_unknown status={}", status);
                }
                showSpectator({});
            });
        });
        if (!queued) {
            spectatorKnown = false;
            showSpectator({});
        }
    }

    void ChatView::onSpectatorCommand(const nlohmann::json& argEnabled) {
        // The server changes the value only while the one this opening read is still stored.
        if (!argEnabled.is_boolean()) {
            spdlog::warn("chat_command_ignored action=spectator reason=not_boolean");
            showSpectator({});
            return;
        }
        const bool wanted = argEnabled.get<bool>();
        if (!spectatorKnown || spectatorWriting) {
            showSpectator(spectatorWriting ? "The last Spectator change is still waiting for the server." : "The server has not reported Spectator yet.");
            return;
        }
        if (wanted == spectatorOn) {
            showSpectator({});
            return;
        }
        nlohmann::json body = {{"present", true}, {"value", wanted},
            {"expected", {{"present", spectatorStored}, {"value", spectatorStored ? nlohmann::json(spectatorOn) : nlohmann::json()}}}};
        spectatorWriting = true;
        const bool queued = ApiClient::get().patch(std::string("/api/v1/edit/config/") + SPECTATOR_KEY, std::move(body),
            [wanted](const ApiResponse& argResponse) {
                const auto& answer = argResponse.body;
                const auto item = answer.is_object() ? answer.value("item", nlohmann::json()) : nlohmann::json();
                const bool saved = argResponse.status == 200 && item.is_object() && item.value("key", std::string()) == SPECTATOR_KEY &&
                    item.value("value", nlohmann::json()) == wanted && item.value("source", std::string()) == "global";
                ViewSupport::onGameThread([wanted, saved, status = argResponse.status]() {
                    spectatorWriting = false;
                    spdlog::info("chat_spectator_saved enabled={} saved={} status={}", wanted, saved, status);
                    if (saved) {
                        spectatorOn = wanted;
                        spectatorStored = true;
                        showSpectator({});
                        return;
                    }
                    // A refused or unclear answer: what the server now holds is read again and shown.
                    showSpectator("The server did not change Spectator.");
                    readSpectator();
                });
            },
            // A load withdraws the change before it is sent; the answer then reads the value again.
            LoadEpoch::current(), []() { return true; });
        if (!queued) {
            spectatorWriting = false;
            showSpectator("The Spectator change could not be sent. Try again.");
        }
    }

    void ChatView::showSpectator(const std::string& argProblem) {
        // null tells the page the value is unknown or waiting, so the switch stays disabled rather than guessing.
        callPage(SET_SPECTATOR_FUNCTION, nlohmann::json{{"page", domPageId}, {"opening", std::to_string(openingSequence)},
                                             {"enabled", spectatorKnown && !spectatorWriting ? nlohmann::json(spectatorOn) : nlohmann::json()},
                                             {"problem", argProblem}}
                                             .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }

    void ChatView::onVanillaDialogue(const nlohmann::json& argEnabled) {
        // Changed only while a game is being played, and only to a boolean. The page is told the value in
        // use either way, so its button never stays waiting.
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (session && argEnabled.is_boolean()) {
            VanillaDialogue::setEnabled(argEnabled.get<bool>());
        } else {
            spdlog::info("chat_vanilla_dialogue_refused reason={}", session ? "malformed" : "no_game");
        }
        callPage(SET_VANILLA_DIALOGUE_FUNCTION, nlohmann::json{{"page", domPageId}, {"opening", std::to_string(openingSequence)},
                                                    {"enabled", session ? nlohmann::json(VanillaDialogue::isEnabled()) : nlohmann::json()}}
                                                    .dump());
    }
}
