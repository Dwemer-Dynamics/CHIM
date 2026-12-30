// The chat window's Profile menu and Add BGL button. See ChatProfilePanel.h. Reads go through the generic
// edit API (/api/v1/edit), the profile assignment PATCHes only the NPC's profile, and Background Life
// uses the same rules write as the Background Life page. Nothing here talks to PrismaUI directly.

#include "ui/ChatProfilePanel.h"
#include "features/dialogue/DialogueRequests.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "features/bgl/BglRoster.h"
#include "features/references/ReferenceResolver.h"
#include "net/ApiClient.h"
#include "ui/NpcSettings.h"
#include "ui/ViewSupport.h"

#include <algorithm>
#include <array>
#include <utility>

namespace chim {
    namespace {
        using Json = nlohmann::json;

        constexpr std::int64_t MAX_RECORD_ID = 2147483647;
        // The connectors the menu lists after the chat modes: the key in the NPC settings answer and the label shown.
        constexpr std::array<std::pair<const char*, const char*>, 2> CONNECTOR_ROLES{{{"diary_connector_id", "Diary"}, {"NPC voice", "Voice"}}};
        // The server keeps at most this many chat modes; more entries in an answer are not shown.
        constexpr std::size_t MAX_CHAT_MODES = 8;

        // The member argKey of an object, or null when it is missing or argObject is not an object.
        const Json& member(const Json& argObject, const char* argKey) {
            static const Json missing;
            const auto found = argObject.is_object() ? argObject.find(argKey) : argObject.end();
            return argObject.is_object() && found != argObject.end() ? *found : missing;
        }

        // The text of a member; empty when it is missing or not text.
        std::string textOf(const Json& argObject, const char* argKey) {
            const auto& value = member(argObject, argKey);
            return value.is_string() ? value.get<std::string>() : std::string();
        }

        // The ID of a stored record: a whole number from 1 to the largest the server's tables hold, else 0.
        std::int64_t recordId(const Json& argValue) {
            if (!argValue.is_number_integer()) {
                return 0;
            }
            if (argValue.is_number_unsigned() && argValue.get<std::uint64_t>() > static_cast<std::uint64_t>(MAX_RECORD_ID)) {
                return 0;
            }
            const auto id = argValue.get<std::int64_t>();
            return id > 0 && id <= MAX_RECORD_ID ? id : 0;
        }

        // The entry of argKey in a settings answer's "settings" list, or null when it is missing.
        const Json& settingOf(const Json& argSettings, const char* argKey) {
            static const Json missing;
            const auto& items = member(argSettings, "settings");
            if (items.is_array()) {
                for (const auto& item : items) {
                    if (textOf(item, "key") == argKey) {
                        return item;
                    }
                }
            }
            return missing;
        }

        // The server ID of an actor, only for a registration this game's session was given; 0 otherwise.
        std::int64_t registeredId(RE::FormID argActor, const LoadSession& argSession) {
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(argActor);
            const auto agent = actor ? AgentRegistry::get().find(ReferenceResolver::toRid(argActor)) : std::nullopt;
            if (!agent || actor->IsDeleted() || actor->IsDead() || !actor->HasKeywordString("ActorTypeNPC") ||
                (agent->actorHandle != 0 && agent->actorHandle != actor->GetHandle().native_handle()) ||
                agent->state != Agent::State::MANAGED || !agent->active || agent->sessionId != argSession.sessionId ||
                (ReferenceResolver::isRuntimeForm(argActor) && agent->name != Text::from(actor->GetDisplayFullName()))) {
                return 0;
            }
            return agent->characterId;
        }

        // What a refused Background Life change means to the player. The error is from the server's fixed list.
        std::string bglRefusal(const std::string& argError) {
            if (argError == "inactive_playthrough" || argError == "inactive_session") {
                return "The server follows another game. Load the save again and retry.";
            }
            if (argError == "unknown_actor") {
                return "The server doesn't know this NPC yet. Talk to them once, then try again.";
            }
            if (argError == "ambiguous_actor") {
                return "The server can't tell this NPC apart from another one. Use the Background Life page.";
            }
            return "The server refused the change.";
        }
    }

