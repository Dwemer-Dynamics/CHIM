// Owns narrator state for the active load and snapshots its immutable manifest reference.
#pragma once

#include "core/LoadEpoch.h"
#include "core/Uuid.h"

#include <nlohmann/json.hpp>

#include <array>
#include <limits>
#include <memory>
#include <string>
#include <utility>
#include <vector>

namespace chim {
    class NarratorCheckpoint {
    public:
        // narratorId, definitionId and name describe the selected narrator and are empty when none is selected.
        // addressedId names the unselected narrator talked to, whose private history the server returned, if any. book
        // is the private narrator reading this exact token reports, {"rid","status"}, or null when it names none.
        struct Manifest {
            std::string token;
            std::string narratorId;
            std::string definitionId;
            std::string name;
            nlohmann::json narrators;
            nlohmann::json history;
            std::string addressedId;
            nlohmann::json addressedHistory;
            nlohmann::json book;
            // True only when the server sent a valid narrator_context object, an empty one included: that server
            // stores the narrator prompt texts. A server from before them sends none, and this stays false.
            bool promptTexts = false;
            // True only when the server sent read_all_history_supported exactly true with a valid
            // narrator_history_access object, an empty one included. A server from before that pair sends
            // neither, and this stays false.
            bool readAllHistory = false;
            // The chorus the server reported with this answer: the selected narrator (the lead voice) first, then the
            // other ordinary entries the player invited. Read from the playthrough's preferences when the answer was
            // made, so it only decides whether the chat offers the whole chorus. Empty from a server without it.
            std::vector<std::string> chorus;
            // With two or more members, the chorus's shared dialogue up to this token, oldest first, as the server
            // labelled it: {role, speaker, body} lines, or one text of "speaker: body" lines. Shown, never sent back.
            nlohmann::json chorusHistory = nlohmann::json::array();
            // The selected narrator's last generated fields on this branch, shown separately from authored text.
            nlohmann::json dynamicProfile = nlohmann::json::object();
        };

        struct Operation {
            LoadSession session;
            std::uint64_t generation;
            std::string parent;
            std::shared_ptr<const Manifest> applied;
        };

        static constexpr std::uint32_t RECORD_TYPE = 'NRTR';
        static constexpr std::uint32_t RECORD_VERSION = 1;

        // Freeze the full binding and parent before starting external work. An expected target is
        // "entry/definition": the selected narrator, or with argObject another narrator that is not selected, never
        // the other.
        static std::optional<Operation> begin(const LoadSession& argSession, bool argExclusive = false,
            std::optional<std::string_view> argExpectedParent = {}, std::string_view argExpectedTarget = {}, bool argObject = false) {
            std::lock_guard lock(mutex);
            if (!session || *session != argSession || recordState == State::Invalid || exclusive ||
                (argExpectedParent && *argExpectedParent != token)) {
                return std::nullopt;
            }
            if (!argExpectedTarget.empty() || argObject) {
                const auto separator = argExpectedTarget.find('/');
                if (!manifest || separator == std::string_view::npos) {
                    return std::nullopt;
                }
                const auto id = argExpectedTarget.substr(0, separator);
                const auto definition = argExpectedTarget.substr(separator + 1);
                if (argObject) {
                    const auto entry = manifest->narrators.find(std::string(id));
                    if (entry == manifest->narrators.end() || !entry->is_object() || id == manifest->narratorId) {
                        return std::nullopt;
                    }
                    const auto bound = entry->find("definition_id");
                    if (bound == entry->end() || !bound->is_string() || bound->get_ref<const std::string&>() != definition) {
                        return std::nullopt;
                    }
                } else if (id.empty() || id != manifest->narratorId || definition != manifest->definitionId) {
                    return std::nullopt;
                }
            }
            if (!advance()) {
                return std::nullopt;
            }
            exclusive = argExclusive;
            busy = true;
            return Operation{*session, generation, token, manifest};
        }

        // Freeze an exclusive edit of one existing ordinary entry, the selected narrator or not. It is admitted
        // only while argExpectedParent is the applied token and the entry still has exactly argDefinition, so it
        // can never create an entry or follow a newer revision.
        static std::optional<Operation> beginEdit(const LoadSession& argSession, std::string_view argExpectedParent,
            std::string_view argNarrator, std::string_view argDefinition) {
            std::lock_guard lock(mutex);
            if (!session || *session != argSession || recordState == State::Invalid || exclusive || !manifest ||
                argExpectedParent.empty() || argExpectedParent != token || manifest->token != token) {
                return std::nullopt;
            }
            const auto entry = manifest->narrators.find(std::string(argNarrator));
            if (entry == manifest->narrators.end() || !entry->is_object()) {
                return std::nullopt;
            }
            const auto definition = entry->find("definition_id");
            if (definition == entry->end() || !definition->is_string() || definition->get_ref<const std::string&>() != argDefinition ||
                !advance()) {
                return std::nullopt;
            }
            exclusive = true;
            busy = true;
            return Operation{*session, generation, token, manifest};
        }

