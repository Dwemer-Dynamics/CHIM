// Lists the quest dialogue the game would offer for one NPC and runs a chosen line outside the menu.
// The topic index is built once at data load; each line's fragment part (VMAD), the topics it links to
// (TCLT) and its own prompt (RNAM) are read from the plugin file that wins the INFO record, because the
// engine keeps none of them in a form CommonLibSSE exposes.

#include "skyrim/QuestDialogue.h"
#include "skyrim/PluginForms.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "skyrim/GameTask.h"

#include <algorithm>
#include <cctype>
#include <chrono>
#include <cstring>
#include <fstream>
#include <thread>
#include <tuple>
#include <unordered_set>

namespace chim {
    namespace {
        // Papyrus helper for the Say method (papyrus/Source/CHIM_Helpers.psc).
        constexpr auto SAY_SCRIPT = "CHIM_Helpers";
        constexpr auto SAY_FUNCTION = "SayTopic";
        // Record flag of a compressed record.
        constexpr std::uint32_t COMPRESSED_FLAG = 0x00040000;
        // Branch flags (DLBR DNAM).
        constexpr std::uint32_t BRANCH_TOP_LEVEL = 1;
        constexpr std::uint32_t BRANCH_BLOCKING = 2;
        // VMAD property types read here.
        constexpr std::uint8_t PROPERTY_OBJECT = 1;
        constexpr std::uint8_t PROPERTY_STRING = 2;
        constexpr std::uint8_t PROPERTY_INT = 3;
        constexpr std::uint8_t PROPERTY_FLOAT = 4;
        constexpr std::uint8_t PROPERTY_BOOL = 5;
        // The highest stage the server accepts; a quest stage is a 16-bit index.
        constexpr std::int32_t MAX_STAGE = 65535;

        // A four-character record or subrecord signature as stored in the file.
        constexpr std::uint32_t signature(const char (&argText)[5]) {
            return static_cast<std::uint32_t>(argText[0]) | (static_cast<std::uint32_t>(argText[1]) << 8) |
                (static_cast<std::uint32_t>(argText[2]) << 16) | (static_cast<std::uint32_t>(argText[3]) << 24);
        }

        // The 24-byte header shared by records and groups. For a group, flags is its label and formId
        // its group type.
        struct RecordHeader {
            std::uint32_t type = 0;
            std::uint32_t size = 0;
            std::uint32_t flags = 0;
            std::uint32_t formId = 0;
            std::uint32_t versionControl = 0;
            std::uint16_t formVersion = 0;
            std::uint16_t unknown = 0;
        };
        static_assert(sizeof(RecordHeader) == 24);

        // Reads one header at argOffset; false at the end of the file.
        bool readHeader(std::ifstream& argFile, std::uint64_t argOffset, RecordHeader& argHeader) {
            argFile.clear();
            argFile.seekg(static_cast<std::streamoff>(argOffset));
            argFile.read(reinterpret_cast<char*>(&argHeader), sizeof(argHeader));
            return argFile.gcount() == static_cast<std::streamsize>(sizeof(argHeader));
        }

        // Bounds-checked reader over one subrecord's bytes.
        class ByteReader {
        public:
            ByteReader(const std::uint8_t* argData, std::size_t argSize) : data(argData), size(argSize) {}

            // Copies sizeof(T) bytes into argValue; false when the data ran out.
            template <class T>
            bool read(T& argValue) {
                if (position + sizeof(T) > size) {
                    return false;
                }
                std::memcpy(&argValue, data + position, sizeof(T));
                position += sizeof(T);
                return true;
            }

            // A string with a 16-bit length prefix (VMAD's wstring).
            bool readString(std::string& argText) {
                std::uint16_t length = 0;
                if (!read(length) || position + length > size) {
                    return false;
                }
                argText.assign(reinterpret_cast<const char*>(data + position), length);
                position += length;
                return true;
            }

            // Skips argCount bytes.
            bool skip(std::size_t argCount) {
                if (position + argCount > size) {
                    return false;
                }
                position += argCount;
                return true;
            }

        private:
            const std::uint8_t* data;
            std::size_t         size;
            std::size_t         position = 0;
        };

        // An INFO can override its topic with a different player choice. Read that string through
        // the game resource system on the game thread. Keep only the last plugin table in memory.
        std::string localizedPrompt(const RE::TESFile* argFile, std::uint32_t argId) {
            auto* settings = RE::INISettingCollection::GetSingleton();
            auto* language = settings ? settings->GetSetting("sLanguage:General") : nullptr;
            if (!argFile || !language || !language->GetString()) {
                return {};
            }
            const auto file = argFile->GetFilename();
            const auto path = std::format("Strings\\{}_{}.strings", file.substr(0, file.rfind('.')), language->GetString());
            static std::string               loaded;
            static std::vector<std::uint8_t> bytes;
            if (loaded != path) {
                loaded = path;
                bytes.clear();
                RE::BSResourceNiBinaryStream resource(path);
                constexpr std::size_t MAX_TABLE_BYTES = 32 * 1024 * 1024;
                if (!resource.good() || !resource.stream || resource.stream->totalSize > MAX_TABLE_BYTES) {
                    spdlog::warn("quest_dialogue_strings_unavailable file={}", path);
                    return {};
                }
                bytes.resize(resource.stream->totalSize);
                std::uint64_t read = 0;
                if (bytes.empty() || resource.stream->DoRead(bytes.data(), bytes.size(), read) != RE::BSResource::ErrorCode::kNone || read != bytes.size()) {
                    bytes.clear();
                    spdlog::warn("quest_dialogue_strings_read_failed file={}", path);
                    return {};
                }
            }
            // The directory contains pairs of string IDs and offsets relative to the text block.
            ByteReader reader(bytes.data(), bytes.size());
            std::uint32_t count = 0, size = 0;
            if (!reader.read(count) || !reader.read(size) || 8ULL + 8ULL * count + size != bytes.size()) {
                return {};
            }
            for (std::uint32_t index = 0; index < count; ++index) {
                std::uint32_t id = 0, offset = 0;
                if (!reader.read(id) || !reader.read(offset)) {
                    return {};
                }
                if (id == argId && offset < size) {
                    const auto* text = reinterpret_cast<const char*>(bytes.data() + bytes.size() - size + offset);
                    const auto* end = static_cast<const char*>(std::memchr(text, 0, size - offset));
                    return end ? std::string(text, end) : std::string{};
                }
            }
            return {};
        }

