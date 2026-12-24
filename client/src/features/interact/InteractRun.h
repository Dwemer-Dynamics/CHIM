// Pure checks for one player Interact composition: the plan, the step order and the receipt body.
// No game objects and no network calls live here. The game-side run uses these results as they are.
// See docs/design/plugin-actions.md.

#pragma once

#include "core/Uuid.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    // Sequencing and validation for heal, restore_stamina and restore_magicka.
    class InteractRun {
    public:
        static constexpr auto CAPABILITY = "interact_compositions";
        static constexpr int MAX_STEPS = 5;
        static constexpr int MIN_VALUE = 1;
        static constexpr int MAX_VALUE = 100;
        static constexpr int DEADLINE_SECONDS = 15;
        // A local wall clock may lag the server by five minutes and still admit the expiry.
        // The effect and receipt windows are capped at the validated step count times DEADLINE_SECONDS.
        // When the request start is known, that product is measured from it. A remaining time past
        // MAX_STEPS times DEADLINE_SECONDS plus this margin is not admitted.
        static constexpr std::chrono::seconds EXPIRY_CLOCK_MARGIN = std::chrono::minutes{5};
        // Kept back from the server expiry so a sealed receipt can be posted while that expiry is still open.
        // This is a bound on when effects must stop. It does not make a post arrive while the connection is down.
        static constexpr std::chrono::milliseconds RECEIPT_SUBMISSION_RESERVE{1000};
        // One original send and one same-load retry. A third send is not started for status 0, 502, 503 or 504.
        static constexpr int MAX_RECEIPT_ATTEMPTS = 2;
        // Health probes for one sealed receipt, counted across connection generations. The delays are one, two and four seconds.
        static constexpr int MAX_RECEIPT_HEALTH_RECHECKS = 3;
        static constexpr std::chrono::seconds RECEIPT_HEALTH_RECHECK_DELAYS[] = {std::chrono::seconds(1), std::chrono::seconds(2),
            std::chrono::seconds(4)};
        static constexpr int MAX_REVISION = 2147483647;
        // A witnessed increase may be this much above the requested value and still count.
        static constexpr double WITNESS_SLACK = 0.05;

        static constexpr auto REASON_DEPENDENCY = "dependency";
        static constexpr auto REASON_FOLLOWS_UNCERTAIN = "follows_uncertain";
        static constexpr auto REASON_DEADLINE = "deadline";
        static constexpr auto REASON_ALREADY_FULL = "already_full";
        static constexpr auto REASON_NO_CHANGE = "no_change";
        static constexpr auto REASON_TARGET_CHANGED = "target_changed";
        static constexpr auto REASON_TARGET_DEAD = "target_dead";
        static constexpr auto REASON_OUT_OF_REACH = "out_of_reach";
        static constexpr auto REASON_TARGET_UNAVAILABLE = "target_unavailable";
        static constexpr auto REASON_UNWITNESSED = "unwitnessed";
        static constexpr auto REASON_UNBOUNDED = "unbounded";
        // A step that was not run because the connection dropped between steps.
        static constexpr auto REASON_INTERRUPTED = "interrupted";

        enum class Outcome : std::uint8_t { Applied, Refused, Failed, Expired, Skipped, Unknown };

        // One ordered step from a run answer. requires names earlier indexes only.
        // The fields after alive belong to a free-text plan step (planned is true). A composition step leaves them empty.
        struct Step {
            int index = 0;
            std::string effect;
            double value = 0;
            std::vector<int> dependencies;
            bool alive = false;
            // True for a step from interact/plan. Its bounds are the server's, echoed in min, max and whole.
            bool planned = false;
            // Seconds a timed family lasts, 1 to 60. Zero for every other effect.
            int duration = 0;
            // One of the plan direction words, or empty.
            std::string direction;
            // x, y, z or empty.
            std::string axis;
            double minValue = 0.0;
            double maxValue = 0.0;
            bool whole = false;
            // A planned step this client will not run. It is recorded refused with this reason, never executed.
            const char* rejected = nullptr;
            // A planned plugin action (namespace:action) from the plugin actions this plan request offered. It carries no
            // evidence; its outcome is the handler's report or the registry's native close, labelled by source.
            bool plugin = false;
            // The plan step's plugin_rev: the registration revision the server planned against.
            std::int64_t pluginRev = 0;
        };

        // The reading around one applied step. A composition restore fills av, before and after and leaves kind empty,
        // which keeps the legacy {av,before,after} shape. A planned step names one evidence kind of the plan contract.
        struct Witness {
            std::string av;
            double before = 0.0;
            double after = 0.0;
            // actor_value, active_effect, state, inventory, position, visual or none. Empty is the legacy restore shape.
            std::string kind;
            // state: the field name. active_effect: the family. inventory: the base rid.
            std::string field;
            // inventory: player, target or world.
            std::string owner;
            // state: before and after are written as JSON booleans.
            bool boolean = false;
            // active_effect: the seconds that were set on the effect.
            double duration = 0.0;
            // position: units moved and degrees turned.
            double distance = 0.0;
            double angle = 0.0;
        };

        struct Record {
            int index = 0;
            std::string effect;
            Outcome outcome = Outcome::Unknown;
            const char* reason = nullptr;
            std::optional<Witness> observed;
            // A plugin action step: plugin_reported or native. Null for every other step.
            const char* source = nullptr;
        };

        // The identities one run keeps from the moment it is admitted until it settles or is dropped.
        struct Binding {
            std::uint64_t connection = 0;
            std::uint64_t loadEpoch = 0;
            std::string playthroughId;
            std::string sessionId;
            std::string requestId;
            std::string targetRid;
            std::uint32_t targetFormId = 0;
            std::uint32_t targetHandle = 0;
            std::string compositionId;
            std::uint64_t compositionRev = 0;
        };

        struct ListedStep {
            std::string effect;
            double value = 0;
        };

        // One composition row the server list offered. Narration text is not part of this row.
        struct ListedComposition {
            std::string id;
            std::uint64_t revision = 0;
            std::string label;
            std::string target;
            std::vector<ListedStep> steps;
        };

        struct Catalog {
            std::string revSet;
            std::vector<ListedComposition> compositions;
        };

        struct Admission {
            std::string runId;
            std::string expiresAt;
            std::vector<Step> steps;
        };

        // True only when server.capabilities.interact_compositions is the JSON boolean true.
        static bool capabilityOn(const nlohmann::json& argCapabilities);

        // ---- Free-text plan (interact/plan). See docs/design/plugin-actions.md, "Free-text plans". ----

        static constexpr auto PLAN_CAPABILITY = "interact_plan";
        // The run a free-text plan is stored as on the server.
        static constexpr auto PLAN_COMPOSITION_ID = "chim:freetext";
        static constexpr std::uint64_t PLAN_REVISION = 1;
        static constexpr std::size_t MAX_INTENT_BYTES = 1000;
        static constexpr int MAX_PLAN_DURATION = 60;
        static constexpr std::size_t MAX_FAILURE_NARRATION_BYTES = 600;

        // Reasons a planned step adds to the composition ones above.
        static constexpr auto REASON_UNSUPPORTED = "unsupported";
        static constexpr auto REASON_OUT_OF_BOUNDS = "out_of_bounds";
        static constexpr auto REASON_WRONG_TARGET = "wrong_target";
        static constexpr auto REASON_NO_ITEM = "no_item";
        static constexpr auto REASON_NO_MAGIC = "no_magic";
        static constexpr auto REASON_RECORDS_MISSING = "records_missing";
        static constexpr auto REASON_PROTECTED = "protected";
        static constexpr auto REASON_ALREADY_DONE = "already_done";
        static constexpr auto REASON_BLOCKED = "blocked";
        static constexpr auto REASON_DURATION_UNSET = "duration_unset";
        static constexpr auto REASON_NOT_STARTED = "not_started";
        // Reasons of a plugin action step (namespace:action), the dialogue plugin-action labels chim checks
        // (contract chim deviation 10). A plugin step is never applied and never carries evidence: the handler's
        // own success is unknown/plugin_succeeded, which alone satisfies a later step's requires.
        static constexpr auto REASON_PLUGIN_SUCCEEDED = "plugin_succeeded";
        static constexpr auto REASON_PLUGIN_FAILED = "plugin_failed";
        static constexpr auto REASON_PLUGIN_SKIPPED = "plugin_skipped";
        static constexpr auto REASON_PLUGIN_UNKNOWN = "plugin_unknown";
        static constexpr auto REASON_HANDLER_TIMEOUT = "handler_timeout";
        static constexpr auto REASON_HANDLER_UNAVAILABLE = "handler_unavailable";
        static constexpr auto REASON_REGISTRATION_CHANGED = "registration_changed";
        static constexpr auto SOURCE_PLUGIN_REPORTED = "plugin_reported";
        static constexpr auto SOURCE_NATIVE = "native";

        // One plugin action this plan request offered the planner. Captured on the game thread from
        // InteractActions::eligible(); the step bounds are these, never a bound the answer brings.
        struct PluginAction {
            std::string id;
            std::string description;
            // TARGET_LIVING | TARGET_DEAD | TARGET_OBJECT. The player (self) is never a plugin action target.
            std::uint8_t targets = 0;
            // optional, required or forbidden.
            std::string item = "optional";
            double minValue = 0.0;
            double maxValue = 0.0;
            bool whole = false;
            // The registration revision this load holds for the id. A plan step echoes it as plugin_rev.
            std::uint64_t revision = 0;
        };
        static constexpr std::size_t MAX_PLUGIN_ACTIONS = 16;
        static constexpr std::size_t MAX_PLUGIN_ACTION_DESCRIPTION_BYTES = 240;

        // The plan request's plugins array, chim's shape: {id,description,targets:[living|dead|object],
        // item:optional|required|forbidden,min,max,whole,rev}, at most MAX_PLUGIN_ACTIONS, in the order given. A descriptor
        // chim would drop (bad id, reserved namespace, empty description, broken bounds, rev outside 1..2^31-1) is left out.
        static nlohmann::json pluginsJson(const std::vector<PluginAction>& argPluginActions);

        // True for a namespace:action id: [a-z][a-z0-9_]{0,30} on each side of one colon, namespace not chim or recipe.
        static bool pluginActionId(std::string_view argEffect);

        // True for a recorded plugin step whose handler reported success (unknown/plugin_succeeded).
        static bool pluginSucceeded(const Record& argRecord);

        // How a plugin completion becomes one step record. argOutcome is succeeded, failed, skipped or unknown;
        // argNative is the registry's own close (timeout, dispatch failure or a handler that went away).
        struct PluginStepResult {
            Outcome outcome = Outcome::Unknown;
            const char* reason = nullptr;
            const char* source = nullptr;
        };
        static PluginStepResult pluginStepResult(std::string_view argOutcome, bool argNative, bool argTimedOut);

        // The player notice for one recorded step, in old CHIM's words with CHIM's prefix: "CHIM: <action>: <result>."
        // argItem names the chosen stack for item effects. A plugin action is named by its id.
        static std::string stepNotice(const Record& argRecord, double argValue, std::string_view argTarget, std::string_view argItem);

        // One word of a receipt answer's delivery object (narration: narrator|none, reaction: queued|none), or empty.
        static std::string deliveryWord(const nlohmann::json& argBody, const char* argKey);

        // A queued dialogue.result message that belongs to a free-text run: the narrator's interact_narration, or the
        // target's companion_comment carrying interact_run_id. bound is true when its run id is a UUID equal to the
        // message chain_id, a narration has text, and a reaction's after_message_id is absent, null or an integer.
        struct DeliveryMessage {
            enum class Kind : std::uint8_t { None, Narration, Reaction };
            Kind kind = Kind::None;
            std::string runId;
            std::string chainId;
            std::string text;
            std::string audioFile;
            std::int64_t afterMessageId = 0;
            bool bound = false;
        };
        static DeliveryMessage deliveryMessage(const nlohmann::json& argPayload);

        // Holds one run's NPC reaction behind that run's narration playback. Pure: the caller keeps the line and
        // plays or drops it on the action this returns. Idle for IDLE_EXPIRY while holding drops the reaction.
        class ReactionGate {
        public:
            static constexpr std::chrono::seconds IDLE_EXPIRY{120};
            enum class Action : std::uint8_t { Hold, Play, Drop, None };

            // The receipt answer: whether a narration message and a reaction were queued.
            void receipted(bool argNarration, bool argReaction, std::chrono::steady_clock::time_point argNow);
            // The narration message argMessageId was claimed for this run and queued for playback.
            void narrationClaimed(std::int64_t argMessageId, std::chrono::steady_clock::time_point argNow);
            // That narration finished playing, was skipped or failed. Play when a reaction was waiting on it.
            Action narrationEnded(std::int64_t argMessageId, std::chrono::steady_clock::time_point argNow);
            // The reaction arrived; argAfterMessageId 0 means no narration was delivered first.
            Action reactionArrived(std::int64_t argAfterMessageId, std::chrono::steady_clock::time_point argNow);
            // Drop when a reaction has waited idle past IDLE_EXPIRY.
            Action expire(std::chrono::steady_clock::time_point argNow);
            // Load, disconnect or cell change. Drop a held reaction; later arrivals are dropped too.
            Action cancel();
            // When expire() should next be asked, while a reaction is held.
            std::optional<std::chrono::steady_clock::time_point> deadline() const;
            bool holding() const { return held; }
            bool closed() const { return done; }

        private:
            bool narrationExpected = false;
            bool narrationFinished = false;
            std::int64_t narrationMessage = 0;
            bool held = false;
            std::int64_t heldAfter = 0;
            bool done = false;
            std::chrono::steady_clock::time_point activity{};
        };

        // Evidence an applied planned step must carry.
        enum class Evidence : std::uint8_t { ActorValue, ActiveEffect, State, Inventory, Position, Visual, None };
        // What a step needs from the opening besides the target.
        enum class Needs : std::uint8_t { None, Item, Magic };
        // Target kinds as bits, so one effect may accept several.
        static constexpr std::uint8_t TARGET_LIVING = 1;
        static constexpr std::uint8_t TARGET_DEAD = 2;
        static constexpr std::uint8_t TARGET_OBJECT = 4;
        static constexpr std::uint8_t TARGET_SELF = 8;

        // One effect this client has a native executor for. family is the CHIM.esp timed family index, or -1.
        // hostile effects raise Skyrim's assault alarm once per run when they apply to a living actor.
        struct PlanEffect {
            const char* name;
            Evidence evidence;
            Needs needs;
            std::uint8_t targets;
            bool timed;
            bool hostile;
            int family;
        };

        // The timed families of CHIM.esp, in record order (contract section 5).
        static constexpr int FAMILY_COUNT = 24;
        static const char* familyName(int argFamily);

        // The executor row for argEffect, or nothing.
        static const PlanEffect* planEffect(std::string_view argEffect);

        // Every executor row, in a stable order.
        static const std::vector<PlanEffect>& planEffects();

        // Wire word for an evidence kind.
        static const char* evidenceWire(Evidence argEvidence);

        // True only when server.capabilities.interact_plan is the JSON boolean true.
        static bool planCapabilityOn(const nlohmann::json& argCapabilities);

        // GET interact/config. Every field is required; a range outside the contract is refused.
        struct PlanConfig {
            bool enabled = false;
            bool freetext = false;
            int maxRange = 0;
            int maxSteps = 0;
            bool npcReaction = false;
        };
        static std::optional<PlanConfig> parseConfig(const nlohmann::json& argBody);

        // The plan answer. An empty steps list is a valid plan; it still gets a receipt.
        struct PlanAdmission {
            std::string status;
            std::string runId;
            std::string expiresAt;
            std::string failureNarration;
            std::vector<Step> steps;
        };

        // A step with a shape this client cannot read rejects the whole answer. A readable step that breaks a bound,
        // names an effect this build does not run, or targets the wrong kind is kept with a rejected reason, so it is
        // recorded refused and never executed. argTargetBit is the opening's target kind.
        // A namespace:action step is run only when argPluginActions offered that id; its value must sit inside that
        // descriptor's bounds. A second pickup/consume_world, inventory op or cast_selected_magic is refused.
        static std::optional<PlanAdmission> parsePlanAdmission(const nlohmann::json& argBody, std::uint8_t argTargetBit, bool argHaveItem,
            bool argHaveMagic, const std::vector<PluginAction>& argPluginActions = {});

        // True when argWitness is evidence of the kind argStep's effect needs, every number is finite, and the
        // direction rules of that kind hold.
        static bool evidenceAccepts(const Step& argStep, const Witness& argWitness);

        // A receipt for a free-text plan that had no steps. The server narrates its failure line from it.
        static std::optional<nlohmann::json> emptyPlanReceipt(const Binding& argBinding, std::string_view argRunId);

        // The target kind word for one target bit, or nothing.
        static const char* targetKindWire(std::uint8_t argTargetBit);

        // The three restores this build can witness, each with integer version 1.
        static nlohmann::json supportedEffects();

        // True when every bound field still names the same connection, load, playthrough, request,
        // target and composition revision. A zero or empty field does not match.
        static bool sameBinding(const Binding& argOrigin, const Binding& argNow);

        // Steps the client is willing to run. A bad step, an unknown effect or an extra key rejects the whole plan.
        static std::optional<std::vector<Step>> parseSteps(const nlohmann::json& argSteps);

        // The list answer. One bad composition is left out. A bad document is refused entirely.
        static std::optional<Catalog> parseCatalog(const nlohmann::json& argBody);

        // What a list callback may do to the generation that is in flight.
        enum class CatalogDisposition : std::uint8_t { Keep, Refuse, Ignore };

        // The generations a list callback is compared with. fetchGeneration 0 means the token was cleared.
        struct CatalogReport {
            std::uint64_t callbackGeneration = 0;
            std::uint64_t fetchGeneration = 0;
            std::uint64_t liveGeneration = 0;
            bool success = false;
        };

        // Ignore a callback from another generation, so it cannot clear a newer fetch or report that
        // generation's refusal. Keep a successful list for the live generation even when the token was cleared.
        static CatalogDisposition classifyCatalog(const CatalogReport& argReport);

        // True when the cached rows were stored for the live connection and the list is ready.
        // A reconnect hides the previous connection's rows.
        static bool catalogIsCurrent(std::uint64_t argCatalogGeneration, std::uint64_t argLiveGeneration, bool argReady);

        // What an answered run may do to the cached list. None leaves the list alone.
        // Refetch asks for it again and does not apply an effect or review a receipt.
        enum class CatalogRepair : std::uint8_t { None, Refetch };

        // Refetch only for an authoritative HTTP 409 whose object is exactly {"error":"<code>"}
        // and whose code is stale_rev, unknown_composition or target_kind_mismatch.
        // argOwnsLoad and argOwnsConnection must both still name this attempt. A withdrawn answer,
        // any other status, any other 409 and a body with a different shape do not refetch.
        static CatalogRepair catalogRepair(int argStatus, bool argWithdrawn, bool argOwnsLoad, bool argOwnsConnection,
            const nlohmann::json& argBody);

        // Whether a read of the cached list may ask for it again. None leaves an outstanding fetch alone.
        enum class CatalogOpenRefresh : std::uint8_t { None, Refetch };

        // The list a chooser is about to read. fetchOutstanding means a request for liveGeneration is already posted.
        struct CatalogOpen {
            bool offered = false;
            bool fetchOutstanding = false;
            std::uint64_t liveGeneration = 0;
        };

        // Refetch when this connection offers compositions and no fetch for that generation is outstanding,
        // including when a list is already ready, so a recipe added after the handshake can appear on a later read.
        // The rows already stored are not changed here. A read cannot queue a second request behind one that is in flight.
        static CatalogOpenRefresh refreshOnOpen(const CatalogOpen& argOpen);

        // True while argNow is still at or before the admission deadline. One second later it is closed.
        static bool admissionCurrent(std::chrono::steady_clock::time_point argDeadline, std::chrono::steady_clock::time_point argNow);

        // Steady instant of the server expiry, taken from this one sample. Empty when argStepCount is not
        // 1 through MAX_STEPS, when argExpiresAt is already before argWall, or when it is further ahead than
        // MAX_STEPS times DEADLINE_SECONDS plus EXPIRY_CLOCK_MARGIN. A gap inside that horizon is capped at
        // argStepCount times DEADLINE_SECONDS. argRequestStarted, when it is set and not after argSteady,
        // is where that product is measured. A missing or later start is measured from argSteady.
        // The caller stores the result. A later wall-clock sample must not move it forward.
        static std::optional<std::chrono::steady_clock::time_point> receiptDeadline(std::chrono::system_clock::time_point argExpiresAt,
            std::chrono::system_clock::time_point argWall, std::chrono::steady_clock::time_point argSteady, int argStepCount = MAX_STEPS,
            std::optional<std::chrono::steady_clock::time_point> argRequestStarted = std::nullopt);

        // Steady instant when every effect must stop. One RECEIPT_SUBMISSION_RESERVE before receiptDeadline().
        // Empty when that deadline is empty. The expiry instant itself leaves no time to start an effect.
        // The result is never later than the step budget minus the reserve. A later sample must not move it forward.
        static std::optional<std::chrono::steady_clock::time_point> executionCutoff(std::chrono::system_clock::time_point argExpiresAt,
            std::chrono::system_clock::time_point argWall, std::chrono::steady_clock::time_point argSteady, int argStepCount = MAX_STEPS,
            std::optional<std::chrono::steady_clock::time_point> argRequestStarted = std::nullopt);

        // The run answer. deadline_s must be 15. The steps are parsed again here, on their own.
        static std::optional<Admission> parseAdmission(const nlohmann::json& argBody);

        // True when argPlan names the same effects and magnitudes, in the same order, as argOffer.
        // A different count, order, name or fractional amount does not match. Dependencies are not compared.
        static bool sameOffer(const std::vector<ListedStep>& argOffer, const std::vector<Step>& argPlan);

        // The run request body. effects_supported is the fixed three-effect list.
        static nlohmann::json runRequest(const Binding& argBinding);

        // True when the increase is finite, names this effect's actor value, and is at most value plus slack.
        static bool witnessAccepts(const Step& argStep, const Witness& argWitness);

        // The actor value name for a known effect, or nothing.
        static const char* actorValueName(std::string_view argEffect);

        // Wire word for a composition outcome. Never a plugin completion word such as succeeded.
        static const char* outcomeWire(Outcome argOutcome);

        // True for an in-memory plugin completion shape. That shape is not a composition receipt.
        static bool isPluginCompletion(const nlohmann::json& argObject);

        // Orders parsed steps. An expired or unknown step is not run again, and later steps are skipped.
        class Sequence {
        public:
            struct Next {
                enum class Action : std::uint8_t { Execute, Skip, Expire, Finished };

                Action action = Action::Finished;
                int index = -1;
                const char* reason = nullptr;
            };

            // An empty or oversized plan finishes immediately and runs nothing.
            explicit Sequence(std::vector<Step> argSteps);

            // Remembers the one absolute cutoff for every remaining step. A second call does not move it.
            bool cap(std::chrono::steady_clock::time_point argCutoff);

            // Remembers the deadline of the next unrecorded step. A second call keeps the first deadline.
            // A deadline later than the absolute cutoff is shortened to that cutoff.
            void arm(std::chrono::steady_clock::time_point argDeadline);

            // What to do with the next unrecorded step at argNow. Does not record it.
            // Past the absolute cutoff, a step that would otherwise run is expired.
            Next next(std::chrono::steady_clock::time_point argNow) const;

            // Records argSeen when it is still exactly next(argNow). A second record of that step is refused.
            // Applied without an acceptable witness is stored as unknown and is not tried again.
            // A plugin action step passes argSource; its applied row needs no witness.
            bool settle(std::chrono::steady_clock::time_point argNow, const Next& argSeen, Outcome argOutcome, const char* argReason,
                std::optional<Witness> argObserved, const char* argSource = nullptr);

            bool complete() const;

            // Records every step that has not run yet, without executing one. A step that would have run
            // becomes unknown/interrupted. A step the order would already skip or expire keeps that result.
            // A second call leaves the records unchanged.
            bool interrupt(std::chrono::steady_clock::time_point argNow);

            const std::vector<Step>& steps() const { return plan; }
            const std::vector<Record>& records() const { return done; }

        private:
            std::vector<Step> plan;
            std::vector<Record> done;
            std::vector<std::optional<std::chrono::steady_clock::time_point>> deadlines;
            std::optional<std::chrono::steady_clock::time_point> absoluteCutoff;
        };

        // The receipt body for a finished sequence. The steps supply the values the witness is checked against.
        // A plugin completion cannot be passed here.
        static std::optional<nlohmann::json> receiptObject(const Binding& argBinding, std::string_view argRunId, const std::vector<Step>& argSteps,
            const std::vector<Record>& argRecords);

        // The server's UTC expiry, YYYY-MM-DDTHH:MM:SSZ. Empty when the text is not that form,
        // or when those seconds do not fit in system_clock.
        static std::optional<std::chrono::system_clock::time_point> expiresAt(std::string_view argText);

        // One sealed receipt waiting to be posted. The body is the exact JSON that will be sent again.
        struct RecoveryTicket {
            nlohmann::json body;
            std::string expiresAt;
            std::uint64_t loadEpoch = 0;
            std::string playthroughId;
            std::string sessionId;
            // A free-text plan with no steps posts steps:[]. Every other receipt needs at least one row.
            bool allowEmpty = false;
        };

        // The load and connection the receipt would be posted into.
        struct RecoveryNow {
            std::uint64_t loadEpoch = 0;
            std::string playthroughId;
            std::string sessionId;
            bool compatible = false;
            std::chrono::system_clock::time_point now{};
        };

        enum class RecoveryDecision : std::uint8_t { Resend, Hold, Clear };

        // What one receipt answer may do. Accept records it. Retry and Hold stay on this load.
        // Terminal reports the answer, including HTTP 400 and 409. Ignore leaves a newer send alone.
        enum class ReceiptDisposition : std::uint8_t { Accept, Retry, Hold, Terminal, Ignore };

        // attempts counts sends already started for this generation, including the one that just answered.
        // late means the server expiry is already past. That answer is not sent again.
        struct ReceiptReport {
            int status = 0;
            bool withdrawn = false;
            bool proven = false;
            bool sameLoad = false;
            bool currentSend = false;
            bool late = false;
            int attempts = 0;
        };

        // A recorded or duplicate answer on the original load is Accept even when that send is no longer current.
        // A refusal or a transport failure from another send is Ignore. Status 0, 502, 503 and 504 retry until the cap, then Hold.
        // Withdrawn is Hold for the current send and Ignore for any other send, so a stale withdrawal cannot clear a newer one.
        // A current answer that is already past the server expiry is Terminal, including a transport failure, and is not retried.
        static ReceiptDisposition classifyReceipt(const ReceiptReport& argReport);

        // True when this withdrawn answer is still the current send on this load. That send never reached the server,
        // so the caller gives the attempt back. A withdrawn send that is no longer current returns false.
        static bool refundWithdrawnAttempt(const ReceiptReport& argReport);

        // What a withdrawn receipt send may do after the attempt is given back. Keep leaves it for the deadline.
        // Resend posts the same sealed body. It does not run the effects again.
        enum class WithdrawnReceiptAction : std::uint8_t { Keep, Resend };

        // The send named by the callback, compared with the run stored now.
        struct WithdrawnReceipt {
            bool sameLoad = false;
            bool currentSend = false;
            bool generationMoved = false;
            bool gateMoved = false;
            bool gateIsLive = false;
        };

        // Posts again only when this load's current send lost its connection generation, or lost its run gate
        // while the stored gate is the live one. The same gate and generation are not posted, or the withdrawal
        // would queue itself.
        static WithdrawnReceiptAction replayWithdrawnReceipt(const WithdrawnReceipt& argReceipt);

        // The next health delay for a sealed receipt that has already queued argArmed probes. Empty at the cap.
        // argArmed is not a connection generation and is not reset when that generation changes.
        static std::optional<std::chrono::seconds> healthRecheckDelay(int argArmed);

        // True when a wake of argDelay starting at argNow lands strictly before argDeadline.
        static bool healthRecheckFits(std::chrono::steady_clock::time_point argNow, std::chrono::seconds argDelay,
            std::chrono::steady_clock::time_point argDeadline);

        // Who asked for a health probe. Reachable is the recovery queued after an ordinary request
        // reaches the server. Receipt is the capped probe started for one sealed receipt.
        enum class HealthProbeRole : std::uint8_t { Reachable, Receipt };

        // A receipt probe may report only on the open generation it was asked on. A reachable failure
        // has that same fence. A reachable success may report on the open socket after another failure
        // has moved the generation, so that success can still recover the handshake.
        static bool healthProbeMayReport(HealthProbeRole argRole, bool argReachable, std::uint64_t argProbeGeneration,
            std::uint64_t argLiveGeneration, bool argSocketOpen);

        // A reachable probe may clear the down mark only when it still owns the failure it just raised.
        // A receipt probe never may, and a reachable probe may not clear a receipt-owned mark. Leaving
        // that mark set lets the next ordinary success recover every feature.
        static bool healthProbeMayDisarm(HealthProbeRole argRole, std::uint64_t argProbeGeneration, std::uint64_t argLiveGeneration,
            bool argSocketOpen, HealthProbeRole argOwner, std::uint64_t argOwnerGeneration);

        // Only the receipt probe that still names the queued generation may clear that queue mark.
        // A reachable probe may not, even when the numbers match.
        static bool healthProbeMayReleaseReceipt(HealthProbeRole argRole, std::uint64_t argProbeGeneration,
            std::uint64_t argQueuedGeneration, bool argQueued);

        // True when the receipt wait may arm its next delay after this probe. A withdrawn probe was not sent.
        // A success arms only when the handshake did not accept it and the open socket is still down.
        // A closed socket does not. A transport failure still arms; the handshake refuses a closed socket later.
        static bool receiptProbeArmsRetry(bool argWithdrawn, bool argConnected, bool argReported, bool argOpenAndDown);

        // True when a probe that was not queued should take the next delay. The live generation has to differ
        // from the one the receipt published. The same generation was refused for a reason that waiting will not change.
        static bool recheckRefusalRearms(bool argQueued, std::uint64_t argPublishedGeneration, std::uint64_t argLiveGeneration);

        // What to do with a recovery failure that moved the handshake from pending to offline.
        // ArmNow uses the sealed receipt's existing wait. Remember keeps that one wake until the
        // game thread stores the body. Leave drops it.
        enum class MissedRecovery : std::uint8_t { Leave, Remember, ArmNow };

        // The run as it stands when the failure callback arrives, before the game thread has to seal.
        struct MissedRecoveryFacts {
            bool sealed = false;
            bool partialWork = false;
            bool loadMatches = false;
            bool deadlineOpen = false;
            bool probeInFlight = false;
        };

        // ArmNow is a receipt that is already sealed on this load. Remember is partial work the game
        // thread has not sealed yet. Leave is another load, a passed deadline, a probe already in flight,
        // or a run that has nothing to seal. The stored body is not an input.
        static MissedRecovery missedRecovery(const MissedRecoveryFacts& argFacts);

        // What a remembered recovery failure may do once the game thread has stored the body.
        enum class DeferredRecovery : std::uint8_t { None, Arm };

        // The remembered wake compared with the sealed run. The body itself is not included.
        struct DeferredRecoveryFacts {
            bool remembered = false;
            bool sealed = false;
            bool compatible = false;
            bool alreadyArmed = false;
            bool capOpen = false;
            bool delayFits = false;
        };

        // Arms one health recheck after the seal when this connection cannot post the stored body.
        // A compatible connection posts that same body through the usual review. A wake that is already
        // armed, past the three-probe cap, or too late for the deadline arms nothing.
        static DeferredRecovery deferredRecovery(const DeferredRecoveryFacts& argFacts);

        // Resend while the playthrough, load and session still match and the deadline has not passed.
        // Hold keeps the same body when the connection is down. Clear forgets it on a new load or after expiry.
        // The ticket is not modified.
        static RecoveryDecision recoveryDecision(const RecoveryTicket& argTicket, const RecoveryNow& argNow);
    };
}
