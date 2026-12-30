// The NPC wheel and chat use the same bounded settings response and revision checks.

#include "ui/NpcSettings.h"

#include "features/bgl/BglRoster.h"
#include "net/ApiClient.h"
#include "ui/ViewSupport.h"

#include <utility>

namespace chim {
    void NpcSettings::request(const LoadSession& argSession, std::int64_t argCharacter, const std::string& key,
        const nlohmann::json& argCommand, const std::function<void(const nlohmann::json&)>& reply) {
        // Never take a record ID or path from the page. Keep the load identity through delivery.
        const auto path = "/api/v1/edit/npc/" + std::to_string(argCharacter);
        const auto receive = [reply, key, origin = argSession](const ApiResponse& argResponse) {
            // Older servers may return the whole catalog. Never forward that to either view.
            const auto& body = argResponse.body;
            const bool valid = argResponse.status == 200 && body.contains("wheel") &&
                (body["wheel"].is_null() || (body["wheel"].is_object() && body["wheel"].size() == 8 && body["wheel"].dump().size() <= 2048));
            if (!valid) {
                spdlog::warn("npc_wheel_settings_failed status={}", argResponse.status);
            }
            ViewSupport::onGameThread([reply, origin, key, data = valid ? nlohmann::json{{"wheel", body["wheel"]}} : nlohmann::json(nullptr)]() {
                if (LoadEpoch::matches(origin)) {
                    if (key == "bgl.enabled" && !data.is_null()) {
                        BglRoster::synchronize();
                    }
                    reply(data);
                }
            });
        };
        if (key.empty()) {
            if (!ApiClient::get().get(path + "/settings?wheel=1", receive, argSession.localEpoch)) {
                reply(nullptr);
            }
            return;
        }
        // Only these eight fields can be written. Never accept a path or arbitrary record from the page.
        if (!argCommand.contains("on") || !argCommand.contains("expected")) {
            reply(nullptr);
            return;
        }
        const auto& value = argCommand["on"];
        const auto& expected = argCommand["expected"];
        if (!value.is_boolean()) {
            reply(nullptr);
            return;
        }
        auto target = path;
        nlohmann::json body;
        if (key == "dynamic_profile" && (expected.is_null() || expected == 0 || expected == 1)) {
            body = {{"dynamic_profile", value.get<bool>() ? 1 : 0}, {"expected_dynamic_profile", expected}};
        } else if (key == "individual_memory_enabled" && expected.is_boolean()) {
            body = {{"individual_memory_enabled", value}, {"expected_individual_memory_enabled", expected}};
        } else if ((key == "bgl.enabled" || key == "diary.auto.enabled" || key == "dialogue.private_thoughts.enabled" ||
            key == "memory.middle_term.enabled" || key == "memory.compact_scene_history" || key == "dialogue.auto_greeting.enabled") &&
            expected.is_string() && expected.get_ref<const std::string&>().size() == 64) {
            target += "/settings/" + key;
            body = {{"present", true}, {"value", value}, {"expected", expected}};
        } else {
            reply(nullptr);
            return;
        }
        if (!ApiClient::get().patch(target + "?wheel=1", std::move(body), receive, argSession.localEpoch,
                [origin = argSession]() { return LoadEpoch::matches(origin); })) {
            reply(nullptr);
        }
    }
}
