/**
 * Member Workout Planner & Player Controller
 * Extracted from my_workout.php
 */

const FT_WORKOUT_CONFIG = window.WORKOUT_CONFIG || {};
const CURRENT_USER_ID = FT_WORKOUT_CONFIG.userId || 0;
const PLAN_ID = FT_WORKOUT_CONFIG.planId || 0;
const TODAY_DATE = FT_WORKOUT_CONFIG.todayDate || '';
const CSRF_TOKEN = FT_WORKOUT_CONFIG.csrfToken || (document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '');
const CALENDAR_DATA = FT_WORKOUT_CONFIG.calendarData || {};
let selectedDate = FT_WORKOUT_CONFIG.initialSelectedDate || '';

                // Live player state
                let liveExercises = [];
                let currentExIndex = 0;
                let currentSet = 1;
                let currentSetWeights = [];
                let skipWeightPromptExId = null;
                let restTimer = null;

                function getLiveWorkoutStorageKey() {
                    return `ft_live_workout_${PLAN_ID}_${TODAY_DATE}`;
                }

                function saveLiveWorkoutState(isOpen = true) {
                    try {
                        const activeEx = liveExercises[currentExIndex];
                        if (!activeEx) return;
                        localStorage.setItem(getLiveWorkoutStorageKey(), JSON.stringify({
                            exerciseId: activeEx.exercise_id,
                            currentSet,
                            currentSetWeights,
                            skipWeightPromptExId,
                            workoutElapsedSeconds: workoutElapsedSeconds || 0,
                            isOpen: Boolean(isOpen),
                            updatedAt: Date.now()
                        }));
                    } catch (e) {}
                }

                function loadLiveWorkoutState() {
                    try {
                        const raw = localStorage.getItem(getLiveWorkoutStorageKey());
                        if (!raw) return null;
                        const parsed = JSON.parse(raw);
                        return (parsed && typeof parsed === 'object') ? parsed : null;
                    } catch (e) {
                        return null;
                    }
                }

                function clearLiveWorkoutState() {
                    try {
                        localStorage.removeItem(getLiveWorkoutStorageKey());
                    } catch (e) {}
                }

                function selectDate(dateStr) {
                    if (!CALENDAR_DATA[dateStr]) return;
                    selectedDate = dateStr;

                    // Update calendar day selected styling
                    document.querySelectorAll('.cal-day-cell').forEach(cell => {
                        cell.classList.remove('is-selected');
                    });
                    const targetCell = document.getElementById('cal-cell-' + dateStr);
                    if (targetCell) {
                        targetCell.classList.add('is-selected');
                    }

                    renderWorkoutDetails(dateStr);
                }

                function renderWorkoutDetails(dateStr) {
                    const day = CALENDAR_DATA[dateStr];
                    const container = document.getElementById('selected-workout-card');
                    if (!day || !container) return;

                    let statusBadgeHtml = '';
                    if (day.status === 'completed') {
                        statusBadgeHtml = '<span class="workout-status-pill" style="background: rgba(45,240,165,0.15); color: #2df0a5; border: 1px solid rgba(45,240,165,0.3);">&#10003; Completed</span>';
                    } else if (day.status === 'missed') {
                        statusBadgeHtml = '<span class="workout-status-pill" style="background: rgba(239,68,68,0.15); color: #ef4444; border: 1px solid rgba(239,68,68,0.3);">! Missed</span>';
                    } else if (day.isToday) {
                        statusBadgeHtml = '<span class="workout-status-pill" style="background: color-mix(in srgb, var(--lime) 15%, transparent); color: var(--lime); border: 1px solid color-mix(in srgb, var(--lime) 30%, transparent);">Today\'s Workout</span>';
                    } else if (day.isFuture && day.hasWorkout) {
                        statusBadgeHtml = '<span class="workout-status-pill" style="background: var(--panel-soft); color: var(--muted); border: 1px solid var(--line);">&#9679; Scheduled</span>';
                    } else {
                        statusBadgeHtml = '<span class="workout-status-pill" style="background: var(--panel-soft); color: var(--muted); border: 1px solid var(--line);">&mdash; Rest Day</span>';
                    }

                    let actionBannerHtml = '';
                    if (day.hasWorkout) {
                        if (day.isToday) {
                            if (day.allDone) {
                                actionBannerHtml = `
                                    <div class="callout-completed">
                                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                                        <div>
                                            <strong style="font-size: 15px; display: block;">Workout Complete!</strong>
                                            <span style="font-size: 13px; opacity: 0.85;">You crushed all your assigned exercises for today.</span>
                                        </div>
                                    </div>
                                `;
                            } else {
                                const pendingCount = day.exercises.filter(e => !e.is_completed).length;
                                actionBannerHtml = `
                                    <div class="workout-action-banner">
                                        <button onclick="startLiveWorkoutForToday()" class="btn-live-workout">
                                            <span class="pulse-dot"></span>
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor">
                                                <polygon points="5 3 19 12 5 21 5 3"></polygon>
                                            </svg>
                                            <span>${day.completedCount > 0 ? 'Resume Live Workout' : 'Start Live Workout'} (${pendingCount} remaining)</span>
                                        </button>
                                    </div>
                                `;
                            }
                        } else if (day.isPast) {
                            if (day.allDone) {
                                actionBannerHtml = `
                                    <div class="callout-completed">
                                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                                        <div>
                                            <strong>Workout Finished</strong> &bull; Completed on ${escapeHtml(day.formattedDate)}
                                        </div>
                                    </div>
                                `;
                            } else {
                                actionBannerHtml = `
                                    <div class="callout-missed">
                                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                                        <div>
                                            <strong>Workout Missed</strong> &bull; Scheduled for ${escapeHtml(day.formattedDate)}
                                        </div>
                                    </div>
                                `;
                            }
                        } else if (day.isFuture) {
                            actionBannerHtml = `
                                <div class="callout-future">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                    <div>
                                        <strong>Upcoming Workout</strong> &bull; Unlocks on ${escapeHtml(day.formattedDate)}
                                    </div>
                                </div>
                            `;
                        }
                    }

                    // Exercises list HTML
                    let exercisesHtml = '';
                    if (!day.hasWorkout) {
                        // Look for next scheduled workout day in the calendar data
                        let nextWorkoutDay = null;
                        const allDates = Object.keys(CALENDAR_DATA).sort();
                        const currentIndex = allDates.indexOf(day.date);
                        if (currentIndex !== -1) {
                            for (let i = currentIndex + 1; i < allDates.length; i++) {
                                const candidate = CALENDAR_DATA[allDates[i]];
                                if (candidate && candidate.hasWorkout) {
                                    nextWorkoutDay = candidate;
                                    break;
                                }
                            }
                        }

                        // Check if any day in the month has workouts at all
                        const hasAnyWorkout = allDates.some(dt => CALENDAR_DATA[dt] && CALENDAR_DATA[dt].hasWorkout);

                        let nextWorkoutHtml = '';
                        if (nextWorkoutDay) {
                            const exTags = (nextWorkoutDay.exercises || []).slice(0, 4).map(ex => `<span class="nwp-tag">${escapeHtml(ex.name)}</span>`).join('');
                            const moreTag = (nextWorkoutDay.exercises && nextWorkoutDay.exercises.length > 4) ? `<span class="nwp-tag-more">+${nextWorkoutDay.exercises.length - 4} more</span>` : '';

                            nextWorkoutHtml = `
                                <div class="next-workout-preview-card">
                                    <div class="nwp-header">
                                        <div class="nwp-pill">
                                            <span class="nwp-dot"></span>
                                            <span>Next Scheduled Workout</span>
                                        </div>
                                        <span class="nwp-date">${escapeHtml(nextWorkoutDay.formattedDate)}</span>
                                    </div>
                                    <div class="nwp-body">
                                        <div class="nwp-title-row">
                                            <h4 class="nwp-focus-title">${escapeHtml(nextWorkoutDay.focusTitle)}</h4>
                                            <span class="nwp-meta-badge">${nextWorkoutDay.scheduledCount} Exercises &bull; ~${nextWorkoutDay.estDurationMinutes} mins</span>
                                        </div>
                                        <div class="nwp-exercise-tags">
                                            ${exTags}
                                            ${moreTag}
                                        </div>
                                    </div>
                                    <div class="nwp-footer">
                                        <button type="button" class="btn-preview-next-workout" onclick="selectDate('${nextWorkoutDay.date}')">
                                            <span>Preview ${escapeHtml(nextWorkoutDay.dayName)}'s Workout</span>
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg>
                                        </button>
                                    </div>
                                </div>
                            `;
                        } else if (!hasAnyWorkout) {
                            nextWorkoutHtml = `
                                <div class="callout-empty-routine">
                                    <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="var(--orange, #f59e0b)" stroke-width="2" style="margin-bottom: 8px;">
                                        <circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line>
                                    </svg>
                                    <h4 style="margin: 0 0 6px; font-size: 15px; color: var(--ink);">No Exercises in this Routine</h4>
                                    <p style="margin: 0 auto; font-size: 13.5px; color: var(--muted); max-width: 460px; line-height: 1.5; text-align: center;">Your routine does not have exercises scheduled yet. Use the 'Regenerate Plan' button at the top to build your routine.</p>
                                </div>
                            `;
                        }

                        exercisesHtml = `
                            <div class="callout-rest">
                                <svg width="38" height="38" viewBox="0 0 24 24" fill="none" stroke="var(--lime)" stroke-width="1.75" style="margin-bottom: 10px; opacity: 0.9;">
                                    <path d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83"/>
                                </svg>
                                <h4 style="font-size: 16px; color: var(--ink); margin: 0 0 6px 0;">Rest &amp; Recovery Day</h4>
                                <p style="margin: 0; font-size: 13px; max-width: 340px; margin: 0 auto; line-height: 1.45;">Your muscles rebuild and recover on rest days. Stay hydrated, eat clean, and prioritize good sleep!</p>
                            </div>
                            ${nextWorkoutHtml}
                        `;
                    } else {
                        // Group exercises by workout phase in execution order for a clean, scannable accordion layout
                        const phaseOrder = ['Warm-Up', 'Main Workout', 'Cardio & Conditioning', 'Cooldown & Stretch'];
                        const phaseMeta = {
                            'Warm-Up': { dot: '#0284c7', bg: 'rgba(56, 189, 248, 0.10)', border: 'rgba(56, 189, 248, 0.28)', text: '#0284c7', defaultOpen: false },
                            'Main Workout': { dot: '#65a30d', bg: 'rgba(132, 204, 22, 0.10)', border: 'rgba(132, 204, 22, 0.28)', text: 'var(--lime-dark, #4d7c0f)', defaultOpen: true },
                            'Cardio & Conditioning': { dot: '#d97706', bg: 'rgba(245, 158, 11, 0.10)', border: 'rgba(245, 158, 11, 0.28)', text: '#b45309', defaultOpen: false },
                            'Cooldown & Stretch': { dot: '#7e22ce', bg: 'rgba(168, 85, 247, 0.10)', border: 'rgba(168, 85, 247, 0.26)', text: '#7e22ce', defaultOpen: false },
                        };

                        const grouped = {};
                        day.exercises.forEach((ex, idx) => {
                            const p = (ex.phase && ex.phase.trim()) ? ex.phase.trim() : 'Main Workout';
                            if (!grouped[p]) grouped[p] = [];
                            grouped[p].push({ ex, idx });
                        });

                        const presentPhases = phaseOrder.filter(p => grouped[p] && grouped[p].length > 0);
                        Object.keys(grouped).forEach(p => {
                            if (!presentPhases.includes(p)) presentPhases.push(p);
                        });
                        const singlePhaseOnly = presentPhases.length <= 1;

                        exercisesHtml = `
                            <style>
                                .workout-phase-stack { display: flex; flex-direction: column; gap: 10px; }
                                .workout-phase-group {
                                    border: 1px solid var(--line, rgba(148,163,184,0.22));
                                    border-radius: 12px;
                                    background: var(--panel, transparent);
                                    overflow: hidden;
                                }
                                .workout-phase-summary {
                                    list-style: none;
                                    cursor: pointer;
                                    padding: 10px 14px;
                                    display: flex;
                                    align-items: center;
                                    justify-content: space-between;
                                    gap: 10px;
                                    user-select: none;
                                    background: var(--panel-soft, rgba(148,163,184,0.06));
                                    transition: background 0.15s ease;
                                }
                                .workout-phase-summary::-webkit-details-marker { display: none; }
                                .workout-phase-summary:hover { background: var(--panel-soft, rgba(148,163,184,0.12)); }
                                .workout-phase-left { display: flex; align-items: center; gap: 8px; min-width: 0; }
                                .workout-phase-dot { width: 8px; height: 8px; border-radius: 999px; flex-shrink: 0; }
                                .workout-phase-title { font-size: 12.5px; font-weight: 800; color: var(--ink); letter-spacing: 0.01em; }
                                .workout-phase-right { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
                                .workout-phase-pill {
                                    font-size: 11px;
                                    font-weight: 700;
                                    padding: 2px 8px;
                                    border-radius: 999px;
                                    border: 1px solid;
                                    white-space: nowrap;
                                }
                                .workout-phase-chevron {
                                    color: var(--muted);
                                    transition: transform 0.18s ease;
                                    flex-shrink: 0;
                                }
                                .workout-phase-group[open] .workout-phase-chevron { transform: rotate(180deg); }
                                .workout-phase-body {
                                    padding: 8px 10px 10px;
                                    display: flex;
                                    flex-direction: column;
                                    gap: 7px;
                                    border-top: 1px solid var(--line, rgba(148,163,184,0.16));
                                }
                                .workout-phase-body .exercise-item-card {
                                    padding: 10px 12px;
                                    margin: 0;
                                }
                                button.btn-guide-safety {
                                    display: inline-flex !important;
                                    align-items: center;
                                    gap: 4px;
                                    border: 1px solid var(--line, rgba(148,163,184,0.28)) !important;
                                    background: var(--panel-soft, rgba(148,163,184,0.08)) !important;
                                    color: var(--ink) !important;
                                    font-size: 11px !important;
                                    font-weight: 700 !important;
                                    line-height: 1.2 !important;
                                    min-height: 0 !important;
                                    height: auto !important;
                                    padding: 4px 9px !important;
                                    border-radius: 999px !important;
                                    box-shadow: none !important;
                                    transform: none !important;
                                    cursor: pointer;
                                    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
                                }
                                button.btn-guide-safety:hover,
                                button.btn-guide-safety:focus-visible {
                                    background: rgba(132, 204, 22, 0.12) !important;
                                    border-color: rgba(101, 163, 13, 0.55) !important;
                                    color: var(--lime-dark, #4d7c0f) !important;
                                    box-shadow: none !important;
                                    transform: none !important;
                                }
                                .workout-phase-toolbar {
                                    display: flex;
                                    justify-content: flex-end;
                                    margin-bottom: 6px;
                                }
                                button.btn-toggle-all-phases {
                                    border: 1px solid transparent !important;
                                    background: transparent !important;
                                    color: var(--lime-dark, #65a30d) !important;
                                    font-size: 11.5px !important;
                                    font-weight: 700 !important;
                                    line-height: 1.2 !important;
                                    min-height: 0 !important;
                                    height: auto !important;
                                    padding: 4px 8px !important;
                                    border-radius: 8px !important;
                                    box-shadow: none !important;
                                    transform: none !important;
                                    cursor: pointer;
                                    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
                                }
                                button.btn-toggle-all-phases:hover,
                                button.btn-toggle-all-phases:focus-visible {
                                    background: rgba(132, 204, 22, 0.10) !important;
                                    border-color: rgba(101, 163, 13, 0.28) !important;
                                    color: var(--lime-dark, #4d7c0f) !important;
                                    box-shadow: none !important;
                                    transform: none !important;
                                    text-decoration: none;
                                }
                            </style>
                            ${!singlePhaseOnly ? `
                                <div class="workout-phase-toolbar">
                                    <button type="button" class="btn-toggle-all-phases" id="btn-toggle-all-phases" onclick="toggleAllWorkoutPhases(this)">Expand All Phases</button>
                                </div>
                            ` : ''}
                            <div class="workout-phase-stack">
                        `;

                        presentPhases.forEach((phaseName) => {
                            const items = grouped[phaseName];
                            const pm = phaseMeta[phaseName] || phaseMeta['Main Workout'];
                            const phaseDone = items.filter(x => x.ex.is_completed).length;
                            const phaseSec = items.reduce((acc, x) => acc + (parseInt(x.ex.est_seconds, 10) || 180), 0);
                            const phaseMins = Math.max(1, Math.round(phaseSec / 60));
                            const isOpen = singlePhaseOnly || pm.defaultOpen;

                            let cardsHtml = '';
                            items.forEach(({ ex, idx }) => {
                                const isComp = ex.is_completed;
                                let completeBtnHtml = '';
                                if (day.isToday && !isComp) {
                                    completeBtnHtml = `<button type="button" class="btn-mark-exercise" onclick="quickCompleteExercise(${ex.exercise_id})">Complete</button>`;
                                } else if (isComp) {
                                    completeBtnHtml = `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#2df0a5" stroke-width="3" style="flex-shrink:0;"><polyline points="20 6 9 17 4 12"/></svg>`;
                                }

                                const equipLabel = (ex.equipment && ex.equipment.trim()) ? ex.equipment.trim() : 'Bodyweight';
                                const catLabel = (ex.category && ex.category.trim())
                                    ? ex.category.trim().replace(/\b\w/g, c => c.toUpperCase())
                                    : 'Strength';
                                const hasGuide = Boolean(
                                    (ex.instructions && ex.instructions.trim()) ||
                                    (ex.notes && ex.notes.trim()) ||
                                    (ex.safety_notes && ex.safety_notes.trim()) ||
                                    (ex.contraindications && ex.contraindications.trim())
                                );

                                cardsHtml += `
                                    <div class="exercise-item-card ${isComp ? 'is-completed' : ''}">
                                        <div class="exercise-item-info">
                                            <div class="exercise-idx-badge">${idx + 1}</div>
                                            <div class="exercise-details-wrap">
                                                <div style="display:flex; flex-wrap:wrap; align-items:center; gap:5px; margin-bottom:3px;">
                                                    <h4 class="exercise-name-title" style="margin:0; font-size:13.5px;">${escapeHtml(ex.name)}</h4>
                                                    <span style="font-size:10.5px; font-weight:700; padding:1px 7px; border-radius:999px; border:1px solid var(--line, rgba(148,163,184,0.28)); background:var(--panel-soft, rgba(148,163,184,0.08)); color:var(--ink);">${escapeHtml(equipLabel)}</span>
                                                    <span style="font-size:10.5px; font-weight:600; padding:1px 7px; border-radius:999px; color:var(--muted);">${escapeHtml(catLabel)}</span>
                                                </div>
                                                <div class="exercise-specs-text" style="display:flex; flex-wrap:wrap; align-items:center; gap:6px; row-gap:4px;">
                                                    <span>
                                                        ${ex.sets} Sets &times; ${escapeHtml(ex.reps)}
                                                        ${ex.target_weight_kg ? ` &bull; <strong style="color:var(--orange, #f59e0b);">${ex.target_weight_kg} kg</strong>` : ''}
                                                        ${ex.rest_seconds > 0 ? ` &bull; Rest ${ex.rest_seconds}s` : ''}
                                                        ${ex.tempo ? ` &bull; <span style="color:var(--lime); font-weight:600;">⚡ ${escapeHtml(ex.tempo)}</span>` : ''}
                                                        ${ex.rpe ? ` &bull; <span style="color:var(--orange, #f59e0b); font-weight:600;">🔥 ${escapeHtml(ex.rpe)}</span>` : ''}
                                                    </span>
                                                    ${hasGuide ? `
                                                        <button type="button" class="btn-guide-safety" onclick="showExerciseNotesModal('${day.date}', ${idx})" title="View execution steps, safety precautions & contraindications">
                                                            <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="var(--lime-dark, #65a30d)" stroke-width="2.4"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                                                            <span>Guide &amp; Safety</span>
                                                        </button>
                                                    ` : ''}
                                                </div>
                                            </div>
                                        </div>
                                        <div>
                                            ${completeBtnHtml}
                                        </div>
                                    </div>
                                `;
                            });

                            exercisesHtml += `
                                <details class="workout-phase-group" ${isOpen ? 'open' : ''}>
                                    <summary class="workout-phase-summary">
                                        <span class="workout-phase-left">
                                            <span class="workout-phase-dot" style="background: ${pm.dot};"></span>
                                            <span class="workout-phase-title">${escapeHtml(phaseName)}</span>
                                        </span>
                                        <span class="workout-phase-right">
                                            <span class="workout-phase-pill" style="background:${pm.bg}; border-color:${pm.border}; color:${pm.text};">
                                                ${items.length} ${items.length === 1 ? 'exercise' : 'exercises'} &middot; ~${phaseMins}m${phaseDone > 0 ? ` &middot; ${phaseDone}/${items.length} done` : ''}
                                            </span>
                                            <svg class="workout-phase-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 12 15 18 9"/></svg>
                                        </span>
                                    </summary>
                                    <div class="workout-phase-body">
                                        ${cardsHtml}
                                    </div>
                                </details>
                            `;
                        });

                        exercisesHtml += '</div>';
                    }

                    container.innerHTML = `
                        <div>
                            <div class="workout-card-top">
                                <div class="workout-date-row">
                                    <span class="workout-date-label">${escapeHtml(day.formattedDate)}</span>
                                    ${statusBadgeHtml}
                                </div>
                                <h3 class="workout-title-text">${escapeHtml(day.focusTitle)}</h3>
                                ${day.hasWorkout ? `
                                    <div class="workout-meta-line">
                                        <span class="workout-meta-item">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 4v16M10 4v16M6 12h4M14 4v16M18 4v16M14 12h4"/></svg>
                                            ${day.scheduledCount} Exercises
                                        </span>
                                        <span class="workout-meta-item">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                            ~${day.estDurationMinutes} mins
                                        </span>
                                        <span class="workout-meta-item">
                                            <span style="color:var(--lime);font-weight:700;">${day.completedCount}/${day.scheduledCount}</span> Done
                                        </span>
                                    </div>
                                ` : ''}
                            </div>
                            ${actionBannerHtml}
                            <div style="margin-top: 14px;">
                                <h4 style="font-size: 13px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: 0.05em; margin: 0 0 10px 0;">
                                    ${day.hasWorkout ? 'Assigned Exercises' : 'Day Summary'}
                                </h4>
                                ${exercisesHtml}
                            </div>
                        </div>
                    `;
                }

                function toggleAllWorkoutPhases(btn) {
                    const groups = Array.from(document.querySelectorAll('#selected-workout-card .workout-phase-group'));
                    if (!groups.length) return;
                    const anyClosed = groups.some(g => !g.open);
                    groups.forEach(g => { g.open = anyClosed; });
                    if (btn) {
                        btn.textContent = anyClosed ? 'Collapse Optional Phases' : 'Expand All Phases';
                    }
                }
                window.toggleAllWorkoutPhases = toggleAllWorkoutPhases;

                function showExerciseNotesModal(dateStr, idx) {

                    const day = CALENDAR_DATA[dateStr];

                    if (!day || !day.exercises || !day.exercises[idx]) return;

                    openNotesModalForExercise(day.exercises[idx]);

                }

                window.showExerciseNotesModal = showExerciseNotesModal;



                function showLivePlayerNotesModal() {

                    if (!liveExercises || !liveExercises[currentExIndex]) return;

                    openNotesModalForExercise(liveExercises[currentExIndex]);

                }

                window.showLivePlayerNotesModal = showLivePlayerNotesModal;



                function openNotesModalForExercise(ex) {

                    if (!ex) return;

                    

                    let chipsHtml = `

                        <span class="ex-modal-chip lime"><strong>${ex.sets}</strong> Sets &times; <strong>${escapeHtml(ex.reps)}</strong></span>

                        ${ex.target_weight_kg ? `<span class="ex-modal-chip orange"><strong>${ex.target_weight_kg} kg</strong></span>` : ''}

                        ${ex.rest_seconds > 0 ? `<span class="ex-modal-chip">Rest ${ex.rest_seconds}s</span>` : ''}

                        <span class="ex-modal-chip">Equip: <strong>${escapeHtml((ex.equipment && ex.equipment.trim()) ? ex.equipment.trim() : 'Bodyweight')}</strong></span>

                        ${ex.phase ? `<span class="ex-modal-chip">${escapeHtml(ex.phase)}</span>` : ''}

                        ${ex.muscle_group ? `<span class="ex-modal-chip">${escapeHtml(ex.muscle_group)}</span>` : ''}

                        ${ex.category ? `<span class="ex-modal-chip">${escapeHtml(ex.category)}</span>` : ''}

                        ${ex.tempo ? `<span class="ex-modal-chip">⚡ ${escapeHtml(ex.tempo)}</span>` : ''}

                        ${ex.rpe ? `<span class="ex-modal-chip">🔥 ${escapeHtml(ex.rpe)}</span>` : ''}

                    `;



                    let skipRemainingChecked = false;
                    const hasRemainingSets = currentSet < totalSets;

                    Swal.fire({

                        title: `<div style="display:flex; align-items:center; gap:8px; justify-content:center; font-size:1.15rem; font-weight:700;">

                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--lime)" stroke-width="2.5"><path d="M6 4v16M10 4v16M6 12h4M14 4v16M18 4v16M14 12h4"/></svg>

                            <span>${escapeHtml(ex.name)}</span>

                        </div>`,

                        html: `

                            <div style="text-align: left; display: flex; flex-direction: column; gap: 12px;">

                                <div class="ex-modal-chips-row">

                                    ${chipsHtml}

                                </div>

                                ${(() => {
                                    const normalizeText = (s) => (s || '').replace(/\s+/g, ' ').trim();
                                    const normNotes = normalizeText(ex.notes);
                                    const normInstructions = normalizeText(ex.instructions);
                                    const hasDifferentCue = Boolean(normNotes && normInstructions && normNotes !== normInstructions);
                                    return hasDifferentCue ? `
                                        <div style="padding: 10px 14px; background: rgba(255,255,255,0.03); border-left: 3px solid var(--lime); border-radius: 6px; margin-bottom: 4px;">
                                            <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--lime); margin-bottom: 4px;">Coach's Form Cue</div>
                                            <div style="font-size: 13px; color: var(--ink); line-height: 1.4;">"${escapeHtml(ex.notes.trim())}"</div>
                                        </div>
                                    ` : '';
                                })()}

                                <div>

                                    <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--muted); margin-bottom: 6px; display:flex; align-items:center; gap:6px;">

                                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>

                                        Instructions &amp; Safety Notes

                                    </div>

                                    <div class="ex-modal-notes-box">${escapeHtml((ex.instructions && ex.instructions.trim()) ? ex.instructions.trim() : ((ex.notes && ex.notes.trim()) ? ex.notes.trim() : 'No instructions provided for this exercise in the library.'))}</div>

                                </div>

                                ${((ex.safety_notes && ex.safety_notes.trim()) || (ex.contraindications && ex.contraindications.trim()) || (ex.reference_source && ex.reference_source.trim())) ? `
                                    <div style="border: 1px solid var(--line, rgba(148,163,184,0.22)); border-radius: 10px; padding: 11px 13px; background: var(--panel-soft, rgba(148,163,184,0.06)); display: flex; flex-direction: column; gap: 7px; font-size: 12.5px; line-height: 1.45;">
                                        <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--lime-dark, #65a30d); display: flex; align-items: center; gap: 6px;">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                                            Safety &amp; Precautions
                                        </div>
                                        ${ex.safety_notes ? `<div><strong style="color: var(--ink);">Safety:</strong> ${escapeHtml(ex.safety_notes)}</div>` : ''}
                                        ${ex.contraindications ? `<div><strong style="color: var(--orange, #f59e0b);">When to Modify / Avoid:</strong> ${escapeHtml(ex.contraindications)}</div>` : ''}
                                        ${ex.reference_source ? `<div style="color: var(--muted); font-size: 11.5px;"><strong>Reference:</strong> ${escapeHtml(ex.reference_source)}</div>` : ''}
                                        ${ex.contraindications ? `<div style="color: var(--muted); font-size: 11px; font-style: italic;">Informational guidance only; consult a qualified professional if you have an injury or medical condition.</div>` : ''}
                                    </div>
                                ` : ''}

                            </div>

                        `,

                        confirmButtonText: 'Close',

                        confirmButtonColor: 'var(--lime)',

                        customClass: {

                            confirmButton: 'ex-modal-close-btn'

                        },

                        background: 'var(--panel, var(--bg, #121824))',

                        color: 'var(--ink, #fff)',

                        width: 'min(94vw, 520px)',

                        padding: '1.25rem',

                        showCloseButton: true

                    });

                }

                window.openNotesModalForExercise = openNotesModalForExercise;



                function escapeHtml(str) {
                    if (!str) return '';
                    const div = document.createElement('div');
                    div.innerText = str;
                    return div.innerHTML;
                }

                function quickCompleteExercise(exerciseId) {
                    const todayDataRef = CALENDAR_DATA[TODAY_DATE];
                    const targetEx = todayDataRef && Array.isArray(todayDataRef.exercises)
                        ? todayDataRef.exercises.find(e => String(e.exercise_id) === String(exerciseId))
                        : null;
                    const showWeightInput = targetEx ? exerciseNeedsWeight(targetEx) : true;

                    Swal.fire({
                        title: 'Complete Exercise?',
                        html: `
                            <p style="margin:0 ${showWeightInput ? '0 12px' : '0 0'}; color:var(--muted); font-size:13.5px;">Mark this exercise as finished for today?</p>
                            ${showWeightInput ? '<input id="swal-weight-lifted" type="number" step="0.5" min="0" max="500" class="form-control" placeholder="Weight lifted in kg (optional)" style="width:100%; box-sizing:border-box; border-radius:8px; height:40px; background:var(--panel-soft); color:var(--ink); border:1px solid var(--line); padding:0 12px;">' : ''}
                        `,
                        icon: 'question',
                        showCancelButton: true,
                        confirmButtonColor: 'var(--lime)',
                        cancelButtonColor: 'var(--line)',
                        confirmButtonText: '<span style="color:var(--lime-btn-text, #090b10);font-weight:800;">Yes, Crushed It!</span>',
                        cancelButtonText: 'Cancel',
                        background: 'var(--panel)',
                        color: 'var(--ink)',
                        preConfirm: () => {
                            const wEl = document.getElementById('swal-weight-lifted');
                            return wEl ? wEl.value.trim() : '';
                        }
                    }).then((result) => {
                        if (result.isConfirmed) {
                            const wParam = result.value ? `&weight_lifted_kg=${encodeURIComponent(result.value)}` : '';
                            fetch('index.php?page=complete_exercise', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                                body: `csrf_token=${encodeURIComponent(CSRF_TOKEN)}&plan_id=${PLAN_ID}&exercise_id=${exerciseId}${wParam}`
                            })
                            .then(r => r.json())
                            .then(data => {
                                if (data && data.success) {
                                    // Update local state
                                    const todayData = CALENDAR_DATA[TODAY_DATE];
                                    if (todayData) {
                                        const ex = todayData.exercises.find(e => e.exercise_id === exerciseId);
                                        if (ex) ex.is_completed = true;
                                        todayData.completedCount++;
                                        if (todayData.completedCount >= todayData.scheduledCount) {
                                            todayData.allDone = true;
                                            todayData.status = 'completed';
                                            const badgeEl = document.querySelector(`#cal-cell-${TODAY_DATE} .cal-status-badge`);
                                            if (badgeEl) badgeEl.innerHTML = '<span class="cal-badge-completed" title="Workout Completed">&#10003;</span>';
                                        }
                                    }
                                    renderWorkoutDetails(selectedDate);
                                    if (window.playNotifSound) window.playNotifSound('success');
                                    if (data.tier_upgraded && data.tier_upgraded.unlocked_frame && typeof window.showProfileFrameUnlockModal === 'function') {
                                        window.showProfileFrameUnlockModal(data.tier_upgraded.unlocked_frame, data.tier_upgraded.new_tier_name);
                                    }
                                } else {
                                    Swal.fire('Error', data.message || 'Could not record completion.', 'error');
                                }
                            })
                            .catch(err => {
                                console.error(err);
                                Swal.fire('Error', 'Network error occurred.', 'error');
                            });
                        }
                    });
                }

                // ============================================================
                // LIVE WORKOUT PLAYER ENGINE
                // ============================================================
                let workoutElapsedSeconds = 0;
                let workoutStopwatchInterval = null;
                let totalRestSeconds = 60;
                let remainingRest = 60;
                let playerAudioMuted = false;
                let audioCtxInstance = null;
                let tierUpgradedData = null;
                const TIMER_CIRCUMFERENCE = 276.46; // 2 * Math.PI * 44

                function getPlayerAudioContext() {
                    if (!audioCtxInstance && (window.AudioContext || window.webkitAudioContext)) {
                        try {
                            audioCtxInstance = new (window.AudioContext || window.webkitAudioContext)();
                        } catch (e) {}
                    }
                    if (audioCtxInstance && audioCtxInstance.state === 'suspended') {
                        audioCtxInstance.resume().catch(() => {});
                    }
                    return audioCtxInstance;
                }

                function playPlayerTone(freq, duration, type = 'sine') {
                    if (playerAudioMuted) return;
                    try {
                        const ctx = getPlayerAudioContext();
                        if (!ctx) return;
                        const osc = ctx.createOscillator();
                        const gain = ctx.createGain();
                        osc.type = type;
                        osc.frequency.setValueAtTime(freq, ctx.currentTime);
                        gain.gain.setValueAtTime(0.001, ctx.currentTime);
                        gain.gain.linearRampToValueAtTime(0.18, ctx.currentTime + 0.01);
                        gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + duration);
                        osc.connect(gain);
                        gain.connect(ctx.destination);
                        osc.start(ctx.currentTime);
                        osc.stop(ctx.currentTime + duration);
                    } catch (e) {}
                }

                let workoutTickingBuffer = null;
                let workoutTickingPromise = null;
                let workoutTickingSource = null;
                let workoutTickingGain = null;
                let workoutTickingActive = false;
                let workoutFallbackAudio = null;

                function loadWorkoutTickingBuffer() {
                    if (workoutTickingBuffer) return Promise.resolve(workoutTickingBuffer);
                    if (workoutTickingPromise) return workoutTickingPromise;
                    const ctx = getPlayerAudioContext();
                    if (!ctx) return Promise.reject(new Error('AudioContext unavailable'));

                    workoutTickingPromise = fetch('assets/audio/clock%20ticking.mp3')
                        .then(res => {
                            if (!res.ok) throw new Error('HTTP ' + res.status);
                            return res.arrayBuffer();
                        })
                        .then(ab => ctx.decodeAudioData(ab))
                        .then(decoded => {
                            workoutTickingBuffer = decoded;
                            return decoded;
                        })
                        .catch(err => {
                            workoutTickingPromise = null;
                            throw err;
                        });
                    return workoutTickingPromise;
                }

                function playClockTicking() {
                    if (playerAudioMuted) return;
                    workoutTickingActive = true;

                    // If global audio system is ready with forced player playback, invoke it
                    if (window.FitTrackAudio && typeof window.FitTrackAudio.playSeamlessTicking === 'function') {
                        window.FitTrackAudio.playSeamlessTicking(0.55, true);
                        return;
                    }

                    // Self-contained Web Audio engine fallback
                    try {
                        const ctx = getPlayerAudioContext();
                        if (ctx && ctx.state === 'suspended') {
                            ctx.resume().catch(() => {});
                        }

                        stopClockTicking();
                        workoutTickingActive = true;

                        function startBuffer(buf) {
                            if (!workoutTickingActive || playerAudioMuted) return;
                            try {
                                workoutTickingSource = ctx.createBufferSource();
                                workoutTickingSource.buffer = buf;
                                workoutTickingSource.loop = true;
                                workoutTickingSource.loopStart = 0;
                                workoutTickingSource.loopEnd = (buf.duration >= 7.99) ? 7.9986 : buf.duration;

                                workoutTickingGain = ctx.createGain();
                                workoutTickingGain.gain.setValueAtTime(0.001, ctx.currentTime);
                                workoutTickingGain.gain.linearRampToValueAtTime(0.55, ctx.currentTime + 0.04);

                                workoutTickingSource.connect(workoutTickingGain);
                                workoutTickingGain.connect(ctx.destination);
                                workoutTickingSource.start(0);
                            } catch (e) {
                                fallbackHtml5();
                            }
                        }

                        function fallbackHtml5() {
                            if (!workoutTickingActive || playerAudioMuted) return;
                            try {
                                if (!workoutFallbackAudio) {
                                    workoutFallbackAudio = new Audio('assets/audio/clock%20ticking.mp3');
                                    workoutFallbackAudio.loop = true;
                                    workoutFallbackAudio.volume = 0.55;
                                }
                                workoutFallbackAudio.currentTime = 0;
                                workoutFallbackAudio.play().catch(() => {});
                            } catch (err) {}
                        }

                        if (workoutTickingBuffer) {
                            startBuffer(workoutTickingBuffer);
                        } else {
                            loadWorkoutTickingBuffer()
                                .then(buf => {
                                    startBuffer(buf);
                                })
                                .catch(() => {
                                    fallbackHtml5();
                                });
                        }
                    } catch (e) {
                        try {
                            if (!workoutFallbackAudio) {
                                workoutFallbackAudio = new Audio('assets/audio/clock%20ticking.mp3');
                                workoutFallbackAudio.loop = true;
                                workoutFallbackAudio.volume = 0.55;
                            }
                            workoutFallbackAudio.currentTime = 0;
                            workoutFallbackAudio.play().catch(() => {});
                        } catch (err) {}
                    }
                }

                function stopClockTicking() {
                    workoutTickingActive = false;
                    if (window.FitTrackAudio && typeof window.FitTrackAudio.stopSeamlessTicking === 'function') {
                        window.FitTrackAudio.stopSeamlessTicking();
                    }
                    if (window.stopTickingSound) {
                        window.stopTickingSound();
                    }
                    if (workoutTickingSource) {
                        try {
                            const ctx = getPlayerAudioContext();
                            if (ctx && workoutTickingGain) {
                                workoutTickingGain.gain.linearRampToValueAtTime(0.001, ctx.currentTime + 0.03);
                            }
                            const s = workoutTickingSource;
                            setTimeout(() => {
                                try { s.stop(); s.disconnect(); } catch (e) {}
                            }, 40);
                        } catch (e) {
                            try { workoutTickingSource.stop(); } catch (err) {}
                        }
                        workoutTickingSource = null;
                        workoutTickingGain = null;
                    }
                    if (workoutFallbackAudio) {
                        try {
                            workoutFallbackAudio.pause();
                            workoutFallbackAudio.currentTime = 0;
                        } catch (e) {}
                    }
                }

                function togglePlayerAudio() {
                    playerAudioMuted = !playerAudioMuted;
                    const onIcon = document.getElementById('player-audio-icon-on');
                    const offIcon = document.getElementById('player-audio-icon-off');
                    if (onIcon && offIcon) {
                        onIcon.style.display = playerAudioMuted ? 'none' : 'block';
                        offIcon.style.display = playerAudioMuted ? 'block' : 'none';
                    }
                    if (playerAudioMuted) {
                        stopClockTicking();
                        if (window.stopVictorySound) window.stopVictorySound();
                    } else {
                        const timerScreen = document.getElementById('player-timer-screen');
                        if (timerScreen && timerScreen.style.display !== 'none') {
                            playClockTicking();
                        }
                    }
                }

                function formatElapsed(sec) {
                    const m = Math.floor(sec / 60);
                    const s = sec % 60;
                    if (m >= 60) {
                        const h = Math.floor(m / 60);
                        const remM = m % 60;
                        return `${h}:${remM.toString().padStart(2, '0')}:${s.toString().padStart(2, '0')}`;
                    }
                    return `${m.toString().padStart(2, '0')}:${s.toString().padStart(2, '0')}`;
                }

                function startLiveWorkoutForToday() {
                    const todayData = CALENDAR_DATA[TODAY_DATE];
                    if (!todayData || !todayData.hasWorkout) return;

                    liveExercises = todayData.exercises.filter(e => !e.is_completed);
                    if (liveExercises.length === 0) {
                        let skipRemainingChecked = false;
                    const hasRemainingSets = currentSet < totalSets;

                    Swal.fire({
                            icon: 'success',
                            title: 'All Caught Up!',
                            text: 'You have completed all scheduled exercises for today. Great dedication!',
                            confirmButtonColor: 'var(--lime)'
                        });
                        return;
                    }

                    const modal = document.getElementById('workout-player-modal');
                    if (modal) {
                        modal.style.display = 'flex';
                        modal.classList.add('is-active');
                    }
                    document.body.style.overflow = 'hidden';

                    // Unlock audio context and preload ticking sound buffer for instant zero-latency playback
                    try {
                        const pCtx = getPlayerAudioContext();
                        if (pCtx && pCtx.state === 'suspended') {
                            pCtx.resume().catch(() => {});
                        }
                        loadWorkoutTickingBuffer().catch(() => {});
                    } catch (e) {}

                    try {
                        // Suppress any floating background ratings while workout player is active
                        const ratingModal = document.getElementById('ft-floating-rating-modal');
                        if (ratingModal) ratingModal.style.display = 'none';

                        currentExIndex = 0;
                        currentSet = 1;
                        currentSetWeights = [];
                        skipWeightPromptExId = null;
                        tierUpgradedData = null;

                        let restoredElapsed = 0;
                        const savedState = loadLiveWorkoutState();
                        if (savedState && savedState.exerciseId) {
                            const matchedIdx = liveExercises.findIndex(e => String(e.exercise_id) === String(savedState.exerciseId));
                            if (matchedIdx !== -1) {
                                currentExIndex = matchedIdx;
                                const maxSets = Math.max(1, parseInt(liveExercises[matchedIdx].sets, 10) || 1);
                                currentSet = Math.min(Math.max(1, parseInt(savedState.currentSet, 10) || 1), maxSets);
                                currentSetWeights = Array.isArray(savedState.currentSetWeights) ? savedState.currentSetWeights.slice(0, maxSets) : [];
                                skipWeightPromptExId = savedState.skipWeightPromptExId ?? null;
                                restoredElapsed = Math.max(0, parseInt(savedState.workoutElapsedSeconds, 10) || 0);
                            }
                        }

                        // Initialize workout chronograph
                        if (!workoutStopwatchInterval) {
                            workoutElapsedSeconds = restoredElapsed;
                            const elapsedEl = document.getElementById('player-elapsed-time');
                            if (elapsedEl) elapsedEl.innerText = formatElapsed(workoutElapsedSeconds);
                            workoutStopwatchInterval = setInterval(() => {
                                workoutElapsedSeconds++;
                                if (elapsedEl) elapsedEl.innerText = formatElapsed(workoutElapsedSeconds);
                                if (workoutElapsedSeconds % 5 === 0) {
                                    saveLiveWorkoutState(true);
                                }
                            }, 1000);
                        }

                        saveLiveWorkoutState(true);

                        // Pre-warm audio context
                        try {
                            getPlayerAudioContext();
                        } catch (e) {}

                        renderLiveExercise();
                    } catch (err) {
                        console.error('Error starting live workout:', err);
                        cleanupPlayerModal();
                        let skipRemainingChecked = false;
                    const hasRemainingSets = currentSet < totalSets;

                    Swal.fire({
                            icon: 'error',
                            title: 'Unable to start workout',
                            text: err.message || 'An error occurred while launching the live workout player.'
                        });
                    }
                }

                function closeLiveWorkout() {
                    const confirmOverlay = document.getElementById('player-exit-confirm');
                    if (confirmOverlay) {
                        const titleEl = document.getElementById('player-confirm-title');
                        const descEl = document.getElementById('player-confirm-desc');
                        const actBtn = document.getElementById('btn-confirm-exit-action');
                        if (titleEl) titleEl.innerText = 'Pause Workout?';
                        if (descEl) descEl.innerText = 'You can resume your remaining exercises later today. Saved exercises will not be lost.';
                        if (actBtn) {
                            actBtn.innerText = 'Yes, Pause & Exit';
                            actBtn.onclick = confirmExitWorkout;
                        }
                        confirmOverlay.style.display = 'flex';
                    } else {
                        cleanupPlayerModal();
                        window.location.reload();
                    }
                }

                function cancelExitWorkout() {
                    const confirmOverlay = document.getElementById('player-exit-confirm');
                    if (confirmOverlay) confirmOverlay.style.display = 'none';
                }

                function confirmExitWorkout() {
                    saveLiveWorkoutState(false);
                    cleanupPlayerModal();
                    window.location.reload();
                }

                function cleanupPlayerModal() {
                    stopClockTicking();
                    if (window.stopVictorySound) {
                        window.stopVictorySound();
                    }
                    const videoEl = document.getElementById('player-animation-video');
                    if (videoEl) { try { videoEl.pause(); } catch (e) {} }
                    const iframeEl = document.getElementById('player-animation-iframe');
                    if (iframeEl) { iframeEl.style.display = 'none'; iframeEl.src = ''; }
                    const modal = document.getElementById('workout-player-modal');
                    if (modal) {
                        modal.classList.remove('is-active');
                        modal.style.display = 'none';
                    }
                    const confirmOverlay = document.getElementById('player-exit-confirm');
                    if (confirmOverlay) confirmOverlay.style.display = 'none';
                    document.body.style.overflow = '';
                    const ratingModal = document.getElementById('ft-floating-rating-modal');
                    if (ratingModal) ratingModal.style.display = '';
                    clearInterval(restTimer);
                    clearInterval(workoutStopwatchInterval);
                    workoutStopwatchInterval = null;
                }

                function renderSetChips(ex, activeSet) {
                    const container = document.getElementById('player-sets-chips');
                    if (!container) return;
                    let html = '';
                    const totalSets = Math.max(1, parseInt(ex.sets, 10) || 1);
                    for (let s = 1; s <= totalSets; s++) {
                        let chipClass = 'set-chip';
                        let badgeIcon = '○';
                        let statusText = `Set ${s}`;
                        if (s < activeSet) {
                            chipClass += ' completed';
                            badgeIcon = '✓';
                            const loggedW = currentSetWeights[s - 1];
                            statusText = (typeof loggedW === 'number' && loggedW > 0) ? `Set ${s} (${loggedW} kg)` : `Set ${s}`;
                        } else if (s === activeSet) {
                            chipClass += ' active';
                            badgeIcon = '⚡';
                            statusText = `Set ${s}`;
                        }
                        html += `
                            <div class="${chipClass}">
                                <span class="set-badge-icon">${badgeIcon}</span>
                                <span class="set-label-text">${statusText}</span>
                            </div>
                        `;
                    }
                    container.innerHTML = html;
                }

                function renderLiveExercise() {
                    if (currentExIndex >= liveExercises.length) {
                        finishLiveWorkout();
                        return;
                    }

                    // Reset views
                    document.getElementById('player-main-view').style.display = 'flex';
                    document.getElementById('player-timer-screen').style.display = 'none';
                    document.getElementById('player-celebration-screen').style.display = 'none';
                    document.getElementById('player-bottom-dock').style.display = 'flex';

                    const ex = liveExercises[currentExIndex];
                    const totalEx = liveExercises.length;
                    const totalSets = Math.max(1, parseInt(ex.sets, 10) || 1);

                    // Update header and meta
                    document.getElementById('player-exercise-count').innerText = `EXERCISE ${currentExIndex + 1} OF ${totalEx}`;
                    document.getElementById('player-sets-status-summary').innerText = `Set ${currentSet} of ${totalSets}`;
                    document.getElementById('player-exercise-name').innerText = ex.name;
                    const weightSectionEl = document.getElementById('player-weight-section');
                    if (weightSectionEl) weightSectionEl.style.display = exerciseNeedsWeight(ex) ? '' : 'none';
                    const weightInputEl = document.getElementById('player-weight-lifted');
                    if (weightInputEl) {
                        const lastWeight = [...currentSetWeights].reverse().find(w => typeof w === 'number' && w > 0);
                        weightInputEl.value = (exerciseNeedsWeight(ex) && lastWeight) ? String(lastWeight) : '';
                    }

                    // Metric Badges
                    const metricContainer = document.getElementById('player-metric-tags');
                    let metricsHtml = `
                        <div class="player-metric-chip highlight-lime">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                            <span>${escapeHtml(ex.reps)} Reps</span>
                        </div>
                    `;
                    if (ex.target_weight_kg) {
                        metricsHtml += `
                            <div class="player-metric-chip highlight-orange">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M6 4v16M10 4v16M6 12h4M14 4v16M18 4v16M14 12h4"/></svg>
                                <span>${ex.target_weight_kg} kg</span>
                            </div>
                        `;
                    }
                    metricsHtml += `
                        <div class="player-metric-chip">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                            <span>${ex.rest_seconds}s Rest</span>
                        </div>
                    `;
                    if (ex.tempo) {
                        metricsHtml += `
                            <div class="player-metric-chip highlight-lime">
                                <span>⚡ Tempo: ${escapeHtml(ex.tempo)}</span>
                            </div>
                        `;
                    }
                    if (ex.rpe) {
                        metricsHtml += `
                            <div class="player-metric-chip highlight-orange">
                                <span>🔥 ${escapeHtml(ex.rpe)}</span>
                            </div>
                        `;
                    }
                    if (ex.equipment && ex.equipment.trim()) {
                        metricsHtml += `
                            <div class="player-metric-chip">
                                <span>Equip: ${escapeHtml(ex.equipment.trim())}</span>
                            </div>
                        `;
                    }
                    metricContainer.innerHTML = metricsHtml;

                    // Notes Callout
                    const notesBox = document.getElementById('player-exercise-notes');
                    const playerNote = (ex.instructions && ex.instructions.trim()) ? ex.instructions.trim() : (ex.notes || '').trim();
                    if (playerNote) {
                        notesBox.style.display = 'block';
                        const raw = playerNote;
                        if (raw.length > 90 || raw.includes('\n')) {
                            const snip = raw.slice(0, 85).replace(/\s+/g, ' ').trim();
                            notesBox.innerHTML = `💬 "${escapeHtml(snip)}..." <button type="button" class="btn-notes-see-more" onclick="showLivePlayerNotesModal()">See more</button>`;
                        } else {
                            notesBox.innerHTML = `💬 "${escapeHtml(raw)}"`;
                        }
                    } else {
                        notesBox.style.display = 'none';
                    }

                    // Collapsible Safety & Contraindications Callout
                    const safetyBox = document.getElementById('player-exercise-safety');
                    if (safetyBox) {
                        const hasSafety = Boolean((ex.safety_notes && ex.safety_notes.trim()) || (ex.contraindications && ex.contraindications.trim()) || (ex.reference_source && ex.reference_source.trim()));
                        if (hasSafety) {
                            safetyBox.style.display = 'block';
                            safetyBox.innerHTML = `
                                <details style="border: 1px solid var(--line, rgba(148,163,184,0.22)); border-radius: 10px; padding: 8px 12px; background: var(--panel-soft, rgba(148,163,184,0.06)); font-size: 12px; line-height: 1.45; text-align: left;">
                                    <summary style="cursor: pointer; font-weight: 700; color: var(--muted); display: inline-flex; align-items: center; gap: 6px; user-select: none;">
                                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="var(--lime, #84cc16)" stroke-width="2.3"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                                        <span>Safety Precautions &amp; Contraindications</span>
                                    </summary>
                                    <div style="margin-top: 8px; display: flex; flex-direction: column; gap: 6px; color: var(--ink);">
                                        ${ex.safety_notes ? `<div><strong style="color: var(--lime, #84cc16);">Safety:</strong> ${escapeHtml(ex.safety_notes)}</div>` : ''}
                                        ${ex.contraindications ? `<div><strong style="color: var(--orange, #f59e0b);">When to Modify / Avoid:</strong> ${escapeHtml(ex.contraindications)}</div>` : ''}
                                        ${ex.reference_source ? `<div style="color: var(--muted); font-size: 11px;"><strong>Reference:</strong> ${escapeHtml(ex.reference_source)}</div>` : ''}
                                        ${ex.contraindications ? `<div style="color: var(--muted); font-size: 10.5px; font-style: italic;">Informational guidance only; consult a qualified professional if you have an injury or medical condition.</div>` : ''}
                                    </div>
                                </details>
                            `;
                        } else {
                            safetyBox.style.display = 'none';
                            safetyBox.innerHTML = '';
                        }
                    }

                    // Render interactive Set Chips
                    renderSetChips(ex, currentSet);

                    // Primary Button Text
                    const btnText = document.getElementById('btn-complete-set-text');
                    if (currentSet < totalSets) {
                        btnText.innerText = `Complete Set ${currentSet} of ${totalSets}`;
                    } else {
                        btnText.innerText = `Finish Exercise & Save`;
                    }

                    // Navigation Sub-buttons
                    const prevBtn = document.getElementById('btn-prev-exercise');
                    if (prevBtn) {
                        prevBtn.disabled = (currentExIndex === 0);
                    }

                    // Media loader
                    const animationContainer = document.getElementById('player-animation-container');
                    const videoEl = document.getElementById('player-animation-video');
                    const imgEl = document.getElementById('player-animation-img');
                    const iframeEl = document.getElementById('player-animation-iframe');
                    const fallbackDiv = document.getElementById('player-animation-fallback');

                    videoEl.style.display = 'none';
                    if (imgEl) imgEl.style.display = 'none';
                    if (iframeEl) {
                        iframeEl.style.display = 'none';
                        iframeEl.src = '';
                    }
                    fallbackDiv.style.display = 'none';

                    let rawUrl = (ex.animation_url || '').trim();
                    let primaryUrl = '';
                    if (rawUrl) {
                        if (rawUrl.startsWith('http://') || rawUrl.startsWith('https://')) {
                            primaryUrl = rawUrl;
                        } else if (rawUrl.startsWith('assets/')) {
                            primaryUrl = rawUrl;
                        } else if (rawUrl.startsWith('/assets/')) {
                            primaryUrl = rawUrl.substring(1);
                        } else {
                            primaryUrl = 'assets/exercise_animations/' + rawUrl;
                        }
                    }

                    const cleanName = ex.name.toLowerCase().replace(/[^a-z0-9]/g, '_').replace(/_+/g, '_');
                    const spacedName = ex.name.toLowerCase().replace(/ /g, '_');
                    const candidateUrls = [];
                    if (primaryUrl) candidateUrls.push(primaryUrl);
                    candidateUrls.push(`assets/exercise_animations/${cleanName}.mp4`);
                    candidateUrls.push(`assets/exercise_animations/${cleanName}.gif`);
                    candidateUrls.push(`assets/exercise_animations/${cleanName}.webp`);
                    candidateUrls.push(`assets/exercise animation/${spacedName}.mp4`);
                    candidateUrls.push(`assets/exercise animation/${cleanName}.mp4`);
                    candidateUrls.push(`assets/${cleanName}.mp4`);
                    // Smart exercise photo fallback
                    candidateUrls.push(getExerciseDefaultImageUrl(ex.name, ex.muscle_group, ex.category));

                    function isImageFormat(url) {
                        if (!url) return false;
                        const clean = url.split('?')[0].toLowerCase();
                        return clean.endsWith('.gif') || clean.endsWith('.webp') || clean.endsWith('.png') || clean.endsWith('.jpg') || clean.endsWith('.jpeg');
                    }

                    function getExerciseDefaultImageUrl(name, muscle, category) {
                        return 'assets/images/default exercise.png';
                    }

                    function getYouTubeEmbedUrl(url) {
                        if (!url || typeof url !== 'string') return null;
                        const match = url.trim().match(/(?:youtube\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/|live\/)|youtu\.be\/)([A-Za-z0-9_-]{11})/);
                        if (!match) return null;
                        return `https://www.youtube.com/embed/${match[1]}?rel=0&modestbranding=1&playsinline=1&enablejsapi=1`;
                    }

                    function loadNextCandidate(candidates) {
                        if (!candidates || candidates.length === 0) {
                            videoEl.style.display = 'none';
                            if (imgEl) imgEl.style.display = 'none';
                            if (iframeEl) { iframeEl.style.display = 'none'; iframeEl.src = ''; }
                            fallbackDiv.style.display = 'flex';
                            animationContainer.classList.remove('has-media');
                            const badgeEl = animationContainer.querySelector('.player-stage-badge span');
                            if (badgeEl) badgeEl.innerText = 'Technique & Form';
                            const titleEl = fallbackDiv.querySelector('strong');
                            const descEl = fallbackDiv.querySelector('span');
                            if (titleEl) titleEl.innerText = `${ex.name} Focus`;
                            if (descEl) descEl.innerText = ex.notes ? ex.notes : 'Focus on controlled breathing, posture, and steady tempo through full range of motion.';
                            return;
                        }

                        const currentUrl = candidates[0];
                        const remaining = candidates.slice(1);

                        const ytEmbed = getYouTubeEmbedUrl(currentUrl);
                        if (ytEmbed && iframeEl) {
                            videoEl.style.display = 'none';
                            try { videoEl.pause(); } catch (e) {}
                            if (imgEl) imgEl.style.display = 'none';
                            iframeEl.src = ytEmbed;
                            iframeEl.style.display = 'block';
                            fallbackDiv.style.display = 'none';
                            animationContainer.classList.add('has-media');
                            const badgeEl = animationContainer.querySelector('.player-stage-badge span');
                            if (badgeEl) badgeEl.innerText = 'Form Guide';
                            return;
                        }

                        if (isImageFormat(currentUrl)) {
                            videoEl.style.display = 'none';
                            try { videoEl.pause(); } catch (e) {}

                            if (!imgEl) {
                                loadNextCandidate(remaining);
                                return;
                            }
                            imgEl.onload = () => {
                                imgEl.style.display = 'block';
                                videoEl.style.display = 'none';
                                fallbackDiv.style.display = 'none';
                                animationContainer.classList.add('has-media');
                                const badgeEl = animationContainer.querySelector('.player-stage-badge span');
                                if (badgeEl) badgeEl.innerText = 'Form Guide';
                            };
                            imgEl.onerror = () => {
                                imgEl.style.display = 'none';
                                loadNextCandidate(remaining);
                            };
                            imgEl.src = currentUrl;
                        } else {
                            if (imgEl) imgEl.style.display = 'none';
                            videoEl.muted = true;
                            videoEl.setAttribute('playsinline', '');
                            videoEl.setAttribute('muted', '');

                            let loaded = false;
                            const onReady = () => {
                                if (loaded) return;
                                loaded = true;
                                videoEl.style.display = 'block';
                                if (imgEl) imgEl.style.display = 'none';
                                fallbackDiv.style.display = 'none';
                                animationContainer.classList.add('has-media');
                                const badgeEl = animationContainer.querySelector('.player-stage-badge span');
                                if (badgeEl) badgeEl.innerText = 'Form Guide';
                                videoEl.play().catch(() => {});
                            };

                            videoEl.onloadeddata = onReady;
                            videoEl.oncanplay = onReady;
                            videoEl.onloadedmetadata = onReady;

                            videoEl.onerror = () => {
                                videoEl.style.display = 'none';
                                loadNextCandidate(remaining);
                            };
                            videoEl.src = currentUrl;
                            try { videoEl.load(); } catch (e) {}
                        }
                    }

                    loadNextCandidate(candidateUrls);

                    // Update Top Progress Bar
                    const progress = (currentExIndex / totalEx) * 100;
                    const fillEl = document.querySelector('.player-progress-bar .progress-fill');
                    if (fillEl) fillEl.style.width = progress + '%';
                }

                function submitCompletedSet(setWeight) {
                    const ex = liveExercises[currentExIndex];
                    const totalSets = Math.max(1, parseInt(ex.sets, 10) || 1);
                    const weightEl = document.getElementById('player-weight-lifted');

                    currentSetWeights[currentSet - 1] = (typeof setWeight === 'number' && setWeight > 0) ? setWeight : null;

                    if (currentSet < totalSets) {
                        currentSet++;
                        saveLiveWorkoutState(true);
                        if (weightEl) {
                            const lastWeight = [...currentSetWeights].reverse().find(w => typeof w === 'number' && w > 0);
                            weightEl.value = (exerciseNeedsWeight(ex) && lastWeight) ? String(lastWeight) : '';
                        }
                        playPlayerTone(660, 0.12, 'sine');
                        if (navigator.vibrate) navigator.vibrate([60]);
                        startRest(ex.rest_seconds || 60, 'next_set');
                    } else {
                        if (weightEl) weightEl.value = '';
                        const btn = document.getElementById('btn-complete-set');
                        const btnText = document.getElementById('btn-complete-set-text');
                        btn.disabled = true;
                        btnText.innerText = 'Logging Exercise...';

                        const loggedWeights = currentSetWeights.filter(w => typeof w === 'number' && w > 0);
                        const maxWeight = loggedWeights.length > 0 ? Math.max(...loggedWeights) : null;
                        const wParam = maxWeight !== null ? `&weight_lifted_kg=${encodeURIComponent(maxWeight)}` : '';
                        const setWeightsParam = loggedWeights.length > 0 ? `&set_weights_json=${encodeURIComponent(JSON.stringify(currentSetWeights))}` : '';

                        fetch('index.php?page=complete_exercise', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: `csrf_token=${encodeURIComponent(CSRF_TOKEN)}&plan_id=${PLAN_ID}&exercise_id=${ex.exercise_id}${wParam}${setWeightsParam}`
                        })
                        .then(r => r.json())
                        .then(data => {
                            if (weightEl) weightEl.value = '';
                            btn.disabled = false;
                            if (data && data.tier_upgraded) {
                                tierUpgradedData = data.tier_upgraded;
                            }

                            // Update local calendar dataset
                            const todayData = CALENDAR_DATA[TODAY_DATE];
                            if (todayData) {
                                const found = todayData.exercises.find(e => e.exercise_id === ex.exercise_id);
                                if (found) found.is_completed = true;
                                todayData.completedCount++;
                                if (todayData.completedCount >= todayData.scheduledCount) {
                                    todayData.allDone = true;
                                    todayData.status = 'completed';
                                    const badgeEl = document.querySelector(`#cal-cell-${TODAY_DATE} .cal-status-badge`);
                                    if (badgeEl) badgeEl.innerHTML = '<span class="cal-badge-completed" title="Workout Completed">&#10003;</span>';
                                }
                            }

                            if (window.playNotifSound) window.playNotifSound('success');
                            if (navigator.vibrate) navigator.vibrate([100, 50, 100]);

                            currentExIndex++;
                            currentSet = 1;
                            currentSetWeights = [];
                            skipWeightPromptExId = null;

                            if (currentExIndex < liveExercises.length) {
                                saveLiveWorkoutState(true);
                                startRest(ex.rest_seconds || 60, 'next_exercise');
                            } else {
                                clearLiveWorkoutState();
                                finishLiveWorkout();
                            }
                        })
                        .catch(err => {
                            console.error(err);
                            btn.disabled = false;
                            btnText.innerText = 'Finish Exercise & Save';
                            Swal.fire('Error', 'Network issue recording exercise completion.', 'error');
                        });
                    }
                }

                function exerciseNeedsWeight(ex) {
                    if (!ex) return false;
                    if (ex.target_weight_kg !== null && ex.target_weight_kg !== undefined && Number(ex.target_weight_kg) > 0) {
                        return true;
                    }
                    const cat = String(ex.category || '').trim().toLowerCase();
                    if (['cardio', 'stretching', 'flexibility', 'mobility'].includes(cat)) {
                        return false;
                    }
                    const name = String(ex.name || '').trim().toLowerCase();
                    if (name.includes('(bodyweight)')) {
                        return false;
                    }
                    const equip = String(ex.equipment || '').trim().toLowerCase();
                    if (!equip) {
                        return /\b(barbel|barbell|dumbbell|kettlebell|cable|plate|press|deadlift|curl)\b/.test(name);
                    }
                    const parts = equip.split(/[,/+]+/).map(s => s.trim()).filter(Boolean);
                    const nonWeightedEquipment = new Set([
                        'bodyweight', 'body only', 'none', 'no equipment',
                        'exercise mat', 'yoga mat', 'mat',
                        'resistance bands', 'resistance band', 'band', 'bands',
                        'pull-up bar', 'pullup bar', 'pull up bar', 'chin-up bar',
                        'weight bench', 'bench', 'flat bench', 'incline bench', 'decline bench',
                        'dip station', 'parallel bars', 'rings', 'sliders', 'suspension trainer',
                        'foam roller', 'jump rope', 'stationary bike', 'treadmill',
                        'rowing machine', 'elliptical machine', 'stair climber', 'stair climber machine',
                        'bicycle', 'outdoor', 'helmet', 'trail running shoes'
                    ]);
                    if (parts.length > 0 && parts.every(p => nonWeightedEquipment.has(p))) {
                        return false;
                    }
                    return true;
                }

                function completeSet() {
                    const ex = liveExercises[currentExIndex];
                    if (!ex) return;

                    if (!exerciseNeedsWeight(ex) || String(skipWeightPromptExId) === String(ex.exercise_id)) {
                        submitCompletedSet(null);
                        return;
                    }

                    const weightEl = document.getElementById('player-weight-lifted');
                    const rawVal = weightEl ? weightEl.value.trim() : '';
                    const parsedWeight = rawVal !== '' ? parseFloat(rawVal) : NaN;

                    if (rawVal !== '') {
                        if (!isNaN(parsedWeight) && parsedWeight > 0 && parsedWeight <= 500) {
                            submitCompletedSet(parsedWeight);
                            return;
                        }
                        if (window.Swal) {
                            let skipRemainingChecked = false;
                    const hasRemainingSets = currentSet < totalSets;

                    Swal.fire({
                                icon: 'warning',
                                title: 'Invalid Weight',
                                text: 'Please enter a positive weight between 0.5 and 500 kg, or clear the field to skip.',
                                confirmButtonColor: 'var(--lime, #a3e635)',
                                background: 'var(--panel, #121824)',
                                color: 'var(--ink, #e2e8f0)',
                                didOpen: () => {
                                    const container = document.querySelector('.swal2-container');
                                    if (container) container.style.zIndex = '30000000';
                                }
                            }).then(() => {
                                if (weightEl) {
                                    weightEl.focus();
                                    weightEl.select();
                                }
                            });
                            return;
                        }
                        submitCompletedSet(null);
                        return;
                    }

                    if (!window.Swal) {
                        submitCompletedSet(null);
                        return;
                    }

                    const totalSets = Math.max(1, parseInt(ex.sets, 10) || 1);
                    const lastWeight = [...currentSetWeights].reverse().find(w => typeof w === 'number' && w > 0);
                    const suggestedWeight = (ex.target_weight_kg && Number(ex.target_weight_kg) > 0)
                        ? Number(ex.target_weight_kg)
                        : (lastWeight || '');
                    const presetWeights = [...new Set([
                        ...(lastWeight ? [lastWeight] : []),
                        ...(ex.target_weight_kg && Number(ex.target_weight_kg) > 0 ? [Number(ex.target_weight_kg)] : []),
                        20, 40, 60, 80
                    ])].slice(0, 4);

                    let skipRemainingChecked = false;
                    const hasRemainingSets = currentSet < totalSets;

                    Swal.fire({
                        title: '',
                        html: `
                            <div style="text-align:left;">
                                <div style="display:flex; align-items:center; justify-content:space-between; gap:10px; margin-bottom:10px;">
                                    <div style="min-width:0;">
                                        <div style="font-size:16px; font-weight:800; color:var(--ink, #f8fafc); line-height:1.25;">Log Weight</div>
                                        <div style="font-size:12.5px; color:var(--muted, #94a3b8); white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">${escapeHtml(ex.name || 'Exercise')}</div>
                                    </div>
                                    <span style="font-size:11px; font-weight:800; letter-spacing:0.04em; text-transform:uppercase; padding:4px 9px; border-radius:999px; background:color-mix(in srgb, var(--lime, #a3e635) 15%, transparent); color:var(--lime, #a3e635); border:1px solid color-mix(in srgb, var(--lime, #a3e635) 30%, transparent); white-space:nowrap;">Set ${currentSet} of ${totalSets}</span>
                                </div>

                                <p style="margin:0 0 12px; font-size:13px; color:var(--muted, #94a3b8); line-height:1.45;">
                                    Enter the weight you lifted for this set to track progressive overload, or skip if bodyweight.
                                </p>

                                <div style="display:flex; align-items:center; gap:8px; margin-bottom:10px;">
                                    <button type="button" class="swal-w-step" data-delta="-2.5" style="min-width:54px; height:44px; padding:0 10px; border-radius:10px; border:1px solid var(--line, rgba(255,255,255,0.12)); background:var(--panel-soft, rgba(255,255,255,0.05)); color:var(--ink, #f8fafc); font-weight:700; font-size:13.5px; cursor:pointer; flex-shrink:0; white-space:nowrap; display:inline-flex; align-items:center; justify-content:center;">-2.5</button>
                                    <div style="position:relative; flex:1; min-width:0;">
                                        <input id="swal-live-weight-input" type="number" step="0.5" min="0.5" max="500" value="${suggestedWeight}" placeholder="e.g. 60" style="width:100%; box-sizing:border-box; height:44px; padding:0 42px 0 14px; border-radius:10px; border:1px solid color-mix(in srgb, var(--lime, #a3e635) 45%, var(--line)); background:var(--bg, #0d1217); color:var(--ink, #f8fafc); font-size:16px; font-weight:700; outline:none;">
                                        <span style="position:absolute; right:12px; top:50%; transform:translateY(-50%); font-size:11.5px; font-weight:800; color:var(--muted, #94a3b8); letter-spacing:0.05em; pointer-events:none;">KG</span>
                                    </div>
                                    <button type="button" class="swal-w-step" data-delta="2.5" style="min-width:54px; height:44px; padding:0 10px; border-radius:10px; border:1px solid var(--line, rgba(255,255,255,0.12)); background:var(--panel-soft, rgba(255,255,255,0.05)); color:var(--ink, #f8fafc); font-weight:700; font-size:13.5px; cursor:pointer; flex-shrink:0; white-space:nowrap; display:inline-flex; align-items:center; justify-content:center;">+2.5</button>
                                </div>

                                <div style="display:flex; flex-wrap:wrap; gap:6px;">
                                    ${presetWeights.map(w => `
                                        <button type="button" class="swal-w-preset" data-val="${w}" style="padding:5px 10px; border-radius:999px; border:1px solid var(--line, rgba(255,255,255,0.12)); background:rgba(255,255,255,0.04); color:var(--ink, #e2e8f0); font-size:12px; font-weight:600; cursor:pointer;">${w} kg</button>
                                    `).join('')}
                                </div>

                                ${hasRemainingSets ? `
                                <label style="display:flex; align-items:center; gap:8px; margin-top:12px; padding-top:10px; border-top:1px solid var(--line, rgba(255,255,255,0.08)); font-size:12px; color:var(--muted, #94a3b8); cursor:pointer; user-select:none;">
                                    <input id="swal-skip-remaining-sets" type="checkbox" style="width:14px; height:14px; accent-color:var(--lime, #a3e635); cursor:pointer; flex-shrink:0;">
                                    <span>Skip weight logging for the rest of this exercise</span>
                                </label>
                                ` : ''}
                            </div>
                        `,
                        showDenyButton: true,
                        showCancelButton: true,
                        confirmButtonText: '<span style="color:var(--lime-btn-text, #090b10); font-weight:800;">Save Weight</span>',
                        denyButtonText: '<span style="font-weight:600;">Skip</span>',
                        cancelButtonText: 'Cancel',
                        confirmButtonColor: 'var(--lime, #a3e635)',
                        denyButtonColor: '#334155',
                        background: 'var(--panel, #121824)',
                        color: 'var(--ink, #e2e8f0)',
                        width: 'min(94vw, 440px)',
                        didOpen: () => {
                            const container = document.querySelector('.swal2-container');
                            if (container) container.style.zIndex = '30000000';
                            const inp = document.getElementById('swal-live-weight-input');
                            if (inp) {
                                inp.focus();
                                inp.select();
                                inp.addEventListener('keydown', (ev) => {
                                    if (ev.key === 'Enter') {
                                        ev.preventDefault();
                                        Swal.clickConfirm();
                                    }
                                });
                            }
                            document.querySelectorAll('.swal-w-preset').forEach(btn => {
                                btn.addEventListener('click', () => {
                                    if (inp) inp.value = btn.dataset.val;
                                });
                            });
                            document.querySelectorAll('.swal-w-step').forEach(btn => {
                                btn.addEventListener('click', () => {
                                    if (!inp) return;
                                    const cur = parseFloat(inp.value) || 0;
                                    const next = Math.max(0.5, Math.min(500, cur + parseFloat(btn.dataset.delta)));
                                    inp.value = String(next);
                                });
                            });
                            const skipRemEl = document.getElementById('swal-skip-remaining-sets');
                            if (skipRemEl) {
                                skipRemEl.addEventListener('change', () => {
                                    skipRemainingChecked = Boolean(skipRemEl.checked);
                                });
                            }
                        },
                        preConfirm: () => {
                            const inp = document.getElementById('swal-live-weight-input');
                            const raw = inp ? inp.value.trim() : '';
                            const num = parseFloat(raw);
                            if (!raw || isNaN(num) || num <= 0 || num > 500) {
                                Swal.showValidationMessage('Enter a valid weight between 0.5 and 500 kg, or click Skip.');
                                return false;
                            }
                            return num;
                        }
                    }).then((result) => {
                        if (result.isConfirmed) {
                            submitCompletedSet(result.value);
                        } else if (result.isDenied) {
                            if (skipRemainingChecked) {
                                skipWeightPromptExId = ex.exercise_id;
                                saveLiveWorkoutState(true);
                            }
                            submitCompletedSet(null);
                        }
                    });
                }

                function startRest(seconds, mode = 'next_set') {
                    document.getElementById('player-main-view').style.display = 'none';
                    document.getElementById('player-bottom-dock').style.display = 'none';
                    const timerScreen = document.getElementById('player-timer-screen');
                    timerScreen.style.display = 'flex';

                    playClockTicking();

                    // Pause video in background to save battery
                    const videoEl = document.getElementById('player-animation-video');
                    if (videoEl) {
                        try { videoEl.pause(); } catch (e) {}
                    }
                    const iframeEl = document.getElementById('player-animation-iframe');
                    if (iframeEl && iframeEl.src) {
                        try {
                            iframeEl.contentWindow.postMessage(JSON.stringify({ event: 'command', func: 'pauseVideo', args: [] }), '*');
                        } catch (e) {}
                    }

                    totalRestSeconds = Math.max(5, parseInt(seconds, 10) || 60);
                    remainingRest = totalRestSeconds;

                    // Update Next Up preview card
                    const nextUpText = document.getElementById('player-next-up-text');
                    if (mode === 'next_set') {
                        const currentEx = liveExercises[currentExIndex];
                        nextUpText.innerHTML = `<strong>Set ${currentSet} of ${currentEx.sets}</strong> &bull; ${escapeHtml(currentEx.reps)} Reps ${currentEx.target_weight_kg ? `(${currentEx.target_weight_kg} kg)` : ''}`;
                    } else if (mode === 'next_exercise' && currentExIndex < liveExercises.length) {
                        const nextEx = liveExercises[currentExIndex];
                        nextUpText.innerHTML = `<strong>${escapeHtml(nextEx.name)}</strong> &bull; ${nextEx.sets} Sets &times; ${escapeHtml(nextEx.reps)}`;
                    }

                    updateRestTimerDisplay();

                    clearInterval(restTimer);
                    restTimer = setInterval(() => {
                        remainingRest--;
                        updateRestTimerDisplay();

                        // Countdown sound feedback for last 3 seconds
                        if (remainingRest === 3 || remainingRest === 2 || remainingRest === 1) {
                            playPlayerTone(880, 0.08, 'sine');
                        }

                        if (remainingRest <= 0) {
                            clearInterval(restTimer);
                            stopClockTicking();
                            if (window.playNotifSound) {
                                window.playNotifSound('ready');
                            } else {
                                playPlayerTone(1320, 0.25, 'sine');
                            }
                            if (navigator.vibrate) navigator.vibrate([100, 60, 140]);
                            skipRest();
                        }
                    }, 1000);
                }

                function updateRestTimerDisplay() {
                    const timerText = document.getElementById('player-timer-text');
                    const ring = document.getElementById('timer-progress-ring');
                    if (timerText) timerText.innerText = Math.max(0, remainingRest);

                    if (ring && totalRestSeconds > 0) {
                        const offset = TIMER_CIRCUMFERENCE * (1 - (remainingRest / totalRestSeconds));
                        ring.style.strokeDashoffset = Math.max(0, Math.min(TIMER_CIRCUMFERENCE, offset));

                        // Dynamic warning color for final seconds
                        if (remainingRest <= 3) {
                            ring.style.stroke = '#ef4444';
                        } else if (remainingRest <= 7) {
                            ring.style.stroke = '#f59e0b';
                        } else {
                            ring.style.stroke = 'var(--lime, #27f246)';
                        }
                    }
                }

                function adjustRest(delta) {
                    remainingRest = Math.max(0, remainingRest + delta);
                    totalRestSeconds = Math.max(totalRestSeconds, remainingRest);
                    if (remainingRest <= 1) {
                        skipRest();
                    } else {
                        updateRestTimerDisplay();
                        playPlayerTone(750, 0.06, 'triangle');
                    }
                }

                function skipRest() {
                    stopClockTicking();
                    clearInterval(restTimer);
                    renderLiveExercise();
                }

                function prevLiveExercise() {
                    if (currentExIndex > 0) {
                        currentExIndex--;
                        currentSet = 1;
                        currentSetWeights = [];
                        skipWeightPromptExId = null;
                        saveLiveWorkoutState(true);
                        renderLiveExercise();
                    }
                }

                function skipLiveExercise() {
                    if (currentExIndex < liveExercises.length - 1) {
                        currentExIndex++;
                        currentSet = 1;
                        currentSetWeights = [];
                        skipWeightPromptExId = null;
                        saveLiveWorkoutState(true);
                        renderLiveExercise();
                        playPlayerTone(660, 0.08, 'triangle');
                    } else {
                        // On last exercise, offer to finish workout session
                        const confirmOverlay = document.getElementById('player-exit-confirm');
                        if (confirmOverlay) {
                            const titleEl = document.getElementById('player-confirm-title');
                            const descEl = document.getElementById('player-confirm-desc');
                            const actBtn = document.getElementById('btn-confirm-exit-action');
                            if (titleEl) titleEl.innerText = 'Finish Workout Session?';
                            if (descEl) descEl.innerText = 'This is the last scheduled exercise for today. Complete your session?';
                            if (actBtn) {
                                actBtn.innerText = 'Finish Workout';
                                actBtn.onclick = () => {
                                    cancelExitWorkout();
                                    finishLiveWorkout();
                                };
                            }
                            confirmOverlay.style.display = 'flex';
                        } else {
                            finishLiveWorkout();
                        }
                    }
                }

                function finishLiveWorkout() {
                    clearLiveWorkoutState();
                    stopClockTicking();
                    clearInterval(workoutStopwatchInterval);
                    clearInterval(restTimer);

                    const iframeEl = document.getElementById('player-animation-iframe');
                    if (iframeEl) {
                        iframeEl.style.display = 'none';
                        iframeEl.src = '';
                    }

                    document.getElementById('player-main-view').style.display = 'none';
                    document.getElementById('player-timer-screen').style.display = 'none';
                    document.getElementById('player-bottom-dock').style.display = 'none';
                    const celebScreen = document.getElementById('player-celebration-screen');
                    celebScreen.style.display = 'flex';

                    const fillEl = document.querySelector('.player-progress-bar .progress-fill');
                    if (fillEl) fillEl.style.width = '100%';

                    // Compute workout summary stats
                    let totalSetsCrushed = 0;
                    liveExercises.forEach(e => {
                        totalSetsCrushed += Math.max(1, parseInt(e.sets, 10) || 1);
                    });

                    document.getElementById('celeb-time-val').innerText = formatElapsed(workoutElapsedSeconds);
                    document.getElementById('celeb-ex-val').innerText = liveExercises.length;
                    document.getElementById('celeb-sets-val').innerText = totalSetsCrushed;

                    const upgradeCard = document.getElementById('celeb-tier-upgrade-notice');
                    if (tierUpgradedData) {
                        upgradeCard.style.display = 'block';
                        upgradeCard.innerHTML = `🎉 <strong>Level Up!</strong> Promoted to <strong>${escapeHtml(tierUpgradedData.new_tier_name)}</strong>!`;
                        if (tierUpgradedData.unlocked_frame && typeof window.showProfileFrameUnlockModal === 'function') {
                            const unlockedFrameRef = tierUpgradedData.unlocked_frame;
                            const unlockedTierName = tierUpgradedData.new_tier_name;
                            setTimeout(() => {
                                window.showProfileFrameUnlockModal(unlockedFrameRef, unlockedTierName);
                            }, 900);
                        }
                    } else {
                        upgradeCard.style.display = 'none';
                    }

                    // Play victory sound effect from assets/audio/astralsynthesizer-11l-victory.mp3
                    if (window.playNotifSound) {
                        window.playNotifSound('victory');
                    } else {
                        try {
                            const audio = new Audio('assets/audio/astralsynthesizer-11l-victory.mp3');
                            audio.volume = 0.75;
                            window._currentVictoryAudio = audio;
                            audio.play().catch(() => {});
                        } catch (e) {}
                    }
                    if (navigator.vibrate) navigator.vibrate([150, 80, 200]);

                    const todayData = CALENDAR_DATA[TODAY_DATE];
                    if (todayData) {
                        todayData.allDone = true;
                        todayData.status = 'completed';
                    }
                }

                function closeCelebrationAndFinish() {
                    if (window.stopVictorySound) {
                        window.stopVictorySound();
                    }
                    cleanupPlayerModal();
                    window.location.reload();
                }

                // Keyboard Accessibility
                document.addEventListener('keydown', (e) => {
                    const modal = document.getElementById('workout-player-modal');
                    if (!modal || modal.style.display === 'none') return;

                    if (e.key === 'Escape') {
                        closeLiveWorkout();
                    } else if (e.code === 'Space' && e.target.tagName !== 'BUTTON' && e.target.tagName !== 'INPUT') {
                        e.preventDefault();
                        const timerScreen = document.getElementById('player-timer-screen');
                        if (timerScreen && timerScreen.style.display !== 'none') {
                            skipRest();
                        } else {
                            completeSet();
                        }
                    }
                });

                // Initial render on page load: automatically loads initialSelectedDate
                document.addEventListener('DOMContentLoaded', () => {
                    selectDate(selectedDate);
                    const savedState = loadLiveWorkoutState();
                    const todayData = CALENDAR_DATA[TODAY_DATE];
                    if (savedState && savedState.isOpen && todayData && todayData.hasWorkout && todayData.exercises.some(e => !e.is_completed)) {
                        startLiveWorkoutForToday();
                    }
                });
