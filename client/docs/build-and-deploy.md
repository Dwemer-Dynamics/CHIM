# Build and Deploy

How to build `chim.dll` and assemble a folder that installs as a Skyrim / MO2 mod.

## Tools

- Visual Studio 2022 with the "Desktop development with C++" workload (MSVC x64, Windows SDK and the bundled vcpkg).
- CMake 3.24 or newer (the copy bundled with Visual Studio works).
- Git, used by CMake to fetch the pinned dependencies.

Use the vcpkg bundled with Visual Studio. An older standalone vcpkg that is not a git clone cannot resolve the `builtin-baseline` in `vcpkg.json` and fails at configure time. Setting `VCPKG_ROOT` only for the configure command, as below, overrides any other copy configured on the machine. The `builtin-baseline` is the newest vcpkg release whose ports still build with the vcpkg scripts that Visual Studio 2022 bundles; later baselines fail at configure time with `Operation REMOVE_DUPLICATES not recognized`.

## Configure (once per build folder)

Run these commands from `client/`. Use a build folder outside the repository. The first configure downloads CommonLibSSE-NG, cpp-httplib, nlohmann/json, libfvad and skqe (a GPL-3.0 plugin file reader, see `THIRD_PARTY_NOTICES.md`), and has vcpkg build spdlog, fmt, rapidcsv, DirectXTex and DirectXTK, so it takes a few minutes. CommonLibSSE-NG is compiled from source on the first build, which takes several more. `vcpkg-configuration.json` adds the overlay triplet in `cmake/triplets`, which builds DirectXTex without OpenMP so `chim.dll` does not need `vcomp140.dll`.

```bat
set VCPKG_ROOT=C:\Program Files\Microsoft Visual Studio\2022\Community\VC\vcpkg
cmake -S . -B ..\..\build -G "Visual Studio 17 2022" -A x64 ^
  -DCMAKE_TOOLCHAIN_FILE="%VCPKG_ROOT%\scripts\buildsystems\vcpkg.cmake" ^
  -DVCPKG_TARGET_TRIPLET=x64-windows-static-md
```

## Build

```bat
cmake --build ..\..\build --config Release
```

Outputs `..\..\build\Release\chim.dll`. After code changes, only this command is needed; CMake re-runs the configure step by itself when `CMakeLists.txt` changes.

## Deploy

```bat
cmake --build ..\..\build --config Release --target deploy
```

This builds `chim.dll` if needed and fills `..\..\build\deploy` with the mod layout. The folder mirrors Skyrim's `Data` folder, as an MO2 mod does, so it has no `Data` folder of its own:

```
CHIM.esp                    generated with the companion order records from the base CHIM.esp
                            (Data/, then the root, then plugin/), then with the Interact power and
                            effect spells (docs/design/interact-records.md); without Python 3 or Skyrim.esm
                            the base copy, with a warning, and refused over a CHIM.esp that
                            already has the order records (docs/design/companion-orders.md)
LICENSE                     from the repository root
...                         anything in the repository's Data folder
SKSE/
  Plugins/
    chim.dll                from this build
Scripts/
  *.pex                     Papyrus scripts compiled by this build
Source/
  Scripts/
    *.psc                   Papyrus sources from papyrus/Source
```

- The contents of the repository's `Data` folder, when it exists, are copied as is to the top of the deploy folder. New game files such as ESPs, Prisma UI views, `SKSE/Plugins/chim.ini` or compiled Papyrus scripts only need to be placed there.
- Files kept in the repository root are listed in `CHIM_DEPLOY_ROOT_FILES` at the top of `cmake/Deploy.cmake`. Missing ones are skipped with a message, so the list can name files that do not exist yet.
- The default deploy folder is cleared before every run, so files removed from the repository do not linger.
- The deploy checks its inputs before it clears, creates or copies anything. A missing generated `CHIM.esp`, one without the companion order records, or a fallback that would replace a destination `CHIM.esp` that already has them stops the deploy and leaves the destination exactly as it was (see `docs/design/companion-orders.md`).

