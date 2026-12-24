// Ordered playback for one multi-actor Director scene. DirectorSceneRequest admits a plan it has
// already checked. A caller supplies the action preparer and, when a line still needs audio, the
// per-line speech resolver. The controller itself does not read the scene route.
// One line is spoken at a time through SpeakerManager. After that line is delivered, each typed
// action on it is prepared in declared order. The next line starts once that preparation settles,
// not when the action finishes in the world. A stale load, new dialogue input, cancel, disconnect
// or a missing actor stops the scene instead of continuing.

#pragma once

#include "core/LoadEpoch.h"
#include "features/speech/SpeakerManager.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <condition_variable>
#include <cstdint>
#include <deque>
#include <functional>
#include <mutex>
#include <optional>
#include <string>
#include <thread>
#include <vector>

namespace chim {
    // One actor as captured for this plan. The form, handle, rid and character id are one identity.
    struct DirectorSceneActor {
        RE::FormID    formId = 0;
        std::uint32_t nativeHandle = 0;
        std::string   rid;
        std::int64_t  characterId = 0;
    };

    // One spoken piece of a line. narration uses the narrator voice for the line's NPC.
    struct DirectorSceneSpeechPart {
        bool        narration = false;
        std::string text;
        std::string subtitle;
        std::string audioPath;
        std::string expression;
        std::string utteranceId;
    };

    // One typed action attached to the line it follows. The payload is the action's own fields.
    // command text and donor command channels are not a payload.
    struct DirectorSceneAction {
        std::string      name;
        std::string      targetRid;
        // rent_room publishes this fee on the plan. Other actions leave it at zero.
        std::int32_t     costGold = 0;
        // Handshake generation read when this action was advertised. Zero for every other action.
        // Playback leaves it to dispatch. It stays off the scene plan schema.
        std::uint64_t    offerGeneration = 0;
        nlohmann::json   payload = nlohmann::json::object();
        DirectorSceneActor actor;
    };

    // One indexed line. index is 1-based and contiguous across the plan. actions run in vector order.
    struct DirectorSceneLine {
        std::uint32_t                     index = 0;
        DirectorSceneActor                speaker;
        DirectorSceneActor                listener;
        std::vector<DirectorSceneSpeechPart> parts;
        std::vector<DirectorSceneAction>  actions;
    };

    // The whole scene the caller is asking to play. session and connectionEpoch are the load and
    // socket witnesses captured with the actors. chainId is the scene's own chain.
    struct DirectorScenePlan {
        std::string                    sceneId;
        std::string                    chainId;
        LoadSession                    session;
        std::uint64_t                  connectionEpoch = 0;
        std::vector<DirectorSceneLine> lines;
    };

    // Plain copy of the witnesses for the line whose actions are being prepared.
    struct DirectorSceneWitness {
        std::string   sceneId;
        std::string   chainId;
        LoadSession   session;
        std::uint64_t connectionEpoch = 0;
        std::uint64_t playbackGeneration = 0;
        std::uint32_t lineIndex = 0;
        std::vector<std::string> hearers;
    };

    // Prepares one action of one completed line. Called on the playback worker, never the game thread.
    // argSettled is invoked exactly once when the action has been handed to its owner or refused.
    // It must not wait for the action to finish in the world, and it must not admit, invalidate or
    // speak. True means preparation was accepted. A late second call is ignored.
    using DirectorSceneActionDispatch = std::function<void(const DirectorSceneWitness& argWitness, const DirectorSceneLine& argLine,
        const DirectorSceneAction& argAction, const std::function<void(bool argPrepared)>& argSettled)>;

    // Reports delivered speech and binds prepared actions on the playback worker. False stops the scene.
    using DirectorSceneLineCompletion = std::function<bool(const DirectorSceneWitness& argWitness, DirectorSceneLine& argLine)>;

