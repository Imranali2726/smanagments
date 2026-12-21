/* ===========================================================
   AAS School Manager — bulk actions on lists
   Every list gets a checkbox column. Select rows (across pages too),
   then run one action on all of them: delete, change status, move
   class, approve, reject… Each record still goes through the same
   server checks as a single change; anything refused is listed
   with the reason.
   =========================================================== */
const Bulk = {
    state: {},
    CONCURRENCY: 3,

    /* ---------- wiring a rendered list ---------- */
    /**
     * @param list  element that holds table.table (rows need data-id)
     * @param o.path, o.q          current page and query
     * @param o.actions            [{ label, icon, danger, run(ids, names) → {done:[], failed:[{id,message}]} }]
     * @param o.total              number of rows matching the filter (for the label)
     */
    attach(list, o) {
        const table = $('table.table', list);
        if (!table || !o.actions?.length) return;
        Bulk.css();
        const key = o.path + '|' + JSON.stringify(Object.fromEntries(Object.entries(o.q || {}).filter(([k]) => !['page', 'per'].includes(k))));
        if (!Bulk.state[o.path] || Bulk.state[o.path].key !== key) Bulk.state[o.path] = { key, sel: new Map() };
        const sel = Bulk.state[o.path].sel;

        const headRow = table.tHead?.rows[0];
        if (headRow && !$('.bsel', headRow)) headRow.insertAdjacentHTML('afterbegin', '<th class="bsel"><input type="checkbox" id="bAll" aria-label="Select all on this page" title="Select all on this page"></th>');
        const rows = [...(table.tBodies[0]?.rows || [])].filter((tr) => tr.dataset.id);
        rows.forEach((tr) => {
            if ($('.bsel', tr)) return;
            const name = (tr.querySelector('b')?.textContent || tr.cells[0]?.textContent || '#' + tr.dataset.id).trim();
            tr.dataset.name = name;
            tr.insertAdjacentHTML('afterbegin', `<td class="bsel"><input type="checkbox" data-bsel="${tr.dataset.id}" aria-label="Select ${esc(name)}"></td>`);
        });
        const foot = table.tFoot?.rows;
        [...(foot || [])].forEach((tr) => tr.insertAdjacentHTML('afterbegin', '<td class="bsel"></td>'));

        let bar = $('.bulkbar', list);
        if (!bar) { bar = document.createElement('div'); bar.className = 'bulkbar'; list.prepend(bar); }

        // rows per page
        const per = +o.q?.per || 20;
        if (!$('.bper', list)) {
            list.insertAdjacentHTML('beforeend', `<div class="bper"><label>Rows per page <select>${[20, 50, 100].map((n) => `<option ${n === per ? 'selected' : ''}>${n}</option>`).join('')}</select></label></div>`);
            $('.bper select', list).onchange = (e) => go(o.path, { ...o.q, per: e.target.value, page: 1 });
        }

        const boxes = $$('[data-bsel]', table);
        const all = $('#bAll', table);
        const paint = () => {
            boxes.forEach((c) => { c.checked = sel.has(c.dataset.bsel); c.closest('tr').classList.toggle('bsel-on', c.checked); });
            const on = boxes.filter((c) => c.checked).length;
            if (all) { all.checked = boxes.length > 0 && on === boxes.length; all.indeterminate = on > 0 && on < boxes.length; }
            if (!sel.size) { bar.classList.remove('on'); bar.innerHTML = ''; return; }
            bar.classList.add('on');
            bar.innerHTML = `<b>${sel.size} selected</b>
                ${o.actions.map((a, i) => `<button type="button" class="btn ${a.danger ? 'danger' : 'secondary'} sm" data-bact="${i}">${a.icon ? icon(a.icon) : ''} ${esc(a.label)}</button>`).join('')}
                <button type="button" class="btn ghost sm" data-bclear>Clear</button>
                <span class="bnote">${sel.size > on ? `${sel.size - on} selected on other pages` : ''}</span>`;
            $('[data-bclear]', bar).onclick = () => { sel.clear(); paint(); };
            $$('[data-bact]', bar).forEach((b) => (b.onclick = () => Bulk.exec(o.actions[+b.dataset.bact], sel, bar, paint)));
        };
        boxes.forEach((c) => (c.onchange = () => {
            const tr = c.closest('tr');
            c.checked ? sel.set(c.dataset.bsel, tr.dataset.name) : sel.delete(c.dataset.bsel);
            paint();
        }));
        if (all) all.onchange = () => { boxes.forEach((c) => (all.checked ? sel.set(c.dataset.bsel, c.closest('tr').dataset.name) : sel.delete(c.dataset.bsel))); paint(); };
        paint();
    },

    /* ---------- running an action ---------- */
    async exec(action, sel, bar, paint) {
        const ids = [...sel.keys()].map(Number), names = new Map([...sel].map(([k, v]) => [+k, v]));
        let values;
        if (action.ask) { values = await action.ask(ids.length); if (values === null || values === undefined) return; }
        if (action.confirm && !(await confirmBox(action.confirm(ids.length), { okText: action.okText || action.label, danger: !!action.danger }))) return;
        bar.innerHTML = `<b>${esc(action.label)}…</b><div class="bprog"><i style="width:0"></i></div><span class="bnote" id="bProg">0 of ${ids.length}</span>`;
        const progress = (n) => { const p = $('.bprog i', bar); if (p) p.style.width = Math.round((n / ids.length) * 100) + '%'; const t = $('#bProg', bar); if (t) t.textContent = `${n} of ${ids.length}`; };
        let r;
        try { r = await action.run(ids, values, progress); } catch (e) { r = { done: [], failed: ids.map((id) => ({ id, message: e.message })) }; }
        r.done.forEach((id) => sel.delete(String(id)));
        (action.after || (() => {}))();
        if (r.failed.length) Bulk.report(action, r, names);
        else toast(`${r.done.length} ${r.done.length === 1 ? 'record' : 'records'}: ${action.doneText || 'done'}.`);
        if (Layout.refreshCounts) Layout.refreshCounts();
        Router.resolve();
    },

    report(action, r, names) {
        const groups = {};
        r.failed.forEach((f) => (groups[f.message] = groups[f.message] || []).push(names.get(+f.id) || '#' + f.id));
        modal({
            title: `${action.label}: ${r.done.length} done, ${r.failed.length} not done`, wide: true,
            body: `${r.done.length ? `<div class="alert success mb">${icon('check')}<div>${r.done.length} ${action.doneText || 'done'}.</div></div>` : ''}
                <p>These were left unchanged:</p>
                ${Object.entries(groups).map(([msg, who]) => `<div class="card mb"><div class="card-body"><b>${esc(msg)}</b><p class="muted" style="margin:.35rem 0 0">${who.slice(0, 40).map(esc).join(', ')}${who.length > 40 ? ` and ${who.length - 40} more` : ''}</p></div></div>`).join('')}
                <p class="muted">They are still selected, so you can fix the reason and try again.</p>`,
            foot: '<button class="btn" data-close>OK</button>',
        });
    },

    /* ---------- runners ---------- */
    /** One server call per 100 ids (POST <endpoint>/bulk). Falls back to one call per record if the list has no bulk route. */
    server(endpoint, action, values, fallback) {
        return async (ids, _v, progress) => {
            const out = { done: [], failed: [] };
            for (let i = 0; i < ids.length; i += 100) {
                const chunk = ids.slice(i, i + 100);
                try {
                    const r = await API.post(`${endpoint}/bulk`, { action, ids: chunk, values });
                    out.done.push(...r.done); out.failed.push(...r.failed);
                } catch (e) {
                    if ((e.status === 404 || e.status === 405) && fallback) return Bulk.loop(fallback)(ids, values, progress);
                    if (e.data?.failed) { out.done.push(...(e.data.done || [])); out.failed.push(...e.data.failed); } else chunk.forEach((id) => out.failed.push({ id, message: e.message }));
                }
                progress(Math.min(ids.length, i + chunk.length));
            }
            return out;
        };
    },
    /** One request per record, a few at a time. fn(id, values) */
    loop(fn) {
        return async (ids, values, progress) => {
            const out = { done: [], failed: [] };
            let next = 0, n = 0;
            const worker = async () => {
                while (next < ids.length) {
                    const id = ids[next++];
                    try { await fn(id, values); out.done.push(id); } catch (e) { out.failed.push({ id, message: e.message }); }
                    progress(++n);
                }
            };
            await Promise.all(Array.from({ length: Math.min(Bulk.CONCURRENCY, ids.length) }, worker));
            return out;
        };
    },

    /* ---------- ready-made actions ---------- */
    del(endpoint, what = 'records', after) {
        return {
            label: 'Delete', icon: 'trash', danger: true, doneText: 'deleted', after,
            confirm: (n) => `Delete ${n} ${what}? This cannot be undone.`,
            run: Bulk.server(endpoint, 'delete', undefined, (id) => API.del(`${endpoint}/${id}`)),
        };
    },
    /** "Change…" — pick one of the list's simple fields (status, yes/no, type) and a value. */
    change(endpoint, fields, after) {
        if (!fields.length) return null;
        return {
            label: 'Change…', icon: 'edit', doneText: 'updated', after,
            ask: (n) => new Promise((resolve) => {
                let done = false;
                const { el, close } = modal({
                    title: `Change ${n} selected`,
                    body: `<form id="bChg">${field('What to change', `<select name="_f">${fields.map((f, i) => `<option value="${i}">${esc(f.label)}</option>`).join('')}</select>`)}<div id="bVal"></div></form>`,
                    foot: '<button class="btn secondary" data-close>Cancel</button><button class="btn" data-ok>Apply to all</button>',
                });
                const draw = async () => {
                    const f = fields[+$('[name=_f]', el).value];
                    $('#bVal', el).innerHTML = f.type === 'checkbox'
                        ? field(f.label, `<select name="${f.name}"><option value="1">Yes</option><option value="0">No</option></select>`)
                        : await fieldsHtml([{ ...f, required: true, placeholder: 'Select' }]);
                };
                $('[name=_f]', el).onchange = draw; draw();
                $('[data-ok]', el).onclick = () => {
                    const f = fields[+$('[name=_f]', el).value], v = $(`[name="${f.name}"]`, el)?.value;
                    if (v === '' || v === undefined) return toast('Choose a value.', 'error');
                    done = true; close(); resolve({ [f.name]: f.type === 'checkbox' ? v === '1' : v });
                };
                const obs = new MutationObserver(() => { if (!document.body.contains(el)) { obs.disconnect(); if (!done) resolve(null); } });
                obs.observe(document.body, { childList: true });
            }),
            run: (ids, values, progress) => Bulk.server(endpoint, 'update', values, (id, v) => API.put(`${endpoint}/${id}`, v))(ids, values, progress),
        };
    },
    /** Fields a list can change in bulk: its fixed-choice selects and yes/no boxes. */
    simpleFields(spec) {
        const flat = [];
        const walk = (arr) => (arr || []).forEach((f) => (f.row ? walk(f.row) : flat.push(f)));
        walk(typeof spec === 'function' ? spec(null) : spec);
        return flat.filter((f) => f.name && !f.bulk_skip && ((f.type === 'select' && Array.isArray(f.options) && f.options.length) || f.type === 'checkbox'));
    },
    /** Ask for an optional note, then call POST <url(id)> for every record. */
    each(label, url, { icon: ic, danger, note, noteRequired, doneText, confirm } = {}) {
        return {
            label, icon: ic, danger, doneText: doneText || 'done', confirm,
            ask: note ? () => new Promise((resolve) => {
                let done = false;
                const { el, close } = modal({ title: label, body: `<form>${field(note, inp('remarks'))}</form>`, foot: `<button class="btn secondary" data-close>Cancel</button><button class="btn ${danger ? 'danger' : ''}" data-ok>${esc(label)}</button>` });
                $('[data-ok]', el).onclick = () => { const v = $('[name=remarks]', el).value.trim(); if (noteRequired && !v) return toast('Please write the reason.', 'error'); done = true; close(); resolve(v ? { remarks: v } : {}); };
                const obs = new MutationObserver(() => { if (!document.body.contains(el)) { obs.disconnect(); if (!done) resolve(null); } });
                obs.observe(document.body, { childList: true });
            }) : undefined,
            run: Bulk.loop((id, v) => API.post(url(id), v || {})),
        };
    },

    css() {
        if ($('#bulkCss')) return;
        document.head.insertAdjacentHTML('beforeend', `<style id="bulkCss">
        .bsel { width: 38px; padding-right: 0 !important; }
        .bsel input { width: 16px; height: 16px; cursor: pointer; accent-color: var(--brand); }
        tr.bsel-on td { background: #f3f5ff; }
        .bulkbar { display: none; align-items: center; gap: .55rem; flex-wrap: wrap; padding: .65rem 1rem; background: #eef2ff; border-bottom: 1px solid #dcdffd; position: sticky; top: 0; z-index: 3; }
        .bulkbar.on { display: flex; }
        .bulkbar .btn svg { width: 15px; height: 15px; vertical-align: -3px; }
        .bulkbar .bnote { margin-left: auto; font-size: .78rem; color: var(--ink-3, #7b8794); }
        .bprog { flex: 1; min-width: 120px; max-width: 360px; height: 6px; border-radius: 6px; background: #dfe3fb; overflow: hidden; }
        .bprog i { display: block; height: 100%; background: var(--brand); transition: width .2s; }
        .bper { display: flex; justify-content: flex-end; padding: .5rem 1rem .8rem; font-size: .8rem; color: var(--ink-3, #7b8794); }
        .bper select { margin-left: .4rem; padding: .2rem .4rem; border: 1px solid var(--line); border-radius: 6px; font: inherit; }
        </style>`);
    },
};

