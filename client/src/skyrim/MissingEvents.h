// Definitions of game events that CommonLibSSE-NG only declares. The game sends them through
// ScriptEventSourceHolder. TESPackageEvent follows powerof3's CommonLibSSE. TESSleepStartEvent and
// TESWaitStartEvent stay declared only: the plugin listens to them as signals and never reads their
// fields.

#pragma once

namespace RE {
    // An actor's AI package started, changed or ended. Fired very often (sandboxing NPCs change
    // package all the time), so a listener must filter by actor before doing any other work. The
    // layout is the one powerof3's CommonLibSSE defines (0x10 bytes).
    struct TESPackageEvent {
    public:
        enum class EventType : std::uint32_t {
            kStart = 0,
            kChange = 1,
            kEnd = 2,
        };

        // members
        NiPointer<TESObjectREFR>                   actor;    // 00
        FormID                                     package;  // 08
        stl::enumeration<EventType, std::uint32_t> type;     // 0C
    };
    static_assert(sizeof(TESPackageEvent) == 0x10);
}
