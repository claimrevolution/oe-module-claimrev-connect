/**
 * Ready-to-bill panel for the encounter page and the fee sheet.
 * Talks to public/ready_to_bill.php. Must never break the host page:
 * every entry point is wrapped, and a missing hook just means no panel.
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
    if (!script || !script.src) {
        return;
    }
    var endpoint = script.src.replace(/assets\/js\/ready-to-bill\.js.*$/, 'ready_to_bill.php');
    var PENDING_KEY = 'claimrevMarkReadyAfterSave';
    var BADGE = {
        ready: 'badge-success', sent: 'badge-info', forwarded: 'badge-info',
        changed: 'badge-warning', skipped: 'badge-warning', generating: 'badge-warning',
        error: 'badge-danger', rejected: 'badge-danger', not_marked: 'badge-secondary'
    };

    function findHost() {
        var host = document.getElementById('claimrev-ready-to-bill');
        if (host) {
            return { el: host, saveStay: null };
        }
        // Fee sheet: the "Save Current" button saves and reloads the same page.
        var saveStay = document.querySelector("button[name='bn_save_stay']");
        if (!saveStay || !saveStay.parentNode) {
            if (window.console) { console.info('ClaimRev: fee sheet Save Current button not found; Ready to bill panel not shown'); }
            return null;
        }
        host = document.createElement('span');
        host.id = 'claimrev-ready-to-bill';
        host.className = 'ml-2';
        saveStay.parentNode.appendChild(host);
        return { el: host, saveStay: saveStay };
    }

    function request(params) {
        var opts = { credentials: 'same-origin' };
        if (params) {
            opts.method = 'POST';
            opts.body = new URLSearchParams(params);
        }
        return fetch(endpoint, opts).then(function (r) { return r.json(); });
    }

    function button(label, cls, onClick) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-sm ' + cls + ' mr-1';
        b.textContent = label;
        b.addEventListener('click', function () {
            try { onClick(); } catch (e) { if (window.console) { console.error('ClaimRev Ready to bill', e); } }
        });
        return b;
    }

    function act(ctx, state, action) {
        request({ action: action, encounter: String(state.encounter), csrf_token: state.csrf })
            .then(function (next) { render(ctx, next); })
            .catch(function () { /* leave the panel as it was */ });
    }

    function render(ctx, state) {
        var el = ctx.el;
        el.textContent = '';
        if (!state || !state.success) {
            return;
        }
        var badge = document.createElement('span');
        badge.className = 'badge ' + (BADGE[state.status] || 'badge-secondary') + ' mr-2';
        badge.textContent = state.label;
        el.appendChild(badge);
        if (!state.canEdit) {
            return;
        }
        if (state.status === 'ready') {
            el.appendChild(button(state.labels.clear, 'btn-secondary', function () { act(ctx, state, 'clear'); }));
            return;
        }
        el.appendChild(button(state.labels.mark, 'btn-success', function () { act(ctx, state, 'mark'); }));
        if (ctx.saveStay) {
            el.appendChild(button(state.labels.saveAndMark, 'btn-success', function () {
                try { sessionStorage.setItem(PENDING_KEY, String(state.encounter)); } catch (e) { return; }
                ctx.saveStay.click();
            }));
        }
    }

    function start() {
        var ctx = findHost();
        if (!ctx) {
            return;
        }
        request(null).then(function (state) {
            var pending = null;
            try { pending = sessionStorage.getItem(PENDING_KEY); sessionStorage.removeItem(PENDING_KEY); } catch (e) { pending = null; }
            // "Save & mark ready": the page has reloaded after saving, so the
            // fingerprint is taken from the saved lines.
            if (ctx.saveStay && state && state.success && state.canEdit && pending === String(state.encounter)) {
                act(ctx, state, 'mark');
                return;
            }
            render(ctx, state);
        }).catch(function () { /* no panel */ });
    }

    try {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function () { try { start(); } catch (e) { } });
        } else {
            start();
        }
    } catch (e) {
        if (window.console) { console.error('ClaimRev Ready to bill', e); }
    }
})();
