// Offline checks for the built-in chim.ini: creation, adding missing settings, and never changing a
// value the player set. This program does not link the game or the plugin.

#include "core/DefaultIni.h"

#include <filesystem>
#include <fstream>
#include <iostream>
#include <iterator>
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

    // The whole file as bytes, or an empty string when it cannot be opened.
    std::string readFile(const std::filesystem::path& argPath) {
        std::ifstream in(argPath, std::ios::binary);
        return {std::istreambuf_iterator<char>(in), std::istreambuf_iterator<char>()};
    }

    // Writes argText to argPath as bytes.
    void writeFile(const std::filesystem::path& argPath, const std::string& argText) {
        std::ofstream(argPath, std::ios::binary) << argText;
    }

    constexpr auto DEFAULTS =
        "; CHIM settings.\n"
        "[Connection]\n"
        "; Server address.\n"
        "ApiUrl=http://127.0.0.1:8100/chim\n"
        "; Separate socket.\n"
        ";SocketUrl=ws://server-host:8100/chim/ws\n"
        "\n"
        "[Npcs]\n"
        "; Activation modes.\n"
        "Humanoids=0\n"
        "Followers=0\n"
        "\n"
        "[New]\n"
        "; A later setting.\n"
        "Thing=1\n";
}

int main() {
    using chim::DefaultIni;
    std::vector<std::string> added;

    // Keys the player has, in any case, keep their values; missing keys and sections are added.
    const std::string player = "[Connection]\r\nApiUrl=http://10.0.0.5:8100/chim\r\n\r\n[npcs]\r\n humanoids = 1\r\n";
    expect(DefaultIni::addMissingKeys(player, DEFAULTS, added) ==
               "[Connection]\r\nApiUrl=http://10.0.0.5:8100/chim\r\n\r\n[npcs]\r\n humanoids = 1\r\nFollowers=0\r\n"
               "\r\n[New]\r\n; A later setting.\r\nThing=1\r\n",
        "missing keys added with CRLF, player values kept");
    expect(added == std::vector<std::string>{"Npcs.Followers", "New.Thing"}, "added keys reported");

    // A key goes in before the blank line that ends its section, with its comment. A commented-out key
    // counts as missing.
    added.clear();
    const std::string lf = "[Npcs]\n;Humanoids=2\nFollowers=1\n\n[New]\nThing=2\n";
    expect(DefaultIni::addMissingKeys(lf, DEFAULTS, added) ==
               "[Npcs]\n;Humanoids=2\nFollowers=1\n; Activation modes.\nHumanoids=0\n\n[New]\nThing=2\n"
               "\n[Connection]\n; Server address.\nApiUrl=http://127.0.0.1:8100/chim\n; Separate socket.\n"
               ";SocketUrl=ws://server-host:8100/chim/ws\n",
        "key inserted in its section, new section copied whole, LF kept");
    expect(added == std::vector<std::string>{"Connection.ApiUrl", "Npcs.Humanoids"}, "added keys in file order");

    // A complete file is returned unchanged.
    added.clear();
    const auto full = std::string(DefaultIni::text());
    expect(DefaultIni::addMissingKeys(full, full, added) == full && added.empty(), "complete default file unchanged");

    // A file from an earlier version that lacks one setting gets only that setting.
    added.clear();
    auto older = full;
    const auto pets = older.find("\nPets=");
    expect(pets != std::string::npos, "default file has Npcs.Pets");
    older.erase(pets + 1, older.find('\n', pets + 1) - pets);
    const auto updated = DefaultIni::addMissingKeys(older, full, added);
    expect(added == std::vector<std::string>{"Npcs.Pets"}, "only the missing setting added");
    expect(updated.size() == full.size(), "only the missing line added");

    // ensure creates the file with CRLF, leaves a complete one alone, adds to an older one, and never
    // writes over a path it cannot read.
    const auto folder = std::filesystem::temp_directory_path() / "chim_default_ini_accept";
    std::filesystem::remove_all(folder);
    std::filesystem::create_directories(folder);
    const auto path = folder / "chim.ini";
    DefaultIni::ensure(path);
    const auto created = readFile(path);
    expect(created.find("\r\n[Connection]\r\n") != std::string::npos && created.find("\n\n") == std::string::npos, "created with CRLF");
    std::string crlf;
    for (const auto character : full) {
        crlf += character == '\n' ? std::string("\r\n") : std::string(1, character);
    }
    expect(created == crlf, "created file is the default");
    writeFile(path, "[Connection]\r\nApiUrl=http://10.0.0.5:8100/chim\r\n");
    DefaultIni::ensure(path);
    const auto merged = readFile(path);
    expect(merged.starts_with("[Connection]\r\nApiUrl=http://10.0.0.5:8100/chim\r\n"), "player address kept");
    expect(merged.find("\nApiUrl=http://127.0.0.1") == std::string::npos, "default address not added");
    expect(merged.find("\r\nPets=1\r\n") != std::string::npos, "missing settings added");
    DefaultIni::ensure(path);
    expect(readFile(path) == merged, "second start changes nothing");
    const auto unreadable = folder / "folder.ini";
    std::filesystem::create_directories(unreadable);
    DefaultIni::ensure(unreadable);
    expect(std::filesystem::is_directory(unreadable), "unreadable path left alone");
    std::filesystem::remove_all(folder);

    if (failures != 0) {
        return 1;
    }
    std::cout << "default ini checks passed\n";
    return 0;
}
