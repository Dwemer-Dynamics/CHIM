// Menu target handles. See MenuTargets.h.

#include "skyrim/MenuTargets.h"

namespace chim {
    RE::RefHandle MenuTargets::giftReceiver() {
        // CommonLib's GiftMenu::GetTargetRefHandle() reads the giver. The receiver is the next handle in memory.
        static const REL::Relocation<RE::RefHandle*> handle{RELOCATION_ID(519571, 406112)};
        return *handle;
    }

    RE::RefHandle MenuTargets::barterTarget() {
        // The AE ID in the pinned CommonLib (403520) is not this variable; later CommonLib versions use
        // 405823. The SE ID is the same in both.
        static const REL::Relocation<RE::RefHandle*> handle{RELOCATION_ID(519283, 405823)};
        return *handle;
    }
}
