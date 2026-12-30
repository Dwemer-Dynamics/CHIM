cmake_minimum_required(VERSION 3.24)

project(CHIM VERSION 4.0.3 LANGUAGES CXX)

if(PROJECT_SOURCE_DIR STREQUAL PROJECT_BINARY_DIR)
	message(FATAL_ERROR "Use a build directory outside the source tree.")
endif()

if(NOT WIN32 OR NOT CMAKE_SIZEOF_VOID_P EQUAL 8)
	message(FATAL_ERROR "chim.dll requires a Windows x64 toolchain.")
endif()

include(FetchContent)

# cpp-httplib v0.70.0, pinned to an immutable commit. Optional TLS and
# compression backends are disabled so only plain http:// and ws:// are compiled in.
set(HTTPLIB_USE_OPENSSL_IF_AVAILABLE OFF)
set(HTTPLIB_USE_WOLFSSL_IF_AVAILABLE OFF)
set(HTTPLIB_USE_MBEDTLS_IF_AVAILABLE OFF)
set(HTTPLIB_USE_ZLIB_IF_AVAILABLE OFF)
set(HTTPLIB_USE_BROTLI_IF_AVAILABLE OFF)
set(HTTPLIB_USE_ZSTD_IF_AVAILABLE OFF)
set(HTTPLIB_INSTALL OFF)
FetchContent_Declare(
	httplib
	GIT_REPOSITORY https://github.com/yhirose/cpp-httplib.git
	GIT_TAG 1f59c57662156cc07bd7638b68534d90b430dff1
)
FetchContent_MakeAvailable(httplib)

# nlohmann/json v3.12.0 (MIT), pinned to an immutable commit. Header-only.
set(JSON_BuildTests OFF CACHE INTERNAL "")
set(JSON_Install OFF CACHE INTERNAL "")
FetchContent_Declare(
	nlohmann_json
	GIT_REPOSITORY https://github.com/nlohmann/json.git
	GIT_TAG 55f93686c01528224f448c19128836e7df245f72
)
FetchContent_MakeAvailable(nlohmann_json)

# libfvad (BSD-3-Clause), the WebRTC voice activity detector as a small C library, pinned to an
# immutable commit (master, 2024-02-19). Open mic uses it to tell speech from other sounds.
FetchContent_Declare(
	libfvad
	GIT_REPOSITORY https://github.com/dpirch/libfvad.git
	GIT_TAG 532ab666c20d3cfda38bca63abbb0f152706c369
)
FetchContent_MakeAvailable(libfvad)

# CommonLibSSE-NG v20.1.0, pinned. The maintained fork lives in alandtse/CommonLibVR (branch ng).
# Its spdlog, rapidcsv and directxtk dependencies come from the vcpkg manifest in this repository.
set(BUILD_TESTS OFF)
FetchContent_Declare(
	commonlibsse
	GIT_REPOSITORY https://github.com/alandtse/CommonLibVR.git
	GIT_TAG ea5d53a6422ac604d8dbfaf245c09775ea8a9445
)
FetchContent_MakeAvailable(commonlibsse)
include("${commonlibsse_SOURCE_DIR}/cmake/CommonLibSSE.cmake")

# Network code (HTTP API and WebSocket). It is a separate library because cpp-httplib needs
# Windows 10 headers, while CommonLibSSE-NG defines _WIN32_WINNT for Windows 7 on every target
# that links it. This library has no CommonLibSSE or game dependency.
find_package(spdlog CONFIG REQUIRED)
add_library(
	chim_net STATIC
	src/net/ApiClient.cpp src/net/ApiClient.h
	src/net/NetworkSelfTest.cpp src/net/NetworkSelfTest.h
	src/net/ServerSocket.cpp src/net/ServerSocket.h
)
target_compile_features(chim_net PUBLIC cxx_std_23)
target_include_directories(chim_net PUBLIC src)
target_link_libraries(chim_net PUBLIC nlohmann_json::nlohmann_json PRIVATE httplib::httplib spdlog::spdlog)
target_compile_definitions(
	chim_net
	PRIVATE
		_WIN32_WINNT=0x0A00 NOMINMAX WIN32_LEAN_AND_MEAN
		# Bounds for the server socket: largest accepted frame and how long a close may take.
		CPPHTTPLIB_WEBSOCKET_MAX_PAYLOAD_LENGTH=65536
		CPPHTTPLIB_WEBSOCKET_CLOSE_TIMEOUT_SECOND=1
)
target_compile_options(chim_net PRIVATE /utf-8 /permissive- /W4)

# Voice playback (XAudio2 and X3DAudio), WAV parsing, microphone capture (WASAPI, through ole32
# only) and open mic speech detection (libfvad). Separate for the same reason as chim_net: XAudio2
# needs Windows 10 headers. No CommonLibSSE or game dependency.
add_library(
	chim_audio STATIC
	src/audio/AudioManager.cpp src/audio/AudioManager.h
	src/audio/WavData.cpp src/audio/WavData.h
	src/audio/Microphone.cpp src/audio/Microphone.h
	src/audio/SpeechSegmenter.cpp src/audio/SpeechSegmenter.h
)
target_compile_features(chim_audio PUBLIC cxx_std_23)
target_include_directories(chim_audio PUBLIC src)
target_link_libraries(chim_audio PRIVATE spdlog::spdlog xaudio2 ole32 fvad)
target_compile_definitions(chim_audio PRIVATE _WIN32_WINNT=0x0A00 NOMINMAX WIN32_LEAN_AND_MEAN)
target_compile_options(chim_audio PRIVATE /utf-8 /permissive- /W4)

# Background Life terrain tiles: DDS decoding (DirectXTex), hill shading and JPEG encoding (WIC); and the
# game's local map image: its Direct3D 11 readback and JPEG encoding. Separate for the same reason as
# chim_net: Direct3D 11, DirectXTex and WIC need Windows 10 headers. No CommonLibSSE or game dependency.
find_package(directxtex CONFIG REQUIRED)
add_library(
	chim_terrain STATIC
	src/features/bgl/TerrainTile.cpp src/features/bgl/TerrainTile.h
	src/features/bgl/LocalMapImage.cpp src/features/bgl/LocalMapImage.h
)
target_compile_features(chim_terrain PUBLIC cxx_std_23)
target_include_directories(chim_terrain PUBLIC src)
target_link_libraries(chim_terrain PRIVATE Microsoft::DirectXTex windowscodecs ole32 oleaut32)
target_compile_definitions(chim_terrain PRIVATE _WIN32_WINNT=0x0A00 NOMINMAX WIN32_LEAN_AND_MEAN)
target_compile_options(chim_terrain PRIVATE /utf-8 /permissive- /W4)

