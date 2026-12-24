// Phantasm pictures for Create Character. See CreatorPreviews.h.
#include "features/npcs/CreatorPreviews.h"

#include "core/Text.h"
#include "features/npcs/CharacterCreator.h"
#include "features/references/ReferenceResolver.h"
#include "features/vision/WindowCapture.h"
#include "skyrim/GameTask.h"
#include "skyrim/Phantasm.h"

#include <algorithm>
#include <bit>
#include <cstddef>
#include <functional>
#include <stdexcept>
#include <thread>

namespace chim {
    namespace {
        namespace ph = PHANTASM_API;
        // The first Phantasm that draws an armour as worn (0.3.0).
        constexpr std::uint32_t WORN_VERSION = 300;

        // Encodes argRgba on a worker with the portraits' star field and blend, then hands the data URL (empty when
        // nothing was drawn or encoding failed) to argDone as a game task. False when no worker could start.
        bool encodeLater(std::string argRgba, unsigned argWidth, unsigned argHeight, std::function<void(std::string)> argDone) {
            try {
                std::thread([rgba = std::move(argRgba), argWidth, argHeight, argDone = std::move(argDone),
                        tasks = SKSE::GetTaskInterface()]() mutable {
                    std::string url;
                    try {
                        const auto jpeg = encodeActorStill(std::move(rgba), argWidth, argHeight, nullptr);
                        url = jpeg.empty() ? std::string{} : "data:image/jpeg;base64," + Text::base64(jpeg);
                    } catch (...) {
                        spdlog::warn("creator_picture_encode_failed");
                    }
                    if (!GameTask::add(tasks, [argDone = std::move(argDone), url = std::move(url)]() mutable { argDone(std::move(url)); })) {
                        spdlog::warn("creator_picture_dropped reason=task_queue");
                    }
                }).detach();
            } catch (const std::system_error&) {
                return false;
            }
            return true;
        }

        // Text from the page, or empty when missing, not text or longer than argLimit.
        std::string readText(const nlohmann::json& argCommand, const char* argKey, std::size_t argLimit) {
            const auto found = argCommand.find(argKey);
            if (found == argCommand.end() || !found->is_string() || found->get_ref<const std::string&>().size() > argLimit) {
                return {};
            }
            return found->get<std::string>();
        }
    }

    CreatorPreviews& CreatorPreviews::get() {
        static auto* instance = new CreatorPreviews();
        return *instance;
    }

    bool CreatorPreviews::stillsAvailable() {
        // Item stills, and the worn hint the outfit cards need.
        const auto* api = Phantasm::itemStills();
        return api && api->pluginVersion >= WORN_VERSION;
    }

    bool CreatorPreviews::figuresAvailable() {
        // A Cutout with still hints needs RequestStillHinted, added after the first table; the picture is a data URL,
        // so any UI host can show it.
        const auto* api = Phantasm::api();
        return api && api->size >= offsetof(ph::Interface1, RequestStillHinted) + sizeof(api->RequestStillHinted) &&
            api->RequestStillHinted && api->CancelStill;
    }

    void CreatorPreviews::handle(const nlohmann::json& argCommand, PageSink argSink) {
        // The newest page command names where answers go; each operation checks its own values.
        if (!argCommand.is_object()) {
            return;
        }
        sink = std::move(argSink);
        const auto operation = readText(argCommand, "op", 16);
        if (operation == "still") {
            const auto outfit = readText(argCommand, "outfit", 160);
            const auto sex = readText(argCommand, "sex", 8);
            const auto found = argCommand.find("pieces");
            if (outfit.empty() || (sex != "male" && sex != "female") || found == argCommand.end() || !found->is_array() ||
                found->size() > 32) {
                return;
            }
            std::vector<std::string> pieces;
            for (const auto& piece : *found) {
                if (piece.is_string() && piece.get_ref<const std::string&>().size() <= 160) {
                    pieces.push_back(piece.get<std::string>());
                }
            }
            requestStill(outfit, pieces, sex == "female");
        } else if (operation == "figure") {
            requestFigure(readText(argCommand, "rid", 8));
        }
    }

    void CreatorPreviews::reset() {
        // Pictures still being drawn are cancelled; their late answers match no request and are dropped.
        const auto* api = Phantasm::api();
        for (const auto request : {drawingRequest, figureRequest}) {
            if (request && api && api->size >= offsetof(ph::Interface1, CancelStill) + sizeof(api->CancelStill) && api->CancelStill) {
                api->CancelStill(Phantasm::client(), request);
            }
        }
        figureRequest = 0;
        figureRid.clear();
        drawingRequest = 0;
        drawing = {};
        waiting.clear();
        sink = nullptr;
    }

