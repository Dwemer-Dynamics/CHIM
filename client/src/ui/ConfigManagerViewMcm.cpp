// Handle the CHIM MCM tab through the same Papyrus natives as the in-game menu.

#include "ui/ConfigManagerView.h"
#include "ui/ConfigManagerViewInternal.h"

#include "core/Config.h"
#include "core/Text.h"
#include "skyrim/Papyrus.h"

#include <algorithm>
#include <array>
#include <string_view>
#include <utility>

namespace chim {
    using namespace configView;

    namespace {
        // The settings of CHIM's MCM page (CHIM_MCMConfig.psc) the CHIM MCM tab shows, by kind. Only
        // these names are passed to the CHIM_Functions natives, which check them against their own lists.
        constexpr std::array<std::string_view, 10> MCM_KEYS = {"Menu.ToggleKey", "Chat.ToggleKey", "Chat.ContextKey",
            "Voice.PushToTalkKey", "Voice.OpenMicKey", "Soulgaze.Key", "Npcs.ActivateKey", "Npcs.ResetKey",
            "Interact.Key", "Npcs.EditKey"};
        constexpr std::array<std::string_view, 13> MCM_FLAGS = {"Audio.DuckMusic", "Audio.Muffle", "Npcs.NamedOnly", "Soulgaze.Gestures", "Audio.Spatial", "Audio.PauseWithMenus",
            "LipSync.BetterFacialAnimations", "LipSync.DCMFEmotions", "Chat.ShowRecentContext", "Menu.ShowInfoHud", "Perception.Enabled",
            "Dialogue.SceneSafety", "Dialogue.BackgroundSubtitles"};
        constexpr std::array<std::string_view, 23> MCM_NUMBERS = {
            "Npcs.Humanoids", "Npcs.Followers", "Npcs.Undead", "Npcs.Daedra", "Npcs.Dragons", "Npcs.Automatons",
            "Npcs.Creatures", "Npcs.Wildlife", "Npcs.Pets", "Npcs.Children", "Npcs.Guards",
            "Audio.Volume", "Audio.HeadVoiceVolume", "Voice.MaxSeconds",
            "Audio.InteriorPlaybackDropoff", "Audio.ExteriorPlaybackDropoff",
            "LipSync.Intensity", "Npcs.AddDistance", "Context.ListenDistance", "Context.NearbyDistance",
            "Seat.SearchRadius", "Seat.DurationGameHours", "Menu.UiScale"};
        constexpr std::array<std::string_view, 2> MCM_TEXTS = {"Connection.ApiUrl", "Connection.SocketUrl"};
        // Only keyboard codes are queried against the keyboard control map. VR buttons use their MCM codes.
        constexpr std::int64_t MAX_KEYBOARD_CODE = 255;
        constexpr std::size_t  MAX_MCM_TEXT_LENGTH = 512;

        // True when argSetting is one of argNames, written exactly as listed.
        template <std::size_t N>
        bool isMcmSetting(const std::array<std::string_view, N>& argNames, const std::string& argSetting) {
            return std::ranges::find(argNames, std::string_view(argSetting)) != argNames.end();
        }
    }

