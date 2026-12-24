// Named places. See NamedPlaces.h. One request is on its way at a time: the window's buttons wait
// for the answer, which always says which named place holds the player's position. The DLL keeps
// no list of places and decides nothing about them; it only reads where the player stands.

#include "features/locations/NamedPlaces.h"
#include "skyrim/GameTask.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "features/locations/LocationExport.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"
#include "net/ApiClient.h"
#include "skyrim/ActorPosition.h"

#include <cmath>
#include <utility>

namespace chim {
    namespace {
        // Runs argWork on the game thread. Returns false when SKSE has no task interface.
        bool onGameThread(std::function<void()> argWork) {
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                return false;
            }
            GameTask::add(tasks, std::move(argWork));
            return true;
        }

        // Returns argText without spaces, tabs and line breaks at either end.
        std::string trimmed(const std::string& argText) {
            const auto first = argText.find_first_not_of(" \t\r\n");
            if (first == std::string::npos) {
                return {};
            }
            return argText.substr(first, argText.find_last_not_of(" \t\r\n") - first + 1);
        }

        // Returns the text stored under argKey, or an empty string when it is missing or not text.
        std::string textOf(const nlohmann::json& argObject, const char* argKey) {
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // Returns the count stored under argKey, or 0 when it is missing or not a whole positive number.
        std::size_t countOf(const nlohmann::json& argObject, const char* argKey) {
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_number_unsigned() ? found->get<std::size_t>() : std::size_t{0};
        }
    }

    NamedPlaces& NamedPlaces::get() {
        // Heap allocated and never deleted, like the other shared game-thread services.
        static auto* instance = new NamedPlaces();
        return *instance;
    }

    void NamedPlaces::setStateHandler(StateHandler argHandler) {
        // Set once at kDataLoaded, on the game thread, before the window can open.
        onState = std::move(argHandler);
    }

    void NamedPlaces::look() {
        // Nothing is changed on the server; the answer only says which place is here.
        send({{"action", "look"}});
    }

    nlohmann::json NamedPlaces::tagsOf(const std::vector<std::string>& argTags) {
        // The server checks every type against its own list; this only keeps the request small.
        auto tags = nlohmann::json::array();
        for (const auto& tag : argTags) {
            const auto clean = trimmed(tag);
            if (!clean.empty() && clean.size() <= MAX_TAG_BYTES && tags.size() < MAX_TAGS) {
                tags.push_back(clean);
            }
        }
        return tags;
    }

    void NamedPlaces::create(const std::string& argName, double argRadius, bool argShared, const std::vector<std::string>& argTags,
        const std::string& argDescription) {
        // The server checks the name and size again; checking here saves a request and gives a clearer line.
        const auto name = trimmed(argName);
        if (name.empty() || name.size() > MAX_NAME_BYTES) {
            state.message = "Type a name of at most 80 characters first.";
            report();
            return;
        }
        if (!std::isfinite(argRadius) || argRadius < MIN_RADIUS || argRadius > MAX_RADIUS) {
            state.message = "Pick a size for the place first.";
            report();
            return;
        }
        const auto description = trimmed(argDescription);
        if (description.size() > MAX_DESCRIPTION_BYTES) {
            state.message = "Keep the description to at most 1000 characters.";
            report();
            return;
        }
        nlohmann::json body{{"action", "create"}, {"kind", argShared ? "curated" : "player"}, {"name", name}, {"radius", argRadius},
            {"tags", tagsOf(argTags)}};
        if (!description.empty()) {
            body["description"] = description;
        }
        send(std::move(body));
    }

    void NamedPlaces::update(std::int64_t argPlaceId, const std::string& argName, double argRadius, const std::vector<std::string>& argTags,
        const std::string& argDescription) {
        // Only a place the server named in an earlier answer can be updated. An empty name keeps the current one.
        const auto name = trimmed(argName);
        const auto description = trimmed(argDescription);
        if (argPlaceId <= 0) {
            state.message = "There is no saved place here to update.";
            report();
            return;
        }
        if (name.size() > MAX_NAME_BYTES || description.size() > MAX_DESCRIPTION_BYTES) {
            state.message = "Keep the name to 80 characters and the description to 1000.";
            report();
            return;
        }
        const bool setsRadius = argRadius != 0.0;
        if (setsRadius && (!std::isfinite(argRadius) || argRadius < MIN_RADIUS || argRadius > MAX_RADIUS)) {
            state.message = "Pick a size for the place first.";
            report();
            return;
        }
        nlohmann::json body{{"action", "update"}, {"location_id", argPlaceId}, {"tags", tagsOf(argTags)},
            {"description", description.empty() ? nlohmann::json() : nlohmann::json(description)}};
        if (!name.empty()) {
            body["name"] = name;
        }
        if (setsRadius) {
            body["radius"] = argRadius;
        }
        send(std::move(body), argPlaceId);
    }

