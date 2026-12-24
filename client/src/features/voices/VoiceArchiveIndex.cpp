// Voice archive index. See VoiceArchiveIndex.h. Skyrim archives (.bsa, versions 104 and 105) start
// with a folder list and a file list with names and sizes, so the voice folders can be listed
// without reading any audio; each line's length then comes from the first bytes of its file.

#include "features/voices/VoiceArchiveIndex.h"

#include <algorithm>
#include <array>
#include <cctype>
#include <cstring>
#include <filesystem>
#include <fstream>
#include <map>
#include <mutex>
#include <set>
#include <unordered_map>

namespace chim {
    namespace {
        constexpr std::string_view VOICE_FOLDER_PREFIX = "sound\\voice\\";
        constexpr std::uint32_t    ARCHIVE_DIRECTORY_NAMES = 0x1;
        constexpr std::uint32_t    ARCHIVE_FILE_NAMES = 0x2;
        constexpr std::uint32_t    ARCHIVE_COMPRESSED = 0x4;
        constexpr std::uint32_t    ARCHIVE_EMBEDDED_NAMES = 0x100;
        constexpr std::uint32_t    FILE_COMPRESSION_TOGGLE = 0x40000000;
        // Enough for the header chunks of an .xwm or .wav file (the dpds table of a 15 s line is far smaller).
        constexpr std::size_t      AUDIO_HEADER_BYTES = 4096;
        // A .fuz file starts with "FUZE", a version and the size of the lip data that comes before the audio.
        constexpr std::size_t      FUZ_HEADER_BYTES = 12;

        // One file of an archived voice folder.
        struct ArchivedFile {
            std::size_t   archive = 0;
            std::string   name;
            std::uint32_t size = 0;
            std::uint32_t offset = 0;
            bool          compressed = false;
        };

        // One archive: its path and whether each file's data starts with its own name.
        struct Archive {
            std::filesystem::path path;
            bool                  embeddedNames = false;
        };

        // The voice folders of every archive ("sound\voice\<plugin>\<voice type>"), by lower-case voice
        // type and then plugin: a voice type often has lines under several plugins (a follower's own
        // quest lines, and the vanilla follower lines filed under Skyrim.esm).
        struct Index {
            std::vector<Archive>                                                                         archives;
            std::unordered_map<std::string, std::map<std::string, std::vector<ArchivedFile>>> voiceTypes;
        };

        // Lower case, as archives store folder and file names.
        std::string lower(std::string argText) {
            std::transform(argText.begin(), argText.end(), argText.begin(), [](unsigned char argChar) { return static_cast<char>(std::tolower(argChar)); });
            return argText;
        }

        // Reads a little-endian number of type T at argOffset of argBytes, or 0 when it does not fit.
        template <class T>
        T readNumber(std::string_view argBytes, std::size_t argOffset) {
            T value{};
            if (argOffset + sizeof(T) <= argBytes.size()) {
                std::memcpy(&value, argBytes.data() + argOffset, sizeof(T));
            }
            return value;
        }

        // Reads argCount bytes at argOffset of an open file; fewer when the file ends first.
        std::string readAt(std::ifstream& argFile, std::uint64_t argOffset, std::size_t argCount) {
            std::string bytes(argCount, '\0');
            argFile.clear();
            argFile.seekg(static_cast<std::streamoff>(argOffset));
            argFile.read(bytes.data(), static_cast<std::streamsize>(argCount));
            bytes.resize(static_cast<std::size_t>(std::max<std::streamsize>(argFile.gcount(), 0)));
            return bytes;
        }

