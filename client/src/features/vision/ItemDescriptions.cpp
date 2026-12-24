// Automatic item descriptions from the game's text and a Phantasm still, for crosshair, carried and worn items. See ItemDescriptions.h.
#include "features/vision/ItemDescriptions.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "features/references/ReferenceResolver.h"
#include "features/speech/SpeakerManager.h"
#include "features/vision/ManualCapture.h"
#include "features/vision/Soulgaze.h"
#include "features/vision/WindowCapture.h"
#include "net/ApiClient.h"
#include "skyrim/Crosshair.h"
#include "skyrim/GameTask.h"
#include "skyrim/Phantasm.h"

#include <algorithm>
#include <utility>
#include <system_error>
#include <thread>
#include <vector>

namespace chim {
    namespace {
        namespace ph = PHANTASM_API;

        // Game thread. True for a base form the player can carry: the kinds Phantasm draws as an item.
        bool isItem(const RE::TESBoundObject& argBase) {
            switch (argBase.GetFormType()) {
            case RE::FormType::Weapon:
            case RE::FormType::Armor:
            case RE::FormType::Ammo:
            case RE::FormType::Misc:
            case RE::FormType::Book:
            case RE::FormType::AlchemyItem:
            case RE::FormType::Ingredient:
            case RE::FormType::KeyMaster:
            case RE::FormType::SoulGem:
            case RE::FormType::Scroll:
                return true;
            case RE::FormType::Light: {
                const auto* light = argBase.As<RE::TESObjectLIGH>();
                return light && light->CanBeCarried();
            }
            default:
                return false;
            }
        }

        // Game thread. The item's own description text as the game reads it, which mods that add item text also
        // fill; empty when it has none. A book's text is its contents, read by the book feature, never a description.
        std::string gameText(RE::TESBoundObject& argBase) {
            auto* description = argBase.GetFormType() == RE::FormType::Book ? nullptr : argBase.As<RE::TESDescription>();
            if (!description) {
                return {};
            }
            RE::BSString text;
            description->GetDescription(text, &argBase);
            auto result = Text::from(text.c_str());
            const auto first = result.find_first_not_of(" \t\r\n");
            return first == std::string::npos ? std::string{} : Text::limit(result.substr(first), ItemDescriptions::MAX_GAME_TEXT_BYTES);
        }
    }

    ItemDescriptions& ItemDescriptions::get() {
        static auto* instance = new ItemDescriptions();
        return *instance;
    }

