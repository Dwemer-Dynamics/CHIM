// Voice archive index: lists the voice lines a voice type has, packed in the load order's archives
// (Data/*.bsa) or loose in Data/Sound/Voice, with how long each one speaks. It reads only archive
// headers and the first bytes of each line, never the game's engine, so any thread may use it.
// VoiceExport picks NPC voice samples from it without the player having to hear a line first.

#pragma once

#include <cstdint>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    // One voice line file of a voice type.
    struct VoiceLine {
        // Below Data/, as the game's file system names it: Sound\Voice\<plugin>\<voice type>\<line>.fuz
        std::string   resourcePath;
        std::uint32_t bytes = 0;
        // How long it speaks; 0 when the header could not be read (such as a compressed archive entry).
        float         seconds = 0.0f;
    };

    // Shared index of the voice folders in Data/*.bsa, built once on first use.
    class VoiceArchiveIndex {
    public:
        // Longest list of lines whose length is read for one voice type; big voice types are cut there.
        static constexpr std::size_t MAX_LINES_READ = 4000;

        // Any thread, blocking (file reads): the lines of voice type argEditorId under every plugin
        // folder, from loose files and archives (a loose file wins over an archived one of the same
        // name). The first call also builds the archive index, which reads every archive's header once.
        static std::vector<VoiceLine> linesOf(const std::string& argEditorId);

        // Any thread: how long the voice file argBytes speaks (.fuz, .xwm or .wav), or 0 when its
        // header cannot be read. argBytes may be only the start of the file.
        static float durationOf(std::string_view argBytes);
    };
}
