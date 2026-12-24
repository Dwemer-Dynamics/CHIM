// Title normalization and word matching shared by the book lookup and its offline checks.
#include "features/rpc/BookTitleMatch.h"

#include <algorithm>
#include <array>

namespace chim {
    namespace {
        constexpr std::string_view SPACE = " \t\r\n";

        std::string_view trimEdges(std::string_view argText) {
            const auto first = argText.find_first_not_of(SPACE);
            if (first == std::string_view::npos) {
                return {};
            }
            const auto last = argText.find_last_not_of(SPACE);
            return argText.substr(first, last - first + 1);
        }
    }

    std::string_view BookTitleMatch::normalize(std::string_view argTitle) {
        auto text = trimEdges(argTitle);
        const auto first = text.find_first_not_of(std::string(SPACE) + "*");
        return first == std::string_view::npos ? std::string_view() : text.substr(first);
    }

    bool BookTitleMatch::sameTitle(std::string_view argLeft, std::string_view argRight) {
        const auto left = normalize(argLeft);
        const auto right = normalize(argRight);
        const auto fold = [](char argByte) {
            return argByte >= 'A' && argByte <= 'Z' ? static_cast<char>(argByte + ('a' - 'A')) : argByte;
        };
        return !left.empty() && std::ranges::equal(left, right, [&](char argA, char argB) { return fold(argA) == fold(argB); });
    }

    std::vector<std::string> BookTitleMatch::queryTokens(std::string_view argText) {
        static constexpr std::array<std::string_view, 17> STOP_WORDS = {
            "a", "aloud", "an", "book", "can", "could", "it", "me", "please",
            "read", "that", "the", "this", "to", "will", "would", "you",
        };
        std::vector<std::string> tokens;
        std::string token;
        const auto flushToken = [&]() {
            if (!token.empty() && std::ranges::find(STOP_WORDS, std::string_view(token)) == STOP_WORDS.end() &&
                std::ranges::find(tokens, token) == tokens.end()) {
                tokens.push_back(token);
            }
            token.clear();
        };
        for (const char byte : argText) {
            const auto ch = static_cast<unsigned char>(byte);
            const bool digit = ch >= '0' && ch <= '9';
            const bool letter = (ch >= 'A' && ch <= 'Z') || (ch >= 'a' && ch <= 'z');
            if (digit || letter) {
                token.push_back(ch >= 'A' && ch <= 'Z' ? static_cast<char>(ch + ('a' - 'A')) : static_cast<char>(ch));
            } else {
                flushToken();
            }
        }
        flushToken();
        return tokens;
    }

    bool BookTitleMatch::tokensMatch(const std::vector<std::string>& argTokens, std::string_view argName) {
        if (argTokens.empty()) {
            return false;
        }
        const auto nameTokens = queryTokens(normalize(argName));
        return std::ranges::all_of(argTokens, [&](const std::string& argToken) {
            return std::ranges::find(nameTokens, argToken) != nameTokens.end();
        });
    }
}