        // Freeze automatic work that follows argWitness only while nothing began since: the same load,
        // generation and parent, no exclusive work, and the selected narrator still exactly argNarrator with
        // argDefinition. Any manual turn, edit, selection or cancel since argWitness refuses it.
        static std::optional<Operation> beginIfIdle(const Operation& argWitness, std::string_view argNarrator, std::string_view argDefinition) {
            std::lock_guard lock(mutex);
            if (!matches(argWitness) || exclusive || !manifest || manifest->token != token || argNarrator.empty() ||
                manifest->narratorId != argNarrator || manifest->definitionId != argDefinition || !advance()) {
                return std::nullopt;
            }
            busy = true;
            return Operation{*session, generation, token, manifest};
        }

        // Reads the newest turn of argSession as a witness for beginIfIdle without beginning anything, so
        // automatic work decided after this read is refused if any turn, edit, selection or cancel follows.
        static std::optional<Operation> witness(const LoadSession& argSession) {
            std::lock_guard lock(mutex);
            if (!session || *session != argSession || recordState == State::Invalid || exclusive ||
                generation == std::numeric_limits<std::uint64_t>::max()) {
                return std::nullopt;
            }
            return Operation{*session, generation, token, manifest};
        }

        // The witnessed checkpoint only while no turn, edit, welcome or other operation is still open.
        static std::optional<Operation> idle(const LoadSession& argSession) {
            std::lock_guard lock(mutex);
            if (!session || *session != argSession || recordState == State::Invalid || exclusive || busy ||
                generation == std::numeric_limits<std::uint64_t>::max()) {
                return std::nullopt;
            }
            return Operation{*session, generation, token, manifest};
        }

        static std::shared_ptr<const Manifest> view(const LoadSession& argSession) {
            std::lock_guard lock(mutex);
            return session && *session == argSession ? manifest : nullptr;
        }

        static bool current(const Operation& argOperation) {
            std::lock_guard lock(mutex);
            return matches(argOperation);
        }

        static void abandon(const Operation& argOperation) {
            std::lock_guard lock(mutex);
            if (matches(argOperation)) {
                exclusive = false;
                busy = false;
                advance();
            }
        }

        // Call before stopping external work. An old load cannot cancel the current load.
        static void cancel(const LoadSession& argSession) {
            std::lock_guard lock(mutex);
            if (session && *session == argSession) {
                exclusive = false;
                busy = false;
                advance();
            }
        }

        // Cancels only while argGeneration is still the newest turn of this load, so a witness kept by a
        // finished turn can never cancel a later edit, selection or turn.
        static bool cancelGeneration(const LoadSession& argSession, std::uint64_t argGeneration) {
            std::lock_guard lock(mutex);
            if (!session || *session != argSession || generation != argGeneration || exclusive) {
                return false;
            }
            busy = false;
            return advance();
        }

        // The caller has resolved this exact saved token in the operation's playthrough.
        static bool restore(const Operation& argOperation, Manifest argManifest) {
            auto resolved = std::make_shared<const Manifest>(std::move(argManifest));
            std::lock_guard lock(mutex);
            if (!matches(argOperation) || recordState != State::Present || manifest || resolved->token != token) {
                return false;
            }
            manifest = std::move(resolved);
            exclusive = false;
            busy = false;
            return true;
        }

        // Refresh one addressed history at the same immutable token without changing the saved branch.
        static bool refresh(const Operation& argOperation, Manifest argView) {
            auto refreshed = std::make_shared<const Manifest>(std::move(argView));
            std::shared_ptr<const Manifest> previous;
            std::lock_guard lock(mutex);
            if (!matches(argOperation) || !manifest || refreshed->token != token ||
                refreshed->narratorId != manifest->narratorId || refreshed->definitionId != manifest->definitionId ||
                refreshed->name != manifest->name || refreshed->narrators != manifest->narrators ||
                refreshed->history != manifest->history) {
                return false;
            }
            previous = std::exchange(manifest, std::move(refreshed));
            exclusive = false;
            busy = false;
            return true;
        }

        // Drops the open mark when this operation is still current and nothing further will apply it.
        static void finish(const Operation& argOperation) {
            std::lock_guard lock(mutex);
            if (matches(argOperation)) {
                busy = false;
            }
        }

