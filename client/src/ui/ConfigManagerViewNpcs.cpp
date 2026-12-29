// Load NPC cards and editor fields and resolve the placed actor for Visit, Teleport and Return.

#include "ui/ConfigManagerView.h"
#include "ui/ConfigManagerViewInternal.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "features/npcs/NpcTravel.h"
#include "features/references/ReferenceResolver.h"
#include "ui/BrowserView.h"

#include <array>
#include <format>
#include <set>
#include <string_view>
#include <utility>

namespace chim {
    using namespace configView;

    namespace {
        // NPC values shown for information only.
        constexpr std::array<const char*, 1> NPC_SHOWN_COLUMNS = {"base"};

        constexpr auto VOICE_FILTER_NONE = "none";

        // Percent-encodes search text for a query string.
        std::string encodeQuery(std::string_view argText) {
            static constexpr char DIGITS[] = "0123456789ABCDEF";
            std::string encoded;
            for (const unsigned char letter : argText) {
                if ((letter >= 'a' && letter <= 'z') || (letter >= 'A' && letter <= 'Z') || (letter >= '0' && letter <= '9') ||
                    letter == '-' || letter == '_' || letter == '.') {
                    encoded += static_cast<char>(letter);
                } else {
                    encoded += '%';
                    encoded += DIGITS[letter >> 4];
                    encoded += DIGITS[letter & 0x0F];
                }
            }
            return encoded;
        }

        // A voice filter ID as the server writes them: lowercase letters, digits and underscores.
        bool isVoiceFilterId(std::string_view argId) {
            return !argId.empty() && argId.size() <= 64 &&
                argId.find_first_not_of("abcdefghijklmnopqrstuvwxyz0123456789_") == std::string_view::npos;
        }

        // The voice filters of the NPC description (GET /edit/npc/_schema, voice_filter.options) as
        // {"value", "label"}, their IDs in argIds. Null when the list is missing or malformed, or does
        // not offer "none"; the voice filter then stays read only. Filter graphs are never passed on.
        Json voiceFilterOptions(const Json& argSchema, std::set<std::string>& argIds) {
            const auto& options = member(member(argSchema, "voice_filter"), "options");
            if (!options.is_array() || options.empty() || options.size() > ConfigManagerView::MAX_OPTIONS) {
                return nullptr;
            }
            auto list = Json::array();
            for (const auto& option : options) {
                const auto id = textOf(option, "id");
                if (!isVoiceFilterId(id) || !argIds.insert(id).second) {
                    argIds.clear();
                    return nullptr;
                }
                const auto label = Text::limit(textOf(option, "label"), ConfigManagerView::MAX_LABEL_LENGTH);
                list.push_back({{"value", id}, {"label", label.empty() ? id : label}});
            }
            if (!argIds.contains(VOICE_FILTER_NONE)) {
                argIds.clear();
                return nullptr;
            }
            return list;
        }

        // An NPC's goals as plain lines for reading; the structured list is edited in the web settings.
        std::string goalsText(const Json& argGoals) {
            if (argGoals.is_string()) {
                return Text::limit(argGoals.get<std::string>(), ConfigManagerView::MAX_TEXT_LENGTH);
            }
            std::string lines;
            for (const auto& goal : argGoals.is_array() ? argGoals : Json::array()) {
                lines += "[" + Text::limit(textOf(goal, "status"), 20) + "] " + Text::limit(textOf(goal, "text"), 500) + "\n";
            }
            return Text::limit(lines, ConfigManagerView::MAX_TEXT_LENGTH);
        }
    }

