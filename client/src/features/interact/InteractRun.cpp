// Interact composition checks. See InteractRun.h.

#include "features/interact/InteractRun.h"

#include <algorithm>
#include <cmath>
#include <format>
#include <initializer_list>
#include <limits>
#include <utility>

namespace chim {
    namespace {
        // The furthest expiry that can be admitted. Stored windows are tightened to the step count, not to this whole TTL.
        // Both stay under an hour so a later duration cast cannot overflow.
        constexpr auto PROTOCOL_TTL = std::chrono::seconds{InteractRun::MAX_STEPS * InteractRun::DEADLINE_SECONDS};
        constexpr auto EXPIRY_HORIZON = PROTOCOL_TTL + InteractRun::EXPIRY_CLOCK_MARGIN;
        static_assert(PROTOCOL_TTL > InteractRun::RECEIPT_SUBMISSION_RESERVE, "the protocol TTL still leaves time after the receipt reserve");
        static_assert(EXPIRY_HORIZON > PROTOCOL_TTL, "the admission horizon is wider than the stored window");
        static_assert(EXPIRY_HORIZON < std::chrono::hours{1}, "the clock margin stays inside one hour");
        static_assert(std::chrono::duration_cast<std::chrono::seconds>(std::chrono::steady_clock::duration::max()) >= EXPIRY_HORIZON,
            "an admitted expiry still fits in a steady-clock duration");

        // Restore amounts keep the donor's fractional magnitudes. Indexes and revisions stay integers.
        std::optional<double> magnitude(const nlohmann::json& argValue) {
            if (!argValue.is_number()) {
                return std::nullopt;
            }
            const double value = argValue.get<double>();
            if (!std::isfinite(value) || value < InteractRun::MIN_VALUE || value > InteractRun::MAX_VALUE) {
                return std::nullopt;
            }
            return value;
        }
        struct EffectSpec {
            const char* name;
            const char* actorValue;
        };

        constexpr EffectSpec EFFECTS[] = {
            {"heal", "health"},
            {"restore_stamina", "stamina"},
            {"restore_magicka", "magicka"},
        };

        // True when argSegment is a lowercase composition id part.
        bool validSegment(std::string_view argSegment) {
            if (argSegment.empty() || argSegment.size() > 31 || argSegment[0] < 'a' || argSegment[0] > 'z') {
                return false;
            }
            return std::all_of(argSegment.begin(), argSegment.end(), [](char argCharacter) {
                return (argCharacter >= 'a' && argCharacter <= 'z') || (argCharacter >= '0' && argCharacter <= '9') || argCharacter == '_';
            });
        }

        // namespace:name. The chim namespace is allowed for server-authored compositions.
        bool compositionIdOk(std::string_view argId) {
            const auto colon = argId.find(':');
            if (colon == std::string_view::npos || argId.find(':', colon + 1) != std::string_view::npos) {
                return false;
            }
            return validSegment(argId.substr(0, colon)) && validSegment(argId.substr(colon + 1));
        }

        // Eight uppercase hexadecimal digits, the same shape as a runtime rid.
        bool hexRid(std::string_view argText) {
            if (argText.size() != 8) {
                return false;
            }
            return std::all_of(argText.begin(), argText.end(), [](unsigned char argCharacter) {
                return (argCharacter >= '0' && argCharacter <= '9') || (argCharacter >= 'A' && argCharacter <= 'F');
            });
        }

        // True when argObject has exactly these keys and no others.
        bool exactKeys(const nlohmann::json& argObject, std::initializer_list<const char*> argKeys) {
            if (!argObject.is_object() || argObject.size() != argKeys.size()) {
                return false;
            }
            return std::all_of(argKeys.begin(), argKeys.end(), [&](const char* argKey) { return argObject.contains(argKey); });
        }

        // A JSON integer in the inclusive range, or nothing.
        std::optional<std::int64_t> rangedInt(const nlohmann::json& argValue, std::int64_t argMin, std::int64_t argMax) {
            if (!argValue.is_number_integer()) {
                return std::nullopt;
            }
            const auto value = argValue.get<std::int64_t>();
            if (value < argMin || value > argMax) {
                return std::nullopt;
            }
            return value;
        }

        const EffectSpec* effectSpec(std::string_view argEffect) {
            for (const auto& spec : EFFECTS) {
                if (argEffect == spec.name) {
                    return &spec;
                }
            }
            return nullptr;
        }

        // A short label the list may show. Control bytes are refused.
        bool labelOk(std::string_view argLabel) {
            if (argLabel.empty() || argLabel.size() > 240) {
                return false;
            }
            return std::all_of(argLabel.begin(), argLabel.end(), [](unsigned char argCharacter) {
                return argCharacter >= 0x20 && argCharacter != 0x7F;
            });
        }

        // Cache identity for the list. A string or a positive integer is kept. Anything else is refused.
        std::optional<std::string> revSetText(const nlohmann::json& argValue) {
            if (argValue.is_string()) {
                const auto text = argValue.get<std::string>();
                if (text.empty() || text.size() > 128) {
                    return std::nullopt;
                }
                const bool plain = std::all_of(text.begin(), text.end(), [](unsigned char argCharacter) {
                    return argCharacter >= 0x20 && argCharacter != 0x7F;
                });
                return plain ? std::optional<std::string>(text) : std::nullopt;
            }
            const auto number = rangedInt(argValue, 1, InteractRun::MAX_REVISION);
            if (!number) {
                return std::nullopt;
            }
            return std::to_string(*number);
        }

        bool reasonIs(const char* argReason, std::initializer_list<const char*> argAllowed) {
            if (!argReason || argReason[0] == '\0') {
                return false;
            }
            return std::any_of(argAllowed.begin(), argAllowed.end(), [&](const char* argCandidate) { return std::string_view(argReason) == argCandidate; });
        }

        // A plugin's own success (unknown/plugin_succeeded) is not uncertain in the run's sense: it does not halt later steps.
        bool earlierUncertain(const std::vector<InteractRun::Record>& argDone) {
            return std::any_of(argDone.begin(), argDone.end(), [](const InteractRun::Record& argRecord) {
                return (argRecord.outcome == InteractRun::Outcome::Expired || argRecord.outcome == InteractRun::Outcome::Unknown) &&
                    !InteractRun::pluginSucceeded(argRecord);
            });
        }

        // Applied, or a plugin step whose handler reported success, satisfies requires.
        bool dependenciesApplied(const InteractRun::Step& argStep, const std::vector<InteractRun::Record>& argDone) {
            for (const int dependency : argStep.dependencies) {
                if (dependency < 0 || static_cast<std::size_t>(dependency) >= argDone.size()) {
                    return false;
                }
                const auto& done = argDone[static_cast<std::size_t>(dependency)];
                if (done.outcome != InteractRun::Outcome::Applied && !InteractRun::pluginSucceeded(done)) {
                    return false;
                }
            }
            return true;
        }

        // A finite number as a JSON integer when it is whole, so a repeated receipt compares equal on the server.
        nlohmann::json wireNumber(double argValue) {
            if (std::isfinite(argValue) && std::floor(argValue) == argValue && std::abs(argValue) <= 1000000.0) {
                return static_cast<std::int64_t>(argValue);
            }
            return argValue;
        }

        // The observed object for one planned evidence kind (contract section 2). Fields outside that kind are not written.
        nlohmann::json evidenceObject(const InteractRun::Witness& argWitness) {
            nlohmann::json observed = {{"kind", argWitness.kind}};
            if (argWitness.kind == "actor_value") {
                observed["av"] = argWitness.av;
                observed["before"] = wireNumber(argWitness.before);
                observed["after"] = wireNumber(argWitness.after);
            } else if (argWitness.kind == "active_effect") {
                observed["effect"] = argWitness.field;
                observed["present"] = true;
                observed["duration"] = wireNumber(argWitness.duration);
            } else if (argWitness.kind == "state") {
                observed["field"] = argWitness.field;
                if (argWitness.boolean) {
                    observed["before"] = argWitness.before != 0.0;
                    observed["after"] = argWitness.after != 0.0;
                } else {
                    observed["before"] = wireNumber(argWitness.before);
                    observed["after"] = wireNumber(argWitness.after);
                }
            } else if (argWitness.kind == "inventory") {
                observed["base_rid"] = argWitness.field;
                observed["owner"] = argWitness.owner;
                observed["before"] = wireNumber(argWitness.before);
                observed["after"] = wireNumber(argWitness.after);
            } else if (argWitness.kind == "position") {
                observed["distance"] = wireNumber(argWitness.distance);
                observed["angle"] = wireNumber(argWitness.angle);
            } else if (argWitness.kind == "visual") {
                observed["shader"] = true;
            }
            return observed;
        }

        // A refusal reason a planned step may carry. The composition reasons are accepted as well.
        bool planRefusal(const char* argReason) {
            return reasonIs(argReason,
                {InteractRun::REASON_UNSUPPORTED, InteractRun::REASON_OUT_OF_BOUNDS, InteractRun::REASON_WRONG_TARGET, InteractRun::REASON_NO_ITEM,
                    InteractRun::REASON_NO_MAGIC, InteractRun::REASON_RECORDS_MISSING, InteractRun::REASON_PROTECTED, InteractRun::REASON_ALREADY_DONE,
                    InteractRun::REASON_UNBOUNDED, InteractRun::REASON_NO_CHANGE});
        }

        // One plugin action row, chim's labelling (InteractPlugins::REASON_OUTCOMES): never applied, never evidence.
        // A plugin_* reason is the handler's word (source plugin_reported); any other reason is a native close
        // (source native). A row the sequence closed without dispatching carries no source.
        bool pluginRowOk(const InteractRun::Record& argRecord) {
            using O = InteractRun::Outcome;
            if (argRecord.observed || argRecord.outcome == O::Applied || !argRecord.reason) {
                return false;
            }
            const std::string_view reason = argRecord.reason;
            const std::string_view source = argRecord.source ? argRecord.source : "";
            const bool plugin = reason.starts_with("plugin_");
            if (!source.empty() && source != (plugin ? InteractRun::SOURCE_PLUGIN_REPORTED : InteractRun::SOURCE_NATIVE)) {
                return false;
            }
            switch (argRecord.outcome) {
                case O::Unknown:
                    return reasonIs(argRecord.reason, {InteractRun::REASON_PLUGIN_SUCCEEDED, InteractRun::REASON_PLUGIN_UNKNOWN,
                                                         InteractRun::REASON_INTERRUPTED, InteractRun::REASON_UNWITNESSED});
                case O::Failed:
                    return reasonIs(argRecord.reason, {InteractRun::REASON_PLUGIN_FAILED, InteractRun::REASON_HANDLER_UNAVAILABLE});
                case O::Skipped:
                    return reasonIs(argRecord.reason, {InteractRun::REASON_PLUGIN_SKIPPED}) ||
                        (source.empty() && reasonIs(argRecord.reason, {InteractRun::REASON_DEPENDENCY, InteractRun::REASON_FOLLOWS_UNCERTAIN}));
                case O::Refused:
                    return !plugin && (reasonIs(argRecord.reason, {InteractRun::REASON_REGISTRATION_CHANGED, InteractRun::REASON_HANDLER_UNAVAILABLE,
                                                    InteractRun::REASON_TARGET_CHANGED,
                                                    InteractRun::REASON_TARGET_UNAVAILABLE, InteractRun::REASON_OUT_OF_REACH, InteractRun::REASON_TARGET_DEAD}) ||
                                          planRefusal(argRecord.reason));
                case O::Expired:
                    return reasonIs(argRecord.reason, {InteractRun::REASON_HANDLER_TIMEOUT}) ||
                        (source.empty() && reasonIs(argRecord.reason, {InteractRun::REASON_DEADLINE}));
                case O::Applied:
                    return false;
            }
            return false;
        }

