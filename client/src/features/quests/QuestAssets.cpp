// AI quest NPCs, items and letters. See QuestAssets.h.

#include "features/quests/QuestAssets.h"
#include "skyrim/PluginForms.h"

#include "core/Uuid.h"
#include "features/bgl/BglLetterNotes.h"
#include "features/quests/QuestProgress.h"
#include "skyrim/Papyrus.h"

#include <algorithm>
#include <array>
#include <charconv>
#include <set>
#include <string_view>

namespace chim {
    namespace {
        constexpr std::array<std::string_view, 6> SYNC_FIELDS = {"playthrough_id", "session_id", "quest_id", "revision", "step_count", "assets"};
        constexpr std::array<std::string_view, 3> RETAIN_FIELDS = {"playthrough_id", "session_id", "quest_ids"};
        constexpr std::array<std::string_view, 6> NPC_FIELDS = {"id", "kind", "step", "plugin", "form_id", "name"};
        constexpr std::array<std::string_view, 8> ITEM_FIELDS = {"id", "kind", "step", "plugin", "form_id", "count", "delivery", "name"};
        constexpr std::array<std::string_view, 8> LETTER_FIELDS = {"id", "kind", "step", "plugin", "form_id", "title", "text", "delivery"};
        constexpr std::size_t MAX_PLUGIN_BYTES = 256;

        // True when argObject is an object with exactly the fields in argFields.
        template <std::size_t COUNT>
        bool hasExactFields(const nlohmann::json& argObject, const std::array<std::string_view, COUNT>& argFields) {
            if (!argObject.is_object() || argObject.size() != COUNT) {
                return false;
            }
            return std::all_of(argFields.begin(), argFields.end(), [&argObject](std::string_view argField) { return argObject.contains(std::string(argField)); });
        }

        // A canonical lowercase UUID field, or empty.
        std::string uuidField(const nlohmann::json& argObject, const char* argName) {
            const auto& value = argObject.at(argName);
            return value.is_string() && Uuid::isValid(value.get_ref<const std::string&>()) ? value.get<std::string>() : std::string();
        }

        // A JSON integer from argMinimum to argMaximum, or nothing. Floats and booleans are refused.
        std::optional<std::int64_t> integerField(const nlohmann::json& argObject, const char* argName, std::int64_t argMinimum, std::int64_t argMaximum) {
            const auto& value = argObject.at(argName);
            if (!value.is_number_integer()) {
                return std::nullopt;
            }
            const auto number = value.is_number_unsigned() ? static_cast<std::int64_t>(std::min<std::uint64_t>(value.get<std::uint64_t>(), INT64_MAX))
                                                           : value.get<std::int64_t>();
            return number >= argMinimum && number <= argMaximum ? std::optional(number) : std::nullopt;
        }

        // A text field of at most argMax bytes with no control character (line breaks allowed when argMultiline),
        // or nothing. Empty text is allowed only when argAllowEmpty.
        std::optional<std::string> textField(const nlohmann::json& argObject, const char* argName, std::size_t argMax, bool argMultiline, bool argAllowEmpty) {
            const auto& value = argObject.at(argName);
            if (!value.is_string()) {
                return std::nullopt;
            }
            const auto& text = value.get_ref<const std::string&>();
            if (text.size() > argMax || (text.empty() && !argAllowEmpty)) {
                return std::nullopt;
            }
            for (const char character : text) {
                const auto byte = static_cast<unsigned char>(character);
                if ((byte < 0x20 && !(argMultiline && (byte == '\n' || byte == '\t'))) || byte == 0x7F) {
                    return std::nullopt;
                }
            }
            return text;
        }

        // A plugin-local FormID written as eight uppercase hex digits in the 24-bit form space, or 0.
        RE::FormID formIdField(const nlohmann::json& argObject) {
            const auto& value = argObject.at("form_id");
            if (!value.is_string() || value.get_ref<const std::string&>().size() != 8) {
                return 0;
            }
            const auto& text = value.get_ref<const std::string&>();
            if (!std::all_of(text.begin(), text.end(), [](char argCharacter) { return (argCharacter >= '0' && argCharacter <= '9') || (argCharacter >= 'A' && argCharacter <= 'F'); })) {
                return 0;
            }
            RE::FormID formId = 0;
            std::from_chars(text.data(), text.data() + text.size(), formId, 16);
            return formId <= 0xFFFFFF ? formId : 0;
        }

