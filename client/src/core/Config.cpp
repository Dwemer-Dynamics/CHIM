// Reads chim.ini. A small line reader is used instead of the Windows profile API, so relative
// paths resolve against the game folder and no Windows header is needed here.

#include "core/Config.h"

#include "core/DefaultIni.h"
#include "core/Log.h"

#include <spdlog/fmt/ranges.h>

#include <algorithm>
#include <cctype>
#include <cmath>
#include <format>
#include <fstream>
#include <mutex>
#include <sstream>

namespace chim {
    namespace {
        // Where each Hotkey lives in chim.ini, and its MCM/Papyrus name ("Section.Key").
        struct HotkeySpec {
            Hotkey           key;
            std::string_view name;
            std::string_view section;
            std::string_view iniKey;
        };

        constexpr HotkeySpec HOTKEYS[] = {
            {Hotkey::ChatToggle, "Chat.ToggleKey", "Chat", "ToggleKey"},
            {Hotkey::ChatContext, "Chat.ContextKey", "Chat", "ContextKey"},
            {Hotkey::MenuToggle, "Menu.ToggleKey", "Menu", "ToggleKey"},
            {Hotkey::UtilitiesToggle, "Utilities.ToggleKey", "Utilities", "ToggleKey"},
            {Hotkey::NpcActivate, "Npcs.ActivateKey", "Npcs", "ActivateKey"},
            {Hotkey::NpcReset, "Npcs.ResetKey", "Npcs", "ResetKey"},
            {Hotkey::PushToTalk, "Voice.PushToTalkKey", "Voice", "PushToTalkKey"},
            {Hotkey::OpenMic, "Voice.OpenMicKey", "Voice", "OpenMicKey"},
            {Hotkey::Soulgaze, "Soulgaze.Key", "Soulgaze", "Key"},
            {Hotkey::Interact, "Interact.Key", "Interact", "Key"},
            {Hotkey::CancelReply, "VR.CancelReplyKey", "VR", "CancelReplyKey"},
            {Hotkey::NpcEdit, "Npcs.EditKey", "Npcs", "EditKey"},
        };
        static_assert(std::size(HOTKEYS) == static_cast<std::size_t>(Hotkey::Count));

        const HotkeySpec& specOf(Hotkey argKey) {
            // HOTKEYS is in Hotkey order, which the static_assert and this lookup rely on.
            return HOTKEYS[static_cast<std::size_t>(argKey)];
        }

        // The startup value of argKey's field in argConfig.
        float startupKey(const Config& argConfig, Hotkey argKey) {
            switch (argKey) {
                case Hotkey::ChatToggle: return argConfig.chatToggleKey;
                case Hotkey::ChatContext: return argConfig.chatContextKey;
                case Hotkey::MenuToggle: return argConfig.menuToggleKey;
                case Hotkey::UtilitiesToggle: return argConfig.utilitiesToggleKey;
                case Hotkey::NpcActivate: return argConfig.npcActivateKey;
                case Hotkey::NpcReset: return argConfig.npcResetKey;
                case Hotkey::PushToTalk: return argConfig.voice.pushToTalkKey;
                case Hotkey::OpenMic: return argConfig.voice.openMicKey;
                case Hotkey::Soulgaze: return argConfig.soulgazeKey;
                case Hotkey::Interact: return argConfig.interactKey;
                case Hotkey::CancelReply: return argConfig.cancelReplyKey;
                case Hotkey::NpcEdit: return argConfig.npcEditKey;
                default: return 0.0f;
            }
        }

        // The numeric settings the MCM can change. load reads each with this range; step is the finest
        // difference a saved value keeps (the MCM sliders move in whole multiples of it).
        constexpr Config::NumberSetting NUMBERS[] = {
            {"VR.Strength", "VR", "Strength", 0.0f, 100.0f, 1.0f},
            {"VR.HapticHand", "VR", "HapticHand", 0.0f, 2.0f, 1.0f},
            {"VR.WristHand", "VR", "WristHand", 0.0f, 2.0f, 1.0f},
            {"VR.WristMode", "VR", "WristMode", 0.0f, 2.0f, 1.0f},
            {"VR.CaptionLimit", "VR", "CaptionLimit", 1.0f, 8.0f, 1.0f},
            {"VR.TargetMode", "VR", "TargetMode", 0.0f, 4.0f, 1.0f},
            {"Audio.Volume", "Audio", "Volume", 0.0f, 500.0f, 1.0f},
            {"Audio.HeadVoiceVolume", "Audio", "HeadVoiceVolume", 0.0f, 500.0f, 1.0f},
            {"Audio.InteriorPlaybackDropoff", "Audio", "InteriorPlaybackDropoff", 25.0f, 200.0f, 1.0f},
            {"Audio.ExteriorPlaybackDropoff", "Audio", "ExteriorPlaybackDropoff", 25.0f, 200.0f, 1.0f},
            {"Voice.MaxSeconds", "Voice", "MaxSeconds", 1.0f, Config::MAX_VOICE_SECONDS, 0.1f},
            {"LipSync.Intensity", "LipSync", "Intensity", 0.0f, 5.0f, 0.01f},
            {"Npcs.Humanoids", "Npcs", "Humanoids", 0.0f, 2.0f, 1.0f},
            {"Npcs.Followers", "Npcs", "Followers", 0.0f, 2.0f, 1.0f},
            {"Npcs.Undead", "Npcs", "Undead", 0.0f, 2.0f, 1.0f},
            {"Npcs.Daedra", "Npcs", "Daedra", 0.0f, 2.0f, 1.0f},
            {"Npcs.Dragons", "Npcs", "Dragons", 0.0f, 2.0f, 1.0f},
            {"Npcs.Automatons", "Npcs", "Automatons", 0.0f, 2.0f, 1.0f},
            {"Npcs.Creatures", "Npcs", "Creatures", 0.0f, 2.0f, 1.0f},
            {"Npcs.Wildlife", "Npcs", "Wildlife", 0.0f, 2.0f, 1.0f},
            {"Npcs.Pets", "Npcs", "Pets", 0.0f, 2.0f, 1.0f},
            {"Npcs.Children", "Npcs", "Children", 0.0f, 2.0f, 1.0f},
            {"Npcs.Guards", "Npcs", "Guards", 0.0f, 2.0f, 1.0f},
            {"Npcs.AddDistance", "Npcs", "AddDistance", 0.0f, 100000.0f, 1.0f},
            {"Context.ListenDistance", "Context", "ListenDistance", 1.0f, 100000.0f, 1.0f},
            {"Context.NearbyDistance", "Context", "NearbyDistance", 1.0f, 100000.0f, 1.0f},
            {"Chat.ContextCorner", "Chat", "ContextCorner", 0.0f, 3.0f, 1.0f},
            {"Menu.InfoHudCorner", "Menu", "InfoHudCorner", 0.0f, 3.0f, 1.0f},
            {"Menu.UiScale", "Menu", "UiScale", 100.0f, 200.0f, 10.0f},
            {"Seat.SearchRadius", "Seat", "SearchRadius", 100.0f, 8192.0f, 1.0f},
            {"Seat.DurationGameHours", "Seat", "DurationGameHours", 0.1f, 72.0f, 0.1f},
        };

