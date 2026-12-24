# Third-party notices: CHIM server

This file covers the CHIM server in `server/`: its PHP packages, web UI files, fonts, icons and bundled data. The game
plugin has its own list in [client/THIRD_PARTY_NOTICES.md](../client/THIRD_PARTY_NOTICES.md).

CHIM is licensed under the GNU General Public License, version 3 (see `LICENSE` at the repository root). Each work
below keeps its own licence.

## PHP packages (Composer)

Composer installs these from `composer.lock`. Each package ships its own licence file in `vendor/`.

| Package | Version | Licence | Source |
| --- | --- | --- | --- |
| doctrine/collections | 3.1.0 | MIT | https://github.com/doctrine/collections |
| doctrine/dbal | 4.5.0 | MIT | https://github.com/doctrine/dbal |
| doctrine/deprecations | 1.1.6 | MIT | https://github.com/doctrine/deprecations |
| doctrine/event-manager | 2.1.1 | MIT | https://github.com/doctrine/event-manager |
| doctrine/inflector | 2.1.1 | MIT | https://github.com/doctrine/inflector |
| doctrine/instantiator | 2.1.0 | MIT | https://github.com/doctrine/instantiator |
| doctrine/lexer | 3.0.3 | MIT | https://github.com/doctrine/lexer |
| doctrine/migrations | 3.9.8 | MIT | https://github.com/doctrine/migrations |
| doctrine/orm | 3.7.5 | MIT | https://github.com/doctrine/orm |
| doctrine/persistence | 4.2.1 | MIT | https://github.com/doctrine/persistence |
| fig/http-message-util | 1.1.5 | MIT | https://github.com/php-fig/http-message-util |
| nikic/fast-route | 1.3.1 | BSD-3-Clause | https://github.com/nikic/FastRoute |
| psr/cache | 3.0.0 | MIT | https://github.com/php-fig/cache |
| psr/container | 2.0.2 | MIT | https://github.com/php-fig/container |
| psr/http-factory | 1.1.0 | MIT | https://github.com/php-fig/http-factory |
| psr/http-message | 2.0 | MIT | https://github.com/php-fig/http-message |
| psr/http-server-handler | 1.0.2 | MIT | https://github.com/php-fig/http-server-handler |
| psr/http-server-middleware | 1.0.2 | MIT | https://github.com/php-fig/http-server-middleware |
| psr/log | 3.0.2 | MIT | https://github.com/php-fig/log |
| ralouphie/getallheaders | 3.0.3 | MIT | https://github.com/ralouphie/getallheaders |
| slim/psr7 | 1.8.0 | MIT | https://github.com/slimphp/Slim-Psr7 |
| slim/slim | 4.15.3 | MIT | https://github.com/slimphp/Slim |
| slim/twig-view | 3.4.1 | MIT | https://github.com/slimphp/Twig-View |
| symfony/cache | 8.1.9 | MIT | https://github.com/symfony/cache |
| symfony/cache-contracts | 3.7.1 | MIT | https://github.com/symfony/cache-contracts |
| symfony/console | 8.1.9 | MIT | https://github.com/symfony/console |
| symfony/deprecation-contracts | 3.7.1 | MIT | https://github.com/symfony/deprecation-contracts |
| symfony/polyfill-ctype | 1.37.0 | MIT | https://github.com/symfony/polyfill-ctype |
| symfony/polyfill-deepclone | 1.43.2 | MIT | https://github.com/symfony/polyfill-deepclone |
| symfony/polyfill-intl-grapheme | 1.43.0 | MIT | https://github.com/symfony/polyfill-intl-grapheme |
| symfony/polyfill-intl-normalizer | 1.43.0 | MIT | https://github.com/symfony/polyfill-intl-normalizer |
| symfony/polyfill-mbstring | 1.43.3 | MIT | https://github.com/symfony/polyfill-mbstring |
| symfony/polyfill-php81 | 1.38.1 | MIT | https://github.com/symfony/polyfill-php81 |
| symfony/polyfill-php85 | 1.43.0 | MIT | https://github.com/symfony/polyfill-php85 |
| symfony/polyfill-php86 | 1.43.0 | MIT | https://github.com/symfony/polyfill-php86 |
| symfony/service-contracts | 3.7.3 | MIT | https://github.com/symfony/service-contracts |
| symfony/stopwatch | 8.1.0 | MIT | https://github.com/symfony/stopwatch |
| symfony/string | 8.1.9 | MIT | https://github.com/symfony/string |
| symfony/var-exporter | 8.1.9 | MIT | https://github.com/symfony/var-exporter |
| twig/twig | 3.30.0 | BSD-3-Clause | https://github.com/twigphp/Twig |