        // True when the recorded rows are exactly the plan, in order, with reasons this client sends.
        bool recordsMatchPlan(const std::vector<InteractRun::Step>& argPlan, const std::vector<InteractRun::Record>& argRecords) {
            if (argPlan.empty() || argPlan.size() != argRecords.size() || argPlan.size() > InteractRun::MAX_STEPS) {
                return false;
            }
            bool uncertain = false;
            for (std::size_t index = 0; index < argPlan.size(); ++index) {
                const auto& step = argPlan[index];
                const auto& record = argRecords[index];
                if (record.index != step.index || record.effect != step.effect || step.index != static_cast<int>(index)) {
                    return false;
                }
                if (uncertain && record.outcome != InteractRun::Outcome::Skipped) {
                    return false;
                }
                if (step.plugin) {
                    if (!pluginRowOk(record)) {
                        return false;
                    }
                    if ((record.outcome == InteractRun::Outcome::Unknown || record.outcome == InteractRun::Outcome::Expired) &&
                        !InteractRun::pluginSucceeded(record)) {
                        uncertain = true;
                    }
                    continue;
                }
                if (record.outcome == InteractRun::Outcome::Applied) {
                    if (record.reason != nullptr || !record.observed || !InteractRun::witnessAccepts(step, *record.observed)) {
                        return false;
                    }
                } else if (record.outcome == InteractRun::Outcome::Refused) {
                    if (record.observed || !reasonIs(record.reason,
                                              {InteractRun::REASON_ALREADY_FULL, InteractRun::REASON_TARGET_CHANGED, InteractRun::REASON_TARGET_DEAD,
                                                  InteractRun::REASON_OUT_OF_REACH, InteractRun::REASON_TARGET_UNAVAILABLE}) &&
                                              !(step.planned && planRefusal(record.reason))) {
                        return false;
                    }
                } else if (record.outcome == InteractRun::Outcome::Failed) {
                    if (record.observed || (!reasonIs(record.reason, {InteractRun::REASON_NO_CHANGE}) &&
                                               !(step.planned && reasonIs(record.reason, {InteractRun::REASON_BLOCKED, InteractRun::REASON_NOT_STARTED})))) {
                        return false;
                    }
                } else if (record.outcome == InteractRun::Outcome::Expired) {
                    if (record.observed || !reasonIs(record.reason, {InteractRun::REASON_DEADLINE})) {
                        return false;
                    }
                    uncertain = true;
                } else if (record.outcome == InteractRun::Outcome::Unknown) {
                    if (record.observed || (!reasonIs(record.reason, {InteractRun::REASON_UNWITNESSED, InteractRun::REASON_UNBOUNDED, InteractRun::REASON_INTERRUPTED}) &&
                                               !(step.planned && reasonIs(record.reason, {InteractRun::REASON_DURATION_UNSET})))) {
                        return false;
                    }
                    uncertain = true;
                } else if (record.outcome == InteractRun::Outcome::Skipped) {
                    if (record.observed || !reasonIs(record.reason, {InteractRun::REASON_DEPENDENCY, InteractRun::REASON_FOLLOWS_UNCERTAIN})) {
                        return false;
                    }
                } else {
                    return false;
                }
            }
            return true;
        }
    }

    bool InteractRun::capabilityOn(const nlohmann::json& argCapabilities) {
        // A missing field, a number, or the string "true" leaves the feature off.
        if (!argCapabilities.is_object()) {
            return false;
        }
        const auto found = argCapabilities.find(CAPABILITY);
        return found != argCapabilities.end() && found->is_boolean() && found->get<bool>();
    }

    nlohmann::json InteractRun::supportedEffects() {
        // Version 1 is a JSON integer. A boolean true is not this field.
        nlohmann::json effects = nlohmann::json::array();
        for (const auto& spec : EFFECTS) {
            effects.push_back({{"name", spec.name}, {"v", 1}});
        }
        return effects;
    }

    bool InteractRun::sameBinding(const Binding& argOrigin, const Binding& argNow) {
        // Every field is part of the run. The form id and handle stay local; the wire names the target by target_rid.
        // A blank request or a zero handle is not a match.
        if (argOrigin.connection == 0 || argOrigin.loadEpoch == 0 || argOrigin.targetFormId == 0 || argOrigin.targetHandle == 0 ||
            argOrigin.compositionRev == 0) {
            return false;
        }
        return argOrigin.connection == argNow.connection && argOrigin.loadEpoch == argNow.loadEpoch &&
            argOrigin.playthroughId == argNow.playthroughId && argOrigin.sessionId == argNow.sessionId &&
            argOrigin.requestId == argNow.requestId && argOrigin.targetRid == argNow.targetRid && argOrigin.targetFormId == argNow.targetFormId &&
            argOrigin.targetHandle == argNow.targetHandle && argOrigin.compositionId == argNow.compositionId &&
            argOrigin.compositionRev == argNow.compositionRev && Uuid::isValid(argOrigin.playthroughId) && Uuid::isValid(argOrigin.sessionId) &&
            Uuid::isValid(argOrigin.requestId) && hexRid(argOrigin.targetRid) && compositionIdOk(argOrigin.compositionId);
    }

    const char* InteractRun::actorValueName(std::string_view argEffect) {
        // The three registered restores. Any other name, including a known donor effect, has no value here.
        const auto* spec = effectSpec(argEffect);
        return spec ? spec->actorValue : nullptr;
    }

    bool InteractRun::witnessAccepts(const Step& argStep, const Witness& argWitness) {
        // A planned step carries one of the plan evidence kinds. A composition restore keeps the legacy rule below.
        if (argStep.planned) {
            return evidenceAccepts(argStep, argWitness);
        }
        // The increase has to be the literal actor value, finite, and no larger than the step asked for.
        const char* actorValue = actorValueName(argStep.effect);
        if (!actorValue || argWitness.av != actorValue || !std::isfinite(argWitness.before) || !std::isfinite(argWitness.after)) {
            return false;
        }
        if (!(argWitness.after > argWitness.before)) {
            return false;
        }
        return argWitness.after - argWitness.before <= static_cast<double>(argStep.value) + WITNESS_SLACK;
    }

    std::optional<std::vector<InteractRun::Step>> InteractRun::parseSteps(const nlohmann::json& argSteps) {
        // The plan is checked on its own: count, order, known effects, finite magnitudes, living targets and earlier dependencies.
        if (!argSteps.is_array() || argSteps.empty() || argSteps.size() > MAX_STEPS) {
            return std::nullopt;
        }
        std::vector<Step> steps;
        steps.reserve(argSteps.size());
        for (std::size_t index = 0; index < argSteps.size(); ++index) {
            const auto& row = argSteps[index];
            // The run answer also echoes the plan step fields. Those are allowed and not used for a composition;
            // any other key rejects the plan.
            if (!row.is_object() || !row.contains("index") || !row.contains("effect") || !row.contains("value") || !row.contains("requires") ||
                !row.contains("alive")) {
                return std::nullopt;
            }
            static constexpr std::string_view KEYS[] = {"index", "effect", "value", "requires", "alive", "duration", "direction", "axis", "min", "max",
                "whole"};
            bool knownKeys = true;
            for (const auto& item : row.items()) {
                if (std::find(std::begin(KEYS), std::end(KEYS), std::string_view(item.key())) == std::end(KEYS)) {
                    knownKeys = false;
                }
            }
            if (!knownKeys) {
                return std::nullopt;
            }
            const auto stepIndex = rangedInt(row["index"], 0, MAX_STEPS - 1);
            const auto value = magnitude(row["value"]);
            if (!stepIndex || *stepIndex != static_cast<std::int64_t>(index) || !value || !row["effect"].is_string() || !row["alive"].is_boolean() ||
                !row["alive"].get<bool>() || !row["requires"].is_array()) {
                return std::nullopt;
            }
            const auto effect = row["effect"].get<std::string>();
            if (!effectSpec(effect)) {
                return std::nullopt;
            }
            Step step;
            step.index = static_cast<int>(*stepIndex);
            step.effect = effect;
            step.value = *value;
            step.alive = true;
            for (const auto& dependency : row["requires"]) {
                const auto earlier = rangedInt(dependency, 0, static_cast<std::int64_t>(index) - 1);
                if (!earlier || std::find(step.dependencies.begin(), step.dependencies.end(), static_cast<int>(*earlier)) != step.dependencies.end()) {
                    return std::nullopt;
                }
                step.dependencies.push_back(static_cast<int>(*earlier));
            }
            steps.push_back(std::move(step));
        }
        return steps;
    }

    std::optional<InteractRun::Catalog> InteractRun::parseCatalog(const nlohmann::json& argBody) {
        // rev_set identifies the list. One composition that fails its own checks is skipped.
        if (!argBody.is_object() || !argBody.contains("rev_set") || !argBody.contains("compositions") || !argBody["compositions"].is_array()) {
            return std::nullopt;
        }
        const auto revSet = revSetText(argBody["rev_set"]);
        if (!revSet) {
            return std::nullopt;
        }
        Catalog catalog;
        catalog.revSet = *revSet;
        for (const auto& row : argBody["compositions"]) {
            if (!exactKeys(row, {"id", "rev", "label", "target", "steps"}) || !row["id"].is_string() || !row["label"].is_string() ||
                !row["target"].is_string() || !row["steps"].is_array()) {
                continue;
            }
            const auto revision = rangedInt(row["rev"], 1, MAX_REVISION);
            const auto id = row["id"].get<std::string>();
            const auto label = row["label"].get<std::string>();
            if (!revision || !compositionIdOk(id) || !labelOk(label) || row["target"].get<std::string>() != "living" || row["steps"].empty() ||
                row["steps"].size() > MAX_STEPS) {
                continue;
            }
            ListedComposition composition;
            composition.id = id;
            composition.revision = static_cast<std::uint64_t>(*revision);
            composition.label = label;
            composition.target = "living";
            bool stepsOk = true;
            for (const auto& stepRow : row["steps"]) {
                if (!exactKeys(stepRow, {"effect", "value"}) || !stepRow["effect"].is_string()) {
                    stepsOk = false;
                    break;
                }
                const auto value = magnitude(stepRow["value"]);
                const auto effect = stepRow["effect"].get<std::string>();
                if (!value || !effectSpec(effect)) {
                    stepsOk = false;
                    break;
                }
                composition.steps.push_back(ListedStep{effect, *value});
            }
            if (stepsOk) {
                catalog.compositions.push_back(std::move(composition));
            }
        }
        return catalog;
    }

