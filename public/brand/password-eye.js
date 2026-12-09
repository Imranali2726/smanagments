/*
 * Show / hide password: adds an eye button to every password field on the page,
 * including fields added later (forms in pop-ups). Used by the admin panel and the portal.
 */
(function () {
    if (window.PasswordEye) return;

    const EYE = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>';
    const EYE_OFF = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 19c-6.5 0-10-7-10-7a18.5 18.5 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c6.5 0 10 7 10 7a18.5 18.5 0 0 1-2.16 3.19"/><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/><path d="M1 1l22 22"/></svg>';

    const css = document.createElement('style');
    css.textContent = `
.pw-wrap{position:relative;display:block}
.pw-wrap>input{padding-right:2.75rem!important;width:100%}
.pw-eye{position:absolute;right:.35rem;top:50%;transform:translateY(-50%);display:flex;align-items:center;justify-content:center;
  width:2.1rem;height:2.1rem;border:0;border-radius:.5rem;background:transparent;color:#6b7280;cursor:pointer;padding:0}
.pw-eye:hover{background:rgba(0,0,0,.05);color:#111827}
.pw-eye:focus-visible{outline:2px solid #6366f1;outline-offset:1px}`;
    document.head.appendChild(css);

    function add(input) {
        if (input.dataset.pwEye || input.type !== 'password') return;
        input.dataset.pwEye = '1';
        const wrap = document.createElement('span');
        wrap.className = 'pw-wrap';
        input.parentNode.insertBefore(wrap, input);
        wrap.appendChild(input);
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'pw-eye';
        btn.tabIndex = -1;
        const set = (show) => {
            input.type = show ? 'text' : 'password';
            btn.innerHTML = show ? EYE_OFF : EYE;
            btn.title = show ? 'Hide password' : 'Show password';
            btn.setAttribute('aria-label', btn.title);
        };
        set(false);
        // keep the cursor in the field when the eye is pressed
        btn.addEventListener('mousedown', (e) => e.preventDefault());
        btn.addEventListener('click', () => set(input.type === 'password'));
        wrap.appendChild(btn);
        // hide again when the form is sent
        input.form && input.form.addEventListener('submit', () => set(false));
    }

    function scan(root) {
        (root.querySelectorAll ? root.querySelectorAll('input[type=password]') : []).forEach(add);
        if (root.tagName === 'INPUT') add(root);
    }

    const start = () => {
        scan(document);
        new MutationObserver((list) => list.forEach((m) => m.addedNodes.forEach((n) => n.nodeType === 1 && scan(n))))
            .observe(document.body, { childList: true, subtree: true });
    };
    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start) : start();

    window.PasswordEye = { scan };
})();
