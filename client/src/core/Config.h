// Plugin settings read once at startup from Data/SKSE/Plugins/chim.ini. CHIM's keys can also be
// changed while the game runs (the MCM): the live key codes are kept apart from the settings below.
// The MCM saves its other changes to chim.ini for the next start; the settings below are not changed.

#pragma once

#include <array>
#include <atomic>
#include <cstdint>
#include <filesystem>
#include <initializer_list>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    // Every CHIM key that the MCM can change while the game runs. Config::key gives its live code.
    enum class Hotkey : std::size_t {
        ChatToggle,       // [Chat] ToggleKey
        ChatContext,      // [Chat] ContextKey
        MenuToggle,       // [Menu] ToggleKey
        UtilitiesToggle,  // [Utilities] ToggleKey
        NpcActivate,      // [Npcs] ActivateKey
        NpcReset,         // [Npcs] ResetKey
        PushToTalk,       // [Voice] PushToTalkKey
        OpenMic,          // [Voice] OpenMicKey
        Soulgaze,         // [Soulgaze] Key
        Interact,         // [Interact] Key
        CancelReply,
        NpcEdit,          // [Npcs] EditKey
        Count
    };

    // Settings shared by the whole plugin. Loaded on the main thread during plugin load, before any
    // worker starts, and never written afterwards, so any thread may read it. The key fields below
    // hold the values chim.ini gave at startup; the keys in use, which the MCM may change, are read
    // with Config::key.
    class Config {
    public:
        // Relative to the Skyrim folder, which is the game's working directory.
        static constexpr auto DEFAULT_INI_PATH = "Data/SKSE/Plugins/chim.ini";
        static constexpr auto DEFAULT_API_URL = "http://127.0.0.1:8100/chim";
        static constexpr float DEFAULT_LISTEN_DISTANCE = 2048.0f;
        static constexpr float DEFAULT_NEARBY_DISTANCE = 8192.0f;
        static constexpr float DEFAULT_NPC_ADD_DISTANCE = 4096.0f;
        static constexpr float DEFAULT_NPC_NAME_SETTLE_SECONDS = 10.0f;
        static constexpr float DEFAULT_LOCATION_SETTLE_SECONDS = 5.0f;
        // Longest push-to-talk recording, in seconds; the server's speech route accepts up to the same.
        static constexpr float MAX_VOICE_SECONDS = 30.0f;

        // [Log] Level: lowest level written to chim.log (trace, debug, info, warn, error). Every
        // written line is flushed at once, so a crash keeps it.
        std::string logLevel = "info";
        // [Connection] ApiUrl: HTTP base of the server, as http://host[:port][/path].
        std::string apiUrl = DEFAULT_API_URL;
        // [Connection] SocketUrl: WebSocket the server pushes messages through. When not set, it is
        // ApiUrl + "/ws" (a trailing /api/v1 removed first), as the server publishes it.
        std::string socketUrl;
        // Numeric menu indices in increasing order of restriction: Auto, Manual, Off.
        float npcHumanoids = 0.0f;
        float npcFollowers = 0.0f;
        float npcUndead = 2.0f;
        float npcDaedra = 2.0f;
        float npcDragons = 2.0f;
        float npcAutomatons = 2.0f;
        float npcCreatures = 2.0f;
        float npcWildlife = 2.0f;
        float npcPets = 1.0f;
        float npcChildren = 1.0f;
        float npcGuards = 0.0f;
        bool npcNamedOnly = false;
        std::vector<std::string> npcAlways;
        std::vector<std::string> npcNever;
        // Legacy keyword additions. ActorTypeNPC follows the Humanoids mode.
        std::vector<std::string> npcKeywords = {"ActorTypeNPC"};
        // [Npcs] Races: race editor IDs registered as well, for example DraugrRace.
        std::vector<std::string> npcRaces;
        // [Npcs] AddDistance: an NPC loaded farther than this from the player (game units) is not
        // registered until it comes within it. 0 registers every loaded NPC at once.
        float npcAddDistance = DEFAULT_NPC_ADD_DISTANCE;
        // [Npcs] NameSettleSeconds: a loaded NPC is registered only once its display name has not
        // changed for this long (RealNames Extended renames generic NPCs after they load). 0 = no wait.
        float npcNameSettleSeconds = DEFAULT_NPC_NAME_SETTLE_SECONDS;
        // [Context] ListenDistance: how far NPCs hear a line or notice an event, from its speaker or actor
        // (game units, about 70 per metre); ambient dialogue farther than this from the player is not reported.
        float listenDistance = DEFAULT_LISTEN_DISTANCE;
        // [Context] NearbyDistance: loaded actors within this distance of the player (game units) are
        // listed in a player line's actors.nearby, so the line can name them, such as a giant to attack.
        float nearbyDistance = DEFAULT_NEARBY_DISTANCE;
        // [Context] LocationSettleSeconds: a new player location is reported only after the player has
        // stayed in it this long, so walking along a border does not report it over and over. 0 = at once.
        float locationSettleSeconds = DEFAULT_LOCATION_SETTLE_SECONDS;
        // [Context] VanillaDialogue: whether vanilla dialogue-menu conversations and nearby ambient NPC chatter are
        // added to AI context. It is only the starting value: the chat's Vanilla Dialogue switch changes it for the
        // game being played, and each save keeps its own choice (VanillaDialogue).
        bool vanillaDialogue = true;
        // [Context] GripEvents: whether the GRIP mod's grabs, touches, leading, pins and the NPC's mood about them are
        // added to AI context. Nothing arrives when GRIP is not installed.
        bool gripEvents = true;

        // SKSE numbers the gamepad buttons after the keyboard and mouse. Only flat Skyrim accepts them as CHIM keys.
        static constexpr std::uint32_t FIRST_GAMEPAD_KEY = 266;
        static constexpr std::uint32_t LAST_GAMEPAD_KEY = 281;
        // VR controller buttons use six consecutive 64-button blocks after the keyboard, mouse and gamepad.
        static constexpr std::uint32_t FIRST_VR_KEY = 282;
        static constexpr std::uint32_t LAST_VR_KEY = FIRST_VR_KEY + 6 * 64 - 1;
        bool vr = false;
        bool vrHaptics = true;
        float vrStrength = 50.0f;
        float vrHapticHand = 0.0f;
        bool vrLeftHanded = false;
        bool vrShowTarget = true;
        float vrWristHand = 0.0f;
        float vrWristMode = 0.0f;
        float vrCaptionLimit = 4.0f;
        bool vrCaptionArrows = true;
        bool vrCaptionNames = true;
        bool vrDirectional = false;
        float vrTargetMode = 0.0f;
        bool vrGestures = true;
        bool vrHeadGestures = false;
        bool vrWave = false;
        float cancelReplyKey = 0.0f;
        bool vrBackgroundKeyboard = false;
        bool vrMenuChord = false;
        bool vrChatChord = false;
        bool vrUtilitiesChord = false;
        bool vrPlaceAtGaze = false;
        float vrPanelDistance = 1.2F;
        float vrPanelOffset = 0.0F;
        float vrPanelScale = 1.0F;

        // [Chat] ToggleKey: DirectInput code of the key that opens the chat (79 = Numpad 1; 0 = no key, the default).
        float chatToggleKey = 0.0f;
        // [Chat] ShowRecentContext: whether the passive Recent Context viewer is shown when the game starts.
        // Hidden by default; the CHIM menu switch and [Chat] ContextKey still show or hide it until the game is closed.
        bool chatShowRecentContext = false;
        // [Chat] ContextKey: shows or hides the passive Recent Context viewer during play, like the CHIM menu
        // switch (0 = no key).
        float chatContextKey = 0.0f;
        // [Menu] ToggleKey: opens or closes the CHIM menu during play (0 = no key; the chat and Utilities
        // titles still open it).
        float menuToggleKey = 0.0f;
        // [Menu] ShowInfoHud: whether the passive Info HUD (target, server link, voice, open mic, LLM mode and
        // profile) is shown when a game is loaded. Off by default; the CHIM menu switch still turns it on or off
        // until the game is closed.
        bool menuShowInfoHud = false;
        // Corner indices in reading order, starting at zero in the top left.
        float contextCorner = 2.0f;
        float infoHudCorner = 1.0f;
        // [Menu] UiScale: percent (100-200) applied on top of the automatic size for the screen resolution, so
        // every CHIM window can be made bigger. Flatscreen only; VR panels use [VR] PanelScale.
        float menuUiScale = 100.0f;
        // [Utilities] ToggleKey: opens the Utilities window, such as the voice export (80 = Numpad 2; 0 = no key, the default).
        float utilitiesToggleKey = 0.0f;
        // [Utilities] AutoSyncLocations: after a load, runs the location export when the server says its catalog
        // needs it (empty, never fully exported or the load order changed). The Send locations button works either way.
        bool utilitiesAutoSyncLocations = true;
        // [Utilities] AutoSyncFactions: after a load, runs Send All Factions when the server says its faction catalog
        // needs it (never fully exported or the load order changed). The MCM option works either way.
        bool utilitiesAutoSyncFactions = true;
        // [Utilities] AutoInitialize: after a load, runs Initialize CHIM's steps when the server's init-status says
        // this load order still needs them (locations, factions, missing voice samples). The button works either way.
        bool utilitiesAutoInitialize = true;
        // [Npcs] ActivateKey: activates the NPC under the crosshair by hand (81 = Numpad 3; 0 = no key, the default).
        float npcActivateKey = 0.0f;
        // [Npcs] ResetKey: ends every companion order and Background Life slot CHIM holds on the NPC under the crosshair, so
        // only its own AI packages run again (75 = Numpad 4; 0 = no key, the default).
        float npcResetKey = 0.0f;
        // [Npcs] EditKey, Configure CHIM NPC: opens CHIM Settings straight on the NPC editor (bio, roleplay texts,
        // voice, profile and per-NPC settings) of the NPC under the crosshair, or of the NPC last spoken to when
        // none is (76 = Numpad 5; 0 = no key, the default). It must differ from every other CHIM key.
        float npcEditKey = 0.0f;
        // [Inventory] GrabKey: inside the inventory, drops one of the selected item and puts it in the player's
        // hands with the vanilla grab, on SE/AE (0 = no key, the default). Read at startup only, and only while the
        // inventory is open, so it may share a code with a key used outside menus.
        float inventoryGrabKey = 0.0f;
        // [Dev] TestInputFolder: for automated testing only. A folder whose .txt files are sent as typed chat lines
        // (TestInput); empty, the default, turns it off. UTF-8 as written in chim.ini. Read at startup only.
        std::string devTestInputFolder;

        // [Dialogue] PlayerMood: the mood the chat's mood picker starts at, "neutral" or one of the moods the
        // server accepts (see PlayerLineDelivery). Any other value counts as neutral.
        std::string playerMood = "neutral";
        // [Dialogue] SceneSafety: CHIM lines and actions wait for an NPC that is in a game scene or in vanilla
        // dialogue with the player, and never silence such an NPC's own voice (SpeakerEligibility::busyInGame).
        bool sceneSafety = true;
        // [Dialogue] BackgroundSubtitles: when enabled, nearby NPC-to-NPC background conversations also show
        // native Skyrim subtitles while no foreground line is speaking and the speaker is within subtitle range.
        bool backgroundSubtitles = false;

        // [Audio]: how AI voice lines are played. 100% dropoff keeps the original CHIM distance curve.
        struct Audio {
            float volume = 100.0f;           // Volume, percent (old _sound_volume)
            float headVoiceVolume = 100.0f;  // HeadVoiceVolume: narrator and player lines (old _head_voice_volume)
            bool  spatial = true;            // Spatial: position the voice at the speaker; 0 plays it centred (old _force_mono, inverted)
            bool  cameraHeading = false;     // CameraHeading: turn with the camera, not the body (old _camera_based_audio)
            bool  invertHeading = false;     // InvertHeading: swap left and right (old _invertheadingstate)
            float distanceScaler = 2.0f;     // DistanceScaler: X3DAudio distance curve, 0 = no attenuation (old _sound_ds)
            float interiorPlaybackDropoff = 100.0f;
            float exteriorPlaybackDropoff = 100.0f;
            bool  duckMusic = true;
            bool  muffle = true;
            bool  pauseWithMenus = true;     // PauseWithMenus: pause speech while the game is paused (old _pause_dialogue_when_menu_open)
            float preClip = 0.1f;            // PreClip, seconds of lead-in (old _sound_preclip)
            float postClip = 0.1f;           // PostClip, seconds cut from the end (old _sound_postclip)
            // VanillaVoiceRestoreSeconds: how long an NPC that spoke or was spoken to keeps its vanilla
            // voice silent after the line; another line in that time keeps it silent. 0 restores at once.
            float vanillaVoiceRestoreSeconds = 4.0f;
            // HeadTrackingReleaseSeconds: how long an NPC that spoke or was spoken to keeps looking at the
            // other actor after its last line, while no line for it is waiting. 0 releases at once.
            float headTrackingReleaseSeconds = 10.0f;
            // MouthBusyWaitSeconds: how long an NPC's AI line waits while another mod marks its mouth
            // busy (CHIM_API.SetMouthBusy) before the line is skipped. 0 skips it at once.
            float mouthBusyWaitSeconds = 20.0f;
        } audio;

        // [Soulgaze] Key: DirectInput key code. Zero disables window capture.
        float soulgazeKey = 0.0f;
        // [Soulgaze] Gestures: true reads the key as tap (store the place's look), double-tap (store the
        // targeted NPC's look) and hold (the nearest NPC comments on the scene). False: every press
        // describes the scene, as before.
        bool soulgazeGestures = true;
        // [Perception] Enabled: each time an NPC is asked for a reply, scan what is in front of its eyes
        // (people and objects it has a line of sight to) and send it to the server for that NPC's replies.
        bool perceptionEnabled = true;
        // [Perception] FovDegrees, InteriorRange, ExteriorRange: the cone width and how far the scan reaches (game units).
        float perceptionFovDegrees = 110.0f;
        float perceptionInteriorRange = 2048.0f;
        float perceptionExteriorRange = 4096.0f;
        // [Interact] Key: opens Interact on what the crosshair or camera points at, like the Interact power
        // (DirectInput code; 0 = no key, the default). It must differ from every other CHIM key.
        float interactKey = 0.0f;
        // [Vision] Background: lets the plugin send a frame of the game window to the server now and then
        // while the player stands idle, so it can describe NPCs and places. Off by default; the server
        // must allow it too.
        bool visionBackground = false;
        // [Vision] UseSoulGaze: lets an original direct line offer use_soulgaze so the action can capture
        // one Skyrim window frame. Off by default. It does not change the Soulgaze key or Background.
        bool visionUseSoulGaze = false;
        // [Vision] AutoPortraits: renders a headshot of each NPC CHIM manages, once, the first time it is loaded
        // near the player, and stores it as the NPC's portrait. Needs Phantasm; on by default.
        bool visionAutoPortraits = true;

        // [Voice]: push-to-talk and open mic speech input. Push-to-talk is off unless PushToTalkKey is set;
        // open mic support is off unless OpenMicKey is set, and then follows the server's open mic settings.
        struct Voice {
            float pushToTalkKey = 0.0f;              // PushToTalkKey: DirectInput code held while speaking; 0 = off. Must differ from the chat, Utilities and activate keys
            bool streamPushToTalk = false;  // Opt in to sending NPC speech before key release.
            float maxSeconds = MAX_VOICE_SECONDS;    // MaxSeconds: a recording still held at this length is discarded (1 to 30)
            // MicrophoneDeviceId: Windows endpoint ID of the microphone to record from, trimmed but
            // otherwise kept exactly as written (never parsed or changed). Empty uses the Windows default
            // recording device, looked up again for every take.
            std::string microphoneDeviceId;
            // OpenMicKey: DirectInput code that mutes and unmutes open mic; 0 = no open mic. Gives way to every other CHIM key.
            float openMicKey = 0.0f;
        } voice;

        // [Seat]: the Sit companion order. Distances are game units (about 70 per metre).
        struct Seat {
            float searchRadius = 1500.0f;        // SearchRadius: seats farther than this from the player are not considered
            float maxHeightDifference = 256.0f;  // MaxHeightDifference: seats this much above or below the player are skipped (other floors)
            float durationGameHours = 6.0f;      // DurationGameHours: game hours (the in-game calendar) the NPC stays seated
            float leaveDistance = 3000.0f;       // LeaveDistance: the NPC stands up when the player goes farther than this
            float maxAttempts = 3.0f;            // MaxAttempts: seats tried before sitting on the ground
            float noProgressSeconds = 5.0f;      // NoProgressSeconds: a walk that gets no closer for this long tries another seat
            float maxWalkSeconds = 30.0f;        // MaxWalkSeconds: longest walk to one seat
            bool  groundFallback = true;         // GroundFallback: sit on the ground when no seat works; 0 waits instead
            bool  respectOwnership = false;      // RespectOwnership: skip furniture the NPC does not own
            // ExcludeKeywords: editor IDs of keywords whose furniture is never used as a seat, comma-separated.
            std::vector<std::string> excludeKeywords;
        } seat;

        // [Quests]: how vanilla quest progression from CHIM dialogue runs a chosen line. Whether it is on,
        // and whether it only logs (shadow mode), are the server's quest.vanilla.enabled and
        // quest.vanilla.shadow settings, which the plugin mirrors (VanillaQuestDialogue).
        struct Quests {
            // VanillaDialogueRunMethod: "fragment" calls the chosen line's script fragments directly (the
            // default); "say" lets the NPC say the line's topic and the game runs it.
            std::string vanillaDialogueRunMethod = "fragment";
            // VanillaDialogueMaxDistance: the NPC must still be loaded and within this distance of the
            // player (game units) when the line runs.
            float vanillaDialogueMaxDistance = 1024.0f;
        } quests;

        // [QuestMilestones]: watched quest stages reported for the server's dynamic lore (QuestMilestones).
        struct QuestMilestones {
            // ReadJournalEntry: 1 reads log_entry from the player's quest log at an engine offset that has
            // not been checked in game yet (1.6.1170 only); 0, the default, sends log_entry as null and
            // never touches that memory.
            bool readJournalEntry = false;
        } questMilestones;

        // [LipSync]: mouth animation while a line plays.
        struct LipSync {
            float resolutionMicroseconds = 16000.0f;  // Resolution: time between mouth updates, about one frame at 60 fps (old _lip_res was 500)
            float intensity = 1.0f;                 // Intensity: mouth movement strength (old _lip_int)
            bool  betterFacialAnimations = false;   // BetterFacialAnimations: let BFA animate the face when installed (old _bfa_dialogue)
            bool  dcmfEmotions = false;             // DCMFEmotions: send each NPC line's emotion to DCMF instead of the game expression
            float expressionHoldSeconds = 5.0f;     // ExpressionHoldSeconds: how long a line's expression stays after the line ends
        } lipSync;

        // Returns the shared settings. They hold defaults until load() runs.
        static Config& get();

        // Reads argPath into the shared settings. A missing file keeps the defaults; unknown
        // sections and keys are ignored. Each outcome is written to the log.
        static void load(const std::filesystem::path& argPath, bool argVr);

        // Any thread: whether nearby background conversations may show Skyrim subtitles right now.
        static bool backgroundSubtitlesEnabled();

        // Game thread: updates the live background subtitles switch when changed in the MCM or CHIM Settings.
        static void setBackgroundSubtitlesEnabled(bool argEnabled);

        // Any thread: the DirectInput code argKey uses now, 0 when it has none.
        static std::uint32_t key(Hotkey argKey);

        // The key named by its chim.ini "Section.Key" (case ignored), such as "Chat.ToggleKey"; nothing
        // for any other name.
        static std::optional<Hotkey> hotkeyNamed(std::string_view argName);

        // The chim.ini "Section.Key" name of argKey.
        static std::string_view hotkeyName(Hotkey argKey);

        // The built-in default code of argKey, used when chim.ini does not set it.
        static std::uint32_t defaultKey(Hotkey argKey);

        // Outcome of setKey.
        struct KeyChange {
            bool                  applied = false;  // false: argCode was out of range and nothing changed
            std::uint32_t         previous = 0;     // the code argKey had before
            std::optional<Hotkey> cleared;          // another CHIM key that had argCode and is now unbound
            bool                  saved = false;    // every changed key was written to chim.ini
        };

        // Whether argCode can be a CHIM key: 0 (unbound), a keyboard code, a gamepad button outside VR or a VR
        // controller button in VR. Mouse buttons are refused.
        static bool validKey(std::uint32_t argCode, bool argVr);

        // Game thread: gives argKey the code argCode (keyboard, gamepad or VR button, 0 to unbind) from now on. No two CHIM
        // keys share a code, so another CHIM key that has argCode is unbound, as chim.ini loading clears
        // a key that conflicts. Each changed key is written back to chim.ini in place.
        static KeyChange setKey(Hotkey argKey, std::uint32_t argCode);

        // A numeric chim.ini setting the MCM may change: its "Section.Key" name, where it lives in chim.ini,
        // the range load accepts and the finest step a saved value keeps. load reads these settings with
        // the same range, so the MCM can never save a value the next start would ignore.
        struct NumberSetting {
            std::string_view name;
            std::string_view section;
            std::string_view iniKey;
            float            min;
            float            max;
            float            step;
        };

        // The editable numeric setting named argName (case ignored); nullptr for any other name.
        static const NumberSetting* numberSetting(std::string_view argName);

        // argValue rounded to argSetting's step, or nothing when it is not finite, not close to a step
        // or outside the range.
        static std::optional<float> checkedNumber(const NumberSetting& argSetting, float argValue);

        // argValue as chim.ini writes it: a whole number when the step is whole, else with the step's
        // decimals and no trailing zeros (0.3, 6.5).
        static std::string numberText(const NumberSetting& argSetting, float argValue);

        // True for an address the plugin can connect to: scheme://host[:port][/path] with a scheme from
        // argSchemes (lower case; the address may use any case), a host of letters, digits, dots and
        // hyphens or a bracketed IPv6 address, a port of 1 to 65535 and a path of URL characters only.
        // No spaces, quotes, control characters or line breaks, so it is always one chim.ini line.
        static bool validServerUrl(std::string_view argUrl, std::initializer_list<std::string_view> argSchemes);

        // Rewrites the value of argSection's argKey in chim.ini, the file load read, keeping every other
        // line and comment as it is. A missing key is added at the end of its section, a missing section
        // at the end of the file. Returns false when the file could not be read back or written.
        static bool writeIniValue(std::string_view argSection, std::string_view argKey, std::string_view argValue);

    private:
        // Removes leading and trailing spaces, tabs and line breaks.
        static std::string trim(const std::string& argText);

        // Splits a comma-separated value into trimmed, non-empty items.
        static std::vector<std::string> list(const std::string& argText);

        // Stores argValue in argTarget when it is a number within [argMin, argMax]; logs it otherwise.
        static void number(const std::string& argKey, const std::string& argValue, float argMin, float argMax, float& argTarget);

        // The same with the range of the editable setting argName.
        static void number(const std::string& argKey, const std::string& argValue, std::string_view argName, float& argTarget);

        // Reads an on/off value.
        static bool flag(const std::string& argValue);

        // SocketUrl from ApiUrl: http://host/chim becomes http://host/chim/ws (ServerSocket reads http as ws).
        static std::string socketUrlFrom(std::string argApiUrl);

        // ASCII lower-case copy, used for case-insensitive section and key names.
        static std::string lower(std::string argText);

        // Copies the startup key fields of argConfig into the live key codes; load calls it.
        static void publishKeys(const Config& argConfig);

        // The live code of every Hotkey, written by load and setKey, read by the input sinks.
        static inline std::array<std::atomic<std::uint32_t>, static_cast<std::size_t>(Hotkey::Count)> liveKeys{};
        // Live toggle for [Dialogue] BackgroundSubtitles, written by load and the MCM, read on speech start.
        static inline std::atomic<bool> liveBackgroundSubtitles{false};
        // The chim.ini load read, which writeIniValue rewrites.
        static inline std::filesystem::path iniPath;
    };
}