    void ChatProfilePanel::open(const PageCall& argCall, const std::string& argPage, std::uint64_t argOpening, const std::optional<LoadSession>& argSession,
        RE::FormID argActor, const std::string& argName, bool argNarrator) {
        // Everything of the previous opening is forgotten; a write still on its way is answered to nobody,
        // and the read below shows what the server then holds.
        call = argCall;
        page = argPage;
        opening = argOpening;
        session = argSession;
        narrator = argNarrator;
        actor = argNarrator ? 0 : argActor;
        actorName = actor ? Text::limit(argName, MAX_LABEL_LENGTH) : std::string();
        characterId = actor && session ? registeredId(actor, *session) : 0;
        shown = nullptr;
        listedProfiles.clear();
        profileInUse = 0;
        profileLocked = false;
        randomRevision.clear();
        middleTermRevision.clear();
        writing = false;
        bglActor = actor;
        bglName = actorName;
        bglRegistered = characterId > 0;
        bglWriting = false;
        bglEnrolled = actor != 0 && BglRoster::contains(actor);
        showBgl();
        // Narrator choices are needed immediately. NPC profiles load when a row menu opens.
        readNarratorProfiles();
    }

    void ChatProfilePanel::close() {
        // A new opening number is never 0, so no answer of the closed one is current afterwards.
        opening = 0;
        call = nullptr;
    }

    bool ChatProfilePanel::isCurrent(std::uint64_t argOpening, const std::string& argPage) {
        // A close, a reopening, a page reload and a load each end the opening an answer belongs to.
        return call && opening != 0 && opening == argOpening && page == argPage && session && LoadEpoch::matches(*session);
    }

    void ChatProfilePanel::fetch(const std::string& argPath, std::function<void(const Json&)> argOnBody) {
        // The answer keeps the opening, page and game it was asked for; nothing but a 200 object is handed on.
        const auto originOpening = opening;
        const auto originPage = page;
        const auto request = profileRead;
        const bool queued = ApiClient::get().get(argPath,
            [originOpening, originPage, request, onBody = std::move(argOnBody)](const ApiResponse& argResponse) {
                ViewSupport::onGameThread([response = argResponse, originOpening, originPage, request, onBody]() {
                    if (request != profileRead || !isCurrent(originOpening, originPage)) {
                        return;
                    }
                    if (response.status != 200 || !response.body.is_object()) {
                        spdlog::warn("chat_profile_read_failed status={}", response.status);
                        showProfile("error", "The server did not answer the profile read.");
                        return;
                    }
                    onBody(response.body);
                });
            },
            session ? session->localEpoch : 0);
        if (!queued) {
            showProfile("error", "The profile read could not be sent. Close and open the chat to try again.");
        }
    }

    void ChatProfilePanel::readNarratorProfiles() {
        if (!session) {
            return;
        }
        const auto originOpening = opening;
        const auto originPage = page;
        const bool queued = ApiClient::get().get(std::string(EDIT_PATH) + "profile?limit=" + std::to_string(MAX_PROFILES) + "&order=label",
            [originOpening, originPage](const ApiResponse& argResponse) {
                ViewSupport::onGameThread([response = argResponse, originOpening, originPage]() {
                    if (!isCurrent(originOpening, originPage)) {
                        return;
                    }
                    const auto& items = member(response.body, "items");
                    if (response.status != 200 || !items.is_array() || items.size() > MAX_PROFILES) {
                        spdlog::warn("chat_narrator_profiles_read_failed status={}", response.status);
                        return;
                    }
                    Json profiles = Json::array();
                    for (const auto& item : items) {
                        if (const auto id = recordId(member(item, "id")); id != 0) {
                            profiles.push_back({{"id", id}, {"label", Text::limit(textOf(item, "label"), MAX_LABEL_LENGTH)}});
                        }
                    }
                    Json message = {{"page", page}, {"opening", std::to_string(opening)}, {"token", std::to_string(session->localEpoch)},
                        {"profiles", std::move(profiles)}};
                    call(SET_NARRATOR_PROFILES_FUNCTION, message.dump(-1, ' ', false, Json::error_handler_t::replace));
                });
            },
            session->localEpoch);
        if (!queued) {
            spdlog::warn("chat_narrator_profiles_read_failed reason=not_sent");
        }
    }