        // One setKey at a time, so the no-shared-code check and its writes are not interleaved.
        std::mutex keyLock;
        // One chim.ini rewrite at a time.
        std::mutex iniLock;

        bool sameText(std::string_view argLeft, std::string_view argRight) {
            return std::ranges::equal(argLeft, argRight, [](unsigned char argA, unsigned char argB) { return std::tolower(argA) == std::tolower(argB); });
        }
    }

    std::uint32_t Config::key(Hotkey argKey) {
        return liveKeys[static_cast<std::size_t>(argKey)].load(std::memory_order_relaxed);
    }

    std::optional<Hotkey> Config::hotkeyNamed(std::string_view argName) {
        for (const auto& spec : HOTKEYS) {
            if (sameText(spec.name, argName)) {
                return spec.key;
            }
        }
        return std::nullopt;
    }

    std::string_view Config::hotkeyName(Hotkey argKey) {
        return specOf(argKey).name;
    }

    std::uint32_t Config::defaultKey(Hotkey argKey) {
        static const Config defaults{};
        return static_cast<std::uint32_t>(startupKey(defaults, argKey));
    }

    void Config::publishKeys(const Config& argConfig) {
        for (const auto& spec : HOTKEYS) {
            liveKeys[static_cast<std::size_t>(spec.key)].store(static_cast<std::uint32_t>(startupKey(argConfig, spec.key)));
        }
    }

    bool Config::validKey(std::uint32_t argCode, bool argVr) {
        if (argCode <= 255) {
            return true;
        }
        return argVr ? argCode >= FIRST_VR_KEY && argCode <= LAST_VR_KEY : argCode >= FIRST_GAMEPAD_KEY && argCode <= LAST_GAMEPAD_KEY;
    }

    Config::KeyChange Config::setKey(Hotkey argKey, std::uint32_t argCode) {
        KeyChange change;
        const auto& spec = specOf(argKey);
        if (!validKey(argCode, get().vr)) {
            spdlog::warn("config_key_refused setting={} code={} reason=out_of_range", spec.name, argCode);
            return change;
        }
        std::lock_guard lock(keyLock);
        auto& slot = liveKeys[static_cast<std::size_t>(argKey)];
        change.applied = true;
        change.previous = slot.load();
        // One code, one CHIM key: whichever other key had it is unbound. The MCM asks first.
        if (argCode != 0) {
            for (const auto& other : HOTKEYS) {
                auto& otherSlot = liveKeys[static_cast<std::size_t>(other.key)];
                if (other.key != argKey && otherSlot.load() == argCode) {
                    otherSlot.store(0);
                    change.cleared = other.key;
                }
            }
        }
        slot.store(argCode);
        change.saved = true;
        if (change.previous != argCode) {
            change.saved = writeIniValue(spec.section, spec.iniKey, std::to_string(argCode));
        }
        if (change.cleared) {
            const auto& cleared = specOf(*change.cleared);
            change.saved = writeIniValue(cleared.section, cleared.iniKey, "0") && change.saved;
        }
        spdlog::info("config_key_set setting={} code={} previous={} cleared={} saved={}", spec.name, argCode, change.previous,
            change.cleared ? specOf(*change.cleared).name : std::string_view("none"), change.saved);
        return change;
    }

    const Config::NumberSetting* Config::numberSetting(std::string_view argName) {
        for (const auto& setting : NUMBERS) {
            if (sameText(setting.name, argName)) {
                return &setting;
            }
        }
        return nullptr;
    }

    std::optional<float> Config::checkedNumber(const NumberSetting& argSetting, float argValue) {
        if (!std::isfinite(argValue)) {
            return std::nullopt;
        }
        // A slider gives multiples of its interval with float noise, so a value within a twentieth of a
        // step of a multiple is that multiple; anything farther off was not made by a slider.
        // A fractional step is used as its whole inverse (0.01 as hundredths), since 0.01f itself is not
        // exact and 30 * 0.01f would give 0.29999998 instead of 0.3.
        double snappedExact = 0.0;
        if (argSetting.step >= 1.0f) {
            snappedExact = std::round(static_cast<double>(argValue) / argSetting.step) * argSetting.step;
        } else {
            const double perUnit = std::round(1.0 / argSetting.step);
            snappedExact = std::round(static_cast<double>(argValue) * perUnit) / perUnit;
        }
        auto snapped = static_cast<float>(snappedExact);
        if (std::abs(static_cast<double>(argValue) - static_cast<double>(snapped)) > argSetting.step * 0.05) {
            return std::nullopt;
        }
        // The range ends are allowed even when they are not a multiple of the step (Seat.DurationGameHours 0.1).
        if (std::abs(argValue - argSetting.min) < argSetting.step * 0.05f) {
            snapped = argSetting.min;
        } else if (std::abs(argValue - argSetting.max) < argSetting.step * 0.05f) {
            snapped = argSetting.max;
        }
        if (snapped < argSetting.min || snapped > argSetting.max) {
            return std::nullopt;
        }
        return snapped;
    }