    void ConfigManagerView::readNpcs(const nlohmann::json& argCommand) {
        // Two reads: the profile names for the cards and the filter, then one page of NPCs in the
        // server's card order. Search text and filter are bounded here and encoded into the query.
        const auto offset = wholeNumber(member(argCommand, "offset")).value_or(0);
        const auto search = textOf(argCommand, "search");
        const auto profile = recordId(member(argCommand, "profile"));
        if (offset < 0 || offset > 1000000 || search.size() > MAX_SEARCH_LENGTH) {
            sendState("error");
            return;
        }
        auto path = std::string(EDIT_PATH) + "npc?npc_order=cards&limit=" + std::to_string(NPC_PAGE_SIZE) + "&offset=" + std::to_string(offset);
        if (!search.empty()) {
            path += "&q=" + encodeQuery(search);
        }
        if (profile) {
            path += "&filter%5Bprofile_id%5D=" + std::to_string(*profile);
        }
        fetch(std::string(EDIT_PATH) + "profile?limit=" + std::to_string(MAX_PROFILES) + "&order=label", [path, offset](const Json& argProfiles) {
            std::set<std::int64_t> ids;
            auto profiles = profileList(argProfiles, ids);
            if (profiles.is_null()) {
                sendState("error");
                return;
            }
            fetch(path, [profiles = std::move(profiles), offset](const Json& argList) {
                const auto& items = member(argList, "items");
                const auto total = wholeNumber(member(argList, "total"));
                if (!items.is_array() || items.size() > NPC_PAGE_SIZE || !total || *total < 0) {
                    sendState("error");
                    return;
                }
                auto npcs = Json::array();
                for (const auto& item : items) {
                    const auto id = recordId(member(item, "character_id"));
                    if (!id) {
                        sendState("error");
                        return;
                    }
                    const auto profileId = recordId(member(item, "profile_id"));
                    npcs.push_back({{"id", *id}, {"name", Text::limit(textOf(item, "canonical_name"), MAX_LABEL_LENGTH)},
                        {"occupation", Text::limit(textOf(item, "occupation"), 80)},
                        {"favorite", member(item, "npc_favorite") == 1}, {"locked", member(item, "lock_profile") == 1},
                        {"profileId", profileId ? Json(*profileId) : Json()}, {"livePortrait", BrowserView::livePortrait(item)},
                        {"portrait", BrowserView::portraitUrl(item, textOf(item, "portrait_race"))}});
                }
                sendState("ready", {{"npcs", std::move(npcs)}, {"profiles", profiles}, {"total", *total},
                    {"offset", offset}, {"pageSize", NPC_PAGE_SIZE}});
            });
        });
    }

