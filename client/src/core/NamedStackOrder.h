// Orders named stacks without a game object or a server field.

#pragma once

#include <algorithm>
#include <cstddef>
#include <vector>

namespace chim {
    // Equipped stacks first, then name, then form id. A list longer than the limit keeps that prefix.
    class NamedStackOrder {
    public:
        // Sorts argItems and drops every stack past argLimit. Dropping a tail sets argTruncated.
        // Items that compare equal keep no particular order.
        template <typename T>
        static void retain(std::vector<T>& argItems, std::size_t argLimit, bool& argTruncated) {
            std::sort(argItems.begin(), argItems.end(), [](const T& argLeft, const T& argRight) {
                if (argLeft.equipped != argRight.equipped) {
                    return argLeft.equipped;
                }
                if (argLeft.name != argRight.name) {
                    return argLeft.name < argRight.name;
                }
                return argLeft.formId < argRight.formId;
            });
            if (argItems.size() > argLimit) {
                argItems.resize(argLimit);
                argTruncated = true;
            }
        }
    };
}