    std::string Config::numberText(const NumberSetting& argSetting, float argValue) {
        if (argSetting.step >= 1.0f) {
            return std::to_string(static_cast<long long>(std::llround(argValue)));
        }
        // As many decimals as the step has (0.01: two), without trailing zeros: 0.3, 6.5, 15.
        const auto decimals = static_cast<int>(std::ceil(std::log10(std::round(1.0 / argSetting.step)) - 1e-9));
        auto       text = std::format("{:.{}f}", argValue, decimals);
        text.erase(text.find_last_not_of('0') + 1);
        if (text.back() == '.') {
            text.pop_back();
        }
        return text;
    }

    bool Config::validServerUrl(std::string_view argUrl, std::initializer_list<std::string_view> argSchemes) {
        if (argUrl.empty() || argUrl.size() > 512) {
            return false;
        }
        std::string_view rest;
        for (const auto scheme : argSchemes) {
            const auto prefix = std::string(scheme) + "://";
            if (argUrl.size() > prefix.size() && sameText(argUrl.substr(0, prefix.size()), prefix)) {
                rest = argUrl.substr(prefix.size());
                break;
            }
        }
        if (rest.empty()) {
            return false;
        }
        const auto pathStart = rest.find('/');
        const auto authority = rest.substr(0, pathStart);
        const auto path = pathStart == std::string_view::npos ? std::string_view{} : rest.substr(pathStart);
        // Host: a bracketed IPv6 address, or letters, digits, dots and hyphens.
        std::string_view host;
        std::string_view port;
        if (!authority.empty() && authority.front() == '[') {
            const auto close = authority.find(']');
            if (close == std::string_view::npos || close < 2) {
                return false;
            }
            host = authority.substr(1, close - 1);
            if (!std::ranges::all_of(host, [](unsigned char argChar) { return std::isxdigit(argChar) || argChar == ':' || argChar == '.'; })) {
                return false;
            }
            const auto after = authority.substr(close + 1);
            if (!after.empty()) {
                if (after.front() != ':') {
                    return false;
                }
                port = after.substr(1);
                if (port.empty()) {
                    return false;
                }
            }
        } else {
            const auto colon = authority.find(':');
            host = authority.substr(0, colon);
            if (colon != std::string_view::npos) {
                port = authority.substr(colon + 1);
                if (port.empty()) {
                    return false;
                }
            }
            if (host.empty() || host.front() == '.' || host.front() == '-' ||
                !std::ranges::all_of(host, [](unsigned char argChar) { return std::isalnum(argChar) || argChar == '.' || argChar == '-'; })) {
                return false;
            }
        }
        if (!port.empty()) {
            if (port.size() > 5 || !std::ranges::all_of(port, [](unsigned char argChar) { return std::isdigit(argChar); })) {
                return false;
            }
            const auto number = std::stoi(std::string(port));
            if (number < 1 || number > 65535) {
                return false;
            }
        }
        // Path: RFC 3986 path characters and percent escapes; no query, fragment, space or quote.
        constexpr std::string_view pathChars = "/-._~!$&'()*+,;=:@%";
        return std::ranges::all_of(path, [pathChars](unsigned char argChar) {
            return std::isalnum(argChar) || (argChar < 128 && pathChars.find(static_cast<char>(argChar)) != std::string_view::npos);
        });
    }

    bool Config::writeIniValue(std::string_view argSection, std::string_view argKey, std::string_view argValue) {
        std::lock_guard lock(iniLock);
        const auto path = iniPath.empty() ? std::filesystem::path(DEFAULT_INI_PATH) : iniPath;
        // The whole file is read as bytes and split on line feeds, so CRLF line ends and every comment
        // stay exactly as they were; only the one key's line is replaced.
        std::string text;
        {
            std::ifstream in(path, std::ios::binary);
            if (in) {
                std::ostringstream buffer;
                buffer << in.rdbuf();
                text = buffer.str();
            } else if (std::filesystem::exists(path)) {
                spdlog::error("config_write_failed path={} setting={}.{} reason=read_failed", path.string(), argSection, argKey);
                return false;
            }
        }
        std::vector<std::string> lines;
        {
            std::size_t start = 0;
            while (start < text.size()) {
                const auto end = text.find('\n', start);
                if (end == std::string::npos) {
                    lines.push_back(text.substr(start));
                    break;
                }
                lines.push_back(text.substr(start, end - start));
                start = end + 1;
            }
        }
        const bool        crlf = text.find("\r\n") != std::string::npos || text.empty();
        const std::string newLine = std::string(argKey) + "=" + std::string(argValue) + (crlf ? "\r" : "");
        const auto        wantSection = lower(std::string(argSection));
        const auto        wantKey = lower(std::string(argKey));

        std::string section;
        bool        sectionFound = false;
        bool        keyFound = false;
        std::size_t sectionEnd = lines.size();  // index after the last line of the wanted section
        for (std::size_t i = 0; i < lines.size(); ++i) {
            const auto line = trim(lines[i]);
            if (!line.empty() && line.front() == '[' && line.back() == ']') {
                if (section == wantSection) {
                    sectionEnd = i;
                }
                section = lower(trim(line.substr(1, line.size() - 2)));
                if (section == wantSection) {
                    sectionFound = true;
                    sectionEnd = lines.size();
                }
                continue;
            }
            if (section != wantSection || line.empty() || line.front() == ';' || line.front() == '#') {
                continue;
            }
            const auto separator = line.find('=');
            if (separator != std::string::npos && lower(trim(line.substr(0, separator))) == wantKey) {
                // The loader keeps the last copy of a key, so every copy in the section gets the new value.
                const auto indent = lines[i].substr(0, lines[i].find_first_not_of(" \t"));
                lines[i] = indent + newLine;
                keyFound = true;
            }
        }
        if (!keyFound) {
            if (sectionFound) {
                // After the section's last non-blank line, so a blank line before the next section stays.
                auto insertAt = sectionEnd;
                while (insertAt > 0 && trim(lines[insertAt - 1]).empty()) {
                    --insertAt;
                }
                lines.insert(lines.begin() + static_cast<std::ptrdiff_t>(insertAt), newLine);
            } else {
                if (!lines.empty() && !trim(lines.back()).empty()) {
                    lines.push_back(crlf ? "\r" : "");
                }
                lines.push_back("[" + std::string(argSection) + "]" + (crlf ? "\r" : ""));
                lines.push_back(newLine);
            }
        }
        std::string output;
        for (std::size_t i = 0; i < lines.size(); ++i) {
            output += lines[i];
            if (i + 1 < lines.size() || (!text.empty() && text.back() == '\n') || !keyFound) {
                output += '\n';
            }
        }
        // Written in place (not renamed over), so under Mod Organizer 2 the file chim.dll read is the one
        // that changes, wherever the virtual file system keeps it.
        std::ofstream out(path, std::ios::binary | std::ios::trunc);
        if (!out || !(out << output) || !out.flush()) {
            spdlog::error("config_write_failed path={} setting={}.{} reason=write_failed", path.string(), argSection, argKey);
            return false;
        }
        spdlog::info("config_written path={} setting={}.{} value={} added={}", path.string(), argSection, argKey, argValue, !keyFound);
        return true;
    }
    Config& Config::get() {
        // Function-local static: created on first use, before any worker thread exists.
        static Config instance;
        return instance;
    }

