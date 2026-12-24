// Permanent CHIM.esp slots. A missing donor never frees a base already referenced by saves.
#pragma once
#include <array>
#include <filesystem>
#include <fstream>
#include <stdexcept>
#include <string>

namespace chim {
    class FaceSlots {
    public:
        static constexpr unsigned FIRST = 0xA00;
        static constexpr unsigned COUNT = 128;
        using Assignments = std::array<std::string, COUNT>;

        // Restore before the first game load, independently of the current CSV selection.
        void open(const std::filesystem::path& folder) {
            root = folder;
            for (unsigned i = 0; i < COUNT; ++i) {
                const auto path = file(i);
                if (!std::filesystem::exists(path)) {
                    continue;
                }
                const auto size = std::filesystem::file_size(path);
                if (!size || size > 256) {
                    throw std::invalid_argument("Damaged CHIM face assignment");
                }
                std::string value(static_cast<std::size_t>(size), '\0');
                std::ifstream stream(path, std::ios::binary);
                if (!stream.read(value.data(), static_cast<std::streamsize>(size)) || !saved[select(saved, value)].empty()) {
                    throw std::invalid_argument("Unreadable or duplicate CHIM face assignment");
                }
                saved[i] = value;
            }
            ready = true;
        }

        // Reserve only in the current scan until a placement actually needs this slot.
        static unsigned select(const Assignments& entries, const std::string& value) {
            const auto key = value.substr(0, value.find('|'));
            unsigned available = COUNT;
            for (unsigned i = 0; i < COUNT; ++i) {
                if (entries[i] == value) {
                    return i;
                }
                if (entries[i].starts_with(key + "|")) {
                    throw std::invalid_argument("The donor race or sex has changed");
                }
                if (available == COUNT && entries[i].empty()) {
                    available = i;
                }
            }
            if (available == COUNT) {
                throw std::invalid_argument("No free CHIM face slots");
            }
            return available;
        }

        // Never overwrite a binding, including one created by another running instance.
        bool bind(unsigned index, const std::string& value) {
            if (!ready || index >= COUNT || value.empty()) {
                return false;
            }
            if (!saved[index].empty()) {
                return saved[index] == value;
            }
            std::error_code error;
            std::filesystem::create_directories(root, error);
            if (error) {
                return false;
            }
            std::ofstream stream(file(index), std::ios::binary | std::ios::noreplace);
            stream << value;
            stream.close();
            if (!stream) {
                return false;
            }
            saved[index] = value;
            return true;
        }

        Assignments saved{};
        bool ready = false;

    private:
        std::filesystem::path root;

        // One immutable entry per appearance shared by its three protection levels.
        std::filesystem::path file(unsigned index) const {
            return root / (std::to_string(index) + ".face");
        }
    };
}