    void ChatProfilePanel::read() {
        // Load the small switch snapshot alongside the profile chain, only for the opened row.
        ++profileRead;
        shown = nullptr;
        switches = nullptr;
        readingSwitches = true;
        requestSwitches({}, nullptr);
        showProfile("loading");
        fetch(std::string(EDIT_PATH) + "config/" + MODE_KEY, [](const Json& argMode) {
            const bool rotateMode = textOf(member(argMode, "item"), "value") == "rotate";
            fetch(std::string(EDIT_PATH) + "profile?limit=" + std::to_string(MAX_PROFILES) + "&order=label", [rotateMode](const Json& argProfiles) {
                const auto& items = member(argProfiles, "items");
                if (!items.is_array() || items.size() > MAX_PROFILES) {
                    showProfile("error", "The server's profile list could not be read.");
                    return;
                }
                // Every profile the menu offers, by name, and each one's label.
                Json labels = Json::object();
                Json profiles = Json::array();
                std::set<std::int64_t> profileIds;
                for (const auto& item : items) {
                    const auto id = recordId(member(item, "id"));
                    if (id == 0 || !profileIds.insert(id).second) {
                        continue;
                    }
                    const auto label = Text::limit(textOf(item, "label"), MAX_LABEL_LENGTH);
                    labels[std::to_string(id)] = label;
                    profiles.push_back({{"id", id}, {"label", label}});
                }
                fetch(std::string(EDIT_PATH) + "npc/" + std::to_string(characterId),
                    [rotateMode, labels = std::move(labels), profiles = std::move(profiles), profileIds = std::move(profileIds)](const Json& argNpc) {
                    const auto& item = member(argNpc, "item");
                    const auto& stored = member(item, "profile_id");
                    const auto& lock = member(item, "lock_profile");
                    const auto assigned = recordId(stored);
                    if (recordId(member(item, "character_id")) != characterId || !(stored.is_null() || assigned != 0) || !(lock == 0 || lock == 1)) {
                        showProfile("error", "The NPC's record could not be read.");
                        return;
                    }
                    fetch(std::string(EDIT_PATH) + "npc/" + std::to_string(characterId) + "/settings",
                        [rotateMode, labels, profiles, profileIds, assigned, locked = lock == 1](const Json& argSettings) {
                        const auto inUse = assigned;
                        const auto& random = settingOf(argSettings, RANDOM_KEY);
                        const auto& middle = settingOf(argSettings, MIDDLE_TERM_KEY);
                        const auto& connectors = member(argSettings, "connectors");
                        Json listed = Json::array();
                        const auto list = [&listed](const Json& argConnector, const std::string& argRole) {
                            const auto label = textOf(argConnector, "label");
                            if (!label.empty() && !argRole.empty() && member(argConnector, "missing") != true) {
                                listed.push_back({{"role", Text::limit(argRole, MAX_LABEL_LENGTH)}, {"label", Text::limit(label, MAX_LABEL_LENGTH)}});
                            }
                        };
                        // Each chat mode's connector, named by its mode (only those entries carry mode_name).
                        std::size_t modes = 0;
                        if (connectors.is_object()) {
                            for (const auto& entry : connectors.items()) {
                                const auto name = textOf(entry.value(), "mode_name");
                                if (!name.empty() && modes < MAX_CHAT_MODES) {
                                    list(entry.value(), name);
                                    ++modes;
                                }
                            }
                        }
                        for (const auto& role : CONNECTOR_ROLES) {
                            list(member(connectors, role.first), role.second);
                        }
                        const auto randomEffective = member(random, "effective");
                        const auto middleEffective = member(middle, "effective");
                        Json data = {{"target", actorName}, {"locked", locked}, {"profiles", profiles}, {"rotateMode", rotateMode},
                            {"connectors", std::move(listed)},
                            {"profile", {{"id", inUse}, {"assigned", assigned != 0}, {"label", textOf(labels, std::to_string(inUse).c_str())}}},
                            {"random", {{"on", member(randomEffective, "value") == true}, {"source", textOf(randomEffective, "source")}}},
                            {"middleTerm", {{"on", member(middleEffective, "value") == true}, {"source", textOf(middleEffective, "source")}}}};
                        const auto middleRevision = textOf(member(middle, "override"), "revision");
                        if (inUse == 0) {
                            listedProfiles = profileIds;
                            profileInUse = 0;
                            profileLocked = locked;
                            randomRevision.clear();
                            middleTermRevision = middleRevision;
                            shown = std::move(data);
                            showProfile("ready");
                            return;
                        }
                        // Random LLM is the profile's switch, so its revision is the profile's own override.
                        fetch(std::string(EDIT_PATH) + "profile/" + std::to_string(inUse) + "/settings",
                            [data = std::move(data), profileIds, inUse, locked, middleRevision](const Json& argProfileSettings) mutable {
                            listedProfiles = profileIds;
                            profileInUse = inUse;
                            profileLocked = locked;
                            randomRevision = textOf(member(settingOf(argProfileSettings, RANDOM_KEY), "override"), "revision");
                            middleTermRevision = middleRevision;
                            shown = std::move(data);
                            showProfile("ready");
                        });
                    });
                });
            });
        });
    }