    void Config::load(const std::filesystem::path& argPath, bool argVr) {
        // Reads "key=value" lines; ";" and "#" start comments and "[name]" opens a section.
        get().vr = argVr;
        iniPath = argPath;
        {
            // The installer ships no chim.ini: a missing file is written from the built-in default, and
            // the settings a newer CHIM added are added to an existing one, before it is read.
            std::lock_guard lock(iniLock);
            DefaultIni::ensure(argPath);
        }
        std::ifstream file(argPath);
        if (!file) {
            spdlog::warn("config_default reason=file_not_found path={}", argPath.string());
            get().socketUrl = socketUrlFrom(get().apiUrl);
            publishKeys(get());
            return;
        }

        auto&       config = get();
        std::string section;
        std::string line;
        // Reject mouse buttons, and the controller codes of the other edition: gamepad outside VR, VR controllers in VR.
        const auto readKey = [argVr](const std::string& argName, const std::string& argValue, float& argTarget) {
            float code = argTarget;
            number(argName, argValue, 0.0f, static_cast<float>(argVr ? LAST_VR_KEY : LAST_GAMEPAD_KEY), code);
            if (code != std::floor(code) || !validKey(static_cast<std::uint32_t>(code), argVr)) {
                spdlog::warn("config_ignored key={} value={} reason=invalid_key", argName, argValue);
                return;
            }
            argTarget = code;
        };
        // Only whole corner indices have a corresponding position in the views.
        const auto readCorner = [](const std::string& argKey, const std::string& argValue, float& argTarget) {
            float corner = argTarget;
            number(argKey, argValue, 0.0f, 3.0f, corner);
            if (corner != std::floor(corner)) {
                spdlog::warn("config_ignored key={} value={} reason=invalid_corner", argKey, argValue);
                return;
            }
            argTarget = corner;
        };
        // Accept menu labels in hand-edited files and only exact integer menu indices.
        const auto readMode = [](const std::string& argKey, const std::string& argValue, float& argTarget) {
            const auto mode = lower(argValue);
            if (mode == "auto" || mode == "0") {
                argTarget = 0.0f;
            } else if (mode == "manual" || mode == "1") {
                argTarget = 1.0f;
            } else if (mode == "off" || mode == "2") {
                argTarget = 2.0f;
            } else {
                spdlog::warn("config_ignored key={} value={} reason=invalid_mode", argKey, argValue);
            }
        };
        while (std::getline(file, line)) {
            line = trim(line);
            if (line.empty() || line.front() == ';' || line.front() == '#') {
                continue;
            }
            if (line.front() == '[' && line.back() == ']') {
                section = lower(trim(line.substr(1, line.size() - 2)));
                continue;
            }
            const auto separator = line.find('=');
            if (separator == std::string::npos) {
                continue;
            }
            const auto key = lower(trim(line.substr(0, separator)));
            const auto value = trim(line.substr(separator + 1));
            if (section == "log" && key == "level") {
                const auto level = lower(value);
                if (spdlog::level::from_str(level) != spdlog::level::off || level == "off") {
                    config.logLevel = level;
                } else {
                    spdlog::warn("config_ignored key=log.level value={}", value);
                }
            } else if (section == "connection" && key == "apiurl") {
                config.apiUrl = value;
            } else if (section == "connection" && key == "socketurl") {
                config.socketUrl = value;
            } else if (section == "npcs" && key == "humanoids") {
                readMode(key, value, config.npcHumanoids);
            } else if (section == "npcs" && key == "followers") {
                readMode(key, value, config.npcFollowers);
            } else if (section == "npcs" && key == "undead") {
                readMode(key, value, config.npcUndead);
            } else if (section == "npcs" && key == "daedra") {
                readMode(key, value, config.npcDaedra);
            } else if (section == "npcs" && key == "dragons") {
                readMode(key, value, config.npcDragons);
            } else if (section == "npcs" && key == "automatons") {
                readMode(key, value, config.npcAutomatons);
            } else if (section == "npcs" && key == "creatures") {
                readMode(key, value, config.npcCreatures);
            } else if (section == "npcs" && key == "wildlife") {
                readMode(key, value, config.npcWildlife);
            } else if (section == "npcs" && key == "pets") {
                readMode(key, value, config.npcPets);
            } else if (section == "npcs" && key == "children") {
                readMode(key, value, config.npcChildren);
            } else if (section == "npcs" && key == "guards") {
                readMode(key, value, config.npcGuards);
            } else if (section == "npcs" && key == "namedonly") {
                config.npcNamedOnly = flag(value);
            } else if (section == "npcs" && key == "always") {
                config.npcAlways = list(value);
            } else if (section == "npcs" && key == "never") {
                config.npcNever = list(value);
            } else if (section == "npcs" && key == "actorkeywords") {
                config.npcKeywords = list(value);
            } else if (section == "npcs" && key == "races") {
                config.npcRaces = list(value);
            } else if (section == "npcs" && key == "adddistance") {
                number(key, value, "Npcs.AddDistance", config.npcAddDistance);
            } else if (section == "npcs" && key == "namesettleseconds") {
                number(key, value, 0.0f, 300.0f, config.npcNameSettleSeconds);
            } else if (section == "context" && key == "listendistance") {
                number(key, value, "Context.ListenDistance", config.listenDistance);
            } else if (section == "context" && key == "nearbydistance") {
                number(key, value, "Context.NearbyDistance", config.nearbyDistance);
            } else if (section == "context" && key == "locationsettleseconds") {
                number(key, value, 0.0f, 120.0f, config.locationSettleSeconds);
            } else if (section == "context" && key == "vanilladialogue") {
                config.vanillaDialogue = flag(value);
            } else if (section == "context" && key == "gripevents") {
                config.gripEvents = flag(value);
            } else if (section == "dialogue" && key == "playermood") {
                config.playerMood = lower(value);
            } else if (section == "dialogue" && key == "scenesafety") {
                config.sceneSafety = flag(value);
            } else if (section == "dialogue" && key == "backgroundsubtitles") {
                config.backgroundSubtitles = flag(value);
            } else if (section == "audio" && key == "volume") {
                number(key, value, "Audio.Volume", config.audio.volume);
            } else if (section == "audio" && key == "headvoicevolume") {
                number(key, value, "Audio.HeadVoiceVolume", config.audio.headVoiceVolume);
            } else if (section == "audio" && key == "spatial") {
                config.audio.spatial = flag(value);
            } else if (section == "audio" && key == "cameraheading") {
                config.audio.cameraHeading = flag(value);
            } else if (section == "audio" && key == "invertheading") {
                config.audio.invertHeading = flag(value);
            } else if (section == "audio" && key == "distancescaler") {
                number(key, value, 0.0f, 100.0f, config.audio.distanceScaler);
            } else if (section == "audio" && key == "interiorplaybackdropoff") {
                number(key, value, "Audio.InteriorPlaybackDropoff", config.audio.interiorPlaybackDropoff);
            } else if (section == "audio" && key == "exteriorplaybackdropoff") {
                number(key, value, "Audio.ExteriorPlaybackDropoff", config.audio.exteriorPlaybackDropoff);
            } else if (section == "audio" && key == "pausewithmenus") {
                config.audio.pauseWithMenus = flag(value);
            } else if (section == "audio" && key == "duckmusic") {
                config.audio.duckMusic = flag(value);
            } else if (section == "audio" && key == "muffle") {
                config.audio.muffle = flag(value);
            } else if (section == "audio" && key == "preclip") {
                number(key, value, 0.0f, 2.0f, config.audio.preClip);
            } else if (section == "audio" && key == "postclip") {
                number(key, value, 0.0f, 2.0f, config.audio.postClip);
            } else if (section == "audio" && key == "vanillavoicerestoreseconds") {
                number(key, value, 0.0f, 120.0f, config.audio.vanillaVoiceRestoreSeconds);
            } else if (section == "audio" && key == "headtrackingreleaseseconds") {
                number(key, value, 0.0f, 120.0f, config.audio.headTrackingReleaseSeconds);
            } else if (section == "audio" && key == "mouthbusywaitseconds") {
                number(key, value, 0.0f, 120.0f, config.audio.mouthBusyWaitSeconds);
            } else if (section == "vr" && key == "haptics") {
                config.vrHaptics = flag(value);
            } else if (section == "vr" && key == "strength") {
                number(key, value, "VR.Strength", config.vrStrength);
            } else if (section == "vr" && key == "haptichand") {
                number(key, value, "VR.HapticHand", config.vrHapticHand);
            } else if (section == "vr" && key == "lefthanded") {
                config.vrLeftHanded = flag(value);
            } else if (section == "vr" && key == "showtarget") {
                config.vrShowTarget = flag(value);
            } else if (section == "vr" && key == "wristhand") {
                number(key, value, "VR.WristHand", config.vrWristHand);
            } else if (section == "vr" && key == "wristmode") {
                number(key, value, "VR.WristMode", config.vrWristMode);
            } else if (section == "vr" && key == "captionlimit") {
                number(key, value, "VR.CaptionLimit", config.vrCaptionLimit);
            } else if (section == "vr" && key == "captionarrows") {
                config.vrCaptionArrows = flag(value);
            } else if (section == "vr" && key == "captionnames") {
                config.vrCaptionNames = flag(value);
            } else if (section == "vr" && key == "directional") {
                config.vrDirectional = flag(value);
            } else if (section == "vr" && key == "targetmode") {
                number(key, value, "VR.TargetMode", config.vrTargetMode);
            } else if (section == "vr" && key == "headgestures") {
                config.vrHeadGestures = flag(value);
            } else if (section == "vr" && key == "wave") {
                config.vrWave = flag(value);
            } else if (section == "vr" && key == "gestures") {
                config.vrGestures = flag(value);
            } else if (argVr && section == "vr" && key == "cancelreplykey") {
                readKey(key, value, config.cancelReplyKey);
            } else if (section == "vr" && key == "backgroundkeyboard") {
                config.vrBackgroundKeyboard = argVr && flag(value);
            } else if (section == "vr" && key == "menuchord") {
                config.vrMenuChord = argVr && flag(value);
            } else if (section == "vr" && key == "chatchord") {
                config.vrChatChord = argVr && flag(value);
            } else if (section == "vr" && key == "utilitieschord") {
                config.vrUtilitiesChord = argVr && flag(value);
            } else if (section == "vr" && key == "placeatgaze") {
                config.vrPlaceAtGaze = argVr && flag(value);
            } else if (section == "vr" && key == "paneldistance") {
                number(key, value, 0.6F, 3.0F, config.vrPanelDistance);
            } else if (section == "vr" && key == "paneloffset") {
                number(key, value, -0.5F, 0.5F, config.vrPanelOffset);
            } else if (section == "vr" && key == "panelscale") {
                number(key, value, 0.5F, 1.5F, config.vrPanelScale);
            } else if (section == "npcs" && key == "activatekey") {
                readKey(key, value, config.npcActivateKey);
            } else if (section == "npcs" && key == "resetkey") {
                readKey(key, value, config.npcResetKey);
            } else if (section == "npcs" && key == "editkey") {
                readKey(key, value, config.npcEditKey);
            } else if (section == "inventory" && key == "grabkey") {
                readKey(key, value, config.inventoryGrabKey);
            } else if (section == "chat" && key == "togglekey") {
                readKey(key, value, config.chatToggleKey);
            } else if (section == "chat" && key == "showrecentcontext") {
                config.chatShowRecentContext = flag(value);
            } else if (section == "chat" && key == "contextcorner") {
                readCorner(key, value, config.contextCorner);
            } else if (section == "menu" && key == "infohudcorner") {
                readCorner(key, value, config.infoHudCorner);
            } else if (section == "menu" && key == "uiscale") {
                number(key, value, "Menu.UiScale", config.menuUiScale);
            } else if (section == "chat" && key == "contextkey") {
                readKey(key, value, config.chatContextKey);
            } else if (section == "menu" && key == "showinfohud") {
                config.menuShowInfoHud = flag(value);
            } else if (section == "menu" && key == "togglekey") {
                readKey(key, value, config.menuToggleKey);
            } else if (section == "utilities" && key == "togglekey") {
                readKey(key, value, config.utilitiesToggleKey);
            } else if (section == "utilities" && key == "autosynclocations") {
                config.utilitiesAutoSyncLocations = flag(value);
            } else if (section == "utilities" && key == "autosyncfactions") {
                config.utilitiesAutoSyncFactions = flag(value);
            } else if (section == "utilities" && key == "autoinitialize") {
                config.utilitiesAutoInitialize = flag(value);
            } else if (section == "soulgaze" && key == "key") {
                readKey(key, value, config.soulgazeKey);
            } else if (section == "soulgaze" && key == "gestures") {
                config.soulgazeGestures = flag(value);
            } else if (section == "perception" && key == "enabled") {
                config.perceptionEnabled = flag(value);
            } else if (section == "perception" && key == "fovdegrees") {
                number(key, value, 30.0f, 170.0f, config.perceptionFovDegrees);
            } else if (section == "perception" && key == "interiorrange") {
                number(key, value, 256.0f, 8192.0f, config.perceptionInteriorRange);
            } else if (section == "perception" && key == "exteriorrange") {
                number(key, value, 256.0f, 8192.0f, config.perceptionExteriorRange);
            } else if (section == "interact" && key == "key") {
                readKey(key, value, config.interactKey);
            } else if (section == "vision" && key == "background") {
                config.visionBackground = flag(value);
            } else if (section == "vision" && key == "usesoulgaze") {
                config.visionUseSoulGaze = flag(value);
            } else if (section == "vision" && key == "autoportraits") {
                config.visionAutoPortraits = flag(value);
            } else if (section == "voice" && key == "pushtotalkkey") {
                readKey(key, value, config.voice.pushToTalkKey);
            } else if (section == "voice" && key == "streampushtotalk") {
                config.voice.streamPushToTalk = flag(value);
            } else if (section == "voice" && key == "maxseconds") {
                number(key, value, "Voice.MaxSeconds", config.voice.maxSeconds);
            } else if (section == "voice" && key == "openmickey") {
                readKey(key, value, config.voice.openMicKey);
            } else if (section == "voice" && key == "microphonedeviceid") {
                config.voice.microphoneDeviceId = value;
            } else if (section == "seat" && key == "searchradius") {
                number(key, value, "Seat.SearchRadius", config.seat.searchRadius);
            } else if (section == "seat" && key == "maxheightdifference") {
                number(key, value, 0.0f, 4096.0f, config.seat.maxHeightDifference);
            } else if (section == "seat" && key == "durationgamehours") {
                number(key, value, "Seat.DurationGameHours", config.seat.durationGameHours);
            } else if (section == "seat" && key == "leavedistance") {
                number(key, value, 500.0f, 100000.0f, config.seat.leaveDistance);
            } else if (section == "seat" && key == "maxattempts") {
                number(key, value, 1.0f, 10.0f, config.seat.maxAttempts);
            } else if (section == "seat" && key == "noprogressseconds") {
                number(key, value, 1.0f, 60.0f, config.seat.noProgressSeconds);
            } else if (section == "seat" && key == "maxwalkseconds") {
                number(key, value, 5.0f, 300.0f, config.seat.maxWalkSeconds);
            } else if (section == "seat" && key == "groundfallback") {
                config.seat.groundFallback = flag(value);
            } else if (section == "seat" && key == "respectownership") {
                config.seat.respectOwnership = flag(value);
            } else if (section == "seat" && key == "excludekeywords") {
                config.seat.excludeKeywords = list(value);
            } else if (section == "quests" && key == "vanilladialoguerunmethod") {
                const auto method = lower(value);
                if (method == "fragment" || method == "say") {
                    config.quests.vanillaDialogueRunMethod = method;
                } else {
                    spdlog::warn("config_ignored key=quests.vanilladialoguerunmethod value={}", value);
                }
            } else if (section == "quests" && key == "vanilladialoguemaxdistance") {
                number(key, value, 64.0f, 100000.0f, config.quests.vanillaDialogueMaxDistance);
            } else if (section == "questmilestones" && key == "readjournalentry") {
                config.questMilestones.readJournalEntry = flag(value);
            } else if (section == "lipsync" && key == "resolution") {
                number(key, value, 100.0f, 100000.0f, config.lipSync.resolutionMicroseconds);
            } else if (section == "lipsync" && key == "intensity") {
                number(key, value, "LipSync.Intensity", config.lipSync.intensity);
            } else if (section == "lipsync" && key == "betterfacialanimations") {
                config.lipSync.betterFacialAnimations = flag(value);
            } else if (section == "lipsync" && key == "dcmfemotions") {
                config.lipSync.dcmfEmotions = flag(value);
            } else if (section == "lipsync" && key == "expressionholdseconds") {
                number(key, value, 0.0f, 60.0f, config.lipSync.expressionHoldSeconds);
            } else if (section == "dev" && key == "testinputfolder") {
                config.devTestInputFolder = value;
            }
        }
        if (config.socketUrl.empty()) {
            config.socketUrl = socketUrlFrom(config.apiUrl);
        }
        // The log level applies from here on; lines at that level are flushed too, so a crash keeps them.
        if (auto logger = spdlog::default_logger()) {
            const auto level = spdlog::level::from_str(config.logLevel);
            logger->set_level(level);
            logger->flush_on(std::min(level, spdlog::level::info));
            spdlog::info("config_log level={}", config.logLevel);
        }
        // One key cannot both open the chat or the Utilities window (or activate or reset an NPC) and record speech; push-to-talk gives way.
        const auto talkKey = config.voice.pushToTalkKey;
        if (talkKey != 0.0f && (talkKey == config.chatToggleKey || talkKey == config.utilitiesToggleKey || talkKey == config.npcActivateKey ||
                                   talkKey == config.npcResetKey)) {
            spdlog::error("config_ignored key=pushtotalkkey value={} reason=same_as_chat_utilities_or_activate_key", talkKey);
            config.voice.pushToTalkKey = 0.0f;
        }
        // The reset key gives way to the chat, Utilities and activate keys, which came first.
        const auto resetKey = config.npcResetKey;
        if (resetKey != 0.0f && (resetKey == config.chatToggleKey || resetKey == config.utilitiesToggleKey || resetKey == config.npcActivateKey)) {
            spdlog::warn("config_ignored key=npcs.resetkey value={} reason=key_conflict", resetKey);
            config.npcResetKey = 0.0f;
        }
        const auto visionKey = static_cast<std::uint32_t>(config.soulgazeKey);
        if (visionKey != 0 && (visionKey == static_cast<std::uint32_t>(config.chatToggleKey) ||
                visionKey == static_cast<std::uint32_t>(config.utilitiesToggleKey) ||
                visionKey == static_cast<std::uint32_t>(config.npcActivateKey) ||
                visionKey == static_cast<std::uint32_t>(config.npcResetKey) ||
                visionKey == static_cast<std::uint32_t>(config.voice.pushToTalkKey))) {
            spdlog::warn("config_ignored key=soulgaze.key reason=key_conflict");
            config.soulgazeKey = 0.0f;
        }
        // The menu and Recent Context keys came last, so they give way to every
        // earlier key, and the Recent Context key also to the menu key.
        const auto takenBefore = [&config](std::uint32_t argKey) {
            return argKey == static_cast<std::uint32_t>(config.chatToggleKey) || argKey == static_cast<std::uint32_t>(config.utilitiesToggleKey) ||
                argKey == static_cast<std::uint32_t>(config.npcActivateKey) || argKey == static_cast<std::uint32_t>(config.npcResetKey) ||
                argKey == static_cast<std::uint32_t>(config.voice.pushToTalkKey) ||
                argKey == static_cast<std::uint32_t>(config.soulgazeKey);
        };
        const auto menuKey = static_cast<std::uint32_t>(config.menuToggleKey);
        if (menuKey != 0 && takenBefore(menuKey)) {
            spdlog::warn("config_ignored key=menu.togglekey value={} reason=key_conflict", menuKey);
            config.menuToggleKey = 0.0f;
        }
        const auto contextKey = static_cast<std::uint32_t>(config.chatContextKey);
        if (contextKey != 0 && (takenBefore(contextKey) || contextKey == static_cast<std::uint32_t>(config.menuToggleKey))) {
            spdlog::warn("config_ignored key=chat.contextkey value={} reason=key_conflict", contextKey);
            config.chatContextKey = 0.0f;
        }
        // The open mic key came last of all, so it gives way to every other key.
        const auto openMicKey = static_cast<std::uint32_t>(config.voice.openMicKey);
        if (openMicKey != 0 && (takenBefore(openMicKey) || openMicKey == static_cast<std::uint32_t>(config.menuToggleKey) ||
                                   openMicKey == static_cast<std::uint32_t>(config.chatContextKey))) {
            spdlog::warn("config_ignored key=voice.openmickey value={} reason=key_conflict", openMicKey);
            config.voice.openMicKey = 0.0f;
        }
        // The Interact key came last of all, after the open mic key, so it gives way to every other key.
        const auto interactKey = static_cast<std::uint32_t>(config.interactKey);
        if (interactKey != 0 && (takenBefore(interactKey) || interactKey == static_cast<std::uint32_t>(config.menuToggleKey) ||
                                    interactKey == static_cast<std::uint32_t>(config.chatContextKey) ||
                                    interactKey == static_cast<std::uint32_t>(config.voice.openMicKey))) {
            spdlog::warn("config_ignored key=interact.key value={} reason=key_conflict", interactKey);
            config.interactKey = 0.0f;
        }
        // The NPC editor key came after the Interact key, so it gives way to every other key.
        const auto editKey = static_cast<std::uint32_t>(config.npcEditKey);
        if (editKey != 0 && (takenBefore(editKey) || editKey == static_cast<std::uint32_t>(config.menuToggleKey) ||
                                editKey == static_cast<std::uint32_t>(config.chatContextKey) ||
                                editKey == static_cast<std::uint32_t>(config.voice.openMicKey) ||
                                editKey == static_cast<std::uint32_t>(config.interactKey))) {
            spdlog::warn("config_ignored key=npcs.editkey value={} reason=key_conflict", editKey);
            config.npcEditKey = 0.0f;
        }
        // The keys in use start as the checked startup values; the MCM may change them from here on.
        for (const auto& spec : HOTKEYS) {
            if (spec.key != Hotkey::CancelReply && startupKey(config, spec.key) == config.cancelReplyKey) {
                config.cancelReplyKey = 0;
            }
        }
        publishKeys(config);
        liveBackgroundSubtitles.store(config.backgroundSubtitles);
        spdlog::info("config_loaded path={} api_transport={} socket_transport={} npc_keywords={} npc_races={} npc_add_distance={} npc_name_settle_seconds={} "
                     "listen_distance={} nearby_distance={} location_settle_seconds={}",
            argPath.string(), Log::transport(config.apiUrl), Log::transport(config.socketUrl), fmt::join(config.npcKeywords, ","),
            fmt::join(config.npcRaces, ","), config.npcAddDistance,
            config.npcNameSettleSeconds, config.listenDistance, config.nearbyDistance, config.locationSettleSeconds);
        spdlog::info("config_audio volume={} head_voice_volume={} spatial={} camera_heading={} invert_heading={} distance_scaler={} pause_with_menus={} "
                     "pre_clip={} post_clip={} vanilla_voice_restore_seconds={} head_tracking_release_seconds={} mouth_busy_wait_seconds={} "
                     "lip_resolution_us={} lip_intensity={} interior_dropoff={} exterior_dropoff={}",
            config.audio.volume, config.audio.headVoiceVolume, config.audio.spatial, config.audio.cameraHeading, config.audio.invertHeading,
            config.audio.distanceScaler, config.audio.pauseWithMenus, config.audio.preClip, config.audio.postClip,
            config.audio.vanillaVoiceRestoreSeconds, config.audio.headTrackingReleaseSeconds, config.audio.mouthBusyWaitSeconds, config.lipSync.resolutionMicroseconds,
            config.lipSync.intensity, config.audio.interiorPlaybackDropoff, config.audio.exteriorPlaybackDropoff);
        spdlog::info("config_voice push_to_talk_key={} max_seconds={} microphone={} open_mic_key={}", config.voice.pushToTalkKey, config.voice.maxSeconds,
            config.voice.microphoneDeviceId.empty() ? "default" : "configured", config.voice.openMicKey);
        spdlog::info("config_vision background={} use_soulgaze={} soulgaze_key={} soulgaze_gestures={}", config.visionBackground,
            config.visionUseSoulGaze, config.soulgazeKey, config.soulgazeGestures);
        spdlog::info("config_dialogue player_mood={} scene_safety={} background_subtitles={}", config.playerMood, config.sceneSafety,
            config.backgroundSubtitles);
        spdlog::info("config_quests run_method={} max_distance={}", config.quests.vanillaDialogueRunMethod, config.quests.vanillaDialogueMaxDistance);
        spdlog::info("config_quest_milestones read_journal_entry={}", config.questMilestones.readJournalEntry);
        spdlog::info("config_inventory grab_key={}", config.inventoryGrabKey);
    }

