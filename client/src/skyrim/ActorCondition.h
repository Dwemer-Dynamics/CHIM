// Reads an actor's health, stamina and magicka, and the state its voice may be shaped by (beast form,
// combat, sneaking, resting), into plain values that can leave the game thread. Any feature that needs to
// know how an actor is doing uses it (dialogue requests today); it knows nothing about how the result is sent.

#pragma once

#include <cstdint>
#include <optional>

namespace chim {
    // One actor value as the game reported it: the current amount and the largest it can be now.
    struct ConditionValue {
        float current = 0.0f;
        float maximum = 0.0f;
    };

    // What could be read of one actor. A value left empty is unknown, never zero or full.
    struct ActorConditionReading {
        std::optional<ConditionValue> health;
        std::optional<ConditionValue> stamina;
        std::optional<ConditionValue> magicka;
    };

    // The stock beast form an actor's race shows, when that race could be read.
    enum class ActorForm {
        Normal,
        Werewolf,
        VampireLord
    };

    // One reading of the state an actor speaks in. form is empty when the actor has no race to compare.
    struct ActorVoiceState {
        std::optional<ActorForm> form;
        bool inCombat = false;
        bool sneaking = false;
        bool resting = false;
    };

    // Reads actor conditions.
    class ActorCondition {
    public:
        // Reads argActor's health and stamina, and its magicka when argWithMagicka is true. Nothing is
        // read, and every value stays unknown, unless this runs on the engine's main thread and the
        // actor is present, enabled, not deleted, alive, loaded and has an AI process (currentProcess).
        // A value whose current amount is not finite, or whose maximum is not finite and above zero, is
        // unknown too.
        static ActorConditionReading read(RE::Actor* argActor, bool argWithMagicka);

        // Reads the state argActor speaks in now, or nothing unless this runs on the engine's main thread
        // and the actor is present, enabled, not deleted, loaded and has an AI process. A dead actor is
        // still read, so that it counts as resting. form compares the race with the stock races only:
        // Skyrim.esm's WerewolfBeastRace and Dawnguard.esm's DLC1VampireBeastRace, by plugin and local FormID.
        static std::optional<ActorVoiceState> readVoiceState(RE::Actor* argActor);

        // Returns a positive current level for a live, enabled, loaded actor with an AI process.
        // Returns nothing off the game thread or when the actor or level is unavailable.
        static std::optional<std::uint16_t> readLevel(RE::Actor* argActor);

        // True on the engine main thread or while running a qualified CHIM GameTask. False means "do not
        // touch the engine here": queue the work once, never re-queue on false (see ActorCondition.cpp).
        static bool onMainThread();

    private:
        // One value of an actor known to be readable, or nothing when its numbers cannot be trusted.
        static std::optional<ConditionValue> readValue(RE::Actor* argActor, RE::ActorValue argValue);

        // The stock beast form argRace is, or Normal for any other race.
        static ActorForm formOf(const RE::TESRace& argRace);
    };
}