To refresh the mod folder on every normal build instead, configure with `-DCHIM_DEPLOY_ON_BUILD=ON`. The `x64-Debug-Deploy` and `x64-RelWithDebInfo-Deploy` configurations in `CMakeSettings.json` do this for Visual Studio; their mod folder is `build-vs\<configuration>\deploy`.

To deploy somewhere else, for example straight into an MO2 mod folder, reconfigure with `-DCHIM_DEPLOY_DIR=<path>`. A folder outside the build folder is only overwritten, never cleared, so files removed from the repository must be deleted there by hand.

A folder that is not cleared keeps its own `SKSE/Plugins/chim.ini`: when that file already exists, the repository's default is not copied over it and the deploy says so. `chim.dll` adds the settings it lacks the next time the game starts (see "Settings file" below). A folder without one gets the default, and the cleared default deploy folder always gets the default. Only that exact file in the deploy folder is checked. A `chim.ini` in another MO2 mod, in MO2's overwrite folder or in the game's own `Data` folder is not looked at, and installing the mod again through MO2 from an archive is not covered: its Replace choice replaces the whole mod folder, so back up `chim.ini` first.

## Papyrus scripts

Every `.psc` in `papyrus/Source` is compiled by the `papyrus` target, which `deploy` depends on, into `..\..\build\papyrus`. The deploy step copies the `.pex` files to `Scripts` and the sources to `Source/Scripts`. The compiler comes from the Creation Kit; these cache variables point at it and default to a Steam install:

| Variable | Default |
| --- | --- |
| `CHIM_SKYRIM_DIR` | `C:/Program Files (x86)/Steam/steamapps/common/Skyrim Special Edition` |
| `CHIM_PAPYRUS_COMPILER` | `<CHIM_SKYRIM_DIR>/Papyrus Compiler/PapyrusCompiler.exe` |
| `CHIM_PAPYRUS_IMPORT_DIRS` | `<CHIM_SKYRIM_DIR>/Data/Scripts/Source;<CHIM_SKYRIM_DIR>/Data/Source/Scripts` |
| `CHIM_PAPYRUS_FLAGS` | `TESV_Papyrus_Flags.flg` (looked up in the import folders) |

`papyrus/Source` is always searched first. The import folders must also hold the sources the scripts extend, such as SkyUI's `SKI_ConfigBase.psc` for `CHIM_MCMConfig`. That script overrides SkyUI's `OnConfigManagerReady` to give saves made with the earlier placeholder a named MCM entry, and the `SKI_ConfigBase.psc` of SkyUI's SDK leaves that event out, so the folder must hold SkyUI's full script sources (`dist/Data/Scripts/Source` in the SkyUI repository) and come first in `CHIM_PAPYRUS_IMPORT_DIRS`. SkyUI is only needed at script compile time and in the game; `chim.dll` does not link against it. The CHIM MCM reads settings through allowlisted `CHIM_Functions` getters and shows live status. Its key options are editable: `setConfigKey` applies a new key at once, unbinds any other CHIM key with the same code, and writes the changed lines back into `chim.ini` in place. Every other setting row is editable too and has a Default (its built-in value): Rechat mode is a menu that applies at once through `setConfigText`; on/off settings (`setConfigFlag`) and numbers (sliders, `setConfigNumber`, checked against the range and step `chim.ini` loading uses) are saved to `chim.ini` and apply the next time the game starts, except Menu Scale (`Menu.UiScale`), which resizes the CHIM windows at once. The server addresses are not in the MCM; they are set in CHIM Settings or `chim.ini`. Only the Status rows are read-only, apart from **Send All Factions**, which starts the faction export and waits on the page for its result ([docs/design/faction-export.md](design/faction-export.md)). A compile error fails the build. When the compiler is not found, configure says so and only the sources are deployed.

Before the compiler runs, the `papyrus` target checks the import folders in the order the compiler searches them. When the first `SKI_ConfigBase.psc` it finds is the SDK copy, or no folder has one, the build stops without compiling, lists each folder and what it holds, and prints the `CHIM_PAPYRUS_IMPORT_DIRS` value to use. When the default folders of the game install hold only the SDK copy, put the folder with the full sources first and keep the default folders after it, then build the target again:

