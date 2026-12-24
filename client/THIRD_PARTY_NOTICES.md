# Third-party notices: CHIM game plugin

This file covers what ships in the CHIM game package: `chim.dll`, `CHIM.esp`, the Papyrus scripts and the `Data/`
files, including the PrismaUI views. The server has its own list in
[server/THIRD_PARTY_NOTICES.md](../server/THIRD_PARTY_NOTICES.md).

CHIM is licensed under the GNU General Public License, version 3 (see `LICENSE`). Each work below keeps its own
licence. Libraries fetched at build time come from the pinned commit or version named in `CMakeLists.txt` or
`vcpkg.json`.

## Linked into chim.dll

### GPL-3.0

| Library | Author | Licence | Source | Pin |
| --- | --- | --- | --- | --- |
| CommonLibSSE-NG 20.1.0 | Ryan McKenzie, alandtse and contributors | GPL-3.0-or-later with the Modding Exception and the GPL-3.0 Linking Exception (`EXCEPTIONS.md`); earlier code under MIT, Copyright (c) 2018 Ryan-rsm-McKenzie | https://github.com/alandtse/CommonLibVR | `ea5d53a6422ac604d8dbfaf245c09775ea8a9445` |
| commonlib-shared (fetched by CommonLibSSE-NG) | libxse contributors | GPL-3.0-or-later with exceptions | https://github.com/libxse/commonlib-shared | `def5f6c93db28d20307d8e55a62118fc1c4f0b6c` |
| skqe (Skyrim Query Engine) 0.98 | Cecell | GPL-3.0 | https://github.com/cecell/skyrim-query-engine | `a4a20bfdf953d51cf34364ab53f69d1e72e176d1` |
| bsa-reader 0.1.1 (built with skqe) | Cecell | GPL-3.0 | https://github.com/cecell/bsa-reader | `88e40b4022050d0ea7d850a7804c56dcca58b77f` |
| beth-asset-metadata 0.4.0 (built with skqe) | Cecell | GPL-3.0 | https://github.com/cecell/beth-asset-metadata | `1a9a77786d94aa5188ec28bdbd6da011053d348f` |

skqe reads the navmeshes and editor IDs of the player's plugin files for Background Life. The GPL-3.0 text is in each
repository's licence file and at https://www.gnu.org/licenses/gpl-3.0.html.

### MPL-2.0

