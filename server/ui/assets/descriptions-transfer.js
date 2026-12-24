/** Reads donor-format description CSV and portable JSON without changing authored text. */
window.ChimDescriptionTransfer = (() => {
    'use strict';
    const FORMAT = 'chim-item-descriptions-1', MAX_BYTES = 4194304, MAX_ROWS = 10000;
    const columns = ['plugin','baseid','name','description','tags'];
    const csvWarning = 'CSV turns null values into empty text. Use JSON for a complete backup that preserves nulls.';

    // Bound both incoming bytes and generated downloads before parsing or offering a file.
    function bound(text) {
        if (new TextEncoder().encode(text).length > MAX_BYTES) throw new Error('Item transfer exceeds 4 MiB.');
        return text;
    }
    function decode(buffer) {
        if (buffer.byteLength > MAX_BYTES) throw new Error('Choose a file no larger than 4 MiB.');
        let text;
        try { text = new TextDecoder('utf-8',{fatal:true}).decode(buffer).replace(/^\uFEFF/,''); }
        catch { throw new Error('Choose UTF-8 CSV or JSON. Convert other encodings to UTF-8 first.'); }
        if (text.trimStart().startsWith('{')) {
            let body;
            try { body = JSON.parse(text); } catch { throw new Error('Invalid item JSON.'); }
            if (!body || body.format !== FORMAT || Object.keys(body).some(key=>!['format','rows'].includes(key))) throw new Error('Choose a chim-item-descriptions-1 JSON export.');
            checkRows(body.rows);
            return {body,warnings:[],kind:'JSON'};
        }
        let data;
        try { data = window.ChimConnectorCSV.parse(text); }
        catch { data = window.ChimConnectorCSV.parse(text,true); }
        const header = data.shift()?.map(value=>value.trim().toLowerCase());
        const creator = header?.includes('form_id');
        if (!header?.includes('plugin') || creator === header.includes('baseid')
            || new Set(header).size !== header.length || header.some(field => field !== 'form_id' && !columns.includes(field))) {
            throw new Error('Use plugin and either baseid or form_id. Optional columns are name, description and tags.');
        }
        checkRows(data);
        const rows = data.map((row,index) => {
            if (row.length !== header.length) throw new Error('CSV row ' + (index+2) + ' must match the header.');
            const item = Object.fromEntries(header.map((field,i) => [field,window.ChimConnectorCSV.unprefix(row[i])]));
            const field = creator ? 'form_id' : 'baseid';
            const id = item[field].trim();
            if (!/^(?:[0-9a-f]{1,6}|00[0-9a-f]{6})$/i.test(id) || /^0+$/.test(id)) {
                throw new Error('CSV row ' + (index+2) + ' needs a nonzero local ID of 1–6 hex digits or 8 starting with 00.');
            }
            item.baseid = id.padStart(8,'0').toUpperCase();
            if (creator) {
                delete item.form_id;
                for (const field of ['name','tags']) if (!item[field]?.trim()) delete item[field];
            }
            return item;
        });
        return {body:{format:FORMAT,rows},warnings:[csvWarning,'Wildcard keys and runtime FormIDs are refused. Use the plugin and its exact local base FormID.'],kind:'CSV'};
    }
    function checkRows(rows) {
        if (!Array.isArray(rows) || !rows.length || rows.length > MAX_ROWS) throw new Error('Import needs 1–10000 item rows.');
    }
    function encode(body,kind) {
        if (!body || body.format !== FORMAT || !Array.isArray(body.rows) || body.rows.length > MAX_ROWS) throw new Error('Invalid complete item export.');
        if (kind === 'json') return bound(JSON.stringify(body));
        const cell = window.ChimConnectorCSV.cell;
        return bound([columns.map(cell).join(','),...body.rows.map(row=>columns.map(field=>cell(row[field])).join(','))].join('\r\n')+'\r\n');
    }
    function download(text,kind,name = 'custom-items') {
        const href = URL.createObjectURL(new Blob([bound(text)],{type:kind === 'json' ? 'application/json;charset=utf-8' : 'text/csv;charset=utf-8'}));
        const anchor = document.createElement('a'); anchor.href = href; anchor.download = name+'.'+kind; anchor.hidden=true;
        document.body.append(anchor); anchor.click(); anchor.remove();
        setTimeout(()=>URL.revokeObjectURL(href),1000);
    }
    function example() {
        return encode({format:FORMAT,rows:[
            {plugin:'Skyrim.esm',baseid:'00012EB7',name:'Iron Sword',description:'A standard iron sword with a worn leather grip.',tags:'fighter|guard'},
            {plugin:'Skyrim.esm',baseid:'00064B2E',name:'Red Apple',description:'A fresh red apple with a crisp texture.',tags:'food|fruit'}
        ]},'csv');
    }
    return {FORMAT,MAX_BYTES,MAX_ROWS,csvWarning,decode,encode,download,example};
})();