    void ConfigManagerView::readNpc(std::int64_t argId) {
        // Four reads: the profiles the NPC may be given, the voice filters the server offers, the NPC
        // itself, then its settings. Only the listed columns are passed on; metadata, plugin data
        // and history never reach the page.
        const auto path = std::string(EDIT_PATH) + "npc/" + std::to_string(argId);
        fetch(std::string(EDIT_PATH) + "profile?limit=" + std::to_string(MAX_PROFILES) + "&order=label", [argId, path](const Json& argProfiles) {
            std::set<std::int64_t> ids;
            auto profiles = profileList(argProfiles, ids);
            if (profiles.is_null()) {
                sendState("error");
                return;
            }
            // The voice filter list is optional: without it the voice filter stays read only.
            fetch(std::string(EDIT_PATH) + "npc/_schema", [argId, path, profiles = std::move(profiles), ids = std::move(ids)](const Json& argSchema) {
                std::set<std::string> filterIds;
                auto filterOptions = voiceFilterOptions(argSchema, filterIds);
                fetch(path, [argId, path, profiles, ids, filterIds = std::move(filterIds), filterOptions = std::move(filterOptions)](const Json& argRecord) {
                    const auto item = member(argRecord, "item");
                    if (recordId(member(item, "character_id")) != argId) {
                        sendState("error");
                        return;
                    }
                    fetch(path + "/settings", [argId, item, profiles, ids, filterIds, filterOptions](const Json& argSettings) {
                        Loaded next;
                        next.request = request;
                        next.owner = "npc:" + std::to_string(argId);
                        next.id = argId;
                        next.profileIds = ids;
                        auto settings = overrideList(argSettings, next.settingKeys);
                        if (settings.is_null()) {
                            sendState("error");
                            return;
                        }
                        // Only a column shown with its whole value may be saved.
                        auto texts = Json::object();
                        for (const auto* column : NPC_TEXT_COLUMNS) {
                            texts[column] = textField(item, column, MAX_TEXT_LENGTH);
                            if (texts[column]["editable"] == true) {
                                next.columns.insert(column);
                            }
                        }
                        // The voice type is one line: a stored text longer than a name or with a line break
                        // is shown as not editable.
                        texts[VOICE_TYPE_COLUMN] = textField(item, VOICE_TYPE_COLUMN, MAX_LABEL_LENGTH);
                        if (texts[VOICE_TYPE_COLUMN]["value"].get_ref<const std::string&>().find_first_of("\r\n") != std::string::npos) {
                            texts[VOICE_TYPE_COLUMN] = {{"value", ""}, {"editable", false}};
                        }
                        if (texts[VOICE_TYPE_COLUMN]["editable"] == true) {
                            next.columns.insert(VOICE_TYPE_COLUMN);
                        }
                        // A filter never set reads as null, which the server takes as "none". A stored text
                        // outside the list is shown as it is and may only be replaced by a listed filter.
                        const auto& storedFilter = member(item, VOICE_FILTER_COLUMN);
                        const bool filterReadable = storedFilter.is_null() ||
                            (storedFilter.is_string() && isVoiceFilterId(storedFilter.get_ref<const std::string&>()));
                        const bool filterEditable = filterReadable && !filterOptions.is_null();
                        auto voiceFilter = Json{{"value", storedFilter.is_string() && filterReadable ? storedFilter : Json(VOICE_FILTER_NONE)},
                            {"editable", filterEditable}, {"options", filterEditable ? filterOptions : Json::array()}};
                        if (filterEditable) {
                            next.columns.insert(VOICE_FILTER_COLUMN);
                            next.voiceFilters = filterIds;
                        }
                        auto shown = Json::object();
                        for (const auto* column : NPC_SHOWN_COLUMNS) {
                            shown[column] = Text::limit(textOf(item, column), MAX_LABEL_LENGTH);
                        }
                        shown["goals"] = goalsText(member(item, "goals"));
                        const auto profileId = recordId(member(item, "profile_id"));
                        const auto& favorite = member(item, "npc_favorite");
                        const auto& locked = member(item, "lock_profile");
                        // The profile is editable while it is empty or an ID; the two switches only while
                        // the stored flag is exactly 0 or 1.
                        const bool profileEditable = member(item, "profile_id").is_null() || profileId.has_value();
                        const bool favoriteEditable = favorite == 0 || favorite == 1;
                        const bool lockedEditable = locked == 0 || locked == 1;
                        if (profileEditable) {
                            next.columns.insert("profile_id");
                        }
                        if (favoriteEditable) {
                            next.columns.insert("npc_favorite");
                        }
                        if (lockedEditable) {
                            next.columns.insert("lock_profile");
                        }
                        loaded = std::move(next);
                        reconcile(loaded.owner);
                        // Whether the NPC is in this game for Visit and Teleport, and has a place to return to.
                        auto* actor = editorActor(argId);
                        // Gender, race and reference come from the game, as Terminator View showed them: the
                        // server does not keep them with the NPC. Empty when the NPC is not placed in this game.
                        const auto* base = actor ? actor->GetActorBase() : nullptr;
                        const auto* race = actor ? actor->GetRace() : nullptr;
                        shown["gender"] = base ? (base->IsFemale() ? "Female" : "Male") : "";
                        shown["race"] = race ? Text::limit(Text::from(race->GetFullName()), MAX_LABEL_LENGTH) : std::string();
                        shown["refId"] = actor ? std::format("{:08X}", actor->GetFormID()) : std::string();
                        const Json travel = {{"present", actor != nullptr}, {"canReturn", actor && NpcTravel::hasReturn(actor->GetFormID())}};
                        // The record has no stored race; the loaded actor's race (its editor ID, else its name) picks
                        // the art when there is no portrait.
                        const char* raceId = race ? race->GetFormEditorID() : nullptr;
                        const auto  portrait = BrowserView::portraitUrl(item, raceId && *raceId ? raceId : (race ? race->GetFullName() : ""));
                        sendState("ready", {{"id", argId}, {"name", Text::limit(textOf(item, "canonical_name"), MAX_LABEL_LENGTH)},
                            {"livePortrait", BrowserView::livePortrait(item)}, {"portrait", portrait}, {"travel", travel},
                            {"profileId", profileId ? Json(*profileId) : Json()}, {"profileEditable", profileEditable},
                            {"favorite", favorite == 1}, {"favoriteEditable", favoriteEditable},
                            {"locked", locked == 1}, {"lockedEditable", lockedEditable}, {"profiles", profiles},
                            {"texts", std::move(texts)}, {"voiceFilter", std::move(voiceFilter)}, {"shown", std::move(shown)},
                            {"settings", std::move(settings)}});
                    });
                });
            }, true);
        });
    }