        // A slug of 1 to MAX_ID_BYTES lowercase letters, digits, "-" and "_", or empty.
        std::string slugField(const nlohmann::json& argObject) {
            const auto& value = argObject.at("id");
            if (!value.is_string()) {
                return {};
            }
            const auto& text = value.get_ref<const std::string&>();
            const bool  valid = !text.empty() && text.size() <= QuestAssets::MAX_ID_BYTES &&
                               std::all_of(text.begin(), text.end(), [](char argCharacter) {
                                   return (argCharacter >= 'a' && argCharacter <= 'z') || (argCharacter >= '0' && argCharacter <= '9') || argCharacter == '-' || argCharacter == '_';
                               });
            return valid ? text : std::string();
        }

        // True when argForm is an item kind an AI quest may give or place.
        bool isQuestItem(const RE::TESForm& argForm) {
            switch (argForm.GetFormType()) {
                case RE::FormType::Weapon:
                case RE::FormType::Armor:
                case RE::FormType::AlchemyItem:
                case RE::FormType::Misc:
                case RE::FormType::Ingredient:
                    return true;
                default:
                    return false;
            }
        }
    }

    void QuestAssets::install() {
        // Placing objects is engine work, so both calls run as game tasks and keep their connection.
        RpcDispatcher::get().add(SYNC_METHOD, RpcDispatcher::Thread::BoundTask, sync);
        RpcDispatcher::get().add(RETAIN_METHOD, RpcDispatcher::Thread::BoundTask, retain);
    }

    RpcOutcome QuestAssets::sync(const nlohmann::json& argParams) {
        // 1. The whole call is checked, every form resolved and type-checked, before anything changes.
        // 2. The list is kept for this load, so an advance in game places the next step's assets itself.
        // 3. The quest's current step comes from QuestProgress; a quest this save holds at another revision
        //    places nothing.
        if (!hasExactFields(argParams, SYNC_FIELDS)) {
            return RpcOutcome::failure("bad_params", "params must be exactly playthrough_id, session_id, quest_id, revision, step_count and assets.");
        }
        const auto questId = uuidField(argParams, "quest_id");
        const auto revision = integerField(argParams, "revision", 1, QuestProgress::MAX_REVISION);
        const auto stepCount = integerField(argParams, "step_count", 1, MAX_STEPS);
        const auto& assets = argParams.at("assets");
        if (uuidField(argParams, "playthrough_id").empty() || uuidField(argParams, "session_id").empty() || questId.empty() || !revision || !stepCount ||
            !assets.is_array() || assets.size() > MAX_QUEST_ASSETS) {
            return RpcOutcome::failure("bad_params", "The quest scope, step_count (1 to 8) or assets (at most 8) are not valid.");
        }
        QuestSpec spec{static_cast<std::uint32_t>(*revision), static_cast<std::uint32_t>(*stepCount), {}};
        std::set<std::string> ids;
        for (const auto& item : assets) {
            auto asset = readAsset(item);
            if (!asset || asset->step >= spec.stepCount || !ids.insert(asset->id).second) {
                return RpcOutcome::failure("bad_params", "An asset is malformed, repeats an id, names a later step or a missing form.");
            }
            spec.assets.push_back(std::move(*asset));
        }
        RpcOutcome failure;
        const auto session = readSession(argParams, failure);
        if (!session) {
            return failure;
        }
        if (specSession != session) {
            specs.clear();
            specSession = session;
        }
        if (!specs.contains(questId) && specs.size() >= MAX_QUESTS) {
            return RpcOutcome::failure("bad_params", "More quests than the server can activate.");
        }
        specs[questId] = spec;

        nlohmann::json result = {{"playthrough_id", session->playthroughId}, {"session_id", session->sessionId}, {"quest_id", questId}};
        const auto progress = QuestProgress::read(*session, {{questId, spec.revision}});
        if (progress.failure != QuestProgress::Failure::None || progress.quests.size() != 1) {
            result["outcome"] = "progress_unavailable";
        } else {
            result["current_step"] = progress.quests.front().currentStep;
            result.update(reconcile(questId, spec, progress.quests.front().currentStep));
            result["outcome"] = "reconciled";
        }
        auto outcome = RpcOutcome::success(std::move(result));
        outcome.canSend = [current = *session] { return LoadEpoch::matches(current); };
        return outcome;
    }