    std::optional<InteractRun::Admission> InteractRun::parseAdmission(const nlohmann::json& argBody) {
        // The run id and the steps are required. Extra envelope fields are ignored. A bad step rejects the run.
        if (!argBody.is_object() || !argBody.contains("run_id") || !argBody.contains("steps") || !argBody.contains("deadline_s") ||
            !argBody.contains("expires_at")) {
            return std::nullopt;
        }
        if (!argBody["run_id"].is_string() || !argBody["expires_at"].is_string()) {
            return std::nullopt;
        }
        const auto runId = argBody["run_id"].get<std::string>();
        const auto expiresAt = argBody["expires_at"].get<std::string>();
        const auto deadline = rangedInt(argBody["deadline_s"], DEADLINE_SECONDS, DEADLINE_SECONDS);
        const auto steps = parseSteps(argBody["steps"]);
        if (!Uuid::isValid(runId) || !deadline || !InteractRun::expiresAt(expiresAt) || !steps) {
            return std::nullopt;
        }
        return Admission{runId, expiresAt, *steps};
    }

    bool InteractRun::sameOffer(const std::vector<ListedStep>& argOffer, const std::vector<Step>& argPlan) {
        // The list row is the recipe the player chose. The plan may be scheduled only when it is that recipe.
        // Magnitudes compare exactly. Witness slack does not make a nearby amount the same.
        if (argOffer.empty() || argOffer.size() != argPlan.size() || argOffer.size() > static_cast<std::size_t>(MAX_STEPS)) {
            return false;
        }
        for (std::size_t index = 0; index < argOffer.size(); ++index) {
            if (argPlan[index].effect != argOffer[index].effect || argPlan[index].value != argOffer[index].value) {
                return false;
            }
        }
        return true;
    }

    nlohmann::json InteractRun::runRequest(const Binding& argBinding) {
        // target_rid is the target on the wire. The captured form id and handle stay on the binding and are not sent.
        return nlohmann::json{{"composition_id", argBinding.compositionId}, {"rev", argBinding.compositionRev},
            {"playthrough_id", argBinding.playthroughId}, {"session_id", argBinding.sessionId}, {"request_id", argBinding.requestId},
            {"target_rid", argBinding.targetRid}, {"target_kind", "living"}, {"effects_supported", supportedEffects()}};
    }

    const char* InteractRun::outcomeWire(Outcome argOutcome) {
        // Composition words only. succeeded belongs to a plugin handler and is not one of these.
        switch (argOutcome) {
            case Outcome::Applied:
                return "applied";
            case Outcome::Refused:
                return "refused";
            case Outcome::Failed:
                return "failed";
            case Outcome::Expired:
                return "expired";
            case Outcome::Skipped:
                return "skipped";
            case Outcome::Unknown:
                return "unknown";
        }
        return nullptr;
    }

    bool InteractRun::isPluginCompletion(const nlohmann::json& argObject) {
        // A player or dialogue completion carries source and no effect list. It is never posted as a composition receipt.
        if (!argObject.is_object() || !argObject.contains("source") || !argObject.contains("outcome") || argObject.contains("effect") ||
            argObject.contains("steps")) {
            return false;
        }
        if (!argObject["source"].is_string() || !argObject["outcome"].is_string()) {
            return false;
        }
        const auto source = argObject["source"].get<std::string>();
        return source == "plugin" || source == "native" || source == "plugin_reported";
    }

    InteractRun::Sequence::Sequence(std::vector<Step> argSteps) : plan(std::move(argSteps)), deadlines(plan.size()) {
        // A plan that is empty or longer than the limit is stored as empty so nothing runs.
        if (plan.empty() || plan.size() > MAX_STEPS) {
            plan.clear();
            deadlines.clear();
        }
    }

    bool InteractRun::Sequence::cap(std::chrono::steady_clock::time_point argCutoff) {
        // The first cutoff stays. Moving it later would extend the server expiry.
        if (absoluteCutoff) {
            return false;
        }
        absoluteCutoff = argCutoff;
        return true;
    }

    void InteractRun::Sequence::arm(std::chrono::steady_clock::time_point argDeadline) {
        // The first deadline stays. Extending it would give an uncertain step another chance.
        // The absolute cutoff is the latest instant a step may be given, even when argDeadline is a fresh 15 seconds.
        if (done.size() >= plan.size() || deadlines[done.size()]) {
            return;
        }
        auto deadline = argDeadline;
        if (absoluteCutoff && deadline > *absoluteCutoff) {
            deadline = *absoluteCutoff;
        }
        deadlines[done.size()] = deadline;
    }

    InteractRun::Sequence::Next InteractRun::Sequence::next(std::chrono::steady_clock::time_point argNow) const {
        // Skip before the deadline so an uncertain or unmet dependency is not executed and then expired.
        Next decision;
        if (done.size() >= plan.size()) {
            decision.action = Next::Action::Finished;
            return decision;
        }
        decision.index = static_cast<int>(done.size());
        if (earlierUncertain(done)) {
            decision.action = Next::Action::Skip;
            decision.reason = REASON_FOLLOWS_UNCERTAIN;
            return decision;
        }
        if (!dependenciesApplied(plan[done.size()], done)) {
            decision.action = Next::Action::Skip;
            decision.reason = REASON_DEPENDENCY;
            return decision;
        }
        // The shared cutoff wins over a per-step budget. A step is not executed after it.
        if (absoluteCutoff && argNow > *absoluteCutoff) {
            decision.action = Next::Action::Expire;
            decision.reason = REASON_DEADLINE;
            return decision;
        }
        if (deadlines[done.size()] && argNow > *deadlines[done.size()]) {
            decision.action = Next::Action::Expire;
            decision.reason = REASON_DEADLINE;
            return decision;
        }
        decision.action = Next::Action::Execute;
        return decision;
    }

    bool InteractRun::Sequence::settle(std::chrono::steady_clock::time_point argNow, const Next& argSeen, Outcome argOutcome, const char* argReason,
        std::optional<Witness> argObserved, const char* argSource) {
        // The seen decision has to still be the next step. A repeat, or a different action, records nothing.
        const auto expected = next(argNow);
        if (expected.action == Next::Action::Finished || expected.action != argSeen.action || expected.index != argSeen.index ||
            std::string_view(expected.reason ? expected.reason : "") != (argSeen.reason ? argSeen.reason : "")) {
            return false;
        }
        Record record;
        record.index = plan[done.size()].index;
        record.effect = plan[done.size()].effect;
        if (expected.action == Next::Action::Skip) {
            record.outcome = Outcome::Skipped;
            record.reason = expected.reason;
        } else if (expected.action == Next::Action::Expire) {
            record.outcome = Outcome::Expired;
            record.reason = REASON_DEADLINE;
        } else if (expected.action == Next::Action::Execute && plan[done.size()].plugin) {
            // A plugin action has no engine evidence and is never applied: the handler's success is unknown/plugin_succeeded.
            // Its own skipped (plugin_skipped) and the registry's timeout (expired/handler_timeout) are run results here.
            record.outcome = argOutcome;
            record.reason = argReason;
            record.source = argSource ? argSource : SOURCE_NATIVE;
            if (record.outcome == Outcome::Applied || !argReason) {
                record.outcome = Outcome::Unknown;
                record.reason = REASON_UNWITNESSED;
                record.source = SOURCE_NATIVE;
            }
        } else if (expected.action == Next::Action::Execute && argOutcome != Outcome::Skipped && argOutcome != Outcome::Expired) {
            record.outcome = argOutcome;
            record.reason = argReason;
            record.observed = std::move(argObserved);
            if (record.outcome == Outcome::Applied && (!record.observed || !witnessAccepts(plan[done.size()], *record.observed))) {
                // The restore already happened once. An unacceptable reading is uncertain and is not restored again.
                record.outcome = Outcome::Unknown;
                record.reason = REASON_UNWITNESSED;
                record.observed.reset();
            }
        } else {
            return false;
        }
        done.push_back(std::move(record));
        return true;
    }

    bool InteractRun::Sequence::complete() const {
        // Every accepted step has one record. An empty plan is not a finished run.
        return !plan.empty() && done.size() == plan.size();
    }

    bool InteractRun::Sequence::interrupt(std::chrono::steady_clock::time_point argNow) {
        // Closes the plan without a restore. Steps already recorded, including their witnesses, stay as they are.
        if (plan.empty()) {
            return false;
        }
        while (done.size() < plan.size()) {
            const auto decision = next(argNow);
            if (decision.action == Next::Action::Finished) {
                break;
            }
            const bool recorded = decision.action == Next::Action::Execute
                ? settle(argNow, decision, Outcome::Unknown, REASON_INTERRUPTED, std::nullopt)
                : settle(argNow, decision, decision.action == Next::Action::Expire ? Outcome::Expired : Outcome::Skipped, decision.reason, std::nullopt);
            if (!recorded) {
                return false;
            }
        }
        return complete();
    }

    std::optional<std::chrono::system_clock::time_point> InteractRun::expiresAt(std::string_view argText) {
        // Civil UTC to a system_clock instant. The server writes this exact second form and no fractions.
        if (argText.size() != 20 || argText[4] != '-' || argText[7] != '-' || argText[10] != 'T' || argText[13] != ':' || argText[16] != ':' ||
            argText[19] != 'Z') {
            return std::nullopt;
        }
        auto number = [](std::string_view argPart, int& argOut) {
            if (argPart.empty()) {
                return false;
            }
            int value = 0;
            for (const char character : argPart) {
                if (character < '0' || character > '9') {
                    return false;
                }
                value = value * 10 + (character - '0');
            }
            argOut = value;
            return true;
        };
        int year = 0;
        int month = 0;
        int day = 0;
        int hour = 0;
        int minute = 0;
        int second = 0;
        if (!number(argText.substr(0, 4), year) || !number(argText.substr(5, 2), month) || !number(argText.substr(8, 2), day) ||
            !number(argText.substr(11, 2), hour) || !number(argText.substr(14, 2), minute) || !number(argText.substr(17, 2), second)) {
            return std::nullopt;
        }
        if (year < 1970 || year > 9999 || month < 1 || month > 12 || hour > 23 || minute > 59 || second > 59) {
            return std::nullopt;
        }
        static constexpr int DAYS_IN_MONTH[] = {0, 31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31};
        const bool leap = (year % 4 == 0 && year % 100 != 0) || year % 400 == 0;
        const int daysInMonth = DAYS_IN_MONTH[month] + (month == 2 && leap ? 1 : 0);
        if (day < 1 || day > daysInMonth) {
            return std::nullopt;
        }
        const int shiftedYear = year - (month <= 2 ? 1 : 0);
        const int era = (shiftedYear >= 0 ? shiftedYear : shiftedYear - 399) / 400;
        const unsigned yearOfEra = static_cast<unsigned>(shiftedYear - era * 400);
        const unsigned dayOfYear = (153 * (static_cast<unsigned>(month) + (month > 2 ? -3 : 9)) + 2) / 5 + static_cast<unsigned>(day) - 1;
        const unsigned dayOfEra = yearOfEra * 365 + yearOfEra / 4 - yearOfEra / 100 + dayOfYear;
        const auto days = static_cast<std::int64_t>(era) * 146097 + static_cast<std::int64_t>(dayOfEra) - 719468;
        const auto seconds = days * 86400 + static_cast<std::int64_t>(hour) * 3600 + static_cast<std::int64_t>(minute) * 60 + second;
        // The time_point constructor converts seconds into native ticks. Reject a count that conversion cannot hold.
        static_assert(std::chrono::system_clock::period::num == 1, "system_clock seconds are an integer number of native ticks");
        constexpr auto maxSeconds = std::chrono::duration_cast<std::chrono::seconds>(std::chrono::system_clock::duration::max()).count();
        if (seconds < 0 || seconds > maxSeconds) {
            return std::nullopt;
        }
        return std::chrono::system_clock::time_point{std::chrono::seconds{seconds}};
    }

