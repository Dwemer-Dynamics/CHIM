// File-only import. The scan worker never reads Skyrim objects.
#pragma once
#include <algorithm>
#include <charconv>
#include <filesystem>
#include <fstream>
#include <iterator>
#include <map>
#include <set>
#include <stdexcept>
#include <string>
#include <vector>

namespace chim::CharacterAssets {
    struct Row {
        std::string plugin;
        unsigned local{};
        std::string id;
        std::string name;
        std::string tags;
        std::string source;
        std::string preview;
        std::string description;
        bool face{};
        unsigned protectedBase{};
        unsigned essentialBase{};
        bool donor{};
    };

    struct Pack {
        std::string name;
        std::vector<Row> rows;
        std::string error;
    };

    // One UTF-8 record per line. Accept quoted commas and doubled quotes, never partial records.
    inline std::vector<std::string> columns(std::string line) {
        if (line.ends_with('\r')) {
            line.pop_back();
        }
        if (line.size() > 1024 || std::ranges::any_of(line, [](unsigned char c) { return c < 32 || c == 127; })) {
            throw std::invalid_argument("Invalid or oversized CSV line");
        }
        std::vector<std::string> fields;
        bool quoted = false;
        bool closed = false;
        std::string value;
        line += ',';
        for (std::size_t i = 0; i < line.size(); ++i) {
            const char c = line[i];
            if (quoted && c == '"' && line[i + 1] == '"') {
                value += '"';
                ++i;
            } else if (quoted && c == '"') {
                quoted = false;
                closed = true;
            } else if (!quoted && c == ',') {
                fields.push_back(value);
                value.clear();
                closed = false;
            } else if (closed || (!quoted && c == '"' && !value.empty())) {
                throw std::invalid_argument("Malformed CSV quotes");
            } else if (!quoted && c == '"') {
                quoted = true;
            } else {
                value += c;
            }
        }
        if (quoted) {
            throw std::invalid_argument("Unclosed CSV quotes");
        }
        return fields;
    }

    // Pack and outfit keys form a stable, colon-separated picker ID.
    inline bool validKey(const std::string& key) {
        return !key.empty() && key.size() <= 48 &&
            key.find_first_not_of("abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-") == std::string::npos;
    }

