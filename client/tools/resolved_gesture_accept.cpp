// Offline checks for resolved_gesture text. This program does not link the game or the plugin.

#include "features/speech/ResolvedGesture.h"

#include <fstream>
#include <iostream>
#include <string>

namespace {
    int failures = 0;

    // Records one failed check. A passing check is silent.
    void expect(bool argPassed, const char* argName) {
        if (!argPassed) {
            std::cerr << "FAIL " << argName << '\n';
            ++failures;
        }
    }

    nlohmann::json sample() {
        return {{"cue", "wave"}, {"variant", "left"}, {"event", "IdleWave"}, {"plugin", "Skyrim.esm"}, {"form_id", "0003EA32"}};
    }
}

int main(int argc, char** argv) {
    // Each case accepts one object or refuses it for the named reason.
    using chim::ResolvedGesture;
    if (argc == 2) {
        std::ifstream file(argv[1]);
        const auto wire = nlohmann::json::parse(file, nullptr, false);
        const auto result = ResolvedGesture::accept(wire);
        if (result.state != ResolvedGesture::DecisionState::ACCEPTED) {
            std::cerr << (result.reason ? result.reason : "unknown") << '\n';
            return 1;
        }
        std::cout << result.gesture.variant << " -> " << result.gesture.plugin << '\n';
        return 0;
    }
    const auto accepted = ResolvedGesture::accept(sample());
    expect(accepted.state == ResolvedGesture::DecisionState::ACCEPTED, "accept stock");
    expect(accepted.gesture.cue == "wave" && accepted.gesture.variant == "left", "names");
    expect(accepted.gesture.eventName == "IdleWave", "event stored");
    expect(accepted.gesture.plugin == "Skyrim.esm" && accepted.gesture.localFormId == 0x0003EA32u, "idle identity");

    auto spaced = sample();
    spaced["plugin"] = "Fixture Animations.esp";
    expect(ResolvedGesture::accept(spaced).state == ResolvedGesture::DecisionState::ACCEPTED, "spaced plugin");

    auto light = sample();
    light["plugin"] = "ccBGSSSE001-Fish.esl";
    light["form_id"] = "00000801";
    expect(ResolvedGesture::accept(light).state == ResolvedGesture::DecisionState::ACCEPTED, "light local id");

    const auto refuse = [](nlohmann::json argGesture, const char* argReason, const char* argName) {
        const auto decision = ResolvedGesture::accept(argGesture);
        expect(decision.state == ResolvedGesture::DecisionState::REFUSED && decision.reason != nullptr &&
                std::string(decision.reason) == argReason,
            argName);
    };

    auto retiredCustom = sample();
    retiredCustom["variant"] = "custom:fixture-point-1";
    refuse(retiredCustom, "variant", "retired custom variant");

    auto lowerForm = sample();
    lowerForm["form_id"] = "0003ea32";
    refuse(lowerForm, "form_id", "lowercase form");

    auto shortForm = sample();
    shortForm["form_id"] = "0003EA3";
    refuse(shortForm, "form_id", "short form");

    auto loadOrder = sample();
    loadOrder["form_id"] = "0103EA32";
    refuse(loadOrder, "form_id", "load-order byte");

    auto zeroForm = sample();
    zeroForm["form_id"] = "00000000";
    refuse(zeroForm, "form_id", "null form");

    auto numericForm = sample();
    numericForm["form_id"] = 0x0003EA32;
    refuse(numericForm, "form_id", "numeric form");

    auto pathPlugin = sample();
    pathPlugin["plugin"] = "Data/Skyrim.esm";
    refuse(pathPlugin, "plugin", "plugin path");

    auto upperExtension = sample();
    upperExtension["plugin"] = "Skyrim.ESM";
    expect(ResolvedGesture::accept(upperExtension).state == ResolvedGesture::DecisionState::ACCEPTED, "extension case");

    auto extraExtension = sample();
    extraExtension["plugin"] = "Skyrim.esp.hkx";
    refuse(extraExtension, "plugin", "non-plugin suffix");

    auto parent = sample();
    parent["plugin"] = "..Skyrim.esm";
    refuse(parent, "plugin", "dot dot");

    auto badCue = sample();
    badCue["cue"] = "wave left";
    refuse(badCue, "cue", "cue space");

    auto badEvent = sample();
    badEvent["event"] = "Idle Wave";
    refuse(badEvent, "event", "event space");

    auto rawEvent = sample();
    rawEvent["event"] = "SendAnimationEvent";
    expect(ResolvedGesture::accept(rawEvent).state == ResolvedGesture::DecisionState::ACCEPTED, "event is only text");

    auto extra = sample();
    extra["dispatch"] = true;
    refuse(extra, "shape", "extra field");

    refuse(nlohmann::json::object(), "shape", "empty object");
    refuse(nlohmann::json("IdleWave"), "shape", "bare event");
    refuse(nullptr, "shape", "null");

    if (failures != 0) {
        std::cerr << failures << " failed\n";
        return 1;
    }
    std::cout << "resolved_gesture_accept ok\n";
    return 0;
}
