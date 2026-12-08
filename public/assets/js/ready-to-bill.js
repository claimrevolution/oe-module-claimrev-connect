/**
 * Ready-to-bill panel for the encounter page and the fee sheet.
 * Talks to public/ready_to_bill.php. Must never break the host page:
 * every entry point is wrapped, and a missing hook just means no panel.
 *
 * The PHP side passes parameters on this script's own URL:
 *   encounter=N        the encounter this page shows (the session's); sent on
 *                      every request so the endpoint can refuse a mismatch
 *   mark_after_save=1  the fee sheet was just saved by "Save & mark ready"
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
(function () {
    'use strict';

    var script = document.currentScript;
    if (!script || !script.src || typeof URL !== 'function' || typeof fetch !== 'function') {
        return;
    }
    var scriptUrl = new URL(script.src, window.location.href);
    var endpoint = scriptUrl.pathname.replace(/assets\/js\/ready-to-bill\.js$/, 'ready_to_bill.php');
    var params = scriptUrl.searchParams;
    var markAfterSave = params.get('mark_after_save') === '1';

    // Fee sheet page elements, kept in one place.
    var SELECTORS = {
        form: '#fee_sheet_form',
        saveStay: "button[name='bn_save_stay']"
    };
    var MARK_FIELD = 'claimrev_mark_ready';
    var UNAVAILABLE = 'Ready to bill is unavailable — reload the page';
    var RESEND_CONFIRM = 'This claim was already sent. Mark it ready to send again?';
    var BADGE = {
        ready: 'badge-success', sent: 'badge-info', forwarded: 'badge-info',
        changed: 'badge-warning', skipped: 'badge-warning', generating: 'badge-warning',
        error: 'badge-danger', rejected: 'badge-danger', not_marked: 'badge-secondary'
    };

    function log(msg, e) {
        if (window.console) { console.info('ClaimRev Ready to bill: ' + msg, e || ''); }
    }

    function findHost() {
        var host = document.getElementById('claimrev-ready-to-bill');
        if (host) {
            return { el: host, encounter: host.getAttribute('data-encounter') || params.get('encounter'), form: null, saveStay: null };
        }
        // Fee sheet: the "Save Current" button saves and reloads the same page.
        var form = document.querySelector(SELECTORS.form);
        var saveStay = form ? form.querySelector(SELECTORS.saveStay) : null;
        if (!saveStay || !saveStay.parentNode) {
            log('fee sheet Save Current button not found; panel not shown');
            return null;
        }
        host = document.createElement('span');
        host.id = 'claimrev-ready-to-bill';
        host.className = 'ml-2';
        saveStay.parentNode.appendChild(host);
        return { el: host, encounter: params.get('encounter'), form: form, saveStay: saveStay };
    }

    // Resolves to the parsed JSON body (any HTTP status); rejects on a network
    // error or a reply that isn't JSON.
    function request(ctx, body) {
        var opts = { credentials: 'same-origin' };
        var url = endpoint + '?encounter=' + encodeURIComponent(ctx.encounter);
        if (body) {
            opts.method = 'POST';
            body.encounter = ctx.encounter;
            opts.body = new URLSearchParams(body);
        }
        return fetch(url, opts).then(function (r) {
            return r.json().then(function (data) {
                if (!data || typeof data !== 'object') { throw new Error('not JSON'); }
                data.httpStatus = r.status;
                return data;
            });
        });
    }

    function setBusy(ctx, busy) {
        var buttons = ctx.el.querySelectorAll('button');
        for (var i = 0; i < buttons.length; i++) { buttons[i].disabled = busy; }
    }

    function showError(ctx, message) {
        var old = ctx.el.querySelector('.claimrev-ready-error');
        if (old) { old.parentNode.removeChild(old); }
        var span = document.createElement('span');
        span.className = 'claimrev-ready-error text-danger small ml-1';
        span.textContent = message || UNAVAILABLE;
        ctx.el.appendChild(span);
    }

    function button(ctx, label, cls, onClick) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-sm ' + cls + ' mr-1';
        b.textContent = label;
        b.addEventListener('click', function () {
            try { onClick(); } catch (e) { log('click failed', e); setBusy(ctx, false); }
        });
        return b;
    }

    function act(ctx, state, action) {
        setBusy(ctx, true);
        request(ctx, { action: action, csrf_token: state.csrf })
            .then(function (next) {
                if (next.success) {
                    render(ctx, next);
                } else {
                    setBusy(ctx, false);
                    showError(ctx, next.message);
                }
            })
            .catch(function (e) {
                log('request failed', e);
                setBusy(ctx, false);
                showError(ctx, UNAVAILABLE);
            });
    }

    function saveAndMark(ctx) {
        var form = ctx.form;
        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = MARK_FIELD;
        input.value = String(ctx.encounter);
        form.appendChild(input);
        try {
            // Runs the fee sheet's own validate(); if it blocks, nothing is posted.
            ctx.saveStay.click();
        } finally {
            // The form data set is built synchronously during click(), so the
            // field is already captured if a submit happened. Remove it so a
            // later plain save (after a blocked one) can't mark.
            if (input.parentNode) { input.parentNode.removeChild(input); }
        }
    }

    function render(ctx, state) {
        var el = ctx.el;
        el.textContent = '';
        var badge = document.createElement('span');
        badge.className = 'badge ' + (BADGE[state.status] || 'badge-secondary') + ' mr-2';
        badge.textContent = state.label;
        el.appendChild(badge);
        if (!state.canEdit || state.status === 'generating') {
            return;
        }
        if (state.status === 'ready') {
            el.appendChild(button(ctx, state.labels.clear, 'btn-secondary', function () { act(ctx, state, 'clear'); }));
            return;
        }
        var alreadySent = state.status === 'sent' || state.status === 'forwarded';
        el.appendChild(button(ctx, state.labels.mark, 'btn-success', function () {
            if (alreadySent && !window.confirm(RESEND_CONFIRM)) { return; }
            act(ctx, state, 'mark');
        }));
        if (ctx.saveStay && ctx.form) {
            el.appendChild(button(ctx, state.labels.saveAndMark, 'btn-success', function () {
                if (alreadySent && !window.confirm(RESEND_CONFIRM)) { return; }
                saveAndMark(ctx);
            }));
        }
    }

    function start() {
        var ctx = findHost();
        if (!ctx) {
            return;
        }
        if (!ctx.encounter) {
            log('no encounter given; panel not shown');
            return;
        }
        request(ctx, null).then(function (state) {
            if (!state.success) {
                if (state.httpStatus !== 403) { showError(ctx, state.message); }
                return;
            }
            // "Save & mark ready": the fee sheet has just been saved, so the
            // fingerprint is taken from the saved lines. The PHP side only sets
            // the flag when core actually ran the save.
            if (markAfterSave && ctx.saveStay && state.canEdit && state.status !== 'generating' && String(state.encounter) === String(ctx.encounter)) {
                render(ctx, state);
                act(ctx, state, 'mark');
                return;
            }
            render(ctx, state);
        }).catch(function (e) {
            log('request failed', e);
            showError(ctx, UNAVAILABLE);
        });
    }

    try {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function () {
                try { start(); } catch (e) { log('start failed', e); }
            });
        } else {
            start();
        }
    } catch (e) {
        log('start failed', e);
    }
})();