    bool Config::backgroundSubtitlesEnabled() {
        // Read atomically so MCM changes apply immediately without restarting the game.
        return liveBackgroundSubtitles.load();
    }

    void Config::setBackgroundSubtitlesEnabled(bool argEnabled) {
        // Published immediately after the MCM writes chim.ini; the startup Config copy stays immutable.
        liveBackgroundSubtitles.store(argEnabled);
    }

    void Config::number(const std::string& argKey, const std::string& argValue, float argMin, float argMax, float& argTarget) {
        // A value that is not a number, or is outside [argMin, argMax], keeps the default and is logged.
        try {
            const auto parsed = std::stof(argValue);
            if (parsed >= argMin && parsed <= argMax) {
                argTarget = parsed;
                return;
            }
        } catch (const std::exception&) {
        }
        spdlog::warn("config_ignored key={} value={} allowed={}..{}", argKey, argValue, argMin, argMax);
    }

    void Config::number(const std::string& argKey, const std::string& argValue, std::string_view argName, float& argTarget) {
        const auto* setting = numberSetting(argName);
        number(argKey, argValue, setting->min, setting->max, argTarget);
    }

    std::string Config::socketUrlFrom(std::string argApiUrl) {
        // Trailing slashes and an /api/v1 suffix are dropped before /ws is added.
        while (!argApiUrl.empty() && argApiUrl.back() == '/') {
            argApiUrl.pop_back();
        }
        constexpr std::string_view apiSuffix = "/api/v1";
        if (argApiUrl.ends_with(apiSuffix)) {
            argApiUrl.resize(argApiUrl.size() - apiSuffix.size());
        }
        return argApiUrl + "/ws";
    }

