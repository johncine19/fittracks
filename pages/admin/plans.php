<?php

declare(strict_types=1);

function plans_page(): void
{
    $user = require_roles(['gym_owner']);
    $pdo = db();

    $gymId = (int) scalar('SELECT gym_id FROM gyms WHERE owner_user_id = ?', [$user['user_id']]);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = post('action', 'add');
        if ($action === 'delete') {
            $pdo->prepare('DELETE FROM membership_plans WHERE plan_id = ? AND gym_id = ?')->execute([post('id'), $gymId]);
            audit_log($user['user_id'], 'delete', 'plan', (string) post('id'));
            flash('Membership plan deleted.');
        } elseif ($action === 'edit') {
            $price = (float) post('price');
            $isPopular = post('is_popular') ? 1 : 0;
            if ($isPopular) {
                $pdo->prepare('UPDATE membership_plans SET is_popular = 0 WHERE gym_id = ?')->execute([$gymId]);
            }
            $description = trim((string) post('description'));
            $pdo->prepare('UPDATE membership_plans SET plan_name = ?, plan_type = ?, duration_days = ?, price = ?, description = ?, is_active = ?, commission_rate = 0.00, allow_trainer_commission = 0, is_popular = ? WHERE plan_id = ? AND gym_id = ?')->execute([
                post('plan_name'),
                post('plan_type'),
                post('duration_days'),
                $price,
                $description,
                post('is_active', 0) ? 1 : 0,
                $isPopular,
                post('id'),
                $gymId
            ]);

            audit_log($user['user_id'], 'edit', 'plan', (string) post('id'), json_encode(['plan_name' => post('plan_name'), 'price' => $price, 'is_popular' => $isPopular]));
            if (post('ajax') === '1' || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')) {
                if (ob_get_level()) ob_clean();
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'success' => true,
                    'message' => post('plan_name') . ' updated.',
                    'plan_id' => (int) post('id'),
                    'plan_name' => (string) post('plan_name'),
                    'is_popular' => $isPopular,
                ]);
                exit;
            }
            flash('Membership plan updated.');
        } else {
            $price = (float) post('price');
            $isPopular = post('is_popular') ? 1 : 0;
            if ($isPopular) {
                $pdo->prepare('UPDATE membership_plans SET is_popular = 0 WHERE gym_id = ?')->execute([$gymId]);
            }
            $description = trim((string) post('description'));
            $pdo->prepare('INSERT INTO membership_plans (gym_id, plan_name, plan_type, duration_days, price, description, is_active, commission_rate, allow_trainer_commission, is_popular) VALUES (?, ?, ?, ?, ?, ?, ?, 0.00, 0, ?)')->execute([
                $gymId,
                post('plan_name'),
                post('plan_type'),
                post('duration_days'),
                $price,
                $description,
                post('is_active', 0) ? 1 : 0,
                $isPopular
            ]);
            audit_log($user['user_id'], 'create', 'plan', (string) $pdo->lastInsertId(), json_encode(['plan_name' => post('plan_name'), 'price' => $price, 'is_popular' => $isPopular]));
            flash('Membership plan saved.');
        }
        redirect('plans');
    }

    $plans = $pdo->query('SELECT * FROM membership_plans WHERE gym_id = ' . $gymId . ' ORDER BY is_active DESC, price')->fetchAll();

    render_header('Plans', $user);