    // Plays at most one admitted scene at a time.
    class DirectorScenePlayback {
    public:
        static constexpr std::size_t MAX_LINES = 128;
        static constexpr std::size_t MAX_ACTIONS = 3;
        static constexpr std::size_t MAX_SPEAKERS = 6;
        // A server line permits 600 characters, at up to four UTF-8 bytes each.
        static constexpr std::size_t MAX_TEXT_BYTES = 2400;
        static constexpr std::size_t MAX_TOKEN_BYTES = 64;
        static constexpr std::size_t MAX_AUDIO_BYTES = 128;
        static constexpr std::size_t MAX_ACTION_BYTES = 8192;
        static constexpr std::size_t MAX_REMEMBERED_SCENES = 128;

        // A process-lifetime playback controller for each speech queue.
        static DirectorScenePlayback& get(std::size_t argChannel = 0);

        // Starts the worker. False when the thread cannot be created. A second call keeps the first worker.
        bool start();
        // A scene may reserve this channel only after both workers have started.
        bool available() const { return running.load(); }

        // Any thread. Replaces the preparer later scenes will copy. An empty preparer refuses plans
        // that carry actions. It does not change a scene already admitted.
        void setActionDispatch(DirectorSceneActionDispatch argDispatch);

        // Any thread. Sets the completion handler copied by future scenes.
        void setLineCompletion(DirectorSceneLineCompletion argComplete);

        // Any thread. The input generation invalidate() advances, including while no scene is playing.
        std::uint64_t dialogueFence() const;

        // Any thread except the playback worker. Checks the plan, the captured actors and the load,
        // then replaces a scene already playing. False means nothing was admitted.
        bool admit(DirectorScenePlan argPlan, std::uint64_t argInputFence);

        // Any thread. Drops a scene that is waiting or playing. Dialogue reset, load and disconnect use it.
        void invalidate(const char* argReason);

    private:
        struct Run {
            DirectorScenePlan            plan;
            DirectorSceneActionDispatch  dispatch;
            DirectorSceneLineCompletion   completeLine;
            std::uint64_t                generation = 0;
            std::uint64_t                inputFence = 0;
        };

        explicit DirectorScenePlayback(std::size_t argChannel) : channel(argChannel) {}
        const std::size_t channel;

        // Worker loop. Plays one admitted plan, then waits for the next.
        void run();

        // Worker thread. Speaks argRun one line at a time and stops on the first fence or failure.
        void play(Run argRun);

        // Any thread. True while this run is still the scene and its input, load and socket witnesses match.
        bool still(std::uint64_t argGeneration, std::uint64_t argInputFence, const LoadSession& argSession, std::uint64_t argConnection) const;

        // Structural refusal, or nullptr when the plan is bounded and internally consistent.
        // Does not read the game.
        static const char* refusal(const DirectorScenePlan& argPlan);

        // Game thread, or a task waited on from another thread. False when a captured actor is gone
        // or is no longer the same identity.
        bool actorsPresent(const DirectorScenePlan& argPlan, std::vector<std::string>* argHearers = nullptr) const;

        // Worker thread. Queues one line and waits for its speech callback.
        std::optional<SpeechOutcome> speakLine(const Run& argRun, const DirectorSceneLine& argLine, bool& argOwnsChain,
            const std::shared_ptr<DirectorSceneWitness>& argWitness);

        // Worker thread. Runs one action preparer and waits until it settles or the scene is no longer current.
        bool prepareAction(const Run& argRun, const DirectorSceneLine& argLine, const DirectorSceneAction& argAction);

        // Runs argWork on the game thread when the caller is not already there. False on timeout or no task interface.
        static bool onGameThread(const std::function<bool()>& argWork);

        std::mutex                       mutex;
        std::condition_variable          wake;
        std::mutex                       fenceMutex;
        std::condition_variable          fence;
        std::optional<Run>               pending;
        bool                             playing = false;
        std::atomic_bool                 running{false};
        std::atomic<std::uint64_t>       generation{0};
        std::atomic<std::uint64_t>       inputFence{0};
        std::deque<std::string>          accepted;
        DirectorSceneActionDispatch      dispatch;
        DirectorSceneLineCompletion       lineCompletion;
        std::thread                      worker;
    };
}
