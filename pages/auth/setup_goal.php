<?php

declare(strict_types=1);

function setup_goal_page(): void
{
    require_once __DIR__ . '/../shared/workouts.php';
    define('AUTH_PAGE', true);

    $user = current_user();
    if (!$user) {
        redirect('login');
    }

    // Suppress conflicting "Welcome back" alert on onboarding goal setup
    if (isset($_SESSION['flash']['message']) && str_starts_with((string)$_SESSION['flash']['message'], 'Welcome back')) {
        unset($_SESSION['flash']);
    }

    if ($user['role'] !== 'member') {
        redirect('dashboard');
    }

    $profile = member_profile((int) $user['user_id']);
    if (!$profile) {
        redirect('setup_profile');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $goal = post('primary_goal');
        if (!$goal) {
            flash('Please select a primary goal.', 'danger');
            redirect(isset($_GET['edit']) ? 'setup_goal&edit=1' : 'setup_goal');
        }

        $secondaryFocusRaw = post('secondary_focus');
        $secondaryFocus = null;
        if (is_array($secondaryFocusRaw)) {
            $cleanFocus = array_slice(array_filter(array_map('trim', $secondaryFocusRaw)), 0, 2);
            $secondaryFocus = !empty($cleanFocus) ? implode(', ', $cleanFocus) : null;
        } elseif (is_string($secondaryFocusRaw) && trim($secondaryFocusRaw) !== '') {
            $secondaryFocus = trim($secondaryFocusRaw);
        }

        // Prevent metabolically conflicting Primary + Secondary goal pairs
        $hardConflictPairs = [
            ['Losing excess body fat', 'Gaining lean body mass', 'Losing excess body fat and Gaining lean body mass require opposite calorie targets. Choose "Reaching body recomposition" instead.'],
            ['Losing excess body fat', 'Reaching body recomposition', 'Reaching body recomposition already includes fat loss, so it cannot be paired with Losing excess body fat.'],
            ['Gaining lean body mass', 'Reaching body recomposition', 'Reaching body recomposition already includes lean muscle gain, so it cannot be paired with Gaining lean body mass.'],
        ];
        if ($secondaryFocus !== null) {
            foreach ($hardConflictPairs as [$gA, $gB, $errMsg]) {
                if (($goal === $gA && $secondaryFocus === $gB) || ($goal === $gB && $secondaryFocus === $gA)) {
                    flash($errMsg, 'danger');
                    redirect(isset($_GET['edit']) ? 'setup_goal&edit=1' : 'setup_goal');
                }
            }
        }

        $weeklyTarget = max(1, min(7, (int) (post('weekly_workout_target') ?: ($profile['weekly_workout_target'] ?? 3))));
        $durationMins = max(15, min(180, (int) (post('preferred_duration_mins') ?: ($profile['preferred_duration_mins'] ?? 45))));

        // Save primary goal, secondary focus, and schedule preferences into normalized tables
        $_POST['primary_goal'] = $goal;
        $_POST['secondary_focus'] = $secondaryFocus ?? '';
        $_POST['weekly_workout_target'] = $weeklyTarget;
        $_POST['preferred_duration_mins'] = $durationMins;

        save_member_profile((int) $user['user_id']);
        $profile = member_profile((int) $user['user_id'], true);
        // Save goal preferences and continue to Step 3: Setup Review
        // Plans will be generated only upon final review confirmation to prevent duplicate plans/notifications.
        flash('Goal saved! Please review your fitness profile before final confirmation.', 'success');
        redirect('setup_review');
    }

    if (!empty($profile['primary_goal']) && !isset($_GET['edit'])) {
        redirect('setup_review');
    }

    $goals = [
        'Aesthetic & Muscle Building Goals' => [
            'Building a visible six-pack' => 'Reducing body fat and hyper-trophying the abdominal wall muscles.',
            'Growing larger biceps and arms' => 'Targeting the upper arms using curls and tricep extensions.',
            'Developing a wide chest' => 'Performing press and fly movements to grow the pectoral muscles.',
            'Sculpting a V-tapered back' => 'Doing pull-ups and rows to widen the latissimus dorsi.',
            'Shaping the lower body' => 'Building muscular legs and glutes through squats and lunges.'
        ],
        'Athletic & Performance Goals' => [
            'Increasing maximum strength' => 'Lifting heavier weights in core movements like deadlifts.',
            'Boosting explosive power' => 'Training for higher vertical jumps and faster sprint speeds.',
            'Enhancing physical endurance' => 'Staying active longer without feeling tired or out of breath.',
            'Improving body flexibility' => 'Extending the range of motion in joints to move freely.'
        ],
        'Body Composition Goals' => [
            'Losing excess body fat' => 'Burning calories to lean out and reveal muscle definition.',
            'Gaining lean body mass' => 'Putting on healthy weight strictly through clean muscle tissue.',
            'Reaching body recomposition' => 'Losing fat and building muscle at the exact same time.'
        ],
        'Casual Lifestyle & Wellness Goals' => [
            'Casual / Flexible Lifestyle' => 'Balanced nutrition, sustainable energy, and moderate exercise without extreme dieting.'
        ]
    ];

    $goalIcons = [
        'Casual / Flexible Lifestyle' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="2" x2="6" y2="4"/><line x1="10" y1="2" x2="10" y2="4"/><line x1="14" y1="2" x2="14" y2="4"/></svg>',
        'Building a visible six-pack' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="4" width="16" height="16" rx="2"></rect><line x1="12" y1="4" x2="12" y2="20"></line><line x1="4" y1="10" x2="20" y2="10"></line><line x1="4" y1="15" x2="20" y2="15"></line></svg>',
        'Growing larger biceps and arms' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 5v14M18 5v14M6 12h12M3 8v8M21 8v8"/></svg>',
        'Developing a wide chest' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>',
        'Sculpting a V-tapered back' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4l8 16 8-16-8 4z"/></svg>',
        'Shaping the lower body' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="4" r="2"/><path d="M15 9l-3 4-3-4M9 13l-2 7M15 13l2 7"/></svg>',
        'Increasing maximum strength' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="4"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>',
        'Boosting explosive power' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>',
        'Enhancing physical endurance' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.42 4.58a5.4 5.4 0 0 0-7.65 0l-.77.78-.77-.78a5.4 5.4 0 0 0-7.65 7.65l.77.78L12 20.65l7.65-7.64.77-.78a5.4 5.4 0 0 0 0-7.65z"/><polyline points="3.5 12 8 12 10 8 13 16 15 12 20.5 12"/></svg>',
        'Improving body flexibility' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="5" r="2"/><path d="M5 20l4-7 3 3 5-7 3 2"/></svg>',
        'Losing excess body fat' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/></svg>',
        'Gaining lean body mass' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg>',
        'Reaching body recomposition' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 3h5v5M4 20L21 3M21 16v5h-5M15 15l6 6M4 4l5 5"/></svg>'
    ];

    $categoryMeta = [
        'Casual Lifestyle & Wellness Goals' => [
            'name' => 'Casual & Lifestyle',
            'desc' => 'Sustainable wellness, flexible nutrition, and active living.',
            'count' => 1,
            'icon' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="2" x2="6" y2="4"/><line x1="10" y1="2" x2="10" y2="4"/><line x1="14" y1="2" x2="14" y2="4"/></svg>'
        ],
        'Aesthetic & Muscle Building Goals' => [
            'name' => 'Muscle & Aesthetics',
            'desc' => 'Target hypertrophy, muscular definition, and aesthetic symmetry.',
            'count' => 5,
            'icon' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>'
        ],
        'Athletic & Performance Goals' => [
            'name' => 'Athletics & Power',
            'desc' => 'Build maximum strength, explosive power, speed, and endurance.',
            'count' => 4,
            'icon' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>'
        ],
        'Body Composition Goals' => [
            'name' => 'Weight & Body Composition',
            'desc' => 'Drop stubborn body fat, gain lean mass, or achieve body recomposition.',
            'count' => 3,
            'icon' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21.21 15.89A10 10 0 1 1 8 2.83"></path><path d="M22 12A10 10 0 0 0 12 2v10z"></path></svg>'
        ]
    ];

    $totalGoals = array_sum(array_map('count', $goals));

    render_header('Select Your Goal', null);
?>
    <link rel="stylesheet" href="<?= h(asset_url('css/pages/setup_goal.css')) ?>">

    <div class="split-login-viewport">
        <div class="split-login-frame goal-mode">
            <!-- Left Hero Showcase -->
            <div class="split-login-showcase">
                <!-- Decorative Dot Matrix SVG -->
                <svg class="showcase-decor-dots" width="70" height="70" viewBox="0 0 70 70" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <circle cx="10" cy="10" r="2.5" fill="#ffffff" />
                    <circle cx="26" cy="10" r="2.5" fill="#ffffff" />
                    <circle cx="42" cy="10" r="2.5" fill="#ffffff" />
                    <circle cx="58" cy="10" r="2.5" fill="#ffffff" />
                    <circle cx="10" cy="26" r="2.5" fill="#ffffff" />
                    <circle cx="26" cy="26" r="2.5" fill="#ffffff" />
                    <circle cx="42" cy="26" r="2.5" fill="#ffffff" />
                    <circle cx="58" cy="26" r="2.5" fill="#ffffff" />
                    <circle cx="10" cy="42" r="2.5" fill="#ffffff" />
                    <circle cx="26" cy="42" r="2.5" fill="#ffffff" />
                    <circle cx="42" cy="42" r="2.5" fill="#ffffff" />
                    <circle cx="58" cy="42" r="2.5" fill="#ffffff" />
                    <circle cx="10" cy="58" r="2.5" fill="#ffffff" />
                    <circle cx="26" cy="58" r="2.5" fill="#ffffff" />
                    <circle cx="42" cy="58" r="2.5" fill="#ffffff" />
                    <circle cx="58" cy="58" r="2.5" fill="#ffffff" />
                </svg>

                <!-- Decorative Diagonal Speed Stripes SVG -->
                <svg class="showcase-decor-stripes" viewBox="0 0 260 260" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <polygon points="120,260 220,0 260,0 160,260" fill="url(#limeGradient1)" opacity="0.65" />
                    <polygon points="40,260 140,0 170,0 70,260" fill="url(#limeGradient2)" opacity="0.45" />
                    <polygon points="0,260 90,0 110,0 20,260" fill="url(#limeGradient1)" opacity="0.25" />
                    <defs>
                        <linearGradient id="limeGradient1" x1="0%" y1="100%" x2="100%" y2="0%">
                            <stop offset="0%" stop-color="#4d7c0f" />
                            <stop offset="50%" stop-color="#84cc16" />
                            <stop offset="100%" stop-color="#bef264" />
                        </linearGradient>
                        <linearGradient id="limeGradient2" x1="0%" y1="100%" x2="100%" y2="0%">
                            <stop offset="0%" stop-color="#3f6212" />
                            <stop offset="100%" stop-color="#a3e635" />
                        </linearGradient>
                    </defs>
                </svg>

                <div class="split-login-showcase-content">
                    <!-- Top Brand Header -->
                    <div class="showcase-brand">
                        <div class="showcase-brand-icon">
                            <img src="assets/images/favicon.png?v=2" alt="FitTrack" style="width: 100%; height: 100%; object-fit: contain; border-radius: 9px; display: block;">
                        </div>
                        <div class="showcase-brand-text">
                            <div class="showcase-brand-name">FIT<span>TRACK</span></div>
                            <div class="showcase-brand-tagline">Manage. Engage. Grow.</div>
                        </div>
                    </div>

                    <!-- Middle Headline & Copy -->
                    <div class="showcase-hero-copy">
                        <h1 class="showcase-title">
                            Fitness Ambition.
                            <span class="highlight">Customized Routine.</span>
                        </h1>
                        <p class="showcase-desc">
                            Select your main focus. FitTrack's recommendation engine will automatically configure your starter workout split and daily macro split.
                        </p>
                    </div>

                    <!-- Three Feature Items -->
                    <div class="showcase-features">
                        <div class="showcase-feature-item">
                            <div class="showcase-feature-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M6 5v14M18 5v14M6 12h12M3 8v8M21 8v8" />
                                </svg>
                            </div>
                            <div class="showcase-feature-body">
                                <h4>Tailored Exercise Structure</h4>
                                <p>Curated movements prioritizing your specific muscular or athletic targets.</p>
                            </div>
                        </div>

                        <div class="showcase-feature-item">
                            <div class="showcase-feature-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M21.21 15.89A10 10 0 1 1 8 2.83"></path>
                                    <path d="M22 12A10 10 0 0 0 12 2v10z"></path>
                                </svg>
                            </div>
                            <div class="showcase-feature-body">
                                <h4>Macro Distribution</h4>
                                <p>Balanced protein, carbohydrate, and fat ratios tuned for recovery.</p>
                            </div>
                        </div>

                        <div class="showcase-feature-item">
                            <div class="showcase-feature-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                    <line x1="18" y1="20" x2="18" y2="10"></line>
                                    <line x1="12" y1="20" x2="12" y2="4"></line>
                                    <line x1="6" y1="20" x2="6" y2="14"></line>
                                </svg>
                            </div>
                            <div class="showcase-feature-body">
                                <h4>Workout Plan Generation</h4>
                                <p>Your first 4-week starter guide is instantly populated to your profile.</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right Side Elevated Goal Card -->
            <div class="split-login-card-pane">
                <div class="split-login-card onboarding-card">
                    <div class="split-card-header">
                        <h2 class="split-card-title">Primary Goal</h2>
                        <p class="split-card-subtitle">Choose your focus for <span class="brand-highlight">FitTrack</span> starter plans</p>
                    </div>

                    <!-- Stepper Header -->
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid #e2e8f0;">
                        <span id="stepper-indicator-label" style="display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 700; color: #65a30d; text-transform: uppercase; letter-spacing: 0.05em;">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                <polyline points="20 6 9 17 4 12" />
                            </svg>
                            <span id="stepper-step-text">Step 2: Focus Track (1 of 2)</span>
                        </span>
                    </div>

                    <form method="post" action="index.php?page=setup_goal<?= isset($_GET['edit']) ? '&edit=1' : '' ?>" id="goal-form" class="split-card-form" novalidate onsubmit="const btn = document.getElementById('submit-goal-btn'); if (btn) { setTimeout(() => { btn.disabled = true; }, 10); btn.innerHTML = '<svg class=\'fitness-loader mini\' viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'2\' stroke-linecap=\'round\' stroke-linejoin=\'round\' style=\'margin-right:8px;\'><line x1=\'6\' y1=\'12\' x2=\'18\' y2=\'12\'></line><rect x=\'4\' y=\'8\' width=\'2\' height=\'8\' rx=\'1\'></rect><rect x=\'18\' y=\'8\' width=\'2\' height=\'8\' rx=\'1\'></rect><rect x=\'2\' y=\'10\' width=\'2\' height=\'4\' rx=\'1\'></rect><rect x=\'20\' y=\'10\' width=\'2\' height=\'4\' rx=\'1\'></rect></svg> GENERATING PLAN...'; }">
                        <?= csrf_field() ?>

                        <!-- Preserve profile schedule preferences as hidden fields -->
                        <?php
                        $initDays = max(2, min(5, (int)($profile['weekly_workout_target'] ?: 3)));
                        $initDuration = (int)($profile['preferred_duration_mins'] ?: 45);
                        ?>
                        <input type="hidden" name="weekly_workout_target" value="<?= $initDays ?>">
                        <input type="hidden" name="preferred_duration_mins" value="<?= $initDuration ?>">

                        <!-- STAGE 1: Pick Focus Area Track -->
                        <div class="goal-stage-pane active" id="goal-stage-1">
                            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px;">
                                <a href="index.php?page=setup_profile&amp;edit=1" class="stage2-back-btn" style="text-decoration: none;">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"></polyline></svg>
                                    <span>Profile Setup</span>
                                </a>
                                <span style="font-size: 11.5px; color: #64748b; font-weight: 600;">Measurements &amp; Routine</span>
                            </div>

                            <div class="stage-prompt">
                                Select a training track to explore targeted goals:
                            </div>

                            <!-- Instant Search across all goals -->
                            <div class="goal-toolbar" style="margin-bottom: 14px;">
                                <div class="goal-search-wrap">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="11" cy="11" r="8"></circle>
                                        <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                                    </svg>
                                    <input type="text" id="goal-search" placeholder="Quick search goals (e.g., strength, abs, fat loss)..." autocomplete="off">
                                </div>
                            </div>

                            <div class="focus-category-list" id="category-cards-list">
                                <?php foreach ($categoryMeta as $catKey => $meta): ?>
                                    <div class="focus-category-card" data-category="<?= htmlspecialchars($catKey, ENT_QUOTES) ?>" onclick="selectCategory('<?= htmlspecialchars($catKey, ENT_QUOTES) ?>')">
                                        <div class="focus-category-icon">
                                            <?= $meta['icon'] ?>
                                        </div>
                                        <div class="focus-category-info">
                                            <div class="focus-category-top">
                                                <span class="focus-category-title"><?= htmlspecialchars($meta['name']) ?></span>
                                                <span class="focus-category-badge"><?= $meta['count'] ?> Goal<?= (int)$meta['count'] === 1 ? '' : 's' ?></span>
                                            </div>
                                            <div class="focus-category-desc"><?= htmlspecialchars($meta['desc']) ?></div>
                                        </div>
                                        <div class="focus-category-arrow">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"></polyline></svg>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <?php if (isset($_GET['edit'])): ?>
                                <div style="margin-top: 14px;">
                                    <a href="index.php?page=setup_review" class="stage2-back-btn" style="text-decoration: none; display: flex; align-items: center; justify-content: center; gap: 6px; width: 100%; box-sizing: border-box; padding: 10px 14px; font-size: 13px; font-weight: 600; color: #475569; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; transition: all 0.2s ease;">
                                        <span>Back to Review</span>
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"></polyline></svg>
                                    </a>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- STAGE 2: Pick Specific Goal & Confirm -->
                        <div class="goal-stage-pane" id="goal-stage-2">
                            <div class="stage2-nav-bar">
                                <button type="button" class="stage2-back-btn" onclick="goToStage(1)">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"></polyline></svg>
                                    <span>All Tracks</span>
                                </button>
                            </div>

                            <div class="goals-selection-header">
                                <div>
                                    <span class="goals-selection-title">Select 1 or 2 goals</span>
                                    <span class="goals-selection-hint">(primary focus + optional 2nd goal)</span>
                                </div>
                                <span id="goals-counter-badge" class="goals-counter-pill">0 of 2 selected</span>
                            </div>

                            <!-- Stage 2 Quick Category Tabs -->
                            <div class="stage2-category-tabs" id="stage2-category-tabs" style="display: flex; gap: 6px; overflow-x: auto; padding-bottom: 6px; margin-bottom: 12px; scrollbar-width: none;">
                                <button type="button" class="stage2-cat-tab" data-cat="all" onclick="filterCategoryTab('all', this)" style="border: 1px solid #e2e8f0; background: #ffffff; padding: 4px 10px; border-radius: 999px; font-size: 11px; font-weight: 700; color: #475569; cursor: pointer; white-space: nowrap; transition: all 0.2s ease;">
                                    All Goals (<?= $totalGoals ?>)
                                </button>
                                <?php foreach ($categoryMeta as $catKey => $cMeta): ?>
                                    <button type="button" class="stage2-cat-tab" data-cat="<?= htmlspecialchars($catKey, ENT_QUOTES) ?>" onclick="filterCategoryTab('<?= htmlspecialchars($catKey, ENT_QUOTES) ?>', this)" style="border: 1px solid #e2e8f0; background: #ffffff; padding: 4px 10px; border-radius: 999px; font-size: 11px; font-weight: 700; color: #475569; cursor: pointer; white-space: nowrap; transition: all 0.2s ease;">
                                        <?= htmlspecialchars($cMeta['name']) ?>
                                    </button>
                                <?php endforeach; ?>
                            </div>

                            <!-- Interactive Goal Cards Grid (Compact, only 3-5 cards shown) -->
                            <div class="goals-grid" id="goals-grid">
                                <?php
                                $currentProfileGoal = (string)($profile['primary_goal'] ?? '');
                                $legacyMap = [
                                    'losing_weight'       => 'Losing excess body fat',
                                    'reducing_body_fat'   => 'Losing excess body fat',
                                    'increasing_strength' => 'Increasing maximum strength',
                                    'building_muscle'     => 'Gaining lean body mass',
                                    'improving_endurance' => 'Enhancing physical endurance',
                                    'casual'              => 'Casual / Flexible Lifestyle',
                                    'general_fitness'     => 'Casual / Flexible Lifestyle'
                                ];
                                $targetGoalName = $legacyMap[$currentProfileGoal] ?? $currentProfileGoal;
                                $curSecondaryGoal = (string)($profile['secondary_focus'] ?? '');
                                $curSecondaryGoal = $legacyMap[$curSecondaryGoal] ?? $curSecondaryGoal;
                                ?>
                                <?php foreach ($goals as $catName => $catGoals): ?>
                                    <?php foreach ($catGoals as $gName => $gDesc): ?>
                                        <?php
                                        $icon = $goalIcons[$gName] ?? '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/></svg>';
                                        $isPrimary = ($targetGoalName === $gName);
                                        $isSecondary = ($curSecondaryGoal === $gName && !$isPrimary);
                                        $cardClasses = [];
                                        if ($isPrimary) $cardClasses[] = 'selected selected-primary';
                                        elseif ($isSecondary) $cardClasses[] = 'selected selected-secondary';
                                        ?>
                                        <div class="goal-card <?= implode(' ', $cardClasses) ?>" 
                                             data-category="<?= htmlspecialchars($catName, ENT_QUOTES) ?>" 
                                             data-title="<?= strtolower(htmlspecialchars($gName, ENT_QUOTES)) ?>" 
                                             data-desc="<?= strtolower(htmlspecialchars($gDesc, ENT_QUOTES)) ?>"
                                             data-goal="<?= htmlspecialchars($gName, ENT_QUOTES) ?>"
                                             tabindex="0"
                                             role="button"
                                             aria-pressed="<?= ($isPrimary || $isSecondary) ? 'true' : 'false' ?>">
                                            <div class="goal-icon-box">
                                                <?= $icon ?>
                                            </div>
                                            <div class="goal-content">
                                                <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                                                    <span class="goal-title"><?= htmlspecialchars($gName) ?></span>
                                                    <span class="goal-rank-badge primary-badge">PRIMARY</span>
                                                    <span class="goal-rank-badge secondary-badge">SECONDARY</span>
                                                </div>
                                                <div class="goal-desc"><?= htmlspecialchars($gDesc) ?></div>
                                            </div>
                                            <div class="goal-check-indicator">
                                                <span class="goal-rank-num"><?= $isPrimary ? '1' : ($isSecondary ? '2' : '') ?></span>
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor">
                                                    <polyline points="20 6 9 17 4 12" />
                                                </svg>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endforeach; ?>

                                <div class="goal-no-results" id="no-results-box">
                                    No goals match your search. Try another keyword or clear the search.
                                </div>
                            </div>

                            <!-- Hidden inputs storing the primary and optional secondary selected goals -->
                            <input type="hidden" name="primary_goal" id="input_primary_goal" value="<?= h($targetGoalName) ?>" required>
                            <input type="hidden" name="secondary_focus" id="input_secondary_focus" value="<?= h($curSecondaryGoal) ?>">

                            <!-- Pre-calibrated schedule reminder from profile setup -->
                            <div class="schedule-preset-badge">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/>
                                    <line x1="16" y1="2" x2="16" y2="6"/>
                                    <line x1="8" y1="2" x2="8" y2="6"/>
                                    <line x1="3" y1="10" x2="21" y2="10"/>
                                </svg>
                                <span>Pre-calibrated routine: <strong><?= $initDays ?> days/week &bull; ~<?= $initDuration ?> min sessions</strong></span>
                            </div>

                            <!-- Live Selected Goal Confirmation Box -->
                            <div class="goal-selected-callout">
                                <span style="color: #64748b;">Selected Goal:</span>
                                <strong style="color: var(--lime);" id="selected-goal-display">None chosen yet</strong>
                            </div>

                            <!-- Action button on Stage 2: Save & continue directly to review -->
                            <div style="display: flex; flex-direction: column; gap: 10px; margin-top: 14px;">
                                <button type="submit" class="split-submit-btn" id="submit-goal-btn" disabled style="opacity: 0.6; cursor: not-allowed;">
                                    <span>Save &amp; Continue to Review</span>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                        <line x1="5" y1="12" x2="19" y2="12"></line>
                                        <polyline points="12 5 19 12 12 19"></polyline>
                                    </svg>
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <?php
    $goalHm = ((float)($profile['height_cm'] ?? 0)) / 100.0;
    $goalWkg = (float)($profile['weight_kg'] ?? 0);
    $goalBmi = ($goalHm > 0 && $goalWkg > 0) ? round($goalWkg / ($goalHm * $goalHm), 1) : null;
    ?>
    <script>
        window.SETUP_GOAL_BMI = <?= json_encode($goalBmi) ?>;
    </script>
    <script src="<?= h(asset_url('js/pages/setup_goal.js')) ?>"></script>
<?php
    render_footer();
}
