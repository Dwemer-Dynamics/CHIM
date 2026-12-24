// Action events. See ActionEvents.h.

#include "features/context/ActionEvents.h"
#include "skyrim/GameTask.h"
#include "skyrim/PlayerGrab.h"
#include "skyrim/Crosshair.h"
#include "skyrim/DrinkAnimation.h"

#include "core/Config.h"
#include "features/plugins/NpcOverrides.h"
#include "core/LoadEpoch.h"
#include "core/Log.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ContextEvents.h"
#include "features/context/DetailEvents.h"
#include "features/context/KillDetails.h"
#include "features/context/Resurrections.h"
#include "features/context/SmartWait.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/npcs/NpcRegistration.h"
#include "features/quests/QuestMilestones.h"
#include "features/references/ReferenceResolver.h"
#include "net/ApiClient.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/PlayerFollowers.h"

#include <algorithm>
#include <array>
#include <cctype>
#include <cmath>
#include <format>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <unordered_set>
#include <utility>
#include <vector>

namespace chim {
    namespace {
        // Above this many remembered actions, entries older than the longest window are dropped.
        constexpr std::size_t MAX_REMEMBERED_ACTIONS = 512;
        constexpr auto        LONGEST_REPEAT_WINDOW = std::chrono::seconds(60);
    }

    void ActionEvents::onWeapon(RE::Actor* argActor, RE::TESForm* argWeapon, bool argDrawn) {
        // The weapon's name, when known, makes the description specific.
        if (!isTracked(argActor)) {
            return;
        }
        const auto     weaponName = argWeapon ? Text::from(argWeapon->GetName()) : std::string();
        nlohmann::json details = nlohmann::json::object();
        if (argWeapon) {
            details["item_rid"] = ReferenceResolver::toRid(argWeapon->GetFormID());
            if (!weaponName.empty()) {
                details["item_name"] = weaponName;
            }
        }
        const auto what = weaponName.empty() ? std::string(argDrawn ? "a weapon" : "their weapon") : weaponName;
        sendAction(argActor, argDrawn ? "draw_weapon" : "sheathe_weapon", std::format("{} {} {}.", nameOf(argActor), argDrawn ? "draws" : "sheathes", what),
            std::move(details));
    }

    void ActionEvents::onShout(RE::Actor* argActor, RE::TESForm* argShout) {
        // Shouts are rare and loud, so every one is reported.
        if (!isTracked(argActor)) {
            return;
        }
        const auto shoutName = argShout ? Text::from(argShout->GetName()) : std::string();
        nlohmann::json details = nlohmann::json::object();
        if (!shoutName.empty()) {
            details["shout"] = shoutName;
        }
        sendAction(argActor, "shout", shoutName.empty() ? nameOf(argActor) + " shouts." : std::format("{} shouts {}.", nameOf(argActor), shoutName), std::move(details));
    }

