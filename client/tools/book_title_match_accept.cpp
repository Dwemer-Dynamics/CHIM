// Offline checks for book title matching. This program does not link the game or the plugin.

#include "features/rpc/BookTitleMatch.h"

#include <iostream>
#include <string>
#include <vector>

namespace {
    int failures = 0;

    // Records one failed check. A passing check is silent.
    void expect(bool argPassed, const char* argName) {
        if (!argPassed) {
            std::cerr << "FAIL " << argName << '\n';
            ++failures;
        }
    }
}

int main() {
    using chim::BookTitleMatch;

    expect(BookTitleMatch::normalize("* The Dreamstride") == "The Dreamstride", "read marker stripped");
    expect(BookTitleMatch::normalize("  **  The Dreamstride  ") == "The Dreamstride", "marker and spaces stripped");
    expect(BookTitleMatch::normalize("The Dreamstride") == "The Dreamstride", "plain title kept");
    expect(BookTitleMatch::normalize("A *starred* title") == "A *starred* title", "inner asterisks kept");
    expect(BookTitleMatch::normalize("* ").empty(), "marker alone is empty");

    expect(BookTitleMatch::sameTitle("* The Dreamstride", "The Dreamstride"), "marked base name matches plain request");
    expect(BookTitleMatch::sameTitle("The Dreamstride", "* the dreamstride"), "marked request matches plain name");
    expect(BookTitleMatch::sameTitle("THE DREAMSTRIDE", "the dreamstride"), "ASCII case folded");
    expect(!BookTitleMatch::sameTitle("The Dreamstride", "The Dreamstrider"), "different title refused");
    expect(!BookTitleMatch::sameTitle("*", "*"), "empty titles never match");
    expect(BookTitleMatch::sameTitle("* Ældre", "Ældre"), "non-ASCII title matches itself");
    expect(!BookTitleMatch::sameTitle("Ældre", "ældre"), "non-ASCII bytes are not case folded");

    const auto tokens = BookTitleMatch::queryTokens("Could you read The Dreamstride, please?");
    expect(tokens == std::vector<std::string>{"dreamstride"}, "stop words dropped");
    expect(BookTitleMatch::tokensMatch(tokens, "* The Dreamstride"), "words match a marked name");
    expect(!BookTitleMatch::tokensMatch(BookTitleMatch::queryTokens("can you read it?"), "* The Dreamstride"),
        "stop words alone match nothing");
    expect(!BookTitleMatch::tokensMatch(BookTitleMatch::queryTokens("start reading"), "The Dreamstride"),
        "unrelated words do not match");

    if (failures != 0) {
        return 1;
    }
    std::cout << "book title match checks passed\n";
    return 0;
}
