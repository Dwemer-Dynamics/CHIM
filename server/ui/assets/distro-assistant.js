/*
  Distro assistant widget (components/distro-assistant.twig): the bubble and the chat panel. The assistant has no
  settings: the DwemerDistro Launcher's assistant always answers.

  Talks only to /api/v1/assistant/* (LocalAccess + same-origin; POSTs carry X-Chim-Request: assistant). Text from
  the server is always set with textContent, never as HTML. The open conversation id is remembered per browser in
  localStorage as a convenience; the history itself is on the server. The assistant makes changes itself, with no
  approval step, and its answer says what it did. While a turn runs the panel polls; nothing polls while it is closed.
*/
(function () {
    'use strict';

    var root = document.getElementById('chim-assistant');
    if (!root || !root.dataset.api || !window.fetch) {
        return;
    }
    var API = root.dataset.api;
    var PAGE = (root.dataset.page || '').replace(/[^a-z0-9_-]/gi, '').toLowerCase().slice(0, 40);
    var STORE_KEY = 'chimAssistant.conversation';
    var state = {
        status: null,
        conversation: readStore(),
        lastId: 0,
        polling: null,
        open: false,
        sending: false
    };

    var ICONS = {
        chat: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 5h16v10H9l-5 4z"/><path d="M8 9h8M8 12h5"/></svg>',
        plus: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>',
        close: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>'
    };
    var CHIPS = {
        ready: ['Ready', 'ok', 'The DwemerDistro assistant and DwemerDistro are reachable.'],
        read_only: ['No service changes', 'warn', 'DwemerDistro cannot restart services for CHIM yet; settings and database rows still can be changed.'],
        limited: ['Limited', 'warn', 'DwemerDistro tools were not found; only CHIM questions can be answered.'],
        no_distro: ['Update DwemerDistro', 'bad', 'The DwemerDistro assistant answers here, and this DwemerDistro cannot take CHIM\'s tools yet. Update DwemerDistro and make sure it is running.'],
        offline: ['Offline', 'bad', 'The CHIM server did not answer.']
    };

    // ---- DOM ---------------------------------------------------------------------------------------------

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = String(text); }
        return node;
    }

    function iconButton(icon, label, onClick) {
        var button = el('button', 'da-icon');
        button.type = 'button';
        button.title = label;
        button.setAttribute('aria-label', label);
        button.innerHTML = ICONS[icon];
        button.addEventListener('click', onClick);
        return button;
    }

    var bubble = el('button', 'da-bubble');
    bubble.type = 'button';
    bubble.innerHTML = ICONS.chat;
    bubble.setAttribute('aria-controls', 'chim-assistant-panel');
    bubble.setAttribute('aria-expanded', 'false');

    var panel = el('section', 'da-panel');
    panel.id = 'chim-assistant-panel';
    panel.hidden = true;
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-labelledby', 'chim-assistant-title');
    var top = el('div', 'da-top');
    var title = el('h2', 'da-title', 'Assistant');
    title.id = 'chim-assistant-title';
    var chip = el('span', 'da-chip', '…');
    top.appendChild(title);
    top.appendChild(chip);
    top.appendChild(iconButton('plus', 'New conversation', newConversation));
    top.appendChild(iconButton('close', 'Close', function () { setOpen(false); }));
    var log = el('div', 'da-log');
    log.setAttribute('aria-live', 'polite');
    var inputRow = el('form', 'da-input');
    var textarea = el('textarea');
    textarea.placeholder = 'Ask about your distro, services, voices…';
    textarea.setAttribute('aria-label', 'Message');
    textarea.maxLength = 2000;
    var send = el('button', 'da-btn primary', 'Send');
    // A plain button: the shared theme paints every submit button green.
    send.type = 'button';
    send.addEventListener('click', function () { sendText(textarea.value); });
    inputRow.appendChild(textarea);
    inputRow.appendChild(send);
    panel.appendChild(top);
    panel.appendChild(log);
    panel.appendChild(inputRow);
    root.appendChild(panel);
    // The button sits in the top bar's slot (components/top-nav.twig) when the page has one; the panel opens under it.
    var slot = document.querySelector('[data-chim-assistant-slot]');
    // In the bar the button is the assistant's own title: its icon and name in the title face.
    var navLabel = null;
    if (slot) {
        navLabel = el('span', 'da-nav-label', 'Assistant');
        bubble.appendChild(navLabel);
        slot.appendChild(bubble);
        root.classList.add('in-nav');
    } else {
        root.appendChild(bubble);
    }

    // Shows or hides the whole widget: the root and, when the button is in the top bar, its slot.
    function setShown(shown) {
        root.hidden = !shown;
        if (slot) { slot.hidden = !shown; }
    }

    // ---- HTTP --------------------------------------------------------------------------------------------

    function request(method, path, body, csv) {
        var options = { method: method, credentials: 'same-origin', headers: { 'Accept': csv ? 'text/csv' : 'application/json' } };
        if (method === 'POST') {
            options.headers['Content-Type'] = 'application/json';
            options.headers['X-Chim-Request'] = 'assistant';
            options.body = JSON.stringify(body || {});
        }
        return fetch(API + path, options).then(function (response) {
            if (csv && response.ok) {
                if (!/^text\/csv\b/i.test(response.headers.get('Content-Type') || '')) { throw new Error('invalid_csv'); }
                return response.blob();
            }
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (!response.ok) {
                    var error = new Error(data && data.error ? data.error : 'http_' + response.status);
                    error.status = response.status;
                    error.data = data;
                    throw error;
                }
                return data;
            });
        });
    }

    function readStore() {
        try { return window.localStorage.getItem(STORE_KEY) || null; } catch (e) { return null; }
    }

    function writeStore(value) {
        try {
            if (value) { window.localStorage.setItem(STORE_KEY, value); } else { window.localStorage.removeItem(STORE_KEY); }
        } catch (e) { /* storage blocked: the conversation is only kept for this page */ }
    }

    // ---- status ------------------------------------------------------------------------------------------

    function loadStatus() {
        return request('GET', '/status').then(function (status) {
            state.status = status;
            setShown(true);
            title.textContent = status.name || 'Assistant';
            bubble.setAttribute('aria-label', 'Open ' + (status.name || 'the distro assistant'));
            bubble.title = status.name || 'Assistant';
            if (navLabel) { navLabel.textContent = status.name || 'Assistant'; }
            setChip(status.state, status.reason);
            return status;
        }).catch(function (error) {
            if (error.status === 403) {
                setShown(false);
                return null;
            }
            setShown(true);
            setChip('offline');
            return null;
        });
    }

    function setChip(key, reason) {
        var info = CHIPS[key] || CHIPS.offline;
        chip.textContent = info[0];
        chip.className = 'da-chip ' + info[1];
        chip.title = reason ? reason + ' ' + info[2] : info[2];
    }

    // ---- open/close --------------------------------------------------------------------------------------

    function setOpen(open) {
        state.open = open;
        panel.hidden = !open;
        root.classList.toggle('is-open', open);
        bubble.setAttribute('aria-expanded', open ? 'true' : 'false');
        // In the bar the panel drops under the title button, kept on screen.
        if (open && slot) {
            var left = Math.max(16, Math.min(bubble.getBoundingClientRect().left, window.innerWidth - panel.offsetWidth - 16));
            root.style.setProperty('--da-left', left + 'px');
        }
        if (open) {
            loadStatus().then(refresh);
            textarea.focus();
        } else {
            stopPolling();
            bubble.focus();
        }
    }

    bubble.addEventListener('click', function () { setOpen(!state.open); });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && state.open) { setOpen(false); }
    });

    // ---- conversation ------------------------------------------------------------------------------------

    function newConversation() {
        state.conversation = null;
        state.lastId = 0;
        writeStore(null);
        renderEmpty();
        textarea.focus();
    }

    function ensureConversation() {
        if (state.conversation) { return Promise.resolve(state.conversation); }
        return request('POST', '/conversations', {}).then(function (data) {
            state.conversation = data.conversation.id;
            state.lastId = 0;
            writeStore(state.conversation);
            return state.conversation;
        });
    }

    function refresh() {
        if (!state.conversation) {
            renderEmpty();
            return Promise.resolve();
        }
        return request('GET', '/conversations/' + state.conversation + '?after=' + state.lastId).then(function (data) {
            if (state.lastId === 0) { log.textContent = ''; }
            removeTyping();
            (data.messages || []).forEach(function (message) {
                renderMessage(message);
                state.lastId = Math.max(state.lastId, message.id);
            });
            if (state.lastId === 0 && !data.open_turn) { renderEmpty(); }
            if (data.open_turn) { showTyping(); }
            setSending(!!data.open_turn);
            if (data.open_turn) { startPolling(); } else { stopPolling(); loadStatus(); }
            scrollDown();
        }).catch(function (error) {
            if (error.status === 404) {
                newConversation();
                return;
            }
            stopPolling();
            addResult('The assistant could not be reached.', 'bad');
        });
    }

    function startPolling() {
        if (state.polling) { return; }
        state.polling = window.setInterval(refresh, 800);
    }

    function stopPolling() {
        if (state.polling) {
            window.clearInterval(state.polling);
            state.polling = null;
        }
    }

    function sendText(text) {
        text = (text || '').trim();
        if (!text || state.sending) { return; }
        setSending(true);
        ensureConversation().then(function (id) {
            if (state.lastId === 0) { log.textContent = ''; }
            return request('POST', '/conversations/' + id + '/messages', { text: text, page: PAGE || undefined });
        }).then(function () {
            textarea.value = '';
            return refresh();
        }).catch(function (error) {
            setSending(false);
            var messages = {
                busy: 'Still answering your last question.',
                rate_limited: 'Too many questions in a short time. Wait a few minutes.'
            };
            addResult(messages[error.message] || 'The message could not be sent.', 'bad');
        });
    }

    inputRow.addEventListener('submit', function (event) {
        event.preventDefault();
        sendText(textarea.value);
    });
    textarea.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            sendText(textarea.value);
        }
    });
    textarea.addEventListener('input', function () {
        textarea.style.height = '36px';
        textarea.style.height = Math.min(120, textarea.scrollHeight) + 'px';
    });

    function setSending(sending) {
        state.sending = sending;
        send.disabled = sending;
    }

    // ---- rendering ---------------------------------------------------------------------------------------

    function renderEmpty() {
        log.textContent = '';
        var empty = el('div', 'da-empty');
        empty.appendChild(el('strong', null, 'Ask me about your DwemerDistro.'));
        empty.appendChild(document.createTextNode('I can check services, logs, settings and the database, and change them for you.'));
        // Suggested questions are sentences, so they keep their case instead of the button Title Case.
        var suggest = el('div', 'da-suggest chim-keep-case');
        ['Is everything running?', 'Why is TTS slow?', 'Which model does the assistant use?'].forEach(function (text) {
            var button = el('button', null, text);
            button.type = 'button';
            button.addEventListener('click', function () { sendText(text); });
            suggest.appendChild(button);
        });
        empty.appendChild(suggest);
        log.appendChild(empty);
    }

    function renderMessage(message) {
        var node;
        if (message.role === 'user' || message.role === 'assistant') {
            node = el('div', 'da-msg ' + message.role + (message.failed ? ' failed' : ''));
            appendRich(node, message.text);
            if (message.source === 'ptt') { node.appendChild(el('span', 'da-src', 'spoken in game')); }
        } else if (message.role === 'tool') {
            node = el('div', 'da-tool', message.text);
            if (message.csv) { appendCsv(node, message.csv, state.conversation, message.id); }
        } else if (message.role === 'proposal') {
            // Conversations from before direct changes keep their old card titles as plain lines.
            node = el('div', 'da-tool', 'Earlier proposal: ' + message.text);
        } else if (message.role === 'result') {
            node = el('div', 'da-result ' + resultTone(message.text), message.text);
        } else {
            return;
        }
        log.appendChild(node);
    }

    // Use the server's attachment metadata, never a URL from the model's answer.
    function appendCsv(node, csv, conversation, messageId) {
        var button = el('button', 'da-csv', 'Download CSV');
        var expired = false;
        button.type = 'button';
        node.appendChild(button);
        function expire() {
            expired = true;
            button.disabled = true;
            button.textContent = 'CSV Expired';
        }
        if (!csv.seconds_left) { expire(); return; }
        window.setTimeout(expire, csv.seconds_left * 1000);
        button.addEventListener('click', function () {
            button.disabled = true;
            request('POST', '/conversations/' + conversation + '/csv', { token: csv.token }, true).then(function (blob) {
                var url = URL.createObjectURL(blob);
                var link = el('a');
                link.href = url;
                link.download = 'chim-report-' + messageId + '.csv';
                link.click();
                window.setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
                button.disabled = expired;
            }).catch(function (error) {
                if (error.status === 404 || expired) { expire(); return; }
                button.disabled = false;
                button.textContent = 'Retry CSV Download';
            });
        });
    }

    // Answers may use **bold** and `code`; both become elements built from text, never parsed HTML.
    function appendRich(node, text) {
        String(text).split(/(\*\*[^*\n]+\*\*|`[^`\n]+`)/).forEach(function (part) {
            if (/^\*\*[^*\n]+\*\*$/.test(part)) {
                node.appendChild(el('strong', null, part.slice(2, -2)));
            } else if (/^`[^`\n]+`$/.test(part)) {
                node.appendChild(el('code', null, part.slice(1, -1)));
            } else if (part) {
                node.appendChild(document.createTextNode(part));
            }
        });
    }

    function resultTone(text) {
        if (/^Done and verified/.test(text)) { return 'ok'; }
        if (/^Cancelled/.test(text)) { return 'neutral'; }
        return /^Done/.test(text) ? 'neutral' : 'bad';
    }

    function addResult(text, tone) {
        log.appendChild(el('div', 'da-result ' + tone, text));
        scrollDown();
    }

    function showTyping() {
        if (log.querySelector('.da-typing')) { return; }
        var typing = el('div', 'da-typing');
        typing.setAttribute('aria-label', 'Assistant is working');
        typing.innerHTML = '<span></span><span></span><span></span>';
        log.appendChild(typing);
    }

    function removeTyping() {
        var typing = log.querySelector('.da-typing');
        if (typing) { typing.remove(); }
    }

    function scrollDown() {
        log.scrollTop = log.scrollHeight;
    }

    // ---- start -------------------------------------------------------------------------------------------

    loadStatus();
}());
