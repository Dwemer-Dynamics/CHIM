// NPC plan steps on the game side. See NpcPlanRpc.h. The walk uses the shared approach offset and the
// CHIM_Helpers.PlanApproach script (PlanWalkTo for an object, a plan-owned walk order to a point beside it for a follower); the note uses BglLetterNotes' stored text and
// CHIM_Helpers.PlanNoteGive; a sit uses CompanionOrders' Sit order.

#include "features/schedule/NpcPlanRpc.h"

#include "core/Text.h"
#include "features/bgl/BglLetterNotes.h"
#include "features/orders/CompanionOrders.h"
#include "features/orders/FollowActor.h"
#include "features/plugins/PluginRpc.h"
#include "features/rpc/ScheduleClockRpc.h"
#include "features/script/ScriptRpc.h"
#include "skyrim/ActorApproach.h"
#include "skyrim/Papyrus.h"
#include "skyrim/PlayerFollowers.h"
#include "skyrim/SeatFinder.h"

#include <spdlog/spdlog.h>

#include <cmath>
#include <optional>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        constexpr auto TOKEN_FIELD = "operation_token";
        constexpr std::size_t TOKEN_MAX = 128;
        constexpr std::size_t NAME_MAX = 320;
        constexpr std::size_t NOTE_TITLE_MAX = 480;
        constexpr std::size_t NOTE_BODY_MAX = 8000;
        constexpr std::int32_t COUNT_MAX = 100;

        // The operation token of a call: 1 to TOKEN_MAX letters, digits, '.', '_', ':' or '-', as the schedule slot takes.
        std::optional<std::string> tokenOf(const nlohmann::json& argParams) {
            const auto value = argParams.find(TOKEN_FIELD);
            if (value == argParams.end() || !value->is_string()) {
                return std::nullopt;
            }
            const auto& token = value->get_ref<const std::string&>();
            if (token.empty() || token.size() > TOKEN_MAX) {
                return std::nullopt;
            }
            for (const auto character : token) {
                const bool allowed = (character >= 'a' && character <= 'z') || (character >= 'A' && character <= 'Z') ||
                                     (character >= '0' && character <= '9') || character == '.' || character == '_' || character == ':' ||
                                     character == '-';
                if (!allowed) {
                    return std::nullopt;
                }
            }
            return token;
        }

        // A non-empty string field of at most argMax bytes, or an empty string.
        std::string textOf(const nlohmann::json& argObject, const char* argField, std::size_t argMax) {
            const auto value = argObject.is_object() ? argObject.value(argField, nlohmann::json()) : nlohmann::json();
            if (!value.is_string() || value.get_ref<const std::string&>().size() > argMax) {
                return {};
            }
            return value.get<std::string>();
        }

        // The live actor a step's handle still names, or nullptr.
        RE::Actor* resolve(const RE::ObjectRefHandle& argHandle, RE::FormID argFormId) {
            const auto reference = argHandle.get();
            auto* actor = reference ? reference->As<RE::Actor>() : nullptr;
            return actor && actor->GetFormID() == argFormId ? actor : nullptr;
        }

        // The enabled reference a step's handle still names, or nullptr.
        RE::TESObjectREFR* resolveObject(const RE::ObjectRefHandle& argHandle, RE::FormID argFormId) {
            const auto reference = argHandle.get();
            return reference && reference->GetFormID() == argFormId && !reference->IsDisabled() && !reference->IsDeleted() ? reference.get() : nullptr;
        }

        // The player for "player", else the nearest living loaded actor near argActor whose name is argName.
        RE::Actor* findTarget(RE::Actor& argActor, const std::string& argName) {
            const auto wanted = Text::folded(argName);
            if (wanted == "player") {
                return RE::PlayerCharacter::GetSingleton();
            }
            auto* processLists = RE::ProcessLists::GetSingleton();
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (!processLists || wanted.empty()) {
                return nullptr;
            }
            if (player && Text::folded(Text::from(player->GetDisplayFullName())) == wanted) {
                return player;
            }
            const auto origin = argActor.GetPosition();
            RE::Actor* best = nullptr;
            float bestDistance = NpcPlanRpc::TARGET_RANGE;
            for (auto& handle : processLists->highActorHandles) {
                auto actor = handle.get();
                if (!actor || actor.get() == &argActor || actor->IsDeleted() || actor->IsDisabled() || actor->IsDead() || !actor->Is3DLoaded() ||
                    Text::folded(Text::from(actor->GetDisplayFullName())) != wanted) {
                    continue;
                }
                const auto distance = origin.GetDistance(actor->GetPosition());
                if (std::isfinite(distance) && distance <= bestDistance) {
                    best = actor.get();
                    bestDistance = distance;
                }
            }
            return best;
        }

        // How many of argObject argReference holds.
        std::int32_t countOf(RE::TESObjectREFR& argReference, RE::TESBoundObject* argObject) {
            auto inventory = argReference.GetInventory([argObject](RE::TESBoundObject& argItem) { return &argItem == argObject; });
            const auto found = inventory.find(argObject);
            return found == inventory.end() ? 0 : found->second.first;
        }

        // The stack argActor carries whose name is argName, with at least argCount of it, or nullptr.
        RE::TESBoundObject* carriedItem(RE::Actor& argActor, const std::string& argName, std::int32_t argCount) {
            const auto wanted = Text::folded(argName);
            for (auto& [object, entry] : argActor.GetInventory()) {
                if (object && entry.first >= argCount && Text::folded(Text::from(object->GetName())) == wanted) {
                    return object;
                }
            }
            return nullptr;
        }

        // Sitting, about to sit, or getting up, as ComeCloser reads it.
        bool seated(RE::Actor& argActor) {
            switch (argActor.AsActorState()->GetSitSleepState()) {
                case RE::SIT_SLEEP_STATE::kWantToSit:
                case RE::SIT_SLEEP_STATE::kWaitingForSitAnim:
                case RE::SIT_SLEEP_STATE::kIsSitting:
                case RE::SIT_SLEEP_STATE::kWantToStand:
                    return true;
                default:
                    return false;
            }
        }

        // True when argActor and argTarget stand in different cells and one of them is indoors or in another
        // worldspace, so a walk would have to cross a load door. One with no cell (not loaded, seen on the rig: an NPC
        // at home while the player was in the inn) is on the other side when the other one is indoors; outdoors it may
        // still load nearby, so it waits.
        bool otherCell(RE::Actor& argActor, RE::TESObjectREFR& argTarget) {
            const auto* cell = argActor.GetParentCell();
            const auto* targetCell = argTarget.GetParentCell();
            if (cell == targetCell) {
                return false;
            }
            if (!cell || !targetCell) {
                return (cell ? cell : targetCell)->IsInteriorCell();
            }
            return cell->IsInteriorCell() || targetCell->IsInteriorCell() || argActor.GetWorldspace() != argTarget.GetWorldspace();
        }

        // The wire name of a step's state.
        const char* nameOf(int argState) {
            static constexpr const char* NAMES[] = {"walking", "handing_over", "queued", "done", "failed", "following"};
            return NAMES[argState];
        }
    }

    NpcPlanRpc& NpcPlanRpc::get() {
        // One table of steps for the process; game thread only.
        static NpcPlanRpc instance;
        return instance;
    }

    void NpcPlanRpc::installRpc() {
        // Each call reads or changes actors, so all three run on the game thread as bound tasks.
        auto& dispatcher = RpcDispatcher::get();
        dispatcher.add(APPLY_METHOD, RpcDispatcher::Thread::BoundTask, apply);
        dispatcher.add(STATUS_METHOD, RpcDispatcher::Thread::BoundTask, status);
        dispatcher.add(RELEASE_METHOD, RpcDispatcher::Thread::BoundTask, release);
    }

    void NpcPlanRpc::onGameStarted() {
        // The new world has none of these walks; ActorApproach forgets its slots on load too.
        if (!steps.empty()) {
            spdlog::info("npc_plan_steps_dropped count={} reason=load", steps.size());
        }
        steps.clear();
    }

    RpcOutcome NpcPlanRpc::apply(const nlohmann::json& argParams) {
        // The load, token and kind are checked first; then the NPC, the target and what it hands over. The same
        // token in the same load answers its step as it stands.
        const auto kindText = argParams.value("kind", nlohmann::json());
        const auto kindName = kindText.is_string() ? kindText.get<std::string>() : std::string();
        const bool isNote = argParams.contains("note");
        RpcOutcome refusal;
        std::optional<LoadSession> session;
        Step step;
        if (kindName == "follow_player") {
            step.kind = Kind::FOLLOW_PLAYER;
            session = ScheduleClockRpc::bindSession(argParams, {TOKEN_FIELD, "actor", "kind"}, refusal);
        } else if (kindName == "approach") {
            step.kind = Kind::APPROACH;
            session = argParams.contains("target_ref") ? ScheduleClockRpc::bindSession(argParams, {TOKEN_FIELD, "actor", "kind", "target_ref"}, refusal) :
                                                         ScheduleClockRpc::bindSession(argParams, {TOKEN_FIELD, "actor", "kind", "target_name"}, refusal);
        } else if (kindName == "sit") {
            step.kind = Kind::SIT;
            session = ScheduleClockRpc::bindSession(argParams, {TOKEN_FIELD, "actor", "kind", "target_ref"}, refusal);
        } else if (kindName == "give") {
            step.kind = Kind::GIVE;
            session = isNote ? ScheduleClockRpc::bindSession(argParams, {TOKEN_FIELD, "actor", "kind", "target_name", "note"}, refusal) :
                               ScheduleClockRpc::bindSession(argParams, {TOKEN_FIELD, "actor", "kind", "target_name", "item"}, refusal);
        } else {
            return RpcOutcome::failure("bad_params", "kind must be follow_player, approach, give or sit.");
        }
        if (!session) {
            return refusal;
        }
        const auto token = tokenOf(argParams);
        if (!token) {
            return RpcOutcome::failure("bad_params", "operation_token must be 1 to 128 letters, digits, '.', '_', ':' or '-'.");
        }
        auto& self = get();
        if (const auto found = self.steps.find(*token); found != self.steps.end()) {
            if (found->second.session == *session) {
                return RpcOutcome::success(answer(argParams, found->second));
            }
            self.steps.erase(found);
        }
        if (self.steps.size() >= MAX_STEPS) {
            return RpcOutcome::failure("busy", "Too many NPC plan steps are running.");
        }
        auto* actor = PluginRpc::actorOf(argParams.at("actor"));
        if (!actor || actor->IsPlayerRef()) {
            return RpcOutcome::failure("actor_not_found", "actor must name a loaded NPC.");
        }
        if (actor->IsDead() || actor->IsDisabled()) {
            return RpcOutcome::failure("actor_unavailable", "The NPC is dead or disabled.");
        }
        if (actor->IsInCombat()) {
            return RpcOutcome::failure("actor_busy", "The NPC is in combat.");
        }
        step.token = *token;
        step.session = *session;
        step.actor = actor->GetHandle();
        step.actorId = actor->GetFormID();
        // target_ref names any placed reference by form: an actor is walked to as by name, anything else is an object.
        RE::TESObjectREFR* reference = nullptr;
        if (argParams.contains("target_ref")) {
            auto* form = ScriptRpc::formOf(argParams.at("target_ref"));
            reference = form ? form->AsReference() : nullptr;
            if (!reference || reference == actor || reference->IsDisabled() || reference->IsDeleted()) {
                return RpcOutcome::failure("target_not_found", "target_ref names no placed reference loaded in this game.");
            }
            step.object = step.kind == Kind::SIT || !reference->As<RE::Actor>();
        }
        const bool follower = PlayerFollowers::standingOf(*actor) == PlayerFollowers::Standing::ACTIVE;
        if (step.object) {
            const auto* base = reference->GetBaseObject();
            if (step.kind == Kind::SIT && (!base || !base->Is(RE::FormType::Furniture))) {
                return RpcOutcome::failure("not_a_seat", "target_ref is not furniture.");
            }
            if (!actor->Is3DLoaded() || !reference->Is3DLoaded() || actor->GetPosition().GetDistance(reference->GetPosition()) > TARGET_RANGE) {
                return RpcOutcome::failure("target_too_far", "The object is not loaded near the NPC; add a travel step to its place first.");
            }
            // The markers are read from the loaded model, so these come after the load check.
            if (step.kind == Kind::SIT && SeatFinder::sitMarkerCount(*reference) == 0) {
                return RpcOutcome::failure("not_a_seat", "target_ref is furniture without a sitting marker.");
            }
            if (step.kind == Kind::SIT && SeatFinder::freeMarkers(*reference, *actor) == 0) {
                SeatFinder::logUse(*reference, *actor);
                return RpcOutcome::failure("seat_taken", "Someone else sits on or has reserved every sitting marker of that seat.");
            }
            if (otherCell(*actor, *reference)) {
                return RpcOutcome::failure("target_other_cell", "The object is on the other side of a load door; add a travel step to its place first.");
            }
            if (CompanionOrders::get().holdsOtherOrder(*actor, false)) {
                return RpcOutcome::failure("player_order_held", "The NPC holds an order the player gave; end that order first.");
            }
            step.target = reference->GetHandle();
            step.targetId = reference->GetFormID();
        } else if (step.kind != Kind::FOLLOW_PLAYER) {
            const auto name = textOf(argParams, "target_name", NAME_MAX);
            auto* target = reference ? reference->As<RE::Actor>() : (name.empty() ? nullptr : findTarget(*actor, name));
            if (!target || target == actor || target->IsDead()) {
                return RpcOutcome::failure("target_not_found", "No living actor of that name is near the NPC.");
            }
            // Only the Follow Actor order reliably walks an NPC to another actor, and it reaches FollowActor::RANGE;
            // a farther walk never arrived in game, so the plan travels to the recipient's place first.
            if (!target->IsPlayerRef() && ActorApproach::distance(actor, target) > FollowActor::RANGE) {
                return RpcOutcome::failure("target_too_far", "The actor is too far from the NPC; add a travel step to their place first.");
            }
            // A plan walk would replace an order the player gave, so the step is refused while one holds; the
            // player's Follow is used as it is for a walk to the player.
            if (CompanionOrders::get().holdsOtherOrder(*actor, target->IsPlayerRef())) {
                return RpcOutcome::failure("player_order_held", "The NPC holds an order the player gave; end that order first.");
            }
            step.target = target->GetHandle();
            step.targetId = target->GetFormID();
        }
        // A follower walks by its own package, which a plan walk order cannot hold. A Sit order and a path to an object
        // can move it, and its package already brings it to the player.
        if (follower && !step.object) {
            auto* target = resolve(step.target, step.targetId);
            if (step.kind != Kind::APPROACH || !target || !target->IsPlayerRef()) {
                return RpcOutcome::failure("player_teammate", "The NPC is following the player.");
            }
            step.ownFollow = true;
        }
        if (step.kind == Kind::GIVE && isNote) {
            const auto& note = argParams.at("note");
            step.noteTitle = textOf(note, "title", NOTE_TITLE_MAX);
            step.noteBody = textOf(note, "body", NOTE_BODY_MAX);
            if (Text::folded(step.noteTitle).empty() || step.noteBody.empty() || step.noteTitle.find_first_of("\r\n") != std::string::npos) {
                return RpcOutcome::failure("bad_params", "note needs a one-line title and a body.");
            }
            // A recipient already holding a note of this title would count as handed over at once.
            if (BglLetterNotes::holds(resolve(step.target, step.targetId), step.noteTitle)) {
                return RpcOutcome::failure("note_title_taken", "The recipient already holds a note with that title; pick another title.");
            }
            // The note shows the text stored under its title, so the text is stored before the note exists.
            if (!BglLetterNotes::storeText(step.noteTitle, step.noteBody)) {
                return RpcOutcome::failure("storage_failed", "The note text could not be stored.");
            }
        } else if (step.kind == Kind::GIVE) {
            const auto& item = argParams.at("item");
            step.itemName = textOf(item, "name", NAME_MAX);
            const auto count = item.is_object() ? item.value("count", nlohmann::json()) : nlohmann::json();
            if (step.itemName.empty() || !count.is_number_integer() || count.get<std::int64_t>() < 1 || count.get<std::int64_t>() > COUNT_MAX) {
                return RpcOutcome::failure("bad_params", "item needs a name and a count from 1 to 100.");
            }
            step.count = static_cast<std::int32_t>(count.get<std::int64_t>());
            auto* object = carriedItem(*actor, step.itemName, step.count);
            if (!object) {
                return RpcOutcome::failure("item_not_found", "The NPC does not carry that many of that item.");
            }
            step.itemId = object->GetFormID();
        }
        if (step.kind == Kind::FOLLOW_PLAYER) {
            if (!CompanionOrders::get().queuePlanFollow(*actor, *session, false)) {
                return RpcOutcome::failure("not_eligible", "The NPC cannot take a Follow order now (too far, busy or not managed).");
            }
            step.state = State::QUEUED;
        }
        if (step.kind == Kind::SIT) {
            if (!CompanionOrders::get().queuePlanSit(*actor, *reference, *session)) {
                return RpcOutcome::failure("not_eligible", "The NPC cannot take a Sit order now (too far, busy or not managed).");
            }
            // An older step of this NPC no longer owns its order: releasing it must not stand the NPC up from this one.
            self.ownOrder(step);
            step.state = State::QUEUED;
        }
        spdlog::info("npc_plan_step_applied token={} kind={} actor={:08X} target={:08X}", step.token, kindName, step.actorId, step.targetId);
        auto& stored = self.steps.emplace(step.token, std::move(step)).first->second;
        self.advance(stored);
        return RpcOutcome::success(answer(argParams, stored));
    }

    RpcOutcome NpcPlanRpc::status(const nlohmann::json& argParams) {
        // A step of another load, or one released, is not held.
        RpcOutcome refusal;
        const auto session = ScheduleClockRpc::bindSession(argParams, {TOKEN_FIELD}, refusal);
        if (!session) {
            return refusal;
        }
        const auto token = tokenOf(argParams);
        if (!token) {
            return RpcOutcome::failure("bad_params", "operation_token must be 1 to 128 letters, digits, '.', '_', ':' or '-'.");
        }
        auto& self = get();
        const auto found = self.steps.find(*token);
        if (found == self.steps.end() || !(found->second.session == *session)) {
            return RpcOutcome::failure("not_held", "This operation token holds no NPC plan step.");
        }
        if (found->second.state != State::DONE && found->second.state != State::FAILED) {
            self.advance(found->second);
        }
        return RpcOutcome::success(answer(argParams, found->second));
    }

    RpcOutcome NpcPlanRpc::release(const nlohmann::json& argParams) {
        // A token that holds nothing is not an error.
        RpcOutcome refusal;
        if (!ScheduleClockRpc::bindSession(argParams, {TOKEN_FIELD}, refusal)) {
            return refusal;
        }
        const auto token = tokenOf(argParams);
        if (!token) {
            return RpcOutcome::failure("bad_params", "operation_token must be 1 to 128 letters, digits, '.', '_', ':' or '-'.");
        }
        auto& self = get();
        nlohmann::json result = {{"playthrough_id", argParams.at("playthrough_id")}, {"session_id", argParams.at("session_id")},
            {TOKEN_FIELD, *token}, {"released", false}};
        if (const auto found = self.steps.find(*token); found != self.steps.end()) {
            releaseWalk(found->second);
            self.steps.erase(found);
            result["released"] = true;
            spdlog::info("npc_plan_step_released token={}", *token);
        }
        return RpcOutcome::success(std::move(result));
    }

    void NpcPlanRpc::advance(Step& argStep) {
        // A dead or fighting NPC ends the step; the server's on_fail decides what follows.
        const auto fail = [&argStep](const char* argReason) {
            releaseWalk(argStep);
            argStep.state = State::FAILED;
            argStep.reason = argReason;
            spdlog::info("npc_plan_step_failed token={} reason={}", argStep.token, argReason);
        };
        auto* actor = resolve(argStep.actor, argStep.actorId);
        if (!actor || actor->IsDead() || actor->IsDisabled()) {
            fail("actor_unavailable");
            return;
        }
        if (actor->IsInCombat()) {
            fail("actor_busy");
            return;
        }
        if (argStep.kind == Kind::FOLLOW_PLAYER) {
            // Done once the Follow order has held for FOLLOW_SETTLE; one ended before that fails the step. An order
            // dropped before it applied runs into the server's timeout.
            const bool held = CompanionOrders::get().followPace(*actor).has_value();
            const auto now = std::chrono::steady_clock::now();
            if (argStep.state == State::QUEUED && held) {
                argStep.state = State::FOLLOWING;
                argStep.followSince = now;
                spdlog::info("npc_plan_follow_held token={} actor={:08X}", argStep.token, argStep.actorId);
            } else if (argStep.state == State::FOLLOWING && !held) {
                fail("follow_not_held");
            } else if (argStep.state == State::FOLLOWING && now - argStep.followSince >= FOLLOW_SETTLE) {
                argStep.state = State::DONE;
                spdlog::info("npc_plan_step_done token={} kind=follow_player actor={:08X}", argStep.token, argStep.actorId);
            }
            return;
        }
        if (argStep.kind == Kind::SIT) {
            advanceSit(argStep, *actor);
            return;
        }
        if (argStep.object) {
            if (const auto* reason = advanceToObject(argStep, *actor)) {
                fail(reason);
            }
            return;
        }
        auto* target = resolve(argStep.target, argStep.targetId);
        if (!target || target->IsDead() || target->IsDisabled()) {
            fail("target_unavailable");
            return;
        }
        if (argStep.state == State::HANDING_OVER) {
            auto* item = argStep.itemId ? RE::TESForm::LookupByID<RE::TESBoundObject>(argStep.itemId) : nullptr;
            const bool held = argStep.noteTitle.empty() ? (item && countOf(*target, item) >= argStep.recipientBefore + argStep.count) :
                                                          BglLetterNotes::holds(target, argStep.noteTitle);
            if (held) {
                argStep.state = State::DONE;
                spdlog::info("npc_plan_step_done token={} kind=give recipient={:08X}", argStep.token, argStep.targetId);
            } else if (std::chrono::steady_clock::now() - argStep.handedAt > HANDOVER_LIMIT) {
                fail("handover_failed");
            }
            return;
        }
        const float distance = ActorApproach::distance(actor, target);
        const float reach = argStep.kind == Kind::APPROACH ? APPROACH_DISTANCE : GIVE_DISTANCE;
        if (actor->Is3DLoaded() && target->Is3DLoaded() && distance >= 0.0f && distance <= reach) {
            releaseWalk(argStep);
            if (argStep.kind == Kind::APPROACH) {
                argStep.state = State::DONE;
                spdlog::info("npc_plan_step_done token={} kind=approach distance={:.0f}", argStep.token, distance);
                return;
            }
            handOver(argStep, *actor, *target);
            return;
        }
        // A follower comes to the player by its own package; one told to wait runs into the server's timeout. One a
        // script seated is let off its seat first, or the Sit order keeps it there.
        if (argStep.ownFollow) {
            endSitOrder(argStep);
            return;
        }
        // An order the player gave since the step began is not replaced; the server's on_fail decides what follows.
        if (CompanionOrders::get().holdsOtherOrder(*actor, target->IsPlayerRef())) {
            fail("player_order_held");
            return;
        }
        // No plan walk crosses a load door (seen on the rig: an NPC at home never got a walk to the player in the
        // inn), so the step fails at once and the server's on_fail decides; the assistant adds a travel step first.
        if (otherCell(*actor, *target)) {
            fail("target_other_cell");
            return;
        }
        // An NPC that is not loaded cannot walk here; the server's timeout covers it.
        if (!actor->Is3DLoaded() || !target->Is3DLoaded()) {
            return;
        }
        getUp(argStep, *actor);
        // A walk whose order could not be queued or did not take effect goes on by the stand-up and PlanApproach route.
        const bool nearTarget = target->IsPlayerRef() || (distance >= 0.0f && distance <= FollowActor::RANGE);
        if (nearTarget && !argStep.orderFailed && walkByOrder(argStep, *actor, *target)) {
            return;
        }
        if (standUp(argStep, *actor)) {
            issueWalk(argStep, *actor, *target);
        }
    }

    const char* NpcPlanRpc::advanceToObject(Step& argStep, RE::Actor& argActor) {
        // As the walk to an actor: a load door fails at once, an unloaded NPC or object waits for the server's timeout.
        auto* target = resolveObject(argStep.target, argStep.targetId);
        if (!target) {
            return "target_unavailable";
        }
        const float distance = argActor.GetPosition().GetDistance(target->GetPosition());
        if (argActor.Is3DLoaded() && target->Is3DLoaded() && std::isfinite(distance) && distance <= APPROACH_DISTANCE) {
            releaseWalk(argStep);
            argStep.state = State::DONE;
            spdlog::info("npc_plan_step_done token={} kind=approach object={:08X} distance={:.0f}", argStep.token, argStep.targetId, distance);
            return nullptr;
        }
        if (CompanionOrders::get().holdsOtherOrder(argActor, false)) {
            return "player_order_held";
        }
        if (otherCell(argActor, *target)) {
            return "target_other_cell";
        }
        if (!argActor.Is3DLoaded() || !target->Is3DLoaded()) {
            return nullptr;
        }
        // A follower's own follow package outranks PathToReference (on the rig it kept the same distance for 60 minutes),
        // so it walks by a plan-owned order whose package travels to a point beside the object (the rig showed the earlier
        // Wait package's HoldPosition never moved it). That package outranks the follow package, takes the order over from
        // a script's sit, stands a seated follower up as the Sit package does, and leaves a wait the player gave alone;
        // ending it on arrival or release gives the follower back to its follow package. One that does not bring the
        // follower nearer within PROGRESS_LIMIT gives way to PlanWalkTo, so the step does not just run into the timeout.
        auto& orders = CompanionOrders::get();
        const bool follower = PlayerFollowers::standingOf(argActor) == PlayerFollowers::Standing::ACTIVE;
        if (follower && !argStep.orderFailed && walkByOrder(argStep, argActor, *target)) {
            getUp(argStep, argActor);
            if (!orders.holdsPlanWalk(argActor, argStep.targetId)) {
                return nullptr;
            }
            if (!argStep.progressSince) {
                spdlog::info("npc_plan_walk_order_held token={} actor={:08X} object={:08X} distance={:.0f}", argStep.token, argStep.actorId,
                    argStep.targetId, distance);
            }
            if (!stalled(argStep, distance)) {
                return nullptr;
            }
            spdlog::info("npc_plan_walk_no_progress token={} actor={:08X} object={:08X} route=order distance={:.0f} best={:.0f} next=path",
                argStep.token, argStep.actorId, argStep.targetId, distance, argStep.progressBest);
            orders.endPlanOrder(argStep.actor, argStep.actorId);
            argStep.walkOrder = false;
            argStep.orderFailed = true;
            argStep.progressSince.reset();
        }
        // A follower whose order failed only gets up: the plan's Follow order would resume its following and undo a wait
        // the player gave. One a script seated is let off its seat first, or the Sit order seats it again.
        if (follower) {
            endSitOrder(argStep);
        }
        getUp(argStep, argActor);
        // PlanWalkTo is a follower's last route: once issued, a follower that still does not come nearer fails the step, so
        // the server's on_fail decides at once instead of after its timeout.
        if (follower && argStep.helperIssue != 0 && stalled(argStep, distance)) {
            spdlog::info("npc_plan_walk_no_progress token={} actor={:08X} object={:08X} route=path distance={:.0f} best={:.0f} next=none",
                argStep.token, argStep.actorId, argStep.targetId, distance, argStep.progressBest);
            return "no_progress";
        }
        const bool standing = follower ? !seated(argActor) : standUp(argStep, argActor);
        const auto now = std::chrono::steady_clock::now();
        if (!standing || argStep.helperRunning || now - argStep.lastIssue < REISSUE_INTERVAL) {
            return nullptr;
        }
        argStep.lastIssue = now;
        const auto issue = ++helperIssues;
        const auto returned = [token = argStep.token, issue] {
            auto& self = get();
            if (const auto found = self.steps.find(token); found != self.steps.end() && found->second.helperIssue == issue) {
                found->second.helperRunning = false;
                spdlog::info("npc_plan_walk_helper_returned token={}", token);
            }
        };
        if (Papyrus::planWalkTo(&argActor, target, argStep.token, returned)) {
            argStep.helperRunning = true;
            argStep.helperIssue = issue;
            spdlog::info("npc_plan_walk_issued token={} actor={:08X} object={:08X} distance={:.0f}", argStep.token, argStep.actorId, argStep.targetId, distance);
        }
        return nullptr;
    }

    void NpcPlanRpc::advanceSit(Step& argStep, RE::Actor& argActor) {
        // The Sit order walks the NPC over and seats it; its supervision ends it when the seat fails or is taken.
        const auto seatState = CompanionOrders::get().planSeat(argActor, argStep.targetId);
        if (seatState == CompanionOrders::PlanSeat::SEATED) {
            argStep.state = State::DONE;
            spdlog::info("npc_plan_step_done token={} kind=sit actor={:08X} seat={:08X}", argStep.token, argStep.actorId, argStep.targetId);
            return;
        }
        if (seatState == CompanionOrders::PlanSeat::PENDING) {
            argStep.state = State::WALKING;
            return;
        }
        // Refused before it applied, or ended before the NPC sat (seat gone or taken, walk failed, player left).
        argStep.walkOrder = false;
        argStep.state = State::FAILED;
        argStep.reason = "not_seated";
        spdlog::info("npc_plan_step_failed token={} reason=not_seated", argStep.token);
    }

    void NpcPlanRpc::getUp(Step& argStep, RE::Actor& argActor) {
        // The order package is the first try because it plays the stand-up; this is the fallback when the NPC is still
        // seated GET_UP_AFTER later, asked for again every REISSUE_INTERVAL. It runs the same for both walk routes.
        const auto now = std::chrono::steady_clock::now();
        if (!seated(argActor)) {
            argStep.seatedSince.reset();
            return;
        }
        if (!argStep.seatedSince) {
            argStep.seatedSince = now;
            return;
        }
        if (now - *argStep.seatedSince < GET_UP_AFTER || now - argStep.lastGetUp < REISSUE_INTERVAL) {
            return;
        }
        argStep.lastGetUp = now;
        argActor.InitiateGetUpPackage();
        spdlog::info("npc_plan_get_up token={} actor={:08X} sit_state={}", argStep.token, argStep.actorId,
            static_cast<int>(argActor.AsActorState()->GetSitSleepState()));
    }

    bool NpcPlanRpc::stalled(Step& argStep, float argDistance) {
        // The first look only starts the time.
        const auto now = std::chrono::steady_clock::now();
        if (!argStep.progressSince || argDistance < argStep.progressBest - PROGRESS_DISTANCE) {
            argStep.progressSince = now;
            argStep.progressBest = argDistance;
            return false;
        }
        return now - *argStep.progressSince >= PROGRESS_LIMIT;
    }

    bool NpcPlanRpc::walkByOrder(Step& argStep, RE::Actor& argActor, RE::TESObjectREFR& argTarget) {
        // PathToReference and KeepOffsetFromActor did not move NPCs held by their own packages in game; an order package
        // does. An object is walked to by the plan walk order to a point beside it, an actor by Follow or Follow Actor.
        auto& orders = CompanionOrders::get();
        const auto now = std::chrono::steady_clock::now();
        auto* targetActor = argStep.object ? nullptr : argTarget.As<RE::Actor>();
        if (argStep.object ? orders.holdsPlanWalk(argActor, argStep.targetId) : orders.followPace(argActor).has_value()) {
            return true;
        }
        const auto giveUp = [&](const char* argReason) {
            argStep.orderFailed = true;
            if (argStep.walkOrder) {
                orders.endPlanOrder(argStep.actor, argStep.actorId);
                argStep.walkOrder = false;
            }
            spdlog::info("npc_plan_walk_order_failed token={} actor={:08X} reason={}", argStep.token, argStep.actorId, argReason);
            return false;
        };
        if (argStep.walkOrder && now - argStep.orderSince >= ORDER_LIMIT) {
            return giveUp("not_applied");
        }
        if (now - argStep.lastOrder < REISSUE_INTERVAL) {
            return true;
        }
        argStep.lastOrder = now;
        bool queued = false;
        if (argStep.object) {
            queued = orders.queuePlanWalkTo(argActor, argTarget, argStep.session);
        } else if (targetActor) {
            queued = targetActor->IsPlayerRef() ? orders.queuePlanFollow(argActor, argStep.session, true)
                                                : orders.queuePlanFollowActor(argActor, *targetActor, argStep.session);
        }
        const float distance = targetActor ? ActorApproach::distance(&argActor, targetActor) : argActor.GetPosition().GetDistance(argTarget.GetPosition());
        spdlog::info("npc_plan_walk_ordered token={} actor={:08X} target={:08X} distance={:.0f} queued={}", argStep.token, argStep.actorId,
            argStep.targetId, distance, queued);
        if (!queued) {
            return giveUp("not_queued");
        }
        if (!argStep.walkOrder) {
            argStep.orderSince = now;
        }
        ownOrder(argStep);
        return true;
    }

    bool NpcPlanRpc::standUp(Step& argStep, RE::Actor& argActor) {
        // The plan-owned Follow applies on the next player update and is asked for again every REISSUE_INTERVAL while
        // it has not taken effect; it ends here once the NPC stands. An NPC holding an order the player gave never gets here.
        auto& orders = CompanionOrders::get();
        const auto now = std::chrono::steady_clock::now();
        const bool ordered = orders.followPace(argActor).has_value();
        const bool due = now - argStep.lastOrder >= REISSUE_INTERVAL;
        if (seated(argActor)) {
            if (!ordered && due) {
                argStep.lastOrder = now;
                const bool queued = orders.queuePlanFollow(argActor, argStep.session, true);
                if (queued) {
                    ownOrder(argStep);
                }
                spdlog::info("npc_plan_stand_up token={} actor={:08X} queued={}", argStep.token, argStep.actorId, queued);
            }
            return false;
        }
        if (!argStep.walkOrder) {
            return true;
        }
        // Standing: the plan's order ends here at once, so it does not walk the NPC on toward the player.
        orders.endPlanOrder(argStep.actor, argStep.actorId);
        argStep.walkOrder = false;
        spdlog::info("npc_plan_stand_order_released token={} actor={:08X} was_applied={}", argStep.token, argStep.actorId, ordered);
        return true;
    }

    void NpcPlanRpc::issueWalk(Step& argStep, RE::Actor& argActor, RE::Actor& argTarget) {
        // A walk whose helper has not returned yet is left alone: a second helper would fight the first for the slot.
        // Once the helper returned short of the target, the walk is issued again even if its offset still holds,
        // because an offset alone did not move an NPC its own package holds (seen in game on a 2600-unit walk).
        const auto now = std::chrono::steady_clock::now();
        if (argStep.helperRunning || now - argStep.lastIssue < REISSUE_INTERVAL) {
            return;
        }
        argStep.lastIssue = now;
        ActorApproach::releaseOrDrop(argStep.token);
        const auto granted = ActorApproach::grant(ActorApproach::Request{argStep.token, ActorApproach::Purpose::Plan, argStep.session,
            argStep.token, argStep.actorId, argStep.targetId, argActor.GetHandle().native_handle(), argTarget.GetHandle().native_handle()});
        if (granted == ActorApproach::Grant::Rejected) {
            spdlog::info("npc_plan_walk_held token={} actor={:08X}", argStep.token, argStep.actorId);
            return;
        }
        const auto issue = ++helperIssues;
        const auto returned = [token = argStep.token, issue] {
            auto& self = get();
            if (const auto found = self.steps.find(token); found != self.steps.end() && found->second.helperIssue == issue) {
                found->second.helperRunning = false;
                spdlog::info("npc_plan_walk_helper_returned token={}", token);
            }
        };
        if (!Papyrus::planApproach(&argActor, &argTarget, argStep.token, returned)) {
            ActorApproach::releaseOrDrop(argStep.token);
            return;
        }
        argStep.helperRunning = true;
        argStep.helperIssue = issue;
        spdlog::info("npc_plan_walk_issued token={} actor={:08X} target={:08X} distance={:.0f}", argStep.token, argStep.actorId, argStep.targetId,
            ActorApproach::distance(&argActor, &argTarget));
    }

    void NpcPlanRpc::handOver(Step& argStep, RE::Actor& argActor, RE::Actor& argTarget) {
        // A note is placed by the helper and checked on the next status; an item moves here and is checked at once.
        const auto giver = Text::from(argActor.GetDisplayFullName());
        if (!argStep.noteTitle.empty()) {
            auto* data = RE::TESDataHandler::GetSingleton();
            auto* note = data ? data->LookupForm<RE::TESObjectBOOK>(BglLetterNotes::NOTE_BOOK, "Skyrim.esm") : nullptr;
            if (!note || !Papyrus::planNoteGive(&argTarget, note, argStep.noteTitle)) {
                argStep.state = State::FAILED;
                argStep.reason = "note_unavailable";
                return;
            }
            if (argTarget.IsPlayerRef()) {
                RE::SendHUDMessage::ShowHUDMessage((giver + " handed you a note.").c_str(), nullptr, false);
            }
        } else {
            auto* item = RE::TESForm::LookupByID<RE::TESBoundObject>(argStep.itemId);
            if (!item || countOf(argActor, item) < argStep.count) {
                argStep.state = State::FAILED;
                argStep.reason = "item_not_found";
                return;
            }
            argStep.recipientBefore = countOf(argTarget, item);
            static_cast<void>(argActor.RemoveItem(item, argStep.count, RE::ITEM_REMOVE_REASON::kStoreInContainer, nullptr, &argTarget));
            if (argTarget.IsPlayerRef()) {
                const auto line = giver + " gave you " + Text::from(item->GetName()) + (argStep.count > 1 ? " (" + std::to_string(argStep.count) + ")" : "") + ".";
                RE::SendHUDMessage::ShowHUDMessage(line.c_str(), nullptr, false);
            }
        }
        argStep.state = State::HANDING_OVER;
        argStep.handedAt = std::chrono::steady_clock::now();
        spdlog::info("npc_plan_step_handover token={} giver={:08X} recipient={:08X} note={}", argStep.token, argStep.actorId, argStep.targetId,
            !argStep.noteTitle.empty());
        advance(argStep);
    }

    void NpcPlanRpc::releaseWalk(Step& argStep) {
        // Queues the clear only when this token still owns an issued offset; an offset never issued is dropped here.
        // The plan-owned Follow or Follow Actor order is ended at once, applied or still queued, wherever the player is;
        // an order the player gave is left alone. A PlanApproach path already walking runs to its end (see NpcPlanRpc.h).
        const auto release = ActorApproach::releaseOrDrop(argStep.token);
        auto* actor = release ? resolve(argStep.actor, argStep.actorId) : nullptr;
        if (actor && release) {
            Papyrus::releaseOwnedApproach(actor, *release);
        }
        if (argStep.walkOrder) {
            CompanionOrders::get().endPlanOrder(argStep.actor, argStep.actorId);
            argStep.walkOrder = false;
        }
    }

    void NpcPlanRpc::ownOrder(Step& argStep) {
        // CompanionOrders keeps one plan-owned order per NPC, so the newest queued one replaces the others.
        argStep.walkOrder = true;
        for (auto& [token, other] : steps) {
            if (other.actorId == argStep.actorId && token != argStep.token && other.walkOrder) {
                other.walkOrder = false;
                spdlog::info("npc_plan_order_handed_on token={} from={} actor={:08X}", argStep.token, token, argStep.actorId);
            }
        }
    }

    void NpcPlanRpc::endSitOrder(const Step& argStep) {
        // Only a sit step that still owns its order: one a newer step took over has nothing left to end.
        for (auto& [token, other] : steps) {
            if (other.kind == Kind::SIT && other.actorId == argStep.actorId && token != argStep.token && other.walkOrder) {
                CompanionOrders::get().endPlanOrder(other.actor, other.actorId);
                other.walkOrder = false;
                spdlog::info("npc_plan_sit_order_ended token={} sit_token={} actor={:08X} reason=follower_walk", argStep.token, token, argStep.actorId);
            }
        }
    }

    nlohmann::json NpcPlanRpc::answer(const nlohmann::json& argParams, const Step& argStep) {
        // The server reads state; reason only for a failure.
        nlohmann::json result = {{"playthrough_id", argParams.at("playthrough_id")}, {"session_id", argParams.at("session_id")},
            {TOKEN_FIELD, argStep.token}, {"state", nameOf(static_cast<int>(argStep.state))}};
        if (argStep.state == State::FAILED) {
            result["reason"] = argStep.reason;
        }
        return result;
    }
}
