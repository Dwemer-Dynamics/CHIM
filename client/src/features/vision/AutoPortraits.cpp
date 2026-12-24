// Automatic NPC headshots. See AutoPortraits.h.

#include "features/vision/AutoPortraits.h"

#include "core/AgentRegistry.h"
#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "features/npcs/ObjectNpcs.h"
#include "features/npcs/NpcRegistration.h"
#include "features/vision/ManualCapture.h"
#include "features/vision/Soulgaze.h"

#include "net/ApiClient.h"
#include "skyrim/GameTask.h"

#include <algorithm>
#include <bit>
#include <vector>

namespace chim {
    AutoPortraits& AutoPortraits::get() {
        static auto* instance = new AutoPortraits();
        return *instance;
    }

    bool AutoPortraits::available() {
        // VR renders only an actor under the crosshair, so a headshot of an NPC nobody aims at would always fail.
        return !REL::Module::IsVR() && ManualCapture::hasActorRenderer();
    }

    void AutoPortraits::setAutomatic(bool argEnabled) {
        // A capture already in progress can finish. Manual refresh remains available.
        std::lock_guard lock(mutex);
        automatic = argEnabled;
        nextAutomatic = std::chrono::steady_clock::now() + AUTOMATIC_PAUSE;
    }

    void AutoPortraits::onManaged(const std::string& argRid, const std::string& argSessionId, const std::string& argImageId) {
        // A result of a new session starts both lists afresh; the server answers again for every NPC after a load.
        std::lock_guard lock(mutex);
        if (argSessionId != sessionId) {
            sessionId = argSessionId;
            images.clear();
            waiting.clear();
            lastChecked.clear();
            refreshes.clear();
        }
        if (!argImageId.empty()) {
            images[argRid] = argImageId;
            waiting.erase(argRid);
        } else if (!images.contains(argRid) && waiting.size() < MAX_WAITING) {
            // Give each newcomer time to load without postponing older requests.
            waiting.try_emplace(argRid);
        }
    }

    void AutoPortraits::requestRefresh(const std::string& argRid) {
        // Taken before any first headshot; a second request for the same NPC is not queued twice.
        std::lock_guard lock(mutex);
        if (std::none_of(refreshes.begin(), refreshes.end(), [&argRid](const auto& argQueued) { return argQueued.first == argRid; })) {
            refreshes.emplace_back(argRid, std::chrono::steady_clock::now() + REFRESH_TIMEOUT);
        }
    }

    std::string AutoPortraits::imageFor(const std::string& argRid) {
        // Only this session's answers are kept, so an id from another game is never returned.
        std::lock_guard lock(mutex);
        const auto found = images.find(argRid);
        return found != images.end() ? found->second : std::string{};
    }

    void AutoPortraits::onFaceChanged() {
        faceChanged = true;
        settled = std::chrono::steady_clock::now() + std::chrono::seconds(10);
    }

    std::string AutoPortraits::playerImage() const {
        return playerEpoch == LoadEpoch::ready() ? playerPortrait : std::string{};
    }

    // Compare persistent form IDs and face values, never a pointer or a transient pose.
    static std::string playerLook(RE::PlayerCharacter& argPlayer) {
        const auto* race = argPlayer.GetRace();
        std::string look = std::to_string(race ? race->GetFormID() : 0);
        // Track the actual face too. Saves of the same playthrough can have different hair and sliders.
        std::uint32_t face = 2166136261u;
        const auto add = [&face](std::uint32_t argPart) { face = (face ^ argPart) * 16777619u; };
        if (const auto* base = argPlayer.GetActorBase()) {
            add(static_cast<std::uint32_t>(base->GetSex()));
            add(std::bit_cast<std::uint32_t>(base->weight));
            if (base->headRelatedData && base->headRelatedData->hairColor) {
                add(base->headRelatedData->hairColor->GetFormID());
            }
            for (int index = 0; base->headParts && index < base->numHeadParts; ++index) {
                if (base->headParts[index]) {
                    add(base->headParts[index]->GetFormID());
                }
            }
            if (base->faceData) {
                for (const auto morph : base->faceData->morphs) {
                    add(std::bit_cast<std::uint32_t>(morph));
                }
                for (const auto part : base->faceData->parts) {
                    add(static_cast<std::uint32_t>(part));
                }
            }
        }
        look += "-" + std::to_string(face);
        // Head, hair, torso, amulet, long hair, circlet and ears. Weapons and ammo do not affect the headshot.
        for (const unsigned index : {0u, 1u, 2u, 5u, 11u, 12u, 13u}) {
            const auto* part = argPlayer.GetWornArmor(static_cast<RE::BGSBipedObjectForm::BipedObjectSlot>(1u << index));
            look += "-" + std::to_string(part ? part->GetFormID() : 0);
        }
        return look;
    }

