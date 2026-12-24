// Automated testing only, off by default: [Dev] TestInputFolder in chim.ini names a folder that a background thread
// checks once a second. The oldest .txt file there is read, deleted and its text sent as if the player typed it in
// CHIM's chat and pressed Send (ChatView::sendTestLine on the game thread). Nothing is read while no game is ready.

#pragma once

#include <cstddef>
#include <filesystem>

namespace chim {
    // The dev test input folder watcher. It runs for the whole process once started.
    class TestInput {
    public:
        // Largest file read, in bytes; a larger one is deleted and dropped.
        static constexpr std::size_t MAX_FILE_BYTES = 1000;

        // Plugin load: starts the watcher when [Dev] TestInputFolder is set, else does nothing. A second call does nothing.
        static void start();

    private:
        // Watcher thread: reads, deletes and sends the oldest .txt file of argFolder, if any.
        static void takeOldest(const std::filesystem::path& argFolder);
    };
}