    InteractRun::CatalogDisposition InteractRun::classifyCatalog(const CatalogReport& argReport) {
        // Another generation's callback must not clear the fetch that a newer request stored, or be logged as its refusal.
        if (argReport.callbackGeneration == 0 || argReport.callbackGeneration != argReport.liveGeneration) {
            return CatalogDisposition::Ignore;
        }
        if (!argReport.success) {
            return argReport.fetchGeneration == argReport.callbackGeneration ? CatalogDisposition::Refuse : CatalogDisposition::Ignore;
        }
        // The list itself is proof for this connection. A token left at zero was cleared by a stale callback.
        if (argReport.fetchGeneration == argReport.callbackGeneration || argReport.fetchGeneration == 0) {
            return CatalogDisposition::Keep;
        }
        return CatalogDisposition::Ignore;
    }

    bool InteractRun::catalogIsCurrent(std::uint64_t argCatalogGeneration, std::uint64_t argLiveGeneration, bool argReady) {
        // The chooser reads this before begin(). Rows from the previous connection must not appear in between.
        return argReady && argCatalogGeneration != 0 && argCatalogGeneration == argLiveGeneration;
    }

    InteractRun::CatalogRepair InteractRun::catalogRepair(int argStatus, bool argWithdrawn, bool argOwnsLoad, bool argOwnsConnection,
        const nlohmann::json& argBody) {
        // The run was refused before any effect. Only these three catalog codes ask for the list again.
        if (argWithdrawn || argStatus != 409 || !argOwnsLoad || !argOwnsConnection || !argBody.is_object() || argBody.size() != 1 ||
            !argBody.contains("error") || !argBody["error"].is_string()) {
            return CatalogRepair::None;
        }
        const auto error = argBody["error"].get<std::string>();
        if (error == "stale_rev" || error == "unknown_composition" || error == "target_kind_mismatch") {
            return CatalogRepair::Refetch;
        }
        return CatalogRepair::None;
    }

    InteractRun::CatalogOpenRefresh InteractRun::refreshOnOpen(const CatalogOpen& argOpen) {
        // One posted fetch is enough. A later read waits for it instead of queuing another.
        if (!argOpen.offered || argOpen.liveGeneration == 0 || argOpen.fetchOutstanding) {
            return CatalogOpenRefresh::None;
        }
        return CatalogOpenRefresh::Refetch;
    }

    bool InteractRun::admissionCurrent(std::chrono::steady_clock::time_point argDeadline, std::chrono::steady_clock::time_point argNow) {
        // The instant of the deadline is still the open run. The next moment is too late to apply its effects.
        return argNow <= argDeadline;
    }

    std::optional<std::chrono::steady_clock::time_point> InteractRun::receiptDeadline(std::chrono::system_clock::time_point argExpiresAt,
        std::chrono::system_clock::time_point argWall, std::chrono::steady_clock::time_point argSteady, int argStepCount,
        std::optional<std::chrono::steady_clock::time_point> argRequestStarted) {
        // The plan length is part of the protocol budget. An empty or oversized plan is not given a window.
        if (argStepCount < 1 || argStepCount > MAX_STEPS) {
            return std::nullopt;
        }
        // The server expiry is already past. The admission is stale, so the wait is not extended.
        if (argExpiresAt < argWall) {
            return std::nullopt;
        }
        // Whole seconds, rounded down, and the leftover ticks. The horizon is added only when that sum cannot wrap.
        const auto expiresFloored = std::chrono::floor<std::chrono::seconds>(argExpiresAt);
        const auto wallFloored = std::chrono::floor<std::chrono::seconds>(argWall);
        const auto expiresWide = static_cast<std::int64_t>(expiresFloored.time_since_epoch().count());
        const auto wallWide = static_cast<std::int64_t>(wallFloored.time_since_epoch().count());
        const auto horizonWide = static_cast<std::int64_t>(EXPIRY_HORIZON.count());
        const auto expiresFraction = argExpiresAt - expiresFloored;
        const auto wallFraction = argWall - wallFloored;
        if (wallWide <= std::numeric_limits<std::int64_t>::max() - horizonWide &&
            (expiresWide > wallWide + horizonWide || (expiresWide == wallWide + horizonWide && expiresFraction > wallFraction))) {
            return std::nullopt;
        }
        // The gap is inside the admission horizon, so this difference fits in a steady-clock duration.
        // The stored wait then stops at the validated step count times the per-step TTL. The clock margin is not added to it.
        auto remaining = std::chrono::duration_cast<std::chrono::steady_clock::duration>(argExpiresAt - argWall);
        const auto budget = std::chrono::duration_cast<std::chrono::steady_clock::duration>(
            std::chrono::seconds{argStepCount * DEADLINE_SECONDS});
        // A start after this sample is not a request start. The budget is then measured from the sample itself.
        if (argRequestStarted && *argRequestStarted <= argSteady) {
            const auto elapsed = argSteady - *argRequestStarted;
            if (elapsed >= budget) {
                return std::nullopt;
            }
            const auto fromStart = budget - elapsed;
            if (remaining > fromStart) {
                remaining = fromStart;
            }
        } else if (remaining > budget) {
            remaining = budget;
        }
        return argSteady + remaining;
    }

    std::optional<std::chrono::steady_clock::time_point> InteractRun::executionCutoff(std::chrono::system_clock::time_point argExpiresAt,
        std::chrono::system_clock::time_point argWall, std::chrono::steady_clock::time_point argSteady, int argStepCount,
        std::optional<std::chrono::steady_clock::time_point> argRequestStarted) {
        // Effects stop one reserve before the receipt deadline. That deadline is already capped at the step budget.
        const auto deadline = receiptDeadline(argExpiresAt, argWall, argSteady, argStepCount, argRequestStarted);
        if (!deadline) {
            return std::nullopt;
        }
        const auto remaining = *deadline - argSteady;
        const auto reserve = std::chrono::duration_cast<std::chrono::steady_clock::duration>(RECEIPT_SUBMISSION_RESERVE);
        // The reserve stays for sealing and posting. An effect is not given that time, including at the expiry instant.
        if (remaining <= reserve) {
            return argSteady - std::chrono::steady_clock::duration{1};
        }
        return *deadline - reserve;
    }

    bool InteractRun::refundWithdrawnAttempt(const ReceiptReport& argReport) {
        // The post was withdrawn before it was written. Only the send that was counted can be given back.
        return argReport.withdrawn && argReport.currentSend && argReport.sameLoad;
    }

    InteractRun::WithdrawnReceiptAction InteractRun::replayWithdrawnReceipt(const WithdrawnReceipt& argReceipt) {
        // The body was not written. Another generation, or a run gate that has already caught the live gate,
        // may post that same body. Leaving the gate and generation unchanged is what stops a withdrawal loop.
        if (!argReceipt.sameLoad || !argReceipt.currentSend) {
            return WithdrawnReceiptAction::Keep;
        }
        if (argReceipt.generationMoved || (argReceipt.gateMoved && argReceipt.gateIsLive)) {
            return WithdrawnReceiptAction::Resend;
        }
        return WithdrawnReceiptAction::Keep;
    }

    std::optional<std::chrono::seconds> InteractRun::healthRecheckDelay(int argArmed) {
        // argArmed counts probes already queued for this sealed receipt. The next delay does not depend on
        // which connection generation those probes used.
        static_assert(sizeof(RECEIPT_HEALTH_RECHECK_DELAYS) / sizeof(RECEIPT_HEALTH_RECHECK_DELAYS[0]) == MAX_RECEIPT_HEALTH_RECHECKS);
        if (argArmed < 0 || argArmed >= MAX_RECEIPT_HEALTH_RECHECKS) {
            return std::nullopt;
        }
        return RECEIPT_HEALTH_RECHECK_DELAYS[argArmed];
    }

    bool InteractRun::healthRecheckFits(std::chrono::steady_clock::time_point argNow, std::chrono::seconds argDelay,
        std::chrono::steady_clock::time_point argDeadline) {
        // Landing on the deadline is too late. The receipt wait still owns that instant.
        if (argNow >= argDeadline) {
            return false;
        }
        return argDeadline - argNow > argDelay;
    }

    bool InteractRun::healthProbeMayReport(HealthProbeRole argRole, bool argReachable, std::uint64_t argProbeGeneration,
        std::uint64_t argLiveGeneration, bool argSocketOpen) {
        // A closed socket, or a probe that never named a generation, changes nothing.
        if (!argSocketOpen || argProbeGeneration == 0) {
            return false;
        }
        // The recovery probe's success is ordinary reachability. Another failure may already have moved
        // the generation; that success still means the server answered.
        if (argRole == HealthProbeRole::Reachable && argReachable) {
            return true;
        }
        return argProbeGeneration == argLiveGeneration;
    }

    bool InteractRun::healthProbeMayDisarm(HealthProbeRole argRole, std::uint64_t argProbeGeneration, std::uint64_t argLiveGeneration,
        bool argSocketOpen, HealthProbeRole argOwner, std::uint64_t argOwnerGeneration) {
        // The receipt probe leaves the down mark set. Its own callback, and a reachable callback that
        // happens to name the same generation, must not clear it.
        if (argRole != HealthProbeRole::Reachable || argOwner != HealthProbeRole::Reachable) {
            return false;
        }
        // One step past the probe is the failure this reachable probe just recorded.
        return argSocketOpen && argProbeGeneration != 0 && argOwnerGeneration == argProbeGeneration &&
            argLiveGeneration == argProbeGeneration + 1;
    }

    bool InteractRun::healthProbeMayReleaseReceipt(HealthProbeRole argRole, std::uint64_t argProbeGeneration,
        std::uint64_t argQueuedGeneration, bool argQueued) {
        // The queue mark belongs to the receipt probe that is still in flight. A reachable callback never holds it.
        return argRole == HealthProbeRole::Receipt && argQueued && argProbeGeneration != 0 && argProbeGeneration == argQueuedGeneration;
    }

    bool InteractRun::receiptProbeArmsRetry(bool argWithdrawn, bool argConnected, bool argReported, bool argOpenAndDown) {
        // A withdrawn probe was not written. Arming again would retry a request that never left.
        if (argWithdrawn) {
            return false;
        }
        // A transport failure leaves the down mark set. The receipt wait may spend one remaining delay.
        if (!argConnected) {
            return true;
        }
        // A success the handshake kept is recovered there. An ignored success retries only on an open socket
        // that is still down. A closed socket is not a retry.
        return !argReported && argOpenAndDown;
    }

    bool InteractRun::recheckRefusalRearms(bool argQueued, std::uint64_t argPublishedGeneration, std::uint64_t argLiveGeneration) {
        // The probe was queued, so its own callback owns the next delay. A refusal on the same generation
        // will not change by waiting. A generation that moved can take the next delay without spending the cap.
        return !argQueued && argPublishedGeneration != argLiveGeneration;
    }

