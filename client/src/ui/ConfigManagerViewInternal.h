// Private JSON readers and field names shared by the Settings window's reads and writes.
// The view owns the session and request state. These helpers use only their arguments.

#pragma once

#include "net/ApiClient.h"

#include <nlohmann/json.hpp>

#include <array>
#include <cstddef>
#include <cstdint>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <utility>

namespace chim::configView {
    using Json = nlohmann::json;

    inline constexpr std::int64_t MAX_RECORD_ID = 2147483647;
    inline constexpr auto EDIT_PATH = "/api/v1/edit/";

    // NPC texts the editor shows and may save, by column name.
    inline constexpr std::array<const char*, 10> NPC_TEXT_COLUMNS = {"prompt_head", "core", "npc_static_bio", "appearance",
        "personality", "occupation", "speechstyle", "tags", "oghma_knowledge_tags", "emote_moods"};
    // The voice type: a one-line name the server stores as text.
    inline constexpr auto VOICE_TYPE_COLUMN = "voiceid";
    // The voice filter: one of the IDs the server lists in voice_filter.options of the NPC description.
    inline constexpr auto VOICE_FILTER_COLUMN = "voicefilter";
    // Profile connector columns with the names the editor shows. Chat models are the server's Global chat modes.
    inline constexpr std::array<std::pair<const char*, const char*>, 2> PROFILE_CONNECTORS = {{
        {"tts_connector_id", "NPC Voice"}, {"itt_connector_id", "Vision"}}};

    // Check values from the page and the server before using them in a request or control.
    const Json& member(const Json& argObject, const char* argKey);
    std::string textOf(const Json& argObject, const char* argKey);
    std::optional<std::int64_t> wholeNumber(const Json& argValue);
    std::optional<std::int64_t> recordId(const Json& argValue);
    bool isScalar(const Json& argValue);
    bool isSettingKey(std::string_view argKey);
    bool isRevision(std::string_view argText);
    std::size_t characterCount(std::string_view argText);

    // Build page fields and record which choices a later save may name.
    Json textField(const Json& argRecord, const char* argColumn, std::size_t argLimit);
    Json settingField(const Json& argDefinition);
    Json profileList(const Json& argBody, std::set<std::int64_t>& argIds);
    Json overrideList(const Json& argBody, std::set<std::string>& argKeys);

    // Classify a write on the HTTP worker before handing the result back to the game thread.
    const char* outcomeOf(const ApiResponse& argResponse, bool argAcknowledged);
}