    void CreatorPreviews::requestStill(const std::string& argOutfit, const std::vector<std::string>& argPieces, bool argFemale) {
        // 1. Pick the card's main piece: the body armour, else the piece covering the most slots.
        // 2. Answer from memory, join a still already queued for that piece, or queue a new one.
        const auto answer = [this, &argOutfit, argFemale](const std::string& argUrl) {
            if (sink) {
                sink("chimCreatorStill", {{"outfit", argOutfit}, {"sex", argFemale ? "female" : "male"}, {"url", argUrl}});
            }
        };
        if (!stillsAvailable()) {
            answer("");
            return;
        }
        constexpr auto BODY = std::to_underlying(RE::BGSBipedObjectForm::BipedObjectSlot::kBody);
        RE::TESObjectARMO* main = nullptr;
        int best = -1;
        for (const auto& key : argPieces) {
            auto* armor = CharacterCreator::catalogArmor(key);
            const std::uint32_t mask = armor ? armor->GetSlotMask().underlying() : 0;
            const auto score = (mask & BODY) ? 64 : std::popcount(mask);
            if (armor && score > best) {
                main = armor;
                best = score;
            }
        }
        if (!main) {
            answer("");
            return;
        }
        const auto key = (static_cast<std::uint64_t>(main->GetFormID()) << 1) | (argFemale ? 1 : 0);
        if (const auto known = stills.find(key); known != stills.end()) {
            answer(known->second);
            return;
        }
        const auto same = [main, argFemale](const StillJob& argJob) { return argJob.armor == main->GetFormID() && argJob.female == argFemale; };
        if (drawingRequest && same(drawing)) {
            drawing.outfits.push_back(argOutfit);
            return;
        }
        if (const auto queued = std::find_if(waiting.begin(), waiting.end(), same); queued != waiting.end()) {
            queued->outfits.push_back(argOutfit);
            return;
        }
        // The page asks again for the cards it shows, so the oldest request is the one least likely still on screen.
        if (waiting.size() >= MAX_WAITING) {
            for (const auto& outfit : waiting.front().outfits) {
                if (sink) {
                    sink("chimCreatorStill", {{"outfit", outfit}, {"sex", waiting.front().female ? "female" : "male"}, {"url", ""}});
                }
            }
            waiting.pop_front();
        }
        waiting.push_back({main->GetFormID(), argFemale, {argOutfit}});
        startNext();
    }

    void CreatorPreviews::startNext() {
        // One still at a time: saving is refused while an item draws, so the window stays as short as possible.
        const auto* api = Phantasm::api();
        const auto client = Phantasm::client();
        while (!drawingRequest && !waiting.empty()) {
            drawing = std::move(waiting.front());
            waiting.pop_front();
            const auto hints = std::string("worn=") + (drawing.female ? "female" : "male") + ";turn=15;pitch=5";
            std::uint32_t request = 0;
            if (api && client && api->RequestItemStill(client, drawing.armor, STILL_WIDTH, STILL_HEIGHT, hints.c_str(),
                    &CreatorPreviews::onStill, nullptr, &request) == ph::Result::Ok && request) {
                drawingRequest = request;
                return;
            }
            spdlog::warn("creator_still_refused armor={:08X}", drawing.armor);
            for (const auto& outfit : drawing.outfits) {
                if (sink) {
                    sink("chimCreatorStill", {{"outfit", outfit}, {"sex", drawing.female ? "female" : "male"}, {"url", ""}});
                }
            }
            drawing = {};
        }
    }

    void CreatorPreviews::onStill(const ph::Still* argStill, void*) {
        // Game thread; the pixels live only for this call. Encoding runs on a worker and returns as a game task.
        auto& self = get();
        if (!argStill || !self.drawingRequest || argStill->requestId != self.drawingRequest) {
            return;
        }
        const auto request = argStill->requestId;
        const auto width = argStill->width;
        const auto height = argStill->height;
        if (!argStill->ok || !argStill->rgba || !width || !height || width > STILL_WIDTH || height > STILL_HEIGHT) {
            const std::string reason = argStill->reason ? argStill->reason : "";
            spdlog::info("creator_still_failed armor={:08X} reason={}", self.drawing.armor, reason);
            // An armour without a model never draws; a busy or cancelled one may next time.
            self.finishStill(request, {}, reason == "no-model" || reason == "missing");
            return;
        }
        // The same star field and blend as the NPC portraits, on a full card.
        if (!encodeLater(Phantasm::centred(*argStill, STILL_WIDTH, STILL_HEIGHT), STILL_WIDTH, STILL_HEIGHT,
                [request](std::string argUrl) { get().finishStill(request, std::move(argUrl), true); })) {
            self.finishStill(request, {}, false);
        }
    }