# skqe (github.com/cecell/skyrim-query-engine, GPL-3.0), a Skyrim plugin file reader, pinned to an immutable commit
# (skqe 0.98). It reads the navmeshes, their links and the load doors of the plugin files for the Background Life navmesh graph,
# and the faction and location editor IDs (PluginEditorIds). Only the library
# target linked below is built (EXCLUDE_FROM_ALL). SKQE_DYNAMIC_CRT: skqe defaults to the static CRT, chim.dll uses /MD.
# SKQE_MIMALLOC=OFF: its allocator is for its own executables. Its headers are system headers here, so /W4 below
# reports chim's own code only. Notices: THIRD_PARTY_NOTICES.md.
set(SKQE_DYNAMIC_CRT ON CACHE BOOL "" FORCE)
set(SKQE_MIMALLOC OFF CACHE STRING "" FORCE)
FetchContent_Declare(
	skqe
	GIT_REPOSITORY https://github.com/cecell/skyrim-query-engine.git
	GIT_TAG a4a20bfdf953d51cf34364ab53f69d1e72e176d1
	EXCLUDE_FROM_ALL
)
FetchContent_MakeAvailable(skqe)
set_target_properties(skqe PROPERTIES INTERFACE_SYSTEM_INCLUDE_DIRECTORIES "${skqe_SOURCE_DIR}/src")
# The three patterns the navmesh reader needs (NAVM.NVNM, NAVI.NVMI, REFR.XTEL), taken from skqe's catalog at configure
# time and built into the DLL as text, so the game needs no patterns.json (1.2 MB) at run time.
file(READ "${skqe_SOURCE_DIR}/data/patterns.json" SKQE_PATTERNS_TEXT)
string(JSON SKQE_NVNM_PATTERN GET "${SKQE_PATTERNS_TEXT}" "NAVM.NVNM")
string(JSON SKQE_NVMI_PATTERN GET "${SKQE_PATTERNS_TEXT}" "NAVI.NVMI")
string(JSON SKQE_XTEL_PATTERN GET "${SKQE_PATTERNS_TEXT}" "REFR.XTEL")
unset(SKQE_PATTERNS_TEXT)
file(CONFIGURE OUTPUT "${CMAKE_CURRENT_BINARY_DIR}/generated/navmesh/NavmeshPattern.h" @ONLY CONTENT
	"#pragma once\n// Generated by CMakeLists.txt from skqe's data/patterns.json (keys NAVM.NVNM, NAVI.NVMI, REFR.XTEL). Do not edit.\ninline constexpr const char* NAVMESH_NVNM_PATTERN = R\"skqe(@SKQE_NVNM_PATTERN@)skqe\";\ninline constexpr const char* NAVMESH_NVMI_PATTERN = R\"skqe(@SKQE_NVMI_PATTERN@)skqe\";\ninline constexpr const char* NAVMESH_XTEL_PATTERN = R\"skqe(@SKQE_XTEL_PATTERN@)skqe\";\n")

# Background Life navmesh graph read from the plugin files with skqe. Separate so skqe's headers and its C++17
# library stay out of the game code; no CommonLibSSE or game dependency.
add_library(
	chim_navmesh STATIC
	src/features/bgl/NavmeshLinks.cpp src/features/bgl/NavmeshLinks.h
)
target_compile_features(chim_navmesh PUBLIC cxx_std_23)
target_include_directories(chim_navmesh PUBLIC src PRIVATE "${CMAKE_CURRENT_BINARY_DIR}/generated/navmesh")
target_link_libraries(chim_navmesh PRIVATE skqe spdlog::spdlog)
target_compile_definitions(chim_navmesh PRIVATE NOMINMAX WIN32_LEAN_AND_MEAN)
target_compile_options(chim_navmesh PRIVATE /utf-8 /permissive- /W4)

# The documented chim.ini, built into chim.dll as bytes (LF line ends) so the DLL can write it on the first
# start: the installer ships no chim.ini, which a mod manager reinstall would replace. Data/SKSE/Plugins/chim.ini
# stays the only copy to edit; changing it configures again.
set(CHIM_DEFAULT_INI "${PROJECT_SOURCE_DIR}/Data/SKSE/Plugins/chim.ini")
set_property(DIRECTORY APPEND PROPERTY CMAKE_CONFIGURE_DEPENDS "${CHIM_DEFAULT_INI}")
file(READ "${CHIM_DEFAULT_INI}" CHIM_DEFAULT_INI_TEXT)
string(REPLACE "\r" "" CHIM_DEFAULT_INI_TEXT "${CHIM_DEFAULT_INI_TEXT}")
string(HEX "${CHIM_DEFAULT_INI_TEXT}" CHIM_DEFAULT_INI_BYTES)
string(REGEX REPLACE "([0-9a-f][0-9a-f])" "0x\\1," CHIM_DEFAULT_INI_BYTES "${CHIM_DEFAULT_INI_BYTES}")
unset(CHIM_DEFAULT_INI_TEXT)
file(CONFIGURE OUTPUT "${CMAKE_CURRENT_BINARY_DIR}/generated/ini/DefaultIniText.h" @ONLY CONTENT
	"#pragma once\n// Generated by CMakeLists.txt from Data/SKSE/Plugins/chim.ini. Do not edit.\ninline constexpr unsigned char DEFAULT_INI_BYTES[] = {@CHIM_DEFAULT_INI_BYTES@};\n")
unset(CHIM_DEFAULT_INI_BYTES)