/* ===========================================================
   Actions for each list
   =========================================================== */
Bulk.forCrud = (cfg) => {
    const acts = [];
    const special = Bulk.extra[cfg.endpoint];
    if (special) acts.push(...special());
    if (cfg.fields && cfg.canEdit !== false && !Bulk.noChange.includes(cfg.endpoint)) {
        const ch = Bulk.change(cfg.endpoint, Bulk.simpleFields(cfg.fields), () => (cfg.reset || []).forEach((k) => Lookups.reset(k)));
        if (ch) acts.push(ch);
    }
    if (cfg.canDelete !== false) acts.push(Bulk.del(cfg.endpoint, (cfg.title || 'records').toLowerCase(), () => (cfg.reset || []).forEach((k) => Lookups.reset(k))));
    return acts;
};
/** Lists where a field change in bulk makes no sense. */
Bulk.noChange = ['/payment-submissions', '/sms/logs', '/stock-movements'];
/** Extra actions for some Crud lists. */
Bulk.extra = {
    '/payment-submissions': () => [
        Bulk.each('Approve', (id) => `/payment-submissions/${id}/approve`, { icon: 'check', doneText: 'approved', confirm: (n) => `Approve ${n} online payments? Each one is added to its fee invoice as a payment.` }),
        Bulk.each('Reject', (id) => `/payment-submissions/${id}/reject`, { icon: 'x', danger: true, note: 'Reason (sent to the parent)', noteRequired: true, doneText: 'rejected' }),
    ],
};