    void NamedPlaces::rename(std::int64_t argPlaceId, const std::string& argName) {
        // Only a place the server named in an earlier answer can be renamed.
        const auto name = trimmed(argName);
        if (argPlaceId <= 0 || name.empty() || name.size() > MAX_NAME_BYTES) {
            state.message = "Type the new name of at most 80 characters first.";
            report();
            return;
        }
        send({{"action", "rename"}, {"location_id", argPlaceId}, {"name", name}}, argPlaceId);
    }

    void NamedPlaces::remove(std::int64_t argPlaceId) {
        // Only a place the server named in an earlier answer can be removed.
        if (argPlaceId <= 0) {
            state.message = "There is no saved place here to remove.";
            report();
            return;
        }
        send({{"action", "remove"}, {"location_id", argPlaceId}}, argPlaceId);
    }

    void NamedPlaces::send(nlohmann::json argBody, std::int64_t argShownPlaceId) {
        // 1. What the window shows belongs to one loaded game: after a load it is dropped, together
        //    with the request still on its way, so a new request can start in the new game.
        // 2. One request at a time: a second press while waiting only shows the state again.
        // 3. The position is read here, on the game thread; indoors there is none to send.
        // 4. The request belongs to the loaded game: after a load it is withdrawn, not sent, and an
        //    answer that arrives after a load is not applied.
        // 5. A rename or removal names the place it was pressed for; it is sent only while that is
        //    still the place shown, after the checks above.
        const auto originEpoch = LoadEpoch::ready();
        if (stateEpoch != originEpoch) {
            // A new request ID makes the answer of the older request be ignored when it arrives.
            ++requestId;
            state = State();
            stateEpoch = originEpoch;
        }
        if (state.busy) {
            report();
            return;
        }
        if (!LoadEpoch::isReady(originEpoch)) {
            state.message = "The game is still loading; try again in a moment.";
            report();
            return;
        }
        if (argShownPlaceId != 0 && (!state.hasPlace || state.placeId != argShownPlaceId)) {
            // The press was for a place this service no longer shows, such as one from before a load
            // or an answer that arrived meanwhile: the server is not asked, and the window is corrected.
            state.message = "The place shown here changed, so nothing was changed or removed. Check it and try again.";
            report();
            return;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto  position = player ? ActorPosition::mapPosition(*player) : nlohmann::json();
        auto* worldspace = player && !position.is_null() ? player->GetWorldspace() : nullptr;
        if (!worldspace) {
            state.outdoors = false;
            state.hasPlace = false;
            state.placeId = 0;
            state.placeName.clear();
            state.placeKind.clear();
            state.placeTags.clear();
            state.placeDescription.clear();
            state.placeParent.clear();
            state.placeHold.clear();
            state.bglPlace = false;
            state.message = "Custom locations can only be saved outdoors.";
            report();
            return;
        }
        state.outdoors = true;
        if (SaveState::playthroughId().empty()) {
            state.message = "Start or load a game first.";
            report();
            return;
        }

        position.erase("worldspace_rid");
        position["worldspace"] = LocationExport::worldspaceOf(worldspace);
        argBody["type"] = "locations.place";
        argBody["playthrough_id"] = SaveState::playthroughId();
        argBody["position"] = std::move(position);
        if (auto* location = player->GetCurrentLocation(); location && !location->IsDynamicForm() && LocationExport::isNamed(location)) {
            // The location goes first, so the server already knows the parent of a new place.
            LocationExport::get().sendOnFirstEntry(location);
            argBody["location_rid"] = ReferenceResolver::toRid(location->GetFormID());
        }

        const auto id = ++requestId;
        const auto queued = ApiClient::get().post(
            PLACE_PATH, std::move(argBody),
            [id, originEpoch](const ApiResponse& argResponse) {
                // Worker thread: only plain values go back to the game thread.
                auto answer = readAnswer(argResponse.status, argResponse.connected, argResponse.withdrawn, argResponse.body, argResponse.error);
                if (!onGameThread([id, originEpoch, answer = std::move(answer)]() { NamedPlaces::get().onAnswered(id, originEpoch, answer); })) {
                    spdlog::warn("named_place_answer_dropped reason=no_task_interface");
                }
            },
            originEpoch);
        if (!queued) {
            state.message = "The server connection is not available; check ApiUrl in chim.ini.";
            report();
            return;
        }
        state.busy = true;
        state.message = "Asking the server...";
        report();
    }

    NamedPlaces::Answer NamedPlaces::readAnswer(int argStatus, bool argConnected, bool argWithdrawn, const nlohmann::json& argBody, const std::string& argError) {
        // The answer is data from the server: every field is checked for its type before it is read.
        Answer answer;
        answer.status = argStatus;
        answer.connected = argConnected;
        answer.withdrawn = argWithdrawn;
        answer.error = argError;
        if (!argBody.is_object()) {
            return answer;
        }
        if (const auto error = textOf(argBody, "error"); !error.empty()) {
            answer.error = error;
        }
        answer.outcome = textOf(argBody, "outcome");
        answer.count = countOf(argBody, "count");
        answer.limit = countOf(argBody, "limit");
        const auto here = argBody.find("here");
        if (here != argBody.end() && here->is_object()) {
            const auto id = here->find("location_id");
            answer.placeId = id != here->end() && id->is_number_integer() ? id->get<std::int64_t>() : 0;
            answer.placeName = Text::limit(textOf(*here, "name"), MAX_NAME_BYTES);
            answer.placeKind = textOf(*here, "kind");
            answer.hasPlace = answer.placeId > 0 && !answer.placeName.empty();
            // Sent by servers that know types; an older server leaves them empty.
            if (const auto tags = here->find("tags"); tags != here->end() && tags->is_array()) {
                for (const auto& tag : *tags) {
                    if (tag.is_string() && answer.placeTags.size() < MAX_TAGS) {
                        answer.placeTags.push_back(Text::limit(tag.get<std::string>(), MAX_TAG_BYTES));
                    }
                }
            }
            answer.placeDescription = Text::limit(textOf(*here, "description"), MAX_DESCRIPTION_BYTES);
            answer.placeParent = Text::limit(textOf(*here, "parent"), MAX_NAME_BYTES);
            answer.placeHold = Text::limit(textOf(*here, "hold"), MAX_NAME_BYTES);
            const auto bgl = here->find("bgl_place");
            answer.bglPlace = bgl != here->end() && bgl->is_boolean() && bgl->get<bool>();
        }
        return answer;
    }

    void NamedPlaces::onAnswered(std::uint64_t argRequestId, std::uint64_t argOriginEpoch, const Answer& argAnswer) {
        // An accepted answer replaces what the window shows; a refusal keeps the place it showed
        // and only explains itself, unless the server says that place no longer exists. An answer
        // to a request made before a load belongs to a game that is gone: the buttons are freed,
        // and nothing of that game, its place or its counts, is shown in the new game.
        if (argRequestId != requestId) {
            return;
        }
        state.busy = false;
        if (argAnswer.withdrawn || !LoadEpoch::isReady(argOriginEpoch)) {
            state = State();
            report();
            return;
        }
        if (argAnswer.status == 200) {
            state.hasPlace = argAnswer.hasPlace;
            state.placeId = argAnswer.hasPlace ? argAnswer.placeId : 0;
            state.placeName = argAnswer.hasPlace ? argAnswer.placeName : std::string();
            state.placeKind = argAnswer.hasPlace ? argAnswer.placeKind : std::string();
            state.placeTags = argAnswer.hasPlace ? argAnswer.placeTags : std::vector<std::string>();
            state.placeDescription = argAnswer.hasPlace ? argAnswer.placeDescription : std::string();
            state.placeParent = argAnswer.hasPlace ? argAnswer.placeParent : std::string();
            state.placeHold = argAnswer.hasPlace ? argAnswer.placeHold : std::string();
            state.bglPlace = argAnswer.hasPlace && argAnswer.bglPlace;
            state.count = argAnswer.count;
            state.limit = argAnswer.limit;
        } else {
            spdlog::warn("named_place_refused status={} error={}", argAnswer.status, argAnswer.error);
            if (argAnswer.status == 404 && argAnswer.error == "unknown_place") {
                // The shown place was removed on the server, so it can no longer be renamed or removed.
                state.hasPlace = false;
                state.placeId = 0;
                state.placeName.clear();
                state.placeKind.clear();
                state.placeTags.clear();
                state.placeDescription.clear();
                state.placeParent.clear();
                state.placeHold.clear();
                state.bglPlace = false;
            }
        }
        state.message = messageFor(argAnswer);
        report();
    }

    std::string NamedPlaces::messageFor(const Answer& argAnswer) {
        // Each refusal the server can give gets its own plain line; anything else shows the server's words.
        if (argAnswer.withdrawn) {
            return {};
        }
        if (argAnswer.status == 200) {
            if (argAnswer.outcome == "created") {
                return "Saved this custom location.";
            }
            if (argAnswer.outcome == "updated") {
                return "Saved the changes.";
            }
            if (argAnswer.outcome == "renamed") {
                return "Renamed.";
            }
            if (argAnswer.outcome == "removed") {
                return "Removed.";
            }
            return {};
        }
        if (argAnswer.status == 0 || !argAnswer.connected) {
            return "The server could not be reached.";
        }
        if (argAnswer.error == "unknown_place") {
            return "That place no longer exists.";
        }
        if (argAnswer.status == 404) {
            return "This CHIM server cannot save places yet; update the server.";
        }
        if (argAnswer.error == "inactive_playthrough") {
            return "The server does not follow this game yet; save the game once and try again.";
        }
        if (argAnswer.error == "place_limit") {
            return "No more places can be saved; remove one first.";
        }
        if (argAnswer.error == "unknown_tag") {
            return "The server does not know one of the types; update the server.";
        }
        if (argAnswer.error == "name_taken") {
            return "Another place already has that name.";
        }
        if (argAnswer.error == "no_map_position") {
            return "The server does not know this worldspace; restart the game so the load order is sent again.";
        }
        return argAnswer.error.empty() ? "The server refused the request." : "The server refused the request: " + Text::limit(argAnswer.error, 200);
    }

    void NamedPlaces::report() {
        // Game thread, so the handler may call into the Utilities window directly.
        if (onState) {
            onState(state);
        }
    }
}
