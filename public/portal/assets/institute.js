/* ===========================================================
   Shared by the admin panel and the parent / teacher portal:
   1. Institute: School or Academy wording (Class → Course, Section → Batch)
   2. OnlineTests: quizzes (auto-checked) and assignments
   Uses the helpers both apps define: API, $, $$, esc, icon, toast, busy, modal,
   confirmBox, emptyHtml, loadingHtml, badge, options, fmt, pagerHtml, bindPager, storageUrl.
   =========================================================== */
'use strict';

const Institute = {
    isAcademy() { return (App.tenant?.type || App.school?.type) === 'academy'; },
    /* Wording swaps for academies. Only applied to labels (table heads, field labels, buttons, menus, tabs). */
    SWAPS: [
        [/\bClasses & Sections\b/g, 'Courses & Batches'], [/\bClass \/ section\b/gi, 'Course / batch'], [/\bClass\/section\b/gi, 'Course/batch'],
        [/\bClass teacher\b/g, 'Batch teacher'], [/\bclass teacher\b/g, 'batch teacher'], [/\bClass Subjects\b/g, 'Course Subjects'],
        [/\bClasses\b/g, 'Courses'], [/\bclasses\b/g, 'courses'], [/\bClass\b/g, 'Course'], [/\bclass\b/g, 'course'],
        [/\bSections\b/g, 'Batches'], [/\bsections\b/g, 'batches'], [/\bSection\b/g, 'Batch'], [/\bsection\b/g, 'batch'],
        [/\bSchool Calendar\b/g, 'Academy Calendar'], [/\bSchool Website\b/g, 'Academy Website'], [/\bSchool website\b/g, 'Academy website'],
    ],
    LABELS: '#pageTitle, th, .field > span, label.field > span, button, .btn, .tabs button, .nav a span, nav a span, .side a span, .side .label, .section-label, .page-head p, .card-head h2, .card-head small, option[value=""], .empty b, .modal-head h2, .modal h2, .stat .label, .hint, small.muted, .tfa-sub',
    swap(text) { return Institute.SWAPS.reduce((t, [rx, to]) => t.replace(rx, to), text); },
    relabel(root) {
        if (!Institute.isAcademy() || !root || !root.querySelectorAll) return;
        const els = root.matches?.(Institute.LABELS) ? [root, ...root.querySelectorAll(Institute.LABELS)] : root.querySelectorAll(Institute.LABELS);
        els.forEach((el) => {
            if (el.closest('[data-keep], .chip, .campus-switch, td')) return;
            el.childNodes.forEach((n) => { if (n.nodeType === 3 && /class|section|school/i.test(n.textContent)) { const v = Institute.swap(n.textContent); if (v !== n.textContent) n.textContent = v; } });
        });
        // placeholders
        root.querySelectorAll?.('input[placeholder], textarea[placeholder]').forEach((el) => { if (/class|section/i.test(el.placeholder)) el.placeholder = Institute.swap(el.placeholder); });
    },
    watch() {
        if (Institute._obs) return;
        Institute._obs = new MutationObserver((list) => {
            if (!Institute.isAcademy()) return;
            list.forEach((m) => m.addedNodes.forEach((n) => {
                if (n.nodeType === 1) Institute.relabel(n);
                else if (n.nodeType === 3 && n.parentElement?.matches(Institute.LABELS) && /class|section|school/i.test(n.textContent)) {
                    const v = Institute.swap(n.textContent); if (v !== n.textContent) n.textContent = v;
                    if (n.parentElement.id === 'pageTitle') document.title = Institute.swap(document.title);
                }
            }));
        });
        Institute._obs.observe(document.body, { childList: true, subtree: true });
        Institute.relabel(document.body);
    },
};
document.addEventListener('DOMContentLoaded', () => Institute.watch());
if (document.readyState !== 'loading') Institute.watch();

