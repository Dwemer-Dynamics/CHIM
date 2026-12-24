// Reads active effects on the game thread. Borrowed pointers are only valid for the current operation.
#pragma once

#include <cstddef>
#include <limits>
#include <optional>
#include <vector>

namespace chim {
    class EffectList final : private RE::MagicTarget::ForEachActiveEffectVisitor {
    public:
        // A missing list and a confirmed empty list have different meanings for spell casting.
        static std::optional<std::vector<RE::ActiveEffect*>> read(RE::MagicTarget* argTarget,
            std::size_t argLimit = (std::numeric_limits<std::size_t>::max)()) {
            if (!argTarget) {
                return std::nullopt;
            }
            EffectList visitor(argLimit);
            if (REL::Module::IsVR()) {
                // VR's virtual list slot is incompatible. Use the engine's relocated traversal instead.
                argTarget->VisitEffects(visitor);
            } else {
                auto* list = argTarget->GetActiveEffectList();
                if (!list) {
                    return std::nullopt;
                }
                for (auto* active : *list) {
                    if (visitor.Accept(active) == RE::BSContainer::ForEachResult::kStop) {
                        break;
                    }
                }
            }
            return std::move(visitor.effects);
        }

    private:
        // Bounded readers stop the engine traversal as soon as they have enough evidence.
        explicit EffectList(std::size_t argLimit) : limit(argLimit) {}

        // Preserve null entries so an incomplete reading cannot become proof of absence.
        RE::BSContainer::ForEachResult Accept(RE::ActiveEffect* argEffect) override {
            effects.push_back(argEffect);
            return effects.size() >= limit ? RE::BSContainer::ForEachResult::kStop : RE::BSContainer::ForEachResult::kContinue;
        }

        const std::size_t limit;
        std::vector<RE::ActiveEffect*> effects;
    };
}
