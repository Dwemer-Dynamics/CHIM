/** Reads scoped generation attempts without sending requests or consuming queued dialogue. The Compare and Explain
    buttons open the dialogs of roleplay-ratings.js, which alone sends provider requests. */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const content = document.querySelector('#roleplay-content');
    if (!window.ChimRoleplayActivity) {
        content.innerHTML = '<p class="error" role="alert">The Activity script did not load, so no responses were requested. Reload this page.</p>';
        return;
    }
    const {api, escape, loadFilters, openDetail, pagination, params, readPage, showError, url, signal} = window.ChimRoleplayActivity;
    const limit = ['50','100','200'].includes(params.get('limit')) ? Number(params.get('limit')) : 50;
    const validId = id => typeof id === 'string' && /^[1-9][0-9]{0,18}$/.test(id);
    const recorded = value => value !== null && value !== undefined && value !== '' && !(Array.isArray(value) && !value.length);
    const pretty = value => JSON.stringify(value, null, 2) ?? String(value);
    // A recorded timestamp as the viewer's local [date, time] in the UI's one format; null when it does not parse.
    // Stored values may be PostgreSQL text ("2026-12-21 02:58:00.123456+00"); a value without a zone is UTC.
    const stamp = value => {
        let text = String(value ?? '').trim().replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00');
        if (/T\d{2}:\d{2}(:\d{2}(\.\d+)?)?$/.test(text)) text += 'Z';
        const date = new Date(text);
        if (value === null || value === undefined || value === '' || !Number.isFinite(date.getTime())) return null;
        return [date.toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric'}), date.toLocaleTimeString('en-US', {hour:'numeric', minute:'2-digit'})];
    };
    const shortTime = value => { const parts = stamp(value); return parts ? parts.join(' ') : value; };
    // Stored lowercase states and purposes ("completed", "dialogue") read as labels.
    const label = value => { const text = String(value ?? ''); return text ? text.charAt(0).toUpperCase() + text.slice(1).replace(/_/g, ' ') : text; };
    // Builds an element from a tag, a class name and children (nodes or text); empty children are skipped.
    const node = (tag, className = '', ...children) => {
        const element = document.createElement(tag);
        if (className) element.className = className;
        element.append(...children.filter(child => child !== null && child !== undefined && child !== ''));
        return element;
    };
    const jsonDetails = (label, value) => recorded(value) ? node('details', '', node('summary', '', label), node('pre', '', pretty(value))) : null;

    // Compare and Explain are optional page furniture: without their script the list still reads as before.
    const ratings = window.ChimReplyRatings ?? null;
    // A replay row carries this status instead of its original's dialogue request status.
    const dialogueStatus = status => status === 'not_sent' ? 'Not sent to the game (replay)' : status;

    // The prompt messages as readable blocks, with the request settings and exact HTTP body expandable below.
    const promptSection = item => {
        const section = node('section', 'response-detail-section', node('h3', '', 'Prompt'));
        if (!recorded(item.request) && !recorded(item.request_body)) {
            section.append(node('p', 'muted', 'No prompt was recorded for this attempt.'));
            return section;
        }
        const messages = Array.isArray(item.request?.messages) ? item.request.messages
            : Array.isArray(item.request_body?.messages) ? item.request_body.messages : [];
        if (!messages.length) {
            section.append(node('pre', '', pretty({request:item.request, request_body:item.request_body})));
            return section;
        }
        for (const [index, message] of messages.entries()) {
            const role = typeof message?.role === 'string' && message.role ? message.role : 'Message';
            const content = typeof message?.content === 'string' ? message.content : pretty(message?.content);
            const extra = Object.fromEntries(Object.entries(message ?? {}).filter(([key]) => !['role', 'content'].includes(key)));
            const block = node('section', 'response-prompt-message', node('h4', '', `${role} · ${index + 1}`), node('div', 'response-message-text', content),
                Object.keys(extra).length ? jsonDetails('Additional message data', extra) : null);
            block.dataset.role = role.toLowerCase();
            section.append(block);
        }
        const settings = Object.fromEntries(Object.entries(item.request ?? {}).filter(([key]) => key !== 'messages'));
        section.append(...[jsonDetails('Request settings', settings), jsonDetails('Exact HTTP request body', item.request_body)].filter(Boolean));
        return section;
    };

    // Offer the exact recorded prompt for copying; without clipboard access the same text is selected for manual copying.
    const addCopy = (view, text) => {
        const copy = document.createElement('button');
        copy.type = 'button';
        copy.textContent = 'Copy prompt';
        view.actions.prepend(copy);
        let manual = null;
        copy.addEventListener('click', async () => {
            if (copy.disabled || !view.live()) return;
            copy.disabled = true;
            try {
                await navigator.clipboard.writeText(text);
                if (view.live()) view.status.textContent = 'Prompt copied.';
            } catch {
                if (!view.live()) return;
                if (!manual) {
                    manual = document.createElement('textarea');
                    manual.className = 'response-prompt-manual';
                    manual.readOnly = true;
                    manual.rows = 8;
                    manual.setAttribute('aria-label', 'Prompt text for manual copying');
                    manual.value = text;
                    view.node.querySelector('.chim-dialog-foot').before(manual);
                }
                view.status.textContent = 'Clipboard unavailable. Copy the selected prompt text manually.';
                manual.focus();
                manual.select();
            } finally {
                if (view.live()) copy.disabled = false;
            }
        });
    };

    // One popup per attempt: key facts, then the response, then the prompt. Timeline membership is rechecked on every
    // read, and a closed popup cannot receive a late result.
    const openResponse = async (scope, id, opener = null, global = false) => {
        const valid = validId(id);
        const view = openDetail({title:valid ? 'Log #' + id : 'AI response', loading:'Loading recorded detail…', record:valid ? {record:id} : null, scope, opener});
        try {
            if (!valid) throw new Error('Invalid response link.');
            const detail = global
                ? await api('/llm-request-log/roleplay/' + encodeURIComponent(id))
                : await api('/playthrough/' + encodeURIComponent(scope) + '/responses/' + encodeURIComponent(id));
            if (!view.live()) return;
            const item = detail.item;
            if (global ? String(item?.id) !== id : detail.playthrough_id !== scope || item?.id !== id) {
                throw new Error('The returned response does not match this timeline and log.');
            }
            const facts = [
                ['Generation', label(item.status)],
                ...(global ? [] : [['Dialogue request', label(dialogueStatus(detail.dialogue?.dialogue_status) ?? 'none')]]),
                ['Model', item.model],
                ['LLM time', recorded(item.duration_ms) ? item.duration_ms + ' ms' : 'Not recorded'],
                ['HTTP status', item.http_status],
                ['Started', shortTime(item.created_at)],
                ['Finished', shortTime(item.finished_at)],
                ...(validId(item.replay_of_id) ? [['Replay of', '#' + item.replay_of_id]] : []),
            ].filter(([, value]) => recorded(value));
            const answer = typeof item.response_data?.message === 'string' && item.response_data.message
                ? item.response_data.message : item.response_content;
            const response = node('section', 'response-detail-section', node('h3', '', 'Response'),
                typeof answer === 'string' && answer ? node('div', 'response-answer', answer) : node('p', 'muted', 'No response text was recorded for this attempt.'),
                item.error_message ? node('p', 'error', String(item.error_message)) : null,
                jsonDetails('Raw response data', {response_content:item.response_content, response_data:item.response_data, response_envelope:item.response_envelope, finish_reason:item.finish_reason, error_class:item.error_class, error_message:item.error_message}));
            const more = jsonDetails('More details', {driver:item.driver, connector_settings:item.connector_settings, request_id:detail.dialogue?.request_id ?? item.correlation_id, usage:item.usage, cost:item.cost});
            view.body.replaceWith(node('div', 'response-detail',
                node('dl', 'response-facts', ...facts.map(([label, value]) => node('div', '', node('dt', '', label), node('dd', '', String(value))))),
                response, promptSection(item), more));
            view.status.textContent = global
                ? 'Recorded private LLM request data. This global view does not confirm delivery or speech. No request was sent.'
                : 'Recorded private playthrough text. Generation and dialogue request states do not confirm delivery or speech. No request was sent.';
            if (recorded(item.request) || recorded(item.request_body)) addCopy(view, JSON.stringify({request:item.request, request_body:item.request_body}, null, 2));
        } catch (error) { view.fail(error); }
    };

    const render = async () => {
        const catalog = await api('/llm-request-log/roleplay/purposes');
        if (!Array.isArray(catalog.purposes) || catalog.purposes.some(purpose => typeof purpose !== 'string')
            || typeof catalog.has_unlabelled !== 'boolean') throw new Error('The request-type list was invalid. Reload this page.');
        const requestType = params.get('request_type') ?? 'timeline';
        const purpose = requestType.startsWith('purpose:') ? requestType.slice('purpose:'.length) : null;
        if (requestType !== 'timeline' && requestType !== 'all' && requestType !== 'unlabelled'
            && (purpose === null || !catalog.purposes.includes(purpose))) {
            throw new Error('Invalid request type. Choose one of the listed types and retry.');
        }
        if (requestType === 'unlabelled' && !catalog.has_unlabelled) throw new Error('No unlabelled requests are available.');
        const global = requestType !== 'timeline';
        const typeOption = (value, label) => `<option value="${escape(value)}"${requestType === value ? ' selected' : ''}>${escape(label)}</option>`;
        const typeOptions = `<optgroup label="This save">${typeOption('timeline', 'Dialogue replies')}</optgroup>`
            + `<optgroup label="Every save and background task">${[
                typeOption('all', 'All requests'),
                ...(catalog.has_unlabelled ? [typeOption('unlabelled', 'No purpose recorded')] : []),
                ...catalog.purposes.map(value => typeOption('purpose:' + value, value)),
            ].join('')}</optgroup>`;
        const scope = await loadFilters(`<label>Show<select name="request_type">${typeOptions}</select></label>
            <label>Per page<select name="limit">${[50,100,200].map(size => `<option${size === limit ? ' selected' : ''}>${size}</option>`).join('')}</select></label>`, global);
        if (signal.aborted || (!global && !scope)) return;
        // Page links omit the open record and preserve the selected global purpose or playthrough.
        const pageUrl = (offset, detail = {}) => url({
            ...(scope ? {playthrough:scope} : {}),
            ...(requestType !== 'timeline' ? {request_type:requestType} : {}),
            limit:String(limit), offset:String(offset), ...detail
        });
        const incoming = validId(params.get('record')) ? {record:params.get('record')} : {};
        const {result:list, offset} = await readPage(limit, async offset => {
            const query = new URLSearchParams({limit:String(limit), offset:String(offset)});
            if (purpose !== null) query.set('purpose', purpose);
            else if (requestType === 'unlabelled') query.set('unlabelled', '1');
            const list = global
                ? await api('/llm-request-log/roleplay?' + query)
                : await api('/playthrough/' + encodeURIComponent(scope) + '/responses?' + query);
            if (!global && list.playthrough_id !== scope) throw new Error('Responses outside the selected timeline were refused.');
            if (Array.isArray(list.items) && list.items.some(item => item === null || typeof item !== 'object' || Array.isArray(item))) {
                throw new Error('Invalid response list. Reload to try again.');
            }
            return list;
        }, offset => pageUrl(offset, incoming));
        if (signal.aborted) return;
        // Rows show the local clock time large and the date and log ID small; the full recorded timestamp is the tooltip.
        const when = item => {
            const parts = stamp(item.created_at);
            const time = parts ? parts[1] : String(item.created_at ?? '');
            return `<span class="response-time" title="${escape(item.created_at)}">${escape(time)}</span>`
                + `<small>${parts ? escape(parts[0]) + ' · ' : ''}#${escape(item.log_id)}</small>`
                + (validId(item.replay_of_id) ? `<small class="reply-replay-mark">Replay of #${escape(item.replay_of_id)}</small>` : '');
        };
        // A coloured pill for the generation status; the dialogue request status is listed only when it says something else.
        const status = item => {
            const generation = String(item.generation_status ?? '');
            const dialogue = global ? null : dialogueStatus(item.dialogue_status);
            const tone = generation === 'completed' ? 'ok' : generation === 'failed' ? 'bad' : 'other';
            const title = 'Generation: ' + generation + (global ? '' : ' · Dialogue request: ' + (dialogue ?? 'none') + '. Neither confirms speech.');
            return `<span class="response-status response-status-${tone}" title="${escape(title)}">${escape(label(generation || 'unknown'))}</span>`
                + `<small>${item.duration_ms === null ? 'Time not recorded' : escape(item.duration_ms) + ' ms'}</small>`
                + (!global && dialogue !== generation ? `<small>Dialogue: ${escape(label(dialogue ?? 'none'))}</small>` : '');
        };
        // Compare reads the replies of one playthrough, so the global view offers Explain only.
        const actionButton = (item, index, action, label, title) => `<button type="button" class="btn-sm" data-response-action="${action}" data-action-index="${index}" title="${title}" aria-label="${label} log #${escape(item.log_id)}">${label}</button>`;
        const actions = (item, index) => (global ? '' : actionButton(item, index, 'compare', 'Compare', 'Send this request again to the same or another model and compare the replies'))
            + actionButton(item, index, 'explain', 'Explain', 'Ask a model why this request got this reply');
        const headings = ['Time', 'Reply', 'Model', 'Status', ...(ratings ? ['Actions'] : [])];
        // The whole row opens the attempt's popup; the buttons inside it keep their own actions.
        const row = (item, index) => `<tr class="response-row" tabindex="0" data-response-index="${index}" title="Open the response, prompt and details">
            <td class="response-when">${when(item)}</td>
            <td class="response-reply"><span class="response-preview">${escape(item.response_preview) || '<span class="muted">No reply text</span>'}</span></td>
            <td class="response-model">${escape(item.model)}<small class="activity-tag">${escape(label(item.purpose ?? 'no purpose'))}</small></td>
            <td class="response-state">${status(item)}</td>
            ${ratings ? `<td class="response-actions-cell"><div class="response-actions">${actions(item, index)}</div></td>` : ''}
        </tr>`;
        const summary = `${list.items.length} of ${list.total} ${global ? 'requests from every save and background task' : 'replies'} · newest first`;
        content.innerHTML = `<div class="activity-pager">${pagination(global ? 'Request pages' : 'Response pages', offset, list.total, limit, pageUrl)}<p class="activity-summary">${summary}</p></div>
            ${list.items.length ? `<div class="table-container" tabindex="0" role="region" aria-label="${global ? 'Global LLM requests' : 'AI Responses'}"><table class="activity-table response-table"><thead><tr>${headings.map(label => `<th scope="col">${label}</th>`).join('')}</tr></thead><tbody>${list.items.map(row).join('')}</tbody></table></div>`
                : `<p class="activity-empty">${global ? 'No requests match this type.' : 'No AI replies yet in this playthrough.'}</p>`}`;
        const rows = [...content.querySelectorAll('tr[data-response-index]')];
        for (const tableRow of rows) {
            const open = () => openResponse(scope, list.items[Number(tableRow.dataset.responseIndex)].log_id, tableRow, global);
            // A click on a button, or one that ends a text selection, is not a request to open the popup.
            tableRow.addEventListener('click', event => { if (!event.target.closest('button') && !String(getSelection())) open(); });
            tableRow.addEventListener('keydown', event => { if (event.target === tableRow && (event.key === 'Enter' || event.key === ' ')) { event.preventDefault(); open(); } });
        }
        for (const button of content.querySelectorAll('[data-response-action]')) {
            button.addEventListener('click', () => {
                const item = list.items[Number(button.dataset.actionIndex)];
                if (button.dataset.responseAction === 'compare') ratings.openCompare(scope, item, button);
                else ratings.openExplain(scope, item, button, global);
            });
        }
        if (params.has('record')) {
            const id = params.get('record');
            await openResponse(scope, id, rows.find(tableRow => list.items[Number(tableRow.dataset.responseIndex)].log_id === id) ?? null, global);
        }
    };
    render().catch(showError);
})();