| Work | Author | Licence | Source | Pin |
| --- | --- | --- | --- | --- |
| xEdit record definitions used by skqe (`src/itm.cpp`, `src/itm_ctda.inc`, `src/unused_subrecords.inc`; see skqe's `THIRD_PARTY_NOTICES.md`) | ElminsterAU, Hlp, Zilav, Sharlikran | Mozilla Public License 2.0 (skqe `LICENSES/MPL-2.0.txt`) | https://github.com/TES5Edit/TES5Edit | with skqe |

### Permissive licences

| Library | Copyright | Licence | Source | Pin |
| --- | --- | --- | --- | --- |
| cpp-httplib 0.70.0 | (c) 2017 yhirose | MIT | https://github.com/yhirose/cpp-httplib | `1f59c57662156cc07bd7638b68534d90b430dff1` |
| nlohmann/json 3.12.0 | (c) 2013-2025 Niels Lohmann | MIT | https://github.com/nlohmann/json | `55f93686c01528224f448c19128836e7df245f72` |
| libfvad | (c) 2011 The WebRTC project authors; (c) 2016 Daniel Pirch | BSD-3-Clause, with the WebRTC patent grant (`PATENTS`) | https://github.com/dpirch/libfvad | `532ab666c20d3cfda38bca63abbb0f152706c369` |
| hde64, from MinHook 1.3.4 (fetched by CommonLibSSE-NG) | (c) 2008-2009 Vyacheslav Patkov | BSD-2-Clause | https://github.com/TsudaKageyu/minhook | tag `v1.3.4` |
| puff inflate, adapted in skqe (`src/inflate.cpp`) | (c) 2002-2013 Mark Adler | zlib | https://github.com/madler/zlib | with skqe |
| spdlog (vcpkg, `wchar` feature) | (c) 2016-present Gabi Melman and spdlog contributors | MIT | https://github.com/gabime/spdlog | vcpkg |
| {fmt} (used by spdlog) | (c) 2012-present Victor Zverovich and {fmt} contributors | MIT | https://github.com/fmtlib/fmt | vcpkg |
| DirectXTex | (c) Microsoft Corporation | MIT | https://github.com/microsoft/DirectXTex | vcpkg |
| DirectXTK (needed by CommonLibSSE-NG) | (c) Microsoft Corporation | MIT | https://github.com/microsoft/DirectXTK | vcpkg |
| DirectXMath (headers) | (c) Microsoft Corporation | MIT | https://github.com/microsoft/DirectXMath | vcpkg |
| rapidcsv (needed by CommonLibSSE-NG) | (c) 2017 Kristofer Berggren | BSD-3-Clause | https://github.com/d99kris/rapidcsv | vcpkg |

The vcpkg libraries come from the `builtin-baseline` in `vcpkg.json` (`c76c06644034521fb761a39f8f52d8e87d1103d5`).
A build from that baseline resolved spdlog 1.17.0, fmt 12.2.0, DirectXTex 2026-05-07, DirectXTK 2026-05-07,
DirectXMath 2026-06-12 and rapidcsv 8.99.

### Public domain

| Library | Source |
| --- | --- |
| SQLite 3.54.1 amalgamation (built with skqe, `third_party/sqlite`) | https://sqlite.org |

## API headers compiled into chim.dll

These headers only declare how to talk to another mod. That mod is not shipped with CHIM; the player installs it.

| Header | Author | Licence | Source | Pin |
| --- | --- | --- | --- | --- |
| `MagelightUI_API.h` | (c) 2026 Severause | MIT | https://github.com/Severause/MagelightUI | `7a3e4a7` |
| `Phantasm_API.h` | (c) 2026 Severause | MIT (`Data/SKSE/Plugins/Phantasm-API-LICENSE.txt`) | https://github.com/Severause/Phantasm | `b807b9a8577dec50082cbab1dca55b9a7f99a396` |
| `openvr.h` 1.0.12 | (c) 2015 Valve Corporation | BSD-3-Clause | https://github.com/ValveSoftware/openvr | tag `v1.0.12` |
| `PrismaUI_API.h` | PrismaUI authors | The header says modders may copy it into their own project | PrismaUI | as kept in `src/ui/` |
| `BFA_API.h` | Better Facial Animations authors | The header says it is freely redistributable | Better Facial Animations | as kept in `src/features/speech/` |

## Game files and art

- `CHIM.esp` needs `Skyrim.esm`. Some of its AI packages and effects start as copies of `Skyrim.esm` records
  (see `docs/design/`). The Elder Scrolls V: Skyrim and its content belong to Bethesda Softworks / ZeniMax Media.
- `Data/PrismaUI/views/CHIM/images/` holds pieces cut, unchanged, from the UI kit image Augusto Beiro provided for
  CHIM (`assets/ui/README.md`).
- `Data/PrismaUI/views/CHIM/creator/` holds preview pictures of Skyrim's own characters and outfits, named by their
  `Skyrim.esm` form IDs.
- `PrismaUI/views/CHIM/navbarback.png` is copied from the server (`server/ui/assets/navbarback.png`), which took it
  from HerikaServer (MIT, Copyright (c) 2023-2024 Augusto Beiro and others).
- `Data/SKSE/Plugins/DCMF/CHIM/config.json` and the optional Spell Wheel VR preset are CHIM settings files for those
  mods. The mods themselves are not shipped.

The PrismaUI views (HTML, CSS and JavaScript) have no third-party libraries or fonts.
