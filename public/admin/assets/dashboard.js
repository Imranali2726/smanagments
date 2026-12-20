/* ===========================================================
   AAS School Manager — school dashboard
   KPI tiles, attendance & fee charts, classes today, alerts,
   action center, teacher activity. Plain SVG, no chart library.
   Each block shows only if this user can open its page
   (role + modules switched on for the school).
   =========================================================== */
Object.assign(ICONS, {
    goTo: '<path d="M7 17 17 7M8 7h9v9"/>',
    megaphone: '<path d="M3 11v2a1 1 0 0 0 1 1h2l5 4V6L6 10H4a1 1 0 0 0-1 1Z"/><path d="M15.5 8.5a5 5 0 0 1 0 7M18.5 5.5a9 9 0 0 1 0 13"/>',
});

const Dash = {
    has: (path) => Router.routes.some((r) => r.pattern === path),
    C: { present: '#0aac23', late: '#f2a600', absent: '#dc3c3d', leave: '#9aa3b2', blue: '#257de0' },

    compact(v) {
        const n = Number(v || 0), a = Math.abs(n);
        if (a >= 1e7) return (n / 1e6).toFixed(a >= 1e8 ? 0 : 1).replace(/\.0$/, '') + 'M';
        if (a >= 1e6) return (n / 1e6).toFixed(1).replace(/\.0$/, '') + 'M';
        if (a >= 1e3) return (n / 1e3).toFixed(a >= 1e5 ? 0 : 1).replace(/\.0$/, '') + 'k';
        return String(Math.round(n));
    },
    /** Rounded ticks for a 0..max axis. */
    ticks(max, n = 4) {
        if (max <= 0) return [0, 1];
        const raw = max / n, mag = 10 ** Math.floor(Math.log10(raw));
        const step = [1, 2, 2.5, 5, 10].map((m) => m * mag).find((s) => s >= raw);
        const out = [];
        for (let v = 0; v <= max + step * 0.001; v += step) out.push(+v.toFixed(6));
        if (out[out.length - 1] < max) out.push(out[out.length - 1] + step);
        return out;
    },

    /* ---------- tooltip (one for the page) ---------- */
    tip(el) {
        let t = $('#dzTip');
        if (!t) { t = document.createElement('div'); t.id = 'dzTip'; t.className = 'dz-tip'; document.body.appendChild(t); }
        const show = (e) => {
            const target = e.target.closest('[data-tip]');
            if (!target || !el.contains(target)) { t.classList.remove('on'); return; }
            t.innerHTML = target.dataset.tip;
            const r = e.clientX !== undefined && e.type !== 'focusin' ? { x: e.clientX, y: e.clientY } : (() => { const b = target.getBoundingClientRect(); return { x: b.left + b.width / 2, y: b.top }; })();
            const w = t.offsetWidth, h = t.offsetHeight;
            let x = r.x + 14, y = r.y - h - 10;
            if (x + w > innerWidth - 8) x = r.x - w - 14;
            if (y < 8) y = r.y + 16;
            t.style.left = x + 'px'; t.style.top = y + 'px';
            t.classList.add('on');
        };
        el.addEventListener('pointermove', show);
        el.addEventListener('focusin', show);
        el.addEventListener('pointerleave', () => t.classList.remove('on'));
        el.addEventListener('focusout', () => t.classList.remove('on'));
    },
    tipHtml(head, rows) {
        return esc(`<div class="h">${esc(head)}</div>${rows.map(([color, label, value]) => `<div class="r"><i style="background:${color}"></i>${esc(label)}<b>${esc(value)}</b></div>`).join('')}`);
    },

    /* ---------- small charts ---------- */
    spark(values, color = '#6a4ce2', w = 84, h = 34) {
        if (!values.length || values.every((v) => !v)) return '';
        const max = Math.max(...values, 1), step = w / Math.max(values.length - 1, 1);
        const pts = values.map((v, i) => [i * step, h - 3 - (v / max) * (h - 8)]);
        const line = pts.map((p, i) => (i ? 'L' : 'M') + p[0].toFixed(1) + ' ' + p[1].toFixed(1)).join(' ');
        const id = 'g' + Math.random().toString(36).slice(2, 8);
        return `<svg width="${w}" height="${h}" viewBox="0 0 ${w} ${h}" aria-hidden="true" style="flex:none">
            <defs><linearGradient id="${id}" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="${color}" stop-opacity=".28"/><stop offset="1" stop-color="${color}" stop-opacity="0"/></linearGradient></defs>
            <path d="${line} L${w} ${h} L0 ${h} Z" fill="url(#${id})"/><path d="${line}" fill="none" stroke="${color}" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/></svg>`;
    },
    ring(pct, color, size = 40) {
        const r = size / 2 - 4, c = 2 * Math.PI * r, p = Math.max(0, Math.min(100, Number(pct) || 0));
        return `<svg class="dz-ring" width="${size}" height="${size}" viewBox="0 0 ${size} ${size}" aria-hidden="true" style="flex:none">
            <circle cx="${size / 2}" cy="${size / 2}" r="${r}" fill="none" stroke="#eef1f3" stroke-width="5"/>
            <circle cx="${size / 2}" cy="${size / 2}" r="${r}" fill="none" stroke="${color}" stroke-width="5" stroke-linecap="round"
                stroke-dasharray="${(c * p / 100).toFixed(1)} ${c.toFixed(1)}" transform="rotate(-90 ${size / 2} ${size / 2})"/></svg>`;
    },

    /** Vertical bars (stacked when several keys). Each bar is one focusable group with its own tooltip. */
    bars({ items, keys, colors, labels, label, money = false, height = 200, width = 360 }) {
        const W = Math.max(260, Math.round(width)), H = height, L = money ? 40 : 30, R = 4, T = 10, B = 24;
        const totals = items.map((it) => keys.reduce((s, k) => s + Number(it[k] || 0), 0));
        const max = Math.max(...totals, 0);
        if (!max) return '';
        const ticks = this.ticks(max), top = ticks[ticks.length - 1];
        const y = (v) => T + (H - T - B) * (1 - v / top);
        const slot = (W - L - R) / items.length, bw = Math.min(34, slot * 0.58);
        const fmtV = (v) => (money ? fmt.money(v) : String(v));
        let out = ticks.map((t) => `<line class="grid" x1="${L}" x2="${W - R}" y1="${y(t)}" y2="${y(t)}"/><text x="${L - 6}" y="${y(t) + 3.5}" text-anchor="end">${money ? this.compact(t) : t}</text>`).join('');
        items.forEach((it, i) => {
            const x = L + slot * i + (slot - bw) / 2, total = totals[i];
            const id = 'c' + Math.random().toString(36).slice(2, 8);
            let acc = 0, segs = '';
            keys.forEach((k, ki) => {
                const v = Number(it[k] || 0); if (!v) return;
                const y1 = y(acc + v), y0 = y(acc); acc += v;
                // 2px surface gap between stacked segments
                const gap = acc < total ? 1 : 0, gapB = ki > 0 && acc - v > 0 ? 1 : 0;
                segs += `<rect class="seg" x="${x}" y="${y1 + gap}" width="${bw}" height="${Math.max(0, y0 - y1 - gap - gapB)}" fill="${colors[ki]}"/>`;
            });
            const tip = this.tipHtml(label(it), keys.map((k, ki) => [colors[ki], labels[ki], fmtV(Number(it[k] || 0))]).filter((r, ri) => keys.length === 1 || Number(items[i][keys[ri]] || 0)));
            out += `<g class="bar-g" tabindex="0" data-tip="${tip}" aria-label="${esc(label(it))}">
                <clipPath id="${id}"><path d="${Dash.topRounded(x, y(total), bw, y(0), 4)}"/></clipPath>
                <g clip-path="url(#${id})">${segs}</g>
                <rect class="hit" x="${L + slot * i}" y="${T}" width="${slot}" height="${H - T - B}"/>
                <text x="${x + bw / 2}" y="${H - 7}" text-anchor="middle">${esc(it._x)}</text></g>`;
        });
        return `<svg class="dz-svg" width="${W}" height="${H}" viewBox="0 0 ${W} ${H}" role="img" aria-label="Chart">${out}</svg>`;
    },

    /** Bar outline: rounded data-end on top, square on the baseline. */
    topRounded(x, yt, w, yb, r) {
        r = Math.min(r, w / 2, Math.max(0, yb - yt));
        return `M${x} ${yb}V${yt + r}Q${x} ${yt} ${x + r} ${yt}H${x + w - r}Q${x + w} ${yt} ${x + w} ${yt + r}V${yb}Z`;
    },

    card(title, sub, link, body, cls = '') {
        return `<div class="card dz-card ${cls}"><div class="card-head"><div><h2>${esc(title)}</h2>${sub ? `<small>${esc(sub)}</small>` : ''}</div>${link && Dash.has(link[0]) ? `<a href="#${link[0]}">${esc(link[1])}</a>` : ''}</div><div class="body">${body}</div></div>`;
    },

    /* ---------- the page ---------- */
    async render(view) {
        const d = await API.get('/dashboard');
        const has = Dash.has, C = Dash.C;
        const c = d.counts || {}, a = d.attendance_today || {}, f = d.finance || {}, p = d.pending || {}, st = d.staff_today || {};
        Layout.setCount('adm', p.admission_applications || 0);
        Layout.setCount('leave', p.leave_requests || 0);
        const role = App.user.role;
        const academic = has('/attendance') || has('/students');
        const finance = has('/fees');
        const hour = new Date().getHours();
        const greet = hour < 12 ? 'Good morning' : hour < 17 ? 'Good afternoon' : 'Good evening';
        const sections = d.sections_today || [];
        const notMarked = sections.filter((s) => !s.marked);
        const low = sections.filter((s) => s.marked && s.percentage !== null && s.percentage < 75);

        /* ---- KPI tiles ---- */
        const kpi = (href, tone, ico, title, val, sub, side = '', extra = '') => {
            const tag = href && has(href.split('?')[0]) ? `a href="#${href}"` : 'div';
            return `<${tag} class="card dz-kpi"><div class="top"><span class="i ${tone}">${icon(ico)}</span>${esc(title)}</div>${tag !== 'div' ? `<span class="go">${icon('goTo')}</span>` : ''}
                <div class="row"><div class="val">${val}</div>${side}</div><div class="sub">${sub}</div>${extra}</${tag.split(' ')[0]}>`;
        };
        const pendingTotal = [has('/admissions') && p.admission_applications, has('/leaves') && p.leave_requests, has('/online-payments') && p.online_payments, has('/complaints') && p.complaints, has('/enquiries') && p.enquiries_follow_up]
            .reduce((s, v) => s + (Number(v) || 0), 0);
        const collectPct = f.billed_this_month ? Math.min(100, Math.round((f.collected_this_month / f.billed_this_month) * 100)) : null;
        const attColor = a.percentage === null || a.percentage === undefined ? '#c4cbd4' : a.percentage >= 90 ? C.present : a.percentage >= 75 ? C.late : C.absent;
        const tiles = [];
        if (academic) {
            tiles.push(kpi('/students', 't-violet', 'users', 'Students', `${c.students ?? 0}`, `${c.male_students ?? 0} boys · ${c.female_students ?? 0} girls${c.new_admissions_this_month ? ` · <b>+${c.new_admissions_this_month}</b> this month` : ''}`,
                Dash.spark((d.admissions_monthly || []).map((x) => x.value))));
            tiles.push(kpi('/attendance', 't-ok', 'check', 'Attendance today', a.marked ? `${fmt.num(a.percentage)}%` : '—',
                a.marked ? `${a.present + (a.late || 0)} present · ${a.absent} absent` : 'Not marked yet', Dash.ring(a.percentage || 0, attColor),
                sections.length ? `<div class="sub">${sections.length - notMarked.length} of ${sections.length} classes marked</div>` : ''));
            tiles.push(kpi('/staff-attendance', 't-info', 'user', 'Staff today', st.marked ? `${st.present}<small> / ${st.total}</small>` : `${st.total ?? c.teachers ?? 0}`,
                st.marked ? `${st.absent} absent · ${st.leave} on leave` : 'Staff attendance not marked', st.marked ? Dash.ring(st.total ? (st.present / st.total) * 100 : 0, C.blue) : ''));
        }
        if (finance) {
            tiles.push(kpi('/fees', 't-brand', 'wallet', 'Fee collected', Dash.compact(f.collected_this_month), collectPct === null ? 'This month' : `This month · ${collectPct}% of ${Dash.compact(f.billed_this_month)} billed`,
                Dash.spark((d.fee_daily || []).map((x) => x.value), '#257de0'), collectPct === null ? '' : `<div class="bar"><i style="width:${collectPct}%"></i></div>`));
            tiles.push(kpi(has('/defaulters') ? '/defaulters' : '/fees?status=outstanding', 't-bad', 'alert', 'Outstanding dues', Dash.compact(f.outstanding_dues), `${f.defaulter_students ?? 0} students with dues`, '', '<div class="sub">' + esc(fmt.money(f.outstanding_dues)) + '</div>'));
        }
        tiles.push(kpi(null, 't-warn', 'inbox', 'Pending approvals', String(pendingTotal), pendingTotal ? 'Waiting for your action' : 'All clear'));

        /* ---- charts ---- */
        const week = (d.attendance_week || []).map((x) => ({ ...x, _x: x.label }));
        const weekSpec = { items: week, keys: ['present', 'late', 'leave', 'absent'], colors: [C.present, C.late, C.leave, C.absent], labels: ['Present', 'Late', 'Leave', 'Absent'], label: (it) => fmt.date(it.date) };
        const weekChart = week.some((x) => x.present + x.late + x.leave + x.absent) ? '<div data-chart="week"></div>' : '';
        const legend = (pairs) => `<div class="dz-legend">${pairs.map(([col, l]) => `<span><i style="background:${col}"></i>${esc(l)}</span>`).join('')}</div>`;
        const months = (d.monthly_chart || []).map((x) => ({ ...x, _x: String(x.label).split(' ')[0] }));
        const feeSpec = { items: months, keys: ['fee_collected'], colors: [C.blue], labels: ['Fee collected'], label: (it) => it.label, money: true };
        const feeChart = months.some((x) => Number(x.fee_collected)) ? '<div data-chart="fee"></div>' : '';

        /* ---- classes today ---- */
        const classRows = sections.map((s) => {
            const pct = s.percentage, col = pct === null ? '#c4cbd4' : pct < 75 ? C.absent : pct < 90 ? C.late : C.present;
            const tip = Dash.tipHtml(s.name, s.marked ? [[C.present, 'Present', s.present], [C.absent, 'Absent / leave', s.marked - s.present], ['#9aa3b2', 'Strength', s.students]] : [['#9aa3b2', 'Strength', s.students], ['#9aa3b2', 'Attendance', 'Not marked']]);
            return `<div class="dz-crow" tabindex="0" data-tip="${tip}"><div class="n">${esc(s.name)}<small>${s.students} students${s.class_teacher ? ' · ' + esc(s.class_teacher) : ''}</small></div>
                <div class="track"><i style="width:${s.marked ? pct : 0}%;background:${col}"></i></div>
                <div class="v ${s.marked ? '' : 'muted'}">${s.marked ? pct + '%' : 'Not marked'}</div></div>`;
        }).join('');

        /* ---- alerts ---- */
        const alerts = [];
        const al = (href, tone, ico, title, sub) => has(href.split('?')[0]) && alerts.push(`<li><a href="#${href}"><span class="ic ${tone}">${icon(ico)}</span><div><b>${esc(title)}</b><small>${esc(sub)}</small></div></a></li>`);
        if (notMarked.length && new Date().getDay() !== 0) al('/attendance', 't-warn', 'clock', `${notMarked.length} class${notMarked.length > 1 ? 'es' : ''} not marked today`, notMarked.slice(0, 4).map((s) => s.name).join(', ') + (notMarked.length > 4 ? '…' : ''));
        low.forEach((s) => al('/attendance', 't-bad', 'alert', `Low attendance: ${s.name}`, `${s.percentage}% present today (${s.marked - s.present} absent)`));
        if (st.total && !st.marked && new Date().getDay() !== 0) al('/staff-attendance', 't-warn', 'user', 'Staff attendance not marked', `${st.total} staff members`);
        if (finance && f.defaulter_students) al(has('/defaulters') ? '/defaulters' : '/fees?status=outstanding', 't-bad', 'wallet', `${f.defaulter_students} students have unpaid fees`, `${fmt.money(f.outstanding_dues)} outstanding`);
        if (finance && collectPct !== null && collectPct < 50 && new Date().getDate() > 15) al('/fees', 't-warn', 'chart', `Only ${collectPct}% of this month's fee collected`, `${fmt.money(f.billed_this_month - f.collected_this_month)} still to collect`);
        if (p.low_stock_items) al('/store', 't-warn', 'box', `${p.low_stock_items} store items low on stock`, 'At or below the re-order level');
        if (d.library_overdue) al('/library-issues', 't-warn', 'book', `${d.library_overdue} library books overdue`, 'Past their return date');
        const soon = (d.exams_upcoming || []).filter((e) => (new Date(e.exam_date) - new Date(fmt.today())) / 864e5 <= 3);
        if (soon.length) al('/exam-schedule', 't-info', 'calendar', `${soon.length} paper${soon.length > 1 ? 's' : ''} in the next 3 days`, soon.slice(0, 3).map((e) => `${e.school_class?.name || ''} ${e.subject?.name || ''}`).join(', '));

        /* ---- action center ---- */
        const pend = [['/admissions', 'Online admission applications', p.admission_applications], ['/leaves', 'Leave requests', p.leave_requests], ['/online-payments', 'Online payments to verify', p.online_payments],
            ['/enquiries', 'Admission enquiries to follow up', p.enquiries_follow_up], ['/complaints', 'Open complaints', p.complaints]].filter(([h]) => has(h));
        const acts = [['/notices', 'megaphone', 'Send notice'], ['/sms', 'send', 'SMS / WhatsApp'], ['/reports', 'report', 'Reports'], ['/fees', 'wallet', 'Collect fee'], ['/messages', 'chat', 'Messages']].filter(([h]) => has(h)).slice(0, 3);

        /* ---- teachers ---- */
        const teachers = d.teachers || [];
        const tRows = teachers.map((t) => `<tr><td><b>${esc(t.name)}</b><small>${esc(t.designation || '')}</small></td>
            <td><span class="dz-pill ${esc(t.today || '')}">${t.today ? fmt.cap(t.today) : 'Not marked'}</span></td>
            <td class="num">${t.attendance_sections_today ? `${t.attendance_sections_today}` : '<small>—</small>'}</td>
            <td class="num">${t.homework_week || '<small>—</small>'}</td></tr>`).join('');

        /* ---- layout ---- */
        const row2 = [];
        if (has('/attendance')) row2.push(Dash.card('Attendance this week', 'Students · present, late, leave and absent', ['/attendance', 'Mark attendance'],
            weekChart ? weekChart + legend([[C.present, 'Present'], [C.late, 'Late'], [C.leave, 'Leave'], [C.absent, 'Absent']]) : '<div class="dz-empty">No attendance marked in the last 7 school days.</div>'));
        if (finance) row2.push(Dash.card('Fee collection', 'Last 12 months', ['/fees', 'View invoices'], feeChart || '<div class="dz-empty">No fee payments yet.</div>'));
        row2.push(Dash.card('Action center', 'Pending approvals · one click', null,
            `${acts.length ? `<div class="dz-actions">${acts.map(([h, i, l]) => `<a href="#${h}">${icon(i)}${esc(l)}</a>`).join('')}</div>` : ''}
            ${pend.length ? `<ul class="dz-pend">${pend.map(([h, l, n]) => `<li><div class="grow"><a href="#${h}">${esc(l)}</a></div><span class="cnt ${n ? 'on' : ''}">${n || 0}</span></li>`).join('')}</ul>` : '<div class="dz-empty">Nothing waiting.</div>'}`));

        const row3 = [];
        if (has('/attendance') && sections.length) row3.push(Dash.card('Classes today', 'Attendance by class & section', ['/classes', 'All classes'], `<div class="dz-rows dz-scroll">${classRows}</div>`));
        row3.push(Dash.card('Alerts', 'Things that need a look', null, alerts.length ? `<ul class="dz-alerts dz-scroll">${alerts.join('')}</ul>` : `<div class="dz-ok">${icon('check')} All good — nothing needs attention right now.</div>`));
        if (has('/teachers') && teachers.length) row3.push(Dash.card('Teacher activity', 'Today · classes marked · homework (HW) this week', ['/staff-activity', 'Staff tracking'],
            `<div class="dz-scroll"><table class="dz-table"><thead><tr><th>Teacher</th><th style="width:86px">Today</th><th class="num" style="width:52px" title="Classes whose attendance this teacher marked today">Classes</th><th class="num" style="width:42px" title="Homework given this week">HW</th></tr></thead><tbody>${tRows}</tbody></table></div>`));

        const row4 = [];
        if (has('/exam-schedule') || has('/events')) row4.push(Dash.card('Coming up', 'Papers and calendar events', [has('/events') ? '/events' : '/exam-schedule', 'Calendar'], `<ul class="dz-list" id="dzUp">${loadingHtml()}</ul>`));
        if (finance) row4.push(Dash.card('Recent fee payments', '', ['/fees', 'All invoices'], (d.recent_payments || []).length ? `<ul class="dz-list">${d.recent_payments.slice(0, 6).map((x) => {
            const s = x.invoice?.student;
            return `<li><span class="i dz-date" style="background:#e6f6ea;color:#138a2b"><b>${new Date(x.paid_on).getDate() || ''}</b><span>${fmt.parse(x.paid_on)?.toLocaleDateString('en-GB', { month: 'short' }) || ''}</span></span><div class="grow"><b>${esc(s ? `${s.first_name} ${s.last_name || ''}` : 'Payment')}</b><small>${esc(x.receipt_no || '')} · ${esc(fmt.cap(x.method || ''))}</small></div><b>${fmt.money(x.amount)}</b></li>`;
        }).join('')}</ul>` : '<div class="dz-empty">No payments yet.</div>'));
        if (academic) row4.push(Dash.card('Birthdays this week', '', null, `<ul class="dz-list" id="dzBd">${loadingHtml()}</ul>`));

        const quick = [['/attendance', 'check', 'Attendance', 'btn amber'], ['/fees?status=outstanding', 'wallet', 'Collect fee', 'btn'], ['/students', 'plus', 'Students', 'btn secondary']].filter(([h]) => has(h.split('?')[0]));
        view.innerHTML = `<div class="dz">
            <div class="dz-head"><div><div class="eyebrow">${esc(App.school.name || 'School')}</div><h2>${greet}, ${esc(App.user.name.replace(/^(mr|mrs|ms|miss|dr|prof|sir|madam)\.?\s+/i, '').split(' ')[0])}</h2>
                <p>${new Date().toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}${role !== 'admin' ? ' · ' + esc(ROLE_LABEL[role] || fmt.cap(role)) : ''}</p></div>
                <div class="actions">${quick.map(([h, i, l, cls]) => `<a class="${cls}" href="#${h}">${icon(i)} ${esc(l)}</a>`).join('')}</div></div>
            <div class="dz-kpis">${tiles.join('')}</div>
            <div class="dz-grid">${row2.join('')}</div>
            ${row3.length ? `<div class="dz-grid">${row3.join('')}</div>` : ''}
            ${row4.length ? `<div class="dz-grid">${row4.join('')}</div>` : ''}
        </div>`;
        Dash.tip(view);
        const specs = { week: weekSpec, fee: feeSpec };
        const draw = () => $$('[data-chart]', view).forEach((el) => { const w = el.clientWidth; if (w && el.dataset.w != w) { el.dataset.w = w; el.innerHTML = Dash.bars({ ...specs[el.dataset.chart], width: w }); } });
        draw();
        if (window.ResizeObserver) { const ro = new ResizeObserver(() => { if (!view.isConnected) return ro.disconnect(); draw(); }); ro.observe(view); }

        /* ---- late loaders: upcoming & birthdays ---- */
        const up = $('#dzUp', view);
        if (up) {
            const exams = (has('/exam-schedule') ? d.exams_upcoming || [] : []).map((e) => ({ date: e.exam_date, title: `${e.subject?.name || 'Paper'} · ${e.school_class?.name || ''}`, sub: `${e.exam?.name || 'Exam'}${e.start_time ? ' · ' + String(e.start_time).slice(0, 5) : ''}` }));
            const events = has('/events') ? await API.get('/events/feed', { from: fmt.today() }).then((r) => r.data.filter((e) => (e.end_date || e.start_date) >= fmt.today())
                .map((e) => ({ date: e.start_date, title: e.title, sub: fmt.cap(e.type || 'Event') }))).catch(() => []) : [];
            const all = [...exams, ...events].sort((x, y) => String(x.date).localeCompare(String(y.date))).slice(0, 6);
            up.innerHTML = all.length ? all.map((x) => { const dt = fmt.parse(x.date); return `<li><span class="dz-date"><b>${dt ? dt.getDate() : ''}</b><span>${dt ? dt.toLocaleDateString('en-GB', { month: 'short' }) : ''}</span></span><div class="grow"><b>${esc(x.title)}</b><small>${esc(x.sub)}</small></div></li>`; }).join('')
                : '<li class="dz-empty" style="border:0;justify-content:center">Nothing in the next two weeks.</li>';
        }
        const bd = $('#dzBd', view);
        if (bd) {
            Promise.all([Lookups.students().catch(() => []), Lookups.teachers().catch(() => [])]).then(([sts, te]) => {
                const list = [...upcomingBirthdays(sts, (s) => s.date_of_birth).map((x) => ({ ...x, who: x.p.full_name, sub: `${x.p.school_class?.name || ''} – ${x.p.section?.name || ''}` })),
                    ...upcomingBirthdays(te.filter((t) => t.status === 'active'), (t) => t.date_of_birth).map((x) => ({ ...x, who: x.p.name, sub: x.p.designation || 'Staff' }))].sort((m, n) => m.inDays - n.inDays);
                bd.innerHTML = list.length ? list.slice(0, 6).map((x) => `<li><div class="avatar">${esc(initials(x.who))}</div><div class="grow"><b>${esc(x.who)}</b><small>${esc(x.sub)} · turns ${x.age}</small></div>${x.inDays === 0 ? badge('warn', 'Today') : badge('', x.inDays === 1 ? 'Tomorrow' : `In ${x.inDays} days`)}</li>`).join('')
                    : '<li class="dz-empty" style="border:0;justify-content:center">No birthdays this week.</li>';
            });
        }
    },
};

// The school's home page (admin, principal, accountant). Platform and group-owner pages keep their own.
Pages.dashboard = Dash.render;
{
    const r = Router.routes.find((x) => x.pattern === '/');
    if (r) r.render = Dash.render;
}