    InteractRun::MissedRecovery InteractRun::missedRecovery(const MissedRecoveryFacts& argFacts) {
        // A probe already in flight owns the next delay. Another load, or a deadline that has passed, is not this wait.
        if (!argFacts.loadMatches || !argFacts.deadlineOpen || argFacts.probeInFlight) {
            return MissedRecovery::Leave;
        }
        // The body is already stored, so the existing receipt wait can take this failure now.
        if (argFacts.sealed) {
            return MissedRecovery::ArmNow;
        }
        // Recorded steps, or a restore still on the game thread, become one receipt. Keep this wake until that store.
        if (argFacts.partialWork) {
            return MissedRecovery::Remember;
        }
        return MissedRecovery::Leave;
    }

    InteractRun::DeferredRecovery InteractRun::deferredRecovery(const DeferredRecoveryFacts& argFacts) {
        // One remembered failure arms one recheck. The same sealed body is posted when the connection can take it.
        // A second call finds the wake already consumed, already armed, past the cap, or landing on the deadline.
        if (!argFacts.remembered || !argFacts.sealed || argFacts.compatible || argFacts.alreadyArmed || !argFacts.capOpen ||
            !argFacts.delayFits) {
            return DeferredRecovery::None;
        }
        return DeferredRecovery::Arm;
    }

    InteractRun::ReceiptDisposition InteractRun::classifyReceipt(const ReceiptReport& argReport) {
        // The server already recorded this receipt for the load that owns it. A newer send does not erase that.
        if (argReport.proven && argReport.sameLoad) {
            return ReceiptDisposition::Accept;
        }
        // A late refusal, a withdrawn stale send, or an answer after the load changed, must not clear the send that replaced it.
        if (!argReport.currentSend || !argReport.sameLoad) {
            return ReceiptDisposition::Ignore;
        }
        // The server expiry has passed. Retrying would not extend it, including after a transport failure.
        if (argReport.late) {
            return ReceiptDisposition::Terminal;
        }
        if (argReport.withdrawn) {
            return ReceiptDisposition::Hold;
        }
        // ApiClient treats proxy 502, 503 and 504 as the API being down, the same as no HTTP answer.
        if (argReport.status == 0 || argReport.status == 502 || argReport.status == 503 || argReport.status == 504) {
            return argReport.attempts < MAX_RECEIPT_ATTEMPTS ? ReceiptDisposition::Retry : ReceiptDisposition::Hold;
        }
        // HTTP 400 and 409 stop here, and so does every other answered status. Nothing is restored again.
        return ReceiptDisposition::Terminal;
    }

    InteractRun::RecoveryDecision InteractRun::recoveryDecision(const RecoveryTicket& argTicket, const RecoveryNow& argNow) {
        // The stored body is compared, not rewritten. A different load or a passed deadline forgets it.
        if (argTicket.loadEpoch == 0 || argTicket.playthroughId.empty() || argTicket.sessionId.empty() || !argTicket.body.is_object()) {
            return RecoveryDecision::Clear;
        }
        const auto playthrough = argTicket.body.find("playthrough_id");
        const auto session = argTicket.body.find("session_id");
        const auto steps = argTicket.body.find("steps");
        if (playthrough == argTicket.body.end() || session == argTicket.body.end() || steps == argTicket.body.end() || !playthrough->is_string() ||
            !session->is_string() || !steps->is_array() || (steps->empty() && !argTicket.allowEmpty)) {
            return RecoveryDecision::Clear;
        }
        if (playthrough->get<std::string>() != argTicket.playthroughId || session->get<std::string>() != argTicket.sessionId) {
            return RecoveryDecision::Clear;
        }
        if (!argTicket.body.contains("run_id") || !argTicket.body.contains("request_id") || !argTicket.body.contains("target_rid")) {
            return RecoveryDecision::Clear;
        }
        const auto deadline = expiresAt(argTicket.expiresAt);
        if (!deadline || argNow.now > *deadline || argNow.loadEpoch != argTicket.loadEpoch || argNow.playthroughId != argTicket.playthroughId ||
            argNow.sessionId != argTicket.sessionId) {
            return RecoveryDecision::Clear;
        }
        return argNow.compatible ? RecoveryDecision::Resend : RecoveryDecision::Hold;
    }

    std::optional<nlohmann::json> InteractRun::receiptObject(const Binding& argBinding, std::string_view argRunId, const std::vector<Step>& argSteps,
        const std::vector<Record>& argRecords) {
        // Builds one receipt. A row that does not match the rules is refused instead of posted with a guessed field.
        if (!Uuid::isValid(argRunId) || !sameBinding(argBinding, argBinding) || !recordsMatchPlan(argSteps, argRecords)) {
            return std::nullopt;
        }
        nlohmann::json steps = nlohmann::json::array();
        for (const auto& record : argRecords) {
            const char* outcome = outcomeWire(record.outcome);
            if (!outcome) {
                return std::nullopt;
            }
            nlohmann::json row = {{"index", record.index}, {"effect", record.effect}, {"outcome", outcome}};
            if (argSteps[static_cast<std::size_t>(record.index)].plugin) {
                // A plugin action: no evidence, the reporter labelled. A skipped or expired row was never dispatched.
                if (record.reason) {
                    row["reason"] = record.reason;
                }
                if (record.source) {
                    row["source"] = record.source;
                }
            } else if (record.outcome == Outcome::Applied && !record.observed->kind.empty()) {
                row["observed"] = evidenceObject(*record.observed);
            } else if (record.outcome == Outcome::Applied) {
                row["observed"] = {{"av", record.observed->av}, {"before", record.observed->before}, {"after", record.observed->after}};
            } else {
                row["reason"] = record.reason;
            }
            steps.push_back(std::move(row));
        }
        return nlohmann::json{{"run_id", argRunId}, {"request_id", argBinding.requestId}, {"session_id", argBinding.sessionId},
            {"playthrough_id", argBinding.playthroughId}, {"target_rid", argBinding.targetRid}, {"steps", std::move(steps)}};
    }

    // ---- Free-text plan ----

    namespace {
        constexpr const char* FAMILIES[InteractRun::FAMILY_COUNT] = {"poison", "burning", "paralysis", "calm", "fear", "frenzy", "frost", "shock",
            "drain_stamina", "drain_magicka", "slow", "haste", "weaken_armor", "fortify_armor", "weaken_weapon", "fortify_weapon", "absorb_health",
            "absorb_stamina", "absorb_magicka", "ethereal", "soul_trap", "reanimate", "turn_undead", "banish"};

        constexpr std::uint8_t LIVING = InteractRun::TARGET_LIVING;
        constexpr std::uint8_t DEAD = InteractRun::TARGET_DEAD;
        constexpr std::uint8_t OBJECT = InteractRun::TARGET_OBJECT;
        constexpr std::uint8_t SELF = InteractRun::TARGET_SELF;
        constexpr std::uint8_t ANY = LIVING | DEAD | OBJECT | SELF;

        using E = InteractRun::Evidence;
        using N = InteractRun::Needs;

        // Every effect this build can execute and witness. Bounds are not here: they come with each step.
        std::vector<InteractRun::PlanEffect> buildPlanEffects() {
            std::vector<InteractRun::PlanEffect> rows = {
                {"heal", E::ActorValue, N::None, LIVING | SELF, false, false, -1},
                {"restore_stamina", E::ActorValue, N::None, LIVING | SELF, false, false, -1},
                {"restore_magicka", E::ActorValue, N::None, LIVING | SELF, false, false, -1},
                {"injure", E::ActorValue, N::None, LIVING, false, true, -1},
                {"kill", E::State, N::None, LIVING, false, true, -1},
                {"disable", E::State, N::None, LIVING | DEAD | OBJECT, false, false, -1},
                {"lock", E::State, N::None, OBJECT, false, false, -1},
                {"unlock", E::State, N::None, OBJECT, false, false, -1},
                {"open", E::State, N::None, OBJECT, false, false, -1},
                {"close", E::State, N::None, OBJECT, false, false, -1},
                {"activate", E::State, N::None, OBJECT, false, false, -1},
                {"observe", E::None, N::None, ANY, false, false, -1},
                {"combat", E::State, N::None, LIVING, false, true, -1},
                {"stagger", E::State, N::None, LIVING, false, true, -1},
                {"destroy", E::State, N::None, OBJECT, false, false, -1},
                {"resize", E::State, N::None, LIVING | DEAD | OBJECT | SELF, false, false, -1},
                {"extinguish", E::State, N::None, LIVING | SELF | OBJECT, false, false, -1},
                {"neutralize_poison", E::State, N::None, LIVING | SELF, false, false, -1},
                {"release_paralysis", E::State, N::None, LIVING | SELF, false, false, -1},
                {"dispel", E::State, N::None, LIVING | SELF, false, false, -1},
                {"disarm", E::State, N::None, LIVING, false, true, -1},
                {"unequip", E::State, N::None, LIVING | DEAD, false, false, -1},
                {"give", E::Inventory, N::Item, LIVING | DEAD, false, false, -1},
                {"store", E::Inventory, N::Item, OBJECT, false, false, -1},
                {"consume", E::Inventory, N::Item, LIVING | SELF, false, false, -1},
                {"equip", E::Inventory, N::Item, LIVING | SELF, false, false, -1},
                {"magic", E::Inventory, N::Magic, ANY, false, false, -1},
                {"drop", E::Inventory, N::Item, ANY, false, false, -1},
                {"place", E::Inventory, N::Item, LIVING | DEAD | OBJECT, false, false, -1},
                {"pickup", E::Inventory, N::None, OBJECT, false, false, -1},
                {"consume_world", E::Inventory, N::None, OBJECT, false, false, -1},
                {"push", E::Position, N::None, LIVING | DEAD | OBJECT, false, true, -1},
                {"directional_throw", E::Position, N::None, DEAD | OBJECT, false, false, -1},
                {"move", E::Position, N::None, OBJECT, false, false, -1},
                {"rotate", E::Position, N::None, OBJECT, false, false, -1},
                {"burning_visual", E::Visual, N::None, ANY, false, false, -1},
                {"frost_visual", E::Visual, N::None, ANY, false, false, -1},
                {"shock_visual", E::Visual, N::None, ANY, false, false, -1},
                {"impact_burst", E::Visual, N::None, ANY, false, false, -1},
                {"cast_selected_magic", E::ActiveEffect, N::Magic, ANY, false, false, -1},
            };
            // The timed families. Beneficial ones may target the player; the harmful ones raise the alarm on a living actor.
            for (int index = 0; index < InteractRun::FAMILY_COUNT; ++index) {
                const std::string_view name = FAMILIES[index];
                InteractRun::PlanEffect row{FAMILIES[index], E::ActiveEffect, N::None, LIVING | SELF, true, true, index};
                if (name == "calm" || name == "haste" || name == "fortify_armor" || name == "fortify_weapon" || name == "ethereal") {
                    row.hostile = false;
                }
                if (name == "absorb_health" || name == "absorb_stamina" || name == "absorb_magicka" || name == "soul_trap" || name == "turn_undead") {
                    row.targets = LIVING;
                }
                if (name == "reanimate") {
                    row.evidence = E::State;
                    row.targets = DEAD;
                    row.hostile = false;
                }
                if (name == "banish") {
                    row.evidence = E::State;
                    row.targets = LIVING;
                    row.timed = false;
                }
                rows.push_back(row);
            }
            return rows;
        }