    void ChatProfilePanel::requestSwitches(const std::string& argKey, const Json& argCommand) {
        // A switch write returns the next snapshot. Do not re-read the profile catalog on every press.
        if (!argKey.empty()) {
            writing = true;
            showProfile("ready");
        }
        NpcSettings::request(*session, characterId, argKey, argCommand,
            [originOpening = opening, originPage = page, request = profileRead, key = argKey, desired = member(argCommand, "on")](const Json& argReply) {
                // Reads for a replaced Scene row and replies from a previous game must never update this popup.
                if (request != profileRead || !isCurrent(originOpening, originPage)) {
                    return;
                }
                readingSwitches = false;
                switches = member(argReply, "wheel");
                if (!key.empty()) {
                    writing = false;
                    if (member(member(switches, key.c_str()), "on") != desired) {
                        switches = nullptr;
                        showProfile("ready", "Save unconfirmed. Read again before making another change.");
                        return;
                    }
                }
                // The Actions shortcut always belongs to the original listener, even in a group.
                const auto& enrolled = member(member(switches, "bgl.enabled"), "on");
                if (key == "bgl.enabled" && actor == bglActor && enrolled.is_boolean()) {
                    bglEnrolled = enrolled.get<bool>();
                    showBgl();
                }
                if (!shown.is_null()) {
                    showProfile("ready");
                }
            });
    }

    bool ChatProfilePanel::onCommand(const std::string& argAction, const Json& argCommand, std::uint64_t argToken, std::uint64_t argOriginEpoch) {
        // A change needs this opening's game to be the one played, and one change at a time.
        if (argAction != "profileRefresh" && argAction != "profileAssign" && argAction != "profileSetting" && argAction != "npcSetting" &&
            argAction != "bgl") {
            return false;
        }
        if (!call || !session || argToken != argOriginEpoch || session->localEpoch != argOriginEpoch || !LoadEpoch::matches(*session)) {
            spdlog::info("chat_command_refused action={} reason=other_game", argAction);
            return true;
        }
        if (argAction == "bgl") {
            const auto& enabled = member(argCommand, "enabled");
            if (!enabled.is_boolean() || !bglRegistered || (writing && actor == bglActor) || bglWriting || bglUnsupported) {
                showBgl();
                return true;
            }
            writeBgl(enabled.get<bool>());
            return true;
        }
        const auto rid = textOf(argCommand, "rid");
        if (argAction == "profileRefresh") {
            // Verify the requested row before transferring edit ownership. Never redirect a pending write.
            const auto form = ReferenceResolver::parseRid(rid);
            auto* npc = form ? RE::TESForm::LookupByID<RE::Actor>(*form) : nullptr;
            const auto rows = npc ? DialogueRequests::targetChoices(npc->GetHandle().native_handle()) : Json::array();
            if (!npc || writing || (bglWriting && *form == bglActor) || narrator || std::ranges::none_of(rows, [&rid](const Json& argRow) {
                    return textOf(argRow, "rid") == rid && argRow.contains("handle");
                })) {
                spdlog::info("chat_profile_refused reason=row_unavailable");
                showProfile("error", writing || bglWriting ? "Wait for the current change to finish." : "This NPC is unavailable.", rid);
                return true;
            }
            actor = *form;
            actorName = Text::limit(Text::from(npc->GetDisplayFullName()), MAX_LABEL_LENGTH);
            characterId = registeredId(actor, *session);
            shown = nullptr;
        } else if (!actor || rid != ReferenceResolver::toRid(actor)) {
            spdlog::info("chat_profile_refused reason=other_actor");
            return true;
        }
        if (characterId <= 0) {
            ++profileRead;
            showProfile("none");
            return true;
        }
        if (argAction == "profileRefresh") {
            read();
            return true;
        }
        if (writing || shown.is_null()) {
            showProfile("ready", "The last change is still waiting for the server.");
            return true;
        }
        if (argAction == "npcSetting") {
            // The page can only invert a switch it saw for this same registered character.
            const auto key = textOf(argCommand, "key");
            const auto& field = member(switches, key.c_str());
            const auto& on = member(argCommand, "on");
            if (key.empty() || (bglWriting && actor == bglActor) || !on.is_boolean() || !member(field, "on").is_boolean() || member(field, "on") == on ||
                member(field, "reason") != "" || !field.contains("expected") || !argCommand.contains("expected") ||
                field["expected"] != argCommand["expected"] || registeredId(actor, *session) != characterId) {
                showProfile("error", "This setting is unavailable. Read again to check this NPC.");
                return true;
            }
            requestSwitches(key, argCommand);
            return true;
        }
        if (argAction == "profileAssign") {
            const auto profile = recordId(member(argCommand, "profile"));
            if (profileLocked || profile == 0 || !listedProfiles.contains(profile)) {
                showProfile("ready", profileLocked ? "This NPC's profile is locked on the NPC page." : "Choose one of the listed profiles.");
                return true;
            }
            assign(profile);
            return true;
        }
        const auto setting = textOf(argCommand, "setting");
        const auto& enabled = member(argCommand, "enabled");
        if (!enabled.is_boolean()) {
            showProfile("ready");
            return true;
        }
        if (setting == "random" && profileInUse > 0 && !randomRevision.empty() && textOf(member(shown, "random"), "source") != "npc") {
            writeSetting("profile", profileInUse, RANDOM_KEY, enabled.get<bool>(), randomRevision);
        } else if (setting == "middleTerm" && !middleTermRevision.empty()) {
            writeSetting("npc", characterId, MIDDLE_TERM_KEY, enabled.get<bool>(), middleTermRevision);
        } else {
            showProfile("ready", "That switch can't be changed from the chat.");
        }
        return true;
    }

