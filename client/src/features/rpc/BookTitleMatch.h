// Compares requested book titles with held book names. Plain text only: no game objects.
#pragma once

#include <string>
#include <string_view>
#include <vector>

namespace chim {
    class BookTitleMatch {
    public:
        // Drops surrounding whitespace and any leading read marker ("*" and the spaces after it) that
        // book-tracking mods add to the names of books the player has read.
        static std::string_view normalize(std::string_view argTitle);

        // Equal after normalize, with ASCII case folded and every other byte kept.
        static bool sameTitle(std::string_view argLeft, std::string_view argRight);

        // Words of a request or a book name: lowercase ASCII letters and digits, stop words and repeats left out.
        static std::vector<std::string> queryTokens(std::string_view argText);

        // True when the name contains every request word. An empty word list matches nothing.
        static bool tokensMatch(const std::vector<std::string>& argTokens, std::string_view argName);
    };
}