# add_commonlibsse_plugin generates the SKSE plugin declaration (name and version).
add_commonlibsse_plugin(
	chim
	NAME CHIM
	VERSION ${PROJECT_VERSION}
	SOURCES
		src/plugin.cpp
		src/core/Config.cpp src/core/Config.h
		src/core/DefaultIni.cpp src/core/DefaultIni.h
		src/core/Log.cpp src/core/Log.h
		src/core/AgentRegistry.cpp src/core/AgentRegistry.h
		src/core/Text.h
		src/core/NamedStackOrder.h
		src/core/Uuid.h
		src/core/SpellSupport.h
		src/core/LoadEpoch.h
		src/skyrim/GameEvents.cpp src/skyrim/GameEvents.h
		src/skyrim/MissingEvents.h
		src/skyrim/Subtitles.cpp src/skyrim/Subtitles.h
		src/skyrim/ActorInventory.cpp src/skyrim/ActorInventory.h
		src/skyrim/DrinkAnimation.cpp src/skyrim/DrinkAnimation.h
		src/skyrim/ActorCondition.cpp src/skyrim/ActorCondition.h
		src/skyrim/SpeakerEligibility.cpp src/skyrim/SpeakerEligibility.h
		src/skyrim/MenuTargets.cpp src/skyrim/MenuTargets.h
		src/skyrim/CodePatch.h
		src/skyrim/BookMenuPatch.cpp src/skyrim/BookMenuPatch.h
		src/skyrim/NearbyLooseItems.cpp src/skyrim/NearbyLooseItems.h
		src/skyrim/PlayerGrab.cpp src/skyrim/PlayerGrab.h
		src/skyrim/Crosshair.cpp src/skyrim/Crosshair.h
		src/skyrim/LoadedCells.cpp src/skyrim/LoadedCells.h
		src/skyrim/SeatFinder.cpp src/skyrim/SeatFinder.h
		src/skyrim/PlayerFollowers.cpp src/skyrim/PlayerFollowers.h
		src/skyrim/PluginForms.cpp src/skyrim/PluginForms.h
	src/skyrim/ActorSpells.cpp src/skyrim/ActorSpells.h
    src/skyrim/ActorSkills.cpp src/skyrim/ActorSkills.h
    src/skyrim/QuestJournal.cpp src/skyrim/QuestJournal.h
    src/skyrim/QuestDialogue.cpp src/skyrim/QuestDialogue.h
	src/skyrim/ActorEffects.cpp src/skyrim/ActorEffects.h
	src/skyrim/ActorFactions.cpp src/skyrim/ActorFactions.h
	src/skyrim/GuardBounty.cpp src/skyrim/GuardBounty.h
		src/skyrim/WorldObservation.cpp src/skyrim/WorldObservation.h
		src/skyrim/ActorPosition.cpp src/skyrim/ActorPosition.h
		src/skyrim/Papyrus.cpp src/skyrim/Papyrus.h
		src/skyrim/ActorApproach.cpp src/skyrim/ActorApproach.h
		src/skyrim/LoadDoors.cpp src/skyrim/LoadDoors.h
		src/skyrim/QuestAliasHelpers.cpp src/skyrim/QuestAliasHelpers.h
		src/features/references/PluginEditorIds.cpp src/features/references/PluginEditorIds.h
		src/features/references/ReferenceResolver.cpp src/features/references/ReferenceResolver.h
		src/features/rpc/RpcDispatcher.cpp src/features/rpc/RpcDispatcher.h
		src/features/rpc/NearbyItemRpc.cpp src/features/rpc/NearbyItemRpc.h
		src/features/rpc/InventoryRpc.cpp src/features/rpc/InventoryRpc.h
		src/features/rpc/NpcTravelRpc.cpp src/features/rpc/NpcTravelRpc.h
		src/features/rpc/BookLookupRpc.cpp src/features/rpc/BookLookupRpc.h
		src/features/rpc/BookTitleMatch.cpp src/features/rpc/BookTitleMatch.h
		src/features/rpc/BglPositionRpc.cpp src/features/rpc/BglPositionRpc.h
		src/features/rpc/GameStateRpc.cpp src/features/rpc/GameStateRpc.h
		src/features/rpc/QuestProgressRpc.cpp src/features/rpc/QuestProgressRpc.h
		src/features/rpc/ActiveQuestsRpc.cpp src/features/rpc/ActiveQuestsRpc.h
		src/features/npcs/CharacterCreator.cpp src/features/npcs/CharacterCreator.h src/features/npcs/CharacterAssets.h
		src/features/npcs/CreatorPreviews.cpp src/features/npcs/CreatorPreviews.h
		src/features/quests/QuestAssets.cpp src/features/quests/QuestAssets.h
		src/features/quests/QuestProgress.cpp src/features/quests/QuestProgress.h
		src/features/quests/QuestObjectiveComments.cpp src/features/quests/QuestObjectiveComments.h src/features/quests/QuestCommentQueue.h
		src/features/quests/ObjectiveTransition.h
		src/features/quests/QuestObjectiveLookup.cpp src/features/quests/QuestObjectiveLookup.h
		src/features/quests/QuestMemory.cpp src/features/quests/QuestMemory.h
		src/features/quests/VanillaQuestDialogue.cpp src/features/quests/VanillaQuestDialogue.h
		src/features/quests/QuestMilestoneWatch.cpp src/features/quests/QuestMilestoneWatch.h
		src/features/quests/QuestMilestones.cpp src/features/quests/QuestMilestones.h
		src/features/quests/QuestStop.cpp src/features/quests/QuestStop.h
		src/features/bgl/BglRoster.cpp src/features/bgl/BglRoster.h
		src/features/bgl/BglMerchantRestock.cpp src/features/bgl/BglMerchantRestock.h
		src/features/bgl/BglPlaces.cpp src/features/bgl/BglPlaces.h
		src/features/bgl/TravelDestinations.cpp src/features/bgl/TravelDestinations.h
		src/features/bgl/BglTerrain.cpp src/features/bgl/BglTerrain.h
		src/features/bgl/BglMapTiles.cpp src/features/bgl/BglMapTiles.h
		src/features/bgl/BglNavGraph.cpp src/features/bgl/BglNavGraph.h
		src/skyrim/WorldLod.cpp src/skyrim/WorldLod.h
		src/features/bgl/BglLocalMap.cpp src/features/bgl/BglLocalMap.h
		src/features/bgl/BglDrive.cpp src/features/bgl/BglDrive.h
		src/features/bgl/BglAssignmentScope.cpp src/features/bgl/BglAssignmentScope.h
		src/features/schedule/ScheduleTask.cpp src/features/schedule/ScheduleTask.h
		src/features/schedule/NpcPlanRpc.cpp src/features/schedule/NpcPlanRpc.h
		src/features/script/ScriptRpc.cpp src/features/script/ScriptRpc.h
		src/features/rpc/ScheduleClockRpc.cpp src/features/rpc/ScheduleClockRpc.h
		src/features/bgl/BglEconomyRpc.cpp src/features/bgl/BglEconomyRpc.h
		src/features/bgl/BglNearbyRpc.cpp src/features/bgl/BglNearbyRpc.h
		src/features/bgl/BglLetterCourier.cpp src/features/bgl/BglLetterCourier.h
		src/features/bgl/BglLetterNotes.cpp src/features/bgl/BglLetterNotes.h
		src/features/books/PhysicalDiaries.cpp src/features/books/PhysicalDiaries.h
		src/features/npcs/NpcRegistration.cpp src/features/npcs/NpcRegistration.h
		src/features/npcs/NpcTravel.cpp src/features/npcs/NpcTravel.h
		src/features/npcs/ObjectNpcs.cpp src/features/npcs/ObjectNpcs.h
		src/features/orders/CompanionOrders.cpp src/features/orders/CompanionOrders.h
		src/features/orders/MakeFollower.cpp src/features/orders/MakeFollower.h
		src/features/orders/FollowActor.cpp src/features/orders/FollowActor.h
		src/features/dialogue/CombatActions.cpp src/features/dialogue/CombatActions.h
		src/features/dialogue/VampireFeed.cpp src/features/dialogue/VampireFeed.h
		src/features/orders/FollowPace.cpp src/features/orders/FollowPace.h
		src/features/orders/OrderQuest.cpp src/features/orders/OrderQuest.h
		src/features/orders/SeatOrder.cpp src/features/orders/SeatOrder.h
		src/features/orders/SleepOrder.cpp src/features/orders/SleepOrder.h
		src/features/trading/ConfirmedTrading.cpp src/features/trading/ConfirmedTrading.h
		src/features/trading/TradeTransfer.cpp src/features/trading/TradeTransfer.h
		src/features/trading/RoomRentalBed.cpp src/features/trading/RoomRentalBed.h
		src/features/trading/RoomRental.cpp src/features/trading/RoomRental.h
		src/features/trading/CarriageDestinations.cpp src/features/trading/CarriageDestinations.h
		src/features/trading/CarriageTravel.cpp src/features/trading/CarriageTravel.h
		src/features/trading/HireCarriage.cpp src/features/trading/HireCarriage.h
		src/features/saves/SaveState.cpp src/features/saves/SaveState.h
		src/features/saves/RollbackPrompt.cpp src/features/saves/RollbackPrompt.h
		src/features/context/ContextEvents.cpp src/features/context/ContextEvents.h
		src/features/context/VanillaDialogue.cpp src/features/context/VanillaDialogue.h
		src/features/context/ActionEvents.cpp src/features/context/ActionEvents.h
		src/features/context/DetailEvents.cpp src/features/context/DetailEvents.h
		src/features/context/CrimeEvents.cpp src/features/context/CrimeEvents.h
		src/features/context/KillDetails.cpp src/features/context/KillDetails.h
		src/features/context/Reanimations.cpp src/features/context/Reanimations.h
		src/features/context/DrunkActors.cpp src/features/context/DrunkActors.h
		src/features/context/FollowerParty.cpp src/features/context/FollowerParty.h
		src/features/context/Resurrections.cpp src/features/context/Resurrections.h
		src/features/context/SmartWait.cpp src/features/context/SmartWait.h
		src/features/songs/PlayerSong.cpp src/features/songs/PlayerSong.h
		src/features/context/ContainerMenuPatch.cpp src/features/context/ContainerMenuPatch.h
		src/features/context/ItemEvents.cpp src/features/context/ItemEvents.h
		src/features/books/BookReads.cpp src/features/books/BookReads.h
		src/features/connection/ConnectionNotice.cpp src/features/connection/ConnectionNotice.h
		src/features/connection/ServerHandshake.cpp src/features/connection/ServerHandshake.h
		src/features/speech/LipSync.cpp src/features/speech/LipSync.h
		src/features/speech/SpeakerManager.cpp src/features/speech/SpeakerManager.h
		src/features/speech/ResolvedGesture.cpp src/features/speech/ResolvedGesture.h
		src/features/speech/NamedGesture.cpp src/features/speech/NamedGesture.h
		src/features/speech/FacialAnimation.cpp src/features/speech/FacialAnimation.h src/features/speech/BFA_API.h
		src/features/speech/VanillaVoiceMute.cpp src/features/speech/VanillaVoiceMute.h
		src/features/speech/HeadTracking.cpp src/features/speech/HeadTracking.h
		src/features/speech/MouthBusy.cpp src/features/speech/MouthBusy.h
		src/features/plugins/ActorLocks.cpp src/features/plugins/ActorLocks.h
		src/features/speech/MenuVoice.cpp src/features/speech/MenuVoice.h
		src/features/speech/SilentLineVoice.cpp src/features/speech/SilentLineVoice.h
		src/features/dialogue/DialogueResults.cpp src/features/dialogue/DialogueResults.h
		src/features/dialogue/PlayerAttention.cpp src/features/dialogue/PlayerAttention.h
		src/features/dialogue/DirectorScenePlayback.cpp src/features/dialogue/DirectorScenePlayback.h
		src/features/dialogue/DirectorSceneRequest.cpp src/features/dialogue/DirectorSceneRequest.h
		src/features/dialogue/DirectorSceneActions.cpp src/features/dialogue/DirectorSceneActions.h
		src/features/dialogue/DialogueRequests.cpp src/features/dialogue/DialogueRequests.h
		src/features/dialogue/PlayerLineDelivery.cpp src/features/dialogue/PlayerLineDelivery.h
		src/features/dialogue/InventoryDetail.cpp src/features/dialogue/InventoryDetail.h
		src/features/dialogue/DialogueActions.cpp src/features/dialogue/DialogueActions.h
		src/features/dialogue/EndConversation.cpp src/features/dialogue/EndConversation.h
		src/features/dialogue/SheatheWeapon.cpp src/features/dialogue/SheatheWeapon.h
		src/features/dialogue/OpenInventory.cpp src/features/dialogue/OpenInventory.h
		src/features/dialogue/Training.cpp src/features/dialogue/Training.h
		src/features/dialogue/ComeCloser.cpp src/features/dialogue/ComeCloser.h
		src/features/dialogue/EquipGear.cpp src/features/dialogue/EquipGear.h
		src/features/dialogue/ConsumeItem.cpp src/features/dialogue/ConsumeItem.h
		src/features/dialogue/ConsumeSelection.cpp src/features/dialogue/ConsumeSelection.h
		src/features/dialogue/Toast.cpp src/features/dialogue/Toast.h
		src/features/dialogue/ForgiveCrime.cpp src/features/dialogue/ForgiveCrime.h
		src/features/dialogue/CrimeGoldBinding.cpp src/features/dialogue/CrimeGoldBinding.h
		src/features/dialogue/AddBounty.cpp src/features/dialogue/AddBounty.h
		src/features/dialogue/PayBounty.cpp src/features/dialogue/PayBounty.h
		src/features/dialogue/GiveGoldTo.cpp src/features/dialogue/GiveGoldTo.h
		src/features/dialogue/GiveItemTo.cpp src/features/dialogue/GiveItemTo.h
		src/features/dialogue/NpcTasks.cpp src/features/dialogue/NpcTasks.h
		src/features/dialogue/TakeHeldItem.cpp src/features/dialogue/TakeHeldItem.h
		src/features/dialogue/PickUpItem.cpp src/features/dialogue/PickUpItem.h
		src/features/dialogue/GoThrough.cpp src/features/dialogue/GoThrough.h
		src/features/dialogue/ArrestPlayer.cpp src/features/dialogue/ArrestPlayer.h
		src/features/dialogue/ActionReceipts.cpp src/features/dialogue/ActionReceipts.h
		src/features/actions/CastSpellOffer.cpp src/features/actions/CastSpellOffer.h
		src/features/actions/CastSpellOfferRows.cpp src/features/actions/CastSpellOfferRows.h
		src/features/actions/CastSpellRequest.cpp src/features/actions/CastSpellRequest.h
		src/features/actions/CastSpellCapture.cpp src/features/actions/CastSpellCapture.h
		src/features/actions/CastSpellReceipt.cpp src/features/actions/CastSpellReceipt.h
		src/features/actions/CastSpellExecute.cpp src/features/actions/CastSpellExecute.h
		src/features/interact/InteractActions.cpp src/features/interact/InteractActions.h
		src/features/interact/InteractRun.cpp src/features/interact/InteractRun.h
		src/features/interact/InteractEffects.cpp src/features/interact/InteractEffects.h
		src/features/interact/InteractCompositions.cpp src/features/interact/InteractCompositions.h
		src/features/interact/InteractExecutors.cpp src/features/interact/InteractExecutors.h
		src/features/interact/InteractSnapshot.cpp src/features/interact/InteractSnapshot.h
		src/features/interact/InteractPower.cpp src/features/interact/InteractPower.h
		src/features/interact/InventoryGrab.cpp src/features/interact/InventoryGrab.h
		src/features/dialogue/DialogueTargetEquipment.cpp src/features/dialogue/DialogueTargetEquipment.h
		src/features/dialogue/CompanionComment.cpp
		src/features/dialogue/CombatBark.cpp src/features/dialogue/CombatBark.h
		src/features/dialogue/ConversationManners.cpp src/features/dialogue/ConversationManners.h
		src/features/dialogue/OpenMic.cpp src/features/dialogue/OpenMic.h
		src/features/dialogue/PushToTalk.cpp src/features/dialogue/PushToTalk.h
		src/features/vision/WindowCapture.cpp src/features/vision/WindowCapture.h
		src/features/vision/InterfaceHide.cpp src/features/vision/InterfaceHide.h
		src/features/vision/Soulgaze.cpp src/features/vision/Soulgaze.h
		src/features/vision/SoulgazeKey.cpp src/features/vision/SoulgazeKey.h
		src/features/vision/NpcPerception.cpp src/features/vision/NpcPerception.h
		src/features/vision/PerceptionView.cpp src/features/vision/PerceptionView.h
		src/features/vision/ManualCapture.cpp src/features/vision/ManualCapture.h
		src/features/vision/AutoPortraits.cpp src/features/vision/AutoPortraits.h
		src/features/vision/ItemDescriptions.cpp src/features/vision/ItemDescriptions.h
		src/features/vision/UseSoulGaze.cpp src/features/vision/UseSoulGaze.h
		src/features/vision/BackgroundVision.cpp src/features/vision/BackgroundVision.h
		src/skyrim/ActorsInView.cpp src/skyrim/ActorsInView.h
		src/skyrim/Phantasm.cpp src/skyrim/Phantasm.h
		src/skyrim/NpcSurroundings.cpp src/skyrim/NpcSurroundings.h
		src/skyrim/PerceptionScan.cpp src/skyrim/PerceptionScan.h
		src/skyrim/ActorActivity.cpp src/skyrim/ActorActivity.h
		src/skyrim/VisibleGear.cpp src/skyrim/VisibleGear.h
		src/features/dialogue/SceneObservation.cpp src/features/dialogue/SceneObservation.h
		src/features/voices/VoiceExport.cpp src/features/voices/VoiceExport.h src/features/voices/VoiceSampleList.h
		src/features/voices/VoiceArchiveIndex.cpp src/features/voices/VoiceArchiveIndex.h
		src/features/factions/FactionExport.cpp src/features/factions/FactionExport.h
		src/features/init/InitializeChim.cpp src/features/init/InitializeChim.h
		src/features/locations/LocationExport.cpp src/features/locations/LocationExport.h
		src/features/locations/MapIconSync.cpp src/features/locations/MapIconSync.h
		src/features/locations/NamedPlaces.cpp src/features/locations/NamedPlaces.h
		src/ui/ChatView.cpp src/ui/ChatView.h
		src/ui/ChatViewCommands.cpp
		src/ui/ChatViewContext.cpp
		src/ui/ChatViewConversation.cpp
		src/ui/ChatViewInternal.h
		src/ui/ChatViewSettings.cpp
		src/ui/ChatProfilePanel.cpp src/ui/ChatProfilePanel.h
		src/ui/NpcSettings.cpp src/ui/NpcSettings.h
		src/ui/UtilitiesView.cpp src/ui/UtilitiesView.h
		src/ui/MasterMenuView.cpp src/ui/MasterMenuView.h
		src/ui/MasterMenuViewCommands.cpp
		src/ui/MasterMenuViewInternal.h
		src/ui/ChatEventDelete.cpp src/ui/ChatEventDelete.h
		src/ui/ChatHypnosis.cpp src/ui/ChatHypnosis.h
		src/ui/DiariesView.cpp src/ui/DiariesView.h
		src/ui/PluginsView.cpp src/ui/PluginsView.h
		src/ui/BackgroundLifeView.cpp src/ui/BackgroundLifeView.h
		src/ui/BackgroundLifeViewActions.cpp
		src/ui/BackgroundLifeViewInternal.h
		src/ui/BackgroundLifeViewMaps.cpp
		src/ui/BackgroundLifeViewRoster.cpp
		src/ui/BrowserView.cpp src/ui/BrowserView.h
		src/ui/StatusHudView.cpp src/ui/StatusHudView.h
		src/ui/ConfirmationView.cpp src/ui/ConfirmationView.h
		src/ui/InteractView.cpp src/ui/InteractView.h
		src/ui/InteractViewCommands.cpp
		src/ui/InteractViewInternal.h
		src/ui/InteractViewOffers.cpp
		src/ui/InteractViewResults.cpp
		src/features/vision/SoulgazeHandoff.cpp src/features/vision/SoulgazeHandoff.h
		src/ui/ConfigManagerView.cpp src/ui/ConfigManagerView.h
		src/ui/ConfigManagerViewFields.cpp
		src/ui/ConfigManagerViewGlobals.cpp
		src/ui/ConfigManagerViewInternal.h
		src/ui/ConfigManagerViewMcm.cpp
		src/ui/ConfigManagerViewNpcs.cpp
		src/ui/ConfigManagerViewProfiles.cpp
		src/ui/ConfigManagerViewRelations.cpp
		src/ui/ConfigManagerViewWrites.cpp
		src/ui/ViewSupport.h
		src/ui/UiHost.cpp src/ui/UiHost.h
		src/ui/UiHostBridge.h
		src/ui/UiHostCallbacks.cpp
		src/ui/UiHostPortraits.cpp
		src/ui/UiHostScale.cpp
		src/ui/UiHostViews.cpp
		src/ui/MagelightUI_API.h
		src/ui/PrismaUI_API.h
)
# CommonLibSSE-NG headers and the generated plugin declaration rely on a
# plugin precompiled header being present in every translation unit.
# Use only the interface declaration. The game owns the runtime and its lifetime.
set(vrHeader "${CMAKE_CURRENT_BINARY_DIR}/vr/openvr.h")
file(DOWNLOAD "https://raw.githubusercontent.com/ValveSoftware/openvr/v1.0.12/headers/openvr.h"
    "${vrHeader}" EXPECTED_HASH SHA256=b2e21b2cdbe4df61478176dd137f02e086b9ad25027dc1a2999b808a939bb471 TLS_VERIFY ON)
