/**
 * FitTracks - Walk-In Front Desk Terminal
 * assets/js/pages/walk_ins.js
 */

document.addEventListener('DOMContentLoaded', function () {
    // -------------------------------------------------------------
    // Member Conversion Modal Controller
    // -------------------------------------------------------------
    window.openConvertModal = function (transactionId, firstName, lastName, phone) {
        const idInput = document.getElementById('convert_transaction_id');
        const firstInput = document.getElementById('convert_first_name');
        const lastInput = document.getElementById('convert_last_name');
        const phoneInput = document.getElementById('convert_phone');
        const modal = document.getElementById('convertModal');

        if (idInput) idInput.value = transactionId;
        if (firstInput) firstInput.value = firstName || '';
        if (lastInput) lastInput.value = lastName || '';
        if (phoneInput) phoneInput.value = phone || '';
        if (modal) modal.showModal();
    };

    // Event delegation for Member Conversion modal button triggers
    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.btn-convert-member');
        if (btn) {
            openConvertModal(
                parseInt(btn.getAttribute('data-id'), 10),
                btn.getAttribute('data-first') || '',
                btn.getAttribute('data-last') || '',
                btn.getAttribute('data-phone') || ''
            );
        }
    });

    // -------------------------------------------------------------
    // Real-Time Instant Filter & Search Engine (Zero Reload & Zero Jump)
    // -------------------------------------------------------------
    const urlParams = new URLSearchParams(window.location.search);
    const initialFilter = urlParams.get('filter') || 
                          document.getElementById('walkInFilterDropdown')?.value || 
                          document.getElementById('filterInput')?.value || 
                          'all';

    let currentFilter = initialFilter;

    function applyWalkInFilters() {
        const query = (document.getElementById('walkInSearchInput')?.value || '').trim().toLowerCase();
        const rows = document.querySelectorAll('#walkInTableBody .fit-table-row');
        const mobileCards = document.querySelectorAll('.fit-mobile-cards .fit-mobile-ticket');

        let visibleCount = 0;

        function checkMatches(el) {
            const searchData = el.getAttribute('data-search') || '';
            const status = el.getAttribute('data-status') || '';
            const method = el.getAttribute('data-method') || '';

            const matchesQuery = !query || searchData.includes(query);

            let matchesFilter = true;
            if (currentFilter === 'walkin') {
                matchesFilter = (status === 'walkin');
            } else if (currentFilter === 'converted') {
                matchesFilter = (status === 'converted');
            } else if (currentFilter === 'cash') {
                matchesFilter = (method === 'cash');
            } else if (currentFilter === 'gcash') {
                matchesFilter = (method === 'gcash');
            }

            return matchesQuery && matchesFilter;
        }

        rows.forEach(function (row) {
            const show = checkMatches(row);
            row.style.display = show ? '' : 'none';
            if (show) visibleCount++;
        });

        mobileCards.forEach(function (card) {
            const show = checkMatches(card);
            card.style.display = show ? '' : 'none';
        });

        const counter = document.getElementById('fitRecordCounter');
        if (counter) {
            const total = rows.length;
            counter.innerHTML = 'Showing <strong>' + visibleCount + '</strong> of <strong>' + total + '</strong> entries';
        }
    }

    function setFilter(filterVal) {
        currentFilter = filterVal;

        // Update desktop chips UI
        document.querySelectorAll('.fit-filter-chips .fit-chip').forEach(function (c) {
            if (c.getAttribute('data-filter') === filterVal) {
                c.classList.add('is-active');
            } else {
                c.classList.remove('is-active');
            }
        });

        // Update mobile dropdown UI
        const mobileSelect = document.getElementById('walkInFilterDropdown');
        if (mobileSelect && mobileSelect.value !== filterVal) {
            mobileSelect.value = filterVal;
        }

        // Update hidden input in search form
        const filterInput = document.getElementById('filterInput');
        if (filterInput) filterInput.value = filterVal;

        // Update URL query parameter silently without reloading page or jumping to top
        try {
            const url = new URL(window.location.href);
            if (filterVal === 'all') {
                url.searchParams.delete('filter');
            } else {
                url.searchParams.set('filter', filterVal);
            }
            window.history.replaceState(null, '', url.toString());
        } catch (err) {}

        applyWalkInFilters();
    }

    // Attach desktop chip clicks
    document.querySelectorAll('.fit-filter-chips .fit-chip').forEach(function (chip) {
        chip.addEventListener('click', function (e) {
            e.preventDefault();
            setFilter(this.getAttribute('data-filter') || 'all');
        });
    });

    // Attach mobile dropdown change
    const mobileSelect = document.getElementById('walkInFilterDropdown');
    if (mobileSelect) {
        mobileSelect.addEventListener('change', function () {
            setFilter(this.value);
        });
    }

    // Attach instant search input
    const searchInput = document.getElementById('walkInSearchInput');
    if (searchInput) {
        searchInput.addEventListener('input', function () {
            applyWalkInFilters();
        });
    }

    // Run initial filter if loaded with a specific filter param
    if (currentFilter !== 'all') {
        applyWalkInFilters();
    }

    // Dismiss modal on backdrop click
    document.querySelectorAll('dialog.fit-modal').forEach(function (dlg) {
        dlg.addEventListener('click', function (e) {
            const rect = dlg.getBoundingClientRect();
            const isInDialog = (rect.top <= e.clientY && e.clientY <= rect.top + rect.height &&
                                rect.left <= e.clientX && e.clientX <= rect.left + rect.width);
            if (!isInDialog) {
                dlg.close();
            }
        });
    });

    // -------------------------------------------------------------
    // Offline Resilience: IndexedDB Queue + Auto-Sync for Walk-Ins
    // -------------------------------------------------------------
    const DB_NAME = 'fittracks_offline_walkins';
    const STORE_NAME = 'pending_walkins';
    let isSyncingQueue = false;

    function openWalkInDb() {
        return new Promise((resolve, reject) => {
            if (!window.indexedDB) {
                reject(new Error('IndexedDB unavailable'));
                return;
            }
            const req = indexedDB.open(DB_NAME, 1);
            req.onupgradeneeded = function (e) {
                const db = e.target.result;
                if (!db.objectStoreNames.contains(STORE_NAME)) {
                    db.createObjectStore(STORE_NAME, { keyPath: 'local_id', autoIncrement: true });
                }
            };
            req.onsuccess = (e) => resolve(e.target.result);
            req.onerror = (e) => reject(e.target.error);
        });
    }

    async function queueWalkInOffline(record) {
        const db = await openWalkInDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(STORE_NAME, 'readwrite');
            tx.objectStore(STORE_NAME).add(record);
            tx.oncomplete = () => resolve();
            tx.onerror = (e) => reject(e.target.error);
        });
    }

    async function getQueuedWalkIns() {
        try {
            const db = await openWalkInDb();
            return new Promise((resolve) => {
                const tx = db.transaction(STORE_NAME, 'readonly');
                const req = tx.objectStore(STORE_NAME).getAll();
                req.onsuccess = () => resolve(req.result || []);
                req.onerror = () => resolve([]);
            });
        } catch (e) {
            return [];
        }
    }

    async function removeQueuedWalkIn(localId) {
        const db = await openWalkInDb();
        return new Promise((resolve) => {
            const tx = db.transaction(STORE_NAME, 'readwrite');
            tx.objectStore(STORE_NAME).delete(localId);
            tx.oncomplete = () => resolve();
            tx.onerror = () => resolve();
        });
    }

    function escapeHtml(str) {
        return String(str || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function renderQueuedOfflineEntries(items) {
        document.querySelectorAll('.fit-offline-queued-item').forEach((el) => el.remove());
        if (!items.length) return;

        const tbody = document.getElementById('walkInTableBody');
        const mobileList = document.querySelector('.fit-mobile-cards');

        items.forEach((item) => {
            const amt = '₱' + (parseFloat(item.amount_paid || 0)).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            const methodLabel = item.payment_method === 'gcash' ? 'GCash' : 'Cash';
            if (tbody) {
                const tr = document.createElement('tr');
                tr.className = 'fit-table-row fit-offline-queued-item';
                tr.innerHTML = `
                    <td><div class="fit-guest-cell"><strong>${escapeHtml(item.guest_name)}</strong><span class="fit-sub-phone">${escapeHtml(item.contact_info || 'No phone')}</span></div></td>
                    <td><strong>${amt}</strong></td>
                    <td><span class="fit-method-pill ${item.payment_method === 'gcash' ? 'is-gcash' : 'is-cash'}">${methodLabel}</span></td>
                    <td>${escapeHtml(item.visit_date)}</td>
                    <td><span class="badge" style="background:rgba(245,158,11,0.14); color:#f59e0b; border:1px solid rgba(245,158,11,0.35);">Queued Offline</span></td>
                    <td style="text-align:right; color:var(--muted); font-size:12px;">Pending Sync</td>
                `;
                tbody.prepend(tr);
            }
            if (mobileList) {
                const card = document.createElement('div');
                card.className = 'fit-mobile-ticket fit-offline-queued-item';
                card.innerHTML = `
                    <div class="fit-ticket-header">
                        <strong>${escapeHtml(item.guest_name)}</strong>
                        <span class="badge" style="background:rgba(245,158,11,0.14); color:#f59e0b; border:1px solid rgba(245,158,11,0.35);">Queued Offline</span>
                    </div>
                    <div class="fit-ticket-body">
                        <div class="fit-ticket-row"><span class="fit-ticket-label">Amount Paid</span><span class="fit-ticket-amount">${amt}</span></div>
                        <div class="fit-ticket-row"><span class="fit-ticket-label">Method</span><span class="fit-ticket-val">${methodLabel}</span></div>
                        <div class="fit-ticket-row"><span class="fit-ticket-label">Visit Timestamp</span><span class="fit-ticket-val">${escapeHtml(item.visit_date)}</span></div>
                    </div>
                `;
                mobileList.prepend(card);
            }
        });
    }

    async function updateWalkInNetworkUI() {
        const pill = document.getElementById('walkInNetStatus');
        const syncBtn = document.getElementById('walkInSyncBtn');
        const queued = await getQueuedWalkIns();
        const isOnline = navigator.onLine;

        if (pill) {
            if (isOnline) {
                pill.textContent = 'Online Ready';
                pill.style.background = 'rgba(34,197,94,0.1)';
                pill.style.color = '#22c55e';
                pill.style.borderColor = 'rgba(34,197,94,0.28)';
            } else {
                pill.textContent = 'Offline Mode';
                pill.style.background = 'rgba(245,158,11,0.14)';
                pill.style.color = '#f59e0b';
                pill.style.borderColor = 'rgba(245,158,11,0.35)';
            }
        }
        if (syncBtn) {
            if (queued.length > 0) {
                syncBtn.style.display = 'inline-flex';
                syncBtn.textContent = `Sync Queued (${queued.length})`;
            } else {
                syncBtn.style.display = 'none';
            }
        }

        // Disable Convert to Member while offline (requires email & user creation)
        document.querySelectorAll('.btn-convert-member').forEach((btn) => {
            btn.disabled = !isOnline;
            btn.style.opacity = isOnline ? '' : '0.5';
            btn.title = isOnline ? '' : 'Requires internet connection to create member account & send credentials';
        });

        renderQueuedOfflineEntries(queued);
    }

    async function syncPendingWalkIns(reloadOnSync = true) {
        if (isSyncingQueue || !navigator.onLine) return;
        const queued = await getQueuedWalkIns();
        if (!queued.length) {
            await updateWalkInNetworkUI();
            return;
        }

        isSyncingQueue = true;
        let syncedCount = 0;
        const csrfToken = (window.WALK_INS_CONFIG && window.WALK_INS_CONFIG.csrfToken) || '';

        try {
            for (const item of queued) {
                const body = new URLSearchParams();
                body.set('action', 'sync_offline_walk_in');
                body.set('csrf_token', csrfToken);
                body.set('guest_name', item.guest_name || '');
                body.set('contact_info', item.contact_info || '');
                body.set('amount_paid', String(item.amount_paid ?? 0));
                body.set('payment_method', item.payment_method || 'cash');
                body.set('visit_date', item.visit_date || '');

                const res = await fetch('index.php?page=walk_ins', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: body.toString()
                });
                const json = await res.json().catch(() => null);
                if (res.ok && json && json.success) {
                    await removeQueuedWalkIn(item.local_id);
                    syncedCount++;
                } else {
                    break;
                }
            }
        } catch (err) {
            // Still offline or network dropped mid-sync
        } finally {
            isSyncingQueue = false;
            await updateWalkInNetworkUI();
            if (syncedCount > 0 && reloadOnSync) {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'success',
                        title: 'Offline Walk-Ins Synced',
                        text: `${syncedCount} queued walk-in pass(es) synced to the server.`,
                        timer: 2200,
                        showConfirmButton: false
                    }).then(() => window.location.reload());
                } else {
                    window.location.reload();
                }
            }
        }
    }

    const recordForm = document.getElementById('recordWalkInForm');
    if (recordForm) {
        recordForm.addEventListener('submit', async function (e) {
            if (navigator.onLine) {
                return; // Normal online submission
            }
            e.preventDefault();
            if (!recordForm.reportValidity()) return;

            const fd = new FormData(recordForm);
            const now = new Date();
            const pad = (n) => String(n).padStart(2, '0');
            const visitStamp = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())} ${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`;

            const entry = {
                guest_name: String(fd.get('guest_name') || '').trim(),
                contact_info: String(fd.get('contact_info') || '').trim(),
                amount_paid: parseFloat(String(fd.get('amount_paid') || '0')) || 0,
                payment_method: String(fd.get('payment_method') || 'cash'),
                visit_date: visitStamp
            };

            try {
                await queueWalkInOffline(entry);
                const dlg = document.getElementById('recordWalkInModal');
                if (dlg) dlg.close();
                recordForm.reset();
                await updateWalkInNetworkUI();
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'info',
                        title: 'Saved Offline',
                        text: `${entry.guest_name}'s walk-in pass has been queued locally and will auto-sync once internet returns.`,
                        confirmButtonColor: 'var(--lime-dark)'
                    });
                }
            } catch (err) {
                alert('Could not save offline entry: ' + err.message);
            }
        });
    }

    const syncBtnEl = document.getElementById('walkInSyncBtn');
    if (syncBtnEl) {
        syncBtnEl.addEventListener('click', () => syncPendingWalkIns(true));
    }

    window.addEventListener('online', () => {
        updateWalkInNetworkUI();
        syncPendingWalkIns(true);
    });
    window.addEventListener('offline', () => {
        updateWalkInNetworkUI();
    });

    updateWalkInNetworkUI();
    if (navigator.onLine) {
        syncPendingWalkIns(true);
    }
});
