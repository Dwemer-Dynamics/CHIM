# `ui/assets/lib`: the shared page library (`window.ChimUi`)

Small, dependency-free classic scripts that replace the helpers each page used to copy: HTML escaping, a DOM builder, JSON requests, URL builders, the unsaved-changes guard, status lines and toasts, and the page bootstrap.

Both shells (`herika-shell.twig` and `shell.twig`) load the files in this order, after the shell scripts and before each page's `{% block scripts %}`:

```
lib-dom.js  lib-url.js  lib-api.js  lib-guard.js  lib-toast.js  lib-page.js
```

They are served through the asset allowlist in `ui/public/index.php` under those flat `lib-*.js` names.

## API

| Call | What it does |
| --- | --- |
| `ChimUi.escape(value)` | `null`/`undefined` become `''`; `& < > " '` become `&amp; &lt; &gt; &quot; &#39;`. Use it for every value placed in `innerHTML`. |
| `ChimUi.h(tag, attrs, ...children)` | Builds an element. `class` sets `className`, `text` sets `textContent`, `true` writes an empty attribute, and `false`/`null`/`undefined` (or an empty `title`) are skipped. Children are flattened; non-nodes become text. Also `ChimUi.dom.el`, `ChimUi.dom.qs` and `ChimUi.dom.qsa`. |
| `ChimUi.url.for(root)` | Returns `{ui(path, params), edit(path), root(path)}`, built from the root's `data-ui-base`, `data-api-base` and `data-api-root`. `ui` leaves out empty parameters. |
| `ChimUi.api.send(url, opts)` | `fetch` with `cache: 'no-store'` and `Accept: application/json`. A `body` is sent as JSON with `Content-Type: application/json`; a `purpose` adds `X-Chim-Request`. Resolves `{ok, status, data, readable, response}`. A lost connection throws `{message: 'The server could not be reached.', status: 0, code: '', unknown: true, cause}`; an `AbortError` passes through unchanged. |
| `ChimUi.api.json(url, opts)` | Like `send`, but resolves only a successful JSON object. Otherwise it throws `{message, status, code, unknown}`: `code` is the body's string `error`, and `unknown` means a write may have completed (no readable code, or status 500 or above). |
| `ChimUi.guard(isBlocked)` | Registers a check for the one shared `beforeunload` listener and returns a function that removes it. |
| `ChimUi.status(node, text, kind)` | Writes a status line; `kind: 'error'` sets `role="alert"`, anything else `role="status"`. |
| `ChimUi.toast(text, {scope, duration})` | The donor `showToast()`: fills `#toast .message`, adds `show`, and hides it after `duration` ms (default 5000). |
| `ChimUi.page(key, init, options)` | The page bootstrap (below). |

## Page modules

A page script is one call:

```js
ChimUi.page('locations', ctx => {
    'use strict';
    // ctx: {key, root, data, signal, url, api, guard, status, toast, h, escape}
    // page code only: no local escape, fetch wrapper, URL builder or beforeunload listener.
    return () => { /* dispose: stop timers, abort requests, mark the page disposed */ };
}, {root: '.locations-page'});
```

- The root is `options.root` (a selector) or `[data-page="<key>"]`. With no root, nothing runs.
- Nothing runs while `chim-shell.js` is redirecting a legacy `#entity/` bookmark. `options.legacyRedirect: {invalid(root)}` makes the page do that redirect itself.
- On a real page exit (`pagehide` that is not a back/forward-cache entry), `ctx.signal` is aborted and the returned dispose function is called.

Rules:
- Add no new `window.*` names; shared helpers belong here, under `ChimUi`.
- Don't read another script's globals while the file is being parsed. Read them inside `init`.
- Keep each page's own wording for errors. `ChimUi.api.send` lets a page map statuses to its own messages.

Pages on this library so far: `plugins.js`, `locations.js`, `oghma-audit.js`.