    RpcOutcome QuestAssets::retain(const nlohmann::json& argParams) {
        // Every tracked quest the server no longer lists was stopped: its world objects go.
        if (!hasExactFields(argParams, RETAIN_FIELDS) || uuidField(argParams, "playthrough_id").empty() || uuidField(argParams, "session_id").empty()) {
            return RpcOutcome::failure("bad_params", "params must be exactly playthrough_id, session_id and quest_ids.");
        }
        const auto& list = argParams.at("quest_ids");
        if (!list.is_array() || list.size() > MAX_QUESTS) {
            return RpcOutcome::failure("bad_params", "quest_ids must list at most 32 quests.");
        }
        std::set<std::string> kept;
        for (const auto& id : list) {
            if (!id.is_string() || !Uuid::isValid(id.get_ref<const std::string&>())) {
                return RpcOutcome::failure("bad_params", "quest_ids must be lowercase UUIDs.");
            }
            kept.insert(id.get<std::string>());
        }
        RpcOutcome failure;
        const auto session = readSession(argParams, failure);
        if (!session) {
            return failure;
        }
        std::set<std::string> ended;
        for (const auto& entry : tracked) {
            if (!kept.contains(entry.questId)) {
                ended.insert(entry.questId);
            }
        }
        std::size_t deleted = 0;
        for (const auto& questId : ended) {
            deleted += clear(questId);
            specs.erase(questId);
        }
        if (!ended.empty()) {
            spdlog::info("quest_assets_retained ended_quests={} deleted={}", ended.size(), deleted);
        }
        auto outcome = RpcOutcome::success(
            {{"playthrough_id", session->playthroughId}, {"session_id", session->sessionId}, {"ended_quests", ended.size()}, {"deleted", deleted}});
        outcome.canSend = [current = *session] { return LoadEpoch::matches(current); };
        return outcome;
    }

    void QuestAssets::onAdvanced(const LoadSession& argSession, const std::string& argQuestId, std::uint32_t argRevision, std::uint32_t argStep) {
        // Only a list the server sent in this load, for this revision, is used.
        if (specSession != argSession) {
            return;
        }
        const auto found = specs.find(argQuestId);
        if (found == specs.end() || found->second.revision != argRevision) {
            return;
        }
        const auto counts = reconcile(argQuestId, found->second, argStep);
        spdlog::info("quest_assets_advanced quest={} step={} result={}", argQuestId, argStep, counts.dump());
    }