        // Apply a server-prepared immutable child only while its exact parent is still current.
        // argRelease is false when the caller continues with that same operation, such as input into generate.
        static bool apply(const Operation& argOperation, Manifest argChild, bool argRelease = true) {
            if (!Uuid::isValid(argChild.token) || argChild.token == argOperation.parent) {
                return false;
            }
            auto child = std::make_shared<const Manifest>(std::move(argChild));
            std::shared_ptr<const Manifest> previous;
            std::lock_guard lock(mutex);
            if (!matches(argOperation) || (recordState == State::Present && !manifest)) {
                return false;
            }
            token = child->token;
            previous = std::exchange(manifest, std::move(child));
            recordState = State::Present;
            exclusive = false;
            if (argRelease) {
                busy = false;
            }
            return true;
        }

        // Apply an authored child while argSession's generation and parent are still the witnessed ones.
        // The generation is left as it is, so an armed welcome keeps its witness until its parent is retargeted.
        static bool applyIdleChild(const LoadSession& argSession, std::uint64_t argGeneration, std::string_view argParent, Manifest argChild) {
            if (!Uuid::isValid(argChild.token) || argChild.token == argParent) {
                return false;
            }
            auto child = std::make_shared<const Manifest>(std::move(argChild));
            std::lock_guard lock(mutex);
            if (!session || *session != argSession || generation != argGeneration ||
                generation == std::numeric_limits<std::uint64_t>::max() || token != argParent || exclusive || busy ||
                recordState == State::Invalid || (recordState == State::Present && !manifest)) {
                return false;
            }
            token = child->token;
            manifest = std::move(child);
            recordState = State::Present;
            return true;
        }

    private:
        friend class SaveState;
        enum class State { Missing, Present, Invalid };
        struct Snapshot {
            State state;
            std::array<char, 36> token{};
        };

        // Caller holds mutex. Saturation permanently refuses further work until the next binding.
        static bool advance() {
            if (generation == std::numeric_limits<std::uint64_t>::max()) {
                return false;
            }
            return ++generation != std::numeric_limits<std::uint64_t>::max();
        }

        // Caller holds mutex. Use the original full witness throughout the operation.
        static bool matches(const Operation& argOperation) {
            return session && *session == argOperation.session && generation == argOperation.generation &&
                   generation != std::numeric_limits<std::uint64_t>::max() && token == argOperation.parent &&
                   recordState != State::Invalid;
        }

        static void invalidate() {
            std::lock_guard lock(mutex);
            session.reset();
            exclusive = false;
            busy = false;
        }

        static void reset() {
            std::shared_ptr<const Manifest> previous;
            std::lock_guard lock(mutex);
            session.reset();
            previous = std::move(manifest);
            token.clear();
            recordState = State::Missing;
            busy = false;
        }

        static void enableSerialization() {
            std::lock_guard lock(mutex);
            serializationAvailable = true;
        }

        static void bind(const LoadSession& argSession) {
            std::lock_guard lock(mutex);
            if (!serializationAvailable) {
                return;
            }
            session = argSession;
            generation = 0;
            exclusive = false;
            busy = false;
        }

        // Take exactly one owned copy before writing any co-save record.
        static Snapshot snapshot() {
            std::lock_guard lock(mutex);
            Snapshot saved{recordState};
            token.copy(saved.token.data(), saved.token.size());
            return saved;
        }

        // A zero token preserves invalid state if the player saves after a malformed load.
        static void write(SKSE::SerializationInterface& argInterface, const Snapshot& argSaved) {
            if (argSaved.state == State::Missing) {
                return;
            }
            const auto length = static_cast<std::uint32_t>(argSaved.token.size());
            if (!argInterface.OpenRecord(RECORD_TYPE, RECORD_VERSION) ||
                !argInterface.WriteRecordData(argSaved.token.data(), length)) {
                spdlog::error("narrator_checkpoint_write_failed");
            }
        }

        // Read through SKSE before taking the state lock. The raw token is unqualified until bind.
        static void read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength) {
            std::array<char, 36> bytes{};
            const std::string_view loaded(bytes.data(), bytes.size());
            std::shared_ptr<const Manifest> previous;
            const bool valid = argVersion == RECORD_VERSION && argLength == bytes.size() &&
                argInterface.ReadRecordData(bytes.data(), argLength) == argLength && Uuid::isValid(loaded);
            {
                std::lock_guard lock(mutex);
                if (recordState == State::Missing && valid) {
                    token.assign(loaded);
                    recordState = State::Present;
                    return;
                }
                previous = std::move(manifest);
                token.clear();
                recordState = State::Invalid;
            }
            spdlog::warn("narrator_checkpoint_record_invalid version={} length={}", argVersion, argLength);
        }

        static inline std::mutex mutex;
        static inline bool serializationAvailable = false;
        static inline std::optional<LoadSession> session;
        static inline std::uint64_t generation = 0;
        static inline bool exclusive = false;
        // True from a successful begin until that operation applies, is abandoned, or is finished.
        static inline bool busy = false;
        static inline std::string token;
        static inline std::shared_ptr<const Manifest> manifest;
        static inline State recordState = State::Missing;
    };
}