    void CreatorPreviews::finishStill(std::uint32_t argRequest, std::string argUrl, bool argRemember) {
        // A still of a page that closed meanwhile is dropped; its armour is drawn again when asked.
        if (!argRequest || argRequest != drawingRequest) {
            return;
        }
        const auto key = (static_cast<std::uint64_t>(drawing.armor) << 1) | (drawing.female ? 1 : 0);
        if (argRemember && !stills.contains(key)) {
            if (stills.size() >= MAX_STILLS) {
                stills.erase(stillOrder.front());
                stillOrder.pop_front();
            }
            stills.emplace(key, argUrl);
            stillOrder.push_back(key);
        }
        for (const auto& outfit : drawing.outfits) {
            if (sink) {
                sink("chimCreatorStill", {{"outfit", outfit}, {"sex", drawing.female ? "female" : "male"}, {"url", argUrl}});
            }
        }
        drawingRequest = 0;
        drawing = {};
        startNext();
    }

    void CreatorPreviews::requestFigure(const std::string& argRid) {
        // Only an actor the creator placed in this save is drawn, so the page cannot ask for anyone else. A newer
        // request replaces one still running, whose late answer is then dropped.
        const auto formId = ReferenceResolver::parseRid(argRid);
        auto* actor = formId ? RE::TESForm::LookupByID<RE::Actor>(*formId) : nullptr;
        const auto* api = Phantasm::api();
        const auto client = Phantasm::client();
        const auto refuse = [this, &argRid](const char* argReason) {
            if (sink) {
                sink("chimCreatorFigure", {{"rid", argRid}, {"url", ""}, {"reason", argReason}});
            }
        };
        if (!figuresAvailable() || !client) {
            refuse("unavailable");
            return;
        }
        if (!actor || actor->IsDeleted() || CharacterCreator::keyOf(actor->GetFormID()).empty()) {
            refuse("missing");
            return;
        }
        if (figureRequest) {
            api->CancelStill(client, figureRequest);
            figureRequest = 0;
        }
        // Phantasm's defaults suit a character card: the standing idle, a neutral face, the Hearth light, a slight
        // turn, no floor and no weapons, on a transparent ground the star field shows through.
        std::uint32_t request = 0;
        const auto result = api->RequestStillHinted(client, actor->GetFormID(), FIGURE_WIDTH, FIGURE_HEIGHT, ph::Framing::Cutout,
            nullptr, &CreatorPreviews::onFigure, nullptr, &request);
        if (result != ph::Result::Ok || !request) {
            spdlog::warn("creator_figure_refused actor={:08X} result={}", actor->GetFormID(), static_cast<int>(result));
            refuse("refused");
            return;
        }
        figureRequest = request;
        figureRid = argRid;
        spdlog::info("creator_figure_started actor={:08X} request={}", actor->GetFormID(), request);
    }

    void CreatorPreviews::onFigure(const ph::Still* argStill, void*) {
        // Game thread; the pixels live only for this call. Encoding runs on a worker and returns as a game task.
        auto& self = get();
        if (!argStill || !self.figureRequest || argStill->requestId != self.figureRequest) {
            return;
        }
        const auto request = argStill->requestId;
        if (!argStill->ok || !argStill->rgba || !argStill->width || !argStill->height || argStill->width > FIGURE_WIDTH ||
            argStill->height > FIGURE_HEIGHT) {
            self.finishFigure(request, {}, argStill->reason && *argStill->reason ? argStill->reason : "failed");
            return;
        }
        if (!encodeLater(Phantasm::centred(*argStill, FIGURE_WIDTH, FIGURE_HEIGHT), FIGURE_WIDTH, FIGURE_HEIGHT,
                [request](std::string argUrl) { get().finishFigure(request, argUrl, argUrl.empty() ? "empty" : ""); })) {
            self.finishFigure(request, {}, "failed");
        }
    }

    void CreatorPreviews::finishFigure(std::uint32_t argRequest, std::string argUrl, const std::string& argReason) {
        // A picture replaced by a newer request, or of a page that closed meanwhile, is dropped.
        if (!argRequest || argRequest != figureRequest) {
            return;
        }
        figureRequest = 0;
        spdlog::info("creator_figure_finished rid={} shown={} reason={}", figureRid, !argUrl.empty(), argReason);
        if (sink) {
            sink("chimCreatorFigure", {{"rid", figureRid}, {"url", std::move(argUrl)}, {"reason", argReason}});
        }
    }
}