The development packages in `composer.lock` (PHPUnit and its dependencies) are for tests only and are not shipped.

## Web UI files

| Files | Origin | Licence |
| --- | --- | --- |
| `ui/assets/herika/` (except `shell-pilot.css` and `shell.js`, which are CHIM's own) | Copied from HerikaServer `47eaae92`, see `ui/assets/herika/PROVENANCE.md` | MIT, Copyright (c) 2023-2024 Augusto Beiro and others (`ui/assets/herika/LICENSE-HerikaServer`) |
| `ui/assets/herika/bootstrap.min.css` | Bootstrap 5.3.1, https://getbootstrap.com/ | MIT, Copyright 2011-2023 The Bootstrap Authors |
| `ui/assets/DwemerDynamics.png`, `serverlogo.png`, `navbarback.png`, `favicon.ico`, `hub-navigation.css` | HerikaServer, byte-identical (`ui/assets/herika/PROVENANCE.md`) | MIT, as above |
| `ui/assets/npc-races/` | HerikaServer | MIT, as above (`ui/assets/npc-races/LICENSE-HerikaServer`) |
| `ui/assets/diary-paper.jpg` | The diary paper of CHIM 3's server (`ui/addons/diary/images/paper.jpg`), copied unchanged | CHIM 3 server (HerikaServer), MIT, as above |
| `ui/assets/connector-icons/suno.png`, `minimax.png` | Lobe Icons, https://github.com/lobehub/lobe-icons | MIT, Copyright (c) 2023 LobeHub (`ui/assets/connector-icons/LICENSE-LobeHub.txt`) |
| `ui/assets/navbar-panorama.jpg` | Painted for CHIM (`ui/assets/navbar-panorama.md`). The two dragon scenes were painted from Skyrim screenshots on UESP, listed in that file | Project licence; reference pictures: UESP, https://en.uesp.net, CC BY-SA 2.5 |
| `ui/assets/lib/` | CHIM's own shared page scripts | Project licence |

Service and model provider logos (connector and key icons) are the trademarks of their owners and only name the
service they stand for.

## Fonts

| Font | Files | Author | Licence | Source |
| --- | --- | --- | --- | --- |
| Gloria Hallelujah | `ui/assets/GloriaHallelujah.ttf` (licence: `ui/assets/OFL-GloriaHallelujah.txt`); `resources/letters/GloriaHallelujah-Regular.ttf` (licence: `resources/letters/GloriaHallelujah-OFL.txt`) | Copyright (c) 2010 Kimberly Geswein | SIL Open Font License 1.1 | https://github.com/google/fonts/tree/main/ofl/gloriahallelujah |

## Bundled data

| Data | Origin | Licence |
| --- | --- | --- |
| `data/npc_biographies.json`, `data/npc_biography_translations.json` | HerikaServer commit `5fe38b770ac5f0c989d24ae2e2e24ac758e35351`, with CHIM corrections and CHIM's identity map `npc_biography_identities.json` (`data/npc_biographies.md`) | MIT, Copyright (c) 2023-2024 Augusto Beiro and others (`data/npc_biographies.LICENSE.txt`) |
| `resources/item-descriptions/` | HerikaServer commit `5fe38b7` (`manifest.json`) | MIT, as above (`LICENSE-HerikaServer` in that folder) |
| `resources/spell-descriptions/` | HerikaServer commit `5fe38b7` (`README.md`) | MIT, as above (`resources/spell-descriptions/LICENSE-HerikaServer`) |
| `resources/factions/skyrim-curated.json` | Descriptions from the HerikaServer faction descriptions (see the file's `note`) | MIT, as above |
| `resources/oghma/skyrim-official-20260814-v2.0/` | HerikaServer commit `5fe38b770ac5f0c989d24ae2e2e24ac758e35351` (`manifest.json`) | MIT, as above |
| `resources/oghma/npcs/` and `resources/oghma/updates/` | Generated for CHIM from a read-only xEdit dump of the official Skyrim plugins and the biographies above (`manifest.json`, `tools/oghma-npcs/README.md`) | Project licence |
| `resources/gestures/*.csv` | CHIM lists of animation files from other mods, named in each row. The animations are not shipped | Project licence |

NPC biographies are adapted in part from The Unofficial Elder Scrolls Pages (https://en.uesp.net), licensed CC BY-SA 2.5.

Names, places and lore in the data come from The Elder Scrolls V: Skyrim, which belongs to Bethesda Softworks /
ZeniMax Media.
