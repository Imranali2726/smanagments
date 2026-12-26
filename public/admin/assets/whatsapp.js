/* ===========================================================
   School admin: the school's own WhatsApp account and the texts of
   the automatic messages. The token is saved encrypted on the server
   and never comes back to the browser.
   =========================================================== */
const Whatsapp = {
    PRESETS: {
        cloud: { label: 'Meta WhatsApp Cloud API (official)' },
        ultramsg: { label: 'UltraMsg', api_url: 'https://api.ultramsg.com/{instance_id}/messages/chat', options: { method: 'POST', body: 'form', auth: 'param', p_token: 'token', p_instance: '', p_sender: '', p_to: 'to', p_message: 'body' } },
        http: { label: 'Other provider (API URL)' },
    },

    /** How this school's WhatsApp messages go out when it has no account of its own. */
    common(c, own) {
        if (own || !c || !c.live) return '';
        const text = !c.enabled ? `<b>WhatsApp is not switched on for your school.</b> Connect your own account below (you pay your provider directly), or ask for the AAS common number: ${esc(c.contact)}.`
            : c.unlimited ? `Your WhatsApp messages go from the <b>AAS common number</b>. ${c.used} sent this month. To use your own number, connect it below.`
            : `Your WhatsApp messages go from the <b>AAS common number</b>: <b>${c.remaining}</b> of ${c.limit} left this month. ${c.remaining ? '' : 'Nothing more is sent until next month. '}To raise the limit: ${esc(c.contact)}. To use your own number, connect it below.`;
        return `<div class="alert ${!c.enabled || c.remaining === 0 ? 'warn' : 'info'} mb">${icon('chat')}<div>${text}</div></div>`;
    },

    async page(view) {
        const d = await API.get('/sms/whatsapp');
        const a = d.account, o = a.options;
        const preset = a.driver === 'cloud' ? 'cloud' : (a.api_url || '').includes('api.ultramsg.com') ? 'ultramsg' : 'http';
        const pick = (list, cur) => list.map(([v, t]) => `<option value="${esc(v)}" ${String(v) === String(cur) ? 'selected' : ''}>${esc(t)}</option>`).join('');
        const f = Services.f;
        const tested = a.last_test_at ? `Last test ${fmt.datetime(a.last_test_at)}: ${a.last_test_ok ? 'accepted' : 'failed'}.` : 'Not tested yet.';

        view.innerHTML = `<style>#waAcc .card-body, #waAcc .card-body > [data-for]:not(details), #waTpl [data-tpl] { display: grid; gap: .8rem; } #waAcc .form-row { align-items: start; } #waAcc .hidden, #waTpl .hidden { display: none !important; }</style>
        ${d.queue.background ? '' : `<div class="alert warn mb">${icon('alert')}<div>Background sending is off on this server, so pages wait while messages are sent. Large batches can be slow.</div></div>`}
        ${d.queue.late ? `<div class="alert warn mb">${icon('alert')}<div><b>${d.queue.late} message(s)</b> have been waiting for more than 15 minutes. Contact AAS School Manager: the background sender may not be running.</div></div>` : ''}
        ${this.common(d.common, a.live)}
        <form class="card form" id="waAcc" novalidate><div class="card-head"><h2>Your WhatsApp account</h2>${Services.dot(a.live, 'Connected', 'Not connected')}</div><div class="card-body">
            <p class="muted">Messages to parents go from this account, not from AAS School Manager, and do not use your SMS balance.</p>
            ${f('Provider', `<select id="waPreset">${pick(Object.entries(this.PRESETS).map(([k, p]) => [k, p.label]), preset)}</select>`)}
            <div data-for="http">${f('API URL *', inp('api_url', a.api_url, 'url', 'placeholder="https://provider.com/{instance_id}/send"'), 'Must start with https. {instance_id} is replaced with the ID below.')}</div>
            <div class="form-row">
                <div class="field"><span id="waIdLabel"></span>${inp('instance_id', a.instance_id, 'text', 'autocomplete="off"')}</div>
                ${f('Sender number', inp('sender', a.sender, 'tel', 'placeholder="03001234567"'), 'The WhatsApp number parents will see.')}
            </div>
            ${f('API token ' + (a.token_set ? badge('active', 'Saved') : '*'), `<input name="token" type="password" autocomplete="new-password" placeholder="${a.token_set ? 'Leave empty to keep the saved one' : ''}">`)}
            <div data-for="cloud">
                <div class="alert info mb">${icon('alert')}<div>Meta delivers free text only within 24 hours of the parent's last message. For automatic alerts, get templates approved in Meta and enter their names here or next to each message below.</div></div>
                <div class="form-row">${f('General template name', inp('template', o.template, 'text', 'placeholder="optional"'), 'Approved template with one variable {{1}}, used when a message has no template of its own.')}${f('Template language', inp('language', o.language))}</div>
                ${f('API version', inp('version', o.version))}
            </div>
            <details data-for="http" id="waAdv"><summary><b>Provider details</b> (match your provider's documentation)</summary>
                <div class="form-row mt">${f('Method', `<select name="method">${pick([['POST', 'POST'], ['GET', 'GET']], o.method)}</select>`)}${f('POST body', `<select name="body">${pick([['form', 'Form fields'], ['json', 'JSON']], o.body)}</select>`)}</div>
                <div class="form-row">${f('Send token as', `<select name="auth">${pick([['param', 'A field'], ['bearer', 'Authorization: Bearer header']], o.auth)}</select>`)}${f('Token field', inp('p_token', o.p_token))}</div>
                <div class="form-row">${f('Number field', inp('p_to', o.p_to))}${f('Message field', inp('p_message', o.p_message))}</div>
                <div class="form-row">${f('Instance ID field', inp('p_instance', o.p_instance, 'text', 'placeholder="empty = not sent"'))}${f('Sender field', inp('p_sender', o.p_sender, 'text', 'placeholder="empty = not sent"'))}</div>
                <div class="form-row">${f('Number format', `<select name="number_format">${pick([['92', '923001234567'], ['0', '03001234567'], ['+92', '+923001234567']], o.number_format)}</select>`)}${f('Success text', inp('success_text', o.success_text, 'text', 'placeholder="optional"'), 'If set, the reply must contain it to count as sent.')}</div>
                ${f('Extra fixed fields', `<textarea name="extra" rows="2" placeholder="one per line, e.g. type=text">${esc(o.extra)}</textarea>`, 'Do not put passwords here.')}
            </details>
            <div class="mt">${f('Send automatic messages by', sel('notification_channel', options(opt(['whatsapp', 'sms', 'both']), { selected: a.live ? d.notification_channel : 'whatsapp' })))}</div>
            <label class="check"><input type="checkbox" name="is_active" ${a.is_active || !a.token_set ? 'checked' : ''}> Use this account for our WhatsApp messages</label>
            <div class="flex mt" style="gap:.5rem;flex-wrap:wrap"><button class="btn" type="submit" data-busy="Saving…">${icon('check')} Save settings</button>
                <button class="btn secondary" type="button" id="waTest" ${a.token_set ? '' : 'disabled'}>${icon('send')} Send test message</button>
                ${a.token_set ? '<button class="btn ghost" type="button" id="waOff">Disconnect</button>' : ''}</div>
            <small class="muted">${a.token_set ? esc(tested) : 'Save first, then send a test message.'}</small>
        </div></form>

        <form class="card form mt" id="waTpl" novalidate><div class="card-head"><h2>Automatic messages</h2></div><div class="card-body">
            <p class="muted">Tick the messages you want parents to get and change the text. Click a placeholder to add it. Leave a text empty to go back to the default.</p>
            ${d.templates.map((t) => `<div class="mb" data-tpl="${t.event}">
                <label class="check"><input type="checkbox" data-on ${t.enabled ? 'checked' : ''}> <b>${esc(t.label)}</b></label>
                ${t.event === 'reminder' ? f('Days after the due date', `<input id="waDays" value="${esc(d.overdue_reminder_days)}" placeholder="1,7,15">`, 'Sent at 10:00 on these days. The "Send reminders" button on Fee Defaulters uses this text too.') : ''}
                <textarea data-body rows="3" maxlength="1000" aria-label="${esc(t.label)} text">${esc(t.body)}</textarea>
                <div class="chips mt-s">${t.placeholders.map((p) => `<button type="button" class="chip" data-ph="{${p}}">{${p}}</button>`).join(' ')}</div>
                <div data-for="cloud" class="mt-s">${f('Approved Meta template', `<input data-meta value="${esc(t.meta_template)}" placeholder="optional, e.g. student_absent">`, 'Its variables {{1}}, {{2}}… are filled with the placeholders in the order they appear in the text above.')}</div>
            </div>`).join('<hr>')}
            <button class="btn" type="submit" data-busy="Saving…">${icon('check')} Save messages</button>
        </div></form>`;

        const acc = $('#waAcc', view), tpl = $('#waTpl', view), presetSel = $('#waPreset', view);
        const driver = () => (presetSel.value === 'cloud' ? 'cloud' : 'http');
        const sync = () => {
            $$('[data-for]', view).forEach((el) => el.classList.toggle('hidden', el.dataset.for !== driver()));
            $('#waIdLabel', view).textContent = driver() === 'cloud' ? 'Phone number ID *' : 'Instance ID';
        };
        presetSel.onchange = () => {
            const p = this.PRESETS[presetSel.value];
            if (p.api_url) { acc.elements.api_url.value = p.api_url; Object.entries(p.options).forEach(([k, v]) => { acc.elements[k].value = v; }); }
            sync();
        };
        sync();

        const OPTS = ['method', 'body', 'auth', 'p_token', 'p_instance', 'p_sender', 'p_to', 'p_message', 'number_format', 'extra', 'success_text', 'template', 'language', 'version'];
        acc.onsubmit = (e) => { e.preventDefault(); busy($('button[type=submit]', acc), async () => {
            try {
                const v = formValues(acc);
                const r = await API.put('/sms/whatsapp', {
                    is_active: !!v.is_active, driver: driver(), api_url: v.api_url || null, instance_id: v.instance_id || null, token: v.token || null, sender: v.sender || null,
                    notification_channel: v.notification_channel, options: Object.fromEntries(OPTS.map((k) => [k, v[k] ?? ''])),
                });
                App.school.channel = v.notification_channel;
                toast(r.message); this.page(view);
            } catch (err) { showErrors(acc, err); }
        }); };
        const off = $('#waOff', view);
        if (off) off.onclick = async () => {
            if (!(await confirmBox('Disconnect this WhatsApp account? Its token is deleted and messages no longer go through it.', { okText: 'Disconnect', danger: true }))) return;
            try { toast((await API.del('/sms/whatsapp')).message); this.page(view); } catch (err) { toast(err.message, 'error'); }
        };
        $('#waTest', view).onclick = () => {
            const m = formModal({
                title: 'Send a test WhatsApp message', submitText: 'Send test',
                fields: `<p class="muted">Uses the saved settings. Save your changes first.</p>
                    ${f('Mobile number *', inp('to', '', 'tel', 'required placeholder="03001234567"'))}
                    ${f('Message', `<select name="event"><option value="">Short test message</option>${d.templates.map((t) => `<option value="${t.event}">${esc(t.label)} (sample values)</option>`).join('')}</select>`)}
                    <pre id="waRes" class="muted hidden" style="white-space:pre-wrap;max-height:160px;overflow:auto"></pre>`,
                onSubmit: async (v) => {
                    const out = $('#waRes', m.form); out.classList.remove('hidden');
                    try { const r = await API.post('/sms/whatsapp/test', clean(v)); toast(r.message, r.ok ? undefined : 'error'); out.textContent = `${r.message}\n${r.response || ''}`; }
                    catch (err) { out.textContent = err.message; toast(err.message, 'error'); }
                },
            });
        };
        $$('[data-ph]', tpl).forEach((b) => (b.onclick = () => {
            const t = $('[data-body]', b.closest('[data-tpl]'));
            t.setRangeText(b.dataset.ph, t.selectionStart, t.selectionEnd, 'end'); t.focus();
        }));
        tpl.onsubmit = (e) => { e.preventDefault(); busy($('button[type=submit]', tpl), async () => {
            try {
                const templates = $$('[data-tpl]', tpl).map((el) => ({ event: el.dataset.tpl, enabled: $('[data-on]', el).checked, body: $('[data-body]', el).value, meta_template: $('[data-meta]', el).value.trim() || null }));
                const r = await API.put('/sms/templates', { templates, overdue_reminder_days: $('#waDays', tpl).value });
                App.school.notify_absent = templates.find((t) => t.event === 'absent').enabled;
                toast(r.message); this.page(view);
            } catch (err) { toast(Object.values(err.errors || {}).flat()[0] || err.message, 'error'); }
        }); };
    },
};
{
    const i = NAV.findIndex((n) => n[0] === '/settings');
    NAV.splice(i + 1, 0, ['/whatsapp', 'WhatsApp & messages', 'chat']);
    Router.add('/whatsapp', 'WhatsApp & messages', (view) => Whatsapp.page(view));
}