# Header only. The optional renderer is supplied by the player.
file(DOWNLOAD "https://raw.githubusercontent.com/Severause/Phantasm/b807b9a8577dec50082cbab1dca55b9a7f99a396/api/Phantasm_API.h"
    "${CMAKE_CURRENT_BINARY_DIR}/vr/Phantasm_API.h" EXPECTED_HASH SHA256=065bfa871f88035ba2235050662e7f8830729a4f6f720f076ca9f221ddaef16c TLS_VERIFY ON)
target_include_directories(chim SYSTEM PRIVATE "${CMAKE_CURRENT_BINARY_DIR}/vr")
target_sources(chim PRIVATE src/skyrim/VrHaptics.cpp src/skyrim/VrWrist.cpp)
target_link_libraries(chim PRIVATE gdiplus)
target_precompile_headers(chim PRIVATE src/PCH.h)
target_compile_features(chim PRIVATE cxx_std_23)
# CommonLibSSE-NG headers include the Windows SDK in the precompiled header, so the Windows settings
# the views need (wide API, no min/max macros) are set for the whole target.
target_compile_definitions(chim PRIVATE NOMINMAX WIN32_LEAN_AND_MEAN UNICODE _UNICODE)
set_source_files_properties(src/features/connection/ServerHandshake.cpp PROPERTIES
    COMPILE_DEFINITIONS "CHIM_PRODUCT_VERSION=\"${PROJECT_VERSION}\"")
