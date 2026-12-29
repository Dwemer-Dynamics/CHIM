// Shared field limits, JSON readers and SDK access for the native Background Life page.
#pragma once

#include "core/Text.h"
#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>
#include "ui/PrismaUI_API.h"
#include <nlohmann/json.hpp>
#include <cstddef>
#include <string>

namespace chim::backgroundLifeViewDetail {
    // Longest text values sent to the page.
    inline constexpr std::size_t MAX_NAME = 128;
    inline constexpr std::size_t MAX_WORD = 32;

    // Keep the SDK type out of the public header.
    inline PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
        return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
    }

    // A string field of argObject, limited, or null when it is missing or not a string.
    inline nlohmann::json textOrNull(const nlohmann::json& argObject, const char* argKey, std::size_t argLimit) {
        const auto found = argObject.find(argKey);
        return found != argObject.end() && found->is_string() ? nlohmann::json(Text::limit(found->get<std::string>(), argLimit)) : nlohmann::json();
    }

    // Treat missing or non-boolean values as disabled.
    inline bool flagOf(const nlohmann::json& argObject, const char* argKey) {
        const auto found = argObject.find(argKey);
        return found != argObject.end() && found->is_boolean() && found->get<bool>();
    }
}