        // Adds the voice folders of one archive to argIndex. An archive that is not version 104 or 105,
        // or whose lists are cut short, adds nothing from the point where it stops making sense.
        void readArchive(const std::filesystem::path& argPath, Index& argIndex) {
            std::ifstream file(argPath, std::ios::binary);
            const auto    header = readAt(file, 0, 36);
            const auto    version = readNumber<std::uint32_t>(header, 4);
            if (header.size() < 36 || header.compare(0, 4, std::string_view("BSA\0", 4)) != 0 || (version != 104 && version != 105)) {
                return;
            }
            const auto flags = readNumber<std::uint32_t>(header, 12);
            const auto folderCount = readNumber<std::uint32_t>(header, 16);
            const auto fileNamesLength = readNumber<std::uint32_t>(header, 28);
            if ((flags & ARCHIVE_DIRECTORY_NAMES) == 0 || (flags & ARCHIVE_FILE_NAMES) == 0) {
                return;
            }

            // Folder records hold each folder's file count; the file records follow them, folder by folder.
            const std::size_t recordSize = version == 105 ? 24 : 16;
            const auto        records = readAt(file, readNumber<std::uint32_t>(header, 8), recordSize * folderCount);
            if (records.size() != recordSize * folderCount) {
                return;
            }
            struct Pending {
                std::string               folder;
                std::vector<ArchivedFile> files;
            };
            std::vector<Pending> pending;
            std::size_t          fileCount = 0;
            for (std::uint32_t folder = 0; folder < folderCount; ++folder) {
                const auto count = readNumber<std::uint32_t>(records, folder * recordSize + 8);
                std::array<char, 1> length{};
                file.read(length.data(), 1);
                std::string name(static_cast<unsigned char>(length[0]), '\0');
                file.read(name.data(), static_cast<std::streamsize>(name.size()));
                const auto entries = readAt(file, file.tellg(), static_cast<std::size_t>(count) * 16);
                if (!file || entries.size() != static_cast<std::size_t>(count) * 16) {
                    return;
                }
                name = lower(name.substr(0, name.find('\0')));
                Pending block{name, {}};
                for (std::uint32_t entry = 0; entry < count; ++entry) {
                    const auto size = readNumber<std::uint32_t>(entries, entry * 16 + 8);
                    block.files.push_back({argIndex.archives.size(), {}, size & ~FILE_COMPRESSION_TOGGLE, readNumber<std::uint32_t>(entries, entry * 16 + 12),
                        ((flags & ARCHIVE_COMPRESSED) != 0) != ((size & FILE_COMPRESSION_TOGGLE) != 0)});
                }
                fileCount += count;
                pending.push_back(std::move(block));
            }

            // The file names come after all file records, in the same order.
            const auto names = readAt(file, file.tellg(), fileNamesLength);
            std::size_t position = 0;
            std::size_t named = 0;
            for (auto& block : pending) {
                for (auto& entry : block.files) {
                    const auto end = names.find('\0', position);
                    if (end == std::string::npos) {
                        return;
                    }
                    entry.name = lower(names.substr(position, end - position));
                    position = end + 1;
                    ++named;
                }
            }
            if (named != fileCount) {
                return;
            }
            bool anyVoice = false;
            for (auto& block : pending) {
                const auto pluginEnd = block.folder.find('\\', VOICE_FOLDER_PREFIX.size());
                if (!block.folder.starts_with(VOICE_FOLDER_PREFIX) || pluginEnd == std::string::npos || block.folder.find('\\', pluginEnd + 1) != std::string::npos) {
                    continue;
                }
                auto& files = argIndex.voiceTypes[block.folder.substr(pluginEnd + 1)][block.folder.substr(VOICE_FOLDER_PREFIX.size(), pluginEnd - VOICE_FOLDER_PREFIX.size())];
                files.insert(files.end(), std::make_move_iterator(block.files.begin()), std::make_move_iterator(block.files.end()));
                anyVoice = true;
            }
            if (anyVoice) {
                argIndex.archives.push_back({argPath, (flags & ARCHIVE_EMBEDDED_NAMES) != 0});
            }
        }

        // The shared index, built on first use from every Data/*.bsa.
        const Index& index() {
            static Index          built;
            static std::once_flag once;
            std::call_once(once, []() {
                std::error_code error;
                for (auto entry = std::filesystem::directory_iterator("Data", error); !error && entry != std::filesystem::directory_iterator(); entry.increment(error)) {
                    if (lower(entry->path().extension().string()) == ".bsa") {
                        try {
                            readArchive(entry->path(), built);
                        } catch (const std::exception&) {
                            // An archive the index cannot read (rare names, a damaged file) is skipped.
                        }
                    }
                }
            });
            return built;
        }

        // Reads the start of a voice file (header, and for .fuz the audio header after the lip data)
        // beginning at argOffset of an open file, and returns its length in seconds, or 0.
        float readLength(std::ifstream& argFile, std::uint64_t argOffset) {
            const auto start = readAt(argFile, argOffset, FUZ_HEADER_BYTES);
            if (start.size() == FUZ_HEADER_BYTES && start.compare(0, 4, "FUZE") == 0) {
                const auto lipBytes = readNumber<std::uint32_t>(start, 8);
                return VoiceArchiveIndex::durationOf(readAt(argFile, argOffset + FUZ_HEADER_BYTES + lipBytes, AUDIO_HEADER_BYTES));
            }
            return VoiceArchiveIndex::durationOf(readAt(argFile, argOffset, AUDIO_HEADER_BYTES));
        }

        // True for the extensions voice lines use.
        bool isVoiceFile(const std::string& argName) {
            return argName.ends_with(".fuz") || argName.ends_with(".xwm") || argName.ends_with(".wav");
        }
    }