target_include_directories(chim PRIVATE src "${CMAKE_CURRENT_BINARY_DIR}/generated/ini")
target_link_libraries(chim PRIVATE chim_net chim_audio chim_terrain chim_navmesh runtimeobject windowsapp windowscodecs ole32 crypt32 bcrypt)
target_sources(chim PRIVATE src/features/narrator/NarratorDialogue.cpp src/features/narrator/NarratorDialogue.h src/features/narrator/NarratorCheckpoint.h
	src/features/narrator/NarratorObject.cpp src/features/narrator/NarratorObject.h
	src/features/narrator/NarratorActions.cpp src/features/narrator/NarratorActions.h)
target_sources(chim PRIVATE src/features/assistant/AssistantDialogue.cpp src/features/assistant/AssistantDialogue.h
	src/features/assistant/ConsoleCommand.cpp src/features/assistant/ConsoleCommand.h)
target_sources(chim PRIVATE src/features/plugins/PluginScan.cpp src/features/plugins/PluginScan.h
	src/features/plugins/PluginSync.cpp src/features/plugins/PluginSync.h
	src/features/imports/AutoImportSync.cpp src/features/imports/AutoImportSync.h
	src/features/plugins/PluginApi.cpp src/features/plugins/PluginApi.h
	src/features/plugins/PluginActions.cpp src/features/plugins/PluginActions.h
	src/features/plugins/PluginRpc.cpp src/features/plugins/PluginRpc.h
	src/features/plugins/PluginTurns.cpp src/features/plugins/PluginTurns.h
	src/features/plugins/NpcOverrides.cpp src/features/plugins/NpcOverrides.h
	src/features/plugins/ChimCppApi.cpp src/features/plugins/ChimCppApi.h src/features/plugins/CHIM_API.h
	src/features/npcs/NpcControl.cpp src/features/npcs/NpcControl.h
	src/features/dev/TestInput.cpp src/features/dev/TestInput.h)
set_property(SOURCE src/features/vision/WindowCapture.cpp PROPERTY SKIP_PRECOMPILE_HEADERS ON)
target_compile_options(chim PRIVATE /utf-8 /permissive- /Zc:preprocessor)
set_target_properties(chim PROPERTIES OUTPUT_NAME chim)

# Checks resolved_gesture text without the game or chim.dll. Not deployed.
add_executable(chim_resolved_gesture_accept EXCLUDE_FROM_ALL
	tools/resolved_gesture_accept.cpp
	src/features/speech/ResolvedGesture.cpp
	src/features/speech/ResolvedGesture.h)