/* ------------- small helpers (portal has no field()) ------------- */
const OTf = (label, input, cls = '') => `<label class="field ${cls}"><span>${esc(label)}</span>${input}</label>`;
const OTlocal = (iso) => { if (!iso) return ''; const d = new Date(iso); if (isNaN(d)) return ''; const p = (n) => String(n).padStart(2, '0'); return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`; };
const OTwhen = (t) => {
    const a = t.starts_at ? fmt.datetime(t.starts_at) : 'Now';
    return t.ends_at ? `${a} → ${fmt.datetime(t.ends_at)}` : `From ${a}`;
};
const OTstate = { open: ['active', 'Open'], upcoming: ['pending', 'Upcoming'], closed: ['', 'Closed'], draft: ['', 'Draft'] };
const OTqType = { mcq: 'Multiple choice', true_false: 'True / False', short: 'Short answer' };

const OnlineTests = {
    nav: (path, q) => (typeof go === 'function' ? go(path, q) : Router.navigate(path + (q ? '?' + new URLSearchParams(Object.entries(q).filter(([, v]) => v !== '' && v != null)) : ''))),
    base: '/online-tests',
    styles() {
        if ($('#otStyles')) return;
        const s = document.createElement('style'); s.id = 'otStyles';
        s.textContent = `.ot-q{border:1px solid var(--line,#e5e7eb);border-radius:14px;padding:1rem;margin-bottom:.8rem;background:#fff;position:relative}
            .ot-q .ot-tools{position:absolute;right:.6rem;top:.6rem;display:flex;gap:.2rem}.ot-q h4{margin:0 0 .6rem;font-size:.85rem;color:#6b7090}
            .ot-opt{display:flex;align-items:center;gap:.5rem;margin-bottom:.4rem}.ot-opt input[type=text]{flex:1}.ot-opt input[type=radio]{width:18px;height:18px;accent-color:#16a34a}
            .ot-take .ot-q h3{font-size:1rem;margin:0 0 .7rem;line-height:1.45}.ot-choice{display:flex;gap:.6rem;align-items:flex-start;padding:.65rem .8rem;border:1.5px solid var(--line,#e5e7eb);border-radius:12px;margin-bottom:.45rem;cursor:pointer}
            .ot-choice:has(input:checked){border-color:#4f46e5;background:#eef2ff}.ot-choice input{margin-top:.2rem;accent-color:#4f46e5}
            .ot-timer{position:sticky;top:.5rem;z-index:6;display:flex;justify-content:space-between;align-items:center;gap:1rem;background:#1e1b4b;color:#fff;border-radius:14px;padding:.75rem 1rem;margin-bottom:1rem}
            .ot-timer b{font-size:1.3rem;font-variant-numeric:tabular-nums}.ot-timer.low{background:#b91c1c}
            .ot-ans{border-radius:10px;padding:.5rem .7rem;margin-top:.4rem;font-size:.9rem}.ot-ans.ok{background:#dcfce7}.ot-ans.bad{background:#fee2e2}.ot-ans.wait{background:#fef9c3}
            .ot-card{border:1px solid var(--line,#e5e7eb);border-radius:16px;padding:1rem 1.1rem;background:#fff;display:flex;justify-content:space-between;gap:1rem;align-items:center;flex-wrap:wrap;margin-bottom:.7rem}
            .ot-card h3{margin:0 0 .2rem;font-size:1rem}.ot-bar{height:6px;border-radius:9px;background:#eef0f7;overflow:hidden;min-width:80px}.ot-bar i{display:block;height:100%;background:#16a34a}`;
        document.head.appendChild(s);
    },

    /* ======================= Staff: list ======================= */
    async staffList(view, q = {}) {
        OnlineTests.styles();
        const type = q.type || '';
        const res = await API.get(OnlineTests.base, { type, status: q.status || '', page: q.page || 1 });
        const tabs = [['', 'All'], ['quiz', 'Quizzes'], ['assignment', 'Assignments']];
        view.innerHTML = `<div class="flex between flex-wrap mb" style="gap:.6rem"><div class="tabs" style="margin:0">${tabs.map(([k, l]) => `<button data-t="${k}" class="${type === k ? 'active' : ''}">${l}</button>`).join('')}</div>
            <span class="flex" style="gap:.5rem"><button class="btn secondary" id="newA">${icon('file')} New assignment</button><button class="btn" id="newQ">${icon('plus')} New quiz</button></span></div>
        <div class="card">${res.data.length ? `<div class="table-wrap"><table class="table"><thead><tr><th>Title</th><th>For</th><th>When</th><th>Submitted</th><th>Status</th><th></th></tr></thead><tbody>
        ${res.data.map((t) => { const [tone, lbl] = OTstate[t.state] || ['', t.state]; return `<tr>
            <td><b>${esc(t.title)}</b><br><small>${t.type === 'quiz' ? `Quiz · ${t.questions_count} question${t.questions_count === 1 ? '' : 's'} · ${fmt.num(t.total_marks)} marks${t.duration_minutes ? ' · ' + t.duration_minutes + ' min' : ''}` : `Assignment${t.total_marks ? ' · ' + fmt.num(t.total_marks) + ' marks' : ''}`}${t.subject ? ' · ' + esc(t.subject.name) : ''}</small></td>
            <td>${esc(t.school_class?.name || '')}${t.section ? ' – ' + esc(t.section.name) : ' <small>(all)</small>'}</td>
            <td><small>${esc(OTwhen(t))}</small></td>
            <td>${t.submitted_count} / ${t.students_count}${t.to_check_count ? `<br>${badge('pending', t.to_check_count + ' to check')}` : ''}</td>
            <td>${badge(tone, lbl)}</td>
            <td class="right nowrap"><button class="btn ghost sm" data-res="${t.id}" title="Results">${icon('award')} Results</button><button class="btn ghost sm" data-edit="${t.id}" title="Edit">${icon('edit')}</button>
                <button class="btn ghost sm" data-pub="${t.id}" data-st="${t.status === 'published' ? 'draft' : 'published'}" title="${t.status === 'published' ? 'Unpublish' : 'Publish'}">${t.status === 'published' ? 'Unpublish' : 'Publish'}</button>
                <button class="btn ghost sm" data-del="${t.id}" title="Delete">${icon('trash')}</button></td></tr>`; }).join('')}
        </tbody></table></div>${pagerHtml(res)}` : emptyHtml('No online tests yet', 'Create a quiz (checked automatically) or an assignment for a class or batch.', 'clipboard')}</div>`;
        $$('[data-t]', view).forEach((b) => (b.onclick = () => OnlineTests.nav('/online-tests', { type: b.dataset.t })));
        $('#newQ', view).onclick = () => OnlineTests.nav('/online-tests/new', { type: 'quiz' });
        $('#newA', view).onclick = () => OnlineTests.nav('/online-tests/new', { type: 'assignment' });
        $$('[data-edit]', view).forEach((b) => (b.onclick = () => OnlineTests.nav('/online-tests/' + b.dataset.edit)));
        $$('[data-res]', view).forEach((b) => (b.onclick = () => OnlineTests.nav('/online-tests/' + b.dataset.res + '/results')));
        $$('[data-pub]', view).forEach((b) => (b.onclick = async () => {
            try { toast((await API.post(`/online-tests/${b.dataset.pub}/publish`, { status: b.dataset.st })).message); OnlineTests.staffList(view, q); } catch (e) { toast(e.message, 'error'); }
        }));
        $$('[data-del]', view).forEach((b) => (b.onclick = async () => {
            const t = res.data.find((x) => String(x.id) === b.dataset.del);
            if (!(await confirmBox(`Delete "${t.title}" and all ${t.submitted_count} submission(s)?`, { okText: 'Delete', danger: true }))) return;
            try { toast((await API.del('/online-tests/' + t.id)).message); OnlineTests.staffList(view, q); } catch (e) { toast(e.message, 'error'); }
        }));
        bindPager(view, (page) => OnlineTests.nav('/online-tests', { type, page }));
    },

    /* ======================= Staff: create / edit ======================= */
    async staffForm(view, id = null, q = {}) {
        OnlineTests.styles();
        const [classes, subjects, existing] = await Promise.all([
            API.get('/classes', { all: 1 }).then((r) => r.data || r),
            API.get('/subjects', { all: 1 }).then((r) => r.data || r).catch(() => []),
            id ? API.get('/online-tests/' + id).then((r) => r.data) : null,
        ]);
        const t = existing || { type: q.type === 'assignment' ? 'assignment' : 'quiz', show_answers: 'after_close', shuffle: false, allow_late: false, questions: [] };
        const isQuiz = t.type === 'quiz';
        const locked = !!t.has_submissions;
        const qs = (t.questions || []).map((x) => ({ id: x.id, type: x.type, question: x.question, options: x.options || ['', '', '', ''], answer: x.type === 'short' ? (x.answer || []).join('\n') : (x.answer || [])[0], marks: x.marks }));
        if (isQuiz && !qs.length) qs.push({ type: 'mcq', question: '', options: ['', '', '', ''], answer: null, marks: 1 });
        const secOpts = (cid, sel) => {
            const c = classes.find((x) => String(x.id) === String(cid));
            return `<option value="">All ${Institute.isAcademy() ? 'batches' : 'sections'}</option>` + (c?.sections || []).map((s) => `<option value="${s.id}" ${String(s.id) === String(sel) ? 'selected' : ''}>${esc(s.name)}</option>`).join('');
        };
        view.innerHTML = `<form class="form" id="otForm" novalidate><div class="grid-2" style="align-items:start">
            <div class="card"><div class="card-head"><h2>${isQuiz ? 'Quiz' : 'Assignment'} details</h2>${t.id ? badge(t.status === 'published' ? 'active' : '', t.status === 'published' ? 'Published' : 'Draft') : ''}</div><div class="card-body form">
                ${OTf('Title *', `<input name="title" required value="${esc(t.title || '')}" placeholder="${isQuiz ? 'e.g. Chapter 3 quiz' : 'e.g. Essay: My favourite book'}">`)}
                <div class="form-row">${OTf('Class *', `<select name="school_class_id" required>${options(classes, { selected: t.school_class_id, placeholder: 'Select class' })}</select>`)}
                    ${OTf('Section', `<select name="section_id">${secOpts(t.school_class_id, t.section_id)}</select>`)}</div>
                ${OTf('Subject', `<select name="subject_id">${options(subjects, { selected: t.subject_id, placeholder: 'Any / none' })}</select>`)}
                <div class="form-row">${OTf(isQuiz ? 'Opens at' : 'Given on', `<input type="datetime-local" name="starts_at" value="${OTlocal(t.starts_at)}">`)}${OTf(isQuiz ? 'Closes at' : 'Due date', `<input type="datetime-local" name="ends_at" value="${OTlocal(t.ends_at)}">`)}</div>
                ${isQuiz ? `<div class="form-row">${OTf('Time limit (minutes)', `<input type="number" name="duration_minutes" min="1" max="600" value="${esc(t.duration_minutes ?? '')}" placeholder="No limit">`)}${OTf('Pass marks', `<input type="number" name="pass_marks" min="0" step="0.5" value="${esc(t.pass_marks ?? '')}">`)}</div>
                    ${OTf('Show correct answers to students', `<select name="show_answers">${[['after_close', 'After the quiz closes'], ['after_submit', 'Right after they submit'], ['never', 'Never (score only)']].map(([k, l]) => `<option value="${k}" ${t.show_answers === k ? 'selected' : ''}>${l}</option>`).join('')}</select>`)}
                    <label class="check"><input type="checkbox" name="shuffle" ${t.shuffle ? 'checked' : ''}> Shuffle question order for each student</label>`
                : `<div class="form-row">${OTf('Total marks', `<input type="number" name="total_marks" min="0" step="0.5" value="${esc(t.total_marks ?? 10)}">`)}${OTf('Pass marks', `<input type="number" name="pass_marks" min="0" step="0.5" value="${esc(t.pass_marks ?? '')}">`)}</div>
                    <label class="check"><input type="checkbox" name="allow_late" ${t.allow_late ? 'checked' : ''}> Accept late submissions after the due date</label>`}
                ${OTf(isQuiz ? 'Instructions (optional)' : 'Instructions / question *', `<textarea name="instructions" rows="${isQuiz ? 3 : 7}">${esc(t.instructions || '')}</textarea>`)}
                <label class="field"><span>Attach a file (optional)</span><input type="file" id="otFile" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,.ppt,.pptx,.xls,.xlsx,.txt,.zip">${t.attachment_url ? `<small><a href="${esc(t.attachment_url)}" target="_blank" rel="noopener">Current file</a></small>` : ''}</label>
            </div></div>
            <div>${isQuiz ? `<div class="card mb"><div class="card-head"><h2>Questions</h2><small id="otTotal"></small></div><div class="card-body">
                ${locked ? `<div class="alert warn mb">${icon('alert')}<div>Students have already submitted, so questions are locked. You can still change the details.</div></div>` : ''}
                <div id="otQs"></div>
                ${locked ? '' : `<div class="flex flex-wrap" style="gap:.4rem"><button type="button" class="btn secondary sm" data-addq="mcq">${icon('plus')} Multiple choice</button><button type="button" class="btn secondary sm" data-addq="true_false">${icon('plus')} True / False</button><button type="button" class="btn secondary sm" data-addq="short">${icon('plus')} Short answer</button></div>`}
            </div></div>` : `<div class="card mb"><div class="card-body"><h3 style="margin-top:0">How assignments work</h3><p class="muted">Students see the instructions (and your file), then submit a written answer and/or a file (photo, PDF, Word) from the portal. You give marks and feedback from the results page.</p></div></div>`}
            <div class="flex" style="justify-content:flex-end;gap:.5rem"><a class="btn secondary" href="javascript:void 0" id="otCancel">Cancel</a><button class="btn secondary" type="submit" data-pub="0" data-busy="Saving…">Save draft</button><button class="btn" type="submit" data-pub="1" data-busy="Saving…">${icon('check')} Save & publish</button></div></div>
        </div></form>`;
        const f = $('#otForm', view);
        f.school_class_id.onchange = () => { f.section_id.innerHTML = secOpts(f.school_class_id.value, ''); Institute.relabel(f); };
        $('#otCancel', view).onclick = () => OnlineTests.nav('/online-tests');

        const box = $('#otQs', view);
        const drawQs = () => {
            if (!box) return;
            box.innerHTML = qs.map((x, i) => `<div class="ot-q" data-i="${i}"><h4>Q${i + 1} · ${OTqType[x.type]}</h4>
                ${locked ? '' : `<div class="ot-tools">${i ? `<button type="button" class="btn ghost sm" data-up="${i}" title="Move up">↑</button>` : ''}<button type="button" class="btn ghost sm" data-rm="${i}" title="Remove">${icon('trash')}</button></div>`}
                <label class="field"><span>Question</span><textarea rows="2" data-k="question" ${locked ? 'disabled' : ''}>${esc(x.question)}</textarea></label>
                ${x.type === 'mcq' ? `<span class="muted" style="font-size:.8rem">Options · tick the correct one</span>${x.options.map((o, j) => `<div class="ot-opt"><input type="radio" name="c${i}" value="${j}" ${String(x.answer) === String(j) ? 'checked' : ''} ${locked ? 'disabled' : ''} title="Correct answer"><input type="text" data-opt="${j}" value="${esc(o)}" placeholder="Option ${String.fromCharCode(65 + j)}" ${locked ? 'disabled' : ''}></div>`).join('')}
                    ${locked || x.options.length >= 8 ? '' : `<button type="button" class="btn ghost sm" data-addopt="${i}">+ Option</button>`}` : ''}
                ${x.type === 'true_false' ? `<div class="flex" style="gap:1rem">${[['true', 'True'], ['false', 'False']].map(([v, l]) => `<label class="check"><input type="radio" name="c${i}" value="${v}" ${String(x.answer) === v ? 'checked' : ''} ${locked ? 'disabled' : ''}> ${l} is correct</label>`).join('')}</div>` : ''}
                ${x.type === 'short' ? `<label class="field"><span>Accepted answers, one per line <small class="muted">(matched without caring about capital letters; leave empty to check it yourself)</small></span><textarea rows="2" data-k="answer" ${locked ? 'disabled' : ''}>${esc(x.answer || '')}</textarea></label>` : ''}
                <label class="field" style="max-width:130px"><span>Marks</span><input type="number" min="0" step="0.5" data-k="marks" value="${esc(x.marks ?? 1)}" ${locked ? 'disabled' : ''}></label></div>`).join('');
            const total = qs.reduce((n, x) => n + Number(x.marks || 0), 0);
            $('#otTotal', view).textContent = `${qs.length} question${qs.length === 1 ? '' : 's'} · ${fmt.num(total)} marks`;
            $$('.ot-q', box).forEach((card) => {
                const x = qs[+card.dataset.i];
                $$('[data-k]', card).forEach((el) => (el.oninput = () => { x[el.dataset.k] = el.value; if (el.dataset.k === 'marks') $('#otTotal', view).textContent = `${qs.length} questions · ${fmt.num(qs.reduce((n, y) => n + Number(y.marks || 0), 0))} marks`; }));
                $$('[data-opt]', card).forEach((el) => (el.oninput = () => { x.options[+el.dataset.opt] = el.value; }));
                $$(`input[name="c${card.dataset.i}"]`, card).forEach((el) => (el.onchange = () => { x.answer = el.value; }));
            });
            $$('[data-rm]', box).forEach((b) => (b.onclick = () => { qs.splice(+b.dataset.rm, 1); drawQs(); }));
            $$('[data-up]', box).forEach((b) => (b.onclick = () => { const i = +b.dataset.up; [qs[i - 1], qs[i]] = [qs[i], qs[i - 1]]; drawQs(); }));
            $$('[data-addopt]', box).forEach((b) => (b.onclick = () => { qs[+b.dataset.addopt].options.push(''); drawQs(); }));
        };
        drawQs();
        $$('[data-addq]', view).forEach((b) => (b.onclick = () => {
            qs.push({ type: b.dataset.addq, question: '', options: b.dataset.addq === 'mcq' ? ['', '', '', ''] : [], answer: b.dataset.addq === 'short' ? '' : null, marks: b.dataset.addq === 'short' ? 2 : 1 });
            drawQs(); $$('.ot-q textarea', box).slice(-1)[0]?.focus();
        }));

        let publish = false;
        $$('button[type=submit]', f).forEach((b) => (b.onclick = () => { publish = b.dataset.pub === '1'; }));
        f.onsubmit = (e) => {
            e.preventDefault();
            const btn = e.submitter || $$('button[type=submit]', f)[publish ? 1 : 0];
            busy(btn, async () => {
                try {
                    const v = formValues(f);
                    const body = {
                        type: t.type, title: v.title, instructions: v.instructions || null, school_class_id: v.school_class_id || null, section_id: v.section_id || null,
                        subject_id: v.subject_id || null, starts_at: v.starts_at || null, ends_at: v.ends_at || null,
                        duration_minutes: v.duration_minutes || null, pass_marks: v.pass_marks || null, total_marks: v.total_marks || null,
                        show_answers: v.show_answers || 'after_close', shuffle: !!f.shuffle?.checked, allow_late: !!f.allow_late?.checked,
                    };
                    if (isQuiz && !locked) {
                        body.questions = qs.map((x) => ({
                            id: x.id, type: x.type, question: x.question, marks: Number(x.marks || 0),
                            options: x.type === 'mcq' ? x.options : null,
                            answer: x.type === 'short' ? String(x.answer || '').split('\n').map((s) => s.trim()).filter(Boolean) : x.answer,
                        }));
                    }
                    const r = t.id ? await API.put('/online-tests/' + t.id, body) : await API.post('/online-tests', body);
                    const saved = r.data;
                    const file = $('#otFile', view).files[0];
                    if (file) { const fd = new FormData(); fd.append('file', file); await API.request('POST', `/online-tests/${saved.id}/attachment`, { body: fd }); }
                    if (publish && saved.status !== 'published') await API.post(`/online-tests/${saved.id}/publish`, { status: 'published' });
                    toast(publish ? 'Saved and published. Students can see it now.' : r.message);
                    OnlineTests.nav('/online-tests', { type: '' });
                } catch (err) {
                    const first = err.errors ? Object.values(err.errors)[0]?.[0] : null;
                    toast(first || err.message, 'error');
                    if (typeof showErrors === 'function') showErrors(f, err);
                }
            });
        };
    },

    /* ======================= Staff: results & checking ======================= */
    async staffResults(view, id) {
        OnlineTests.styles();
        const r = await API.get(`/online-tests/${id}/results`);
        const t = r.test, s = r.summary, isQuiz = t.type === 'quiz';
        const pct = (v) => (t.total_marks ? Math.round((v / t.total_marks) * 100) : 0);
        const stat = (label, value, hint = '') => `<div class="card stat"><div><div class="label">${label}</div><div class="value">${value}</div>${hint ? `<div class="hint">${hint}</div>` : ''}</div></div>`;
        view.innerHTML = `<div class="flex between flex-wrap mb" style="gap:.6rem"><div><h2 style="margin:0">${esc(t.title)}</h2><small class="muted">${isQuiz ? 'Quiz' : 'Assignment'} · ${esc(t.school_class?.name || '')}${t.section ? ' – ' + esc(t.section.name) : ''} · ${fmt.num(t.total_marks)} marks</small></div>
            <span class="flex" style="gap:.4rem"><button class="btn secondary" id="otBack">← All tests</button><button class="btn secondary" id="otCsv">${icon('download')} Download (Excel)</button><button class="btn secondary" id="otEdit">${icon('edit')} Edit</button></span></div>
        <div class="stats mb">${stat('Submitted', `${s.submitted} / ${s.students}`, s.to_check ? `${s.to_check} waiting for your check` : '')}${stat('Average', s.average === null ? '—' : fmt.num(s.average), s.average === null ? '' : pct(s.average) + '%')}
            ${stat('Highest', s.highest ?? '—')}${stat('Lowest', s.lowest ?? '—', s.passed !== null ? `${s.passed} passed` : '')}</div>
        ${isQuiz && r.questions.length ? `<div class="card mb"><div class="card-head"><h2>Questions</h2><small>How many students got each one right</small></div><div class="table-wrap"><table class="table"><tbody>
            ${t.questions.map((q, i) => { const st = r.questions.find((x) => x.id === q.id) || { answered: 0, correct: 0 }; const p = st.answered ? Math.round((st.correct / st.answered) * 100) : 0;
                return `<tr><td style="width:46%"><b>Q${i + 1}.</b> ${esc(q.question)}</td><td><small>${OTqType[q.type]} · ${fmt.num(q.marks)} marks</small></td><td style="width:22%"><div class="ot-bar"><i style="width:${p}%"></i></div><small>${st.correct} of ${st.answered} correct (${p}%)</small></td></tr>`; }).join('')}
        </tbody></table></div></div>` : ''}
        <div class="card"><div class="table-wrap"><table class="table"><thead><tr><th>Student</th><th>Status</th><th>Score</th><th>Submitted</th><th></th></tr></thead><tbody>
            ${r.data.map((x) => { const a = x.attempt; const st = !a ? ['absent', 'Not submitted'] : a.status === 'in_progress' ? ['pending', 'Started'] : a.status === 'submitted' ? ['late', 'To check'] : ['present', 'Checked'];
                return `<tr><td><b>${esc(x.name)}</b><br><small>Roll ${esc(x.roll_no || '—')} · ${esc(x.admission_no || '')}</small></td><td>${badge(st[0], st[1])}${a?.is_late ? ' ' + badge('late', 'Late') : ''}</td>
                <td>${a && a.score !== null ? `<b>${fmt.num(a.score)}</b> / ${fmt.num(t.total_marks)}` : '—'}</td><td><small>${a?.submitted_at ? fmt.datetime(a.submitted_at) : '—'}</small></td>
                <td class="right">${a?.submitted_at ? `<button class="btn ${a.status === 'submitted' ? '' : 'ghost'} sm" data-chk="${a.id}">${a.status === 'submitted' ? 'Check' : 'View'}</button>` : ''}</td></tr>`; }).join('') || `<tr><td colspan="5">${emptyHtml('No students in this class yet')}</td></tr>`}
        </tbody></table></div></div>`;
        $('#otBack', view).onclick = () => OnlineTests.nav('/online-tests');
        $('#otEdit', view).onclick = () => OnlineTests.nav('/online-tests/' + id);
        $('#otCsv', view).onclick = () => {
            const rows = [['Roll no', 'Admission no', 'Student', 'Status', 'Score', 'Out of', 'Late', 'Submitted at'], ...r.data.map((x) => [x.roll_no, x.admission_no, x.name, x.attempt?.status || 'not submitted', x.attempt?.score ?? '', t.total_marks, x.attempt?.is_late ? 'yes' : '', x.attempt?.submitted_at || ''])];
            const csv = rows.map((row) => row.map((c) => `"${String(c ?? '').replace(/"/g, '""')}"`).join(',')).join('\r\n');
            const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv' })); a.download = `${t.title.replace(/[^\w-]+/g, '-')}-results.csv`; a.click();
        };
        $$('[data-chk]', view).forEach((b) => (b.onclick = () => OnlineTests.checkAttempt(id, +b.dataset.chk, () => OnlineTests.staffResults(view, id))));
    },

    async checkAttempt(testId, attemptId, onSaved) {
        const r = await API.get(`/online-tests/${testId}/attempts/${attemptId}`);
        const t = r.test, a = r.data, isQuiz = t.type === 'quiz';
        const ans = a.answers || {};
        const show = (q, v) => {
            if (v === null || v === undefined || v === '') return '<i class="muted">No answer</i>';
            if (q.type === 'mcq') return esc(q.options?.[v] ?? v);
            if (q.type === 'true_false') return v ? 'True' : 'False';
            return esc(v);
        };
        const correctText = (q) => (q.type === 'mcq' ? esc(q.options?.[q.answer?.[0]] ?? '') : q.type === 'true_false' ? (q.answer?.[0] ? 'True' : 'False') : (q.answer || []).length ? esc(q.answer.join(' / ')) : '<i>Teacher checks</i>');
        const m = modal({
            title: `${a.student?.first_name || ''} ${a.student?.last_name || ''} · ${t.title}`, wide: true,
            body: `<form class="form" id="chkForm">${isQuiz ? t.questions.map((q, i) => { const x = ans[q.id] || {}; const cls = x.correct === true ? 'ok' : x.correct === false ? 'bad' : 'wait';
                return `<div class="ot-q"><h4>Q${i + 1} · ${OTqType[q.type]} · ${fmt.num(q.marks)} marks</h4><div><b>${esc(q.question)}</b></div>
                    <div class="ot-ans ${cls}">Answer: ${show(q, x.value)}</div><small class="muted">Correct: ${correctText(q)}</small>
                    <label class="field" style="max-width:160px;margin-top:.5rem"><span>Marks (max ${fmt.num(q.marks)})</span><input type="number" min="0" max="${q.marks}" step="0.5" data-qm="${q.id}" value="${x.marks ?? ''}" placeholder="${x.correct === null ? 'Give marks' : ''}"></label></div>`; }).join('')
                : `<div class="ot-q"><h4>Answer</h4>${a.text_answer ? `<div class="pre">${esc(a.text_answer)}</div>` : '<i class="muted">No written answer</i>'}
                    ${a.file_url ? `<p class="mt-s"><a class="btn secondary sm" href="${esc(a.file_url)}" target="_blank" rel="noopener">${icon('file')} Open the submitted file</a></p>` : ''}</div>
                    <label class="field" style="max-width:200px"><span>Marks (out of ${fmt.num(t.total_marks)})</span><input type="number" name="score" min="0" step="0.5" value="${a.score ?? ''}"></label>`}
                <label class="field"><span>Feedback for the student (optional)</span><textarea name="feedback" rows="2">${esc(a.feedback || '')}</textarea></label>
                ${a.is_late ? `<div class="alert warn">${icon('alert')}<div>Submitted late.</div></div>` : ''}</form>`,
            foot: `<button class="btn secondary" data-close>Close</button><button class="btn" id="chkSave" data-busy="Saving…">${icon('check')} Save marks</button>`,
        });
        $('#chkSave', m.el).onclick = (e) => busy(e.currentTarget, async () => {
            const f = $('#chkForm', m.el);
            const body = { feedback: f.feedback.value || null };
            if (isQuiz) { body.marks = {}; $$('[data-qm]', f).forEach((el) => { if (el.value !== '') body.marks[el.dataset.qm] = Number(el.value); }); }
            else if (f.score.value !== '') body.score = Number(f.score.value);
            try { toast((await API.put(`/online-tests/${testId}/attempts/${attemptId}/grade`, body)).message); m.close(); onSaved?.(); } catch (err) { toast(err.message, 'error'); }
        });
    },

    /* ======================= Students & parents ======================= */
    sbase(child) { return `/portal/online-tests/students/${child.id}`; },

    async studentList(view, child) {
        OnlineTests.styles();
        const r = await API.get(OnlineTests.sbase(child));
        const groups = [['Open now', (t) => t.state === 'open' && !(t.attempt?.submitted_at)], ['Upcoming', (t) => t.state === 'upcoming'], ['Submitted & results', (t) => !!t.attempt?.submitted_at], ['Missed / closed', (t) => t.state === 'closed' && !t.attempt?.submitted_at]];
        const card = (t) => {
            const a = t.attempt;
            const action = a?.submitted_at ? `<button class="btn secondary sm" data-open="${t.id}">View result</button>`
                : t.state === 'open' ? `<button class="btn sm" data-open="${t.id}">${t.type === 'quiz' ? (a ? 'Continue quiz' : 'Start quiz') : 'Open & submit'}</button>`
                : t.state === 'closed' && t.type === 'assignment' ? `<button class="btn ghost sm" data-open="${t.id}">Open</button>` : '';
            const score = a?.score !== null && a?.score !== undefined ? `<b>${fmt.num(a.score)} / ${fmt.num(t.total_marks)}</b>` : a?.submitted_at ? badge('pending', 'Waiting for teacher') : '';
            return `<div class="ot-card"><div><h3>${t.type === 'quiz' ? '📝' : '📄'} ${esc(t.title)}</h3><small class="muted">${t.type === 'quiz' ? `Quiz · ${t.questions_count} questions${t.duration_minutes ? ' · ' + t.duration_minutes + ' min' : ''}` : 'Assignment'}${t.subject ? ' · ' + esc(t.subject) : ''} · ${t.type === 'quiz' ? esc(OTwhen(t)) : (t.ends_at ? 'Due ' + fmt.datetime(t.ends_at) : 'No due date')}</small></div>
                <div class="flex" style="gap:.6rem;align-items:center">${score}${action}</div></div>`;
        };
        view.innerHTML = r.data.length ? groups.map(([title, fn]) => { const list = r.data.filter(fn); return list.length ? `<h3 class="mt">${title}</h3>${list.map(card).join('')}` : ''; }).join('')
            : `<div class="card">${emptyHtml('No quizzes or assignments yet', 'When a teacher gives an online quiz or assignment, it appears here.', 'clipboard')}</div>`;
        $$('[data-open]', view).forEach((b) => (b.onclick = () => OnlineTests.nav('/online-tests/' + b.dataset.open)));
    },

    async studentOpen(view, child, testId) {
        OnlineTests.styles();
        const d = await API.get(`${OnlineTests.sbase(child)}/${testId}`);
        const t = d.test, a = d.attempt;
        if (a?.submitted_at) return OnlineTests.studentResult(view, child, d);
        if (t.type === 'assignment') return OnlineTests.studentAssignment(view, child, d);
        if (d.state !== 'open') { view.innerHTML = `<div class="card">${emptyHtml(d.state === 'upcoming' ? 'Not open yet' : 'This quiz is closed', d.state === 'upcoming' ? 'It opens ' + fmt.datetime(t.starts_at) + '.' : '', 'clock')}</div>`; return; }
        view.innerHTML = `<div class="card"><div class="card-body"><h2 style="margin-top:0">${esc(t.title)}</h2>
            <p class="muted">${t.subject ? esc(t.subject) + ' · ' : ''}${fmt.num(t.total_marks)} marks${t.duration_minutes ? ` · <b>${t.duration_minutes} minutes</b>` : ''}${t.ends_at ? ' · closes ' + fmt.datetime(t.ends_at) : ''}</p>
            ${t.instructions ? `<div class="pre mb">${esc(t.instructions)}</div>` : ''}${t.attachment_url ? `<p><a class="btn secondary sm" href="${esc(t.attachment_url)}" target="_blank" rel="noopener">${icon('file')} Teacher's file</a></p>` : ''}
            ${a ? '<div class="alert info mb"><div>You already started this quiz. The timer kept running.</div></div>' : (t.duration_minutes ? `<div class="alert warn mb">${icon('alert')}<div>The timer starts when you press Start and keeps running even if you close the page. Answers are saved automatically.</div></div>` : '')}
            <button class="btn" id="otGo">${a ? 'Continue' : 'Start quiz'}</button> <button class="btn secondary" id="otBack">Back</button></div></div>`;
        $('#otBack', view).onclick = () => OnlineTests.nav('/online-tests');
        $('#otGo', view).onclick = (e) => busy(e.currentTarget, () => OnlineTests.studentTake(view, child, testId));
    },

    async studentTake(view, child, testId) {
        let r;
        try { r = await API.post(`${OnlineTests.sbase(child)}/${testId}/start`); } catch (e) { toast(e.message, 'error'); return; }
        const t = r.test;
        const answers = Object.fromEntries(Object.entries(r.attempt.saved || {}).filter(([, v]) => v !== null && v !== undefined));
        let left = r.seconds_left, timer = null, saveT = null, done = false;
        view.innerHTML = `<div class="ot-take">${left !== null ? `<div class="ot-timer" id="otTimer"><span>${esc(t.title)}</span><span>Time left <b id="otLeft"></b></span></div>` : `<h2>${esc(t.title)}</h2>`}
            <form id="takeForm">${t.questions.map((q, i) => `<div class="ot-q"><h4>Question ${i + 1} of ${t.questions.length} · ${fmt.num(q.marks)} mark${q.marks == 1 ? '' : 's'}</h4><h3>${esc(q.question)}</h3>
                ${q.type === 'mcq' ? q.options.map((o, j) => `<label class="ot-choice"><input type="radio" name="q${q.id}" value="${j}" ${String(answers[q.id]) === String(j) ? 'checked' : ''}><span><b>${String.fromCharCode(65 + j)}.</b> ${esc(o)}</span></label>`).join('') : ''}
                ${q.type === 'true_false' ? [['true', 'True'], ['false', 'False']].map(([v, l]) => `<label class="ot-choice"><input type="radio" name="q${q.id}" value="${v}" ${String(answers[q.id]) === v ? 'checked' : ''}><span>${l}</span></label>`).join('') : ''}
                ${q.type === 'short' ? `<textarea name="q${q.id}" rows="2" placeholder="Type your answer" style="width:100%">${esc(answers[q.id] ?? '')}</textarea>` : ''}</div>`).join('')}
            <div class="flex between flex-wrap" style="gap:.6rem"><small class="muted" id="otSaved">Answers are saved automatically.</small><button class="btn" type="submit" data-busy="Submitting…">${icon('check')} Submit quiz</button></div></form></div>`;
        const f = $('#takeForm', view);
        const collect = () => { t.questions.forEach((q) => { const el = f.elements['q' + q.id]; if (!el) return; const v = el.value ?? ''; if (q.type === 'true_false') answers[q.id] = v === '' ? null : v === 'true'; else answers[q.id] = v === '' ? null : (q.type === 'mcq' ? +v : v); }); return answers; };
        const save = async () => { if (done) return; try { const s = await API.post(`${OnlineTests.sbase(child)}/${testId}/save`, { answers: collect() }); if (s.seconds_left !== null) left = s.seconds_left; $('#otSaved', view).textContent = 'Saved ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }); } catch (e) { /* retry on next change */ } };
        f.addEventListener('change', () => { clearTimeout(saveT); saveT = setTimeout(save, 800); });
        f.addEventListener('input', () => { clearTimeout(saveT); saveT = setTimeout(save, 2500); });
        const submit = async (auto = false) => {
            if (done) return; done = true; clearInterval(timer); clearTimeout(saveT);
            try {
                const res = await API.post(`${OnlineTests.sbase(child)}/${testId}/submit`, { answers: collect() });
                toast(auto ? 'Time is up. Your answers were submitted.' : res.message);
                OnlineTests.studentOpen(view, child, testId);
            } catch (e) { done = false; toast(e.message, 'error'); }
        };
        f.onsubmit = async (e) => {
            e.preventDefault();
            const blank = t.questions.filter((q) => answers[q.id] === null || answers[q.id] === undefined || answers[q.id] === '').length;
            collect();
            const missing = t.questions.filter((q) => answers[q.id] === null || answers[q.id] === undefined || answers[q.id] === '').length;
            if (!(await confirmBox(missing ? `${missing} question(s) are not answered. Submit anyway? You cannot change answers after submitting.` : 'Submit the quiz? You cannot change answers after submitting.', { okText: 'Submit' }))) return;
            void blank; submit(false);
        };
        if (left !== null) {
            const tick = () => {
                if (!document.body.contains(f)) { clearInterval(timer); return; }
                const m = Math.floor(left / 60), s = left % 60;
                $('#otLeft', view).textContent = `${m}:${String(s).padStart(2, '0')}`;
                $('#otTimer', view).classList.toggle('low', left <= 60);
                if (left <= 0) { submit(true); return; }
                left -= 1;
            };
            tick(); timer = setInterval(tick, 1000);
        }
    },

    async studentAssignment(view, child, d) {
        const t = d.test, a = d.attempt;
        const closed = d.state === 'closed';
        view.innerHTML = `<div class="card"><div class="card-body"><h2 style="margin-top:0">📄 ${esc(t.title)}</h2>
            <p class="muted">${t.subject ? esc(t.subject) + ' · ' : ''}${t.total_marks ? fmt.num(t.total_marks) + ' marks · ' : ''}${t.ends_at ? '<b>Due ' + fmt.datetime(t.ends_at) + '</b>' : 'No due date'}</p>
            ${t.instructions ? `<div class="pre mb">${esc(t.instructions)}</div>` : ''}${t.attachment_url ? `<p><a class="btn secondary sm" href="${esc(t.attachment_url)}" target="_blank" rel="noopener">${icon('file')} Teacher's file</a></p>` : ''}
            ${closed && !t.allow_late ? `<div class="alert warn">${icon('alert')}<div>The due date has passed.</div></div>` : `<form class="form" id="asgForm">
                ${closed ? `<div class="alert warn">${icon('alert')}<div>The due date has passed. This will be marked late.</div></div>` : ''}
                ${OTf('Your answer', `<textarea name="text_answer" rows="7">${esc(a?.text_answer || '')}</textarea>`)}
                ${OTf('Attach your work (photo, PDF, Word)', '<input type="file" name="file" accept="image/*,.pdf,.doc,.docx,.txt,.zip,.ppt,.pptx,.xls,.xlsx">')}
                <small class="muted">Write an answer, attach a file, or both.</small>
                <div class="flex" style="gap:.5rem;margin-top:.6rem"><button class="btn" type="submit" data-busy="Submitting…">${icon('upload')} Submit assignment</button><button class="btn secondary" type="button" id="otBack">Back</button></div></form>`}
        </div></div>`;
        $('#otBack', view) && ($('#otBack', view).onclick = () => OnlineTests.nav('/online-tests'));
        const f = $('#asgForm', view);
        if (!f) return;
        f.onsubmit = (e) => {
            e.preventDefault();
            busy($('button[type=submit]', f), async () => {
                const fd = new FormData();
                if (f.text_answer.value.trim()) fd.append('text_answer', f.text_answer.value.trim());
                if (f.file.files[0]) fd.append('file', f.file.files[0]);
                if (![...fd.keys()].length) return toast('Write an answer or attach a file.', 'error');
                try { toast((await API.request('POST', `${OnlineTests.sbase(child)}/${t.id}/submit`, { body: fd })).message); OnlineTests.studentOpen(view, child, t.id); } catch (err) { toast(err.message, 'error'); }
            });
        };
    },

    studentResult(view, child, d) {
        const t = d.test, a = d.attempt, isQuiz = t.type === 'quiz';
        const pass = t.pass_marks !== null && a.score !== null ? a.score >= t.pass_marks : null;
        const show = (q, v) => (v === null || v === undefined || v === '' ? '<i>No answer</i>' : q.type === 'mcq' ? esc(q.options?.[v] ?? v) : q.type === 'true_false' ? (v ? 'True' : 'False') : esc(v));
        view.innerHTML = `<div class="card mb"><div class="card-body" style="text-align:center">
            <h2 style="margin:.2rem 0">${esc(t.title)}</h2><p class="muted">Submitted ${fmt.datetime(a.submitted_at)}${a.is_late ? ' · late' : ''}</p>
            ${a.score !== null ? `<div style="font-size:2.4rem;font-weight:800;margin:.4rem 0">${fmt.num(a.score)} <span class="muted" style="font-size:1.1rem">/ ${fmt.num(t.total_marks)}</span></div>${pass === null ? '' : badge(pass ? 'present' : 'absent', pass ? 'Passed' : 'Not passed')}`
                : `<p>${badge('pending', 'Waiting for the teacher to check')}</p>`}
            ${a.feedback ? `<div class="alert ok mt-s" style="text-align:left"><div><b>Teacher's feedback:</b><br>${esc(a.feedback)}</div></div>` : ''}
            ${!isQuiz && (a.text_answer || a.file_url) ? `<div style="text-align:left" class="mt-s"><b>Your answer</b>${a.text_answer ? `<div class="pre">${esc(a.text_answer)}</div>` : ''}${a.file_url ? `<p><a class="btn secondary sm" href="${esc(a.file_url)}" target="_blank" rel="noopener">Your file</a></p>` : ''}</div>` : ''}
            ${!isQuiz && d.state !== 'closed' && a.status !== 'graded' ? '<button class="btn secondary sm mt-s" id="otResub">Change my submission</button>' : ''}
            <p class="mt-s"><button class="btn secondary sm" id="otBack">← Back to tests</button></p></div></div>
        ${isQuiz && t.questions.length && a.answers ? t.questions.map((q, i) => { const x = a.answers[q.id] || {}; const cls = x.correct === true ? 'ok' : x.correct === false ? 'bad' : 'wait';
            return `<div class="ot-q"><h4>Question ${i + 1} · ${fmt.num(x.marks ?? 0)} / ${fmt.num(q.marks)}</h4><b>${esc(q.question)}</b>
                <div class="ot-ans ${cls}">Your answer: ${show(q, x.value)}</div>${x.correct !== true && q.answer ? `<small class="muted">Correct answer: ${q.type === 'mcq' ? esc(q.options?.[q.answer[0]] ?? '') : q.type === 'true_false' ? (q.answer[0] ? 'True' : 'False') : esc((q.answer || []).join(' / ') || 'checked by teacher')}</small>` : ''}</div>`; }).join('')
            : (isQuiz ? '<p class="muted" style="text-align:center">Correct answers will be shown after the quiz closes.</p>' : '')}`;
        $('#otBack', view).onclick = () => OnlineTests.nav('/online-tests');
        const rs = $('#otResub', view); if (rs) rs.onclick = () => OnlineTests.studentAssignment(view, child, { ...d, attempt: { ...a, submitted_at: null } });
    },
};