    RE::Actor* ConfigManagerView::editorActor(std::int64_t argCharacterId) {
        // The registry is the plugin's own list of the NPCs it met in this game: only an agent the
        // server managed in this session, whose actor still has the handle it was read with, counts.
        RE::Actor* found = nullptr;
        for (const auto& agent : AgentRegistry::get().withState(Agent::State::MANAGED)) {
            if (agent.characterId != argCharacterId || agent.sessionId != session.sessionId) {
                continue;
            }
            const auto formId = ReferenceResolver::parseRid(agent.rid);
            auto* actor = formId ? RE::TESForm::LookupByID<RE::Actor>(*formId) : nullptr;
            if (!actor || actor->IsDeleted() || actor->IsPlayerRef() ||
                (agent.actorHandle != 0 && agent.actorHandle != actor->GetHandle().native_handle()) ||
                (ReferenceResolver::isRuntimeForm(*formId) && agent.name != Text::from(actor->GetDisplayFullName()))) {
                continue;
            }
            if (found && found != actor) {
                // Two actors share this character: none is chosen, so nobody is moved by mistake.
                return nullptr;
            }
            found = actor;
        }
        return found;
    }

    void ConfigManagerView::moveNpc(const nlohmann::json& argCommand, bool argCurrent) {
        // Game thread, like every move. Every number taken in gets an answer. The NPC is the one the
        // completed read shows; nothing the page sends but its ID and the kind of move is used.
        const auto serial = LoadEpoch::parseToken(textOf(argCommand, "write"));
        if (serial <= moveWrite) {
            return;
        }
        moveWrite = serial;
        const auto op = textOf(argCommand, "op");
        if (!argCurrent) {
            sendMoveResult(serial, op, "not_sent");
            return;
        }
        if (pendingWrite != 0 || pendingProfileWrite != 0) {
            sendMoveResult(serial, op, "busy");
            return;
        }
        const auto id = recordId(member(argCommand, "id"));
        const bool isShown = id && loaded.request != 0 && loaded.request == request && loaded.id == *id &&
            loaded.owner == "npc:" + std::to_string(*id);
        if (!isShown || (op != "visit" && op != "teleport" && op != "return")) {
            sendMoveResult(serial, op, "invalid");
            return;
        }
        auto* actor = editorActor(*id);
        if (!actor) {
            sendMoveResult(serial, op, "absent");
            return;
        }
        if (op == "visit") {
            // The player arrives with the window closed, as after the console command. The window is
            // told first, while it is still open, and is closed only when the move can happen. The
            // page asked about unsaved edits before it sent the Visit.
            if (!NpcTravel::canVisit(*actor)) {
                sendMoveResult(serial, op, "blocked");
                return;
            }
            const auto handle = actor->GetHandle();
            sendMoveResult(serial, op, "done");
            close();
            if (auto* npc = handle.get().get(); npc && npc->As<RE::Actor>()) {
                NpcTravel::visit(*npc->As<RE::Actor>());
            }
            return;
        }
        const auto outcome = op == "teleport" ? NpcTravel::teleport(*actor) : NpcTravel::returnBack(*actor);
        const char* word = "done";
        if (outcome == NpcTravel::Outcome::BLOCKED) {
            word = "blocked";
        } else if (outcome == NpcTravel::Outcome::NO_RETURN) {
            word = "no_return";
        } else if (outcome == NpcTravel::Outcome::FULL) {
            word = "full";
        }
        sendMoveResult(serial, op, word);
    }

    void ConfigManagerView::sendMoveResult(std::uint64_t argWrite, const std::string& argOp, const char* argOutcome) {
        // The page matches the outcome to the move it sent by the opening and the move's number, and
        // learns whether a place to return to is kept now.
        if (!prisma || !view || !compatible || generation != latestGeneration.load()) {
            return;
        }
        auto* actor = loaded.id > 0 ? editorActor(loaded.id) : nullptr;
        const auto result = Json{{"opening", std::to_string(opening)}, {"write", std::to_string(argWrite)}, {"op", argOp},
            {"outcome", argOutcome}, {"canReturn", actor && NpcTravel::hasReturn(actor->GetFormID())}}
                                .dump(-1, ' ', false, Json::error_handler_t::replace);
        sendToPage(MOVE_RESULT_FUNCTION, result.c_str());
    }
}
