/**
 * ChimUi.api: JSON requests with the headers and error shapes the chim pages already use.
 *
 * Every request: cache 'no-store' and Accept: application/json. With a body: Content-Type: application/json and the
 * body as JSON. With a purpose: X-Chim-Request: <purpose> (the server's same-page marker for writes).
 * An aborted request rethrows the AbortError unchanged, so callers can keep ignoring it by name.
 */
(() => {
    'use strict';
    const ChimUi = window.ChimUi = window.ChimUi || {};

    const fail = (message, fields) => Object.assign(new Error(message), fields);

    /*
     * send(url, {method, body, signal, purpose, headers}) resolves {ok, status, data, readable, response} for any HTTP answer.
     * readable is false when the body is not JSON; data is then null. It never judges the answer: pages that word
     * their own errors start here. A connection failure throws {message: 'The server could not be reached.', status: 0,
     * code: '', unknown: true, cause: <the fetch error>}.
     */
    const send = async (url, options = {}) => {
        const write = options.body !== undefined;
        let response;
        try {
            response = await fetch(url, {
                cache: 'no-store', signal: options.signal, method: options.method || 'GET',
                headers: {Accept: 'application/json', ...(write ? {'Content-Type': 'application/json'} : {}), ...(options.purpose ? {'X-Chim-Request': options.purpose} : {}), ...(options.headers || {})},
                ...(write ? {body: JSON.stringify(options.body)} : {}),
            });
        } catch (error) {
            if (error?.name === 'AbortError') throw error;
            throw fail('The server could not be reached.', {status: 0, code: '', unknown: true, cause: error});
        }
        let data = null, readable = true;
        try { data = await response.json(); } catch { readable = false; }
        return {ok: response.ok, status: response.status, data, readable, response};
    };

    /*
     * json(url, options) resolves the parsed object of a successful answer, or throws {message, status, code, unknown}:
     * - not reached: as send();
     * - an HTTP error: code is the body's string 'error' field or ''; message is the code or 'The server answered HTTP <n>.';
     *   unknown is true when the code is missing or the status is 500 or above (a write may have completed);
     * - a success that is not a JSON object: 'The server sent an answer this page cannot read.', unknown true.
     */
    const json = async (url, options = {}) => {
        const reply = await send(url, options);
        const value = reply.data;
        if (!reply.ok) {
            const code = value && typeof value === 'object' && typeof value.error === 'string' ? value.error : '';
            throw fail(code || 'The server answered HTTP ' + reply.status + '.', {status: reply.status, code, unknown: code === '' || reply.status >= 500});
        }
        if (!value || typeof value !== 'object' || Array.isArray(value)) throw fail('The server sent an answer this page cannot read.', {status: reply.status, code: '', unknown: true});
        return value;
    };

    ChimUi.api = Object.freeze({send, json});
})();