    // Poll the gallery for manual requests even when automatic portraits are off. A load invalidates
    // every pending result. Only the game thread inspects the player and updates this schedule.
    bool AutoPortraits::updatePlayer(RE::PlayerCharacter& argPlayer, bool argAutomatic) {
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session || !argPlayer.Is3DLoaded() || argPlayer.IsDead()) {
            return false;
        }
        const auto now = std::chrono::steady_clock::now();
        if (playerEpoch != session->localEpoch) {
            if (playerEpoch) {
                faceChanged = false;
            }
            playerEpoch = session->localEpoch;
            playerPortrait.clear();
            observedLook.clear();
            savedLook.clear();
            requested = statusKnown = false;
            checkStatus = {};
        }
        if (now >= checkStatus) {
            checkStatus = now + std::chrono::seconds(20);
            ApiClient::get().get("/api/v1/edit/gallery/player/" + session->playthroughId, [this, origin = *session, ticket = ++statusTicket](const ApiResponse& argAnswer) {
                const auto* tasks = SKSE::GetTaskInterface();
                if (!tasks || argAnswer.status != 200 || !argAnswer.body.is_object()) {
                    return;
                }
                GameTask::add(tasks, [this, origin, ticket, data = argAnswer.body] {
                    if (!LoadEpoch::matches(origin) || ticket != statusTicket || !data.contains("signature") || !data["signature"].is_string() ||
                        !data.contains("image_id") || !data["image_id"].is_string() || !data.contains("refresh") || !data["refresh"].is_boolean()) {
                        return;
                    }
                    const auto& image = data["image_id"].get_ref<const std::string&>();
                    const auto& signature = data["signature"].get_ref<const std::string&>();
                    if (image.size() <= 36 && signature.size() <= 256) {
                        playerPortrait = image;
                        savedLook = signature;
                        requested = data["refresh"].get<bool>();
                        statusKnown = true;
                    }
                });
            }, session->localEpoch);
        }
        if (!statusKnown || (!argAutomatic && !requested) || !ManualCapture::hasActorRenderer()) {
            return false;
        }
        const auto look = playerLook(argPlayer);
        if (observedLook != look) {
            observedLook = look;
            settled = now + std::chrono::seconds(10);
        }
        if ((!requested && !faceChanged && look == savedLook) || now < settled) {
            return false;
        }
        const bool changed = faceChanged;
        running = ManualCapture::get().startHeadshot(argPlayer, true, [this, origin = *session, look, changed](const std::string& argImage, bool) {
            running = false;
            if (!LoadEpoch::matches(origin)) {
                return;
            }
            if (argImage.empty()) {
                faceChanged = faceChanged || changed;
                settled = std::chrono::steady_clock::now() + std::chrono::minutes(1);
                return;
            }
            savedLook = look;
            requested = false;
            statusKnown = false;
            checkStatus = {};
        }, look);
        if (running) {
            ++statusTicket;
            faceChanged = false;
        }
        return running;
    }

    void AutoPortraits::onPlayerUpdate() {
        // Cheap until there is work: a clock check, then the lists. Combat, menus, a pause or another capture wait.
        const auto now = std::chrono::steady_clock::now();
        if (running || now < nextCheck) {
            return;
        }
        nextCheck = now + CHECK_INTERVAL;
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* ui = RE::UI::GetSingleton();
        if (!player || player->IsInCombat() || (ui && ui->GameIsPaused()) || Soulgaze::inputBlocked() ||
            ManualCapture::get().isBusy()) {
            return;
        }
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        bool enabled;
        {
            std::lock_guard lock(mutex);
            enabled = automatic.value_or(Config::get().visionAutoPortraits);
        }
        if (updatePlayer(*player, enabled) || !available()) {
            return;
        }
        std::string refresh;
        std::vector<std::string> candidates;
        {
            std::lock_guard lock(mutex);
            if (!session || session->sessionId != sessionId) {
                return;
            }
            while (!refreshes.empty() && refreshes.front().second < now) {
                refreshes.pop_front();
                RE::SendHUDMessage::ShowHUDMessage("CHIM: the new portrait was not taken. Stay near the NPC and try again.", nullptr, false);
            }
            if (!refreshes.empty()) {
                refresh = refreshes.front().first;
            } else if (automatic.value_or(Config::get().visionAutoPortraits) && now >= nextAutomatic && !waiting.empty()) {
                auto entry = waiting.upper_bound(lastChecked);
                const auto count = std::min(BATCH_SIZE, waiting.size());
                for (std::size_t index = 0; index < count; ++index) {
                    if (entry == waiting.end()) {
                        entry = waiting.begin();
                    }
                    lastChecked = entry->first;
                    if (entry->second.attempts < MAX_ATTEMPTS && now >= entry->second.readyAt) {
                        candidates.push_back(lastChecked);
                    }
                    ++entry;
                }
            }
        }
        if (!refresh.empty()) {
            // The NPC the player asked about is taken first; it stays queued until its headshot could start.
            if (start(refresh, true)) {
                std::lock_guard lock(mutex);
                refreshes.pop_front();
            }
            return;
        }
        // Let the renderer collect standing loops from the portraits we already owe before it draws
        // seated or busy actors. Manual refresh stays first. No extra shots and no live pose changes.
        const auto end = candidates.end();
        const auto standing = std::find_if(candidates.begin(), end, [player](const std::string& argRid) {
            const auto agent = AgentRegistry::get().find(argRid);
            if (!agent || agent->state != Agent::State::MANAGED || !agent->actorHandle) {
                return false;
            }
            const auto actor = RE::Actor::LookupByHandle(agent->actorHandle);
            if (!actor || !actor->Is3DLoaded() || actor->IsDisabled() || actor->IsDead() || actor->IsDeleted()) {
                return false;
            }
            const auto* state = actor->AsActorState();
            return state && actor->GetPosition().GetDistance(player->GetPosition()) <= MAX_DISTANCE &&
                state->GetSitSleepState() == RE::SIT_SLEEP_STATE::kNormal && !state->IsWeaponDrawn() &&
                !actor->IsMoving() && !actor->IsInCombat() && !actor->IsSneaking() && !actor->GetOccupiedFurniture().get();
        });
        if (standing != end) {
            std::iter_swap(candidates.begin(), standing);
        }
        for (const auto& rid : candidates) {
            if (start(rid, false)) {
                return;
            }
        }
    }

    bool AutoPortraits::start(const std::string& argRid, bool argRefresh) {
        // The registry's live handle names the actor of this load; an unloaded, far, dead or disabled one waits.
        const auto agent = AgentRegistry::get().find(argRid);
        if (!agent || agent->state != Agent::State::MANAGED) {
            return false;
        }
        RE::NiPointer<RE::TESObjectREFR> subject;
        if (agent->kind == NpcRegistration::OBJECT_KIND) {
            for (const auto& object : ObjectNpcs::around(MAX_DISTANCE)) {
                if (object.rid == argRid) {
                    subject.reset(RE::TESForm::LookupByID<RE::TESObjectREFR>(object.location));
                    break;
                }
            }
        } else if (agent->actorHandle) {
            const auto actor = RE::Actor::LookupByHandle(agent->actorHandle);
            const auto* player = RE::PlayerCharacter::GetSingleton();
            if (actor && player && actor->Is3DLoaded() && !actor->IsDisabled() && !actor->IsDead() && !actor->IsDeleted() &&
                actor->GetPosition().GetDistance(player->GetPosition()) <= MAX_DISTANCE) {
                subject = actor;
            }
        }
        if (!subject) {
            return false;
        }
        const auto name = Text::limit(agent->name, 64);
        const auto started = ManualCapture::get().startHeadshot(*subject, argRefresh, [this, argRid, argRefresh, name](const std::string& argImageId, bool argStored) {
            running = false;
            {
                std::lock_guard lock(mutex);
                nextAutomatic = std::chrono::steady_clock::now() + AUTOMATIC_PAUSE;
                if (!argImageId.empty()) {
                    images[argRid] = argImageId;
                    waiting.erase(argRid);
                } else if (const auto found = waiting.find(argRid); found != waiting.end()) {
                    ++found->second.attempts;
                }
            }
            // Only a refresh the player asked for is announced; automatic headshots are silent.
            if (argRefresh) {
                const auto notice = argStored ? "CHIM: new portrait of " + name + " stored." : "CHIM: the portrait of " + name + " could not be updated.";
                RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
            }
        });
        running = started;
        return started;
    }
}