    void ItemDescriptions::onPlayerUpdate() {
        // Cheap until there is work: a clock check, then the gates and one crosshair read. The crosshair item comes
        // first; a carried or worn item is asked about only when nothing is under the crosshair.
        const auto now = Clock::now();
        if (now < nextCheck) {
            return;
        }
        nextCheck = now + CHECK_INTERVAL;
        if (busy) {
            if (now - busySince > GIVE_UP_AFTER) {
                spdlog::warn("item_description_given_up base={:08X}", base);
                finish(job, FAILURE_PAUSE);
            }
            return;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        // Soulgaze's check covers CHIM's windows, item and dialogue menus, the console, loading and pause.
        if (now < resumeAt || asked.size() >= MAX_ASKED || !player || player->IsInCombat() || Soulgaze::inputBlocked() ||
            ManualCapture::get().isBusy() || !LoadEpoch::sessionOf(LoadEpoch::ready())) {
            watched = 0;
            return;
        }
        // No stills on VR, as for the automatic headshots; there only the game's text is sent.
        const bool stills = !REL::Module::IsVR() && Phantasm::itemStills() && Phantasm::client();
        const auto target = Crosshair::target(RE::CrosshairPickData::GetSingleton());
        auto* item = target && !target->IsDisabled() && !target->IsDeleted() && target->Is3DLoaded() ? target->GetBaseObject() : nullptr;
        if (item && isItem(*item) && !asked.contains(item->GetFormID())) {
            if (item->GetFormID() != watched) {
                watched = item->GetFormID();
                watchedChecks = 1;
                return;
            }
            if (++watchedChecks < DWELL_CHECKS) {
                return;
            }
            watched = 0;
            asked.insert(item->GetFormID());
            ask(*item, stills, false);
            return;
        }
        watched = 0;

        // Background items wait while an NPC speaks, as well as for the gates above.
        if (now < nextBackground || SpeakerManager::get().activeSpeaker() != 0) {
            return;
        }
        if (waiting.empty() && now >= nextScan) {
            nextScan = now + SCAN_INTERVAL;
            scanCarried();
        }
        while (!waiting.empty()) {
            const auto formId = waiting.front();
            waiting.pop_front();
            auto* carried = asked.contains(formId) ? nullptr : RE::TESForm::LookupByID<RE::TESBoundObject>(formId);
            if (!carried) {
                continue;
            }
            asked.insert(formId);
            nextBackground = now + BACKGROUND_INTERVAL;
            // Past the per-start limit of stills only the game's text is sent, so the server claims nothing.
            if (ask(*carried, stills && backgroundStills < MAX_BACKGROUND_STILLS, true)) {
                return;
            }
        }
    }

    void ItemDescriptions::scanCarried() {
        // The player's items, then those of loaded NPCs within SCAN_RADIUS, without setting up an NPC's inventory the
        // game has not set up yet. Only item kinds not yet asked about are kept, and no non-playable gear such as a
        // creature's skin: at most MAX_PER_HOLDER from each holder, so every holder gets a turn, and MAX_WAITING in all.
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* processLists = RE::ProcessLists::GetSingleton();
        if (!player) {
            return;
        }
        std::vector<RE::NiPointer<RE::Actor>> holders{RE::NiPointer<RE::Actor>(player)};
        if (processLists) {
            const auto origin = player->GetPosition();
            for (auto& handle : processLists->highActorHandles) {
                const auto actor = handle.get();
                if (holders.size() > MAX_SCANNED_ACTORS) {
                    break;
                }
                if (actor && !actor->IsPlayerRef() && !actor->IsDead() && actor->Is3DLoaded() &&
                    actor->GetPosition().GetDistance(origin) <= SCAN_RADIUS) {
                    holders.push_back(actor);
                }
            }
        }
        std::unordered_set<RE::FormID> listed;
        for (const auto& holder : holders) {
            if (waiting.size() >= MAX_WAITING || !holder->GetInventoryChanges(true)) {
                continue;
            }
            const auto inventory = holder->GetInventory(
                [this](RE::TESBoundObject& argObject) {
                    const bool gear = argObject.IsArmor() || argObject.IsWeapon() || argObject.IsAmmo();
                    return isItem(argObject) && (!gear || argObject.GetPlayable()) && !asked.contains(argObject.GetFormID());
                },
                true);
            std::size_t added = 0;
            for (const auto& [object, data] : inventory) {
                if (waiting.size() >= MAX_WAITING || added >= MAX_PER_HOLDER) {
                    break;
                }
                if (object && data.first > 0 && listed.insert(object->GetFormID()).second) {
                    waiting.push_back(object->GetFormID());
                    ++added;
                }
            }
        }
        // Logged only when it found something, so a scan with nothing new every minute writes nothing.
        if (!waiting.empty()) {
            spdlog::info("item_description_scan holders={} waiting={}", holders.size(), waiting.size());
        }
    }

    bool ItemDescriptions::ask(RE::TESBoundObject& argBase, bool argStills, bool argBackground) {
        // 1. Only a base from a plugin has a key the server can keep; a form made while the game runs (FF) has none.
        // 2. With no game text and no way to draw a still the server could do nothing, so nothing is asked.
        const auto formId = argBase.GetFormID();
        const auto owner = ReferenceResolver::owningPlugin(formId);
        const auto name = Text::limit(Text::from(argBase.GetName()), MAX_NAME_BYTES);
        const auto text = gameText(argBase);
        if ((formId >> 24) == 0xFF || owner.empty() || name.empty() || (text.empty() && !argStills)) {
            return false;
        }
        nlohmann::json body = {{"type", "vision.item"}, {"base_rid", ReferenceResolver::toRid(formId)}, {"base_plugin", owner}, {"name", name},
            {"picture", argStills}};
        if (!text.empty()) {
            body["game_text"] = text;
        }
        const auto current = ++job;
        busy = true;
        busySince = Clock::now();
        base = formId;
        background = argBackground;
        plugin.clear();
        baseid.clear();
        stillRequest = 0;
        spdlog::info("item_description_asked base={:08X} plugin={} game_text={} picture={} background={}", formId, owner, !text.empty(),
            argStills, argBackground);
        const auto* tasks = SKSE::GetTaskInterface();
        const bool queued = ApiClient::get().post("/api/v1/vision/item", std::move(body), [current, tasks](const ApiResponse& argResponse) {
            // Worker thread: only plain values cross back to the game thread.
            if (!GameTask::add(tasks, [current, status = argResponse.status, answer = argResponse.body] { get().onAnswer(current, status, answer); })) {
                spdlog::warn("item_description_dropped reason=task_queue");
            }
        });
        if (!queued) {
            finish(current, FAILURE_PAUSE);
            return false;
        }
        return true;
    }

    void ItemDescriptions::onAnswer(std::uint64_t argJob, int argStatus, const nlohmann::json& argBody) {
        // The server decides; a refusal that will change later frees the item to be asked about again then.
        if (!busy || argJob != job) {
            return;
        }
        const auto field = [&argBody](const char* argKey) {
            const auto found = argBody.is_object() ? argBody.find(argKey) : argBody.end();
            return found != argBody.end() && found->is_string() ? found->get<std::string>() : std::string{};
        };
        const auto outcome = field("outcome");
        const auto reason = field("reason");
        spdlog::info("item_description_answer base={:08X} status={} outcome={} reason={}", base, argStatus, outcome, reason);
        if (argStatus != 200 || outcome.empty()) {
            asked.erase(base);
            finish(argJob, FAILURE_PAUSE);
            return;
        }
        if (outcome == "wanted") {
            drawStill(argJob, field("plugin"), field("baseid"));
            return;
        }
        if (outcome == "skipped" && reason != "tried" && reason != "unknown_item") {
            // Switched off, no connector or the hourly limit: everything waits, and this item may be asked again.
            const auto found = argBody.find("retry_after_seconds");
            const auto wait = found != argBody.end() && found->is_number_integer() ? found->get<std::int64_t>() : 0;
            asked.erase(base);
            finish(argJob, std::chrono::seconds(std::clamp<std::int64_t>(wait, PAUSE_AFTER.count(), 3600)));
            return;
        }
        finish(argJob, PAUSE_AFTER);
    }

    void ItemDescriptions::drawStill(std::uint64_t argJob, const std::string& argPlugin, const std::string& argBaseid) {
        // The gates are checked again: the answer may come after a fight started or a menu opened. A still not drawn now
        // leaves the server's claim to expire; the item is tried again after the server's retry time.
        const auto* api = Phantasm::itemStills();
        const auto client = Phantasm::client();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (argPlugin.empty() || argBaseid.empty() || !api || !client || !player || player->IsInCombat() || Soulgaze::inputBlocked() ||
            (background && SpeakerManager::get().activeSpeaker() != 0)) {
            spdlog::info("item_description_still_skipped base={:08X} reason=not_now", base);
            finish(argJob, PAUSE_AFTER);
            return;
        }
        plugin = argPlugin;
        baseid = argBaseid;
        std::uint32_t request = 0;
        // The ground model from a little above and to the side, as it lies in the world.
        if (api->RequestItemStill(client, base, STILL_SIZE, STILL_SIZE, "pitch=25;turn=20", &ItemDescriptions::onStill, nullptr, &request) !=
                ph::Result::Ok || !request) {
            spdlog::warn("item_description_still_refused base={:08X}", base);
            finish(argJob, PAUSE_AFTER);
            return;
        }
        stillRequest = request;
        if (background) {
            // Each background still blocks saving for a moment, so the next background item waits longer.
            ++backgroundStills;
            nextBackground = Clock::now() + BACKGROUND_STILL_PAUSE;
        }
    }

    void ItemDescriptions::onStill(const ph::Still* argStill, void*) {
        // Game thread; the pixels live only for this call. Encoding and sending run on a worker and return as a game task.
        auto& self = get();
        if (!argStill || !self.busy || !self.stillRequest || argStill->requestId != self.stillRequest) {
            return;
        }
        self.stillRequest = 0;
        const auto current = self.job;
        if (!argStill->ok || !argStill->rgba || !argStill->width || !argStill->height || argStill->width > STILL_SIZE ||
            argStill->height > STILL_SIZE) {
            spdlog::info("item_description_still_failed base={:08X} reason={}", self.base, argStill->reason ? argStill->reason : "");
            self.finish(current, PAUSE_AFTER);
            return;
        }
        auto rgba = Phantasm::centred(*argStill, STILL_SIZE, STILL_SIZE);
        const ApiClient::Headers headers = {
            {"X-Chim-Vision-Mode", "item"},
            {"X-Chim-Item-Plugin", self.plugin},
            {"X-Chim-Item-Baseid", self.baseid},
        };
        const auto formId = self.base;
        try {
            std::thread([rgba = std::move(rgba), headers, formId, current, tasks = SKSE::GetTaskInterface()]() mutable {
                // The picture lives only here: sent once, never written to disk.
                std::string outcome;
                try {
                    const auto jpeg = encodeActorStill(std::move(rgba), STILL_SIZE, STILL_SIZE, nullptr);
                    if (!jpeg.empty()) {
                        const auto answer = ApiClient::get().postJpeg("/api/v1/vision/describe", jpeg, std::stop_token{}, headers);
                        outcome = answer.body.is_object() ? answer.body.value("outcome", std::string{}) + " " + answer.body.value("reason", std::string{}) : "";
                        spdlog::info("item_description_sent base={:08X} bytes={} status={} outcome={}", formId, jpeg.size(), answer.status, outcome);
                    }
                } catch (...) {
                    spdlog::warn("item_description_send_failed base={:08X}", formId);
                }
                GameTask::add(tasks, [current] { get().finish(current, PAUSE_AFTER); });
            }).detach();
        } catch (const std::system_error&) {
            spdlog::warn("item_description_send_failed base={:08X} reason=thread_start", formId);
            self.finish(current, PAUSE_AFTER);
        }
    }

    void ItemDescriptions::finish(std::uint64_t argJob, std::chrono::seconds argWait) {
        // Only the item still being asked about ends here; a late call of an earlier one changes nothing.
        if (!busy || argJob != job) {
            return;
        }
        // Cleared first: a cancelled still answers its callback, which then matches nothing.
        if (const auto request = std::exchange(stillRequest, 0)) {
            if (const auto* api = Phantasm::itemStills()) {
                api->CancelStill(Phantasm::client(), request);
            }
        }
        busy = false;
        resumeAt = Clock::now() + argWait;
    }
}