    // Keep header names explicit so omitted optional columns cannot shift a form ID.
    inline void readTable(Pack& pack, const std::filesystem::path& path, unsigned& remaining) {
        namespace fs = std::filesystem;
        if (!fs::exists(path)) {
            return;
        }
        if (!fs::is_regular_file(path) || fs::is_symlink(path) || fs::file_size(path) > 131072) {
            throw std::invalid_argument("Expected a local CSV up to 128 KiB");
        }
        std::ifstream file(path, std::ios::binary);
        std::string line;
        if (!std::getline(file, line)) {
            throw std::invalid_argument("Missing CSV header");
        }
        if (line.starts_with("\xEF\xBB\xBF")) {
            line.erase(0, 3);
        }
        const auto header = columns(line);
        const bool faces = path.filename() == "faces.csv";
        std::set<std::string> allowed{"plugin", "form_id", "name", "tags", "id", "preview", "description"};
        if (faces) {
            allowed = {"plugin", "form_id", "name", "tags", "preview", "protected_id", "essential_id"};
        }
        std::set<std::string> names;
        for (const auto& field : header) {
            if (!allowed.contains(field) || !names.insert(field).second) {
                throw std::invalid_argument("Unknown or repeated column");
            }
        }
        if (!names.contains("plugin") || !names.contains("form_id") || (!faces && !names.contains("id"))) {
            throw std::invalid_argument("Missing plugin, form_id or outfit id");
        }
        // Existing dedicated packs declare variant columns, even for normal-only rows.
        const bool donor = faces && !names.contains("protected_id") && !names.contains("essential_id");
        unsigned number = 1;
        while (std::getline(file, line)) {
            ++number;
            if (line.empty() || line == "\r") {
                continue;
            }
            if (!remaining) {
                throw std::invalid_argument("Limit of 512 CSV rows reached");
            }
            --remaining;
            const auto values = columns(line);
            const auto source = path.filename().string() + " line " + std::to_string(number);
            if (values.size() != header.size()) {
                throw std::invalid_argument(source + " has the wrong number of fields");
            }
            std::map<std::string, std::string> row;
            for (std::size_t i = 0; i < header.size(); ++i) {
                row.emplace(header[i], values[i]);
            }
            auto& plugin = row["plugin"];
            for (char& c : plugin) {
                if (c >= 'A' && c <= 'Z') {
                    c = static_cast<char>(c + ('a' - 'A'));
                }
            }
            auto& hex = row["form_id"];
            unsigned local = 0;
            const auto parsed = std::from_chars(hex.data(), hex.data() + hex.size(), local, 16);
            if (plugin.size() < 5 || plugin.size() > 128 || plugin.find_first_of("\\/:*?\"<>|") != std::string::npos ||
                !(plugin.ends_with(".esp") || plugin.ends_with(".esm") || plugin.ends_with(".esl")) ||
                (hex.size() > 6 && !(hex.size() == 8 && hex.starts_with("00"))) || !local || parsed.ec != std::errc{} || parsed.ptr != hex.data() + hex.size() ||
                (!faces && !validKey(row["id"])) || row["name"].size() > 120 || row["tags"].size() > 120) {
                throw std::invalid_argument(source + " has an invalid plugin, local ID, name or tags");
            }
            // A pack can name a PNG or a set of layers, never a path or URL.
            if (row["description"].size() > 240) {
                throw std::invalid_argument(source + " has an outfit description over 240 bytes");
            }
            const auto& preview = row["preview"];
            if (!preview.empty() && (!validKey(preview.substr(0, preview.rfind('.'))) ||
                (!preview.ends_with(".png") && !preview.ends_with(".layers")))) {
                throw std::invalid_argument(source + " needs a preview name ending in .png or .layers");
            }
            Row record{plugin, local, row["id"], row["name"], row["tags"], source, preview, row["description"]};
            if (faces) {
                if (record.name.empty() || (!preview.empty() && !preview.ends_with(".png"))) {
                    throw std::invalid_argument(source + " needs a face name and optionally a portrait PNG");
                }
                // Optional variants are local IDs in the same plugin, never inferred by adjacency.
                auto variant = [&](const std::string& value) -> unsigned {
                    if (value.empty()) {
                        return 0;
                    }
                    unsigned id = 0;
                    const auto end = value.data() + value.size();
                    const auto result = std::from_chars(value.data(), end, id, 16);
                    if (!id || (value.size() > 6 && !(value.size() == 8 && value.starts_with("00"))) || result.ec != std::errc{} || result.ptr != end) {
                        throw std::invalid_argument(source + " has an invalid protection variant");
                    }
                    return id;
                };
                record.face = true;
                record.donor = donor;
                record.protectedBase = variant(row["protected_id"]);
                record.essentialBase = variant(row["essential_id"]);
            }
            pack.rows.push_back(std::move(record));
        }
        if (file.bad()) {
            throw std::invalid_argument("Cannot read CSV");
        }
    }

    // An invalid pack never contributes a partial outfit. Other packs remain usable.
    inline std::vector<Pack> scan(const std::filesystem::path& root, unsigned& skipped) {
        namespace fs = std::filesystem;
        skipped = 0;
        std::vector<Pack> packs;
        if (!fs::exists(root)) {
            return packs;
        }
        std::set<fs::path> directories;
        for (const auto& entry : fs::directory_iterator(root)) {
            if (!entry.is_symlink() && entry.is_directory() && !entry.path().filename().string().ends_with(".disabled")) {
                // Ignore empty and retired item-only folders. Keep the first 32 in stable filename order.
                if (!fs::exists(entry.path() / "outfits.csv") && !fs::exists(entry.path() / "faces.csv")) {
                    continue;
                }
                directories.insert(entry.path());
                if (directories.size() > 32) {
                    directories.erase(std::prev(directories.end()));
                    ++skipped;
                }
            }
        }
        unsigned remaining = 512;
        for (const auto& dir : directories) {
            Pack pack{dir.filename().string(), {}, {}};
            try {
                if (!validKey(pack.name)) {
                    pack.name = "Invalid folder name";
                    throw std::invalid_argument("Use letters, digits, underscores or hyphens in the folder name");
                }
                readTable(pack, dir / "outfits.csv", remaining);
                readTable(pack, dir / "faces.csv", remaining);
            } catch (const std::invalid_argument& e) {
                pack.error = e.what();
            } catch (const fs::filesystem_error&) {
                pack.error = "Cannot access asset files";
            }
            if (!pack.rows.empty() || !pack.error.empty()) {
                packs.push_back(std::move(pack));
            }
        }
        return packs;
    }
}