    void ActionEvents::onDeath(RE::Actor* argVictim, RE::Actor* argKiller) {
        // With a killer the killer is the actor and the victim the target; otherwise the victim
        // simply died. Reported when either side is tracked, so a follower's kill far away counts.
        // A death the server watches for its lore is queued first, whether or not anyone is tracked.
        QuestMilestones::get().onActorDeath(argVictim);
        if (!argVictim || (!isTracked(argVictim) && !isTracked(argKiller))) {
            return;
        }
        if (isTracked(argVictim)) {
            Resurrections::get().onDeath(*argVictim);
        }
        if (!argKiller || argKiller == argVictim) {
            sendAction(argVictim, "died", nameOf(argVictim) + " died.");
            return;
        }
        // Classify only deaths whose participants and party status can be read at the event.
        const bool readable = ActorCondition::onMainThread();
        const bool ambient = readable && !argKiller->IsPlayerRef() && !argVictim->IsPlayerRef()
            && !argKiller->IsPlayerTeammate() && !argVictim->IsPlayerTeammate()
            && !argKiller->IsCommandedActor() && !argVictim->IsCommandedActor();
        const bool finisher = readable && (argKiller->IsInKillMove() || argVictim->IsInKillMove());
        const auto epoch = LoadEpoch::ready();
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            reportKill(*argVictim, *argKiller, ambient, finisher);
            return;
        }
        // The game may report the lethal hit just after the death, so the kill is read one task later.
        GameTask::add(tasks, [victimHandle = argVictim->GetHandle(), killerHandle = argKiller->GetHandle(), ambient, finisher, epoch]() {
            const auto victim = victimHandle.get();
            const auto killer = killerHandle.get();
            if (LoadEpoch::isReady(epoch) && victim && killer) {
                reportKill(*victim, *killer, ambient, finisher);
            }
        });
    }

    void ActionEvents::reportKill(RE::Actor& argVictim, RE::Actor& argKiller, bool argAmbient, bool argFinisher) {
        // The description stays the plain sentence; the server words the weapon, finisher and foe from the fields.
        auto kill = KillDetails::read(argVictim, argKiller, argFinisher);
        auto& killer = *kill.killer;
        auto  details = kill.details;
        const auto victimName = nameOf(&argVictim);
        details["target_name"] = victimName;
        if (argAmbient) {
            details["ambient_combat"] = true;
        }
        sendAction(&killer, "killed", std::format("{} killed {}.", nameOf(&killer), victimName), std::move(details), &argVictim);
        if (!kill.notable) {
            return;
        }
        // A dragon or far stronger foe brought down by the party gets a follower's remark once the fight is over.
        nlohmann::json remark = {{"foe", kill.foe}, {"victim", Text::limit(victimName, 80)},
            {"killer_rid", ReferenceResolver::toRid(killer.GetFormID())}, {"finisher", kill.details.contains("finisher")}};
        for (const char* field : {"weapon", "spell"}) {
            if (kill.details.contains(field)) {
                remark["means"] = Text::limit(kill.details[field].get<std::string>(), 80);
            }
        }
        DialogueRequests::noteEventComment("mighty_kill", std::move(remark));
    }

    void ActionEvents::onCombat(RE::Actor* argActor, RE::Actor* argTarget, bool argStarted) {
        // The game reports combat state for every fighter, often several times; repeats are dropped.
        if (!argActor || (!isTracked(argActor) && !isTracked(argTarget))) {
            return;
        }
        const auto action = argStarted ? "combat_start" : "combat_end";
        if (isRepeat(argActor, action, COMBAT_REPEAT)) {
            return;
        }
        if (argStarted && argTarget) {
            sendAction(argActor, action, std::format("{} attacks {}.", nameOf(argActor), nameOf(argTarget)), nlohmann::json::object(), argTarget);
        } else {
            sendAction(argActor, action, nameOf(argActor) + (argStarted ? " enters combat." : " stops fighting."));
        }
    }

    void ActionEvents::onBleedout(RE::Actor* argActor) {
        // The old plugin's wording, which NPCs reacted to well.
        if (isTracked(argActor)) {
            sendAction(argActor, "bleedout", nameOf(argActor) + " falls to the ground, almost unconscious.");
            if (argActor->IsPlayerRef()) {
                DialogueRequests::noteEventComment("bleedout");
            }
        }
    }

    void ActionEvents::onVampireFeed(RE::Actor* argFeeder, RE::Actor* argVictim, const std::string& argVictimName) {
        // Always sent for a feed CHIM started: the feeder is the managed NPC the player was talking to.
        if (!argFeeder) {
            return;
        }
        const auto victimName = argVictim ? nameOf(argVictim) : argVictimName;
        nlohmann::json details = {{"target_name", victimName}};
        sendAction(argFeeder, "vampire_feed", std::format("{} kneels over {} and drinks their blood.", nameOf(argFeeder), victimName),
            std::move(details), argVictim);
    }

    void ActionEvents::onTrackedStat(const RE::BSFixedString& argStat) {
        // The engine's statistic names, the same in every game language; the old plugin reacted to the same three.
        auto* player = RE::PlayerCharacter::GetSingleton();
        const std::string_view stat = argStat.empty() ? std::string_view() : std::string_view(argStat.c_str());
        if (!player) {
            return;
        }
        if (stat == "Level Increases") {
            // The statistic counts level increases, so the player's own level is read instead.
            const auto level = player->GetLevel();
            sendAction(player, "level_up", std::format("The player reaches level {}.", level), {{"level", level}});
            DialogueRequests::noteEventComment("level_up");
        } else if (stat == "Shouts Learned") {
            sendAction(player, "shout_learned", "The player learns a new shout.");
            DialogueRequests::noteEventComment("shout_learned");
        } else if (stat == "Words of Power Learned") {
            sendAction(player, "word_learned", "The player learns a new Word of Power.");
            // A new word and a new shout get the same comment, shout_learned.
            DialogueRequests::noteEventComment("shout_learned");
        } else if (stat == "Dragon Souls Collected") {
            sendAction(player, "dragon_soul", "The player absorbs a dragon's soul.");
            DialogueRequests::noteEventComment("dragon_soul");
        } else if (stat == "Locks Picked") {
            // The lock is the lockpicking menu's target, still set when the statistic counts the pick.
            const auto target = RE::LockpickingMenu::GetTargetReference();
            const auto name = target ? Text::from(target->GetDisplayFullName()) : std::string();
            const auto* owner = target ? target->GetOwner() : nullptr;
            auto* cell = target ? target->GetParentCell() : nullptr;
            if (!owner && cell) {
                owner = cell->GetOwner();
            }
            // Owned by someone else: another NPC, or a faction the player does not belong to (not the player's house).
            bool owned = false;
            if (const auto* faction = owner ? owner->As<RE::TESFaction>() : nullptr) {
                owned = !player->IsInFaction(faction);
            } else if (owner) {
                owned = owner != player->GetActorBase();
            }
            nlohmann::json details = {{"owned", owned}};
            if (!name.empty()) {
                details["target"] = Text::limit(name, 80);
            }
            sendAction(player, "lockpick", name.empty() ? std::string("The player picks a lock.") : std::format("The player picks the lock of {}.", name),
                {{"owned", owned}});
            DialogueRequests::noteEventComment("lockpick", std::move(details));
        }
    }

    void ActionEvents::onSleep(bool argStarted, bool argInterrupted) {
        // Only the player sleeps through this event. Those around see the player go to bed; the time
        // slept reaches every NPC when the player wakes up.
        if (argStarted) {
            // A Smart Wait scene belongs to a wait, never to a sleep.
            SmartWait::cancel("sleep", true);
            beginSkip(sleepStart);
            sendAction(RE::PlayerCharacter::GetSingleton(), "sleep_start", "The player goes to sleep.");
        } else {
            endSkip(sleepStart, "sleep", argInterrupted);
        }
    }

    void ActionEvents::onWait(bool argStarted, bool argInterrupted) {
        // Waiting is only worth reporting once it ends, with the time that passed. A wait seen while
        // the player sleeps belongs to that sleep, which reports the time itself.
        if (sleepStart.active) {
            spdlog::info("time_skip_ignored cause=wait reason=sleeping");
            return;
        }
        if (argStarted) {
            beginSkip(waitStart);
            SmartWait::onWaitStarted();
        } else {
            endSkip(waitStart, "wait", argInterrupted);
            // A Smart Wait scene the finished wait did not take (cut short, too short or unidentified) is dropped.
            SmartWait::cancel("wait_not_finished", true);
        }
    }

    void ActionEvents::beginSkip(SkipStart& argStart) {
        // The calendar counts days as a float; a later start replaces one whose end never came.
        const auto* calendar = RE::Calendar::GetSingleton();
        argStart = {calendar != nullptr, calendar ? static_cast<double>(calendar->GetCurrentGameTime()) : 0.0, LoadEpoch::ready()};
    }

    void ActionEvents::endSkip(SkipStart& argStart, const char* argCause, bool argInterrupted) {
        // A start from an earlier load, or none at all, cannot measure this skip, so it is dropped
        // rather than guessed. The event carries the game time of the end, the moment time jumped to.
        const auto start = argStart;
        argStart = {};
        const auto* calendar = RE::Calendar::GetSingleton();
        auto*       player = RE::PlayerCharacter::GetSingleton();
        if (!start.active || !calendar || !player || !LoadEpoch::isReady(start.epoch)) {
            spdlog::info("time_skip_dropped cause={} reason=no_start", argCause);
            return;
        }
        const auto hours = (static_cast<double>(calendar->GetCurrentGameTime()) - start.gameDays) * 24.0;
        if (hours < MIN_SKIP_HOURS) {
            spdlog::info("time_skip_dropped cause={} reason=too_short hours={}", argCause, hours);
            return;
        }
        // Two decimals are enough for the text the server writes ("2.5 hours", "40 minutes").
        const auto     rounded = std::round(hours * 100.0) / 100.0;
        nlohmann::json payload = {{"cause", argCause}, {"hours", rounded}, {"interrupted", argInterrupted}};
        if (argInterrupted) {
            ContextEvents::send("time.skip", {{player, "actor"}}, std::move(payload));
            return;
        }
        // A full night's sleep may get a remark from a companion once the player is up.
        if (std::string_view(argCause) == "sleep" && rounded >= 4.0) {
            DialogueRequests::noteEventComment("woke_up", {{"hours", rounded}});
        }
        // A wait or a sleep that ran to its end gets one request_id, made here and never again, with the
        // session it began in, so the server can tell this skip from a repeat of it (a full night's sleep
        // may be what the server writes a diary entry for). The audience is the same as send() reads: the
        // player as actor and the loaded party, with no bystanders added.
        std::optional<ContextEvents::EventIdentity> identity;
        if (const auto session = LoadEpoch::sessionOf(start.epoch)) {
            identity = ContextEvents::EventIdentity{Uuid::random(), *session};
        } else {
            spdlog::info("time_skip_identity_omitted cause={} reason=no_session", argCause);
        }
        // The scan runs only while this load's identity and the advertised capability are both current.
        // An interrupted skip never reaches here. A missing scan stays off the body; an empty list does not.
        const auto nearbyGeneration = identity ? ServerHandshake::get().timeSkipNearbyGeneration() : std::nullopt;
        std::optional<nlohmann::json> diaryNearby;
        if (identity && nearbyGeneration) {
            diaryNearby = scanDiaryNearby(std::string_view(argCause) == "sleep");
        }
        if (identity && diaryNearby) {
            spdlog::info("time_skip_nearby_observed cause={} count={} request_id={}", argCause, diaryNearby->size(), identity->requestId);
        } else if (identity) {
            spdlog::info("time_skip_nearby_omitted cause={} reason={} request_id={}", argCause,
                nearbyGeneration ? "scan_unavailable" : "no_capability", identity->requestId);
        }
        // A Smart Wait scene goes only with an identified wait, and only while smart_wait is still advertised.
        std::optional<SmartWait::Taken> scene;
        if (identity && std::string_view(argCause) == "wait") {
            scene = SmartWait::takeForWait(start.epoch);
        }
        ApiClient::PrepareBody prepare;
        if (identity && ((diaryNearby && nearbyGeneration) || scene)) {
            const auto session = identity->session;
            const auto generation = nearbyGeneration.value_or(0);
            const auto sceneGeneration = scene ? std::optional<std::uint64_t>(scene->generation) : std::nullopt;
            prepare = [generation, sceneGeneration, session](nlohmann::json& argBody) {
                // Asked again on the worker, with no game objects. A stale session or capability drops only that field.
                if (!argBody.is_object()) {
                    return;
                }
                const bool sessionCurrent = LoadEpoch::matches(session);
                if (argBody.contains(ContextEvents::DIARY_NEARBY_FIELD) &&
                    (!sessionCurrent || ServerHandshake::get().timeSkipNearbyGeneration() != generation)) {
                    argBody.erase(ContextEvents::DIARY_NEARBY_FIELD);
                    spdlog::info("time_skip_nearby_omitted reason={} {}", sessionCurrent ? "capability_changed" : "stale_session",
                        Log::correlation(argBody).format());
                }
                // An older server refuses smart_wait with 400, which would lose the whole skip, so it goes only to the
                // connection that advertised it.
                if (argBody.contains(ContextEvents::SMART_WAIT_FIELD) &&
                    (!sessionCurrent || ServerHandshake::get().smartWaitGeneration() != sceneGeneration)) {
                    argBody.erase(ContextEvents::SMART_WAIT_FIELD);
                    spdlog::info("smart_wait_omitted reason={} {}", sessionCurrent ? "capability_changed" : "stale_session",
                        Log::correlation(argBody).format());
                }
            };
        }
        auto characters = nlohmann::json::array();
        characters.push_back({{"rid", ReferenceResolver::toRid(player->GetFormID())}, {"role", "actor"}});
        ContextEvents::sendCaptured("time.skip", std::move(characters), ContextEvents::party(), std::move(payload), start.epoch,
            ContextEvents::currentGametm(), {}, identity, std::move(diaryNearby), std::move(prepare),
            scene ? std::optional<std::string>(std::move(scene->text)) : std::nullopt);
        // The scene went with the skip; the selected private narrator now tells only the player of that wait, read
        // back by the skip's request_id once the Wait menu has closed.
        if (scene && identity) {
            NarratorDialogue::requestSmartWait(identity->session, identity->requestId);
        }
    }

    std::optional<nlohmann::json> ActionEvents::scanDiaryNearby(bool argSleep) {
        // Read the current high-process actors directly because the witness cache can still hold
        // the actors seen before the skip.
        if (!ActorCondition::onMainThread()) {
            return std::nullopt;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* processLists = RE::ProcessLists::GetSingleton();
        if (!player || !processLists) {
            return std::nullopt;
        }
        const auto origin = player->GetPosition();
        const auto radius = Config::get().listenDistance;
        struct Candidate {
            float       distance = 0.0f;
            std::string rid;
        };
        std::vector<Candidate> candidates;
        for (auto& handle : processLists->highActorHandles) {
            auto actor = handle.get();
            if (!actor || actor->IsPlayerRef() || actor->IsDeleted() || actor->IsDisabled() || actor->IsDead() || !actor->Is3DLoaded()) {
                continue;
            }
            const auto distance = origin.GetDistance(actor->GetPosition());
            if (!std::isfinite(distance) || distance > radius) {
                continue;
            }
            // The [Npcs] policy decides who is listed. Sleep has no party author, so an active follower
            // stays in the list whatever its kind.
            const bool discovered = NpcRegistration::isAllowedKind(actor.get());
            if (!discovered && (!argSleep || PlayerFollowers::standingOf(*actor) != PlayerFollowers::Standing::ACTIVE)) {
                continue;
            }
            const auto formId = actor->GetFormID();
            if (formId == 0) {
                continue;
            }
            const auto rid = ReferenceResolver::toRid(formId);
            const auto parsed = ReferenceResolver::parseRid(rid);
            if (!parsed || *parsed != formId) {
                continue;
            }
            candidates.push_back({distance, rid});
        }
        std::ranges::sort(candidates, [](const Candidate& argLeft, const Candidate& argRight) {
            if (argLeft.distance != argRight.distance) {
                return argLeft.distance < argRight.distance;
            }
            return argLeft.rid < argRight.rid;
        });
        nlohmann::json list = nlohmann::json::array();
        std::unordered_set<std::string> seen;
        for (const auto& candidate : candidates) {
            if (list.size() >= DIARY_NEARBY_LIMIT) {
                break;
            }
            if (!seen.insert(candidate.rid).second) {
                continue;
            }
            list.push_back(nlohmann::json::object({{"rid", candidate.rid}}));
        }
        return list;
    }

    void ActionEvents::onSpellCast(RE::Actor* argCaster, RE::FormID argSpellId) {
        // Combat mages cast every second, so the same spell by the same caster is reported once a window.
        const auto* spell = RE::TESForm::LookupByID<RE::SpellItem>(argSpellId);
        const auto  spellName = spell ? Text::from(spell->GetName()) : std::string();
        if (!isTracked(argCaster) || spellName.empty()) {
            return;
        }
        auto*      target = spellTarget(*argCaster, *spell);
        const auto targetName = target ? nameOf(target) : std::string();
        // The same spell on someone else is news of its own.
        const auto targetKey = targetName.empty() ? std::string() : "@" + ReferenceResolver::toRid(target->GetFormID());
        if (isRepeat(argCaster, "cast_spell:" + spellName + targetKey, SPELL_REPEAT)) {
            return;
        }
        nlohmann::json details = {{"spell", spellName}, {"spell_rid", ReferenceResolver::toRid(argSpellId)}};
        if (targetName.empty()) {
            sendAction(argCaster, "cast_spell", std::format("{} casts {}.", nameOf(argCaster), spellName), std::move(details));
            return;
        }
        details["target_name"] = targetName;
        // Someone the plugin does not manage is named but not listed in the event.
        sendAction(argCaster, "cast_spell", std::format("{} casts {} on {}.", nameOf(argCaster), spellName, targetName), std::move(details),
            isTracked(target) ? target : nullptr);
    }

    RE::Actor* ActionEvents::spellTarget(RE::Actor& argCaster, const RE::SpellItem& argSpell) {
        // A spell on the caster alone, or on a spot, names nobody.
        const auto delivery = argSpell.GetDelivery();
        if (!ActorCondition::onMainThread() || delivery == RE::MagicSystem::Delivery::kSelf ||
            delivery == RE::MagicSystem::Delivery::kTargetLocation) {
            return nullptr;
        }
        // NPCs and scripted casts keep the actor they aim at on the casting hand or voice.
        using Source = RE::MagicSystem::CastingSource;
        for (const auto source : {Source::kLeftHand, Source::kRightHand, Source::kOther, Source::kInstant}) {
            const auto* magic = argCaster.GetMagicCaster(source);
            if (!magic || magic->currentSpell != &argSpell) {
                continue;
            }
            const auto reference = magic->desiredTarget.get();
            auto*      actor = reference ? reference->As<RE::Actor>() : nullptr;
            if (actor && actor != &argCaster) {
                return actor;
            }
        }
        // The player aims with the crosshair, which holds no target on the caster itself.
        const auto* pick = argCaster.IsPlayerRef() ? RE::CrosshairPickData::GetSingleton() : nullptr;
        if (!pick) {
            return nullptr;
        }
        const auto looked = Crosshair::target(pick);
        auto*      actor = looked ? looked->As<RE::Actor>() : nullptr;
        return actor && actor != &argCaster ? actor : nullptr;
    }

    void ActionEvents::onReanimated(RE::Actor* argRaised, RE::Actor* argCaster, const std::string& argSpell, std::optional<double> argHoursLeft) {
        // With a known caster the caster is the actor and the raised one the target.
        if (!argRaised || (!isTracked(argRaised) && !isTracked(argCaster))) {
            return;
        }
        const auto     raisedName = nameOf(argRaised);
        nlohmann::json details = {{"target_name", raisedName}};
        if (!argSpell.empty()) {
            details["spell"] = argSpell;
        }
        if (argHoursLeft) {
            details["duration_game_hours"] = std::round(*argHoursLeft * 100.0) / 100.0;
        }
        if (argCaster && argCaster != argRaised) {
            sendAction(argCaster, "reanimate", std::format("{} raises {} from the dead.", nameOf(argCaster), raisedName), std::move(details), argRaised);
        } else {
            sendAction(argRaised, "reanimated", raisedName + " is raised from the dead.", std::move(details));
        }
    }

    void ActionEvents::onReanimationEnded(RE::Actor* argRaised) {
        // Reported however far the body is, so the server never keeps a state the game has ended.
        if (argRaised) {
            sendAction(argRaised, "reanimation_end", std::format("The magic that raised {} ends.", nameOf(argRaised)));
        }
    }

    void ActionEvents::onResurrected(RE::Actor* argActor) {
        if (argActor && !argActor->IsPlayerRef() && isTracked(argActor)) {
            sendAction(argActor, "resurrected", nameOf(argActor) + " has returned from the dead.");
        }
    }

    void ActionEvents::onFurniture(RE::Actor* argActor, RE::TESObjectREFR* argFurniture, bool argEntered) {
        // Chairs, beds, benches, workstations: NPCs in towns use them all the time, so repeats are dropped.
        if (!argFurniture || !isTracked(argActor)) {
            return;
        }
        const auto furnitureName = nameOf(argFurniture);
        const auto action = argEntered ? "use_furniture" : "leave_furniture";
        if (argActor->IsPlayerRef()) {
            DetailEvents::onPlayerFurniture(argEntered, furnitureName);
        }
        // The furniture switch of the small gameplay events; crafting above is told whatever it says.
        if (furnitureName.empty() || !DetailEvents::allows(DetailEvents::Event::FURNITURE) ||
            isRepeat(argActor, std::string(action) + ":" + furnitureName, FURNITURE_REPEAT)) {
            return;
        }
        sendAction(argActor, action, std::format("{} {} the {}.", nameOf(argActor), argEntered ? "starts using" : "stops using", furnitureName),
            {{"furniture", furnitureName}, {"furniture_rid", ReferenceResolver::toRid(argFurniture->GetFormID())}});
    }

    void ActionEvents::onActivate(RE::TESObjectREFR* argActivator, RE::TESObjectREFR* argActivated) {
        // The game sends this for every door, plant and chest; only mounts and DetailEvents' activators are reported.
        if (DetailEvents::onActivate(argActivator, argActivated)) {
            return;
        }
        onMountActivated(argActivator, argActivated);
    }

    void ActionEvents::onMountActivated(RE::TESObjectREFR* argActivator, RE::TESObjectREFR* argActivated) {
        // The event comes before the mount changes, so IsOnMount still tells the old state. The
        // wording is the old plugin's; companions read "the party rides" as a cue to follow on horseback.
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* mount = argActivated ? argActivated->As<RE::Actor>() : nullptr;
        if (!player || argActivator != player || !mount || !mount->IsAMount()) {
            return;
        }
        const bool mounting = !player->IsOnMount();
        const auto mountName = nameOf(mount);
        const auto description = mounting ? std::format("The player mounts the horse '{}'. The party rides now.", mountName)
                                          : std::format("The player dismounts the horse '{}'. The party does not ride anymore.", mountName);
        sendAction(player, mounting ? "mount" : "dismount", description,
            {{"mount_name", mountName}, {"mount_rid", ReferenceResolver::toRid(mount->GetFormID())}});
    }

    void ActionEvents::onFastTravel(float argHours) {
        // The location event that follows tells where the player arrived.
        const auto hours = std::round(argHours * 10.0f) / 10.0f;
        sendAction(RE::PlayerCharacter::GetSingleton(), "fast_travel", std::format("The player travels for {} hours.", hours), {{"hours", hours}});
        // The arrival may get a companion's remark (vanilla and hired carriages travel this way too); the place is named
        // when the comment is asked for, once the destination has loaded.
        DialogueRequests::noteEventComment("fast_travel_arrival", {{"hours", hours}});
    }

    void ActionEvents::onRaceSwitched(RE::Actor* argActor) {
        // Werewolf and vampire lord transformations, and the way back.
        const auto* race = argActor ? argActor->GetRace() : nullptr;
        const auto  raceName = race ? Text::from(race->GetFullName()) : std::string();
        if (!isTracked(argActor) || raceName.empty()) {
            return;
        }
        sendAction(argActor, "transform", std::format("{} transforms into a {}.", nameOf(argActor), raceName), {{"race", raceName}});
    }

    void ActionEvents::pollGrabs(RE::FormID argTransferred) {
        // The previous reading is local to this load. Never replay a release into a different save.
        static std::uint64_t epoch = 0;
        static std::vector<PlayerGrab::Item> previous;
        const auto ready = LoadEpoch::ready();
        if (ready != epoch) {
            previous.clear();
            epoch = ready;
            PlayerGrab::changed();
        }
        if (!ready || (!argTransferred && !PlayerGrab::refreshDue())) {
            return;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !player->Is3DLoaded()) {
            return;
        }
        auto reading = PlayerGrab::items();
        if (!reading) {
            return;
        }
        auto& current = *reading;
        // A successful handoff may precede the engine clearing its grab handle by a frame.
        if (argTransferred) {
            std::erase_if(current, [argTransferred](const auto& item) { return item.id == argTransferred; });
        }
        const auto report = [player](const PlayerGrab::Item& item, bool grabbed) {
            const auto* action = grabbed ? "grab_item" : "release_item";
            const auto rid = ReferenceResolver::toRid(item.id);
            const auto description = std::format("The player {} {}.", grabbed ? "grabbed" : "stopped holding", item.name);
            sendAction(player, action, description, {{"item_name", item.name}, {"item_rid", ReferenceResolver::toRid(item.base)},
                {"reference_rid", rid}, {"hand", item.hand}});
            DialogueRequests::noteGrabChange(rid, item.name, grabbed);
        };
        // Compare world references across both hands. A hand switch changes the live scene only.
        for (const auto& item : previous) {
            if (std::ranges::find(current, item.id, &PlayerGrab::Item::id) == current.end()) {
                report(item, false);
            }
        }
        for (const auto& item : current) {
            if (std::ranges::find(previous, item.id, &PlayerGrab::Item::id) == previous.end()) {
                report(item, true);
            }
        }
        previous = std::move(current);
    }

    void ActionEvents::onGrip(RE::Actor* argNpc, const std::string& argEvent, const std::string& argText, float argNumber) {
        // GRIP always names the NPC as sender and the player as the one acting. Its text is a short body part,
        // reason or "stage|kind|cause" mood, cut to a bounded length before it reaches a description.
        if (!Config::get().gripEvents || !argNpc || argNpc->IsPlayerRef() || !isTracked(argNpc) || !argEvent.starts_with("GRIP_")) {
            return;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        const auto npc = nameOf(argNpc);
        const auto& text = argText;
        const auto type = argEvent.substr(5);
        auto details = nlohmann::json{{"source", "grip"}};
        // Keep the reported side and limb. A missing part must never turn into an invented location.
        const auto part = text.empty() ? std::string() : " by the " + text;
        if (type == "Grab") {
            details["body_part"] = text;
            details["ragdoll"] = argNumber >= 1.0f;
            const auto* pull = argNumber >= 1.0f ? " and pulls them off their feet" : "";
            sendAction(player, "grip_grab", std::format("The player grabs {}{}{}.", npc, part, pull), std::move(details), argNpc);
        } else if (type == "Release") {
            const bool thrown = text == "thrown";
            details["thrown"] = thrown;
            const auto description = thrown ? std::format("The player throws {}.", npc) : std::format("The player lets go of {}.", npc);
            sendAction(player, "grip_release", description, std::move(details), argNpc);
        } else if (type == "Ragdoll") {
            details["body_part"] = text;
            sendAction(player, "grip_ragdoll", std::format("The player yanks {}{} off their feet.", npc, part), std::move(details), argNpc);
        } else if (type == "Touch" || type == "Brush") {
            // GRIP sends a touch again whenever the hand moves to another area, and a brush up to once a second.
            const std::string action = type == "Touch" ? "grip_touch" : "grip_brush";
            if (text.empty() || isRepeat(argNpc, action + "|" + text, GRIP_TOUCH_REPEAT)) {
                return;
            }
            details["body_area"] = text;
            const auto description = type == "Touch" ? std::format("The player touches {}'s {}.", npc, text)
                                                     : std::format("The player's hand brushes across {}'s {}.", npc, text);
            sendAction(player, action, description, std::move(details), argNpc);
        } else if (type == "LeadStart") {
            sendAction(player, "grip_lead_start", std::format("The player starts leading {} along by the hand.", npc), std::move(details), argNpc);
        } else if (type == "LeadEnd") {
            details["reason"] = text;
            sendAction(player, "grip_lead_end", std::format("The player stops leading {}.", npc), std::move(details), argNpc);
        } else if (type == "Pin") {
            details["body_part"] = text;
            const auto target = text.empty() ? npc : npc + "'s " + text;
            sendAction(player, "grip_pin", std::format("The player pins {} in place.", target), std::move(details), argNpc);
        } else if (type == "Unpin") {
            details["reason"] = text;
            sendAction(argNpc, "grip_unpin", std::format("{} is no longer pinned in place.", npc), std::move(details));
        } else if (type == "Mood") {
            // stage is calm, annoyed, angry or fedup; kind is how the NPC knows the player; cause is grab or
            // touch-<area>. The number is how much the NPC has been bothered so far.
            const auto firstBar = text.find('|');
            const auto secondBar = firstBar == std::string::npos ? std::string::npos : text.find('|', firstBar + 1);
            if (secondBar == std::string::npos) {
                spdlog::debug("grip_mood_skipped reason=bad_text text={}", text);
                return;
            }
            const auto stage = text.substr(0, firstBar);
            const auto cause = text.substr(secondBar + 1);
            details["stage"] = stage;
            details["relation"] = text.substr(firstBar + 1, secondBar - firstBar - 1);
            details["cause"] = cause;
            details["bother"] = argNumber;
            const auto doing = cause.starts_with("touch-") ? "touching their " + cause.substr(6) : std::string("grabbing them");
            std::string description;
            if (stage == "calm") {
                description = std::format("{} calms down.", npc);
            } else if (stage == "annoyed") {
                description = std::format("{} is getting annoyed with the player for {}.", npc, doing);
            } else if (stage == "angry") {
                description = std::format("{} is angry with the player for {}.", npc, doing);
            } else if (stage == "fedup") {
                description = std::format("{} has had enough of the player {}.", npc, doing);
            } else {
                spdlog::debug("grip_mood_skipped reason=unknown_stage stage={}", stage);
                return;
            }
            sendAction(argNpc, "grip_mood", description, std::move(details));
        } else if (type == "FedUp") {
            details["reaction"] = text;
            std::string description = std::format("{} has had enough of the player.", npc);
            if (text == "attack") {
                description = std::format("{} has had enough of the player and attacks them.", npc);
            } else if (text == "flee") {
                description = std::format("{} has had enough of the player and runs off, calling for help.", npc);
            } else if (text == "guards") {
                description = std::format("{} has had enough of the player and calls the guards.", npc);
            }
            sendAction(argNpc, "grip_fed_up", description, std::move(details));
        }
    }

    void ActionEvents::onItemPickedUp(RE::FormID argItemId, std::int32_t argCount, std::int64_t argMinimumStackValue) {
        // An item without a name is nothing the NPCs could mention. The short repeat window only
        // stops a mod that picks up many copies at once from flooding the context.
        auto*       player = RE::PlayerCharacter::GetSingleton();
        const auto* item = RE::TESForm::LookupByID(argItemId);
        const auto  itemName = item ? Text::from(item->GetName()) : std::string();
        if (!player || itemName.empty()) {
            spdlog::info("item_pickup_ignored reason=no_name base={:08X}", argItemId);
            return;
        }
        // A positive minimum skips stacks worth less than it in total. The check runs before
        // isRepeat, so a skipped cheap stack does not hold back a valuable one of the same name.
        // A price of zero or below is kept: -1 means the form has no price, and a 0 from the
        // engine's value lookup cannot be told apart from an item it has no value for.
        if (argMinimumStackValue > 0) {
            const auto unitValue = static_cast<std::int64_t>(item->GetGoldValue());
            const auto stackValue = static_cast<std::int64_t>(argCount) * unitValue;
            if (unitValue > 0 && stackValue < argMinimumStackValue) {
                spdlog::debug("item_pickup_ignored reason=below_minimum_value base={:08X} value={} minimum={}", argItemId, stackValue, argMinimumStackValue);
                return;
            }
        }
        if (isRepeat(player, "pick_up_item:" + itemName, PICK_UP_REPEAT)) {
            return;
        }
        const auto description = argCount > 1 ? std::format("The player picks up {} x{}.", itemName, argCount) : std::format("The player picks up {}.", itemName);
        sendAction(player, "pick_up_item", description, {{"item_name", itemName}, {"item_rid", ReferenceResolver::toRid(argItemId)}, {"count", argCount}});
    }

    bool ActionEvents::claimPickup(RE::FormID argReceiver, RE::FormID argItemId, std::uint32_t argReference, std::uint64_t argOriginEpoch) {
        // Match before queuing game work so a delayed task cannot turn a handoff into a pickup. Never dereference
        // the consumed object. Different references of one base still count separately, even in the same frame.
        struct Move {
            RE::FormID receiver;
            RE::FormID item;
            std::uint32_t reference;
            std::uint64_t epoch;
            std::chrono::steady_clock::time_point at;
        };
        static std::mutex mutex;
        static std::array<Move, 64> recent{};
        static std::size_t next = 0;
        const std::lock_guard lock(mutex);
        const auto now = std::chrono::steady_clock::now();
        for (const auto& move : recent) {
            if (move.receiver == argReceiver && move.item == argItemId && move.reference == argReference &&
                move.epoch == argOriginEpoch && now - move.at < PICK_UP_REPEAT) {
                return false;
            }
        }
        recent[next] = {argReceiver, argItemId, argReference, argOriginEpoch, now};
        next = (next + 1) % recent.size();
        return true;
    }

    void ActionEvents::onWorldPickup(RE::FormID argReceiver, RE::FormID argItemId, std::int32_t argCount, std::uint64_t argOriginEpoch) {
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argReceiver);
        if (!actor || actor->IsDeleted() || actor->IsDead() || !PlayerFollowers::isFollower(*actor)) {
            return;
        }
        auto* item = RE::TESForm::LookupByID<RE::TESBoundObject>(argItemId);
        if (!item) {
            return;
        }
        // The move supplies the delta. Confirm the stack is held without initializing inventory or resolving a consumed reference.
        const auto counts = actor->GetInventoryCounts([item](RE::TESBoundObject& argBase) { return &argBase == item; }, true);
        const auto held = counts.find(item);
        if (held != counts.end() && held->second >= argCount) {
            recordFollowerPickup(actor, item, argCount, argOriginEpoch);
        }
    }

    void ActionEvents::recordFollowerPickup(RE::Actor* argActor, RE::TESBoundObject* argItem, std::int32_t argCount, std::uint64_t argOriginEpoch) {
        if (!PlayerFollowers::isFollower(*argActor) || !NpcRegistration::isAllowedKind(argActor)) {
            return;
        }
        const auto itemName = Text::from(argItem->GetName());
        const auto actorName = nameOf(argActor);
        if (itemName.empty() || actorName.empty()) {
            return;
        }
        NpcRegistration::registerActor(argActor);
        auto characters = nlohmann::json::array({{{"rid", ReferenceResolver::toRid(argActor->GetFormID())}, {"role", "actor"}}});
        const auto description = argCount > 1 ? std::format("{} picks up {} x{}.", actorName, itemName, argCount)
                                              : std::format("{} picks up {}.", actorName, itemName);
        // Neither the player's nearby NPCs nor the entire party necessarily witnessed this pickup.
        ContextEvents::sendCaptured("npc.action", std::move(characters), nlohmann::json::array(),
            {{"action", "pick_up_item"}, {"description", description}, {"item_name", itemName},
                {"item_rid", ReferenceResolver::toRid(argItem->GetFormID())}, {"count", argCount}},
            argOriginEpoch, ContextEvents::currentGametm());
    }

    void ActionEvents::onNpcConsumed(RE::Actor* argActor, RE::AlchemyItem* argItem) {
        // The base and its owning plugin are read together here, on the game thread; the server finds the item's
        // tags by them. An item without a name, base or plugin cannot be told apart, so it is not sent.
        if (!argActor || argActor->IsPlayerRef() || !argItem) {
            return;
        }
        const auto name = Text::from(argItem->GetName());
        const auto baseFormId = argItem->GetFormID();
        const auto plugin = ReferenceResolver::owningPlugin(baseFormId);
        if (name.empty() || plugin.empty() || ReferenceResolver::isRuntimeForm(baseFormId)) {
            spdlog::info("npc_consume_ignored reason=no_identity npc={:08X} base={:08X}", argActor->GetFormID(), baseFormId);
            return;
        }
        const bool drink = DrinkAnimation::isDrink(*argItem);
        const bool food = !drink && argItem->IsFood();
        const char* kind = drink ? "drink" : food ? "food" : "potion";
        sendAction(argActor, "consume_item", std::format("{} {} {}.", nameOf(argActor), food ? "consumes" : "drinks", name),
            {{"item_name", name}, {"base_rid", ReferenceResolver::toRid(baseFormId)}, {"base_plugin", plugin}, {"kind", kind}});
    }

    void ActionEvents::onLoadReady(const LoadSession& argSession) {
        // Every load starts without a minimum, so an old server (404) or a lost answer keeps the
        // historical behaviour of reporting every named pickup.
        pickupPolicySession = argSession;
        pickupMinimumValue = 0;
        // A Smart Wait scene armed in an earlier load is never told; it is dropped quietly so no later sleep or wait
        // reports it.
        SmartWait::cancel("load", false);
        DetailEvents::onLoadReady(argSession);
        // The answer comes on the API worker and is carried to the game thread, which owns the cache.
        // It is kept only while its session is still the one asked for and still being played.
        const auto origin = argSession;
        const bool queued = ApiClient::get().get(PICKUP_POLICY_PATH, [origin](const ApiResponse& argResponse) {
            if (argResponse.withdrawn) {
                return;
            }
            const auto minimum = parsePickupPolicy(argResponse.status, argResponse.body);
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                return;
            }
            GameTask::add(tasks, [origin, minimum, status = argResponse.status]() {
                if (origin != pickupPolicySession || !LoadEpoch::matches(origin)) {
                    return;
                }
                if (!minimum) {
                    spdlog::info("pickup_policy_default status={} minimum=0", status);
                    return;
                }
                pickupMinimumValue = *minimum;
                spdlog::info("pickup_policy minimum={}", pickupMinimumValue);
            });
        }, origin.localEpoch);
        if (!queued) {
            spdlog::warn("pickup_policy_not_queued minimum=0");
        }
    }

    std::int64_t ActionEvents::pickupMinimum() {
        // The cached value is checked against the session being played, so a value of an earlier load
        // is never used before this load's ready handler reset it.
        return LoadEpoch::matches(pickupPolicySession) ? pickupMinimumValue : 0;
    }

    std::optional<std::int64_t> ActionEvents::parsePickupPolicy(int argStatus, const nlohmann::json& argBody) {
        // Exact shape only: a missing, fractional, boolean or out-of-range minimum is refused, never
        // clamped, so the caller keeps zero.
        if (argStatus != 200 || !argBody.is_object()) {
            return std::nullopt;
        }
        const auto type = argBody.find("type");
        if (type == argBody.end() || !type->is_string() || type->get_ref<const std::string&>() != "context.pickup_policy") {
            return std::nullopt;
        }
        const auto value = argBody.find("minimum_stack_value");
        if (value == argBody.end() || !value->is_number_integer()) {
            return std::nullopt;
        }
        // An unsigned JSON number is compared as unsigned, so one above the int64 range cannot wrap.
        if (value->is_number_unsigned()) {
            const auto number = value->get<std::uint64_t>();
            return number <= static_cast<std::uint64_t>(MAX_PICKUP_MINIMUM) ? std::optional<std::int64_t>(static_cast<std::int64_t>(number)) : std::nullopt;
        }
        const auto number = value->get<std::int64_t>();
        return number >= 0 && number <= MAX_PICKUP_MINIMUM ? std::optional<std::int64_t>(number) : std::nullopt;
    }

    bool ActionEvents::isTracked(RE::Actor* argActor) {
        // The player always; NPCs when the plugin manages their kind and they are near the player.
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!argActor || !player) {
            return false;
        }
        if (argActor->IsPlayerRef()) {
            return true;
        }
        // A plugin's listen_distance override replaces [Context] ListenDistance around that NPC.
        const auto reach = NpcOverrides::get().listenDistance(argActor->GetFormID(), Config::get().listenDistance);
        return NpcRegistration::isAllowedKind(argActor) && player->GetPosition().GetDistance(argActor->GetPosition()) <= reach;
    }

    bool ActionEvents::isRepeat(RE::Actor* argActor, const std::string& argAction, std::chrono::seconds argWindow) {
        // Keyed by actor rid and action; old entries are pruned so the map stays small.
        const auto now = std::chrono::steady_clock::now();
        if (lastSent.size() > MAX_REMEMBERED_ACTIONS) {
            std::erase_if(lastSent, [now](const auto& argEntry) { return now - argEntry.second > LONGEST_REPEAT_WINDOW; });
        }
        const auto key = ReferenceResolver::toRid(argActor->GetFormID()) + "|" + argAction;
        const auto found = lastSent.find(key);
        if (found != lastSent.end() && now - found->second < argWindow) {
            return true;
        }
        lastSent[key] = now;
        return false;
    }

    std::string ActionEvents::nameOf(RE::TESObjectREFR* argReference) {
        // The player is named by role, so NPCs read "The player" rather than a character name.
        if (!argReference) {
            return {};
        }
        if (argReference->IsPlayerRef()) {
            return "The player";
        }
        return Text::from(argReference->GetDisplayFullName());
    }

    void ActionEvents::sendAction(RE::Actor* argActor, const std::string& argAction, const std::string& argDescription, nlohmann::json argDetails,
        RE::Actor* argTarget) {
        // Managed NPCs are registered first (idempotent), so npc.add reaches the server before the event.
        if (!argActor) {
            return;
        }
        for (auto* actor : {argActor, argTarget}) {
            if (actor && !actor->IsPlayerRef()) {
                NpcRegistration::registerActor(actor);
            }
        }
        argDetails["action"] = argAction;
        argDetails["description"] = argDescription;
        const auto eventType = argActor->IsPlayerRef() ? "player.action" : "npc.action";
        // The actor and the target, then every managed NPC that hears the actor as a witness (role
        // present), so the NPCs that noticed the action have it in their context, not only the party.
        auto                     characters = nlohmann::json::array();
        std::vector<std::string> listed;
        const std::pair<RE::Actor*, const char*> roles[] = {{argActor, "actor"}, {argTarget, "target"}};
        for (const auto& [actor, role] : roles) {
            if (actor) {
                listed.push_back(ReferenceResolver::toRid(actor->GetFormID()));
                characters.push_back({{"rid", listed.back()}, {"role", role}});
            }
        }
        for (const auto& rid : ContextEvents::witnesses(argActor)) {
            if (std::ranges::find(listed, rid) == listed.end()) {
                characters.push_back({{"rid", rid}, {"role", "present"}});
            }
        }
        ContextEvents::sendCaptured(eventType, std::move(characters), ContextEvents::party(), std::move(argDetails), LoadEpoch::ready(),
            ContextEvents::currentGametm());
    }
}