target_compile_features(chim_resolved_gesture_accept PRIVATE cxx_std_23)
target_include_directories(chim_resolved_gesture_accept PRIVATE src)
target_link_libraries(chim_resolved_gesture_accept PRIVATE nlohmann_json::nlohmann_json)
target_compile_definitions(chim_resolved_gesture_accept PRIVATE NOMINMAX WIN32_LEAN_AND_MEAN)
target_compile_options(chim_resolved_gesture_accept PRIVATE /utf-8 /permissive- /W4)

# Checks consume selection, binding and proof without the game or chim.dll. Not deployed.
add_executable(chim_consume_selection_accept EXCLUDE_FROM_ALL
	tools/consume_selection_accept.cpp
	src/features/dialogue/ConsumeSelection.cpp
	src/features/dialogue/ConsumeSelection.h)
target_compile_features(chim_consume_selection_accept PRIVATE cxx_std_23)
target_include_directories(chim_consume_selection_accept PRIVATE src)
target_link_libraries(chim_consume_selection_accept PRIVATE nlohmann_json::nlohmann_json)
target_compile_definitions(chim_consume_selection_accept PRIVATE NOMINMAX WIN32_LEAN_AND_MEAN)
target_compile_options(chim_consume_selection_accept PRIVATE /utf-8 /permissive- /W4)

# Checks ordinary Background Life assignment scope without the game or chim.dll. Not deployed.
add_executable(chim_bgl_assignment_accept EXCLUDE_FROM_ALL
	tools/bgl_assignment_accept.cpp
	src/features/bgl/BglAssignmentScope.cpp
	src/features/bgl/BglAssignmentScope.h
	src/core/Uuid.h)
target_compile_features(chim_bgl_assignment_accept PRIVATE cxx_std_23)
target_include_directories(chim_bgl_assignment_accept PRIVATE src)
target_link_libraries(chim_bgl_assignment_accept PRIVATE nlohmann_json::nlohmann_json)
target_compile_definitions(chim_bgl_assignment_accept PRIVATE NOMINMAX WIN32_LEAN_AND_MEAN)
target_compile_options(chim_bgl_assignment_accept PRIVATE /utf-8 /permissive- /W4)

# Checks Interact composition sequencing and receipt shape without the game or chim.dll. Not deployed.
add_executable(chim_interact_run_accept EXCLUDE_FROM_ALL
	tools/interact_run_accept.cpp
	src/features/interact/InteractRun.cpp
	src/features/interact/InteractRun.h)
target_compile_features(chim_interact_run_accept PRIVATE cxx_std_23)
target_include_directories(chim_interact_run_accept PRIVATE src)
target_link_libraries(chim_interact_run_accept PRIVATE nlohmann_json::nlohmann_json)
target_compile_definitions(chim_interact_run_accept PRIVATE NOMINMAX WIN32_LEAN_AND_MEAN)
target_compile_options(chim_interact_run_accept PRIVATE /utf-8 /permissive- /W4)

# Runs server Interact fixtures (a folder given as the first argument or CHIM_INTERACT_FIXTURES) through the client
# parsers, checks the free-text plan logic, and writes one client receipt per evidence kind. Not deployed.
add_executable(chim_interact_fixture_accept EXCLUDE_FROM_ALL
	tools/interact_fixture_accept.cpp
	src/features/interact/InteractRun.cpp
	src/features/interact/InteractRun.h)
target_compile_features(chim_interact_fixture_accept PRIVATE cxx_std_23)
target_include_directories(chim_interact_fixture_accept PRIVATE src)
target_link_libraries(chim_interact_fixture_accept PRIVATE nlohmann_json::nlohmann_json)
target_compile_definitions(chim_interact_fixture_accept PRIVATE NOMINMAX WIN32_LEAN_AND_MEAN)
target_compile_options(chim_interact_fixture_accept PRIVATE /utf-8 /permissive- /W4)

# Checks the known-spell offer object and its request binding without the game or chim.dll. Not deployed.
add_executable(chim_cast_spell_offer_accept EXCLUDE_FROM_ALL
	tools/cast_spell_offer_accept.cpp
	src/features/actions/CastSpellOffer.cpp
	src/features/actions/CastSpellOffer.h
	src/features/actions/CastSpellRequest.cpp
	src/features/actions/CastSpellRequest.h
	src/core/SpellSupport.h
	src/core/Uuid.h)
target_compile_features(chim_cast_spell_offer_accept PRIVATE cxx_std_23)
target_include_directories(chim_cast_spell_offer_accept PRIVATE src)
target_link_libraries(chim_cast_spell_offer_accept PRIVATE nlohmann_json::nlohmann_json)
target_compile_definitions(chim_cast_spell_offer_accept PRIVATE NOMINMAX WIN32_LEAN_AND_MEAN)
target_compile_options(chim_cast_spell_offer_accept PRIVATE /utf-8 /permissive- /W4)

# Checks known-spell selection parsing and receipt decisions without the game or chim.dll. Not deployed.
add_executable(chim_cast_spell_receipt_accept EXCLUDE_FROM_ALL
	tools/cast_spell_receipt_accept.cpp
	src/features/actions/CastSpellReceipt.cpp
	src/features/actions/CastSpellReceipt.h
	src/features/actions/CastSpellOffer.h
	src/core/SpellSupport.h)
target_compile_features(chim_cast_spell_receipt_accept PRIVATE cxx_std_23)
target_include_directories(chim_cast_spell_receipt_accept PRIVATE src)
target_link_libraries(chim_cast_spell_receipt_accept PRIVATE nlohmann_json::nlohmann_json)
target_compile_definitions(chim_cast_spell_receipt_accept PRIVATE NOMINMAX WIN32_LEAN_AND_MEAN)
target_compile_options(chim_cast_spell_receipt_accept PRIVATE /utf-8 /permissive- /W4)

# Checks the check-inventory detail object without the game or chim.dll. Not deployed.
add_executable(chim_inventory_detail_accept EXCLUDE_FROM_ALL
	tools/inventory_detail_accept.cpp
	src/features/dialogue/InventoryDetail.cpp
	src/features/dialogue/InventoryDetail.h
	src/core/NamedStackOrder.h)
target_compile_features(chim_inventory_detail_accept PRIVATE cxx_std_23)
target_include_directories(chim_inventory_detail_accept PRIVATE src)
target_link_libraries(chim_inventory_detail_accept PRIVATE nlohmann_json::nlohmann_json)
target_compile_definitions(chim_inventory_detail_accept PRIVATE NOMINMAX WIN32_LEAN_AND_MEAN)
target_compile_options(chim_inventory_detail_accept PRIVATE /utf-8 /permissive- /W4)

# Checks book title normalization and word matching without the game or chim.dll. Not deployed.
add_executable(chim_book_title_match_accept EXCLUDE_FROM_ALL
	tools/book_title_match_accept.cpp
	src/features/rpc/BookTitleMatch.cpp
	src/features/rpc/BookTitleMatch.h)
target_compile_features(chim_book_title_match_accept PRIVATE cxx_std_23)
target_include_directories(chim_book_title_match_accept PRIVATE src)
target_compile_definitions(chim_book_title_match_accept PRIVATE NOMINMAX WIN32_LEAN_AND_MEAN)
target_compile_options(chim_book_title_match_accept PRIVATE /utf-8 /permissive- /W4)

# Checks that chim.ini settings missing from a player's file are added without changing theirs. Not deployed.
add_executable(chim_default_ini_accept EXCLUDE_FROM_ALL
	tools/default_ini_accept.cpp
	src/core/DefaultIni.cpp
	src/core/DefaultIni.h)
