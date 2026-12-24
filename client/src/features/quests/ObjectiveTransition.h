// Decides whether one change of a quest objective's journal state, as the game reports it with an old
// and a new state, is a change the narrator may comment on, and which kind it is. Only the two states
// are read, so any thread may use it and it never touches a quest, an objective or the journal. The
// code that receives the game event still drops changes of objectives it does not follow.

#pragma once

#include "RE/Q/QuestObjectiveStates.h"

#include <utility>

namespace chim {
    // Every pair of old and new states maps to exactly one Kind, so the code that receives the event
    // needs no state rules of its own and the rules can be checked without the game.
    class ObjectiveTransition {
    public:
        enum class Kind {
            // Nothing the player could notice: the same state, the same outcome in its other variant, a
            // return to dormant, a hidden objective closed quietly, or a state value the game does not define.
            IGNORED,
            // The objective became a current journal objective, from any other state.
            SHOWN,
            // The objective was completed, either shown as completed or closed while the player could see it.
            COMPLETED,
            // The objective was failed, under the same rule as COMPLETED.
            FAILED,
        };

        // Classifies the change from argOld to argNew.
        // 1. An undefined value or an unchanged state is IGNORED; entering Displayed is SHOWN.
        // 2. Completed and failed are outcomes with a plain and a displayed variant. Moving between the
        //    variants of one outcome is IGNORED. A displayed variant counts from any other state; a plain
        //    variant counts only when the objective was visible before, as the player never saw a hidden one.
        static constexpr Kind classify(RE::QUEST_OBJECTIVE_STATE argOld, RE::QUEST_OBJECTIVE_STATE argNew) noexcept {
            using State = RE::QUEST_OBJECTIVE_STATE;
            const auto defined = [](State argState) {
                const auto value = std::to_underlying(argState);
                return value >= std::to_underlying(State::kDormant) && value <= std::to_underlying(State::kFailedDisplayed);
            };
            if (!defined(argOld) || !defined(argNew) || argOld == argNew) {
                return Kind::IGNORED;
            }
            if (argNew == State::kDisplayed) {
                return Kind::SHOWN;
            }
            const auto outcome = [](State argState) {
                switch (argState) {
                    case State::kCompleted:
                    case State::kCompletedDisplayed:
                        return Kind::COMPLETED;
                    case State::kFailed:
                    case State::kFailedDisplayed:
                        return Kind::FAILED;
                    default:
                        return Kind::IGNORED;
                }
            };
            const auto result = outcome(argNew);
            if (result == Kind::IGNORED || result == outcome(argOld)) {
                return Kind::IGNORED;
            }
            const bool shownNow = argNew == State::kCompletedDisplayed || argNew == State::kFailedDisplayed;
            const bool visibleBefore = argOld == State::kDisplayed || argOld == State::kCompletedDisplayed ||
                                       argOld == State::kFailedDisplayed;
            return shownNow || visibleBefore ? result : Kind::IGNORED;
        }
    };
}
