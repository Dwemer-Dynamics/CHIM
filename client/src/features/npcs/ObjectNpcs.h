// World objects the player turned into NPCs (Make this an NPC in the chat). Each one is bound once to one exact
// reference with the object binding (NarratorObject), registered through npc.add with kind "object", and
// kept per save in the SKSE co-save, so a save made before it was created does not have it. See
// docs/design/object-npcs.md.

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    struct NarratorObjectSelection;

    // One object NPC found in this load, as plain values that may leave the game thread.
    struct ObjectNpcPresence {
        // The reference the NPC was created on: its identity for the server, speech and targeting, even after the
        // player carried the item away (location says where it is now).
        RE::FormID  reference = 0;
        RE::FormID  base = 0;
        std::string rid;
        std::string name;
        // The player holds it: it hears from and speaks through the player.
        bool        held = false;
        float       distance = 0.0f;
        // Only the player hears it: it is never listed as present to another NPC and opens no Rechat.
        bool        isPrivate = false;
        // The world reference it lies on now (the original, or the one made when the player dropped it); 0 while held.
        RE::FormID  location = 0;
    };

    // Game thread for every method that reads game objects; onObjectChanged and onLineEnded take only plain IDs and
    // may run on any thread. One mutex guards the saved entries and the reply watch.
    class ObjectNpcs {
    public:
        static constexpr std::uint32_t RECORD_TYPE = 'ONPC';
        static constexpr std::uint32_t RECORD_VERSION = 1;
        // Most object NPCs one save keeps; Make this an NPC is refused beyond it.
        static constexpr std::size_t MAX_ENTRIES = 32;
        static constexpr std::size_t MAX_NAME_BYTES = 120;
        static constexpr std::size_t MAX_BIO_BYTES = 2000;
        // Largest co-save record read back; anything longer is skipped.
        static constexpr std::uint32_t MAX_RECORD_BYTES = 256 * 1024;
        // A reply addressed to an object stays watched for unloads, moves and container changes this long at most.
        static constexpr auto REPLY_WATCH = std::chrono::seconds(120);

        // Turns the object of argBinding (NarratorObject::capture) into an NPC named argName with argBio, and sends
        // npc.add. argPrivate keeps it heard by the player only; argVoice is a generic vanilla voice type (such as
        // "maleeventoned"), or empty for a random one the server picks. Returns the reason shown to the player when it
        // is refused, or an empty string once it is queued. An object that is already an NPC is refused. One the
        // server then refuses is dropped from the save, so the player can try again after the next load.
        static std::string create(const LoadSession& argSession, const nlohmann::json& argBinding, std::string argName, std::string argBio,
            bool argPrivate, const std::string& argVoice);

        // True when argBinding already belongs to an object NPC of this save, so the item list leaves it out.
        static bool isBound(const nlohmann::json& argBinding);

        // Registers every saved object NPC whose exact reference resolves in this load (session ready). One that does
        // not resolve yet is kept, never deleted, and registers once it loads or is held.
        static void registerAll();

        // Game thread, during registration checks after loads and cell changes.
        static void refreshNames();

        // The Make this an NPC lesser power of CHIM.esp (plugin/build_object_npc_records.py), or null when this load
        // order's CHIM.esp lacks its records.
        static RE::SpellItem* powerSpell();

        // Game thread, on a ready load: gives the player the power once. Without its records it says so in the log.
        static void grantPower();

        // The object NPC the player addresses now: under the crosshair, held, or the object the paused chat opened on
        // (argSelection). Nothing when none is.
        static std::optional<ObjectNpcPresence> addressed(const NarratorObjectSelection* argSelection, bool argAllowHeld);

        // Object NPCs loaded within argRadius of the player, or held, for actors.present and event witnesses.
        static std::vector<ObjectNpcPresence> around(float argRadius);

        // The reference that voices object NPC argSpeakerId (its world object, or the player while held) and its name;
        // nullptr when argSpeakerId is no object NPC present in this load.
        static RE::TESObjectREFR* speaker(RE::FormID argSpeakerId, std::string& argName);

        // A line was sent to argObject in argSession: its reply is cancelled if the object unloads, moves or its base
        // changes container before the reply ends or REPLY_WATCH passes. A newer line replaces the watch.
        static void watchReply(const ObjectNpcPresence& argObject, const LoadSession& argSession);

        // Any thread, plain IDs only: argReference was unloaded or detached, or a reference of argBase changed
        // container. Cancels the watched reply and its playback when it matches, and ends a Rechat exchange whose
        // audience holds that object (DialogueResults::onObjectChanged).
        static void onObjectChanged(RE::FormID argReference, RE::FormID argBase);

        // Any thread, plain IDs only: the player dropped an item of argBase, as reference argHandle (0 when the event
        // names none). When the dropped reference carries the name of an object NPC the player was carrying, that NPC
        // lives on it from now on.
        static void onDropped(RE::RefHandle argHandle, RE::FormID argBase);

        // How far from the player a dropped item is looked for when the drop event names no reference.
        static constexpr float DROP_DISTANCE = 1024.0f;

        // Any thread: the server's stored settings of an object NPC ({"private": bool, "talk_while_carried": bool}),
        // from an npc.add.result (argRid) or an npc.settings push after the NPC editor saved them (argCharacterId).
        // They replace the saved ones; the entry is found by its character ID when known, else by argRid.
        static void applySettings(std::int64_t argCharacterId, const std::string& argRid, const nlohmann::json& argSettings);

        // Any thread: a line of object NPC argSpeakerId ended, so its reply no longer needs watching.
        static void onLineEnded(RE::FormID argSpeakerId);

        // Co-save: writes {binding, name, bio, character_id, private, talk_while_carried, voice, moved} of every object
        // NPC of this save.
        static void write(SKSE::SerializationInterface& argInterface);

        // Co-save: reads the object NPCs of the save being loaded.
        static void read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength);

        // Forgets every object NPC and the watch: another game is about to load or start.
        static void reset();

    private:
        // One saved object NPC. rid is this load's runtime ID of its reference, filled once it resolved.
        struct Entry {
            nlohmann::json binding;
            std::string    name;
            std::string    bio;
            std::int64_t   characterId = 0;
            std::string    rid;
            std::string    previousName;
            bool           isPrivate = false;
            // False when the NPC editor turned off Talk while carried: carried, it is not present and never answers.
            bool           talkWhileCarried = true;
            // The voice type the player picked; empty when the server chose one at random.
            std::string    voice;
            // The binding of the reference made when the player dropped the item, or null while the NPC is still on
            // (or carried from) its original reference. binding stays the NPC's identity either way.
            nlohmann::json moved;
        };

        // The reply being watched, by plain IDs and the load it belongs to.
        struct Watch {
            RE::FormID                            reference = 0;
            RE::FormID                            base = 0;
            RE::FormID                            location = 0;
            std::uint64_t                         epoch = 0;
            std::chrono::steady_clock::time_point deadline;
        };

        // The binding of the reference argEntry lies on or was carried from: its dropped reference, or its original.
        static const nlohmann::json& place(const Entry& argEntry);

        // Game thread: where argEntry is now, or nothing when it is not loaded and not held.
        static std::optional<ObjectNpcPresence> presence(const Entry& argEntry);

        // Game thread: sends npc.add for argEntry, found as argReference/argBase, and remembers its rid.
        static bool registerEntry(Entry& argEntry, RE::FormID argReference, RE::FormID argBase);

        // Game thread, mutex held: registers argEntry once its exact reference resolves in this load. True once it has.
        static bool resolve(Entry& argEntry);

        // Mutex held: removes entries the server refused before ever accepting them.
        static void dropRefused();

        static inline std::mutex           mutex;
        static inline std::vector<Entry>   entries;
        static inline std::optional<Watch> watch;
    };
}