target_compile_features(chim_default_ini_accept PRIVATE cxx_std_23)
target_include_directories(chim_default_ini_accept PRIVATE src "${CMAKE_CURRENT_BINARY_DIR}/generated/ini")
target_link_libraries(chim_default_ini_accept PRIVATE spdlog::spdlog)
target_compile_definitions(chim_default_ini_accept PRIVATE NOMINMAX WIN32_LEAN_AND_MEAN)
target_compile_options(chim_default_ini_accept PRIVATE /utf-8 /permissive- /W4)

# Build time and commit, written into a generated source before every build of chim.dll so the log
# names the build that runs. It is also written once now, so the file exists when CMake configures.
find_package(Git QUIET)
set(CHIM_BUILD_INFO_FILE "${CMAKE_BINARY_DIR}/generated/BuildInfo.cpp")
set(buildInfoArgs "-DCHIM_SOURCE_DIR=${PROJECT_SOURCE_DIR}" "-DCHIM_BUILD_INFO_FILE=${CHIM_BUILD_INFO_FILE}" "-DCHIM_GIT_EXECUTABLE=${GIT_EXECUTABLE}")
execute_process(COMMAND "${CMAKE_COMMAND}" ${buildInfoArgs} -P "${PROJECT_SOURCE_DIR}/cmake/BuildInfo.cmake")
add_custom_target(
	chim_build_info
	COMMAND "${CMAKE_COMMAND}" ${buildInfoArgs} -P "${PROJECT_SOURCE_DIR}/cmake/BuildInfo.cmake"
	BYPRODUCTS "${CHIM_BUILD_INFO_FILE}"
	COMMENT "Writing the chim.dll build time and commit"
	VERBATIM
)
target_sources(chim PRIVATE "${CHIM_BUILD_INFO_FILE}" src/core/BuildInfo.h)
add_dependencies(chim chim_build_info)

# Papyrus scripts. Every .psc in papyrus/Source is compiled with the Creation Kit's Papyrus
# compiler into the build folder, and the deploy step copies the .pex files to Scripts and the
# sources to Source/Scripts. Without the compiler the scripts are not compiled (a message says
# so) and only the sources are deployed. Import folders must hold the sources every script
# extends, such as SKI_ConfigBase.psc from SkyUI for CHIM_MCMConfig.
# cmake/PapyrusImports.cmake checks, before the compiler runs, that the first copy the compiler finds is the full one.
set(CHIM_SKYRIM_DIR "C:/Program Files (x86)/Steam/steamapps/common/Skyrim Special Edition" CACHE PATH "Skyrim Special Edition folder, used for the Papyrus compiler defaults.")
set(CHIM_PAPYRUS_COMPILER "${CHIM_SKYRIM_DIR}/Papyrus Compiler/PapyrusCompiler.exe" CACHE FILEPATH "PapyrusCompiler.exe from the Creation Kit.")
set(CHIM_PAPYRUS_IMPORT_DIRS "${CHIM_SKYRIM_DIR}/Data/Scripts/Source;${CHIM_SKYRIM_DIR}/Data/Source/Scripts" CACHE STRING "Folders with the Papyrus sources the CHIM scripts import or extend (semicolon-separated).")
set(CHIM_PAPYRUS_FLAGS "TESV_Papyrus_Flags.flg" CACHE STRING "Papyrus flags file, looked up in the import folders.")
set(CHIM_PAPYRUS_OUTPUT_DIR "${CMAKE_BINARY_DIR}/papyrus")
file(GLOB papyrusSources CONFIGURE_DEPENDS "${PROJECT_SOURCE_DIR}/papyrus/Source/*.psc")
set(papyrusOutputs "")
foreach(papyrusSource IN LISTS papyrusSources)
	get_filename_component(papyrusScriptName "${papyrusSource}" NAME_WE)
	list(APPEND papyrusOutputs "${CHIM_PAPYRUS_OUTPUT_DIR}/${papyrusScriptName}.pex")
endforeach()
if(EXISTS "${CHIM_PAPYRUS_COMPILER}" AND papyrusSources)
	# The repository's own sources come first, so scripts can import each other.
	set(papyrusImports "${PROJECT_SOURCE_DIR}/papyrus/Source;${PROJECT_SOURCE_DIR}/papyrus/Imports;${CHIM_PAPYRUS_IMPORT_DIRS}")
	# Editing the check or any SKI_ConfigBase.psc it reads runs the check and the compiler again.
	set(papyrusImportChecks "${PROJECT_SOURCE_DIR}/papyrus/Imports/VRIK.psc" "${PROJECT_SOURCE_DIR}/cmake/PapyrusImports.cmake")
	foreach(papyrusImportFolder IN LISTS papyrusImports)
		if(EXISTS "${papyrusImportFolder}/SKI_ConfigBase.psc")
			list(APPEND papyrusImportChecks "${papyrusImportFolder}/SKI_ConfigBase.psc")
		endif()
	endforeach()
	add_custom_command(
		OUTPUT ${papyrusOutputs}
		COMMAND "${CMAKE_COMMAND}" "-DCHIM_PAPYRUS_IMPORTS=${papyrusImports}" -P "${PROJECT_SOURCE_DIR}/cmake/PapyrusImports.cmake"
		COMMAND "${CMAKE_COMMAND}" -E make_directory "${CHIM_PAPYRUS_OUTPUT_DIR}"
		COMMAND "${CHIM_PAPYRUS_COMPILER}" "${PROJECT_SOURCE_DIR}/papyrus/Source" -all
			"-f=${CHIM_PAPYRUS_FLAGS}" "-i=${papyrusImports}" "-o=${CHIM_PAPYRUS_OUTPUT_DIR}"
		DEPENDS ${papyrusSources} ${papyrusImportChecks}
		COMMENT "Compiling the CHIM Papyrus scripts into ${CHIM_PAPYRUS_OUTPUT_DIR}"
		VERBATIM
	)
	add_custom_target(papyrus DEPENDS ${papyrusOutputs})
else()
	message(STATUS "Papyrus compiler not found at ${CHIM_PAPYRUS_COMPILER}: scripts are deployed as sources only. Set CHIM_PAPYRUS_COMPILER to compile them.")
	add_custom_target(papyrus)
endif()

# CHIM.esp with the companion order, Background Life, schedule and Interact records.
# plugin/build_companion_orders.py reads the repository's
# CHIM.esp, keeps its records byte for byte, and adds those records copied from the stock package
# templates in the user's Skyrim.esm (see docs/design/companion-orders.md), so the generated plugin is
# not kept in the repository. The base is the CHIM.esp the deploy step would otherwise ship: Data/
# (copied last, so it wins), then the repository root, then plugin/. Without Python 3 or Skyrim.esm
# the deploy step ships the base CHIM.esp without order records and warns, except into a folder whose
# CHIM.esp already has them: that deploy stops before changing anything (cmake/Deploy.cmake).
set(CHIM_SKYRIM_ESM "${CHIM_SKYRIM_DIR}/Data/Skyrim.esm" CACHE FILEPATH "Skyrim.esm, read for the companion order package templates.")
set(chimBasePlugin "")
foreach(baseCandidate "${PROJECT_SOURCE_DIR}/Data/CHIM.esp" "${PROJECT_SOURCE_DIR}/CHIM.esp" "${PROJECT_SOURCE_DIR}/plugin/CHIM.esp")
	if(NOT chimBasePlugin AND EXISTS "${baseCandidate}")
		set(chimBasePlugin "${baseCandidate}")
	endif()