    void ChatProfilePanel::writeSetting(const std::string& argEntity, std::int64_t argId, const char* argKey, bool argEnabled, const std::string& argRevision) {
        // The server applies the override only while it is still the revision this opening read; any answer
        // is followed by a fresh read, so the menu shows what the server holds rather than what was asked.
        const auto originOpening = opening;
        const auto originPage = page;
        const auto key = std::string(argKey);
        Json body = {{"present", true}, {"value", argEnabled}, {"expected", argRevision}};
        writing = true;
        showProfile("ready");
        const bool queued = ApiClient::get().patch(std::string(EDIT_PATH) + argEntity + "/" + std::to_string(argId) + "/settings/" + key, std::move(body),
            [originOpening, originPage, key, argEnabled](const ApiResponse& argResponse) {
                ViewSupport::onGameThread([originOpening, originPage, key, argEnabled, status = argResponse.status]() {
                    spdlog::info("chat_profile_setting_saved key={} enabled={} status={}", key, argEnabled, status);
                    if (!isCurrent(originOpening, originPage)) {
                        return;
                    }
                    writing = false;
                    std::string problem;
                    if (status == 409) {
                        problem = "That setting changed elsewhere meanwhile. Here is what the server holds now.";
                    } else if (status != 200) {
                        problem = "The server did not change that setting.";
                    }
                    read();
                    if (!problem.empty()) {
                        showProfile("loading", problem);
                    }
                });
            },
            session->localEpoch, []() { return true; });
        if (!queued) {
            writing = false;
            showProfile("ready", "The change could not be sent. Try again.");
        }
    }

    void ChatProfilePanel::assign(std::int64_t argProfile) {
        // Only the profile column is sent; the NPC's other values are not touched.
        const auto originOpening = opening;
        const auto originPage = page;
        const auto character = characterId;
        writing = true;
        showProfile("ready");
        const bool queued = ApiClient::get().patch(std::string(EDIT_PATH) + "npc/" + std::to_string(character), Json{{"profile_id", argProfile}},
            [originOpening, originPage, character, argProfile](const ApiResponse& argResponse) {
                // The answer counts only when it is this NPC's record holding the profile that was sent.
                const auto& item = member(argResponse.body, "item");
                const bool saved = argResponse.status == 200 && recordId(member(item, "character_id")) == character &&
                    recordId(member(item, "profile_id")) == argProfile;
                ViewSupport::onGameThread([originOpening, originPage, argProfile, saved, status = argResponse.status]() {
                    spdlog::info("chat_profile_assigned profile={} saved={} status={}", argProfile, saved, status);
                    if (!isCurrent(originOpening, originPage)) {
                        return;
                    }
                    writing = false;
                    read();
                    if (!saved) {
                        showProfile("loading", "The server did not confirm the new profile. Here is what it holds now.");
                    }
                });
            },
            session->localEpoch, []() { return true; });
        if (!queued) {
            writing = false;
            showProfile("ready", "The profile change could not be sent. Try again.");
        }
    }