        // The state fields argEffect may report, in order of preference.
        std::vector<std::string_view> stateFields(std::string_view argEffect) {
            if (argEffect == "kill") {
                return {"dead"};
            }
            if (argEffect == "disable") {
                return {"disabled"};
            }
            if (argEffect == "lock" || argEffect == "unlock") {
                return {"locked"};
            }
            if (argEffect == "open" || argEffect == "close") {
                return {"open"};
            }
            if (argEffect == "activate") {
                return {"open", "locked", "disabled", "has_effect"};
            }
            if (argEffect == "combat") {
                return {"in_combat"};
            }
            if (argEffect == "stagger") {
                return {"staggered"};
            }
            if (argEffect == "destroy") {
                // An object without authored destruction data is removed by a native disable, as old CHIM did.
                return {"destruction_stage", "disabled"};
            }
            if (argEffect == "resize") {
                return {"scale"};
            }
            if (argEffect == "extinguish") {
                return {"has_effect", "disabled"};
            }
            if (argEffect == "neutralize_poison" || argEffect == "release_paralysis" || argEffect == "dispel") {
                return {"has_effect"};
            }
            if (argEffect == "disarm" || argEffect == "unequip") {
                return {"equipped"};
            }
            if (argEffect == "reanimate") {
                return {"commanded", "dead"};
            }
            if (argEffect == "banish") {
                return {"deleted", "disabled"};
            }
            return {};
        }

        // True when a boolean state field went the way argEffect asks.
        bool stateDirection(std::string_view argEffect, std::string_view argField, double argBefore, double argAfter) {
            const bool before = argBefore != 0.0;
            const bool after = argAfter != 0.0;
            // Activating may leave the reference as it was; the field only has to be readable.
            if (argEffect == "activate") {
                return true;
            }
            if (argEffect == "reanimate" && argField == "dead") {
                return before && !after;
            }
            if (argField == "has_effect" || argField == "equipped") {
                return before && !after;
            }
            if (argField == "locked") {
                if (argEffect == "unlock") {
                    return before && !after;
                }
                if (argEffect == "lock") {
                    return !before && after;
                }
                return before != after;
            }
            if (argField == "open") {
                if (argEffect == "close") {
                    return before && !after;
                }
                if (argEffect == "open") {
                    return !before && after;
                }
                return before != after;
            }
            return !before && after;
        }

        // Eight uppercase hexadecimal digits.
        bool ridText(std::string_view argText) {
            return hexRid(argText);
        }

        // A JSON number that is a finite double, or nothing.
        std::optional<double> finiteNumber(const nlohmann::json& argValue) {
            if (!argValue.is_number()) {
                return std::nullopt;
            }
            const double value = argValue.get<double>();
            if (!std::isfinite(value)) {
                return std::nullopt;
            }
            return value;
        }

        bool oneOf(std::string_view argText, std::initializer_list<std::string_view> argAllowed) {
            return std::find(argAllowed.begin(), argAllowed.end(), argText) != argAllowed.end();
        }
    }

    const char* InteractRun::familyName(int argFamily) {
        if (argFamily < 0 || argFamily >= FAMILY_COUNT) {
            return nullptr;
        }
        return FAMILIES[argFamily];
    }

    const std::vector<InteractRun::PlanEffect>& InteractRun::planEffects() {
        // Built once. The rows never change while the process runs.
        static const std::vector<PlanEffect> rows = buildPlanEffects();
        return rows;
    }

    const InteractRun::PlanEffect* InteractRun::planEffect(std::string_view argEffect) {
        for (const auto& row : planEffects()) {
            if (argEffect == row.name) {
                return &row;
            }
        }
        return nullptr;
    }

    const char* InteractRun::evidenceWire(Evidence argEvidence) {
        switch (argEvidence) {
            case Evidence::ActorValue:
                return "actor_value";
            case Evidence::ActiveEffect:
                return "active_effect";
            case Evidence::State:
                return "state";
            case Evidence::Inventory:
                return "inventory";
            case Evidence::Position:
                return "position";
            case Evidence::Visual:
                return "visual";
            case Evidence::None:
                return "none";
        }
        return nullptr;
    }

    const char* InteractRun::targetKindWire(std::uint8_t argTargetBit) {
        switch (argTargetBit) {
            case TARGET_LIVING:
                return "living";
            case TARGET_DEAD:
                return "dead";
            case TARGET_OBJECT:
                return "object";
            case TARGET_SELF:
                return "self";
            default:
                return nullptr;
        }
    }

    bool InteractRun::planCapabilityOn(const nlohmann::json& argCapabilities) {
        // The same literal-true rule as interact_compositions.
        if (!argCapabilities.is_object()) {
            return false;
        }
        const auto found = argCapabilities.find(PLAN_CAPABILITY);
        return found != argCapabilities.end() && found->is_boolean() && found->get<bool>();
    }

    std::optional<InteractRun::PlanConfig> InteractRun::parseConfig(const nlohmann::json& argBody) {
        // Every field is required. The type word is checked when present; a range outside the contract refuses the answer.
        if (!argBody.is_object()) {
            return std::nullopt;
        }
        if (argBody.contains("type") && (!argBody["type"].is_string() || argBody["type"].get<std::string>() != "interact.config")) {
            return std::nullopt;
        }
        for (const char* key : {"enabled", "freetext", "npc_reaction"}) {
            if (!argBody.contains(key) || !argBody[key].is_boolean()) {
                return std::nullopt;
            }
        }
        const auto maxRange = argBody.contains("max_range") ? rangedInt(argBody["max_range"], 0, 8192) : std::nullopt;
        const auto maxSteps = argBody.contains("max_steps") ? rangedInt(argBody["max_steps"], 1, MAX_STEPS) : std::nullopt;
        if (!maxRange || !maxSteps) {
            return std::nullopt;
        }
        PlanConfig config;
        config.enabled = argBody["enabled"].get<bool>();
        config.freetext = argBody["freetext"].get<bool>();
        config.npcReaction = argBody["npc_reaction"].get<bool>();
        config.maxRange = static_cast<int>(*maxRange);
        config.maxSteps = static_cast<int>(*maxSteps);
        return config;
    }

    std::optional<InteractRun::PlanAdmission> InteractRun::parsePlanAdmission(const nlohmann::json& argBody, std::uint8_t argTargetBit,
        bool argHaveItem, bool argHaveMagic, const std::vector<PluginAction>& argPluginActions) {
        // The envelope and each step's shape are strict. A step this client will not run keeps its row with a reason.
        if (!argBody.is_object() || !argBody.contains("run_id") || !argBody.contains("steps") || !argBody.contains("deadline_s") ||
            !argBody.contains("expires_at") || !argBody["run_id"].is_string() || !argBody["expires_at"].is_string() || !argBody["steps"].is_array()) {
            return std::nullopt;
        }
        if (argBody.contains("type") && (!argBody["type"].is_string() || argBody["type"].get<std::string>() != "interact.plan_run")) {
            return std::nullopt;
        }
        PlanAdmission admission;
        if (argBody.contains("status")) {
            if (!argBody["status"].is_string()) {
                return std::nullopt;
            }
            admission.status = argBody["status"].get<std::string>();
            if (admission.status != "created" && admission.status != "duplicate") {
                return std::nullopt;
            }
        }
        admission.runId = argBody["run_id"].get<std::string>();
        admission.expiresAt = argBody["expires_at"].get<std::string>();
        if (!Uuid::isValid(admission.runId) || !rangedInt(argBody["deadline_s"], DEADLINE_SECONDS, DEADLINE_SECONDS) ||
            !expiresAt(admission.expiresAt)) {
            return std::nullopt;
        }
        if (argBody.contains("failure_narration") && argBody["failure_narration"].is_string()) {
            admission.failureNarration = argBody["failure_narration"].get<std::string>();
            if (admission.failureNarration.size() > MAX_FAILURE_NARRATION_BYTES) {
                admission.failureNarration.resize(MAX_FAILURE_NARRATION_BYTES);
            }
        }
        const auto& rows = argBody["steps"];
        if (rows.size() > static_cast<std::size_t>(MAX_STEPS)) {
            return std::nullopt;
        }
        // At most one world pickup, one inventory transfer and one selected-magic cast per plan, as old CHIM ran them.
        int pickups = 0;
        int inventoryOps = 0;
        int casts = 0;
        for (std::size_t index = 0; index < rows.size(); ++index) {
            const auto& row = rows[index];
            if (!row.is_object() || !row.contains("index") || !row.contains("effect") || !row.contains("value") || !row.contains("requires") ||
                !row.contains("alive") || !row["effect"].is_string() || !row["alive"].is_boolean() || !row["requires"].is_array()) {
                return std::nullopt;
            }
            const auto stepIndex = rangedInt(row["index"], 0, MAX_STEPS - 1);
            const auto value = finiteNumber(row["value"]);
            if (!stepIndex || *stepIndex != static_cast<std::int64_t>(index) || !value) {
                return std::nullopt;
            }
            Step step;
            step.planned = true;
            step.index = static_cast<int>(index);
            step.effect = row["effect"].get<std::string>();
            step.value = *value;
            step.alive = row["alive"].get<bool>();
            for (const auto& dependency : row["requires"]) {
                const auto earlier = rangedInt(dependency, 0, static_cast<std::int64_t>(index) - 1);
                if (!earlier || std::find(step.dependencies.begin(), step.dependencies.end(), static_cast<int>(*earlier)) != step.dependencies.end()) {
                    return std::nullopt;
                }
                step.dependencies.push_back(static_cast<int>(*earlier));
            }
            // Optional fields. A wrong type is a broken row, not a bound the server chose.
            if (row.contains("duration")) {
                const auto duration = rangedInt(row["duration"], 0, MAX_PLAN_DURATION);
                if (!duration) {
                    step.rejected = REASON_OUT_OF_BOUNDS;
                } else {
                    step.duration = static_cast<int>(*duration);
                }
            }
            if (row.contains("direction")) {
                if (!row["direction"].is_string()) {
                    return std::nullopt;
                }
                step.direction = row["direction"].get<std::string>();
                if (!oneOf(step.direction, {"", "toward", "away", "up", "left", "right", "forward", "back", "down"})) {
                    step.rejected = REASON_OUT_OF_BOUNDS;
                }
            }
            if (row.contains("axis")) {
                if (!row["axis"].is_string()) {
                    return std::nullopt;
                }
                step.axis = row["axis"].get<std::string>();
                if (!oneOf(step.axis, {"", "x", "y", "z"})) {
                    step.rejected = REASON_OUT_OF_BOUNDS;
                }
            }
            const auto minValue = row.contains("min") ? finiteNumber(row["min"]) : std::nullopt;
            const auto maxValue = row.contains("max") ? finiteNumber(row["max"]) : std::nullopt;
            if (row.contains("whole") && !row["whole"].is_boolean()) {
                return std::nullopt;
            }
            step.whole = row.contains("whole") && row["whole"].get<bool>();
            const auto* effect = planEffect(step.effect);
            if (!effect && pluginActionId(step.effect)) {
                // A plugin action: only an id this request offered, inside that descriptor's own bounds.
                step.plugin = true;
                const auto offered = std::find_if(argPluginActions.begin(), argPluginActions.end(), [&](const PluginAction& argPluginAction) {
                    return argPluginAction.id == step.effect;
                });
                if (row.contains("plugin_rev")) {
                    const auto revision = rangedInt(row["plugin_rev"], 1, 2147483647);
                    if (!revision) {
                        return std::nullopt;
                    }
                    step.pluginRev = *revision;
                }
                if (offered == argPluginActions.end()) {
                    step.rejected = REASON_UNSUPPORTED;
                } else if (step.pluginRev == 0 || static_cast<std::uint64_t>(step.pluginRev) != offered->revision) {
                    // Planned against another registration of this id (or none): refused, never dispatched.
                    step.rejected = REASON_REGISTRATION_CHANGED;
                } else {
                    step.minValue = offered->minValue;
                    step.maxValue = offered->maxValue;
                    step.whole = offered->whole;
                    if (!step.rejected && (step.value < step.minValue || step.value > step.maxValue || (step.whole && std::floor(step.value) != step.value))) {
                        step.rejected = REASON_OUT_OF_BOUNDS;
                    }
                    if (!step.rejected && (offered->targets & argTargetBit) == 0) {
                        step.rejected = REASON_WRONG_TARGET;
                    }
                    if (!step.rejected && offered->item == "required" && !argHaveItem) {
                        step.rejected = REASON_NO_ITEM;
                    }
                    if (!step.rejected && offered->item == "forbidden" && argHaveItem) {
                        step.rejected = REASON_WRONG_TARGET;
                    }
                }
            } else if (!effect) {
                step.rejected = REASON_UNSUPPORTED;
            } else if (!minValue || !maxValue || *minValue > *maxValue) {
                // The client keeps no bounds of its own, so a step without the server's bounds is not run.
                step.rejected = REASON_UNBOUNDED;
            } else {
                step.minValue = *minValue;
                step.maxValue = *maxValue;
                if (!step.rejected && (step.value < step.minValue || step.value > step.maxValue || (step.whole && std::floor(step.value) != step.value))) {
                    step.rejected = REASON_OUT_OF_BOUNDS;
                }
                if (!step.rejected && (effect->targets & argTargetBit) == 0) {
                    step.rejected = REASON_WRONG_TARGET;
                }
                if (!step.rejected && effect->needs == Needs::Item && !argHaveItem) {
                    step.rejected = REASON_NO_ITEM;
                }
                if (!step.rejected && effect->needs == Needs::Magic && !argHaveMagic) {
                    step.rejected = REASON_NO_MAGIC;
                }
                if (!step.rejected && step.effect == "rotate" && step.axis.empty()) {
                    step.rejected = REASON_OUT_OF_BOUNDS;
                }
                if (!step.rejected && (step.effect == "move" || step.effect == "directional_throw") && step.direction.empty()) {
                    step.rejected = REASON_OUT_OF_BOUNDS;
                }
                if (!step.rejected) {
                    const bool pickup = step.effect == "pickup" || step.effect == "consume_world";
                    const bool inventory = effect->evidence == Evidence::Inventory && !pickup;
                    const bool cast = step.effect == "cast_selected_magic";
                    if ((pickup && pickups > 0) || (inventory && inventoryOps > 0) || (cast && casts > 0)) {
                        step.rejected = REASON_ALREADY_DONE;
                    } else {
                        pickups += pickup ? 1 : 0;
                        inventoryOps += inventory ? 1 : 0;
                        casts += cast ? 1 : 0;
                    }
                }
            }
            admission.steps.push_back(std::move(step));
        }
        return admission;
    }