    void ConfigManagerView::mcmCommand(const nlohmann::json& argCommand, bool argCurrent) {
        // Game thread, where setConfigKey and the faction export must run. The page names a setting
        // of the MCM page and a value of its kind; the native then checks the value as it does for
        // the MCM and returns the same code, which the page turns into the MCM's messages.
        const auto serial = LoadEpoch::parseToken(textOf(argCommand, "write"));
        if (serial <= mcmWrite) {
            return;
        }
        mcmWrite = serial;
        const auto  op = textOf(argCommand, "op");
        const auto  setting = textOf(argCommand, "setting");
        const auto& value = member(argCommand, "value");
        const auto  keyCode = wholeNumber(value);
        const char* outcome = "done";
        std::int32_t code = 0;
        if (op == "read" || op == "factionProgress") {
            // Reads change nothing; the values below are the answer.
        } else if (!argCurrent) {
            outcome = "not_sent";
        } else if (op == "setKey" && isMcmSetting(MCM_KEYS, setting) && keyCode && *keyCode >= 0 && *keyCode <= Config::LAST_VR_KEY &&
                   Config::validKey(static_cast<std::uint32_t>(*keyCode), Config::get().vr)) {
            code = Papyrus::setConfigKey(nullptr, setting, static_cast<std::int32_t>(*keyCode));
        } else if (op == "setFlag" && isMcmSetting(MCM_FLAGS, setting) && value.is_boolean()) {
            code = Papyrus::setConfigFlag(nullptr, setting, value.get<bool>()) ? 1 : 0;
        } else if (op == "setNumber" && isMcmSetting(MCM_NUMBERS, setting) && value.is_number()) {
            code = Papyrus::setConfigNumber(nullptr, setting, value.get<float>());
        } else if (op == "setText" && isMcmSetting(MCM_TEXTS, setting) && value.is_string() &&
                   value.get_ref<const std::string&>().size() <= MAX_MCM_TEXT_LENGTH) {
            code = Papyrus::setConfigText(nullptr, setting, value.get<std::string>());
        } else if (op == "factionStart") {
            // The MCM's Send All Factions: the export runs on its own; the page only follows its progress.
            Papyrus::startFactionExport(nullptr);
        } else {
            outcome = "invalid";
        }
        if (!prisma || !view || !compatible || generation != latestGeneration.load()) {
            return;
        }
        const auto result = Json{{"opening", std::to_string(opening)}, {"write", std::to_string(serial)}, {"op", op},
            {"setting", Text::limit(setting, MAX_LABEL_LENGTH)}, {"outcome", outcome}, {"code", code}, {"values", mcmValues()}}
                                .dump(-1, ' ', false, Json::error_handler_t::replace);
        sendToPage(MCM_RESULT_FUNCTION, result.c_str());
    }

    nlohmann::json ConfigManagerView::mcmValues() {
        // The MCM's own getters: a setting saved this session for the next start shows its saved value.
        Json values = {{"keys", Json::object()}, {"flags", Json::object()}, {"numbers", Json::object()}, {"texts", Json::object()}};
        for (const auto name : MCM_KEYS) {
            const std::string setting(name);
            values["keys"][setting] = {{"value", static_cast<std::int64_t>(Papyrus::getConfigNumber(nullptr, setting))},
                {"default", Papyrus::getConfigKeyDefault(nullptr, setting)}};
        }
        for (const auto name : MCM_FLAGS) {
            const std::string setting(name);
            values["flags"][setting] = {{"value", Papyrus::getConfigFlag(nullptr, setting)}, {"default", Papyrus::getConfigFlagDefault(nullptr, setting)}};
        }
        for (const auto name : MCM_NUMBERS) {
            const std::string setting(name);
            values["numbers"][setting] = {{"value", Papyrus::getConfigNumber(nullptr, setting)},
                {"default", Papyrus::getConfigNumberDefault(nullptr, setting)}};
        }
        for (const auto name : MCM_TEXTS) {
            const std::string setting(name);
            values["texts"][setting] = {{"value", Text::limit(Papyrus::getConfigText(nullptr, setting), MAX_MCM_TEXT_LENGTH)},
                {"default", Text::limit(Papyrus::getConfigTextDefault(nullptr, setting), MAX_MCM_TEXT_LENGTH)}};
        }
        // Keyboard keys the game's own controls use, by code, so the page asks before taking one, as
        // SkyUI's key dialog does.
        auto controls = Json::object();
        if (const auto* controlMap = RE::ControlMap::GetSingleton()) {
            for (std::uint32_t keyCode = 1; keyCode <= static_cast<std::uint32_t>(MAX_KEYBOARD_CODE); ++keyCode) {
                const auto control = controlMap->GetUserEventName(keyCode, RE::INPUT_DEVICE::kKeyboard);
                if (!control.empty()) {
                    controls[std::to_string(keyCode)] = Text::limit(std::string(control), MAX_LABEL_LENGTH);
                }
            }
        }
        values["controls"] = std::move(controls);
        values["status"] = {{"version", Text::limit(Papyrus::getChimVersion(nullptr), MAX_LABEL_LENGTH)},
            {"connected", Papyrus::isServerConnected(nullptr)}, {"prisma", Papyrus::isDependencyLoaded(nullptr, "PrismaUI")},
            {"betterFacialAnimations", Papyrus::isDependencyLoaded(nullptr, "BetterFacialAnimations")},
            {"dcmf", Papyrus::isDependencyLoaded(nullptr, "DCMF")}};
        values["faction"] = Papyrus::getFactionExportProgress(nullptr);
        values["factionMessage"] = Text::limit(Papyrus::getFactionExportMessage(nullptr), MAX_TEXT_LENGTH);
        return values;
    }
}