    bool Config::flag(const std::string& argValue) {
        // 1, true, yes and on (any case) are true; everything else is false.
        const auto text = lower(argValue);
        return text == "1" || text == "true" || text == "yes" || text == "on";
    }

    std::string Config::trim(const std::string& argText) {
        // Only ASCII whitespace is trimmed; the file is expected to be plain ASCII or UTF-8.
        const auto first = argText.find_first_not_of(" \t\r\n");
        if (first == std::string::npos) {
            return {};
        }
        const auto last = argText.find_last_not_of(" \t\r\n");
        return argText.substr(first, last - first + 1);
    }

    std::vector<std::string> Config::list(const std::string& argText) {
        // Splits on commas, trims each item and drops empty ones, so "a, b,," gives {"a", "b"}.
        std::vector<std::string> items;
        std::size_t              start = 0;
        while (start <= argText.size()) {
            const auto end = (std::min)(argText.find(',', start), argText.size());
            if (auto item = trim(argText.substr(start, end - start)); !item.empty()) {
                items.push_back(std::move(item));
            }
            start = end + 1;
        }
        return items;
    }

    std::string Config::lower(std::string argText) {
        // unsigned char cast avoids undefined behaviour for bytes above 127.
        std::transform(argText.begin(), argText.end(), argText.begin(), [](unsigned char argChar) { return static_cast<char>(std::tolower(argChar)); });
        return argText;
    }
}