        // Resolves a raw FormID read from argFile to the loaded form; null when it is not loaded.
        RE::TESForm* resolveRaw(const RE::TESFile* argFile, std::uint32_t argRaw) {
            auto* data = RE::TESDataHandler::GetSingleton();
            if (!data || !argFile || argRaw == 0) {
                return nullptr;
            }
            const auto         index = argRaw >> 24;
            const RE::TESFile* owner = argFile;
            if (index < argFile->masterCount && argFile->masterPtrs) {
                owner = argFile->masterPtrs[index];
            }
            if (!owner) {
                return nullptr;
            }
            const auto local = owner->IsLight() ? (argRaw & 0xFFF) : (argRaw & 0xFFFFFF);
            return PluginForms::lookup(*data, local, owner->fileName);
        }

        // Lower-case ASCII copy.
        std::string lower(std::string argText) {
            std::transform(argText.begin(), argText.end(), argText.begin(), [](unsigned char argChar) { return static_cast<char>(std::tolower(argChar)); });
            return argText;
        }

        // Reads one VMAD property value of argType into argValue; an array is skipped.
        bool readPropertyValue(ByteReader& argReader, std::uint8_t argType, std::int16_t argObjectFormat, QuestDialogue::ScriptProperty& argValue) {
            std::uint32_t count = 0;
            std::string   text;
            std::uint8_t  flag = 0;
            switch (argType) {
                case 0:
                    return true;
                case PROPERTY_OBJECT: {
                    // Format 1: FormID, alias, unused. Format 2: unused, alias, FormID.
                    std::uint16_t skipped = 0;
                    if (argObjectFormat == 1) {
                        return argReader.read(argValue.objectRaw) && argReader.read(argValue.alias) && argReader.read(skipped);
                    }
                    return argReader.read(skipped) && argReader.read(argValue.alias) && argReader.read(argValue.objectRaw);
                }
                case PROPERTY_STRING:
                    return argReader.readString(argValue.text);
                case PROPERTY_INT:
                    return argReader.read(argValue.intValue);
                case PROPERTY_FLOAT:
                    return argReader.read(argValue.floatValue);
                case PROPERTY_BOOL:
                    if (!argReader.read(flag)) {
                        return false;
                    }
                    argValue.boolValue = flag != 0;
                    return true;
                case 11:
                    return argReader.read(count) && argReader.skip(static_cast<std::size_t>(count) * 8);
                case 12:
                    if (!argReader.read(count)) {
                        return false;
                    }
                    for (std::uint32_t index = 0; index < count; ++index) {
                        if (!argReader.readString(text)) {
                            return false;
                        }
                    }
                    return true;
                case 13:
                case 14:
                    return argReader.read(count) && argReader.skip(static_cast<std::size_t>(count) * 4);
                case 15:
                    return argReader.read(count) && argReader.skip(count);
                default:
                    return false;
            }
        }

        // Reads an INFO's VMAD: quest-typed and int properties of every script, then the fragment flags
        // (bit 0 begin, bit 1 end), the fragment script and the fragment function names. Stage values
        // come from int properties whose name holds "stage" (TopicInfoSetStage-style scripts); a quest
        // property names the quest they set, the owner quest otherwise.
        bool parseInfoVmad(const std::uint8_t* argData, std::size_t argSize, const RE::TESFile* argFile, RE::TESQuest* argOwner,
            QuestDialogue::FragmentRecord& argRecord) {
            ByteReader    reader(argData, argSize);
            std::int16_t  version = 0;
            std::int16_t  objectFormat = 0;
            std::uint16_t scriptCount = 0;
            if (!reader.read(version) || !reader.read(objectFormat) || !reader.read(scriptCount)) {
                return false;
            }
            std::vector<RE::TESQuest*>                      quests;
            std::vector<std::pair<std::string, std::int32_t>> stages;
            // Each script's property values by script name, and whether it also sets an array.
            std::vector<std::tuple<std::string, std::vector<QuestDialogue::ScriptProperty>, bool>> scripts;
            for (std::uint16_t script = 0; script < scriptCount; ++script) {
                std::string   name;
                std::uint8_t  status = 0;
                std::uint16_t propertyCount = 0;
                if (!reader.readString(name) || (version >= 4 && !reader.read(status)) || !reader.read(propertyCount)) {
                    return false;
                }
                auto& [scriptName, values, arrays] = scripts.emplace_back(name, std::vector<QuestDialogue::ScriptProperty>{}, false);
                for (std::uint16_t property = 0; property < propertyCount; ++property) {
                    QuestDialogue::ScriptProperty value;
                    std::uint8_t                  propertyStatus = 0;
                    if (!reader.readString(value.name) || !reader.read(value.type) || (version >= 4 && !reader.read(propertyStatus)) ||
                        !readPropertyValue(reader, value.type, objectFormat, value)) {
                        return false;
                    }
                    if (value.type == PROPERTY_OBJECT) {
                        value.form = resolveRaw(argFile, value.objectRaw);
                        if (auto* quest = value.form ? value.form->As<RE::TESQuest>() : nullptr) {
                            quests.push_back(quest);
                        }
                    } else if (value.type == PROPERTY_INT && value.intValue >= 0 && value.intValue <= MAX_STAGE) {
                        // A stage a fragment sets: an int property named like "stage", "beginStage" or
                        // "endStage". Prerequisite and minimum stages ("PrereqStage", "MinStage") are
                        // compared, not set, so they are left out. This is a naming heuristic.
                        const auto lowered = lower(value.name);
                        if (lowered.find("stage") != std::string::npos && lowered.find("prereq") == std::string::npos &&
                            lowered.find("min") == std::string::npos && lowered.find("required") == std::string::npos) {
                            stages.emplace_back(lowered, value.intValue);
                        }
                    }
                    if (value.type > PROPERTY_BOOL) {
                        arrays = true;
                    } else if (value.type != 0) {
                        values.push_back(std::move(value));
                    }
                }
            }
            std::uint8_t extraVersion = 0;
            std::uint8_t flags = 0;
            if (reader.read(extraVersion) && reader.read(flags) && reader.readString(argRecord.script)) {
                for (auto& [scriptName, values, arrays] : scripts) {
                    if (_stricmp(scriptName.c_str(), argRecord.script.c_str()) == 0) {
                        argRecord.properties = std::move(values);
                        argRecord.unsupportedProperty = arrays;
                    }
                }
                for (int bit = 0; bit < 2; ++bit) {
                    if ((flags & (1 << bit)) == 0) {
                        continue;
                    }
                    std::uint8_t unknown = 0;
                    std::string  scriptName;
                    std::string  fragmentName;
                    if (!reader.read(unknown) || !reader.readString(scriptName) || !reader.readString(fragmentName)) {
                        return false;
                    }
                    (bit == 0 ? argRecord.beginFragment : argRecord.endFragment) = fragmentName;
                }
            }
            // One quest property owns the stage values; none means the owner quest; several cannot be
            // paired with their values, so each is listed with an unknown stage.
            if (quests.size() <= 1) {
                auto* target = quests.empty() ? argOwner : quests.front();
                for (const auto& [name, value] : stages) {
                    argRecord.stageSets.push_back({target, value, name.find("begin") == std::string::npos});
                }
                if (stages.empty() && !quests.empty() && quests.front() != argOwner) {
                    argRecord.stageSets.push_back({quests.front(), std::nullopt, true});
                }
            } else {
                for (auto* quest : quests) {
                    argRecord.stageSets.push_back({quest, std::nullopt, true});
                }
            }
            return true;
        }

