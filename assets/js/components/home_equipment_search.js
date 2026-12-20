(function () {
    'use strict';

    function levenshtein(a, b) {
        if (a === b) return 0;
        if (!a.length) return b.length;
        if (!b.length) return a.length;
        const v0 = new Array(b.length + 1);
        const v1 = new Array(b.length + 1);
        for (let i = 0; i <= b.length; i++) v0[i] = i;
        for (let i = 0; i < a.length; i++) {
            v1[0] = i + 1;
            for (let j = 0; j < b.length; j++) {
                const cost = a[i] === b[j] ? 0 : 1;
                v1[j + 1] = Math.min(v1[j] + 1, v0[j + 1] + 1, v0[j] + cost);
            }
            for (let j = 0; j <= b.length; j++) v0[j] = v1[j];
        }
        return v0[b.length];
    }

    function escapeHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function normalizeQuery(raw) {
        return String(raw || '')
            .toLowerCase()
            .replace(/[^a-z0-9\s\-_]/g, '')
            .replace(/\s+/g, ' ')
            .trim();
    }

    /**
     * Finds matching equipment keys from catalog + synonym map (exact, prefix, substring, or safe typo).
     */
    function findMatches(rawQuery, catalog, synonyms) {
        const q = normalizeQuery(rawQuery);
        if (!q) return [];
        const qUnder = q.replace(/[\s-]+/g, '_');

        const scored = [];
        Object.keys(catalog).forEach((key) => {
            const label = String(catalog[key] || key);
            const labelLow = label.toLowerCase();
            const aliases = Array.isArray(synonyms[key]) ? synonyms[key] : [];

            let score = 0;
            let via = '';

            if (key === qUnder || labelLow === q) {
                score = 100;
            } else if (aliases.includes(q)) {
                score = 95;
                via = q;
            } else if (labelLow.startsWith(q) || aliases.some(a => a.startsWith(q))) {
                score = 80;
                const matchedAlias = aliases.find(a => a.startsWith(q));
                if (matchedAlias && !labelLow.includes(q)) via = matchedAlias;
            } else if (q.length >= 3 && (labelLow.includes(q) || aliases.some(a => a.includes(q)))) {
                score = 70;
                const matchedAlias = aliases.find(a => a.includes(q));
                if (matchedAlias && !labelLow.includes(q)) via = matchedAlias;
            } else if (q.length >= 5) {
                const maxDist = q.length >= 8 ? 2 : 1;
                let bestDist = 99;
                let bestAlias = '';
                aliases.forEach((a) => {
                    if (a.length < 4 || Math.abs(a.length - q.length) > maxDist) return;
                    const d = levenshtein(q, a);
                    if (d <= maxDist && d < bestDist) {
                        bestDist = d;
                        bestAlias = a;
                    }
                });
                if (bestDist <= maxDist) {
                    score = 60 - bestDist * 5;
                    via = bestAlias;
                }
            }

            if (score > 0) {
                scored.push({ key, label, score, via });
            }
        });

        scored.sort((a, b) => b.score - a.score);
        return scored;
    }

    window.initHomeEquipmentSearch = function initHomeEquipmentSearch(opts) {
        const input = document.getElementById(opts.inputId);
        const feedback = document.getElementById(opts.feedbackId);
        const requestsWrap = opts.requestsWrapId ? document.getElementById(opts.requestsWrapId) : null;
        if (!input || !feedback) return;

        const catalog = opts.catalog || {};
        const synonyms = opts.synonyms || {};
        const csrfToken = opts.csrfToken || '';

        function getCheckboxes() {
            return Array.from(document.querySelectorAll(opts.checkboxSelector));
        }

        function selectEquipmentKey(key) {
            const cbs = getCheckboxes();
            const target = cbs.find(c => c.value === key);
            if (!target) return false;
            const noneCb = cbs.find(c => c.value === 'none');
            if (key === 'none') {
                cbs.forEach(c => { c.checked = (c.value === 'none'); });
            } else {
                if (noneCb) noneCb.checked = false;
                target.checked = true;
            }
            if (typeof opts.onSelectionChanged === 'function') {
                opts.onSelectionChanged();
            }
            return true;
        }

        function resetFilterVisibility() {
            getCheckboxes().forEach(cb => {
                const item = cb.closest(opts.itemSelector);
                if (item) item.style.display = '';
            });
        }

        function syncPendingSummaryPill(remainingCount) {
            const summaryPill = document.getElementById('prof-home-equip-req-summary');
            if (!summaryPill) return;
            if (remainingCount > 0) {
                summaryPill.textContent = '+' + remainingCount + ' requested';
                summaryPill.style.display = '';
            } else {
                summaryPill.style.display = 'none';
            }
        }

        function appendRequestedBadge(name, requestId) {
            if (!requestsWrap) return;
            const existing = Array.from(requestsWrap.querySelectorAll('[data-req-name]'))
                .some(el => (el.getAttribute('data-req-name') || '').toLowerCase() === name.toLowerCase());
            if (!existing) {
                const list = requestsWrap.querySelector('.heq-req-pills');
                if (list) {
                    const span = document.createElement('span');
                    span.setAttribute('data-req-name', name);
                    if (requestId) span.setAttribute('data-req-id', String(requestId));
                    span.className = 'heq-req-pill';
                    span.innerHTML = `<span>${escapeHtml(name)} (Pending)</span><button type="button" class="heq-req-cancel-btn" title="Cancel request" aria-label="Cancel request for ${escapeHtml(name)}">&times;</button>`;
                    list.appendChild(span);
                }
            }
            requestsWrap.style.display = 'block';
            syncPendingSummaryPill(requestsWrap.querySelectorAll('.heq-req-pill').length);
        }

        async function cancelRequestedBadge(pillEl, btnEl) {
            if (!pillEl) return;
            const reqId = pillEl.getAttribute('data-req-id') || '0';
            const reqName = pillEl.getAttribute('data-req-name') || 'this equipment';

            let confirmed = false;
            if (typeof window.Swal !== 'undefined') {
                const resSwal = await window.Swal.fire({
                    icon: 'warning',
                    title: 'Cancel equipment request?',
                    text: 'Remove your request for "' + reqName + '"? You can always request it again later.',
                    showCancelButton: true,
                    confirmButtonText: 'Yes, cancel request',
                    cancelButtonText: 'Keep request',
                    confirmButtonColor: '#ef4444',
                    reverseButtons: true,
                    didOpen: function () {
                        const c = window.Swal.getContainer();
                        if (c) c.style.zIndex = '100050';
                    }
                });
                confirmed = Boolean(resSwal && resSwal.isConfirmed);
            } else {
                confirmed = window.confirm('Cancel your equipment request for "' + reqName + '"?');
            }
            if (!confirmed) return;

            if (btnEl) btnEl.disabled = true;
            try {
                const fd = new FormData();
                fd.append('csrf_token', csrfToken);
                fd.append('action', 'cancel_equipment_request');
                fd.append('request_id', reqId);
                fd.append('equipment_name', reqName);

                const res = await fetch('index.php?page=home_equipment_api', {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                const data = await res.json();
                if (data && data.ok) {
                    pillEl.remove();
                    const left = requestsWrap ? requestsWrap.querySelectorAll('.heq-req-pill').length : 0;
                    if (requestsWrap && left === 0) {
                        requestsWrap.style.display = 'none';
                    }
                    syncPendingSummaryPill(typeof data.remaining_count === 'number' ? data.remaining_count : left);
                    feedback.innerHTML = `<div class="heq-fb-info">${escapeHtml(data.message || 'Request cancelled.')}</div>`;
                    if (typeof window.Swal !== 'undefined') {
                        window.Swal.fire({
                            toast: true,
                            position: 'top-end',
                            icon: 'success',
                            title: data.message || 'Equipment request cancelled.',
                            showConfirmButton: false,
                            timer: 2600,
                            timerProgressBar: true,
                            didOpen: function () {
                                const c = window.Swal.getContainer();
                                if (c) c.style.zIndex = '100050';
                            }
                        });
                    }
                } else {
                    if (btnEl) btnEl.disabled = false;
                    const errMsg = (data && data.message) || 'Could not cancel request.';
                    feedback.innerHTML = `<div class="heq-fb-err">${escapeHtml(errMsg)}</div>`;
                    if (typeof window.Swal !== 'undefined') {
                        window.Swal.fire({
                            icon: 'error',
                            title: 'Unable to cancel request',
                            text: errMsg,
                            didOpen: function () {
                                const c = window.Swal.getContainer();
                                if (c) c.style.zIndex = '100050';
                            }
                        });
                    }
                }
            } catch (e) {
                if (btnEl) btnEl.disabled = false;
                feedback.innerHTML = `<div class="heq-fb-err">Network error while cancelling request. Please try again.</div>`;
                if (typeof window.Swal !== 'undefined') {
                    window.Swal.fire({
                        icon: 'error',
                        title: 'Network error',
                        text: 'Could not cancel request. Please try again.',
                        didOpen: function () {
                            const c = window.Swal.getContainer();
                            if (c) c.style.zIndex = '100050';
                        }
                    });
                }
            }
        }

        if (requestsWrap) {
            requestsWrap.addEventListener('click', function (e) {
                const btn = e.target.closest('.heq-req-cancel-btn');
                if (!btn) return;
                e.preventDefault();
                e.stopPropagation();
                const pill = btn.closest('.heq-req-pill');
                cancelRequestedBadge(pill, btn);
            });
        }

        async function submitMissingRequest(rawName, btnEl) {
            const cleanName = String(rawName || '').trim();
            if (cleanName.length < 2) return;
            if (btnEl) {
                btnEl.disabled = true;
                btnEl.textContent = 'Sending...';
            }
            try {
                const fd = new FormData();
                fd.append('csrf_token', csrfToken);
                fd.append('action', 'request_equipment');
                fd.append('equipment_name', cleanName);

                const res = await fetch('index.php?page=home_equipment_api', {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                const data = await res.json();

                if (data.status === 'matched' && data.matched_key) {
                    selectEquipmentKey(data.matched_key);
                    input.value = '';
                    resetFilterVisibility();
                    feedback.innerHTML = `<div class="heq-fb-ok">Matched &amp; selected: <strong>${escapeHtml(data.matched_label || data.matched_key)}</strong></div>`;
                } else if (data.ok && (data.status === 'requested' || data.status === 'already_requested')) {
                    appendRequestedBadge(data.requested_name || cleanName, data.request_id || 0);
                    input.value = '';
                    resetFilterVisibility();
                    feedback.innerHTML = `<div class="heq-fb-info">${escapeHtml(data.message)}</div>`;
                } else {
                    feedback.innerHTML = `<div class="heq-fb-err">${escapeHtml(data.message || 'Could not log request.')}</div>`;
                }
            } catch (e) {
                feedback.innerHTML = `<div class="heq-fb-err">Network error while submitting request. Please try again.</div>`;
            }
        }

        function renderSearchState() {
            const raw = input.value.trim();
            if (!raw) {
                resetFilterVisibility();
                feedback.innerHTML = '';
                return;
            }

            const matches = findMatches(raw, catalog, synonyms);
            const matchedKeys = new Set(matches.map(m => m.key));

            getCheckboxes().forEach(cb => {
                const item = cb.closest(opts.itemSelector);
                if (item) {
                    item.style.display = matchedKeys.size === 0 || matchedKeys.has(cb.value) ? '' : 'none';
                }
            });

            if (matches.length > 0) {
                const top = matches[0];
                const cbs = getCheckboxes();
                const alreadyChecked = Boolean(cbs.find(c => c.value === top.key && c.checked));
                const aliasHint = (top.via && top.via.toLowerCase() !== top.label.toLowerCase())
                    ? ` <span style="opacity:0.75;">(matched "${escapeHtml(raw)}")</span>`
                    : '';
                if (alreadyChecked) {
                    feedback.innerHTML = `<div class="heq-fb-ok"><strong>${escapeHtml(top.label)}</strong> is already selected${aliasHint}.</div>`;
                } else {
                    feedback.innerHTML = `
                        <div class="heq-fb-match">
                            <span>Found: <strong>${escapeHtml(top.label)}</strong>${aliasHint}</span>
                            <button type="button" class="heq-fb-btn" data-select-key="${escapeHtml(top.key)}">+ Select</button>
                        </div>
                    `;
                    const selBtn = feedback.querySelector('[data-select-key]');
                    if (selBtn) {
                        selBtn.addEventListener('click', function () {
                            selectEquipmentKey(top.key);
                            input.value = '';
                            resetFilterVisibility();
                            feedback.innerHTML = `<div class="heq-fb-ok">Added <strong>${escapeHtml(top.label)}</strong> to your home equipment.</div>`;
                        });
                    }
                }
            } else if (raw.length >= 2) {
                feedback.innerHTML = `
                    <div class="heq-fb-missing">
                        <span><strong>"${escapeHtml(raw)}"</strong> isn't in our verified exercise catalog yet.</span>
                        <button type="button" class="heq-fb-btn-req" id="${escapeHtml(opts.feedbackId)}_req_btn">Request Equipment</button>
                    </div>
                `;
                const reqBtn = document.getElementById(opts.feedbackId + '_req_btn');
                if (reqBtn) {
                    reqBtn.addEventListener('click', function () {
                        submitMissingRequest(raw, reqBtn);
                    });
                }
            } else {
                feedback.innerHTML = '';
            }
        }

        input.addEventListener('input', renderSearchState);
        input.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter') return;
            e.preventDefault();
            e.stopPropagation();
            const raw = input.value.trim();
            if (!raw) return;
            const matches = findMatches(raw, catalog, synonyms);
            if (matches.length > 0) {
                selectEquipmentKey(matches[0].key);
                input.value = '';
                resetFilterVisibility();
                feedback.innerHTML = `<div class="heq-fb-ok">Added <strong>${escapeHtml(matches[0].label)}</strong> to your home equipment.</div>`;
            } else if (raw.length >= 2) {
                const reqBtn = document.getElementById(opts.feedbackId + '_req_btn');
                submitMissingRequest(raw, reqBtn);
            }
        });
    };
})();