endforeach()
# consolidatedPlugin names the file for the deploy step only when this configure can generate it,
# so a plugin left in the build folder by an earlier configure is never packaged.
set(consolidatedPlugin "")
find_package(Python3 COMPONENTS Interpreter QUIET)
if(Python3_Interpreter_FOUND AND EXISTS "${CHIM_SKYRIM_ESM}" AND chimBasePlugin)
	set(consolidatedPlugin "${CMAKE_BINARY_DIR}/plugin/CHIM.esp")
	# plugin/build_interact_records.py then adds the Interact power and effect spells to the orders
	# output (docs/design/interact-records.md), plugin/build_object_npc_records.py the Make this an NPC
	# power and plugin/build_speaker_records.py the narration speaker, then the character presets and schedule slots; only the last result is packaged.
	set(ordersPlugin "${CMAKE_BINARY_DIR}/plugin/CHIM.orders.esp")
	set(interactPlugin "${CMAKE_BINARY_DIR}/plugin/CHIM.interact.esp")
	set(creatorPlugin "${CMAKE_BINARY_DIR}/plugin/CHIM.creator.esp")
	set(speakerPlugin "${CMAKE_BINARY_DIR}/plugin/CHIM.speaker.esp")
	set(objectNpcPlugin "${CMAKE_BINARY_DIR}/plugin/CHIM.objectnpc.esp")
	add_custom_command(
		OUTPUT "${consolidatedPlugin}"
		COMMAND "${Python3_EXECUTABLE}" -B "${PROJECT_SOURCE_DIR}/plugin/build_companion_orders.py" "${CHIM_SKYRIM_ESM}" "${ordersPlugin}" --base "${chimBasePlugin}"
		COMMAND "${Python3_EXECUTABLE}" -B "${PROJECT_SOURCE_DIR}/plugin/build_interact_records.py" "${CHIM_SKYRIM_ESM}" "${interactPlugin}" --base "${ordersPlugin}"
		COMMAND "${Python3_EXECUTABLE}" -B "${PROJECT_SOURCE_DIR}/plugin/build_object_npc_records.py" "${objectNpcPlugin}" --base "${interactPlugin}"
		COMMAND "${Python3_EXECUTABLE}" -B "${PROJECT_SOURCE_DIR}/plugin/build_speaker_records.py" "${speakerPlugin}" --base "${objectNpcPlugin}"
		COMMAND "${Python3_EXECUTABLE}" -B "${PROJECT_SOURCE_DIR}/plugin/build_creator_records.py" "${CHIM_SKYRIM_ESM}" "${speakerPlugin}" "${creatorPlugin}"
		COMMAND "${Python3_EXECUTABLE}" -B "${PROJECT_SOURCE_DIR}/plugin/build_companion_orders.py" "${CHIM_SKYRIM_ESM}" "${consolidatedPlugin}" --schedule-slots "${creatorPlugin}"
		DEPENDS "${PROJECT_SOURCE_DIR}/plugin/build_companion_orders.py" "${PROJECT_SOURCE_DIR}/plugin/build_interact_records.py"
			"${PROJECT_SOURCE_DIR}/plugin/build_object_npc_records.py" "${PROJECT_SOURCE_DIR}/plugin/build_speaker_records.py"
			"${PROJECT_SOURCE_DIR}/plugin/build_creator_records.py" "${PROJECT_SOURCE_DIR}/../server/resources/creator.json"
			"${CHIM_SKYRIM_ESM}" "${chimBasePlugin}"
		COMMENT "Generating CHIM.esp with the companion order and Interact records from ${chimBasePlugin} and the Skyrim.esm templates"
		VERBATIM
	)
	add_custom_target(companion_orders_plugin DEPENDS "${consolidatedPlugin}")
else()
	message(WARNING "Python 3, ${CHIM_SKYRIM_ESM} or a base CHIM.esp is missing: deploy ships CHIM.esp without the companion order records, so orders stay unavailable unless CHIM_CompanionOrders.esp is installed. Deploying over a CHIM.esp that already has them is refused.")
	add_custom_target(companion_orders_plugin)
endif()

# The deploy target builds chim.dll and assembles a ready-to-install mod
# folder from it, the compiled Papyrus scripts, the repository's Data folder and the top-level files listed
# in cmake/Deploy.cmake. Run it with: cmake --build <dir> --config Release --target deploy
# With CHIM_DEPLOY_ON_BUILD the mod folder is refreshed by every normal build.
set(CHIM_DEPLOY_DIR "${CMAKE_BINARY_DIR}/deploy" CACHE PATH "Folder the deploy target fills with the CHIM mod layout.")
option(CHIM_DEPLOY_ON_BUILD "Assemble the mod folder on every build, not only with --target deploy." OFF)
set(deployInDefaultBuild "")
if(CHIM_DEPLOY_ON_BUILD)
	set(deployInDefaultBuild ALL)
endif()
add_custom_target(
	deploy ${deployInDefaultBuild}
	COMMAND "${CMAKE_COMMAND}"
		"-DCHIM_SOURCE_DIR=${PROJECT_SOURCE_DIR}"
		"-DCHIM_BINARY_DIR=${CMAKE_BINARY_DIR}"
		"-DCHIM_DEPLOY_DIR=${CHIM_DEPLOY_DIR}"
		"-DCHIM_PLUGIN_FILE=$<TARGET_FILE:chim>"
		"-DCHIM_PAPYRUS_OUTPUT_DIR=${CHIM_PAPYRUS_OUTPUT_DIR}"
		"-DCHIM_CONSOLIDATED_PLUGIN=${consolidatedPlugin}"
		-P "${PROJECT_SOURCE_DIR}/cmake/Deploy.cmake"
	COMMENT "Assembling the CHIM mod folder in ${CHIM_DEPLOY_DIR}"
	VERBATIM
)
add_dependencies(deploy chim papyrus companion_orders_plugin)

# Stage a clean copy separately so an installer never reads a player's deployed settings.
set(CHIM_SKQE_W "" CACHE FILEPATH "skqe-w.exe. Required for Release installers.")
set(installerCheck "")
if(CHIM_SKQE_W)
	set(installerCheck --skqe-w "${CHIM_SKQE_W}" --data "${CHIM_SKYRIM_DIR}/Data")
endif()
if(consolidatedPlugin AND EXISTS "${CHIM_PAPYRUS_COMPILER}")
	set(installerCore "${CMAKE_BINARY_DIR}/installer/$<CONFIG>/Core")
	add_custom_target(installer
		COMMAND "${CMAKE_COMMAND}"
			"-DCHIM_SOURCE_DIR=${PROJECT_SOURCE_DIR}"
			"-DCHIM_BINARY_DIR=${CMAKE_BINARY_DIR}"
			"-DCHIM_DEPLOY_DIR=${installerCore}"
			"-DCHIM_PLUGIN_FILE=$<TARGET_FILE:chim>"
			"-DCHIM_PAPYRUS_OUTPUT_DIR=${CHIM_PAPYRUS_OUTPUT_DIR}"
			"-DCHIM_CONSOLIDATED_PLUGIN=${consolidatedPlugin}"
			-P "${PROJECT_SOURCE_DIR}/cmake/Deploy.cmake"
		COMMAND "${Python3_EXECUTABLE}" "${PROJECT_SOURCE_DIR}/installer/package.py"
			"${installerCore}" "${CMAKE_BINARY_DIR}/installer/$<CONFIG>/CHIM.zip" "${PROJECT_VERSION}" "--config=$<CONFIG>" ${installerCheck}
		COMMENT "Packaging CHIM with selectable interface themes"
		VERBATIM
	)
	add_dependencies(installer chim papyrus companion_orders_plugin)
endif()