    bool InteractRun::evidenceAccepts(const Step& argStep, const Witness& argWitness) {
        // The kind is the effect's kind. Every number is finite, and the change goes the way the effect asks.
        const auto* effect = planEffect(argStep.effect);
        if (!effect || argStep.rejected) {
            return false;
        }
        const char* kind = evidenceWire(effect->evidence);
        if (!kind || argWitness.kind != kind || !std::isfinite(argWitness.before) || !std::isfinite(argWitness.after) ||
            !std::isfinite(argWitness.duration) || !std::isfinite(argWitness.distance) || !std::isfinite(argWitness.angle)) {
            return false;
        }
        switch (effect->evidence) {
            case Evidence::ActorValue: {
                if (argStep.effect == "injure") {
                    return argWitness.av == "health" && argWitness.after < argWitness.before;
                }
                const char* actorValue = actorValueName(argStep.effect);
                return actorValue && argWitness.av == actorValue && argWitness.after > argWitness.before &&
                    argWitness.after - argWitness.before <= argStep.value + WITNESS_SLACK;
            }
            case Evidence::ActiveEffect: {
                // The family is the effect name, for cast_selected_magic as well.
                if (argWitness.field != argStep.effect || argWitness.duration < 0.0) {
                    return false;
                }
                // A timed family whose duration was set reports that exact duration. Half a second covers float storage.
                return argStep.duration <= 0 || std::abs(argWitness.duration - static_cast<double>(argStep.duration)) <= 0.5;
            }
            case Evidence::State: {
                const auto fields = stateFields(argStep.effect);
                if (std::find(fields.begin(), fields.end(), std::string_view(argWitness.field)) == fields.end()) {
                    return false;
                }
                if (argWitness.field == "destruction_stage") {
                    return !argWitness.boolean && argWitness.after > argWitness.before;
                }
                if (argWitness.field == "scale") {
                    return argWitness.after != argWitness.before && std::abs(argWitness.after - argStep.value) <= 0.02;
                }
                return argWitness.boolean && stateDirection(argStep.effect, argWitness.field, argWitness.before, argWitness.after);
            }
            case Evidence::Inventory: {
                if (!ridText(argWitness.field) || argWitness.before < 0.0 || argWitness.after < 0.0 || std::floor(argWitness.before) != argWitness.before ||
                    std::floor(argWitness.after) != argWitness.after) {
                    return false;
                }
                const double gained = argWitness.after - argWitness.before;
                const double count = std::floor(argStep.value);
                if (argStep.effect == "give" || argStep.effect == "store") {
                    return argWitness.owner == "target" && count >= 1.0 && gained == count;
                }
                if (argStep.effect == "equip") {
                    return (argWitness.owner == "target" || argWitness.owner == "player") && std::abs(gained) <= 1.0;
                }
                if (argStep.effect == "consume") {
                    return (argWitness.owner == "target" || argWitness.owner == "player") && gained == -1.0;
                }
                if (argStep.effect == "magic") {
                    return argWitness.owner == "player" && gained == -1.0;
                }
                if (argStep.effect == "drop" || argStep.effect == "place") {
                    return argWitness.owner == "world" && count >= 1.0 && gained == count;
                }
                if (argStep.effect == "pickup") {
                    return argWitness.owner == "player" && gained == 1.0;
                }
                if (argStep.effect == "consume_world") {
                    return argWitness.owner == "world" && argWitness.before == 1.0 && argWitness.after == 0.0;
                }
                return false;
            }
            case Evidence::Position:
                if (argWitness.distance < 0.0) {
                    return false;
                }
                if (argStep.effect == "rotate") {
                    return std::abs(argWitness.angle) > 0.5;
                }
                return argWitness.distance > 1.0;
            case Evidence::Visual:
            case Evidence::None:
                return true;
        }
        return false;
    }

    std::optional<nlohmann::json> InteractRun::emptyPlanReceipt(const Binding& argBinding, std::string_view argRunId) {
        // Only a free-text run may post no rows. The binding is checked as for any receipt.
        if (!Uuid::isValid(argRunId) || !sameBinding(argBinding, argBinding) || argBinding.compositionId != PLAN_COMPOSITION_ID) {
            return std::nullopt;
        }
        return nlohmann::json{{"run_id", argRunId}, {"request_id", argBinding.requestId}, {"session_id", argBinding.sessionId},
            {"playthrough_id", argBinding.playthroughId}, {"target_rid", argBinding.targetRid}, {"steps", nlohmann::json::array()}};
    }

    // ---- Plugin actions inside a plan ----

    bool InteractRun::pluginActionId(std::string_view argEffect) {
        // chim's ID_PATTERN: ([a-z][a-z0-9_]{0,30}):([a-z][a-z0-9_]{0,30}), the namespaces chim and recipe reserved.
        const auto colon = argEffect.find(':');
        if (colon == std::string_view::npos) {
            return false;
        }
        const auto part = [](std::string_view argPart) {
            if (argPart.empty() || argPart.size() > 31 || argPart.front() < 'a' || argPart.front() > 'z') {
                return false;
            }
            return std::all_of(argPart.begin(), argPart.end(), [](unsigned char argCharacter) {
                return argCharacter == '_' || (argCharacter >= 'a' && argCharacter <= 'z') || (argCharacter >= '0' && argCharacter <= '9');
            });
        };
        const auto space = argEffect.substr(0, colon);
        const auto action = argEffect.substr(colon + 1);
        return part(space) && part(action) && space != "chim" && space != "recipe";
    }

    bool InteractRun::pluginSucceeded(const Record& argRecord) {
        return argRecord.outcome == Outcome::Unknown && argRecord.reason && std::string_view(argRecord.reason) == REASON_PLUGIN_SUCCEEDED;
    }

    nlohmann::json InteractRun::pluginsJson(const std::vector<PluginAction>& argPluginActions) {
        // chim's descriptor shape. A descriptor it would drop is not sent, so a bad registration cannot cost the others.
        nlohmann::json list = nlohmann::json::array();
        for (const auto& pluginAction : argPluginActions) {
            if (list.size() >= MAX_PLUGIN_ACTIONS) {
                break;
            }
            const bool description = !pluginAction.description.empty() && pluginAction.description.size() <= MAX_PLUGIN_ACTION_DESCRIPTION_BYTES &&
                std::none_of(pluginAction.description.begin(), pluginAction.description.end(), [](unsigned char argCharacter) {
                    return argCharacter < 0x20 || argCharacter == 0x7F;
                });
            const bool bounds = std::isfinite(pluginAction.minValue) && std::isfinite(pluginAction.maxValue) && pluginAction.minValue <= pluginAction.maxValue &&
                std::abs(pluginAction.minValue) <= 1000000.0 && std::abs(pluginAction.maxValue) <= 1000000.0 &&
                (!pluginAction.whole || std::ceil(pluginAction.minValue) <= std::floor(pluginAction.maxValue));
            if (!pluginActionId(pluginAction.id) || !description || !bounds || (pluginAction.targets & (TARGET_LIVING | TARGET_DEAD | TARGET_OBJECT)) == 0 ||
                !oneOf(pluginAction.item, {"optional", "required", "forbidden"}) || pluginAction.revision < 1 || pluginAction.revision > 2147483647ull) {
                continue;
            }
            nlohmann::json targets = nlohmann::json::array();
            if ((pluginAction.targets & TARGET_LIVING) != 0) {
                targets.push_back("living");
            }
            if ((pluginAction.targets & TARGET_DEAD) != 0) {
                targets.push_back("dead");
            }
            if ((pluginAction.targets & TARGET_OBJECT) != 0) {
                targets.push_back("object");
            }
            list.push_back({{"id", pluginAction.id}, {"description", pluginAction.description}, {"targets", std::move(targets)}, {"item", pluginAction.item},
                {"min", wireNumber(pluginAction.minValue)}, {"max", wireNumber(pluginAction.maxValue)}, {"whole", pluginAction.whole},
                {"rev", static_cast<std::int64_t>(pluginAction.revision)}});
        }
        return list;
    }