        // Finds argPath's top-level DIAL group by its group headers, reads that whole group into memory in
        // one read, and maps each INFO's raw FormID to its file offset. File I/O only: any thread.
        bool indexInfoOffsets(const std::string& argPath, std::unordered_map<std::uint32_t, std::uint64_t>& argOffsets) {
            std::ifstream file(argPath, std::ios::binary);
            if (!file) {
                return false;
            }
            file.seekg(0, std::ios::end);
            const auto   fileSize = static_cast<std::uint64_t>(file.tellg());
            RecordHeader header;
            if (!readHeader(file, 0, header)) {
                return false;
            }
            std::uint64_t position = sizeof(RecordHeader) + header.size;
            while (position + sizeof(RecordHeader) <= fileSize && readHeader(file, position, header)) {
                if (header.type != signature("GRUP") || header.size < sizeof(RecordHeader) || position + header.size > fileSize) {
                    return false;
                }
                if (header.formId != 0 || header.flags != signature("DIAL")) {
                    position += header.size;
                    continue;
                }
                std::vector<std::uint8_t> group(header.size);
                file.clear();
                file.seekg(static_cast<std::streamoff>(position));
                file.read(reinterpret_cast<char*>(group.data()), static_cast<std::streamsize>(group.size()));
                if (file.gcount() != static_cast<std::streamsize>(group.size())) {
                    return false;
                }
                // Walks the group in memory: topic groups (type 7) hold the INFO records.
                const auto headerAt = [&group](std::uint64_t argAt, RecordHeader& argOut) {
                    if (argAt + sizeof(RecordHeader) > group.size()) {
                        return false;
                    }
                    std::memcpy(&argOut, group.data() + argAt, sizeof(RecordHeader));
                    return true;
                };
                std::uint64_t inner = sizeof(RecordHeader);
                while (headerAt(inner, header)) {
                    if (header.type != signature("GRUP")) {
                        inner += sizeof(RecordHeader) + header.size;
                        continue;
                    }
                    if (header.size < sizeof(RecordHeader)) {
                        return false;
                    }
                    if (header.formId == 7) {
                        const auto groupEnd = inner + header.size;
                        auto       record = inner + sizeof(RecordHeader);
                        while (record < groupEnd && headerAt(record, header)) {
                            if (header.type == signature("INFO")) {
                                argOffsets[header.formId] = position + record;
                                record += sizeof(RecordHeader) + header.size;
                            } else if (header.type == signature("GRUP")) {
                                record += std::max<std::uint64_t>(header.size, sizeof(RecordHeader));
                            } else {
                                record += sizeof(RecordHeader) + header.size;
                            }
                        }
                        inner = groupEnd;
                    } else {
                        inner += header.size;
                    }
                }
                return true;
            }
            return true;
        }

        // True when argText is valid UTF-8 with no control characters.
        bool plainText(const std::string& argText) {
            std::size_t index = 0;
            while (index < argText.size()) {
                const auto  lead = static_cast<unsigned char>(argText[index]);
                std::size_t length = 0;
                if (lead < 0x80) {
                    length = 1;
                } else if ((lead >> 5) == 0x6) {
                    length = 2;
                } else if ((lead >> 4) == 0xE) {
                    length = 3;
                } else if ((lead >> 3) == 0x1E) {
                    length = 4;
                }
                if (length == 0 || index + length > argText.size() || (length == 1 && (lead < 32 || lead == 127))) {
                    return false;
                }
                for (std::size_t next = 1; next < length; ++next) {
                    if ((static_cast<unsigned char>(argText[index + next]) & 0xC0) != 0x80) {
                        return false;
                    }
                }
                index += length;
            }
            return true;
        }

        // Counts UTF-8 characters.
        std::size_t characters(const std::string& argText) {
            return static_cast<std::size_t>(std::count_if(argText.begin(), argText.end(), [](char argChar) { return (static_cast<unsigned char>(argChar) & 0xC0) != 0x80; }));
        }

        // True when argType, or a script it extends, has a member function named argName.
        bool scriptHasFunction(const RE::BSScript::ObjectTypeInfo* argType, const std::string& argName) {
            for (auto* type = argType; type; type = type->GetParent()) {
                const auto* functions = type->GetMemberFuncIter();
                for (std::uint32_t index = 0; functions && index < type->GetNumMemberFuncs(); ++index) {
                    const auto& function = functions[index].func;
                    if (function && _stricmp(function->GetName().c_str(), argName.c_str()) == 0) {
                        return true;
                    }
                }
            }
            return false;
        }