    float VoiceArchiveIndex::durationOf(std::string_view argBytes) {
        // A .fuz holds lip data before the audio; .xwm tells its decoded size in the dpds table (its
        // last entry is the total), .wav in its data chunk.
        if (argBytes.size() >= FUZ_HEADER_BYTES && argBytes.substr(0, 4) == "FUZE") {
            const auto lipBytes = readNumber<std::uint32_t>(argBytes, 8);
            if (FUZ_HEADER_BYTES + lipBytes >= argBytes.size()) {
                return 0.0f;
            }
            return durationOf(argBytes.substr(FUZ_HEADER_BYTES + lipBytes));
        }
        if (argBytes.size() < 12 || argBytes.substr(0, 4) != "RIFF") {
            return 0.0f;
        }
        const bool    xwma = argBytes.substr(8, 4) == "XWMA";
        std::uint16_t channels = 0;
        std::uint32_t sampleRate = 0;
        std::uint32_t bytesPerSecond = 0;
        for (std::size_t chunk = 12; chunk + 8 <= argBytes.size();) {
            const auto id = argBytes.substr(chunk, 4);
            const auto size = readNumber<std::uint32_t>(argBytes, chunk + 4);
            if (id == "fmt ") {
                channels = readNumber<std::uint16_t>(argBytes, chunk + 10);
                sampleRate = readNumber<std::uint32_t>(argBytes, chunk + 12);
                bytesPerSecond = readNumber<std::uint32_t>(argBytes, chunk + 16);
            } else if (id == "dpds" && xwma && size >= 4 && chunk + 8 + size <= argBytes.size() && channels > 0 && sampleRate > 0) {
                // Decoded audio is 16-bit PCM.
                const auto decoded = readNumber<std::uint32_t>(argBytes, chunk + 8 + size - 4);
                return static_cast<float>(decoded) / (static_cast<float>(sampleRate) * channels * 2.0f);
            } else if (id == "data" && !xwma && bytesPerSecond > 0) {
                return static_cast<float>(size) / static_cast<float>(bytesPerSecond);
            }
            chunk += 8 + size + (size & 1);
        }
        return 0.0f;
    }

    std::vector<VoiceLine> VoiceArchiveIndex::linesOf(const std::string& argEditorId) {
        // Loose files first, as the game prefers them; then the archived lines they do not override.
        // Every plugin folder is looked in, as a voice type's lines are filed under the plugin of each line.
        std::vector<VoiceLine> lines;
        std::set<std::string>  looseNames;
        std::error_code        error;
        for (auto plugin = std::filesystem::directory_iterator(std::filesystem::path("Data") / "Sound" / "Voice", error);
             !error && plugin != std::filesystem::directory_iterator(); plugin.increment(error)) {
            const auto      pluginName = plugin->path().filename().string();
            std::error_code folderError;
            for (auto entry = std::filesystem::directory_iterator(plugin->path() / argEditorId, folderError);
                 !folderError && entry != std::filesystem::directory_iterator() && lines.size() < MAX_LINES_READ; entry.increment(folderError)) {
                const auto      name = lower(entry->path().filename().string());
                std::error_code sizeError;
                const auto      size = entry->is_regular_file(sizeError) ? entry->file_size(sizeError) : 0;
                if (!isVoiceFile(name) || sizeError || size == 0) {
                    continue;
                }
                std::ifstream file(entry->path(), std::ios::binary);
                looseNames.insert(lower(pluginName) + "\\" + name);
                lines.push_back({"Sound\\Voice\\" + pluginName + "\\" + argEditorId + "\\" + entry->path().filename().string(), static_cast<std::uint32_t>(size),
                    readLength(file, 0)});
            }
        }

        const auto& built = index();
        const auto  found = built.voiceTypes.find(lower(argEditorId));
        if (found == built.voiceTypes.end()) {
            return lines;
        }
        std::unordered_map<std::size_t, std::ifstream> openArchives;
        for (const auto& [pluginName, files] : found->second) {
            for (const auto& entry : files) {
                if (lines.size() >= MAX_LINES_READ) {
                    return lines;
                }
                if (!isVoiceFile(entry.name) || looseNames.contains(pluginName + "\\" + entry.name)) {
                    continue;
                }
                VoiceLine line{"Sound\\Voice\\" + pluginName + "\\" + argEditorId + "\\" + entry.name, entry.size, 0.0f};
                if (!entry.compressed) {
                    const auto& archive = built.archives[entry.archive];
                    auto [opened, isNew] = openArchives.try_emplace(entry.archive);
                    if (isNew) {
                        opened->second.open(archive.path, std::ios::binary);
                    }
                    std::uint64_t offset = entry.offset;
                    const auto    nameLength = archive.embeddedNames ? readAt(opened->second, offset, 1) : std::string();
                    if (archive.embeddedNames && nameLength.size() == 1) {
                        // The data starts with the file's full path, one length byte first.
                        offset += 1 + static_cast<unsigned char>(nameLength.front());
                    }
                    line.seconds = archive.embeddedNames && nameLength.size() != 1 ? 0.0f : readLength(opened->second, offset);
                }
                lines.push_back(std::move(line));
            }
        }
        return lines;
    }
}
