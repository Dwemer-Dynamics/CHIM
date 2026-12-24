# HerikaServer pilot shell assets

Copied from HerikaServer `47eaae92` (MIT, see `LICENSE-HerikaServer`; Bootstrap keeps its own MIT header).
`ui/templates/herika-shell.twig` loads these files for every page that extends it (all pages except CHIM NPCs and
`/entity/*`, which still use `shell.twig`). Keep them verbatim; chim rules go in `shell-pilot.css`. The router
serves them as `/ui/assets/herika-<file>`.

| File | Donor source | Change |
| --- | --- | --- |
| `bootstrap.min.css` | `ui/lib/ui/bootstrap/bootstrap.min.css` (Bootstrap 5.3.1) | trailing `sourceMappingURL` comment removed (map not shipped) |
| `style_new.css` | `ui/css/style_new.css` | none |
| `chim-theme.css` | `ui/css/chim-theme.css` | font `url()` points at the bundled `MagicCardsNormal.ttf` |
| `navbar.css` | `ui/css/navbar.css` | font and `navbarback.png` `url()`s point at the bundled assets |
| `navbar-inline.css` | inline `<style>` echoed by `ui/tmpl/navbar.php` | none |
| `main.css` | `ui/css/main.css` | Google Fonts `@import` removed (no runtime external fetch; faces unused here) |
| `config-hub.css` | inline `<style>` of `ui/core/config_hub.php` | none |
| `api-badge.css` | inline `<style>` of `ui/core/api_badge.php` | `main` rule renamed `.herika-embed-main`; font `url()` |
| `shell-pilot.css`, `shell.js` | chim | embed frame geometry, skip link; brand dropdown without bootstrap.bundle.js |

Reused unchanged from `ui/assets/`: `hub-navigation.css` (identical to donor `ui/css/hub-navigation.css` apart from
line endings), `DwemerDynamics.png`, `serverlogo.png`, `navbarback.png`, `favicon.ico`, `MagicCardsNormal.ttf`
(byte-identical to the donor images and font).

Not loaded: `bootstrap-icons` and highlight.js (CDN), Google Fonts preconnects, `bootstrap.bundle.min.js`, the
navbar's hidden profile overlay and "(Old)Configuration" menu, and `footer.html` scripts; none affect this page.
