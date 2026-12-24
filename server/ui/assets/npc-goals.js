/** Edits structured native goals through the existing JSON field while retaining legacy values unchanged. */
(() => {
    'use strict';
    const mount = (control,{value,schema,editable,reveal}) => {
        const list = schema?.oneOf?.find(item => item.type === 'array'), properties = list?.items?.properties;
        if (!control || !Number.isSafeInteger(list?.maxItems) || list.maxItems < 1 || list.maxItems > 1000 || !Number.isSafeInteger(properties?.text?.maxLength) || !Array.isArray(properties?.status?.enum) || typeof properties?.id?.pattern !== 'string') return null;
        const statuses = properties.status.enum, idPattern = new RegExp(properties.id.pattern);
        const copyValue = candidate => candidate !== null && typeof candidate === 'object' ? JSON.parse(JSON.stringify(candidate)) : candidate;
        const originalRaw = control.value, original = copyValue(value);
        let draft = copyValue(value), writing = false, serial = 0;
        const loadedIds = new Set(Array.isArray(value) && value.length <= list.maxItems ? value.map(goal => goal?.id).filter(id => typeof id === 'string') : []);
        const root = document.createElement('section'); root.setAttribute('data-npc-goals','');
        const title = document.createElement('h3'); title.textContent = 'Goals'; root.append(title);
        const help = document.createElement('p'); help.textContent = 'Only active goals reach dialogue prompts. Editing these goals does not schedule Background Life actions. Save the record to store changes.'; root.append(help);
        const rows = document.createElement('div'); rows.setAttribute('data-goal-rows',''); root.append(rows);
        const actions = document.createElement('div'); actions.className = 'npc-goal-actions'; root.append(actions);
        const buttons = new Map();
        for (const [key,label] of [['add','Add goal'],['replace','Replace legacy text with structured goals'],['clear','Clear goals'],['undo','Undo goals edits']]) {
            const button = document.createElement('button'); button.type = 'button'; button.dataset.goalAction = key; button.textContent = label; actions.append(button); buttons.set(key,button);
        }
        const status = document.createElement('p'); status.setAttribute('role','status'); root.append(status);
        const label = control.closest('label'), advanced = document.createElement('details'); advanced.setAttribute('data-goals-json','');
        const summary = document.createElement('summary'); summary.textContent = 'Advanced goals JSON'; advanced.append(summary);
        label.before(root); advanced.append(label); root.append(advanced);
        const recovery = document.createElement('details'), recoverySummary = document.createElement('summary'), recoveryLabel = document.createElement('label'), copy = document.createElement('textarea');
        recoverySummary.textContent = 'Original goals for recovery'; recovery.append(recoverySummary); recoveryLabel.textContent = 'Original goals JSON'; copy.readOnly = true; copy.rows = 3; recoveryLabel.append(copy); recovery.append(recoveryLabel); root.append(recovery);
        recovery.addEventListener('toggle',() => { if (recovery.open && copy.value === '') copy.value = JSON.stringify(original,null,2); });
        const current = () => control.isConnected;
        const canEdit = () => editable && !control.disabled && current();
        const errorOf = candidate => {
            if (candidate === null) return '';
            if (typeof candidate === 'string') return candidate === original ? '' : 'Legacy free-text goals can only be kept exactly as loaded. Replace them explicitly to author structured goals.';
            if (!Array.isArray(candidate) || candidate.length > list.maxItems) return 'Goals must be a list of at most '+list.maxItems+' entries, or null.';
            const ids = new Set();
            for (let index = 0; index < candidate.length; index++) {
                const goal = candidate[index];
                if (!goal || typeof goal !== 'object' || Array.isArray(goal) || Object.keys(goal).sort().join(',') !== 'id,status,text' || typeof goal.id !== 'string' || goal.id.match(idPattern)?.[0] !== goal.id || ids.has(goal.id)) return 'Goal '+(index+1)+' has unsupported fields or an invalid/duplicate ID. Review Advanced goals JSON.';
                ids.add(goal.id);
                if (typeof goal.text !== 'string' || /^[ \t\n\r\0\v]*$/.test(goal.text) || Array.from(goal.text).length > properties.text.maxLength) return 'Goal '+(index+1)+' needs nonblank text up to '+properties.text.maxLength+' characters.';
                if (!statuses.includes(goal.status)) return 'Goal '+(index+1)+' has an unsupported status.';
            }
            return '';
        };
        // Keep the initial serialized value when a row edit returns to its original meaning, so Save can omit it.
        const comparable = candidate => JSON.stringify(Array.isArray(candidate) && candidate.every(goal => goal && !Array.isArray(goal) && Object.keys(goal).sort().join(',') === 'id,status,text')
            ? candidate.map(goal => ({id:goal.id,text:goal.text,status:goal.status})) : candidate);
        const refresh = () => {
            const structured = draft === null || Array.isArray(draft), validShape = Array.isArray(draft) && draft.every(goal => goal && typeof goal.id === 'string' && typeof goal.text === 'string' && typeof goal.status === 'string' && Object.keys(goal).sort().join(',') === 'id,status,text');
            buttons.get('add').disabled = !canEdit() || !structured || (Array.isArray(draft) && (!validShape || draft.length >= list.maxItems));
            buttons.get('replace').hidden = typeof draft !== 'string'; buttons.get('replace').disabled = !canEdit();
            buttons.get('clear').disabled = !canEdit() || draft === null;
            buttons.get('undo').disabled = !canEdit() || control.value === originalRaw;
            for (const button of root.querySelectorAll('[data-goal-remove]')) button.disabled = !canEdit();
        };
        const sync = () => {
            writing = true;
            try {
                control.value = !errorOf(draft) && comparable(draft) === comparable(original) ? originalRaw : JSON.stringify(draft,null,2);
                control.dispatchEvent(new Event('input',{bubbles:true}));
            } finally { writing = false; }
            status.textContent = errorOf(draft) || 'Goals draft updated. Nothing saved yet.'; refresh();
        };
        const countText = (row,text) => {
            const count = Array.from(text).length, invalid = /^[ \t\n\r\0\v]*$/.test(text) || count > properties.text.maxLength;
            row.querySelector('[data-goal-count]').textContent = count+'/'+properties.text.maxLength+' characters';
            row.querySelector('textarea').setAttribute('aria-invalid',String(invalid));
        };
        const render = () => {
            rows.replaceChildren();
            const shape = draft === null || (Array.isArray(draft) && draft.length <= list.maxItems && draft.every(goal => goal && typeof goal.id === 'string' && typeof goal.text === 'string' && statuses.includes(goal.status) && Object.keys(goal).sort().join(',') === 'id,status,text'));
            if (typeof draft === 'string') {
                const text = document.createElement('pre'); text.textContent = draft; rows.append(text); status.textContent = 'Legacy free text is preserved unchanged. Replacement is an explicit draft action.';
            } else if (!shape) status.textContent = 'This value is not supported by row controls. Advanced JSON is retained without conversion.';
            else {
                for (const [index,goal] of (draft || []).entries()) {
                    const row = document.createElement('div'); row.className = 'npc-goal-row'; row.dataset.goalIndex = String(index);
                    const textLabel = document.createElement('label'), text = document.createElement('textarea'); textLabel.textContent = 'Goal '+(index+1); text.rows = 2; text.value = goal.text; text.readOnly = !editable; text.dataset.goalText = ''; textLabel.append(text); row.append(textLabel);
                    const count = document.createElement('span'); count.dataset.goalCount = ''; count.id = 'npc-goal-count-'+index; text.setAttribute('aria-describedby',count.id); row.append(count);
                    const statusLabel = document.createElement('label'), select = document.createElement('select'); statusLabel.textContent = 'Goal '+(index+1)+' status'; select.dataset.goalStatus = ''; select.disabled = !editable;
                    for (const state of statuses) { const option = document.createElement('option'); option.value = state; option.textContent = state; option.selected = state === goal.status; select.append(option); }
                    statusLabel.append(select); row.append(statusLabel);
                    const remove = document.createElement('button'); remove.type = 'button'; remove.dataset.goalRemove = String(index); remove.textContent = 'Remove goal '+(index+1); row.append(remove); rows.append(row); countText(row,goal.text);
                }
                status.textContent = (draft?.length || 0)+' of '+list.maxItems+' goals. IDs are retained when editing text or status.';
            }
            refresh();
        };
        rows.addEventListener('input',event => {
            if (!canEdit() || !event.target.hasAttribute('data-goal-text')) return;
            const row = event.target.closest('[data-goal-index]'); draft[Number(row.dataset.goalIndex)].text = event.target.value; countText(row,event.target.value); sync();
        });
        rows.addEventListener('change',event => {
            if (!canEdit() || !event.target.hasAttribute('data-goal-status')) return;
            const row = event.target.closest('[data-goal-index]'); draft[Number(row.dataset.goalIndex)].status = event.target.value; sync();
        });
        root.addEventListener('click',event => {
            const button = event.target.closest('button'); if (!button || button.disabled || !canEdit()) return;
            const action = button.dataset.goalAction;
            if (action === 'add') {
                if (draft === null) draft = [];
                if (!Array.isArray(draft) || draft.length >= list.maxItems) return;
                let id; do { id = 'goal-'+Date.now().toString(36)+'-'+(++serial).toString(36); } while (loadedIds.has(id) || draft.some(goal => goal?.id === id));
                draft.push({id,text:'',status:'active'}); sync(); render(); rows.lastElementChild?.querySelector('textarea')?.focus();
            } else if (action === 'replace') {
                if (typeof draft !== 'string' || !window.confirm('Replace this legacy goals draft with an empty structured list? The legacy text is kept in recovery here; Save will store the replacement.')) return;
                draft = []; sync(); render(); buttons.get('add').focus();
            } else if (action === 'clear') { draft = null; sync(); render(); buttons.get('undo').focus(); }
            else if (action === 'undo') { draft = copyValue(original); writing = true; try { control.value = originalRaw; control.dispatchEvent(new Event('input',{bubbles:true})); } finally { writing = false; } render(); }
            else if (button.hasAttribute('data-goal-remove')) { draft.splice(Number(button.dataset.goalRemove),1); sync(); render(); buttons.get('add').focus(); }
        });
        control.addEventListener('input',() => {
            if (writing || !canEdit()) return;
            try { draft = control.value === '' ? null : JSON.parse(control.value); render(); }
            catch { rows.replaceChildren(); draft = undefined; status.textContent = 'Invalid goals JSON. Your text is retained; correct it or Undo goals edits.'; refresh(); }
        });
        render();
        return {validate:() => {
            if (!editable || control.value === originalRaw) return;
            let candidate; try { candidate = control.value === '' ? null : JSON.parse(control.value); }
            catch { reveal(); advanced.open = true; control.focus(); throw new Error('Correct the goals JSON or Undo goals edits.'); }
            const message = errorOf(candidate);
            if (message) { reveal(); const invalid = rows.querySelector('[aria-invalid="true"]'); if (invalid) invalid.focus(); else { advanced.open = true; control.focus(); } status.textContent = message; throw new Error(message); }
        }};
    };
    window.ChimNpcGoals = {mount};
})();