Bulk.forPage = {
    async students(q) {
        const [classes, sections, routes] = await Promise.all([Lookups.classes(), Lookups.sections(), Lookups.routes().catch(() => [])]);
        const patch = (values) => async (ids, _v, progress) => {
            try { await API.request('PATCH', '/students/bulk', { body: { student_ids: ids, ...values } }); progress(ids.length); return { done: ids, failed: [] }; } catch (e) { return { done: [], failed: ids.map((id) => ({ id, message: e.message })) }; }
        };
        const ask = (title, html, map) => () => new Promise((resolve) => {
            let done = false;
            const { el, close } = modal({ title, body: `<form>${html}</form>`, foot: '<button class="btn secondary" data-close>Cancel</button><button class="btn" data-ok>Apply to all</button>' });
            const cls = $('[name=school_class_id]', el);
            if (cls) cls.onchange = () => { $('[name=section_id]', el).innerHTML = options(sections.filter((s) => String(s.school_class_id) === cls.value), { label: 'label', placeholder: 'Select section' }); };
            $('[data-ok]', el).onclick = () => { const v = map(formValues($('form', el))); if (!v) return; done = true; close(); resolve(v); };
            const obs = new MutationObserver(() => { if (!document.body.contains(el)) { obs.disconnect(); if (!done) resolve(null); } });
            obs.observe(document.body, { childList: true });
        });
        const withAsk = (a) => ({ ...a, run: (ids, v, p) => patch(v)(ids, v, p) });
        return [
            withAsk({ label: 'Move to class', icon: 'cap', doneText: 'moved',
                ask: ask('Move to another class / section', `<div class="form-row">${field('Class *', sel('school_class_id', options(classes, { placeholder: 'Select class' })))}${field('Section *', sel('section_id', options([], { placeholder: 'Select class first' })))}</div>`,
                    (v) => (v.school_class_id && v.section_id ? { school_class_id: +v.school_class_id, section_id: +v.section_id } : (toast('Choose the class and section.', 'error'), null))) }),
            withAsk({ label: 'Change status', icon: 'edit', doneText: 'updated',
                ask: ask('Change status', field('Status', sel('status', options(['active', 'left', 'graduated', 'suspended'].map((s) => ({ id: s, name: fmt.cap(s) })), { selected: 'left' }))), (v) => ({ status: v.status })) }),
            ...(routes.length ? [withAsk({ label: 'Transport', icon: 'bus', doneText: 'updated',
                ask: ask('Set transport route', field('Route', sel('transport_route_id', options(routes, { placeholder: 'Select route' }))), (v) => (v.transport_route_id ? { transport_route_id: +v.transport_route_id } : null)) })] : []),
            withAsk({ label: 'Monthly discount', icon: 'wallet', doneText: 'updated',
                ask: ask('Set monthly fee discount', field('Discount per month (amount)', inp('monthly_discount', '0', 'number', 'min="0" step="1"')), (v) => ({ monthly_discount: +v.monthly_discount || 0 })) }),
            Bulk.del('/students', 'students — to keep their records, use "Change status → Left" instead', () => Lookups.reset('students')),
        ];
    },
    teachers() {
        return [
            Bulk.change('/teachers', [{ name: 'status', label: 'Status', type: 'select', options: ['active', 'inactive'] }], () => Lookups.reset('teachers')),
            Bulk.del('/teachers', 'staff members — you can set them "Inactive" instead', () => Lookups.reset('teachers')),
        ];
    },
    leaves(q) {
        if ((q.status ?? 'pending') !== 'pending') return [];
        return [
            Bulk.each('Approve', (id) => `/leave-requests/${id}/approve`, { icon: 'check', note: 'Remarks (optional)', doneText: 'approved' }),
            Bulk.each('Reject', (id) => `/leave-requests/${id}/reject`, { icon: 'x', danger: true, note: 'Reason (optional)', doneText: 'rejected' }),
        ];
    },
    admissions(q) {
        if ((q.status ?? 'pending') !== 'pending') return [];
        return [Bulk.each('Reject', (id) => `/admission-applications/${id}/reject`, { icon: 'x', danger: true, note: 'Reason (optional, sent to the parent)', doneText: 'rejected' })];
    },
};
