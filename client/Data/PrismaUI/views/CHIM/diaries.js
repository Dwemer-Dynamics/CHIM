/* Read-only Diaries: the NPCs who wrote in this game on the left, the chosen NPC's diary book on the
   right, ten entries a page, newest first. Receipt-gated rendering; no requests, storage or mutation.
   Web -> native: window.chimDiariesCommand(json) with {"action": "close" | "refresh" | "book" | "play" | "stop",
   "opening", "request"?, "character"?, "offset"?}. Native -> web: window.chimDiariesSetState(json)
   {"opening", "request", "status": "loading" | "ready" | "error" | "closed", "kind": "diarists" | "book",
   "data"}: the diarists [{id, name, entries, latest}] or one book page {character, offset, entries:
   [{id, text, provenance, date, time}], more}. */
(function () {
    'use strict';
    window.chimDiariesVersion = 1;
    // Entries on one book page, as the server reads them.
    var PAGE_SIZE = 10;
    var PROVENANCE = {
        requested: 'On Request',
        after_wait: 'After Waiting',
        after_sleep: 'After Sleeping',
        background_life: 'Background Life'
    };
    var opening = '', request = '', active = false, retired = false;
    // The diarists shown, the one chosen and the book page shown.
    var authors = [], chosen = 0, offset = 0, lastBook = null;
    var number = /^[1-9][0-9]{0,19}$/;
    var authorList = document.getElementById('diaries-authors');
    var book = document.getElementById('diaries-book');
    var bookTitle = document.getElementById('diaries-book-title');
    var list = document.getElementById('diaries-list');
    var audioButton = null, audioStatus = null;
    var newer = document.getElementById('diaries-newer');
    var older = document.getElementById('diaries-older');

    // Decimal receipts stay exact even beyond JavaScript's integer precision.
    function isNewer(left, right) {
        return left.length !== right.length ? left.length > right.length : left > right;
    }

    // The receipt after request, counted as decimal text; '' when it would overflow.
    function nextRequest() {
        var digits = request.split(''), i = digits.length - 1;
        while (i >= 0 && digits[i] === '9') { digits[i--] = '0'; }
        if (i < 0) { digits.unshift('1'); } else { digits[i] = String(Number(digits[i]) + 1); }
        var next = digits.join('');
        return next.length > 20 || isNewer(next, '18446744073709551615') ? '' : next;
    }

    // Sends one command of this opening; a read takes the next receipt first, so older answers are stale.
    function command(action, extra) {
        if (!active || retired || typeof window.chimDiariesCommand !== 'function') { return; }
        var message = {action: action, opening: opening};
        if (action !== 'close') {
            var next = nextRequest();
            if (!next) { return; }
            request = next;
            message.request = next;
        }
        Object.keys(extra || {}).forEach(function (key) { message[key] = extra[key]; });
        window.chimDiariesCommand(JSON.stringify(message));
    }

    function showOnly(state) {
        document.getElementById('loading-indicator').hidden = state !== 'loading';
        document.getElementById('empty-message').hidden = state !== 'empty';
        document.getElementById('error-message').hidden = state !== 'error';
        // Retry is the one way to try again on the error; with nobody to list the author column steps aside.
        document.getElementById('diaries-refresh').hidden = state === 'error';
        document.querySelector('.diaries-authors').hidden = authors.length === 0;
    }

    function authorNamed(id) {
        for (var i = 0; i < authors.length; i++) { if (authors[i].id === id) { return authors[i]; } }
        return null;
    }

    // Asks for a page of the chosen NPC's book; the shown entries stay, dimmed, until it answers.
    function readBook(id, at) {
        clearAudio();
        chosen = id;
        offset = at;
        lastBook = 'book';
        var hadAuthorFocus = authorList.contains(document.activeElement);
        renderAuthors();
        if (hadAuthorFocus) {
            var current = authorList.querySelector('.is-selected');
            if (current) { current.focus(); }
        }
        list.classList.add('is-stale');
        list.setAttribute('aria-busy', 'true');
        if (list.childElementCount === 0) { showOnly('loading'); }
        command('book', {character: id, offset: at});
    }

    function refresh() {
        clearAudio();
        lastBook = 'diarists';
        list.classList.add('is-stale');
        if (authors.length === 0) { showOnly('loading'); }
        command('refresh');
    }

    function renderAuthors() {
        authorList.textContent = '';
        authors.forEach(function (author) {
            var item = document.createElement('li');
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'diaries-author' + (author.id === chosen ? ' is-selected' : '');
            button.setAttribute('aria-pressed', author.id === chosen ? 'true' : 'false');
            var name = document.createElement('span');
            name.className = 'diaries-author-name';
            name.textContent = author.name;
            var meta = document.createElement('span');
            meta.className = 'diaries-author-meta';
            meta.textContent = author.entries + (author.entries === 1 ? ' entry' : ' entries');
            // The date gets its own line so it never splits mid-date.
            if (author.latest) {
                var latest = document.createElement('span');
                latest.className = 'diaries-author-date';
                latest.textContent = ' ' + author.latest;
                meta.appendChild(latest);
            }
            // Every row keeps the rounded frame; the silhouette shows when there is no picture or it fails.
            var frame = document.createElement('span');
            frame.className = 'list-portrait';
            frame.setAttribute('aria-hidden', 'true');
            frame.innerHTML = '<svg viewBox="0 0 44 44"><path d="M22 7a9 9 0 1 1 0 18 9 9 0 1 1 0-18z M5 44q1-16 17-16t17 16z"/></svg>';
            if (typeof author.portrait === 'string' && author.portrait.startsWith('http://')) {
                var portrait = document.createElement('img');
                portrait.alt = '';
                portrait.loading = 'lazy';
                portrait.addEventListener('error', function () {
                    if (!this.onerror) { this.remove(); }
                });
                window.chimPortrait(portrait, author.livePortrait, author.portrait);
                frame.appendChild(portrait);
            }
            button.appendChild(frame);
            button.appendChild(name);
            button.appendChild(meta);
            button.addEventListener('click', function () { readBook(author.id, 0); });
            item.appendChild(button);
            authorList.appendChild(item);
        });
    }

    // Book changes also retire the native job, even while its first section is loading.
    function clearAudio(message) {
        if (audioButton) { audioButton.textContent = 'Play'; }
        if (audioStatus) { audioStatus.textContent = message || ''; }
        if (!message) { audioStatus = null; }
        audioButton = null;
    }

    function renderBook(page) {
        var author = authorNamed(page.character);
        bookTitle.textContent = author ? author.name + "'s Diary" : '';
        list.textContent = '';
        var lastDate = null;
        page.entries.forEach(function (entry) {
            // A heading starts each date; entries of one day stay under it.
            if (entry.date && entry.date !== lastDate) {
                lastDate = entry.date;
                var heading = document.createElement('h4');
                heading.className = 'diary-day';
                heading.textContent = entry.date;
                list.appendChild(heading);
            }
            var row = document.createElement('article');
            row.className = 'diary-entry';
            var header = document.createElement('div');
            header.className = 'entry-header';
            var kind = document.createElement('span');
            kind.className = 'entry-speaker';
            kind.textContent = PROVENANCE[entry.provenance] || '';
            var time = document.createElement('span');
            time.className = 'entry-timestamp';
            time.textContent = entry.time;
            header.appendChild(kind);
            header.appendChild(time);
            var status = document.createElement('span');
            status.setAttribute('role', 'status');
            var play = document.createElement('button');
            play.type = 'button';
            play.className = 'btn-retry';
            play.textContent = 'Play';
            play.title = 'Read this entry aloud using the author’s voice service';
            play.addEventListener('click', function () {
                if (list.classList.contains('is-stale')) { return; }
                var stopping = audioButton === play;
                clearAudio();
                if (stopping) { command('stop'); return; }
                audioButton = play;
                audioStatus = status;
                play.textContent = 'Stop';
                status.textContent = 'Preparing audio…';
                command('play', {entry: entry.id});
            });
            header.appendChild(status);
            header.appendChild(play);
            var text = document.createElement('div');
            text.className = 'entry-text';
            text.textContent = entry.text;
            row.appendChild(header);
            row.appendChild(text);
            list.appendChild(row);
        });
        newer.hidden = page.offset === 0;
        older.hidden = !page.more;
        showOnly(page.entries.length === 0 ? 'empty' : '');
        book.scrollTop = 0;
        if (author && page.entries.length) {
            window.chimAnnounce('book', opening + ':' + request, bookTitle.textContent + ', entries ' +
                (page.offset + 1) + ' to ' + (page.offset + page.entries.length));
        }
    }

    function validAuthors(data) {
        return Array.isArray(data) && data.length <= 200 && data.every(function (author) {
            return author && typeof author.id === 'number' && author.id > 0 && typeof author.name === 'string'
                && typeof author.entries === 'number' && typeof author.latest === 'string';
        });
    }

    function validBook(data) {
        return !!data && typeof data.character === 'number' && typeof data.offset === 'number' && typeof data.more === 'boolean'
            && Array.isArray(data.entries) && data.entries.length <= PAGE_SIZE && data.entries.every(function (entry) {
                return entry && typeof entry.id === 'string' && typeof entry.text === 'string' && typeof entry.provenance === 'string'
                    && typeof entry.date === 'string' && typeof entry.time === 'string';
            });
    }

    // A closed or older opening or read cannot restore rows, even after an asynchronous interop delay.
    window.chimDiariesSetState = function (json) {
        var data;
        try { data = JSON.parse(json); } catch (error) { return; }
        if (!data || typeof data.opening !== 'string' || !number.test(data.opening)
            || typeof data.request !== 'string' || !number.test(data.request)) { return; }
        if (data.kind === 'audio') {
            if (!active || retired || data.opening !== opening || data.request !== request || !audioButton) { return; }
            if (data.status === 'playing') { audioStatus.textContent = 'Playing'; }
            else if (data.status === 'loading') { audioStatus.textContent = 'Preparing audio…'; }
            else if (data.status === 'busy') { clearAudio('Voice busy. Try again shortly.'); }
            else { clearAudio(data.status === 'ready' ? '' : 'Voice unavailable.'); }
            return;
        }
        if (['loading', 'ready', 'error', 'closed'].indexOf(data.status) < 0) { return; }
        if (isNewer(data.opening, opening)) {
            if (data.status !== 'loading') { return; }
            var photo = document.querySelector('#player-diary img');
            photo.hidden = true;
            photo.onload = function () { photo.hidden = false; };
            photo.onerror = function () { photo.hidden = true; };
            if (/^https?:\/\/[^\s"'<>]+\/api\/v1\/gallery\/file\/[a-f0-9-]{36}$/.test(data.playerPortrait)) photo.src = data.playerPortrait;
            else photo.removeAttribute('src');
            opening = data.opening;
            request = '';
            clearAudio();
            active = true;
            retired = false;
            authors = [];
            chosen = 0;
            offset = 0;
            lastBook = 'diarists';
            authorList.textContent = '';
            bookTitle.textContent = '';
            list.textContent = '';
            newer.hidden = true;
            older.hidden = true;
            book.focus();
        } else if (data.opening !== opening || !active || (retired && data.status !== 'closed')) { return; }
        if (isNewer(request, data.request)) { return; }
        request = data.request;
        if (data.status === 'closed') {
            clearAudio();
            active = false;
            list.textContent = '';
            authorList.textContent = '';
            return;
        }
        if (data.status === 'loading') {
            showOnly(list.childElementCount > 0 ? '' : 'loading');
            return;
        }
        list.classList.remove('is-stale');
        list.removeAttribute('aria-busy');
        if (data.status === 'error') {
            lastBook = data.kind === 'book' ? 'book' : 'diarists';
            showOnly('error');
            return;
        }
        if (data.kind === 'diarists') {
            if (!validAuthors(data.data)) { showOnly('error'); return; }
            authors = data.data;
            if (authors.length === 0) {
                chosen = 0;
                renderAuthors();
                bookTitle.textContent = '';
                list.textContent = '';
                newer.hidden = true;
                older.hidden = true;
                showOnly('empty');
                return;
            }
            // The NPC read before stays chosen after a Refresh; otherwise the most recent writer.
            var keep = authorNamed(chosen);
            readBook(keep ? keep.id : authors[0].id, keep ? offset : 0);
            return;
        }
        if (!validBook(data.data) || data.data.character !== chosen) { showOnly('error'); return; }
        renderBook(data.data);
    };

    function closeDiaries() {
        clearAudio();
        command('close');
        retired = true;
        list.textContent = '';
        authorList.textContent = '';
    }

    document.getElementById('narrator-diary').addEventListener('click', function () { command('narratorDiary'); });
    document.getElementById('player-diary').addEventListener('click', function () { command('playerDiary'); });
    document.getElementById('diaries-refresh').addEventListener('click', refresh);
    document.getElementById('diaries-retry').addEventListener('click', function () {
        if (lastBook === 'book' && chosen) { readBook(chosen, offset); } else { refresh(); }
    });
    document.getElementById('diaries-close').addEventListener('click', closeDiaries);
    newer.addEventListener('click', function () { readBook(chosen, Math.max(0, offset - PAGE_SIZE)); });
    older.addEventListener('click', function () { readBook(chosen, offset + PAGE_SIZE); });
    // Escape gives input back to gameplay through the native owner.
    document.addEventListener('keydown', function (event) {
        if (authorList.contains(event.target) && ['ArrowDown', 'ArrowUp', 'Home', 'End'].indexOf(event.key) !== -1) {
            var buttons = authorList.querySelectorAll('button');
            var index = Array.prototype.indexOf.call(buttons, event.target);
            if (index < 0) { return; }
            event.preventDefault();
            var next = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1 :
                index + (event.key === 'ArrowDown' ? 1 : -1);
            buttons[Math.max(0, Math.min(next, buttons.length - 1))].focus();
            return;
        }
        if (event.key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            closeDiaries();
        }
    });
}());
