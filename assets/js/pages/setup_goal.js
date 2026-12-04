/**
 * Onboarding Goal Setup Controller
 * Extracted from auth/setup_goal.php
 */

        (function() {
            function escapeHtml(str) {
                return String(str).replace(/[&<>"']/g, function(m) {
                    return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[m];
                });
            }

            const stage1 = document.getElementById('goal-stage-1');
            const stage2 = document.getElementById('goal-stage-2');
            const stepperText = document.getElementById('stepper-step-text');
            const stepperBar1 = document.getElementById('stepper-bar-1');
            const stepperBar2 = document.getElementById('stepper-bar-2');
            const stage2Pill = document.getElementById('stage2-category-pill');
            const searchInput = document.getElementById('goal-search');
            const goalCards = document.querySelectorAll('.goal-card');
            const submitBtn = document.getElementById('submit-goal-btn');
            const selectedDisplay = document.getElementById('selected-goal-display');
            const noResults = document.getElementById('no-results-box');

            let currentCategory = 'all';
            let searchQuery = '';

            window.goToStage = function(stageNum, categoryKey) {
                if (stageNum === 1) {
                    if (stage1) stage1.classList.add('active');
                    if (stage2) stage2.classList.remove('active');
                    if (stepperText) stepperText.textContent = 'Step 2: Focus Track (1 of 2)';
                    if (stepperBar2) {
                        stepperBar2.style.background = '#e2e8f0';
                        stepperBar2.style.boxShadow = 'none';
                    }
                    if (searchInput && searchQuery) {
                        searchInput.value = '';
                        searchQuery = '';
                    }
                } else if (stageNum === 2) {
                    if (stage1) stage1.classList.remove('active');
                    if (stage2) stage2.classList.add('active');
                    if (stepperText) stepperText.textContent = 'Step 2: Target Goal (2 of 2)';
                    if (stepperBar2) {
                        stepperBar2.style.background = '#84cc16';
                        stepperBar2.style.boxShadow = '0 0 8px rgba(132, 204, 22, 0.4)';
                    }
                    if (categoryKey) {
                        currentCategory = categoryKey;
                        const card = document.querySelector(`.focus-category-card[data-category="${categoryKey}"]`);
                        const catTitle = card ? card.querySelector('.focus-category-title')?.textContent : categoryKey;
                        if (stage2Pill) {
                            stage2Pill.innerHTML = `<span>${escapeHtml(catTitle)}</span>`;
                        }
                    }
                    syncCategoryTabs(currentCategory);
                    filterGoals();
                }
            };

            function syncCategoryTabs(catKey) {
                document.querySelectorAll('.stage2-cat-tab').forEach(t => {
                    if (t.getAttribute('data-cat') === catKey) {
                        t.style.background = '#84cc16';
                        t.style.borderColor = '#84cc16';
                        t.style.color = '#090b10';
                    } else {
                        t.style.background = '#ffffff';
                        t.style.borderColor = '#e2e8f0';
                        t.style.color = '#475569';
                    }
                });
            }

            window.filterCategoryTab = function(catKey, btn) {
                currentCategory = catKey;
                syncCategoryTabs(catKey);
                if (stage2Pill) {
                    if (catKey === 'all') {
                        stage2Pill.innerHTML = `<span>All Goals</span>`;
                    } else {
                        const card = document.querySelector(`.focus-category-card[data-category="${catKey}"]`);
                        const catTitle = card ? card.querySelector('.focus-category-title')?.textContent : catKey;
                        stage2Pill.innerHTML = `<span>${escapeHtml(catTitle)}</span>`;
                    }
                }
                filterGoals();
            };

            window.selectCategory = function(catKey) {
                goToStage(2, catKey);
            };

            // Multi-Goal (Primary + Secondary) Selection Controller
            const primaryInput = document.getElementById('input_primary_goal');
            const secondaryInput = document.getElementById('input_secondary_focus');
            const counterBadge = document.getElementById('goals-counter-badge');

            let primaryGoal = primaryInput ? primaryInput.value.trim() : '';
            let secondaryGoal = secondaryInput ? secondaryInput.value.trim() : '';

            // Clean legacy names if any
            const legacyGoalMap = {
                'losing_weight': 'Losing excess body fat',
                'reducing_body_fat': 'Losing excess body fat',
                'increasing_strength': 'Increasing maximum strength',
                'building_muscle': 'Gaining lean body mass',
                'improving_endurance': 'Enhancing physical endurance',
                'casual': 'Casual / Flexible Lifestyle',
                'general_fitness': 'Casual / Flexible Lifestyle'
            };
            if (legacyGoalMap[primaryGoal]) primaryGoal = legacyGoalMap[primaryGoal];
            if (legacyGoalMap[secondaryGoal]) secondaryGoal = legacyGoalMap[secondaryGoal];

            const hardConflictMap = {
                'Losing excess body fat': ['Gaining lean body mass', 'Reaching body recomposition'],
                'Gaining lean body mass': ['Losing excess body fat', 'Reaching body recomposition'],
                'Reaching body recomposition': ['Losing excess body fat', 'Gaining lean body mass']
            };
            const softMismatchMap = {
                'Casual / Flexible Lifestyle': ['Building a visible six-pack', 'Losing excess body fat'],
                'Building a visible six-pack': ['Casual / Flexible Lifestyle'],
                'Losing excess body fat': ['Casual / Flexible Lifestyle']
            };

            function renderGoalSelections() {
                if (primaryInput) primaryInput.value = primaryGoal;
                if (secondaryInput) secondaryInput.value = secondaryGoal;

                const blockedPartners = hardConflictMap[primaryGoal] || [];

                goalCards.forEach(c => {
                    const g = c.getAttribute('data-goal') || c.querySelector('.goal-title')?.textContent?.trim();
                    const numEl = c.querySelector('.goal-rank-num');

                    c.classList.remove('selected', 'selected-primary', 'selected-secondary');
                    c.style.opacity = blockedPartners.includes(g) ? '0.48' : '';

                    if (g === primaryGoal) {
                        c.classList.add('selected', 'selected-primary');
                        c.setAttribute('aria-pressed', 'true');
                        if (numEl) numEl.textContent = '1';
                    } else if (g === secondaryGoal) {
                        c.classList.add('selected', 'selected-secondary');
                        c.setAttribute('aria-pressed', 'true');
                        if (numEl) numEl.textContent = '2';
                    } else {
                        c.setAttribute('aria-pressed', 'false');
                        if (numEl) numEl.textContent = '';
                    }
                });

                const count = (primaryGoal ? 1 : 0) + (secondaryGoal ? 1 : 0);
                if (counterBadge) {
                    counterBadge.textContent = `${count} of 2 selected`;
                    counterBadge.classList.toggle('has-selection', count > 0);
                }

                if (selectedDisplay) {
                    if (primaryGoal && secondaryGoal) {
                        selectedDisplay.innerHTML = `<span style="font-weight: 700; color: #84cc16;">1. ${escapeHtml(primaryGoal)} (Primary)</span> <span style="margin: 0 4px; color: #94a3b8;">&bull;</span> <span style="font-weight: 700; color: #22c55e;">2. ${escapeHtml(secondaryGoal)} (Secondary)</span>`;
                    } else if (primaryGoal) {
                        selectedDisplay.innerHTML = `<span style="font-weight: 700; color: #84cc16;">${escapeHtml(primaryGoal)} (Primary)</span> <span style="font-size: 11px; color: #64748b; font-weight: normal; margin-left: 6px;">&bull; Optional: tap another goal to add as secondary focus</span>`;
                    } else {
                        selectedDisplay.textContent = 'None chosen yet (Pick a primary goal to continue)';
                    }
                }

                const hasGoal = Boolean(primaryGoal);
                if (submitBtn) {
                    submitBtn.disabled = !hasGoal;
                    submitBtn.style.opacity = hasGoal ? '1' : '0.6';
                    submitBtn.style.cursor = hasGoal ? 'pointer' : 'not-allowed';
                }
            }

            window.handleGoalCardClick = function(card) {
                const goalName = card.getAttribute('data-goal') || card.querySelector('.goal-title')?.textContent?.trim();
                if (!goalName) return;

                if (goalName === primaryGoal) {
                    // Deselect primary
                    if (secondaryGoal) {
                        primaryGoal = secondaryGoal;
                        secondaryGoal = '';
                    } else {
                        primaryGoal = '';
                    }
                } else if (goalName === secondaryGoal) {
                    // Deselect secondary
                    secondaryGoal = '';
                } else {
                    // Check for metabolic / lifestyle conflicts with primaryGoal before adding secondaryGoal
                    const hardConflicts = hardConflictMap[primaryGoal] || [];
                    if (primaryGoal && hardConflicts.includes(goalName)) {
                        const isOppositePair =
                            (primaryGoal === 'Losing excess body fat' && goalName === 'Gaining lean body mass') ||
                            (primaryGoal === 'Gaining lean body mass' && goalName === 'Losing excess body fat');

                        if (typeof Swal !== 'undefined') {
                            if (isOppositePair) {
                                Swal.fire({
                                    icon: 'info',
                                    title: 'Conflicting Calorie Goals',
                                    text: `"${primaryGoal}" and "${goalName}" require opposite calorie targets (deficit vs. surplus). Would you like to switch to "Reaching body recomposition" instead?`,
                                    showCancelButton: true,
                                    confirmButtonText: 'Use Body Recomposition',
                                    cancelButtonText: 'Keep Current Primary',
                                    confirmButtonColor: '#84cc16'
                                }).then((res) => {
                                    if (res.isConfirmed) {
                                        primaryGoal = 'Reaching body recomposition';
                                        secondaryGoal = '';
                                        renderGoalSelections();
                                    }
                                });
                            } else {
                                Swal.fire({
                                    icon: 'info',
                                    title: 'Goal Already Covered',
                                    text: `"Reaching body recomposition" already combines fat loss and lean muscle gain, so it cannot be paired with "${goalName === 'Reaching body recomposition' ? primaryGoal : goalName}".`,
                                    confirmButtonText: 'Got it',
                                    confirmButtonColor: '#84cc16'
                                });
                            }
                        } else {
                            alert(`"${primaryGoal}" cannot be paired with "${goalName}".`);
                        }
                        return;
                    }

                    const softMismatches = softMismatchMap[primaryGoal] || [];
                    if (primaryGoal && softMismatches.includes(goalName) && typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'info',
                            title: 'Heads Up',
                            text: 'Strict physique or fat-loss goals usually require tighter calorie tracking than a flexible lifestyle. You can still pair them, or switch your primary goal if you want stricter targets.',
                            confirmButtonText: 'Got it',
                            confirmButtonColor: '#84cc16'
                        });
                    }

                    // BMI Safety Guardrail: warn underweight users (BMI < 18.5) against fat-loss goals
                    const userBmi = typeof window.SETUP_GOAL_BMI === 'number' ? window.SETUP_GOAL_BMI : null;
                    const fatLossGoals = ['Losing excess body fat', 'Building a visible six-pack'];
                    if (userBmi !== null && userBmi < 18.5 && fatLossGoals.includes(goalName) && typeof Swal !== 'undefined') {
                        const assignSelectedGoal = (chosen) => {
                            if (!primaryGoal) {
                                primaryGoal = chosen;
                            } else if (!secondaryGoal) {
                                secondaryGoal = chosen;
                            } else {
                                secondaryGoal = chosen;
                            }
                            renderGoalSelections();
                        };
                        Swal.fire({
                            icon: 'warning',
                            title: `Underweight BMI Detected (${userBmi.toFixed(1)})`,
                            text: `At a BMI of ${userBmi.toFixed(1)} (underweight), a calorie deficit for "${goalName}" isn't safe or recommended. Would you like to switch to "Gaining lean body mass" or "Reaching body recomposition" instead?`,
                            showDenyButton: true,
                            showCancelButton: true,
                            confirmButtonText: 'Switch to Lean Muscle Gain',
                            denyButtonText: 'Use Body Recomposition',
                            cancelButtonText: 'Keep Anyway (Maintenance Only)',
                            confirmButtonColor: '#84cc16',
                            denyButtonColor: '#0f172a'
                        }).then((res) => {
                            if (res.isConfirmed) {
                                primaryGoal = 'Gaining lean body mass';
                                secondaryGoal = '';
                                renderGoalSelections();
                            } else if (res.isDenied) {
                                primaryGoal = 'Reaching body recomposition';
                                secondaryGoal = '';
                                renderGoalSelections();
                            } else if (res.dismiss === Swal.DismissReason.cancel) {
                                assignSelectedGoal(goalName);
                            }
                        });
                        return;
                    }

                    // Not currently selected
                    if (!primaryGoal) {
                        primaryGoal = goalName;
                    } else if (!secondaryGoal) {
                        secondaryGoal = goalName;
                    } else {
                        // User already selected 2, replace secondary with this new choice
                        secondaryGoal = goalName;
                    }
                }

                renderGoalSelections();
            };

            // Card Click & Keyboard Event Listeners
            goalCards.forEach(card => {
                card.addEventListener('click', function(e) {
                    e.preventDefault();
                    window.handleGoalCardClick(this);
                });

                card.addEventListener('keydown', function(e) {
                    if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        window.handleGoalCardClick(this);
                    }
                });
            });

            // Initial render of goal selections
            renderGoalSelections();

            // Run initial filter
            filterGoals();

            // Quick Search Listener
            if (searchInput) {
                searchInput.addEventListener('input', function() {
                    searchQuery = this.value.trim().toLowerCase();
                    if (searchQuery.length > 0) {
                        currentCategory = 'all';
                        if (stage2Pill) {
                            stage2Pill.innerHTML = `<span>Search: "${escapeHtml(searchQuery)}"</span>`;
                        }
                        goToStage(2, null);
                    } else {
                        goToStage(1);
                    }
                });
            }

            function filterGoals() {
                let visibleCount = 0;
                goalCards.forEach(card => {
                    const cardCat = card.getAttribute('data-category');
                    const title = (card.getAttribute('data-title') || '').toLowerCase();
                    const desc = (card.getAttribute('data-desc') || '').toLowerCase();

                    const matchesCat = (currentCategory === 'all' || cardCat === currentCategory);
                    const matchesSearch = (!searchQuery || title.includes(searchQuery) || desc.includes(searchQuery));

                    if (matchesCat && matchesSearch) {
                        card.style.removeProperty('display');
                        card.classList.remove('hidden');
                        visibleCount++;
                    } else {
                        card.style.setProperty('display', 'none', 'important');
                        card.classList.add('hidden');
                    }
                });

                if (noResults) {
                    if (visibleCount === 0) {
                        noResults.classList.add('show');
                    } else {
                        noResults.classList.remove('show');
                    }
                }
            }
        })();
