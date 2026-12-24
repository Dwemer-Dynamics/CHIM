/** Rates and explains recorded replies, summarises ratings and compares connectors. Loaded on the AI Responses tab
    after the shared Activity script; roleplay-responses.js adds its buttons to the list. Rating and the summary table
    send nothing to a provider. Each replay, explanation and written summary costs one explicit provider call.
    No answer is delivered to the game.
    Not unused: roleplay-responses.js shows its Compare and Explain buttons only when this script has set
    window.ChimReplyRatings, so deleting it hides both buttons without any error (gone in bb5ef4b9 and f15b0d36). */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting || !window.ChimRoleplayActivity) return;
    const root = document.querySelector('.roleplay-page');
    const {api, escape, openDetail, signal} = window.ChimRoleplayActivity;
    const MARKER = 'reply-review';
    const validId = id => typeof id === 'string' && /^[1-9][0-9]{0,18}$/.test(id);
    const score = value => Number.isInteger(value) && value >= 1 && value <= 5;
    const responses = scope => '/playthrough/' + encodeURIComponent(scope) + '/responses';
    const tagLabel = tag => String(tag).replace(/_/g, ' ');
    const stars = value => score(value)
        ? `<span class="reply-stars" role="img" aria-label="Rated ${value} of 5">${'★'.repeat(value)}${'☆'.repeat(5 - value)}</span>`
        : '<span class="reply-stars reply-unrated">Not rated</span>';

    // Changes carry the marker header, so the server accepts them only from one of its own pages.
    const send = async (method, path, body = {}) => {
        let response;
        let data = null;
        try {
            response = await fetch(root.dataset.apiBase + path, {
                method, cache:'no-store', signal, body:JSON.stringify(body),
                headers:{'Content-Type':'application/json', Accept:'application/json', 'X-Chim-Request':MARKER}
            });
            data = await response.json().catch(error => { if (signal.aborted) throw error; return null; });
        } catch (error) {
            if (signal.aborted) throw error;
            throw new Error('The server could not be reached. Check that it is running, then retry.');
        }
        if (!response.ok) {
            if (data?.error === 'invalid_origin') throw new Error('The server refused this page. Reload it from the address of the CHIM server and retry.');
            throw new Error(typeof data?.error === 'string' && data.error ? data.error : `The change failed (HTTP ${response.status}).`);
        }
        if (data === null || typeof data !== 'object') throw new Error('The server sent an unreadable reply. Retry.');
        return data;
    };

    // Adds a block between the dialog's status line and its text pane.
    const panel = (view, html) => {
        const node = document.createElement('div');
        node.className = 'rating-panel';
        node.innerHTML = html;
        view.node.insertBefore(node, view.body);
        return node;
    };

    // The full rating form: score, fixed tags, a note and the line the player wanted instead.
    const openRate = async (scope, item, opener, onChange) => {
        const id = item.log_id;
        const view = openDetail({title:'Rate Reply · Log #' + (validId(id) ? id : ''), loading:'Loading rating…', scope, opener});
        try {
            if (!validId(id)) throw new Error('Invalid response link.');
            const data = await api(responses(scope) + '/' + id + '/rating');
            if (!view.live()) return;
            const rules = data.rules;
            if (data.log_id !== id || !Array.isArray(rules?.tags)) throw new Error('The returned rating does not match this reply.');
            let stored = data.rating;
            view.status.textContent = 'A rating is stored with this log entry only. It is not sent to a provider and does not change prompts.';
            const form = panel(view, `<p class="rating-scale">Reply Preview (first 400 characters)</p><blockquote class="rating-reply"></blockquote><form class="rating-form">
                <fieldset><legend>Score</legend>${[1,2,3,4,5].map(value => `<label><input type="radio" name="rating" value="${value}" required> ${value}</label>`).join('')}<span class="rating-scale">1 is bad, 5 is good</span></fieldset>
                <fieldset><legend>Tags (optional)</legend>${rules.tags.map(tag => `<label><input type="checkbox" name="tags" value="${escape(tag)}"> ${escape(tagLabel(tag))}</label>`).join('')}</fieldset>
                <label>Note (optional)<textarea name="note" rows="3" maxlength="${Number(rules.max_note_length)}"></textarea></label>
                <label>What It Should Have Said (optional)<textarea name="expected_reply" rows="3" maxlength="${Number(rules.max_expected_reply_length)}"></textarea></label>
                <div class="event-actions"><button type="submit" class="btn-save">Save Rating</button><button type="button" data-remove>Remove Rating</button></div></form>`).querySelector('form');
            form.previousElementSibling.textContent = item.response_preview || 'No reply text was recorded.';
            const remove = form.querySelector('[data-remove]');
            const fill = () => {
                for (const input of form.querySelectorAll('[name=rating]')) input.checked = Number(input.value) === stored?.rating;
                for (const input of form.querySelectorAll('[name=tags]')) input.checked = stored?.tags?.includes(input.value) ?? false;
                form.elements.note.value = stored?.note ?? '';
                form.elements.expected_reply.value = stored?.expected_reply ?? '';
                remove.hidden = !stored;
            };
            fill();
            const change = async (work, done, refocus = false) => {
                for (const button of form.querySelectorAll('button')) button.disabled = true;
                let saved = false;
                try {
                    const answer = await work();
                    if (!view.live()) return;
                    stored = answer.rating;
                    fill();
                    view.status.className = '';
                    view.status.textContent = done;
                    onChange?.(id, stored?.rating ?? null);
                    saved = true;
                } catch (error) { view.fail(error); } finally {
                    if (view.live()) {
                        for (const button of form.querySelectorAll('button')) button.disabled = false;
                        // The Remove button hides itself, so focus moves to the score instead of being lost.
                        if (saved && refocus) form.querySelector('[name=rating]:enabled')?.focus();
                    }
                }
            };
            form.addEventListener('submit', event => {
                event.preventDefault();
                const values = new FormData(form);
                change(() => send('PUT', responses(scope) + '/' + id + '/rating', {
                    rating:Number(values.get('rating')), tags:values.getAll('tags'), note:values.get('note'), expected_reply:values.get('expected_reply')
                }), 'Rating saved.');
            });
            remove.addEventListener('click', () => { change(() => send('DELETE', responses(scope) + '/' + id + '/rating'), 'Rating removed.', true); });
        } catch (error) { view.fail(error); }
    };

    // One answer in the comparison: who wrote it, how it went, the text, and five score buttons. A quick score keeps
    // the tags and notes already saved for that answer.
    const replyCard = (scope, reply, view, onChange) => {
        const card = document.createElement('article');
        card.className = 'rating-card';
        const original = reply.replay_of_id === null;
        card.innerHTML = `<h3>${original ? 'Original' : 'Replay'} · Log #${escape(reply.log_id)}</h3>
            <p class="rating-card-meta">${escape(reply.connector_label || (reply.driver ? 'Unnamed · ' + reply.driver : 'Unnamed connector'))}<br>${escape(reply.model)}<br>${escape(reply.status)}${reply.status === 'failed' && Number.isInteger(reply.http_status) ? ' · HTTP ' + escape(reply.http_status) : ''}${reply.duration_ms === null ? '' : ' · ' + escape(reply.duration_ms) + ' ms'}${reply.total_tokens === null ? '' : ' · ' + escape(reply.total_tokens) + ' tokens'}</p>
            <pre></pre>${reply.error_message ? '<p class="error"></p>' : ''}
            <div class="rating-quick" role="group" aria-label="Score for log ${escape(reply.log_id)}">${[1,2,3,4,5].map(value => `<button type="button" data-score="${value}">${value}</button>`).join('')}</div><p class="rating-card-state" role="status"></p>`;
        card.querySelector('pre').textContent = reply.reply || 'No reply text was recorded.';
        if (reply.error_message) card.querySelector('.error').textContent = reply.error_message;
        const state = card.querySelector('.rating-card-state');
        let stored = reply.rating;
        const show = () => {
            for (const button of card.querySelectorAll('[data-score]')) button.setAttribute('aria-pressed', String(Number(button.dataset.score) === stored?.rating));
            state.className = 'rating-card-state';
            state.innerHTML = stars(stored?.rating ?? null);
        };
        show();
        for (const button of card.querySelectorAll('[data-score]')) {
            button.addEventListener('click', async () => {
                for (const other of card.querySelectorAll('[data-score]')) other.disabled = true;
                try {
                    const answer = await send('PUT', responses(scope) + '/' + reply.log_id + '/rating', {
                        rating:Number(button.dataset.score), tags:stored?.tags ?? [], note:stored?.note ?? '', expected_reply:stored?.expected_reply ?? ''
                    });
                    if (!view.live()) return;
                    stored = answer.rating;
                    show();
                    onChange?.(reply.log_id, stored?.rating ?? null);
                } catch (error) { if (view.live()) { state.className = 'rating-card-state error'; state.textContent = error.message; } } finally { for (const other of card.querySelectorAll('[data-score]')) other.disabled = false; }
            });
        }
        return card;
    };

    // The recorded request beside its replays. Replays are sent one connector at a time, only when the button is pressed.
    const openCompare = async (scope, item, opener, onChange) => {
        const id = item.replay_of_id ?? item.log_id;
        const view = openDetail({title:'Compare Connectors · Log #' + (validId(id) ? id : ''), loading:'Loading comparison…', scope, opener});
        try {
            if (!validId(id)) throw new Error('Invalid response link.');
            const [data, connectors] = await Promise.all([api(responses(scope) + '/' + id + '/replays'), api('/llm-connector?limit=200&order=id')]);
            if (!view.live()) return;
            if (data.original?.log_id !== id || !Array.isArray(data.replays) || !Array.isArray(connectors.items)) throw new Error('The returned comparison does not match this reply.');
            let used = data.replays.length;
            // Replays name the connector; its ID is only the submitted value.
            const replayName = (cid) => { const item = connectors.items.find(entry => Number(entry.id) === cid); return item ? (item.label || (item.driver ? 'Unnamed · ' + item.driver : 'Unnamed connector')) : 'the chosen connector'; };
            view.status.textContent = 'Each replay sends the recorded prompt to the chosen connector once and costs one provider call. A replay is only stored in the request log: nothing is sent to the game and no game state changes.';
            const tools = panel(view, `<form class="rating-form"><fieldset><legend>Replay On</legend>${connectors.items.length
                ? connectors.items.map(connector => `<label><input type="checkbox" name="connector" value="${escape(connector.id)}"> ${escape(connector.label || (connector.driver ? 'Unnamed · ' + connector.driver : 'Unnamed connector'))} · ${escape(connector.model || 'no model')}</label>`).join('')
                : 'No LLM connector is configured.'}</fieldset>
                <div class="event-actions"><button type="submit" title="Sends the recorded prompt once to each selected connector.">Replay On Selected Connectors (1 provider call each)</button><span class="rating-scale" data-left></span></div></form><div class="rating-compare"></div>`);
            const form = tools.querySelector('form');
            const grid = tools.querySelector('.rating-compare');
            const left = tools.querySelector('[data-left]');
            const showLeft = () => { left.textContent = `${Math.max(0, data.max_replays - used)} of ${data.max_replays} replays left for this reply`; };
            showLeft();
            for (const reply of [data.original, ...data.replays]) grid.append(replyCard(scope, reply, view, onChange));
            form.addEventListener('submit', async event => {
                event.preventDefault();
                const chosen = new FormData(form).getAll('connector').map(Number).filter(value => Number.isSafeInteger(value) && value > 0);
                view.status.className = '';
                if (!chosen.length) { view.status.textContent = 'Choose at least one connector.'; return; }
                if (chosen.length > data.max_replays - used) { view.fail(new Error('That is more replays than this reply has left.')); return; }
                const button = form.querySelector('button');
                button.disabled = true;
                let stored = 0;
                try {
                    for (const [index, connector] of chosen.entries()) {
                        view.status.textContent = `Replaying on ${replayName(connector)} (${index + 1} of ${chosen.length})… This can take a while.`;
                        const answer = await send('POST', responses(scope) + '/' + id + '/replays', {connector_id:connector});
                        if (!view.live()) return;
                        used++;
                        stored++;
                        showLeft();
                        const card = replyCard(scope, answer.replay, view, onChange);
                        // The server's notes on how the replay differs from the original request, shown as text.
                        const notes = (Array.isArray(answer.warnings) ? answer.warnings : []).filter(note => typeof note === 'string' && note);
                        if (answer.body_matches === false && !notes.length) notes.push('The request body differs from the original.');
                        for (const note of notes) {
                            const line = document.createElement('p');
                            line.className = 'error';
                            line.textContent = 'Warning: ' + note;
                            card.querySelector('pre').before(line);
                        }
                        grid.append(card);
                    }
                    view.status.textContent = `Done: ${chosen.length} replay${chosen.length === 1 ? '' : 's'} stored. Refresh the list to see them as rows.`;
                } catch (error) {
                    view.fail(error, ` ${stored} of ${chosen.length} replay${chosen.length === 1 ? ' was' : 's were'} stored before this. A request that failed may still have reached the provider; check the request log before retrying.`);
                } finally { if (view.live()) button.disabled = false; }
            });
        } catch (error) { view.fail(error); }
    };

    // Send the recorded prompt and raw reply with the player's question, only after an explicit submit.
    const openExplain = async (scope, item, opener, global = false) => {
        const id = item.log_id;
        const view = openDetail({title:'Explain Response · Log #' + (validId(id) ? id : ''), loading:'Loading connectors…', scope, opener});
        try {
            if (!validId(id)) throw new Error('Invalid response link.');
            const connectors = await api('/llm-connector?limit=200&order=id');
            if (!view.live()) return;
            if (!Array.isArray(connectors.items)) throw new Error('Could not read the connectors.');
            const host = connector => {
                try { return new URL(connector.url).host || 'unknown host'; } catch { return 'unknown host'; }
            };
            const options = connectors.items.map(connector => `<option value="${escape(connector.id)}"${Number(connector.id) === item.connector_id ? ' selected' : ''}>${escape(connector.label || 'Unnamed connector')} · ${escape(connector.model || 'no model')} · ${escape(host(connector))}</option>`).join('');
            view.status.textContent = 'One provider call sends the recorded prompt, raw response and your question to the selected connector. The request and explanation are stored in the local LLM log, not sent to the game. Closing this dialog does not stop a request.';
            const form = panel(view, `<form class="rating-form">
                <label>Question<textarea name="question" rows="4" maxlength="2000" required></textarea></label>
                <label>Analysis Connector<select name="connector" required><option value="">Choose a connector</option>${options}</select></label>
                <div class="event-actions"><button type="submit" class="btn-save">Ask About This Response (1 provider call)</button></div>
                </form>`).querySelector('form');
            form.elements.question.focus();
            form.addEventListener('submit', async event => {
                event.preventDefault();
                const question = form.elements.question.value.trim();
                const connectorId = Number(form.elements.connector.value);
                if (!question || !Number.isSafeInteger(connectorId) || connectorId < 1) {
                    view.fail(new Error('Enter a question and choose a connector.'));
                    return;
                }
                const button = form.querySelector('button');
                button.disabled = true;
                form.elements.question.disabled = true;
                form.elements.connector.disabled = true;
                view.body.textContent = '';
                view.status.className = '';
                view.status.textContent = 'Asking about the response… This can take a while.';
                try {
                    const path = global
                        ? '/llm-request-log/roleplay/' + id + '/explanation'
                        : responses(scope) + '/' + id + '/explanation';
                    const answer = await send('POST', path, {question, connector_id:connectorId});
                    if (!view.live()) return;
                    if ((global ? answer.log_id !== id : answer.playthrough_id !== scope || answer.log_id !== id)
                        || typeof answer.explanation !== 'string' || !answer.explanation.trim()) {
                        throw new Error('The server returned an invalid explanation.');
                    }
                    view.body.textContent = answer.explanation;
                    view.status.textContent = 'Explanation complete. It is an analysis, not a confirmed account of the model’s reasoning.';
                } catch (error) {
                    if (view.live()) view.fail(error, ' The request may have reached the provider; check the request log before retrying.');
                } finally {
                    if (view.live()) {
                        button.disabled = false;
                        form.elements.question.disabled = false;
                        form.elements.connector.disabled = false;
                    }
                }
            });
        } catch (error) { view.fail(error); }
    };

    // Counts and averages per connector, model and purpose; changing the period reads again.
    const openSummary = (scope, opener) => {
        const view = openDetail({title:'Rating Summary', loading:'Loading summary…', scope, opener});
        const tools = panel(view, `<form class="rating-form"><label>Period<select name="days"><option value="">All time</option>${[1,7,30,90].map(days => `<option value="${days}">Last ${days} day${days === 1 ? '' : 's'}</option>`).join('')}</select></label></form><div class="table-container" tabindex="0" role="region" aria-label="Rating summary"></div>`);
        const table = tools.querySelector('.table-container');
        // Only the latest period read may change the page; an older answer arriving late is dropped.
        let latest = 0;
        // Connector names for the rows (read once); a group shows its driver when the connector is not listed.
        let names = null;
        const connectorNames = () => names || (names = api('/llm-connector?limit=200&order=id')
            .then(list => new Map((Array.isArray(list?.items) ? list.items : []).map(item => [Number(item.id), item.label])), () => new Map()));
        const groupName = (group, known) => group.connector_id === null || group.connector_id === undefined ? 'No connector'
            : known.get(Number(group.connector_id)) || (group.driver ? 'Unnamed · ' + group.driver : 'Unnamed connector');
        const read = async days => {
            const mine = ++latest;
            table.innerHTML = '';
            view.status.className = '';
            view.status.textContent = 'Loading summary…';
            try {
                const [data, known] = await Promise.all([api(responses(scope) + '/rating-summary' + (days ? '?' + new URLSearchParams({days}) : '')), connectorNames()]);
                if (!view.live() || mine !== latest) return;
                if (!Array.isArray(data.groups)) throw new Error('Invalid rating summary. Retry.');
                view.status.className = '';
                view.status.textContent = data.total
                    ? `${data.total} rated repl${data.total === 1 ? 'y' : 'ies'}, average ${data.average}. Periods count back from now by the time each reply was recorded.${data.truncated ? ' Only the newest ratings were counted.' : ''}`
                    : 'No rated replies in this period. Use Rate on a row of the list first.';
                table.innerHTML = data.groups.length ? `<table><thead><tr>${['Connector','Model','Purpose','Ratings','Average','1','2','3','4','5','Tags'].map(label => `<th scope="col">${label}</th>`).join('')}</tr></thead><tbody>${data.groups.map(group => `<tr><td>${escape(groupName(group, known))}</td><td>${escape(group.model)}</td><td>${escape(group.purpose ?? 'Not recorded')}</td><td>${escape(group.count)}</td><td>${escape(group.average)}</td>${[1,2,3,4,5].map(value => `<td>${escape(group.scores?.[value] ?? 0)}</td>`).join('')}<td>${Object.entries(group.tags ?? {}).map(([tag, count]) => escape(tagLabel(tag)) + ' ×' + escape(count)).join(', ')}</td></tr>`).join('')}</tbody></table>` : '';
            } catch (error) { if (mine === latest) { table.innerHTML = ''; view.fail(error); } }
        };
        tools.querySelector('select').addEventListener('change', event => { read(event.target.value); });
        read('');
    };

    // The stored text about what is rated well and badly; writing a new one is a separate, explicit provider call.
    const openInsight = async (scope, opener) => {
        const view = openDetail({title:'What I Rate Well and Badly', loading:'Loading stored summary…', scope, opener});
        const show = (data, written = false) => {
            view.status.className = '';
            view.body.textContent = data.insight?.text ?? '';
            view.status.textContent = data.insight
                ? `Written ${data.insight.created_at} by ${data.insight.model} (log #${data.insight.log_id}). This text is only shown here; it is not added to prompts.`
                : written ? 'The provider call finished but no summary was recorded. Check the request logs for this call.'
                : `No summary has been written yet. It needs at least ${data.min_ratings} rated replies.`;
        };
        try {
            const stored = await api(responses(scope) + '/rating-insight');
            if (!view.live()) return;
            show(stored);
            const write = document.createElement('button');
            write.type = 'button';
            write.textContent = 'Summarise Now (1 provider call)';
            write.title = 'Sends your best and worst rated replies, with your tags and notes, to the Characters & World connector or the default background connector.';
            const copy = document.createElement('button');
            copy.type = 'button';
            copy.textContent = 'Copy Text';
            view.actions.prepend(write, copy);
            copy.addEventListener('click', async () => {
                if (!view.body.textContent) return;
                try { await navigator.clipboard.writeText(view.body.textContent); if (view.live()) view.status.textContent = 'Summary copied.'; }
                catch { if (view.live()) view.status.textContent = 'Clipboard unavailable. Select the text and copy it manually.'; }
            });
            write.addEventListener('click', async () => {
                write.disabled = true;
                view.status.className = '';
                view.status.textContent = 'Writing the summary… This can take a while.';
                try {
                    const data = await send('POST', responses(scope) + '/rating-insight');
                    if (view.live()) show(data, true);
                } catch (error) { view.fail(error); } finally { if (view.live()) write.disabled = false; }
            });
        } catch (error) { view.fail(error); }
    };

    window.ChimReplyRatings = {openCompare, openExplain, openInsight, openRate, openSummary, stars};
})();