    void ChatProfilePanel::writeBgl(bool argEnabled) {
        // One rules write, as the Background Life page makes it. A confirmed change also asks for the game's
        // roster copy again, so the package watcher follows it.
        const auto origin = *session;
        const auto originOpening = opening;
        const auto originPage = page;
        const auto name = bglName;
        const auto body = Json{{"type", "bgl.npc.rules"}, {"playthrough_id", origin.playthroughId}, {"session_id", origin.sessionId},
            {"rid", ReferenceResolver::toRid(bglActor)}, {"rules", {{"enabled", argEnabled}}}};
        bglWriting = true;
        showBgl();
        const bool queued = ApiClient::get().post(BGL_RULES_PATH, body,
            [origin, originOpening, originPage, name, argEnabled](const ApiResponse& argResponse) {
                ViewSupport::onGameThread([response = argResponse, origin, originOpening, originPage, name, argEnabled]() {
                    const auto& data = response.body;
                    const bool done = response.status == 200 && textOf(data, "type") == "bgl.npc.rules" &&
                        textOf(data, "playthrough_id") == origin.playthroughId;
                    spdlog::info("chat_bgl_rules_saved enabled={} done={} status={}", argEnabled, done, response.status);
                    if (done) {
                        BglRoster::synchronize();
                    }
                    if (!isCurrent(originOpening, originPage)) {
                        return;
                    }
                    bglWriting = false;
                    if (done) {
                        bglEnrolled = argEnabled;
                        showBgl(argEnabled ? "Added " + name + " to Background Life." : "Removed " + name + " from Background Life.");
                    } else if (response.status == 409 && !textOf(data, "error").empty()) {
                        showBgl(bglRefusal(textOf(data, "error")));
                    } else if (response.status == 404 || response.status == 405) {
                        bglUnsupported = true;
                        showBgl("This CHIM server has no Background Life.");
                    } else if (response.status == 400) {
                        showBgl("The server refused the change.");
                    } else {
                        showBgl("No clear answer from the server. Check the Background Life page.");
                    }
                });
            },
            origin.localEpoch);
        if (!queued) {
            bglWriting = false;
            showBgl("Not sent: the server link is busy or down.");
        }
    }

    void ChatProfilePanel::showProfile(const std::string& argState, const std::string& argProblem, const std::string& argRid) {
        // "none" carries why there is no menu: nobody answers, the narrator does, or the server has no record.
        if (!call) {
            return;
        }
        std::string reason;
        if (argState == "none") {
            if (narrator) {
                reason = "The private narrator answers; its profile is set in the narrator panel.";
            } else if (actor == 0) {
                reason = "Look at an AI-enabled NPC, then open the chat.";
            } else {
                reason = "The server has no CHIM record for " + actorName + " in this game yet.";
            }
        }
        Json message = {{"page", page}, {"opening", std::to_string(opening)}, {"token", session ? std::to_string(session->localEpoch) : std::string()},
            {"rid", argRid.empty() && actor ? ReferenceResolver::toRid(actor) : argRid},
            {"state", argState}, {"reason", reason}, {"problem", argProblem}, {"writing", writing},
            {"switches", argState == "ready" ? switches : Json()}, {"readingSwitches", readingSwitches},
            {"data", argState == "ready" ? shown : Json()}};
        call(SET_PROFILE_FUNCTION, message.dump(-1, ' ', false, Json::error_handler_t::replace));
    }

    void ChatProfilePanel::showBgl(const std::string& argMessage) {
        // "none" hides the button; "unregistered" and "unsupported" show it disabled with the reason.
        if (!call) {
            return;
        }
        std::string state = "ready";
        if (bglActor == 0) {
            state = "none";
        } else if (bglUnsupported) {
            state = "unsupported";
        } else if (!bglRegistered) {
            state = "unregistered";
        } else if (bglWriting) {
            state = "busy";
        }
        Json message = {{"page", page}, {"opening", std::to_string(opening)}, {"token", session ? std::to_string(session->localEpoch) : std::string()},
            {"state", state}, {"name", bglName}, {"enrolled", bglEnrolled}, {"message", argMessage}};
        call(SET_BGL_FUNCTION, message.dump(-1, ' ', false, Json::error_handler_t::replace));
    }
}
