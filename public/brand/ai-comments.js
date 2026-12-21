/* ===========================================================
   AAS School Manager — AI report-card comments
   Shared by the admin panel and the teacher portal (both define
   API, $, $$, esc, icon, toast, busy, options, confirmBox, fmt).
   =========================================================== */
const AiComments = {
    BATCH: 8,
    LANGS: [{ id: 'en', name: 'English' }, { id: 'ru', name: 'Roman Urdu' }],
    TONES: [{ id: 'encouraging', name: 'Encouraging' }, { id: 'balanced', name: 'Balanced' }, { id: 'formal', name: 'Formal' }],
    LENGTHS: [{ id: 'short', name: 'Short (2 lines)' }, { id: 'detailed', name: 'Detailed (3–4 lines)' }],
    SPARK: '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/></svg>',

    pref(k, v) {
        try { if (v === undefined) return localStorage.getItem('aiC_' + k); localStorage.setItem('aiC_' + k, v); } catch (e) { return null; }
        return v;
    },
    chip(c) {
        if (!c) return '<span class="aic-chip">No comment</span>';
        return { ai: '<span class="aic-chip ai">AI draft</span>', edited: '<span class="aic-chip ok">Edited</span>', manual: '<span class="aic-chip ok">Written</span>' }[c.source] || '';
    },

    /**
     * @param view     page element
     * @param o.exams     [{id,name}]
     * @param o.sections  [{id,label}]
     * @param o.examId, o.sectionId  current choice
     * @param o.go(params)  navigate with {exam, section}
     */
    async render(view, o) {
        AiComments.css();
        const S = AiComments;
        const lang = S.pref('lang') || 'en', tone = S.pref('tone') || 'encouraging', len = S.pref('len') || 'short';
        view.innerHTML = `
        <div class="card mb"><div class="card-body"><div class="toolbar aic-bar">
            <label class="field"><span>Exam</span><select id="aicExam">${options(o.exams, { selected: o.examId, placeholder: o.exams.length ? '' : 'No exams created' })}</select></label>
            <label class="field wide"><span>Class / section</span><select id="aicSec">${options(o.sections, { label: 'label', selected: o.sectionId, placeholder: o.sections.length ? '' : 'No classes' })}</select></label>
            <label class="field"><span>Language</span><select id="aicLang">${options(S.LANGS, { selected: lang })}</select></label>
            <label class="field"><span>Tone</span><select id="aicTone">${options(S.TONES, { selected: tone })}</select></label>
            <label class="field"><span>Length</span><select id="aicLen">${options(S.LENGTHS, { selected: len })}</select></label>
        </div></div></div>
        <div id="aicBody">${o.examId && o.sectionId ? loadingHtml() : ''}</div>`;
        $('#aicExam', view).onchange = (e) => o.go({ exam: e.target.value, section: o.sectionId });
        $('#aicSec', view).onchange = (e) => o.go({ exam: o.examId, section: e.target.value });
        $('#aicLang', view).onchange = (e) => S.pref('lang', e.target.value);
        $('#aicTone', view).onchange = (e) => S.pref('tone', e.target.value);
        $('#aicLen', view).onchange = (e) => S.pref('len', e.target.value);
        const body = $('#aicBody', view);
        if (!o.examId || !o.sectionId) { body.innerHTML = `<div class="card">${emptyHtml('Choose an exam and a class', 'Comments are written per exam, for one class at a time.', 'award')}</div>`; return; }

        let res;
        try { res = await API.get('/result-comments', { exam_id: o.examId, section_id: o.sectionId }); } catch (e) { body.innerHTML = errorHtml(e); return; }
        const rows = res.data, byId = new Map(rows.map((r) => [r.student.id, r]));
        let ai = res.ai;
        const withMarks = () => rows.filter((r) => r.subjects > 0);
        const missing = () => withMarks().filter((r) => !r.comment);

        const aiLine = () => {
            if (!ai.enabled) return `<div class="alert info">${icon('alert')}<div>AI writing is not switched on for your school yet. You can still type comments yourself; they print on the report card.</div></div>`;
            return `<div class="aic-ai"><span class="aic-badge">${S.SPARK} AI</span>
                <div class="grow"><b>Let AI write the first draft</b><small>${ai.limit ? `${ai.left} of ${ai.limit} AI comments left this month · ` : ''}AI uses marks, attendance and behaviour notes only. Please read every comment before printing.</small></div>
                <button class="btn" id="aicMissing">${S.SPARK} Write ${missing().length ? `for ${missing().length} without a comment` : 'missing comments'}</button>
                <button class="btn secondary" id="aicAll">Rewrite all</button></div>`;
        };
        body.innerHTML = `
            <div class="card mb"><div class="card-body" id="aicTop">${aiLine()}</div>
                <div class="aic-prog hidden" id="aicProg"><div class="aic-prog-t"></div><div class="aic-prog-b"><i></i></div></div></div>
            <div class="card">${rows.length ? `<div class="table-wrap"><table class="table aic-table"><thead><tr><th style="width:44px">Roll</th><th style="width:230px">Student</th><th>Class teacher's comment</th><th style="width:44px"></th></tr></thead><tbody>
            ${rows.map((r) => `<tr data-row="${r.student.id}">
                <td>${esc(r.student.roll_no || '—')}</td>
                <td><b>${esc(r.student.name)}</b>
                    <div class="aic-facts">${r.subjects ? `${fmt.num(r.percentage)}% · ${esc(r.grade || '—')} · ${esc(r.result)}${r.position ? ` · Pos ${r.position}` : ''}` : '<span class="muted">No marks yet</span>'}${r.attendance !== null && r.attendance !== undefined ? ` · Att ${r.attendance}%` : ''}</div>
                    <div class="aic-st" data-st="${r.student.id}">${S.chip(r.comment)}</div></td>
                <td><textarea class="aic-text" data-c="${r.student.id}" rows="3" maxlength="700" placeholder="${r.subjects ? 'Type a comment, or let AI write it' : 'Enter marks first'}">${esc(r.comment?.comment || '')}</textarea></td>
                <td>${ai.enabled && r.subjects ? `<button class="btn ghost sm" data-one="${r.student.id}" title="Write this one with AI" aria-label="Write with AI">${S.SPARK}</button>` : ''}</td></tr>`).join('')}
            </tbody></table></div>` : emptyHtml('No students in this class', '', 'users')}</div>
            <p class="muted mt" style="font-size:.82rem">Comments print on the report card (PDF) under "Class teacher's comment", and parents see them with the result. They save on their own when you click outside the box.</p>`;

        /* save on blur */
        $$('[data-c]', body).forEach((ta) => {
            ta.dataset.saved = ta.value;
            ta.onblur = async () => {
                if (ta.value.trim() === (ta.dataset.saved || '').trim()) return;
                const id = +ta.dataset.c, st = $(`[data-st="${id}"]`, body);
                st.innerHTML = '<span class="aic-chip">Saving…</span>';
                try {
                    const r = await API.put('/result-comments', { exam_id: o.examId, student_id: id, comment: ta.value });
                    ta.dataset.saved = ta.value; byId.get(id).comment = r.data; st.innerHTML = S.chip(r.data);
                } catch (e) { st.innerHTML = '<span class="aic-chip bad">Not saved</span>'; toast(e.message, 'error'); }
            };
        });

        /* AI writing in batches, with progress */
        const prog = $('#aicProg', body);
        let running = false;
        const write = async (ids) => {
            if (running || !ids.length) return;
            running = true;
            $$('button', $('#aicTop', body)).forEach((b) => (b.disabled = true));
            prog.classList.remove('hidden');
            let done = 0, failed = null;
            const total = ids.length;
            const step = () => { $('.aic-prog-t', prog).textContent = `AI is writing… ${done} of ${total}`; $('.aic-prog-b i', prog).style.width = Math.round((done / total) * 100) + '%'; };
            step();
            for (let i = 0; i < ids.length; i += S.BATCH) {
                const chunk = ids.slice(i, i + S.BATCH);
                chunk.forEach((id) => { const t = $(`[data-c="${id}"]`, body); t?.classList.add('aic-busy'); });
                try {
                    const r = await API.post('/result-comments/generate', { exam_id: +o.examId, section_id: +o.sectionId, student_ids: chunk, language: $('#aicLang', view).value, tone: $('#aicTone', view).value, length: $('#aicLen', view).value });
                    ai = r.ai;
                    Object.entries(r.data).forEach(([id, c]) => {
                        const t = $(`[data-c="${id}"]`, body);
                        if (t) { t.value = c.comment; t.dataset.saved = c.comment; }
                        byId.get(+id).comment = c;
                        $(`[data-st="${id}"]`, body).innerHTML = S.chip(c);
                    });
                } catch (e) { failed = e.message; }
                chunk.forEach((id) => $(`[data-c="${id}"]`, body)?.classList.remove('aic-busy'));
                done += chunk.length; step();
                if (failed) break;
            }
            running = false;
            prog.classList.add('hidden');
            $('#aicTop', body).innerHTML = aiLine(); bindTop();
            if (failed) toast(failed, 'error'); else toast(`Done. Please read the comments before printing.`);
        };
        const bindTop = () => {
            const m = $('#aicMissing', body), a = $('#aicAll', body);
            if (m) m.onclick = () => { const ids = missing().map((r) => r.student.id); if (!ids.length) return toast('Every student with marks already has a comment. Use "Rewrite all" to write them again.'); write(ids); };
            if (a) a.onclick = async () => {
                const ids = withMarks().map((r) => r.student.id);
                if (!ids.length) return toast('No marks are entered for this class yet.', 'error');
                if (rows.some((r) => r.comment) && !(await confirmBox(`Rewrite comments for all ${ids.length} students? Comments you typed or edited will be replaced.`, { okText: 'Rewrite all' }))) return;
                write(ids);
            };
        };
        bindTop();
        $$('[data-one]', body).forEach((b) => (b.onclick = async () => {
            const id = +b.dataset.one;
            if (byId.get(id).comment && byId.get(id).comment.source !== 'ai' && !(await confirmBox('Replace this comment with a new AI draft?', { okText: 'Replace' }))) return;
            write([id]);
        }));
    },

    css() {
        if (document.getElementById('aicCss')) return;
        const s = document.createElement('style');
        s.id = 'aicCss';
        s.textContent = `
        .aic-ai { display:flex; align-items:center; gap:.9rem; flex-wrap:wrap; }
        .aic-ai .grow { flex:1; min-width:220px; } .aic-ai .grow b { display:block; } .aic-ai .grow small { color:var(--ink-3,#7b8794); }
        .aic-ai .btn svg, [data-one] svg { vertical-align:-3px; }
        .aic-badge { display:inline-flex; align-items:center; gap:.3rem; padding:.45rem .7rem; border-radius:10px; font-weight:800; color:#fff; background:linear-gradient(135deg,#6a4ce2,#257de0); }
        .aic-prog { padding:0 1.25rem 1rem; } .aic-prog.hidden { display:none; }
        .aic-prog-t { font-size:.85rem; font-weight:600; margin-bottom:.4rem; }
        .aic-prog-b { height:6px; border-radius:6px; background:var(--muted-bg,#eef1f3); overflow:hidden; }
        .aic-prog-b i { display:block; height:100%; width:0; background:linear-gradient(90deg,#6a4ce2,#257de0); transition:width .3s; }
        .aic-table td { vertical-align:top; }
        .aic-facts { font-size:.78rem; color:var(--ink-3,#7b8794); margin-top:.15rem; }
        .aic-st { margin-top:.35rem; }
        .aic-chip { display:inline-block; font-size:.7rem; font-weight:700; padding:.1rem .5rem; border-radius:20px; background:var(--muted-bg,#eef1f3); color:var(--ink-3,#7b8794); }
        .aic-chip.ai { background:#f1ecfe; color:#6a4ce2; } .aic-chip.ok { background:#e6f6ea; color:#138a2b; } .aic-chip.bad { background:#fde9e7; color:#b42318; }
        .aic-text { width:100%; min-height:64px; resize:vertical; font:inherit; font-size:.88rem; line-height:1.45; padding:.5rem .6rem; border:1px solid var(--line,#e3e8ec); border-radius:8px; }
        .aic-text:focus { outline:2px solid var(--brand); outline-offset:-1px; }
        .aic-busy { background:linear-gradient(90deg,#f6f4fe 25%,#ece7fd 50%,#f6f4fe 75%); background-size:200% 100%; animation:aicShim 1.1s linear infinite; }
        @keyframes aicShim { to { background-position:-200% 0; } }`;
        document.head.appendChild(s);
    },
};