```bat
cmake -S . -B ..\..\build "-DCHIM_PAPYRUS_IMPORT_DIRS=<full sources folder>;<CHIM_SKYRIM_DIR>/Data/Scripts/Source;<CHIM_SKYRIM_DIR>/Data/Source/Scripts"
cmake --build ..\..\build --config Release --target papyrus
```

The check never reorders the folders, because that would also change where every other imported script comes from.

## What a build does not prove

A successful build and deploy show that the code compiles and the files land in the right places. They do not show that the plugin loads or works in Skyrim; that needs an in-game check.


## Build the pictured installer

Configure with the game master file, script compiler and full script imports described above.
Run `cmake --build <build-dir> --config Release --target installer` to write
`<build-dir>/installer/Release/CHIM.zip`. The installer target requires the generated plugin
and compiled scripts. It stages a clean mod folder under the build directory and ignores the
configured deploy destination.

For a release, configure with `-DCHIM_SKQE_W=<path to skqe-w.exe>`. The installer target then
checks the staged mod before it writes the archive, and stops on a problem:

- `skqe-w check` on `CHIM.esp`, with the masters from `CHIM_SKYRIM_DIR/Data`: any error or
  warning stops it.
- `skqe-w check-assets` on the staged folder (scripts, meshes, textures, animations): a tier 3
  (serious) or tier 4 (critical) finding stops it. Tier 2 findings are printed and allowed. The
  known one is `AS-PEX-002` in `CHIM_Helpers.FakeDialogueWith`, which CHIM always calls with
  animation 0, so its `Game.GetForm` never runs.

Release packaging stops if the checker is missing. Debug builds can still create a local test installer without it.

The installer ships no `chim.ini`, so reinstalling or updating the mod never replaces the player's
settings. See "Settings file" below.

The built-in server address is `http://127.0.0.1:8100/chim`. For a separate server, set `[Connection] ApiUrl` to its published address in CHIM Settings in game or in `chim.ini`.

CHIM is a new mod. Disable or remove CHIM (Legacy) / AIAgent first, and never merge CHIM into its folder.

Choose one appearance. Classic is recommended.
The other appearances are named after the interface mod each is made to fit: SkyUI, Nordic UI, Dear Diary Paper,
Dear Diary Dark Mode, Untarnished UI and Edge UI. They are CHIM's own styles; CHIM is not affiliated with those mods
and needs none of them.
A separate mod that overrides `PrismaUI/views/CHIM/theme/override.css` can take precedence.
The optional **VR Controls** step installs the Spell Wheel VR preset for Skyrim VR. It is off by default.

## Settings file

`Data/SKSE/Plugins/chim.ini` in the repository is the only copy of the default settings. The build
embeds it in `chim.dll` (`src/core/DefaultIni`), and the installer leaves it out.

When the game starts, before the settings are read:

- No `chim.ini`: CHIM writes the complete default file, comments included, and logs `config_created`.
- An existing `chim.ini`: CHIM adds each setting it lacks, with its comment, at the end of its
  section (a missing section at the end of the file), and logs `config_updated` with the added
  names. It never changes a line that is already there. A commented-out key counts as missing.
- A file that exists but cannot be read is never written; CHIM logs `config_update_skipped` and
  uses built-in defaults.

Where the file lives:

- MO2: a new file lands in MO2's **Overwrite** folder, outside the CHIM mod, so reinstalling or
  updating the mod keeps it. To keep it tidy, move it into its own mod, for example
  **CHIM Settings**, at `SKSE/Plugins/chim.ini`.
- Vortex or manual installs: `Data/SKSE/Plugins/chim.ini` in the game folder.

The CHIM MCM and CHIM Settings in game write their changes to the same file.

`tools/default_ini_accept.cpp` (target `chim_default_ini_accept`) checks the create and add logic
offline.
