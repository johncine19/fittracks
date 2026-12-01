<?php
declare(strict_types=1);

function platform_admin_dashboard(PDO $pdo, array $user): void
{
    $members = (int) $pdo->query('SELECT COUNT(*) FROM users WHERE role = "member" AND status = "active"')->fetchColumn();
    $gyms = (int) $pdo->query('SELECT COUNT(*) FROM gyms WHERE status = "approved"')->fetchColumn();
    $pendingGyms = (int) $pdo->query('SELECT COUNT(*) FROM gyms WHERE status = "pending"')->fetchColumn();
    // Platform Revenue = Total gym subscriptions collected this month
    $revenue = (float) $pdo->query(
        'SELECT COALESCE(SUM(amount), 0) FROM gym_subscription_payments WHERE status = "paid" AND payment_date >= DATE_FORMAT(CURDATE(), "%Y-%m-01")'
    )->fetchColumn();

    $revenueTrend = calc_revenue_trend($pdo);
    $memberTrend  = calc_member_trend($pdo);

    $monthStart = (new DateTime('first day of this month'))->modify('-5 months');
    $monthlyRows = query_all(
        'SELECT DATE_FORMAT(payment_date, "%Y-%m") AS month_key, COALESCE(SUM(amount), 0) AS total 
         FROM gym_subscription_payments 
         WHERE status = "paid" AND payment_date >= ?
         GROUP BY month_key',
        [$monthStart->format('Y-m-01')]
    );
    $monthlyTotals = [];
    foreach ($monthlyRows as $row) {
        $monthlyTotals[$row['month_key']] = (float) $row['total'];
    }
    $monthLabels = $monthlyValues = [];
    for ($i = 0; $i < 6; $i++) {
        $month = (clone $monthStart)->modify('+' . $i . ' months');
        $monthLabels[]  = $month->format('M');
        $monthlyValues[] = $monthlyTotals[$month->format('Y-m')] ?? 0;
    }

    $lastMonthRevenue = (float) $pdo->query(
        'SELECT COALESCE(SUM(amount), 0) FROM gym_subscription_payments WHERE status = "paid" AND DATE_FORMAT(payment_date, "%Y-%m") = DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), "%Y-%m")'
    )->fetchColumn();
    $revPct = $lastMonthRevenue > 0
        ? round((($revenue - $lastMonthRevenue) / $lastMonthRevenue) * 100, 1)
        : null;
    $revPctLabel = $revPct !== null ? ($revPct >= 0 ? '+' : '') . $revPct . '%' : '—';

    $chartPayload = [
        'revenue'  => ['labels' => $monthLabels, 'values' => $monthlyValues],
        'checkins' => ['labels' => [], 'values' => []], // not used for platform
    ];

    $recentGyms = $pdo->query('SELECT name, created_at, status FROM gyms ORDER BY created_at DESC LIMIT 5')->fetchAll();
    $recentPayments = $pdo->query('
        SELECT sp.amount, sp.payment_date, sp.plan_name, sp.payment_method, g.name AS gym_name, u.first_name, u.last_name
        FROM gym_subscription_payments sp
        JOIN gyms g ON g.gym_id = sp.gym_id
        JOIN users u ON u.user_id = sp.owner_user_id
        WHERE sp.status = "paid"
        ORDER BY sp.payment_date DESC
        LIMIT 5
    ')->fetchAll();

    $platformRatingStats = get_platform_rating_stats();
    $newDemoRequests = (int) $pdo->query("SELECT COUNT(*) FROM demo_requests WHERE status = 'new'")->fetchColumn();
    $recentDemoRequests = $pdo->query("SELECT id, gym_name, full_name, work_email, status, created_at FROM demo_requests ORDER BY created_at DESC LIMIT 5")->fetchAll();
?>
    <?php render_skeleton_stats(6); ?>
    <section class="dash-grid stats-row platform-admin-stats skeleton-content sk-display-grid">
        <?php 
        $iconMembers = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>';
        $iconRevenue = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 21V3h7.5a4.5 4.5 0 1 1 0 9H7" /><line x1="4" y1="8" x2="17" y2="8" /><line x1="4" y1="12" x2="17" y2="12" /></svg>';
        $iconGyms = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 21h18M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16M9 21v-4a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v4"></path></svg>';
        $iconPending = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>';
        $iconRating = '<svg viewBox="0 0 24 24" fill="currentColor" style="color:#f59e0b"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>';
        
        dashboard_stat('Platform Revenue', money($revenue), 'Total this month', $revenueTrend, $iconRevenue, true);
        dashboard_stat('Platform Rating', number_format($platformRatingStats['avg_rating'], 1) . ' ★', $platformRatingStats['total_reviews'] . ' Owner Reviews', 'Featured on Landing', $iconRating);
        dashboard_stat('Total Members', (string) $members, 'Across all gyms', $memberTrend, $iconMembers);
        dashboard_stat('Approved Gyms', (string) $gyms, 'Active on platform', '', $iconGyms);
        dashboard_stat('Pending Gyms', (string) $pendingGyms, 'Require approval', '', $iconPending);
        $iconDemo = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect><line x1="8" y1="21" x2="16" y2="21"></line><line x1="12" y1="17" x2="12" y2="21"></line></svg>';
        dashboard_stat('Demo Requests', (string) $newDemoRequests, 'New / Actionable', '', $iconDemo);
        ?>
    </section>

    <div class="skeleton-wrapper"><section class="dash-grid chart-row" style="margin-top:24px">
        <div class="sk-card" style="min-height:308px"><div style="display:flex;justify-content:space-between;align-items:start;margin-bottom:18px"><div><div class="sk sk-title" style="width:140px;margin-bottom:6px"></div><div class="sk sk-text short" style="height:11px"></div></div></div><div class="sk sk-rect chart"></div></div>
    </section></div>
    
    <section class="dash-grid skeleton-content sk-display-grid" style="grid-template-columns: 1fr;">
        <article class="panel chart-panel revenue-panel">
            <div class="panel-title">
                <div>
                    <h2>Platform Revenue Trend</h2>
                    <p>Last 6 months</p>
                </div><span<?= ($revPct !== null && $revPct < 0) ? ' class="trend-down-bg"' : '' ?>><?= h($revPctLabel) ?></span>
            </div>
            <div class="chart-canvas"><canvas id="revenueTrendChart"></canvas></div>
        </article>
    </section>
    <script>
        window.apexDashboardCharts = <?= json_encode($chartPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    </script>
    <script src="assets/dashboard-charts.js" defer></script>

    <div class="skeleton-wrapper"><section class="dash-grid lower-row" style="margin-top:24px; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));">
        <div class="sk-card"><div class="sk sk-title" style="width:130px;margin-bottom:14px"></div><div class="list-stack" style="gap:10px"></div></div>
        <div class="sk-card"><div class="sk sk-title" style="width:130px;margin-bottom:14px"></div><div class="list-stack" style="gap:10px"></div></div>
        <div class="sk-card"><div class="sk sk-title" style="width:130px;margin-bottom:14px"></div><div class="list-stack" style="gap:10px"></div></div>
    </section></div>

    <section class="dash-grid lower-row skeleton-content sk-display-grid" style="grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));">
        <article class="panel" style="min-width: 0; overflow: hidden;">
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 8px;">
                <div style="display: flex; align-items: center; gap: 8px; min-width: 0;">
                    <h2 style="margin: 0; font-size: 15px; font-weight: 700; white-space: nowrap;">Recent Demo Requests</h2>
                    <?php if ($newDemoRequests > 0): ?>
                        <span class="badge" style="background: rgba(199, 255, 34, 0.15); color: var(--lime); font-size: 10px; padding: 2px 7px; border-radius: 10px; font-weight: 700; white-space: nowrap; flex-shrink: 0;"><?= $newDemoRequests ?> New</span>
                    <?php endif; ?>
                </div>
                <a href="index.php?page=demo_requests" style="font-size: 12.5px; color: var(--lime); text-decoration: none; white-space: nowrap; flex-shrink: 0;">View all &rarr;</a>
            </div>
            <div class="list-stack">
                <?php foreach ($recentDemoRequests as $dr): 
                    $badgeStyle = "background: rgba(148, 163, 184, 0.15); color: #94a3b8;";
                    if ($dr['status'] === 'new') $badgeStyle = "background: rgba(199, 255, 34, 0.15); color: var(--lime); border: 1px solid rgba(199, 255, 34, 0.3);";
                    elseif ($dr['status'] === 'demo_scheduled') $badgeStyle = "background: rgba(56, 189, 248, 0.15); color: #38bdf8;";
                    elseif ($dr['status'] === 'contacted') $badgeStyle = "background: rgba(245, 158, 11, 0.15); color: #f59e0b;";
                ?>
                    <div class="checkin-row" style="display: flex; align-items: center; gap: 12px; padding: 12px 0; border-bottom: 1px solid rgba(255,255,255,0.04); min-width: 0;">
                        <div style="width: 38px; height: 38px; background: rgba(56, 189, 248, 0.12); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: #38bdf8; flex-shrink: 0;">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect><line x1="8" y1="21" x2="16" y2="21"></line><line x1="12" y1="17" x2="12" y2="21"></line></svg>
                        </div>
                        <div style="flex: 1; min-width: 0;">
                            <div style="display: flex; align-items: center; gap: 6px; min-width: 0;">
                                <strong style="font-size: 13px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; min-width: 0; flex-shrink: 1;" title="<?= h($dr['gym_name']) ?>"><?= h($dr['gym_name']) ?></strong>
                                <span style="font-size: 9.5px; font-weight: 700; text-transform: uppercase; padding: 1px 6px; border-radius: 4px; white-space: nowrap; flex-shrink: 0; <?= $badgeStyle ?>"><?= h(str_replace('_', ' ', $dr['status'])) ?></span>
                            </div>
                            <small style="display: block; font-size: 11.5px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?= h($dr['full_name']) ?> • <?= h($dr['work_email']) ?>">
                                <?= h($dr['full_name']) ?> &bull; <?= h($dr['work_email']) ?>
                            </small>
                        </div>
                        <time style="font-size: 11.5px; color: var(--muted); flex-shrink: 0; white-space: nowrap;"><?= h(date('M d', strtotime($dr['created_at']))) ?></time>
                    </div>
                <?php endforeach;
                if (!$recentDemoRequests): ?><p class="muted">No demo inquiries yet.</p><?php endif; ?>
            </div>
        </article>
        <article class="panel" style="min-width: 0; overflow: hidden;">
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 8px;">
                <h2 style="margin: 0; font-size: 15px; font-weight: 700; white-space: nowrap;">Recent Gym Registrations</h2>
                <a href="index.php?page=gym_applications" style="font-size: 12.5px; color: var(--lime); text-decoration: none; white-space: nowrap; flex-shrink: 0;">View all →</a>
            </div>
            <div class="list-stack">
                <?php foreach ($recentGyms as $gym): ?>
                    <div class="checkin-row" style="display: flex; align-items: center; gap: 12px; padding: 12px 0; border-bottom: 1px solid rgba(255,255,255,0.04); min-width: 0;">
                        <div style="width: 38px; height: 38px; background: rgba(199,255,34,0.1); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: var(--lime); flex-shrink: 0;">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 21h18M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16M9 21v-4a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v4"></path></svg>
                        </div>
                        <div style="flex: 1; min-width: 0;">
                            <strong style="display: block; font-size: 13px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?= h($gym['name']) ?>"><?= h($gym['name']) ?></strong>
                            <small style="display: block; font-size: 11.5px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= h(ucfirst($gym['status'])) ?></small>
                        </div>
                        <time style="font-size: 11.5px; color: var(--muted); flex-shrink: 0; white-space: nowrap;"><?= h(date('M d, Y', strtotime($gym['created_at']))) ?></time>
                    </div>
                <?php endforeach;
                if (!$recentGyms): ?><p class="muted">No gyms registered yet.</p><?php endif; ?>
            </div>
        </article>

        <article class="panel" style="min-width: 0; overflow: hidden;">
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 8px;">
                <h2 style="margin: 0; font-size: 15px; font-weight: 700; white-space: nowrap;">Recent Subscriptions</h2>
                <a href="index.php?page=payments" style="font-size: 12.5px; color: var(--lime); text-decoration: none; white-space: nowrap; flex-shrink: 0;">View all →</a>
            </div>
            <div class="list-stack">
                <?php foreach ($recentPayments as $payment): ?>
                    <div class="checkin-row" style="display: flex; align-items: center; gap: 12px; padding: 12px 0; border-bottom: 1px solid rgba(255,255,255,0.04); min-width: 0;">
                        <div style="width: 38px; height: 38px; background: rgba(34, 197, 94, 0.15); border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 17px; font-weight: bold; color: #22c55e; flex-shrink: 0;">₱</div>
                        <div style="flex: 1; min-width: 0;">
                            <strong style="display: block; font-size: 13px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?= h($payment['gym_name']) ?>"><?= h($payment['gym_name']) ?></strong>
                            <small style="display: block; font-size: 11.5px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?= h($payment['first_name'] . ' ' . $payment['last_name']) ?> • <?= h($payment['plan_name']) ?> Plan (<?= strtoupper(h($payment['payment_method'])) ?>)">
                                <?= h($payment['first_name'] . ' ' . $payment['last_name']) ?> &bull; <?= h($payment['plan_name']) ?> Plan (<?= strtoupper(h($payment['payment_method'])) ?>)
                            </small>
                        </div>
                        <time style="color: var(--lime); font-size: 12.5px; font-weight: bold; flex-shrink: 0; white-space: nowrap;"><?= money((float)$payment['amount']) ?></time>
                    </div>
                <?php endforeach;
                if (!$recentPayments): ?><p class="muted">No subscription payments recorded yet.</p><?php endif; ?>
            </div>
        </article>
    </section>
    <script>
    (function() {
        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('.stats-row .dash-stat > strong').forEach(function(el) {
                const raw = (el.textContent || '').trim();
                if (!raw || raw.includes('•') || raw === '—') return;
                const match = raw.match(/^([^0-9.-]*?)([0-9][0-9,]*(?:\.[0-9]+)?)(.*)$/);
                if (!match) return;
                const prefix = match[1];
                const numStr = match[2];
                const suffix = match[3];
                const target = parseFloat(numStr.replace(/,/g, ''));
                if (!isFinite(target) || target === 0) return;
                const decMatch = numStr.split('.');
                const decimals = decMatch.length > 1 ? decMatch[1].length : 0;
                const duration = 1000;
                const start = performance.now();

                function tick(now) {
                    const progress = Math.min((now - start) / duration, 1);
                    const eased = 1 - Math.pow(1 - progress, 3);
                    const formatted = (target * eased).toLocaleString('en-US', {
                        minimumFractionDigits: decimals,
                        maximumFractionDigits: decimals
                    });
                    el.textContent = prefix + formatted + suffix;
                    if (progress < 1) {
                        requestAnimationFrame(tick);
                    } else {
                        el.textContent = raw;
                    }
                }
                requestAnimationFrame(tick);
            });
        });
    })();
    </script>

<?php
}
