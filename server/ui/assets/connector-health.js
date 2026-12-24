/*
 * Words for an LLM connector's recent health (ConnectorHealth::summaries(), the "health" member of GET
 * /api/v1/connectors/test). Health is read from the requests the connector already served in the last day;
 * nothing here contacts a provider. Used by the connector editor's Test tab and the Test Global Connectors dialog.
 */
window.ChimConnectorHealth = (() => {
    'use strict';
    const STATES = {ok:'Working', degraded:'Some recent failures', down:'Failing', unknown:'No requests in the last day'};
    const FAILURES = {
        slow_first_text:'too slow to start replying', timeout:'timed out', configuration:'settings rejected',
        invalid_reply:'unusable reply', auth:'API key refused', rate_limited:'rate limited', http_error:'provider error',
        unreachable:'could not be reached',
    };
    const count = (n, word) => n + ' ' + word + (n === 1 ? '' : 's');
    // Relative time for an ISO timestamp in the shared wording ("5 minutes ago"); empty when it cannot be read.
    // SaveLabel (save-label.js) is loaded by the page shell; the fallback words it the same way.
    const ago = (iso) => {
        if (window.SaveLabel?.relative) return window.SaveLabel.relative(iso);
        const ms = Date.now() - Date.parse(String(iso || ''));
        if (!iso || !Number.isFinite(ms)) return '';
        const minutes = Math.round(ms / 60000);
        if (minutes < 1) return 'just now';
        const format = new Intl.RelativeTimeFormat(undefined, {numeric: 'auto'});
        if (minutes < 60) return format.format(-minutes, 'minute');
        return format.format(-Math.round(minutes / 60), 'hour');
    };

    /** One plain-text line for a health object, or '' when there is none. */
    function describe(health) {
        if (!health || typeof health !== 'object' || !Object.hasOwn(STATES, health.state)) return '';
        const parts = [STATES[health.state]];
        if (health.state === 'unknown') return parts[0];
        if (Number.isSafeInteger(health.requests)) {
            parts.push(count(health.failures || 0, 'failure') + ' in the last ' + count(health.requests, 'request'));
        }
        if (health.last_failure && Object.hasOwn(FAILURES, health.last_failure)) {
            const when = ago(health.last_failure_at);
            parts.push('last failure: ' + FAILURES[health.last_failure] + (when ? ' (' + when + ')' : ''));
        }
        if (Number.isSafeInteger(health.first_text_ms)) parts.push('first words in about ' + (health.first_text_ms / 1000).toFixed(1) + ' s');
        return parts.join(' · ');
    }

    return {describe};
})();