    InteractRun::PluginStepResult InteractRun::pluginStepResult(std::string_view argOutcome, bool argNative, bool argTimedOut) {
        // chim's plugin labels. A plugin_* reason is the handler's word; the rest are the registry's native closes.
        PluginStepResult result;
        if (argNative) {
            result.source = SOURCE_NATIVE;
            if (argTimedOut) {
                result.outcome = Outcome::Expired;
                result.reason = REASON_HANDLER_TIMEOUT;
            } else if (argOutcome == "failed" || argOutcome == "skipped") {
                // The event could not be sent, or the handler went away before it was.
                result.outcome = argOutcome == "failed" ? Outcome::Failed : Outcome::Refused;
                result.reason = REASON_HANDLER_UNAVAILABLE;
            } else {
                result.outcome = Outcome::Unknown;
                result.reason = REASON_UNWITNESSED;
            }
            return result;
        }
        result.source = SOURCE_PLUGIN_REPORTED;
        if (argOutcome == "succeeded") {
            result.outcome = Outcome::Unknown;
            result.reason = REASON_PLUGIN_SUCCEEDED;
        } else if (argOutcome == "failed") {
            result.outcome = Outcome::Failed;
            result.reason = REASON_PLUGIN_FAILED;
        } else if (argOutcome == "skipped") {
            result.outcome = Outcome::Skipped;
            result.reason = REASON_PLUGIN_SKIPPED;
        } else {
            result.outcome = Outcome::Unknown;
            result.reason = REASON_PLUGIN_UNKNOWN;
        }
        return result;
    }
    namespace {
        // Old CHIM's step labels.
        std::string_view stepLabel(std::string_view argEffect) {
            static const std::pair<std::string_view, std::string_view> LABELS[] = {{"observe", "Examine"}, {"pickup", "Pick up"}, {"give", "Give"},
                {"store", "Store"}, {"consume", "Administer"}, {"equip", "Equip"}, {"injure", "Injure"}, {"kill", "Kill"}, {"push", "Push"},
                {"lock", "Lock"}, {"unlock", "Unlock"}, {"activate", "Activate"}, {"open", "Open"}, {"close", "Close"}, {"destroy", "Damage"},
                {"disable", "Disable"}, {"resize", "Resize"}, {"magic", "Cast"}, {"cast_selected_magic", "Cast selected magic"},
                {"combat", "Start combat with"}, {"consume_world", "Consume"}, {"heal", "Heal"}, {"restore_stamina", "Restore stamina of"},
                {"restore_magicka", "Restore magicka of"}, {"drop", "Drop"}, {"place", "Place"}, {"disarm", "Disarm"}, {"unequip", "Unequip armor from"},
                {"poison", "Poison"}, {"burning", "Burn"}, {"burning_visual", "Set alight"}, {"paralysis", "Paralyze"}, {"calm", "Calm"},
                {"fear", "Frighten"}, {"frenzy", "Enrage"}, {"frost", "Freeze"}, {"shock", "Shock"}, {"drain_stamina", "Drain stamina from"},
                {"drain_magicka", "Drain magicka from"}, {"slow", "Slow"}, {"haste", "Hasten"}, {"weaken_armor", "Weaken armor on"},
                {"fortify_armor", "Fortify armor on"}, {"weaken_weapon", "Weaken weapon damage of"}, {"fortify_weapon", "Fortify weapon damage of"},
                {"absorb_health", "Absorb health from"}, {"absorb_stamina", "Absorb stamina from"}, {"absorb_magicka", "Absorb magicka from"},
                {"ethereal", "Make ethereal"}, {"soul_trap", "Soul trap"}, {"reanimate", "Reanimate"}, {"turn_undead", "Turn undead"},
                {"banish", "Banish"}, {"stagger", "Stagger"}, {"extinguish", "Extinguish"}, {"neutralize_poison", "Neutralize poison on"},
                {"release_paralysis", "Release paralysis on"}, {"dispel", "Dispel selected spell on"}, {"directional_throw", "Throw"},
                {"rotate", "Rotate"}, {"move", "Move"}, {"frost_visual", "Frost visual on"}, {"shock_visual", "Shock visual on"},
                {"impact_burst", "Impact burst on"}};
            for (const auto& [effect, label] : LABELS) {
                if (effect == argEffect) {
                    return label;
                }
            }
            return "Interaction with";
        }
    }

    std::string InteractRun::stepNotice(const Record& argRecord, double argValue, std::string_view argTarget, std::string_view argItem) {
        // "CHIM: <action>: <result>." Plugin reports are never presented as CHIM-verified.
        const std::string target = argTarget.empty() ? std::string("target") : std::string(argTarget);
        const std::string item = argItem.empty() ? std::string("item") : std::string(argItem);
        const auto count = static_cast<long long>(std::floor(argValue));
        std::string action;
        const std::string_view effect = argRecord.effect;
        if (pluginActionId(effect)) {
            action = std::format("Plugin action {} on {}", effect, target);
        } else if (effect == "give" || effect == "store") {
            action = std::format("{} {} {} {} {}", stepLabel(effect), count, item, effect == "store" ? "in" : "to", target);
        } else if (effect == "place") {
            action = std::format("{} {} {} near {}", stepLabel(effect), count, item, target);
        } else if (effect == "drop") {
            action = std::format("{} {} {}", stepLabel(effect), count, item);
        } else if (effect == "consume" || effect == "equip" || effect == "magic") {
            action = std::format("{} {} on {}", stepLabel(effect), item, target);
        } else {
            action = std::format("{} {}", stepLabel(effect), target);
        }
        std::string result;
        switch (argRecord.outcome) {
            case Outcome::Applied:
                result = "succeeded";
                break;
            case Outcome::Refused:
                result = "refused";
                break;
            case Outcome::Failed:
                result = "failed";
                break;
            case Outcome::Expired:
                result = "ran out of time";
                break;
            case Outcome::Skipped:
                result = "not completed";
                break;
            case Outcome::Unknown:
                result = "could not be confirmed";
                break;
        }
        if (pluginSucceeded(argRecord)) {
            result = "succeeded";
        }
        if (argRecord.source && std::string_view(argRecord.source) == SOURCE_PLUGIN_REPORTED) {
            result += " (reported by plugin)";
        }
        return std::format("CHIM: {}: {}.", action, result);
    }

    std::string InteractRun::deliveryWord(const nlohmann::json& argBody, const char* argKey) {
        // Only the contract's words are kept; anything else reads as empty.
        if (!argBody.is_object() || !argBody.contains("delivery") || !argBody["delivery"].is_object()) {
            return {};
        }
        const auto& delivery = argBody["delivery"];
        if (!delivery.contains(argKey) || !delivery[argKey].is_string()) {
            return {};
        }
        const auto word = delivery[argKey].get<std::string>();
        const std::string_view key = argKey;
        if ((key == "narration" && (word == "narrator" || word == "none")) || (key == "reaction" && (word == "queued" || word == "none"))) {
            return word;
        }
        return {};
    }

    InteractRun::DeliveryMessage InteractRun::deliveryMessage(const nlohmann::json& argPayload) {
        DeliveryMessage message;
        auto stringAt = [](const nlohmann::json& argObject, const char* argKey) -> std::string {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        };
        if (!argPayload.is_object() || !argPayload.contains("result") || !argPayload["result"].is_object()) {
            return message;
        }
        const auto& result = argPayload["result"];
        message.chainId = stringAt(argPayload, "chain_id");
        const auto kind = stringAt(result, "kind");
        if (kind == "interact_narration") {
            message.kind = DeliveryMessage::Kind::Narration;
            message.runId = stringAt(result, "run_id");
            if (result.contains("speech")) {
                message.text = stringAt(result["speech"], "text");
                message.audioFile = stringAt(result["speech"], "audio_file");
            }
            message.bound = !message.text.empty() && Uuid::isValid(message.runId) && message.runId == message.chainId;
        } else if (kind == "companion_comment" && result.contains("interact_run_id")) {
            message.kind = DeliveryMessage::Kind::Reaction;
            message.runId = stringAt(result, "interact_run_id");
            bool afterOk = true;
            if (const auto after = result.find("after_message_id"); after != result.end()) {
                if (after->is_number_integer()) {
                    message.afterMessageId = after->get<std::int64_t>();
                    afterOk = message.afterMessageId > 0;
                } else {
                    afterOk = after->is_null();
                }
            }
            message.bound = afterOk && Uuid::isValid(message.runId) && message.runId == message.chainId;
        }
        return message;
    }

    // ---- Reaction gate ----

    void InteractRun::ReactionGate::receipted(bool argNarration, bool argReaction, std::chrono::steady_clock::time_point argNow) {
        narrationExpected = argNarration;
        activity = argNow;
        if (!argReaction) {
            done = true;
        }
    }

    void InteractRun::ReactionGate::narrationClaimed(std::int64_t argMessageId, std::chrono::steady_clock::time_point argNow) {
        narrationMessage = argMessageId;
        narrationExpected = true;
        activity = argNow;
    }

    InteractRun::ReactionGate::Action InteractRun::ReactionGate::narrationEnded(std::int64_t argMessageId, std::chrono::steady_clock::time_point argNow) {
        // Played, skipped or failed: the narration no longer stands in front of the reaction.
        if (argMessageId == 0 || argMessageId != narrationMessage) {
            return Action::None;
        }
        narrationFinished = true;
        activity = argNow;
        if (held && !done && (heldAfter == 0 || heldAfter == narrationMessage)) {
            held = false;
            done = true;
            return Action::Play;
        }
        return Action::None;
    }

    InteractRun::ReactionGate::Action InteractRun::ReactionGate::reactionArrived(std::int64_t argAfterMessageId, std::chrono::steady_clock::time_point argNow) {
        // One reaction per run. With no narration in front, or that narration already over, it plays now.
        if (done || held) {
            return Action::Drop;
        }
        activity = argNow;
        if (argAfterMessageId == 0 || (narrationFinished && argAfterMessageId == narrationMessage)) {
            done = true;
            return Action::Play;
        }
        held = true;
        heldAfter = argAfterMessageId;
        return Action::Hold;
    }

    InteractRun::ReactionGate::Action InteractRun::ReactionGate::expire(std::chrono::steady_clock::time_point argNow) {
        if (!held || done || argNow - activity < IDLE_EXPIRY) {
            return Action::None;
        }
        held = false;
        done = true;
        return Action::Drop;
    }

    InteractRun::ReactionGate::Action InteractRun::ReactionGate::cancel() {
        const bool wasHeld = held && !done;
        held = false;
        done = true;
        return wasHeld ? Action::Drop : Action::None;
    }

    std::optional<std::chrono::steady_clock::time_point> InteractRun::ReactionGate::deadline() const {
        if (!held || done) {
            return std::nullopt;
        }
        return activity + IDLE_EXPIRY;
    }
}