    std::optional<LoadSession> QuestAssets::readSession(const nlohmann::json& argParams, RpcOutcome& argFailure) {
        // The ready load's own copy, used only when the call names exactly its playthrough and session.
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session) {
            argFailure = RpcOutcome::failure("not_in_game", "No game session is ready.");
            return std::nullopt;
        }
        if (session->playthroughId != argParams.at("playthrough_id").get_ref<const std::string&>() ||
            session->sessionId != argParams.at("session_id").get_ref<const std::string&>()) {
            argFailure = RpcOutcome::failure("session_mismatch", "The call names another playthrough or load session.");
            return std::nullopt;
        }
        return session;
    }

    std::optional<QuestAssets::Asset> QuestAssets::readAsset(const nlohmann::json& argAsset) {
        // The kind decides the exact field set; the form must exist in the named plugin and be of that kind.
        if (!argAsset.is_object() || !argAsset.contains("kind") || !argAsset.at("kind").is_string()) {
            return std::nullopt;
        }
        const auto& kindName = argAsset.at("kind").get_ref<const std::string&>();
        Asset       asset;
        bool        exact = false;
        if (kindName == "npc") {
            asset.kind = Kind::Npc;
            exact = hasExactFields(argAsset, NPC_FIELDS);
        } else if (kindName == "item") {
            asset.kind = Kind::Item;
            exact = hasExactFields(argAsset, ITEM_FIELDS);
        } else if (kindName == "letter") {
            asset.kind = Kind::Letter;
            exact = hasExactFields(argAsset, LETTER_FIELDS);
        }
        if (!exact) {
            return std::nullopt;
        }
        asset.id = slugField(argAsset);
        const auto step = integerField(argAsset, "step", 0, MAX_STEPS - 1);
        const auto plugin = textField(argAsset, "plugin", MAX_PLUGIN_BYTES, false, false);
        const auto formId = formIdField(argAsset);
        auto*      data = RE::TESDataHandler::GetSingleton();
        auto*      form = data && plugin && formId != 0 ? PluginForms::lookup(*data, formId, *plugin) : nullptr;
        if (asset.id.empty() || !step || !form) {
            return std::nullopt;
        }
        asset.step = static_cast<std::uint32_t>(*step);

        if (asset.kind != Kind::Npc) {
            const auto delivery = argAsset.at("delivery");
            if (!delivery.is_string() || (delivery != "give" && delivery != "place")) {
                return std::nullopt;
            }
            asset.place = delivery == "place";
        }
        std::optional<std::string> name;
        switch (asset.kind) {
            case Kind::Npc:
                name = textField(argAsset, "name", MAX_NAME_BYTES, false, false);
                if (!form->Is(RE::FormType::NPC)) {
                    return std::nullopt;
                }
                break;
            case Kind::Item: {
                name = textField(argAsset, "name", MAX_NAME_BYTES, false, true);
                const auto count = integerField(argAsset, "count", 1, MAX_COUNT);
                if (!isQuestItem(*form) || !count || ((asset.place || (name && !name->empty())) && *count != 1)) {
                    return std::nullopt;
                }
                asset.count = static_cast<std::int32_t>(*count);
                break;
            }
            case Kind::Letter: {
                name = textField(argAsset, "title", MAX_TITLE_BYTES, false, false);
                const auto text = textField(argAsset, "text", MAX_TEXT_BYTES, true, false);
                // Only the note the letter reader recognizes can show a stored text.
                if (!text || form->GetFormID() != data->LookupFormID(BglLetterNotes::NOTE_BOOK, "Skyrim.esm")) {
                    return std::nullopt;
                }
                asset.text = *text;
                break;
            }
        }
        if (!name) {
            return std::nullopt;
        }
        asset.name = *name;
        asset.base = form->As<RE::TESBoundObject>();
        return asset.base ? std::optional(std::move(asset)) : std::nullopt;
    }

    nlohmann::json QuestAssets::reconcile(const std::string& argQuestId, const QuestSpec& argSpec, std::uint32_t argStep) {
        // A finished quest keeps nothing in the world; otherwise the current step's missing assets are placed.
        if (argStep >= argSpec.stepCount) {
            return {{"deleted", clear(argQuestId)}};
        }
        std::size_t placed = 0;
        std::size_t present = 0;
        std::size_t failed = 0;
        for (const auto& asset : argSpec.assets) {
            if (asset.step != argStep) {
                continue;
            }
            if (isTracked(argQuestId, asset.id)) {
                ++present;
            } else if (place(argQuestId, asset)) {
                ++placed;
            } else {
                ++failed;
            }
        }
        return {{"placed", placed}, {"present", present}, {"failed", failed}};
    }

    bool QuestAssets::place(const std::string& argQuestId, const Asset& argAsset) {
        // 1. A letter's text is stored before its note exists, so it can always be read.
        // 2. An NPC, or anything placed nearby, is a persistent reference at the player, tracked by its FormID.
        // 3. A given item or letter goes through the Papyrus helper, which keeps its name on the player's copy.
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (tracked.size() >= MAX_TRACKED || !player || !player->GetParentCell()) {
            spdlog::warn("quest_asset_not_placed quest={} asset={} reason={}", argQuestId, argAsset.id, tracked.size() >= MAX_TRACKED ? "full" : "no_player_cell");
            return false;
        }
        if (argAsset.kind == Kind::Letter && !BglLetterNotes::storeText(argAsset.name, argAsset.text)) {
            spdlog::warn("quest_asset_not_placed quest={} asset={} reason=letter_text", argQuestId, argAsset.id);
            return false;
        }
        RE::FormID referenceId = 0;
        if (argAsset.kind == Kind::Npc || argAsset.place) {
            const auto reference = player->PlaceObjectAtMe(argAsset.base, true);
            if (!reference) {
                spdlog::warn("quest_asset_not_placed quest={} asset={} reason=place_failed", argQuestId, argAsset.id);
                return false;
            }
            if (!argAsset.name.empty()) {
                reference->SetDisplayName(RE::BSFixedString(argAsset.name), true);
            }
            referenceId = reference->GetFormID();
        } else if (!Papyrus::questAssetGive(argAsset.base, argAsset.count, argAsset.name)) {
            return false;
        }
        tracked.push_back({argQuestId, argAsset.id, referenceId});
        spdlog::info("quest_asset_placed quest={} asset={} reference={:08X}", argQuestId, argAsset.id, referenceId);
        return true;
    }

    std::size_t QuestAssets::clear(const std::string& argQuestId) {
        // Only references still in the world are deleted: a placed item the player picked up is theirs now.
        std::size_t deleted = 0;
        for (const auto& entry : tracked) {
            if (entry.questId != argQuestId || entry.refId == 0) {
                continue;
            }
            auto* reference = RE::TESForm::LookupByID<RE::TESObjectREFR>(entry.refId);
            if (reference && !reference->IsDeleted() && reference->GetParentCell() && Papyrus::questAssetDelete(reference)) {
                ++deleted;
            }
        }
        std::erase_if(tracked, [&argQuestId](const Tracked& argEntry) { return argEntry.questId == argQuestId; });
        return deleted;
    }

    bool QuestAssets::isTracked(const std::string& argQuestId, const std::string& argAssetId) {
        // A given item has no reference but is still tracked, so it is never given twice.
        return std::any_of(tracked.begin(), tracked.end(),
            [&](const Tracked& argEntry) { return argEntry.questId == argQuestId && argEntry.assetId == argAssetId; });
    }

    void QuestAssets::write(SKSE::SerializationInterface& argInterface) {
        // Nothing is written while nothing is tracked; an older plugin skips the record type.
        if (tracked.empty()) {
            return;
        }
        const auto count = static_cast<std::uint32_t>(tracked.size());
        bool       written = argInterface.OpenRecord(RECORD_TYPE, RECORD_VERSION) && argInterface.WriteRecordData(&count, sizeof(count));
        for (const auto& entry : tracked) {
            const auto length = static_cast<std::uint8_t>(entry.assetId.size());
            written = written && argInterface.WriteRecordData(entry.questId.data(), 36) && argInterface.WriteRecordData(&entry.refId, sizeof(entry.refId)) &&
                      argInterface.WriteRecordData(&length, sizeof(length)) && argInterface.WriteRecordData(entry.assetId.data(), length);
        }
        if (!written) {
            spdlog::error("quest_assets_write_failed count={}", count);
        }
    }

    void QuestAssets::read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength) {
        // A placement whose reference no longer resolves is kept with reference 0, so it is never placed again.
        tracked.clear();
        std::uint32_t count = 0;
        if (argVersion != RECORD_VERSION || argLength < sizeof(count) || argInterface.ReadRecordData(&count, sizeof(count)) != sizeof(count) ||
            count > MAX_TRACKED) {
            spdlog::warn("quest_assets_record_skipped version={} length={}", argVersion, argLength);
            return;
        }
        for (std::uint32_t index = 0; index < count; ++index) {
            std::array<char, 36> questId{};
            RE::FormID           savedId = 0;
            std::uint8_t         length = 0;
            std::array<char, MAX_ID_BYTES> assetId{};
            if (argInterface.ReadRecordData(questId.data(), 36) != 36 || argInterface.ReadRecordData(&savedId, sizeof(savedId)) != sizeof(savedId) ||
                argInterface.ReadRecordData(&length, sizeof(length)) != sizeof(length) || length == 0 || length > MAX_ID_BYTES ||
                argInterface.ReadRecordData(assetId.data(), length) != length) {
                spdlog::error("quest_assets_read_failed index={}", index);
                tracked.clear();
                return;
            }
            RE::FormID referenceId = 0;
            if (savedId != 0 && !argInterface.ResolveFormID(savedId, referenceId)) {
                referenceId = 0;
            }
            tracked.push_back({std::string(questId.data(), questId.size()), std::string(assetId.data(), length), referenceId});
        }
        spdlog::info("quest_assets_loaded count={}", tracked.size());
    }

    void QuestAssets::reset() {
        // The placements and lists belong to the game being left.
        tracked.clear();
        specs.clear();
        specSession.reset();
    }
}