?>
    <section class="panel plans-panel">
        <div class="plans-header-row">
            <div class="plans-header-content">
                <h1 class="plans-header-title">Membership Plans &amp; Pricing</h1>
                <p class="plans-header-desc">Configure gym facility access tiers. Personal Training packages, session fees, and trainer commissions are managed separately under <a href="index.php?page=commissions&tab=settings" style="color:var(--lime); font-weight:700; text-decoration:none;">Trainer Commissions &rarr;</a></p>
            </div>
            <div class="plans-header-actions">
                <button type="button" id="saveAllPlansBtn" onclick="saveAllModifiedPlans()" class="btn-save-all-plans" style="display: none;">
                    <span>Save All Changes</span>
                </button>
                <button type="button" onclick="addPlan()" class="btn-add-plan">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="12" y1="5" x2="12" y2="19" />
                        <line x1="5" y1="12" x2="19" y2="12" />
                    </svg>
                    <span>New Plan</span>
                </button>
            </div>
        </div>

        <?php if (!$plans): ?>
            <div class="empty-state" style="padding: 48px 20px; text-align: center;">
                <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="color:var(--muted); margin-bottom:16px;">
                    <path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z" />
                    <line x1="7" y1="7" x2="7.01" y2="7" />
                </svg>
                <h3 style="margin: 0 0 8px 0; color: var(--ink);">No membership plans created yet</h3>
                <p style="color: var(--muted); margin: 0 0 20px 0;">Create your first subscription tier to let members sign up and pay.</p>
                <button type="button" onclick="addPlan()" class="btn-add-plan" style="margin: 0 auto;">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="12" y1="5" x2="12" y2="19" />
                        <line x1="5" y1="12" x2="19" y2="12" />
                    </svg>
                    <span>Create First Plan</span>
                </button>
            </div>
        <?php else: ?>
            <div class="plans-editor-grid">
                <?php
                $hasCustomPopular = false;
                foreach ($plans as $p) {
                    if (!empty($p['is_popular'])) {
                        $hasCustomPopular = true;
                        break;
                    }
                }
                foreach ($plans as $index => $plan):
                    $isPop = $hasCustomPopular ? !empty($plan['is_popular']) : ($index === 1 || $plan['plan_type'] === 'quarterly');
                    $tierLabel = strtoupper($plan['plan_type'] ?: 'CUSTOM') . ' TIER';
                ?>
                    <div class="plan-edit-card <?= $isPop ? 'popular-card' : '' ?>">
                        <div class="card-header">
                            <div>
                                <span class="plan-key-badge"><?= h($tierLabel) ?></span>
                                <h2 class="plan-title"><?= h($plan['plan_name']) ?></h2>
                            </div>
                            <?php if ($isPop): ?>
                                <span class="popular-badge"><span class="badge-dot">●</span> MOST POPULAR</span>
                            <?php endif; ?>
                        </div>

                        <form method="post" action="index.php?page=plans" class="plan-edit-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="edit">
                            <input type="hidden" name="id" value="<?= (int)$plan['plan_id'] ?>">
                            <input type="hidden" name="plan_type" value="<?= h($plan['plan_type']) ?>">

                            <label class="plan-label">
                                Display Name *
                                <input type="text" name="plan_name" class="form-control plan-input" value="<?= h($plan['plan_name']) ?>" required>
                            </label>

                            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
                                <label class="plan-label">
                                    Price (PHP) *
                                    <div class="price-input-wrap">
                                        <span class="currency-symbol">₱</span>
                                        <input type="number" step="0.01" name="price" class="form-control plan-input price-input" value="<?= h((string)$plan['price']) ?>" required>
                                    </div>
                                </label>

                                <label class="plan-label">
                                    Duration (Days) *
                                    <input type="number" name="duration_days" class="form-control plan-input" value="<?= (int)$plan['duration_days'] ?>" required>
                                </label>
                            </div>

                            <label class="popular-checkbox-label" style="margin-bottom: 2px;">
                                <input type="checkbox" name="is_active" value="1" <?= $plan['is_active'] ? 'checked' : '' ?> class="popular-checkbox">
                                <span class="popular-checkbox-text">Active Plan</span>
                            </label>

                            <label class="popular-checkbox-label">
                                <input type="checkbox" name="is_popular" value="1" <?= $isPop ? 'checked' : '' ?> class="popular-checkbox plan-popular-toggle">
                                <span class="popular-checkbox-text">Highlight as "Most Popular" Plan</span>
                            </label>

                            <label class="plan-label plan-features-label">
                                Feature Bullet Points
                                <span class="field-hint">Enter one feature per line. Checkmarks (✓) will be auto-rendered.</span>
                                <textarea name="description" rows="7" class="form-control plan-input plan-textarea" placeholder="Full Gym Access&#10;Group Class Bookings&#10;Locker Room Access"><?= h((string)($plan['description'] ?? '')) ?></textarea>
                            </label>

                            <div class="plan-card-actions">
                                <button type="submit" class="btn btn-primary plan-save-btn" style="flex: 1;">
                                    Save <?= h($plan['plan_name']) ?> Changes
                                </button>
                                <button type="button" onclick="deletePlan(<?= (int)$plan['plan_id'] ?>)" title="Delete Plan" class="plan-delete-btn" style="padding: 12px 14px; background: rgba(239, 68, 68, 0.12); color: #ef4444; border: 1px solid rgba(239, 68, 68, 0.25); border-radius: 8px; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; transition: background 0.2s;">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <polyline points="3 6 5 6 21 6" />
                                        <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2" />
                                        <line x1="10" y1="11" x2="10" y2="17" />
                                        <line x1="14" y1="11" x2="14" y2="17" />
                                    </svg>
                                </button>
                            </div>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <style>
        .plans-panel {
            padding: 24px;
            border-radius: 16px;
        }

        .plans-header-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            margin-bottom: 24px;
            flex-wrap: wrap;
            height: auto;
            min-height: 0;
        }

        .plans-header-content {
            flex: 1 1 auto;
            min-width: 0;
            height: auto;
            min-height: 0;
        }

        .plans-header-title {
            margin: 0 0 6px 0;
            font-size: clamp(20px, 3.5vw, 26px);
            font-weight: 800;
            color: var(--ink);
            letter-spacing: -0.02em;
            line-height: 1.25;
        }

        .plans-header-desc {
            margin: 0;
            color: var(--muted);
            font-size: 13.5px;
            line-height: 1.45;
        }

        .plans-header-actions {
            display: flex;
            gap: 12px;
            align-items: center;
            flex-shrink: 0;
        }

        .btn-save-all-plans {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            background: color-mix(in srgb, var(--lime) 14%, transparent);
            color: var(--lime);
            font-weight: 700;
            font-size: 13px;
            padding: 9px 16px;
            border-radius: 9px;
            border: 1px solid color-mix(in srgb, var(--lime) 40%, transparent);
            cursor: pointer;
            transition: all 0.15s ease;
            white-space: nowrap;
        }
        .btn-save-all-plans:hover {
            background: color-mix(in srgb, var(--lime) 24%, transparent);
        }
        .plan-dirty-badge {
            display: inline-block;
            margin-left: 6px;
            font-size: 10px;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 999px;
            background: rgba(245, 158, 11, 0.16);
            color: #f59e0b;
            border: 1px solid rgba(245, 158, 11, 0.35);
            vertical-align: middle;
        }
        .btn-add-plan {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            background: var(--lime);
            color: var(--lime-contrast, #080b0d);
            font-weight: 800;
            font-size: 13.5px;
            padding: 10px 20px;
            border-radius: 9px;
            border: none;
            cursor: pointer;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.2);
            transition: transform 0.15s ease, filter 0.15s ease, box-shadow 0.15s ease;
            white-space: nowrap;
        }

        .btn-add-plan:hover {
            filter: brightness(1.08);
            transform: translateY(-1px);
            box-shadow: 0 4px 14px color-mix(in srgb, var(--lime) 30%, transparent);
        }

        .btn-add-plan:active {
            transform: translateY(0);
        }

        @media (max-width: 768px) {
            .plans-panel {
                padding: 16px 14px !important;
                border-radius: 12px !important;
            }

            .plans-header-row {
                display: flex !important;
                flex-direction: column !important;
                align-items: stretch !important;
                gap: 12px !important;
                margin-bottom: 16px !important;
                height: auto !important;
                min-height: 0 !important;
            }

            .plans-header-content {
                flex: 0 0 auto !important;
                width: 100% !important;
                height: auto !important;
                min-height: 0 !important;
            }

            .plans-header-title {
                font-size: 19px !important;
                line-height: 1.3 !important;
                margin-bottom: 4px !important;
            }

            .plans-header-desc {
                font-size: 12.5px !important;
                line-height: 1.4 !important;
            }

            .plans-header-actions {
                width: 100% !important;
                flex: 0 0 auto !important;
                margin: 0 !important;
            }

            .btn-add-plan {
                width: 100% !important;
                padding: 11px 16px !important;
                font-size: 14px !important;
                border-radius: 8px !important;
            }

            .plans-editor-grid {
                grid-template-columns: 1fr !important;
                gap: 14px !important;
            }

            .plan-edit-card {
                padding: 16px !important;
                border-radius: 14px !important;
            }

            .plan-title {
                font-size: 1.25rem !important;
            }
        }

        .plan-preview-link {
            font-size: 13px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .plans-editor-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
            gap: 24px;
            margin-top: 10px;
        }

        @media (min-width: 1080px) {
            .plans-editor-grid {
                grid-template-columns: repeat(3, 1fr);
            }
        }

        .plan-edit-card {
            background: #0f1512;
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 16px;
            padding: 24px;
            display: flex;
            flex-direction: column;
            transition: border-color 0.2s, box-shadow 0.2s, background-color 0.2s;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.25);
        }

        .plan-edit-card.popular-card {
            border: 2px solid var(--lime);
            box-shadow: 0 0 25px color-mix(in srgb, var(--lime) 18%, transparent);
            background: #111a15;
        }

        .card-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            padding-bottom: 16px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            min-height: 52px;
        }

        .plan-key-badge {
            display: inline-block;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 0.8px;
            color: var(--muted);
            background: rgba(255, 255, 255, 0.06);
            padding: 2px 7px;
            border-radius: 4px;
        }

        .plan-title {
            margin: 6px 0 0;
            font-size: 1.45rem;
            font-weight: 800;
            color: #f8fafc;
            line-height: 1.2;
        }

        .popular-badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            background: var(--lime);
            color: var(--lime-contrast, #080b0d);
            font-weight: 800;
            font-size: 11px;
            letter-spacing: 0.4px;
            padding: 4px 10px;
            border-radius: 999px;
            white-space: nowrap;
        }

        .badge-dot {
            font-size: 8px;
            line-height: 1;
        }

        .plan-edit-form {
            display: flex;
            flex-direction: column;
            flex: 1;
            gap: 14px;
            margin-top: 16px;
        }
        .plan-features-label {
            display: flex;
            flex-direction: column;
            flex: 1;
        }
        .plan-card-actions {
            display: flex;
            gap: 10px;
            align-items: center;
            margin-top: auto;
            padding-top: 6px;
        }

        .plan-label {
            display: block;
            font-size: 13px;
            color: var(--muted);
            font-weight: 600;
        }

        .field-hint {
            display: block;
            font-size: 11px;
            color: var(--muted);
            font-weight: 400;
            margin-top: 2px;
        }

        .plan-input {
            margin-top: 5px;
            width: 100%;
            box-sizing: border-box;
            background: rgba(0, 0, 0, 0.35);
            border: 1px solid rgba(255, 255, 255, 0.1);
            color: #f8fafc;
            border-radius: 8px;
            padding: 10px 12px;
            font-size: 14px;
            transition: border-color 0.2s, box-shadow 0.2s, background-color 0.2s;
        }

        .plan-input:focus {
            outline: none;
            border-color: var(--lime);
            background: rgba(0, 0, 0, 0.5);
            box-shadow: 0 0 0 3px color-mix(in srgb, var(--lime) 18%, transparent);
        }

        .price-input-wrap {
            position: relative;
            margin-top: 5px;
        }

        .currency-symbol {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--lime);
            font-weight: 800;
            font-size: 16px;
            pointer-events: none;
        }

        .price-input {
            margin-top: 0 !important;
            padding-left: 32px !important;
            font-weight: 700;
        }

        .popular-checkbox-label {
            display: flex;
            align-items: center;
            gap: 10px;
            cursor: pointer;
            padding: 11px 13px;
            border-radius: 8px;
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid var(--line);
            transition: background 0.2s, border-color 0.2s;
        }

        .popular-checkbox-label:hover {
            background: rgba(255, 255, 255, 0.06);
            border-color: rgba(255, 255, 255, 0.16);
        }

        .popular-checkbox {
            accent-color: var(--lime);
            width: 17px;
            height: 17px;
            cursor: pointer;
            margin: 0;
        }

        .popular-checkbox-text {
            font-size: 13px;
            color: #f8fafc;
            font-weight: 600;
        }

        .plan-textarea {
            resize: vertical;
            line-height: 1.5;
            font-family: inherit;
            min-height: 168px;
            flex: 1;
        }

        .plan-save-btn {
            width: 100%;
            padding: 12px;
            font-weight: 700;
            border-radius: 8px;
            font-size: 14px;
            background: var(--lime);
            color: var(--lime-contrast, #080b0d);
            border: none;
            cursor: pointer;
            transition: transform 0.15s ease, box-shadow 0.15s ease, filter 0.15s ease;
        }

        .plan-save-btn:hover {
            filter: brightness(1.08);
            transform: translateY(-1px);
            box-shadow: 0 4px 14px color-mix(in srgb, var(--lime) 35%, transparent);
        }

        .plan-save-btn:active {
            transform: translateY(0);
        }

        .plan-delete-btn:hover {
            background: rgba(239, 68, 68, 0.22) !important;
        }

        /* ========================================================
           LIGHT MODE OVERRIDES ([data-theme="light"])
           ======================================================== */
        [data-theme="light"] .plan-edit-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 20px -2px rgba(15, 23, 42, 0.05), 0 2px 6px -1px rgba(15, 23, 42, 0.03);
        }

        [data-theme="light"] .plan-edit-card.popular-card {
            background: #ffffff;
            border: 2px solid var(--lime);
            box-shadow: 0 10px 25px -3px color-mix(in srgb, var(--lime) 18%, transparent), 0 4px 6px -2px color-mix(in srgb, var(--lime) 6%, transparent);
        }

        [data-theme="light"] .card-header {
            border-bottom: 1px solid #e2e8f0;
        }

        [data-theme="light"] .plan-key-badge {
            background: #f1f5f9;
            color: #475569;
            border: 1px solid #e2e8f0;
        }

        [data-theme="light"] .plan-title {
            color: #0f172a;
        }

        [data-theme="light"] .popular-badge {
            background: #ecfccb;
            color: #365314;
        }

        [data-theme="light"] .plan-input {
            background: #ffffff;
            border-color: #cbd5e1;
            color: #0f172a;
        }

        [data-theme="light"] .plan-input:focus {
            background: #ffffff;
            border-color: var(--lime);
        }

        [data-theme="light"] .popular-checkbox-label {
            background: #f8fafc;
            border-color: #e2e8f0;
        }

        [data-theme="light"] .popular-checkbox-label:hover {
            background: #f1f5f9;
            border-color: #cbd5e1;
        }

        [data-theme="light"] .popular-checkbox-text {
            color: #0f172a;
        }

        [data-theme="light"] .plan-label {
            color: #475569;
        }
    </style>

    <script>
        function deletePlan(id) {
            Swal.fire({
                title: 'Delete Plan?',
                text: "This action cannot be undone.",
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Yes, delete',
                confirmButtonColor: '#ef4444',
                cancelButtonColor: 'var(--line)',
                background: 'var(--bg)',
                color: 'var(--ink)',
            }).then((result) => {
                if (result.isConfirmed) {
                    const form = document.createElement('form');
                    form.method = 'POST';
                    form.innerHTML = `
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="${id}">
                `;
                    document.body.appendChild(form);
                    form.submit();
                }
            });
        }

        function addPlan() {
            Swal.fire({
                title: 'Add New Plan',
                html: `
                <form id="addPlanForm" method="post" style="text-align: left; display: flex; flex-direction: column; gap: 12px; margin-top: 15px;">
                    <?= csrf_field() ?>
                    
                    <label style="display:block; color: var(--muted); font-size: 13.5px; font-weight: 600;">Plan name *
                        <input name="plan_name" class="form-control" placeholder="e.g. Monthly Basic" style="width: 100%; box-sizing: border-box; margin-top: 5px;" required>
                    </label>
                    
                    <div style="display:flex;gap:12px;">
                        <label style="display:block; flex:1; color: var(--muted); font-size: 13.5px; font-weight: 600;">Type *
                            <select name="plan_type" class="form-control" style="width: 100%; box-sizing: border-box; margin-top: 5px;" required>
                                <option value="monthly">Monthly</option>
                                <option value="quarterly">Quarterly</option>
                                <option value="annual">Annual</option>
                                <option value="custom">Custom</option>
                            </select>
                        </label>
                        <label style="display:block; flex:1; color: var(--muted); font-size: 13.5px; font-weight: 600;">Duration (days) *
                            <input name="duration_days" type="number" class="form-control" placeholder="30" style="width: 100%; box-sizing: border-box; margin-top: 5px;" required>
                        </label>
                    </div>
                    
                    <div style="display:flex; gap:12px;">
                        <label style="display:flex; flex-direction:column; flex:1; min-width:0; color: var(--muted); font-size: 13.5px; font-weight: 600;">
                            <span style="white-space: nowrap;">Price (PHP) *</span>
                            <input name="price" type="number" step="0.01" class="form-control" placeholder="0.00" style="width: 100%; box-sizing: border-box; margin-top: 5px;" required>
                        </label>
                    </div>
                    
                    <label style="display:block; color: var(--muted); font-size: 13.5px; font-weight: 600;">
                        Feature Bullet Points
                        <span style="font-size:11.5px; color:var(--muted); font-weight:normal; display:block; margin-top:2px;">(Enter one feature per line. Checkmarks ✓ will be auto-rendered)</span>
                        <textarea name="description" class="form-control" rows="5" style="width: 100%; box-sizing: border-box; resize: vertical; margin-top: 5px; font-family: inherit; font-size: 13px; line-height: 1.45;" placeholder="Full Gym Access&#10;Standard Class Bookings&#10;Locker Room Access"></textarea>
                    </label>
                    
                    <div style="display:flex; flex-direction:column; gap:8px; margin-top: 4px;">
                        <label class="check" style="display:flex; align-items:center; gap:8px; color: var(--ink); font-size: 13.5px; font-weight: 600; cursor: pointer;">
                            <input type="checkbox" name="is_popular" value="1" style="accent-color: var(--lime); width: 16px; height: 16px;"> Highlight as "Most Popular" Plan
                        </label>
                        <label class="check" style="display:flex; align-items:center; gap:8px; color: var(--ink); font-size: 13.5px; font-weight: 600; cursor: pointer;">
                            <input type="checkbox" name="is_active" value="1" checked style="accent-color: var(--lime); width: 16px; height: 16px;"> Active Plan
                        </label>
                    </div>
                </form>
            `,
                showCancelButton: true,
                confirmButtonText: 'Add Plan',
                confirmButtonColor: 'var(--lime)',
                cancelButtonColor: 'var(--line)',
                background: 'var(--bg)',
                color: 'var(--ink)',
                preConfirm: () => {
                    const form = document.getElementById('addPlanForm');
                    if (!form.plan_name.value || !form.duration_days.value || !form.price.value) {
                        Swal.showValidationMessage('Please fill all required fields');
                        return false;
                    }
                    form.submit();
                }
            });
        }

        // Save individual plan card via AJAX so edits in other cards are never lost on page reload
        function updateSaveAllButton() {
            const dirtyCount = document.querySelectorAll('.plan-edit-form.is-dirty').length;
            const saveAllBtn = document.getElementById('saveAllPlansBtn');
            if (saveAllBtn) {
                saveAllBtn.style.display = dirtyCount > 1 ? 'inline-flex' : 'none';
                const labelEl = saveAllBtn.querySelector('span');
                if (labelEl) labelEl.textContent = `Save All Changes (${dirtyCount})`;
            }
        }

        function markFormDirty(form, isDirty) {
            form.classList.toggle('is-dirty', isDirty);
            const card = form.closest('.plan-edit-card');
            if (card) {
                let badge = card.querySelector('.plan-dirty-badge');
                if (isDirty && !badge) {
                    const keyBadge = card.querySelector('.plan-key-badge');
                    if (keyBadge && keyBadge.parentElement) {
                        badge = document.createElement('span');
                        badge.className = 'plan-dirty-badge';
                        badge.textContent = 'Unsaved';
                        keyBadge.insertAdjacentElement('afterend', badge);
                    }
                } else if (!isDirty && badge) {
                    badge.remove();
                }
            }
            updateSaveAllButton();
        }

        async function savePlanForm(form, silent = false) {
            const btn = form.querySelector('.plan-save-btn');
            const origText = btn ? btn.textContent.trim() : 'Save Changes';
            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Saving...';
            }

            try {
                const fd = new FormData(form);
                fd.set('ajax', '1');
                const resp = await fetch('index.php?page=plans', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: fd
                });
                const data = await resp.json();
                if (!resp.ok || !data || !data.success) {
                    throw new Error((data && data.message) || 'Failed to save plan');
                }

                markFormDirty(form, false);
                const card = form.closest('.plan-edit-card');
                const titleEl = card ? card.querySelector('.plan-title') : null;
                if (titleEl && data.plan_name) {
                    titleEl.textContent = data.plan_name;
                }
                if (btn && data.plan_name) {
                    btn.textContent = `Save ${data.plan_name} Changes`;
                }

                if (!silent && typeof Swal !== 'undefined') {
                    Swal.fire({
                        toast: true,
                        position: 'top-end',
                        icon: 'success',
                        title: data.message || 'Membership plan updated.',
                        showConfirmButton: false,
                        timer: 2200,
                        timerProgressBar: true
                    });
                }
                return true;
            } catch (err) {
                if (btn) btn.textContent = origText;
                if (!silent && typeof Swal !== 'undefined') {
                    Swal.fire({ icon: 'error', title: 'Save Failed', text: err.message || 'Could not update plan.' });
                }
                return false;
            } finally {
                if (btn) btn.disabled = false;
            }
        }

        async function saveAllModifiedPlans() {
            const dirtyForms = Array.from(document.querySelectorAll('.plan-edit-form.is-dirty'));
            if (!dirtyForms.length) return;
            const saveAllBtn = document.getElementById('saveAllPlansBtn');
            if (saveAllBtn) saveAllBtn.disabled = true;

            let saved = 0;
            for (const form of dirtyForms) {
                if (await savePlanForm(form, true)) {
                    saved++;
                }
            }
            if (saveAllBtn) saveAllBtn.disabled = false;
            updateSaveAllButton();

            if (saved > 0 && typeof Swal !== 'undefined') {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: `${saved} membership plan${saved > 1 ? 's' : ''} saved.`,
                    showConfirmButton: false,
                    timer: 2400,
                    timerProgressBar: true
                });
            }
        }

        // Dynamic UI feedback when checking "Highlight as Most Popular Plan" & AJAX form handling
        document.addEventListener('DOMContentLoaded', () => {
            document.querySelectorAll('.plan-edit-form').forEach(form => {
                form.addEventListener('input', () => markFormDirty(form, true));
                form.addEventListener('change', () => markFormDirty(form, true));
                form.addEventListener('submit', function(e) {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                    savePlanForm(this, false);
                });
            });

            document.querySelectorAll('.plan-popular-toggle').forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    if (this.checked) {
                        // Uncheck all other cards' popular toggles
                        document.querySelectorAll('.plan-popular-toggle').forEach(other => {
                            if (other !== this) {
                                other.checked = false;
                                const otherCard = other.closest('.plan-edit-card');
                                if (otherCard) {
                                    otherCard.classList.remove('popular-card');
                                    const badge = otherCard.querySelector('.popular-badge');
                                    if (badge) badge.style.display = 'none';
                                }
                            }
                        });
                        const card = this.closest('.plan-edit-card');
                        if (card) {
                            card.classList.add('popular-card');
                            let badge = card.querySelector('.popular-badge');
                            if (badge) {
                                badge.style.display = 'inline-flex';
                            } else {
                                const header = card.querySelector('.card-header');
                                if (header) {
                                    const newBadge = document.createElement('span');
                                    newBadge.className = 'popular-badge';
                                    newBadge.innerHTML = '<span class="badge-dot">●</span> MOST POPULAR';
                                    header.appendChild(newBadge);
                                }
                            }
                        }
                    } else {
                        const card = this.closest('.plan-edit-card');
                        if (card) {
                            card.classList.remove('popular-card');
                            const badge = card.querySelector('.popular-badge');
                            if (badge) badge.style.display = 'none';
                        }
                    }
                });
            });
        });
    </script>
<?php
    render_footer();
}