        // Callback of a dispatched Papyrus call: runs argDone (on the VM thread) when the call returned.
        class CallDone final : public RE::BSScript::IStackCallbackFunctor {
        public:
            explicit CallDone(std::function<void()> argDone) : done(std::move(argDone)) {}

            // The call returned; its value is not used.
            void operator()(RE::BSScript::Variable) override {
                if (done) {
                    done();
                }
            }

            // No object is bound to this callback.
            void SetObject(const RE::BSTSmartPointer<RE::BSScript::Object>&) override {}

        private:
            std::function<void()> done;
        };

        // Queues argWork as a game task; logs when there is no task interface.
        void onGameThread(std::function<void()> argWork) {
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                spdlog::warn("quest_dialogue_task_refused reason=no_task_interface");
                return;
            }
            GameTask::add(tasks, std::move(argWork));
        }

        // Resolve a form or its quest alias, then require a bound script or a compatible native object.
        bool setObjectProperty(RE::BSScript::Variable& argVariable, const QuestDialogue::ScriptProperty& argProperty,
            const RE::BSScript::TypeInfo& argDeclared) {
            auto* form = argProperty.form;
            auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
            auto* policy = vm ? vm->GetObjectHandlePolicy() : nullptr;
            const auto* declaredClass = argDeclared.IsObject() ? argDeclared.GetTypeInfo() : nullptr;
            if (!policy || !form || !declaredClass || argProperty.alias < -1) {
                return false;
            }
            // An alias property holds the alias itself, even when it has no assigned reference yet.
            const void* source = form;
            auto typeId = static_cast<RE::VMTypeID>(form->GetFormType());
            if (argProperty.alias >= 0) {
                auto* quest = form->As<RE::TESQuest>();
                if (!quest) {
                    return false;
                }
                const auto found = std::ranges::find_if(quest->aliases, [&](const auto* alias) {
                    return alias && alias->owningQuest == quest && alias->aliasID == static_cast<std::uint32_t>(argProperty.alias);
                });
                if (found == quest->aliases.end()) {
                    return false;
                }
                source = *found;
                typeId = (*found)->GetVMTypeID();
            }
            const auto handle = policy->GetHandleForObject(typeId, source);
            RE::BSTSmartPointer<RE::BSScript::Object> object;
            if (!vm->FindBoundObject(handle, declaredClass->GetName(), object) || !object) {
                RE::BSScript::Variable native;
                RE::BSScript::PackHandle(&native, source, typeId);
                object = native.GetObject();
                bool matches = false;
                for (const auto* type = object ? object->GetTypeInfo() : nullptr; type && !matches; type = type->GetParent()) {
                    matches = _stricmp(type->GetName(), declaredClass->GetName()) == 0;
                }
                if (!matches) {
                    return false;
                }
            }
            argVariable.SetObject(object, argDeclared.GetRawType());
            return true;
        }

        // Skyrim binds a topic info's fragment script only while it plays the info itself. This creates an
        // object of argType, gives it every property value the VMAD sets, and binds it to the info's handle,
        // as the game does. Null, with nothing bound, when any value cannot be set as the game would set it.
        RE::BSTSmartPointer<RE::BSScript::Object> bindForRun(RE::BSScript::ObjectTypeInfo& argType, RE::VMHandle argHandle,
            const QuestDialogue::FragmentRecord& argRecord, const char*& argRefusal) {
            auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
            auto* policy = vm ? vm->GetObjectHandlePolicy() : nullptr;
            auto* binder = vm ? vm->GetObjectBindPolicy() : nullptr;
            RE::BSTSmartPointer<RE::BSScript::Object> object;
            if (!policy || !binder || !policy->IsHandleObjectAvailable(argHandle)) {
                argRefusal = "handle_unavailable";
                return nullptr;
            }
            if (argRecord.unsupportedProperty) {
                argRefusal = "array_property";
                return nullptr;
            }
            if (!vm->CreateObject(argType.GetName(), object) || !object) {
                argRefusal = "create_failed";
                return nullptr;
            }
            const auto* declared = argType.GetPropertyIter();
            for (const auto& property : argRecord.properties) {
                const RE::BSScript::TypeInfo* type = nullptr;
                for (std::uint32_t index = 0; declared && index < argType.GetNumProperties(); ++index) {
                    if (_stricmp(declared[index].name.c_str(), property.name.c_str()) == 0) {
                        type = &declared[index].info.type;
                        break;
                    }
                }
                auto* variable = type ? object->GetProperty(RE::BSFixedString(property.name.c_str())) : nullptr;
                bool  set = variable != nullptr;
                if (set && property.type == PROPERTY_OBJECT) {
                    // Only an explicit None can omit the referenced form.
                    set = (property.alias == -1 && property.objectRaw == 0) || setObjectProperty(*variable, property, *type);
                } else if (set && property.type == PROPERTY_STRING) {
                    variable->SetString(property.text);
                } else if (set && property.type == PROPERTY_INT) {
                    variable->SetSInt(property.intValue);
                } else if (set && property.type == PROPERTY_FLOAT) {
                    variable->SetFloat(property.floatValue);
                } else if (set && property.type == PROPERTY_BOOL) {
                    variable->SetBool(property.boolValue);
                }
                if (!set) {
                    spdlog::warn("quest_dialogue_property_unset script={} property={} type={}", argRecord.script, property.name, property.type);
                    argRefusal = "property_unset";
                    return nullptr;
                }
            }
            binder->BindObject(object, argHandle);
            return object;
        }
    }

    QuestDialogue& QuestDialogue::get() {
        // One reader for the process; its index is built once at data load.
        static QuestDialogue instance;
        return instance;
    }

    void QuestDialogue::buildIndex() {
        // Groups every topic by its owner quest and remembers which topics start a branch. The plugins
        // that win a player quest line are noted here, on the main thread; their files are scanned on a
        // background thread, which only reads files.
        auto* data = RE::TESDataHandler::GetSingleton();
        if (!data || !topicsByQuest.empty()) {
            if (!data) {
                spdlog::warn("quest_dialogue_index_failed reason=no_data_handler");
            }
            return;
        }
        const auto                      started = std::chrono::steady_clock::now();
        std::size_t                     topicCount = 0;
        std::unordered_set<std::string> files;
        for (auto* topic : data->GetFormArray<RE::TESTopic>()) {
            if (!topic || !topic->ownerQuest) {
                continue;
            }
            topicsByQuest[topic->ownerQuest].push_back(topic);
            ++topicCount;
            if (topic->data.type.get() != RE::DIALOGUE_TYPE::kPlayerDialogue || !topic->topicInfos) {
                continue;
            }
            for (std::uint32_t index = 0; index < topic->numTopicInfos; ++index) {
                auto* info = topic->topicInfos[index];
                const auto* winner = info ? info->GetFile(-1) : nullptr;
                if (winner) {
                    files.insert(std::string("Data/") + winner->fileName);
                }
            }
        }
        for (auto* branch : data->GetFormArray<RE::BGSDialogueBranch>()) {
            if (branch && branch->startingTopic) {
                branchStartFlags[branch->startingTopic] = branch->flags.underlying();
            }
        }
        const auto elapsed = std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::steady_clock::now() - started).count();
        spdlog::info("quest_dialogue_index quests={} topics={} branches={} plugins={} ms={}", topicsByQuest.size(), topicCount,
            branchStartFlags.size(), files.size(), elapsed);
        std::thread([files = std::vector<std::string>(files.begin(), files.end())]() mutable { get().indexFiles(std::move(files)); }).detach();
    }

    void QuestDialogue::indexFiles(std::vector<std::string> argFiles) {
        // Each file is read once, its DIAL group in one buffered read; the tables are published together.
        const auto started = std::chrono::steady_clock::now();
        std::unordered_map<std::string, std::unordered_map<std::uint32_t, std::uint64_t>> tables;
        std::size_t                                                                         infos = 0;
        std::size_t                                                                         failed = 0;
        for (auto& path : argFiles) {
            auto& table = tables[path];
            if (!indexInfoOffsets(path, table)) {
                ++failed;
            }
            infos += table.size();
        }
        {
            std::lock_guard lock(recordMutex);
            infoOffsets = std::move(tables);
        }
        offsetsReady = true;
        const auto elapsed = std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::steady_clock::now() - started).count();
        spdlog::info("quest_dialogue_plugins_indexed plugins={} infos={} failed={} ms={}", argFiles.size(), infos, failed, elapsed);
    }

    bool QuestDialogue::evaluate(const RE::TESCondition& argConditions, RE::Actor* argSpeaker, RE::TESQuest* argQuest) {
        // The speaker is the subject and the player the target, as in the dialogue menu. The quest is
        // set so alias conditions resolve (TESCondition::IsTrue does not set it). OR binds tighter than
        // AND: consecutive OR items form one group, as the game evaluates them.
        auto*                    player = RE::PlayerCharacter::GetSingleton();
        RE::ConditionCheckParams params(argSpeaker, player);
        params.quest = argQuest;
        bool pendingOr = false;
        bool orValue = false;
        for (auto* item = argConditions.head; item; item = item->next) {
            const bool value = item->IsTrue(params);
            if (item->data.flags.isOR) {
                orValue = orValue || value;
                pendingOr = true;
                continue;
            }
            const bool group = pendingOr ? (orValue || value) : value;
            if (!group) {
                return false;
            }
            pendingOr = false;
            orValue = false;
        }
        return pendingOr ? orValue : true;
    }

    bool QuestDialogue::conditionsPass(RE::TESTopicInfo* argInfo, RE::Actor* argSpeaker, RE::TESQuest* argQuest) {
        // The quest's own dialogue conditions (QUST CTDA) gate every one of its lines, as in the menu.
        return evaluate(argQuest->objConditions, argSpeaker, argQuest) && evaluate(argInfo->objConditions, argSpeaker, argQuest);
    }

    QuestDialogue::FragmentRecord QuestDialogue::record(RE::TESTopicInfo* argInfo) {
        // The offsets come from the background index; then the VMAD, TCLT and RNAM subrecords of this one
        // INFO are read from the file that wins it. A compressed record is not read. Before the index is
        // ready nothing is cached, so the record is read once it is.
        if (!offsetsReady.load()) {
            return {};
        }
        std::lock_guard lock(recordMutex);
        const auto      cached = records.find(argInfo->GetFormID());
        if (cached != records.end()) {
            return cached->second;
        }
        auto&       entry = records[argInfo->GetFormID()];
        auto*       winner = argInfo->GetFile(-1);
        const auto* owner = argInfo->GetFile(0);
        auto*       ownerQuest = argInfo->parentTopic ? argInfo->parentTopic->ownerQuest : nullptr;
        if (!winner || !owner) {
            return entry;
        }
        std::uint32_t index = winner->masterCount;
        for (std::uint32_t master = 0; master < winner->masterCount && winner->masterPtrs; ++master) {
            if (winner->masterPtrs[master] == owner) {
                index = master;
                break;
            }
        }
        const std::uint32_t raw = (index << 24) | argInfo->GetLocalFormID();
        const std::string   path = std::string("Data/") + winner->fileName;
        auto                offsets = infoOffsets.find(path);
        if (offsets == infoOffsets.end()) {
            // A plugin the data-load scan did not see (none should exist); scanned here once, buffered.
            const auto started = std::chrono::steady_clock::now();
            offsets = infoOffsets.emplace(path, std::unordered_map<std::uint32_t, std::uint64_t>{}).first;
            const bool indexed = indexInfoOffsets(path, offsets->second);
            const auto elapsed = std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::steady_clock::now() - started).count();
            spdlog::info("quest_dialogue_plugin_indexed file={} ok={} infos={} ms={}", winner->fileName, indexed, offsets->second.size(), elapsed);
        }
        const auto offset = offsets->second.find(raw);
        if (offset == offsets->second.end()) {
            spdlog::warn("quest_dialogue_record_missing info={:08X} file={}", argInfo->GetFormID(), winner->fileName);
            return entry;
        }
        std::ifstream file(path, std::ios::binary);
        RecordHeader  header;
        if (!file || !readHeader(file, offset->second, header)) {
            return entry;
        }
        entry.found = true;
        if ((header.flags & COMPRESSED_FLAG) != 0) {
            return entry;
        }
        std::vector<std::uint8_t> bytes(header.size);
        file.read(reinterpret_cast<char*>(bytes.data()), header.size);
        if (file.gcount() != static_cast<std::streamsize>(header.size)) {
            return entry;
        }
        entry.readable = true;
        std::size_t   position = 0;
        std::uint32_t bigSize = 0;
        while (position + 6 <= bytes.size()) {
            std::uint32_t type = 0;
            std::uint16_t size16 = 0;
            std::memcpy(&type, bytes.data() + position, 4);
            std::memcpy(&size16, bytes.data() + position + 4, 2);
            position += 6;
            std::uint32_t size = size16;
            if (type == signature("XXXX")) {
                if (position + 4 <= bytes.size()) {
                    std::memcpy(&bigSize, bytes.data() + position, 4);
                }
                position += size;
                continue;
            }
            if (bigSize != 0) {
                size = bigSize;
                bigSize = 0;
            }
            if (position + size > bytes.size()) {
                break;
            }
            const auto* payload = bytes.data() + position;
            if (type == signature("VMAD")) {
                if (!parseInfoVmad(payload, size, winner, ownerQuest, entry)) {
                    entry.readable = false;
                    spdlog::warn("quest_dialogue_vmad_unreadable info={:08X}", argInfo->GetFormID());
                }
            } else if (type == signature("TCLT") && size == 4) {
                std::uint32_t linked = 0;
                std::memcpy(&linked, payload, 4);
                if (auto* form = resolveRaw(winner, linked)) {
                    entry.linkedTopics.push_back(form->GetFormID());
                }
            } else if (type == signature("RNAM")) {
                if (winner->IsLocalized() && size == 4) {
                    std::memcpy(&entry.promptId, payload, sizeof(entry.promptId));
                } else {
                    entry.promptText.assign(reinterpret_cast<const char*>(payload), size);
                    entry.promptText.erase(std::find(entry.promptText.begin(), entry.promptText.end(), '\0'), entry.promptText.end());
                }
            }
            position += size;
        }
        return entry;
    }

    QuestDialogue::FragmentState QuestDialogue::fragmentState(const FragmentRecord& argRecord) {
        // An unread record is unresolved. A script type that is already loaded is checked for the named
        // functions; one that is not loaded yet is trusted until the run loads it.
        if (!argRecord.found || !argRecord.readable) {
            return FragmentState::UNRESOLVED;
        }
        if (argRecord.beginFragment.empty() && argRecord.endFragment.empty()) {
            return FragmentState::NONE;
        }
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || argRecord.script.empty()) {
            return FragmentState::UNRESOLVED;
        }
        RE::BSTSmartPointer<RE::BSScript::ObjectTypeInfo> type;
        if (!vm->GetScriptObjectTypeNoLoad1(RE::BSFixedString(argRecord.script.c_str()), type) || !type) {
            return FragmentState::RESOLVED;
        }
        for (const auto* name : {&argRecord.beginFragment, &argRecord.endFragment}) {
            if (!name->empty() && !scriptHasFunction(type.get(), *name)) {
                return FragmentState::MISSING_FUNCTION;
            }
        }
        return FragmentState::RESOLVED;
    }

    std::string QuestDialogue::promptFor(RE::TESQuest* argQuest, RE::TESTopic* argTopic, const FragmentRecord& argRecord) const {
        // Use the localized topic only when the selected info has no text of its own.
        std::string raw = argRecord.promptText;
        if (raw.empty()) {
            raw = Text::from(argTopic->GetFullName());
        }
        if (raw.empty()) {
            return {};
        }
        if (raw.find('<') != std::string::npos) {
            // The journal's own text expansion fills <Alias=...> tags from the running quest.
            using Expand = void (*)(RE::BSString*, const RE::TESQuest*, std::uint32_t);
            const REL::Relocation<Expand> expand{RELOCATION_ID(23429, 23897)};
            RE::BSString                  resolved(raw.c_str());
            expand(&resolved, argQuest, 0);
            raw = Text::from(resolved.c_str());
        }
        if (raw.empty() || raw.find_first_of("<>") != std::string::npos || !plainText(raw) || characters(raw) > MAX_PROMPT_CHARS) {
            return {};
        }
        return raw;
    }

    std::vector<QuestDialogue::Option> QuestDialogue::list(RE::Actor* argSpeaker, std::size_t& argDropped) {
        // For each running quest, each player-dialogue topic the menu can reach gives at most one line:
        // its first info whose conditions pass, as the menu picks it, so a speech check stays the game's.
        // Say-once lines already said are skipped. When a blocking branch is offered the menu shows only
        // blocking topics, so only those are kept.
        std::vector<Option> options;
        argDropped = 0;
        if (!argSpeaker) {
            return options;
        }
        const auto  linkedEntry = linkedBySpeaker.find(argSpeaker->GetFormID());
        const auto* linked = linkedEntry == linkedBySpeaker.end() ? nullptr : &linkedEntry->second;
        std::unordered_set<RE::BGSDialogueBranch*> blocking;
        std::unordered_set<RE::BGSDialogueBranch*> continuing;
        std::unordered_set<RE::TESTopic*> replies;
        std::vector<std::pair<RE::TESTopic*, Reach>> candidates;
        for (auto& [quest, topics] : topicsByQuest) {
            // The quest's own dialogue conditions gate all of its lines, so they are checked once here.
            if (!quest->IsRunning() || !evaluate(quest->objConditions, argSpeaker, quest)) {
                continue;
            }
            candidates.clear();
            for (auto* topic : topics) {
                if (topic->data.type.get() != RE::DIALOGUE_TYPE::kPlayerDialogue || !topic->topicInfos) {
                    continue;
                }
                Reach      reach = Reach::OTHER;
                const auto branch = branchStartFlags.find(topic);
                if (linked && std::find(linked->begin(), linked->end(), topic->GetFormID()) != linked->end()) {
                    reach = Reach::LINKED;
                } else if (branch != branchStartFlags.end() && (branch->second & BRANCH_BLOCKING) != 0) {
                    reach = Reach::BLOCKING;
                } else if (branch != branchStartFlags.end() && (branch->second & BRANCH_TOP_LEVEL) != 0) {
                    reach = Reach::TOP_LEVEL;
                }
                if (reach != Reach::OTHER) {
                    candidates.emplace_back(topic, reach);
                }
            }
            // Copy each entry before appending any children. A topic is visited at most once.
            for (std::size_t i = 0; i < candidates.size(); ++i) {
                const auto [topic, reach] = candidates[i];
                RE::TESTopicInfo* chosen = nullptr;
                for (std::uint32_t index = 0; index < topic->numTopicInfos; ++index) {
                    auto* info = topic->topicInfos[index];
                    if (!info || (info->data.flags.all(RE::TOPIC_INFO_DATA::TOPIC_INFO_FLAGS::kSayOnce) && info->saidOnce)) {
                        continue;
                    }
                    if (evaluate(info->objConditions, argSpeaker, quest)) {
                        chosen = info;
                        break;
                    }
                }
                if (!chosen) {
                    continue;
                }
                auto fragment = record(chosen);
                if (fragment.promptId) {
                    fragment.promptText = localizedPrompt(chosen->GetFile(-1), fragment.promptId);
                    if (fragment.promptText.empty()) {
                        ++argDropped;
                        continue;
                    }
                }
                Option     option;
                option.quest = quest;
                option.topic = topic;
                option.info = chosen;
                option.prompt = promptFor(quest, topic, fragment);
                auto* branch = topic->ownerBranch;
                if (branch && reach == Reach::BLOCKING) {
                    blocking.insert(branch);
                }
                // A silent greeting can link straight to the player's real choices. Never bypass a
                // script, a flagged line, an explicit prompt or a link into a different branch.
                option.fragment = fragmentState(fragment);
                if (branch && option.fragment == FragmentState::NONE && !fragment.linkedTopics.empty() &&
                    !fragment.promptId && fragment.promptText.empty() &&
                    chosen->data.flags.underlying() == 0 &&
                    (option.prompt == "..." || option.prompt == "\xE2\x80\xA6" ||
                        (option.prompt.empty() && Text::from(topic->GetFullName()).empty()))) {
                    for (const auto id : fragment.linkedTopics) {
                        auto* child = RE::TESForm::LookupByID<RE::TESTopic>(id);
                        if (!child || child->ownerQuest != quest || child->ownerBranch != branch || !child->topicInfos ||
                            child->data.type.get() != RE::DIALOGUE_TYPE::kPlayerDialogue || branchStartFlags.contains(child) ||
                            std::ranges::any_of(candidates, [child](const auto& argEntry) { return argEntry.first == child; })) {
                            continue;
                        }
                        candidates.emplace_back(child, reach);
                    }
                    continue;
                }
                if (option.prompt.empty()) {
                    ++argDropped;
                    continue;
                }
                // The game marks speech checks in the prompt; the check itself is the info's condition.
                const auto prompt = lower(option.prompt);
                option.speechCheck = "none";
                if (prompt.find("(persuade)") != std::string::npos) {
                    option.speechCheck = "persuade";
                } else if (prompt.find("(intimidate)") != std::string::npos) {
                    option.speechCheck = "intimidate";
                } else if (prompt.find("(bribe)") != std::string::npos) {
                    option.speechCheck = "bribe";
                }
                if (option.fragment == FragmentState::NONE && !fragment.linkedTopics.empty() && option.speechCheck == "none") {
                    option.fragment = FragmentState::LINK;
                }
                if (option.fragment == FragmentState::RESOLVED) {
                    option.stageSets = fragment.stageSets;
                }
                // Blocking first, then reachable lines with a fragment, then any typed quest.
                option.rank = (reach == Reach::BLOCKING ? 1000 : 500) + (option.fragment == FragmentState::RESOLVED ? 100 : 0) +
                    (quest->GetType() != RE::QUEST_DATA::Type::kNone ? 50 : 0);
                if (branch && reach == Reach::LINKED) {
                    continuing.insert(branch);
                    replies.insert(topic);
                }
                options.push_back(std::move(option));
            }
        }
        // Once inside a blocking conversation, keep its current replies instead of reopening
        // the greeting. Unrelated topics stay hidden until the blocking conversation ends.
        std::erase_if(options, [&](const Option& argOption) {
            auto* branch = argOption.topic->ownerBranch;
            return (!blocking.empty() && !blocking.contains(branch)) ||
                (blocking.contains(branch) && continuing.contains(branch) && !replies.contains(argOption.topic));
        });
        std::stable_sort(options.begin(), options.end(), [](const Option& argLeft, const Option& argRight) { return argLeft.rank > argRight.rank; });
        if (options.size() > MAX_OPTIONS) {
            argDropped += options.size() - MAX_OPTIONS;
            options.resize(MAX_OPTIONS);
        }
        return options;
    }

    void QuestDialogue::noteLineEnded(RE::FormID argSpeakerId, RE::TESTopicInfo* argInfo) {
        // The menu offers a player line's linked topics (TCLT) next and nothing else from its branch, so
        // the speaker's entry is replaced, with no links too. Other topic types do not change it.
        const auto* topic = argInfo ? argInfo->parentTopic : nullptr;
        if (argSpeakerId == 0 || !topic || topic->data.type.get() != RE::DIALOGUE_TYPE::kPlayerDialogue) {
            return;
        }
        linkedBySpeaker[argSpeakerId] = record(argInfo).linkedTopics;
    }

    void QuestDialogue::clearLinks() {
        // A load starts every conversation fresh.
        linkedBySpeaker.clear();
    }

    QuestDialogue::RunOutcome QuestDialogue::runFragments(RE::Actor* argSpeaker, RE::TESTopicInfo* argInfo, std::uint64_t argEpoch,
        std::function<void(bool)> argDone) {
        // Finds the TIF script bound to the info, or binds one for this run (bindForRun), and calls its
        // begin fragment, then its end fragment once the begin call returned, each with the speaker as
        // akSpeakerRef. A function the script lacks is skipped, as the game skips it; when neither exists
        // nothing runs. A say-once info is then marked said, which the save keeps through the change flag.
        // A refused dispatch is reported: the begin one as UNAVAILABLE, the end one through argDone(false).
        // A binding made for the run is released when the run ends, however it ends.
        const auto fragment = record(argInfo);
        auto*      vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        auto*      policy = vm ? vm->GetObjectHandlePolicy() : nullptr;
        if (!vm || !policy) {
            return RunOutcome::UNAVAILABLE;
        }
        const auto infoId = argInfo->GetFormID();
        const auto speakerId = argSpeaker->GetFormID();
        auto       runBinding = std::make_shared<RE::BSTSmartPointer<RE::BSScript::Object>>();
        const auto release = [runBinding]() {
            auto* machine = RE::BSScript::Internal::VirtualMachine::GetSingleton();
            if (*runBinding && machine) {
                machine->UnbindObject(*runBinding);
            }
            runBinding->reset();
        };
        argDone = [release, done = std::move(argDone)](bool argFinished) {
            release();
            if (done) {
                done(argFinished);
            }
        };
        auto finish = [infoId, speakerId, argEpoch, linked = fragment.linkedTopics, argDone]() {
            onGameThread([infoId, speakerId, argEpoch, linked, argDone]() {
                if (LoadEpoch::current() != argEpoch) {
                    spdlog::info("quest_dialogue_run_stopped step=mark_said reason=game_replaced info={:08X}", infoId);
                    if (argDone) {
                        argDone(false);
                    }
                    return;
                }
                auto* info = RE::TESForm::LookupByID<RE::TESTopicInfo>(infoId);
                if (info && info->data.flags.all(RE::TOPIC_INFO_DATA::TOPIC_INFO_FLAGS::kSayOnce)) {
                    info->saidOnce = true;
                    info->AddChange(RE::TESTopicInfo::ChangeFlags::kSaidOnce);
                }
                get().linkedBySpeaker[speakerId] = linked;
                if (argDone) {
                    argDone(true);
                }
            });
        };
        if (fragment.beginFragment.empty() && fragment.endFragment.empty()) {
            finish();
            return RunOutcome::NO_FRAGMENT;
        }
        RE::BSTSmartPointer<RE::BSScript::ObjectTypeInfo> type;
        if (!vm->GetScriptObjectType1(RE::BSFixedString(fragment.script.c_str()), type) || !type) {
            spdlog::warn("quest_dialogue_run_refused reason=script_unknown info={:08X} script={}", infoId, fragment.script);
            return RunOutcome::UNAVAILABLE;
        }
        std::string begin = fragment.beginFragment;
        std::string end = fragment.endFragment;
        for (auto* name : {&begin, &end}) {
            if (!name->empty() && !scriptHasFunction(type.get(), *name)) {
                spdlog::warn("quest_dialogue_fragment_missing info={:08X} script={} function={}", infoId, fragment.script, *name);
                name->clear();
            }
        }
        if (begin.empty() && end.empty()) {
            // The game would not run them either: running nothing is the vanilla result.
            return RunOutcome::MISSING_FUNCTION;
        }
        const auto                                handle = policy->GetHandleForObject(RE::FormType::Info, argInfo);
        RE::BSTSmartPointer<RE::BSScript::Object> object;
        if (!vm->FindBoundObject(handle, fragment.script.c_str(), object) || !object) {
            const char* refusal = nullptr;
            object = bindForRun(*type, handle, fragment, refusal);
            if (!object) {
                spdlog::warn("quest_dialogue_run_refused reason=unbound detail={} info={:08X} script={}", refusal ? refusal : "none", infoId,
                    fragment.script);
                return RunOutcome::UNBOUND;
            }
            *runBinding = object;
            spdlog::info("quest_dialogue_bound_for_run info={:08X} script={} properties={}", infoId, fragment.script, fragment.properties.size());
        }
        // One call: dispatches argFragment on the bound script, then argNext once it returned; false when
        // the script engine refused it.
        auto call = [object, speakerId, infoId](const std::string& argFragment, std::function<void()> argNext) mutable {
            auto* machine = RE::BSScript::Internal::VirtualMachine::GetSingleton();
            auto* speaker = RE::TESForm::LookupByID<RE::TESObjectREFR>(speakerId);
            RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> done{new CallDone(std::move(argNext))};
            auto*      args = RE::MakeFunctionArguments(std::move(speaker));
            const bool queued = machine && machine->DispatchMethodCall(object, argFragment.c_str(), args, done);
            spdlog::info("quest_dialogue_fragment_dispatched info={:08X} fragment={} queued={}", infoId, argFragment, queued);
            return queued;
        };
        auto endStep = [call, end, finish, infoId, argEpoch, argDone]() mutable {
            if (end.empty()) {
                finish();
                return;
            }
            onGameThread([call, end, finish, infoId, argEpoch, argDone]() mutable {
                if (LoadEpoch::current() != argEpoch) {
                    spdlog::info("quest_dialogue_run_stopped step=end reason=game_replaced info={:08X}", infoId);
                    if (argDone) {
                        argDone(false);
                    }
                    return;
                }
                if (!call(end, finish) && argDone) {
                    argDone(false);
                }
            });
        };
        if (begin.empty()) {
            endStep();
            return RunOutcome::QUEUED;
        }
        if (!call(begin, endStep)) {
            release();
            return RunOutcome::UNAVAILABLE;
        }
        return RunOutcome::QUEUED;
    }

    QuestDialogue::RunOutcome QuestDialogue::runSay(RE::Actor* argSpeaker, RE::TESTopicInfo* argInfo) {
        // ObjectReference.Say through CHIM_Helpers.SayTopic; the topic event that follows shows which
        // info the game picked, and its fragments run the normal way.
        auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
        if (!vm || !argInfo->parentTopic) {
            return RunOutcome::UNAVAILABLE;
        }
        RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> none;
        auto* args = RE::MakeFunctionArguments(static_cast<RE::TESObjectREFR*>(argSpeaker), static_cast<RE::TESTopic*>(argInfo->parentTopic));
        return vm->DispatchStaticCall(SAY_SCRIPT, SAY_FUNCTION, args, none) ? RunOutcome::QUEUED : RunOutcome::UNAVAILABLE;
    }
}
