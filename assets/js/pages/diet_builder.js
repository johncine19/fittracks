/**
 * Trainer Diet Builder Controller
 * Extracted from diet_builder.php
 */

const FT_DIET_BUILDER_CONFIG = window.DIET_BUILDER_CONFIG || {};
const csrfToken = FT_DIET_BUILDER_CONFIG.csrfToken || (document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '');
const memberRestriction = FT_DIET_BUILDER_CONFIG.memberRestriction || 'none';
const localFoods = FT_DIET_BUILDER_CONFIG.localFoods || [];

function confirmGeneratePlan(btn, event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    const form = btn.closest('form');
    if (!form) return false;

    if (typeof Swal !== 'undefined') {
        Swal.fire({
            title: 'Auto-Generate Diet Plan?',
            html: '<div style="font-size: 13.5px; color: var(--muted); line-height: 1.5; margin-top: 6px;">This will automatically generate a tailored 7-day meal plan based on the member\'s dietary restriction and fitness goal.<br><br><span style="color: #f59e0b; font-weight: 600;">⚠️ Any draft meals you have added manually will be cleared.</span></div>',
            icon: 'question',
            iconColor: 'var(--diet-accent, #84cc16)',
            showCancelButton: true,
            confirmButtonText: 'Yes, Generate Plan',
            cancelButtonText: 'Cancel',
            confirmButtonColor: 'var(--lime-dark, #65a30d)',
            cancelButtonColor: 'var(--line, #334155)',
            background: 'var(--panel, #121721)',
            color: 'var(--ink, #ffffff)',
            reverseButtons: true,
            focusCancel: true
        }).then((result) => {
            if (result.isConfirmed) {
                Swal.fire({
                    title: 'Generating Diet Plan...',
                    html: '<div style="font-size: 13.5px; color: var(--muted); margin-top: 6px;">Balancing nutrition and generating weekly schedule...</div>',
                    allowOutsideClick: false,
                    allowEscapeKey: false,
                    showConfirmButton: false,
                    background: 'var(--panel, #121721)',
                    color: 'var(--ink, #ffffff)',
                    didOpen: () => {
                        Swal.showLoading();
                    }
                });
                form.submit();
            }
        });
    } else if (confirm('Auto-generate a dietary plan? This will clear any draft meals you have added manually.')) {
        form.submit();
    }
    return false;
}

function confirmPublishPlan(btn, event, mealCount) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    const form = btn.closest('form');
    if (!form) return false;

    // Check if the plan is empty
    if (typeof mealCount !== 'undefined' && parseInt(mealCount, 10) <= 0) {
        if (typeof Swal !== 'undefined') {
            Swal.fire({
                title: 'Cannot Publish Empty Plan',
                html: '<div style="font-size: 13.5px; color: var(--muted); line-height: 1.5; margin-top: 6px;">This diet plan has no scheduled meals yet. Please add at least one meal or use <strong>Generate Plan</strong> before publishing it to the member.</div>',
                icon: 'warning',
                iconColor: '#f59e0b',
                confirmButtonText: 'Understood',
                confirmButtonColor: 'var(--lime-dark, #65a30d)',
                background: 'var(--panel, #121721)',
                color: 'var(--ink, #ffffff)'
            });
        } else {
            alert('Cannot publish an empty diet plan. Please add at least one meal before publishing.');
        }
        return false;
    }

    const cfg = window.DIET_BUILDER_CONFIG || {};
    const exceededDays = Array.isArray(cfg.exceededDays) ? cfg.exceededDays : [];
    let noticeHtml = '';

    if (exceededDays.length > 0) {
        const targetCalsStr = cfg.targetCalories ? `${Number(cfg.targetCalories).toLocaleString()} kcal` : 'target';
        const dayItems = exceededDays.map(d => `<li style="margin-bottom: 2px;"><strong>${escapeHtml(d.day_name)}:</strong> ${Number(d.calories).toLocaleString()} kcal (<span style="color:#f59e0b; font-weight:700;">+${Number(d.diff).toLocaleString()} kcal</span> over target)</li>`).join('');
        noticeHtml = `
            <div style="margin-top: 14px; padding: 10px 14px; border-radius: 8px; background: rgba(245, 158, 11, 0.1); border: 1px solid rgba(245, 158, 11, 0.3); color: var(--ink, #fff); font-size: 12.5px; text-align: left; line-height: 1.45;">
                <div style="font-weight: 700; color: #f59e0b; display: flex; align-items: center; gap: 5px; margin-bottom: 4px;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    <span>Calorie Advisory Notice:</span>
                </div>
                <div>The following day(s) exceed the member's daily target (${escapeHtml(targetCalsStr)}):</div>
                <ul style="margin: 6px 0 6px 18px; padding: 0;">
                    ${dayItems}
                </ul>
                <div style="font-size: 11.5px; color: var(--muted, #94a3b8); margin-top: 4px;">
                    This is permitted for surplus bulking or high-training days. You can still publish this plan.
                </div>
            </div>
        `;
    }

    if (typeof Swal !== 'undefined') {
        Swal.fire({
            title: 'Publish Diet Plan?',
            html: '<div style="font-size: 13.5px; color: var(--muted); line-height: 1.5; margin-top: 6px;">This will publish the diet plan and make it immediately active and visible to the member on their dashboard.</div>' + noticeHtml,
            icon: exceededDays.length > 0 ? 'info' : 'question',
            iconColor: exceededDays.length > 0 ? '#f59e0b' : 'var(--diet-accent, #84cc16)',
            showCancelButton: true,
            confirmButtonText: 'Yes, Publish Plan',
            cancelButtonText: 'Cancel',
            confirmButtonColor: 'var(--lime-dark, #65a30d)',
            cancelButtonColor: 'var(--line, #334155)',
            background: 'var(--panel, #121721)',
            color: 'var(--ink, #ffffff)',
            reverseButtons: true
        }).then((result) => {
            if (result.isConfirmed) {
                form.submit();
            }
        });
    } else if (confirm('Publish this diet plan?')) {
        form.submit();
    }
    return false;
}

function confirmRemoveMeal(target, event, dayName, isLastMeal) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    const form = target && target.tagName === 'FORM' ? target : target?.closest('form');
    if (!form) return false;

    const titleText = isLastMeal ? 'Remove Only Meal?' : 'Remove Meal?';
    const descHtml = isLastMeal 
        ? `<div style="font-size: 13.5px; color: var(--muted); line-height: 1.5; margin-top: 6px;">Are you sure you want to remove this meal from <strong>${dayName}</strong>?<br><br><span style="color: #ef4444; font-weight: 600;">⚠️ This is the only meal left in this diet plan. Removing it will leave the plan with no meals scheduled.</span></div>`
        : `<div style="font-size: 13.5px; color: var(--muted); line-height: 1.5; margin-top: 6px;">Are you sure you want to remove this meal from <strong>${dayName}</strong>?</div>`;

    if (typeof Swal !== 'undefined') {
        Swal.fire({
            title: titleText,
            html: descHtml,
            icon: 'warning',
            iconColor: '#ef4444',
            showCancelButton: true,
            confirmButtonText: 'Yes, Remove',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#ef4444',
            cancelButtonColor: 'var(--line, #334155)',
            background: 'var(--panel, #121721)',
            color: 'var(--ink, #ffffff)',
            reverseButtons: true,
            focusCancel: true
        }).then((result) => {
            if (result.isConfirmed) {
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit();
                } else {
                    form.submit();
                }
            }
        });
    } else if (confirm(`Remove this meal from ${dayName}?` + (isLastMeal ? ' This is the only meal left in this plan.' : ''))) {
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }
    }
    return false;
}

function confirmDiscardDraft(btn, event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    const form = btn && btn.tagName === 'FORM' ? btn : btn?.closest('form');
    if (!form) return false;

    if (typeof Swal !== 'undefined') {
        Swal.fire({
            title: 'Discard Draft Changes?',
            html: '<div style="font-size: 13.5px; color: var(--muted); line-height: 1.5; margin-top: 6px;">Are you sure you want to discard all unpublished changes in this draft?<br><br><span style="color: #ef4444; font-weight: 600;">⚠️ The member\'s current active diet plan will be restored.</span></div>',
            icon: 'warning',
            iconColor: '#ef4444',
            showCancelButton: true,
            confirmButtonText: 'Yes, Discard Draft',
            cancelButtonText: 'Keep Editing',
            confirmButtonColor: '#ef4444',
            cancelButtonColor: 'var(--line, #334155)',
            background: 'var(--panel, #121721)',
            color: 'var(--ink, #ffffff)',
            reverseButtons: true,
            focusCancel: true
        }).then((result) => {
            if (result.isConfirmed) {
                form.submit();
            }
        });
    } else if (confirm('Discard all draft changes and restore the member\'s active plan?')) {
        form.submit();
    }
    return false;
}

function handleBackClick(anchor, event, mealCount, hasActivePlan) {
    if (parseInt(mealCount, 10) === 0 && hasActivePlan) {
        if (event) {
            event.preventDefault();
            event.stopPropagation();
        }
        if (typeof Swal !== 'undefined') {
            Swal.fire({
                title: 'Empty Draft Plan',
                html: '<div style="font-size: 13.5px; color: var(--muted); line-height: 1.5; margin-top: 6px;">You have removed all meals from this draft.<br><br>Would you like to <strong>revert to the member\'s active plan</strong>, or keep this empty draft?</div>',
                icon: 'warning',
                iconColor: '#f59e0b',
                showCancelButton: true,
                showDenyButton: true,
                confirmButtonText: 'Revert to Active Plan',
                denyButtonText: 'Keep Empty Draft',
                cancelButtonText: 'Stay on Page',
                confirmButtonColor: '#ef4444',
                denyButtonColor: 'var(--line, #334155)',
                cancelButtonColor: 'transparent',
                background: 'var(--panel, #121721)',
                color: 'var(--ink, #ffffff)',
                reverseButtons: false
            }).then((result) => {
                if (result.isConfirmed) {
                    const discardForm = document.getElementById('form-discard-draft');
                    if (discardForm) {
                        discardForm.submit();
                    } else {
                        window.location.href = anchor.href;
                    }
                } else if (result.isDenied) {
                    window.location.href = anchor.href;
                }
            });
            return false;
        }
    }
    return true;
}

function updateMacros() {
    const p = parseFloat(document.getElementById('calc_p').value) || 0;
    const c = parseFloat(document.getElementById('calc_c').value) || 0;
    const f = parseFloat(document.getElementById('calc_f').value) || 0;
    const calsInput = document.getElementById('calc_cals');
    if (calsInput) {
        calsInput.value = Math.round((p * 4) + (c * 4) + (f * 9));
    }
}

let isOnlineSearch = false;
let searchDebounce = null;
// localFoods defined from FT_DIET_BUILDER_CONFIG
// memberRestriction defined from FT_DIET_BUILDER_CONFIG

function isDietaryCompatible(foodRestriction, targetRestriction) {
    // Server already strictly pre-filters localFoods via centralized eligibility service.
    // Do NOT weaken halal/allergen/restriction checks client-side.
    if (!targetRestriction || targetRestriction === 'none' || targetRestriction === 'all') {
        return true;
    }
    const r = (foodRestriction || 'none').toLowerCase().trim();
    const target = targetRestriction.toLowerCase().trim();
    if (r === target) return true;
    if (target === 'vegetarian') {
        return r === 'vegetarian' || r === 'vegan';
    }
    if (target === 'pescatarian') {
        return r === 'pescatarian' || r === 'vegetarian' || r === 'vegan';
    }
    return false;
}

let selectedLocalFoodObj = null;

function syncServingPillsUI(servings) {
    document.querySelectorAll('#serving_pills_row .serving-pill').forEach(btn => {
        const val = parseFloat(btn.getAttribute('data-servings'));
        btn.classList.toggle('is-active', !isNaN(val) && Math.abs(val - servings) < 0.01);
    });
}

function setCatalogServings(val) {
    const servingsInput = document.getElementById('meal_servings');
    if (servingsInput) {
        servingsInput.value = String(val);
    }
    syncServingPillsUI(val);
    onCatalogServingsChange();
}

function updateCatalogPreviewCard(item, servings) {
    const previewCard = document.getElementById('catalog_selected_preview');
    if (!previewCard || !item) return;

    const baseCals = parseFloat(item.calories) || 0;
    const basePro  = parseFloat(item.protein_g) || 0;
    const baseCarb = parseFloat(item.carbs_g) || 0;
    const baseFat  = parseFloat(item.fat_g) || 0;

    const scaledCals = Math.round(baseCals * servings);
    const scaledPro  = Math.round(basePro * servings * 10) / 10;
    const scaledCarb = Math.round(baseCarb * servings * 10) / 10;
    const scaledFat  = Math.round(baseFat * servings * 10) / 10;

    const baseServing = item.serving_size || '1 serving';
    const portionText = Math.abs(servings - 1) < 0.01 ? baseServing : `${servings}× ${baseServing}`;

    const imgEl = document.getElementById('preview_dish_img');
    const nameEl = document.getElementById('preview_dish_name');
    const portionEl = document.getElementById('preview_dish_portion');
    const calsEl = document.getElementById('preview_dish_cals');
    const pEl = document.getElementById('preview_dish_p');
    const cEl = document.getElementById('preview_dish_c');
    const fEl = document.getElementById('preview_dish_f');

    const imgSrc = item.image || item.image_url || '';
    if (imgEl) {
        if (imgSrc) {
            imgEl.src = imgSrc;
            imgEl.style.display = 'block';
        } else {
            imgEl.style.display = 'none';
        }
    }
    if (nameEl) nameEl.textContent = item.name || 'Selected Dish';
    if (portionEl) portionEl.textContent = portionText;
    if (calsEl) calsEl.textContent = scaledCals;
    if (pEl) pEl.textContent = `${scaledPro}g`;
    if (cEl) cEl.textContent = `${scaledCarb}g`;
    if (fEl) fEl.textContent = `${scaledFat}g`;

    syncServingPillsUI(servings);
    previewCard.style.display = 'flex';
}

function toggleCustomProfessionalMode(isCustom) {
    const modeInput = document.getElementById('meal_entry_mode');
    const foodIdInput = document.getElementById('selected_food_id');
    const previewCard = document.getElementById('catalog_selected_preview');
    const customFieldsWrap = document.getElementById('custom_entry_fields_wrap');
    const foodItemsInput = document.getElementById('meal_food_items');
    const pInput = document.getElementById('calc_p');
    const cInput = document.getElementById('calc_c');
    const fInput = document.getElementById('calc_f');
    const clearBtn = document.getElementById('food_trigger_clear');
    const triggerLabel = document.getElementById('food_trigger_label');
    const mealTypeSelect = document.getElementById('meal_type_select');

    if (isCustom) {
        selectedLocalFoodId = null;
        selectedLocalFoodObj = null;
        if (foodIdInput) foodIdInput.value = '';
        if (modeInput) modeInput.value = 'custom_professional';
        if (previewCard) previewCard.style.display = 'none';
        if (customFieldsWrap) customFieldsWrap.style.display = 'flex';
        if (foodItemsInput) foodItemsInput.setAttribute('required', 'required');
        if (clearBtn) clearBtn.style.display = 'none';
        if (triggerLabel) {
            const typeName = mealTypeSelect ? mealTypeSelect.value : 'dish';
            triggerLabel.textContent = `Select a ${typeName} dish...`;
        }
        document.querySelectorAll('.custom-food-item').forEach(el => el.classList.remove('is-selected'));
        [pInput, cInput, fInput].forEach(el => {
            if (el) {
                el.readOnly = false;
                el.removeAttribute('readonly');
            }
        });
        updateMacros();
    } else {
        if (modeInput) modeInput.value = 'catalog';
        if (customFieldsWrap) customFieldsWrap.style.display = 'none';
        if (foodItemsInput) foodItemsInput.removeAttribute('required');
        if (previewCard && selectedLocalFoodObj) {
            previewCard.style.display = 'flex';
        }
    }
}

function onCatalogServingsChange() {
    if (!selectedLocalFoodObj) return;
    const servingsInput = document.getElementById('meal_servings');
    let servings = parseFloat(servingsInput?.value || '1');
    if (isNaN(servings) || servings < 0.25) servings = 0.25;
    if (servings > 5) servings = 5;

    const pInput = document.getElementById('calc_p');
    const cInput = document.getElementById('calc_c');
    const fInput = document.getElementById('calc_f');
    const calsInput = document.getElementById('calc_cals');
    const foodItemsInput = document.getElementById('meal_food_items');

    const baseCals = parseFloat(selectedLocalFoodObj.calories) || 0;
    const basePro  = parseFloat(selectedLocalFoodObj.protein_g) || 0;
    const baseCarb = parseFloat(selectedLocalFoodObj.carbs_g) || 0;
    const baseFat  = parseFloat(selectedLocalFoodObj.fat_g) || 0;

    if (calsInput) calsInput.value = Math.round(baseCals * servings);
    if (pInput) pInput.value = Math.round(basePro * servings * 10) / 10;
    if (cInput) cInput.value = Math.round(baseCarb * servings * 10) / 10;
    if (fInput) fInput.value = Math.round(baseFat * servings * 10) / 10;
    if (foodItemsInput) {
        const baseServing = selectedLocalFoodObj.serving_size || '1 serving';
        const prefix = Math.abs(servings - 1) < 0.01 ? baseServing : `${servings}x ${baseServing}`;
        foodItemsInput.value = `${prefix} of ${selectedLocalFoodObj.name}`;
    }
    updateCatalogPreviewCard(selectedLocalFoodObj, servings);
}

let selectedLocalFoodId = null;

function closeAllDropdowns() {
    const menus = [
        { menu: document.getElementById('day_custom_menu'), trigger: document.getElementById('day_dropdown_trigger'), arrow: document.getElementById('day_trigger_arrow'), wrap: document.getElementById('wrap_day_of_week') },
        { menu: document.getElementById('meal_type_custom_menu'), trigger: document.getElementById('meal_type_dropdown_trigger'), arrow: document.getElementById('meal_type_trigger_arrow'), wrap: document.getElementById('wrap_meal_type') },
        { menu: document.getElementById('custom_food_menu'), trigger: document.getElementById('food_dropdown_trigger'), arrow: document.getElementById('food_trigger_arrow'), wrap: document.getElementById('wrap_local_food') }
    ];

    menus.forEach(item => {
        if (item.menu) item.menu.style.display = 'none';
        if (item.trigger) item.trigger.classList.remove('is-open');
        if (item.arrow) item.arrow.style.transform = 'rotate(0deg)';
        if (item.wrap) item.wrap.style.zIndex = '';
    });
}

function toggleCustomSelect(param1, param2) {
    if (param1 && typeof param1.stopPropagation === 'function') {
        param1.stopPropagation();
    }

    let type = null;
    let forceState = null;

    if (typeof param1 === 'string') {
        type = param1;
        if (typeof param2 === 'boolean') forceState = param2;
    } else if (typeof param2 === 'string') {
        type = param2;
    }

    if (!type) return;

    const map = {
        'day': { menu: document.getElementById('day_custom_menu'), trigger: document.getElementById('day_dropdown_trigger'), arrow: document.getElementById('day_trigger_arrow'), wrap: document.getElementById('wrap_day_of_week') },
        'meal': { menu: document.getElementById('meal_type_custom_menu'), trigger: document.getElementById('meal_type_dropdown_trigger'), arrow: document.getElementById('meal_type_trigger_arrow'), wrap: document.getElementById('wrap_meal_type') },
        'food': { menu: document.getElementById('custom_food_menu'), trigger: document.getElementById('food_dropdown_trigger'), arrow: document.getElementById('food_trigger_arrow'), wrap: document.getElementById('wrap_local_food') }
    };

    const target = map[type];
    if (!target || !target.menu || !target.trigger) return;

    const isCurrentlyOpen = (target.menu.style.display === 'block');
    const shouldOpen = (forceState !== null) ? !!forceState : !isCurrentlyOpen;

    // Close all open dropdowns first
    closeAllDropdowns();

    if (shouldOpen) {
        target.menu.style.display = 'block';
        target.trigger.classList.add('is-open');
        if (target.arrow) target.arrow.style.transform = 'rotate(180deg)';
        if (target.wrap) target.wrap.style.zIndex = '1050';
    }
}

function toggleCustomFoodDropdown(forceOrEvent) {
    if (forceOrEvent && typeof forceOrEvent.stopPropagation === 'function') {
        forceOrEvent.stopPropagation();
        toggleCustomSelect('food');
    } else if (typeof forceOrEvent === 'boolean') {
        toggleCustomSelect('food', forceOrEvent);
    } else {
        toggleCustomSelect('food');
    }
}

function selectDayOfWeek(num, name, event) {
    if (event && typeof event.stopPropagation === 'function') {
        event.stopPropagation();
    }
    closeAllDropdowns();
    switchDay(num);
}

function selectMealType(type, event) {
    if (event && typeof event.stopPropagation === 'function') {
        event.stopPropagation();
    }
    closeAllDropdowns();
    const input = document.getElementById('meal_type_select');
    if (input) input.value = type;

    const label = document.getElementById('meal_type_trigger_label');
    if (label) label.textContent = type;

    const icons = {
        'Breakfast': '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/></svg>',
        'Lunch': '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/></svg>',
        'Dinner': '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>',
        'Snack': '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>'
    };
    const iconContainer = document.getElementById('meal_type_trigger_icon');
    if (iconContainer && icons[type]) {
        iconContainer.innerHTML = icons[type];
    }

    document.querySelectorAll('#meal_type_custom_menu .custom-select-option').forEach(el => {
        el.classList.toggle('is-selected', el.getAttribute('data-meal-type') === type);
    });

    updateLocalFoodDropdown();
}

function clearLocalFoodSelection(event) {
    if (event && typeof event.stopPropagation === 'function') {
        event.stopPropagation();
    }
    selectedLocalFoodId = null;
    selectedLocalFoodObj = null;
    const foodIdInput = document.getElementById('selected_food_id');
    const modeInput = document.getElementById('meal_entry_mode');
    const previewCard = document.getElementById('catalog_selected_preview');
    const servingsInput = document.getElementById('meal_servings');
    const customToggle = document.getElementById('toggle_custom_professional_entry');
    if (foodIdInput) foodIdInput.value = '';
    if (modeInput) modeInput.value = (customToggle && customToggle.checked) ? 'custom_professional' : 'catalog';
    if (previewCard) previewCard.style.display = 'none';
    if (servingsInput) servingsInput.value = '1';
    syncServingPillsUI(1);

    const triggerLabel = document.getElementById('food_trigger_label');
    const clearBtn = document.getElementById('food_trigger_clear');
    const mealTypeSelect = document.getElementById('meal_type_select');
    const foodItemsInput = document.getElementById('meal_food_items');
    const pInput = document.getElementById('calc_p');
    const cInput = document.getElementById('calc_c');
    const fInput = document.getElementById('calc_f');
    const calsInput = document.getElementById('calc_cals');
    const imgInput = document.getElementById('meal_image_url');
    const indicator = document.getElementById('autofill_indicator');
    const indicatorText = document.getElementById('autofill_indicator_text');

    const typeName = mealTypeSelect ? mealTypeSelect.value : 'dish';
    if (triggerLabel) triggerLabel.textContent = `Select a ${typeName} dish...`;
    if (clearBtn) clearBtn.style.display = 'none';
    document.querySelectorAll('.custom-food-item').forEach(el => el.classList.remove('is-selected'));

    if (foodItemsInput) foodItemsInput.value = '';
    if (pInput) { pInput.value = 0; pInput.readOnly = false; }
    if (cInput) { cInput.value = 0; cInput.readOnly = false; }
    if (fInput) { fInput.value = 0; fInput.readOnly = false; }
    if (calsInput) calsInput.value = 0;
    if (imgInput) imgInput.value = '';

    if (indicator && indicatorText) {
        indicatorText.textContent = 'Local food selection cleared.';
        indicator.style.display = 'inline-flex';
        setTimeout(() => { indicator.style.display = 'none'; }, 2000);
    }
}

function updateLocalFoodDropdown() {
    const mealTypeSelect = document.getElementById('meal_type_select');
    const listContainer = document.getElementById('custom_food_list');
    const countBadge = document.getElementById('food_trigger_badge');
    const countSpan = document.getElementById('library_item_count');
    const triggerLabel = document.getElementById('food_trigger_label');
    const clearBtn = document.getElementById('food_trigger_clear');
    if (!listContainer || !mealTypeSelect) return;

    const currentMealType = mealTypeSelect.value;

    // localFoods is already strictly pre-filtered server-side for verification, gym scope, and all member restrictions
    const seenNames = new Set();
    const matchingFoods = [];
    for (const f of localFoods) {
        const matchesType = !currentMealType || f.meal_type.toLowerCase() === currentMealType.toLowerCase();
        if (matchesType) {
            const normName = (f.name || '').trim().toLowerCase();
            if (!seenNames.has(normName)) {
                seenNames.add(normName);
                matchingFoods.push(f);
            }
        }
    }

    if (countBadge) {
        countBadge.textContent = matchingFoods.length;
    }
    if (countSpan) {
        const dietNote = (memberRestriction && memberRestriction !== 'none') ? ` (${memberRestriction.replace(/-/g, ' ')})` : '';
        countSpan.textContent = `${matchingFoods.length} verified dish${matchingFoods.length === 1 ? '' : 'es'} available${dietNote}`;
    }

    // Reset or update trigger label
    if (selectedLocalFoodId && !matchingFoods.some(f => parseInt(f.food_id, 10) === selectedLocalFoodId)) {
        selectedLocalFoodId = null;
        if (triggerLabel) triggerLabel.textContent = `Select a ${currentMealType} dish...`;
        if (clearBtn) clearBtn.style.display = 'none';
    } else if (!selectedLocalFoodId && triggerLabel) {
        triggerLabel.textContent = `Select a ${currentMealType} dish...`;
    }

    if (matchingFoods.length === 0) {
        const hasRestriction = !!(memberRestriction && memberRestriction !== 'none');
        const dietLabel = hasRestriction
            ? memberRestriction.replace(/-/g, ' ').replace(/\b\w/g, c => c.toUpperCase())
            : '';
        const emptyHint = hasRestriction
            ? `No verified dishes in your Food Library are tagged for <strong>${escapeHtml(dietLabel)}</strong> (${escapeHtml(currentMealType)}). Tag compliant dishes in Food Library or check <strong>"Custom coach entry"</strong> below.`
            : `Import or verify ${escapeHtml(currentMealType)} dishes in Food Library, or check <strong>"Custom coach entry"</strong> below.`;
        listContainer.innerHTML = `
            <div style="padding: 18px 14px; text-align: center; color: var(--muted); font-size: 12.5px;">
                <p style="margin: 0 0 6px; font-weight: 700; color: var(--ink);">No verified ${hasRestriction ? escapeHtml(dietLabel) + ' ' : ''}${escapeHtml(currentMealType)} dishes found</p>
                <p style="margin: 0; font-size: 11.5px; line-height: 1.45; opacity: 0.9;">${emptyHint}</p>
            </div>
        `;
        return;
    }

    listContainer.innerHTML = matchingFoods.map(food => {
        const id = parseInt(food.food_id, 10);
        const isSelected = (selectedLocalFoodId === id);
        const img = food.image_url || '';
        const dietTag = (food.dietary_restriction && food.dietary_restriction !== 'none') 
            ? `<span class="custom-food-tag">${escapeHtml(food.dietary_restriction)}</span>` 
            : '';
        const serving = food.serving_size ? `<span>${escapeHtml(food.serving_size)}</span> &bull; ` : '';

        return `
            <div class="custom-food-item ${isSelected ? 'is-selected' : ''}" data-food-id="${id}">
                ${img ? `<img src="${escapeHtml(img)}" class="custom-food-thumb" alt="${escapeHtml(food.name)}" onerror="this.style.display='none'">` : `
                    <div class="custom-food-thumb" style="display: flex; align-items: center; justify-content: center; color: var(--muted);">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/></svg>
                    </div>
                `}
                <div style="flex: 1; min-width: 0;">
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 6px;">
                        <span class="custom-food-title">${escapeHtml(food.name)}</span>
                        ${dietTag}
                    </div>
                    <div class="custom-food-meta">
                        ${serving}
                        <span class="custom-food-cal">${escapeHtml(food.calories)} kcal</span>
                        <span style="opacity: 0.5;">&bull;</span>
                        <span>P: ${escapeHtml(food.protein_g)}g</span>
                        <span>C: ${escapeHtml(food.carbs_g)}g</span>
                        <span>F: ${escapeHtml(food.fat_g)}g</span>
                    </div>
                </div>
            </div>
        `;
    }).join('');

    // Attach click listeners to options
    listContainer.querySelectorAll('.custom-food-item').forEach(el => {
        el.addEventListener('click', function(e) {
            e.stopPropagation();
            const id = parseInt(this.getAttribute('data-food-id'), 10);
            const chosen = localFoods.find(f => parseInt(f.food_id, 10) === id);
            if (chosen) {
                selectedLocalFoodId = id;
                if (triggerLabel) {
                    triggerLabel.textContent = `${chosen.name} (${chosen.calories} kcal)`;
                }
                if (clearBtn) {
                    clearBtn.style.display = 'inline-flex';
                }
                closeAllDropdowns();
                updateLocalFoodDropdown();
                selectFoodItem(chosen, false);
            }
        });
    });
}

function selectFoodItem(item, syncMealType = true) {
    selectedLocalFoodObj = item;
    const foodIdInput = document.getElementById('selected_food_id');
    const modeInput = document.getElementById('meal_entry_mode');
    const customFieldsWrap = document.getElementById('custom_entry_fields_wrap');
    const servingsInput = document.getElementById('meal_servings');
    const customToggle = document.getElementById('toggle_custom_professional_entry');
    if (foodIdInput) foodIdInput.value = item.food_id || '';
    if (modeInput) modeInput.value = 'catalog';
    if (customToggle) customToggle.checked = false;
    if (customFieldsWrap) customFieldsWrap.style.display = 'none';
    if (servingsInput) servingsInput.value = '1';

    const foodItemsInput = document.getElementById('meal_food_items');
    if (foodItemsInput) foodItemsInput.removeAttribute('required');
    const pInput = document.getElementById('calc_p');
    const cInput = document.getElementById('calc_c');
    const fInput = document.getElementById('calc_f');
    const calsInput = document.getElementById('calc_cals');
    const imgInput = document.getElementById('meal_image_url');
    const indicator = document.getElementById('autofill_indicator');
    const indicatorText = document.getElementById('autofill_indicator_text');

    const name = item.name;
    const cals = (item.calories !== undefined && item.calories !== null) ? item.calories : (item.calories_100g || 0);
    const pro = (item.protein_g !== undefined && item.protein_g !== null) ? item.protein_g : (item.protein_100g || 0);
    const carbs = (item.carbs_g !== undefined && item.carbs_g !== null) ? item.carbs_g : (item.carbs_100g || 0);
    const fat = (item.fat_g !== undefined && item.fat_g !== null) ? item.fat_g : (item.fat_100g || 0);
    const img = item.image || item.image_url || '';

    if (foodItemsInput) {
        foodItemsInput.value = item.serving_size ? `${item.serving_size} of ${name}` : name;
    }
    if (pInput) { pInput.value = pro; pInput.readOnly = true; }
    if (cInput) { cInput.value = carbs; cInput.readOnly = true; }
    if (fInput) { fInput.value = fat; fInput.readOnly = true; }
    if (calsInput) calsInput.value = cals;
    if (imgInput) imgInput.value = img;

    updateCatalogPreviewCard(item, 1);

    if (syncMealType && item.meal_type) {
        selectMealType(item.meal_type);
    }

    if (indicator) {
        if (indicatorText) {
            indicatorText.textContent = `Selected "${name}" (${cals} kcal · ${pro}g P) auto-filled!`;
        }
        indicator.style.display = 'inline-flex';
        setTimeout(() => { indicator.style.display = 'none'; }, 4000);
    }
}

// csrfToken defined from FT_DIET_BUILDER_CONFIG
let currentActiveDay = 1;
let selectedTargetDays = [1];

function toggleTargetDay(dayNum) {
    dayNum = parseInt(dayNum, 10);
    const idx = selectedTargetDays.indexOf(dayNum);
    if (idx > -1) {
        if (selectedTargetDays.length > 1) {
            selectedTargetDays.splice(idx, 1);
        }
    } else {
        selectedTargetDays.push(dayNum);
        selectedTargetDays.sort((a, b) => a - b);
    }
    syncTargetDaysUI();
}

function setTargetDaysPreset(preset) {
    if (preset === 'active') {
        selectedTargetDays = [currentActiveDay];
    } else if (preset === 'weekdays') {
        selectedTargetDays = [1, 2, 3, 4, 5];
    } else if (preset === 'all') {
        selectedTargetDays = [1, 2, 3, 4, 5, 6, 7];
    } else if (preset === 'weekend') {
        selectedTargetDays = [6, 7];
    }
    syncTargetDaysUI();
}

function syncTargetDaysUI() {
    const daysMapJs = {1:'Mon', 2:'Tue', 3:'Wed', 4:'Thu', 5:'Fri', 6:'Sat', 7:'Sun'};
    const daysFullMapJs = {1:'Monday', 2:'Tuesday', 3:'Wednesday', 4:'Thursday', 5:'Friday', 6:'Saturday', 7:'Sunday'};
    
    // Update chip classes
    document.querySelectorAll('#target_days_pills .day-chip').forEach(btn => {
        const d = parseInt(btn.getAttribute('data-day'), 10);
        btn.classList.toggle('is-active', selectedTargetDays.includes(d));
    });

    // Update hidden inputs
    const inputsContainer = document.getElementById('target_days_inputs');
    if (inputsContainer) {
        inputsContainer.innerHTML = selectedTargetDays.map(d => `<input type="hidden" name="days_of_week[]" value="${d}">`).join('');
    }

    // Update count badge
    const badge = document.getElementById('target_days_count_badge');
    if (badge) {
        if (selectedTargetDays.length === 1) {
            badge.textContent = `1 day (${daysFullMapJs[selectedTargetDays[0]]})`;
        } else if (selectedTargetDays.length === 5 && selectedTargetDays.join(',') === '1,2,3,4,5') {
            badge.textContent = `5 days (Mon - Fri)`;
        } else if (selectedTargetDays.length === 7) {
            badge.textContent = `All 7 days`;
        } else {
            badge.textContent = `${selectedTargetDays.length} days (${selectedTargetDays.map(d => daysMapJs[d]).join(', ')})`;
        }
    }

    // Update Submit Button Text
    const submitBtnText = document.getElementById('btn_submit_add_meal_text');
    if (submitBtnText) {
        if (selectedTargetDays.length === 1) {
            submitBtnText.textContent = `Add Meal to Plan`;
        } else if (selectedTargetDays.length === 5 && selectedTargetDays.join(',') === '1,2,3,4,5') {
            submitBtnText.textContent = `Add Meal to 5 Days (M-F)`;
        } else if (selectedTargetDays.length === 7) {
            submitBtnText.textContent = `Add Meal to All 7 Days`;
        } else {
            submitBtnText.textContent = `Add Meal to ${selectedTargetDays.length} Days`;
        }
    }
}

function quickSelectMealSlot(dayNum, mealType) {
    switchDay(dayNum);
    setTargetDaysPreset('active');
    const customToggle = document.getElementById('toggle_custom_professional_entry');
    if (customToggle && customToggle.checked) {
        customToggle.checked = false;
        toggleCustomProfessionalMode(false);
    }
    selectMealType(mealType);
    const wrap = document.getElementById('wrap_local_food');
    const trigger = document.getElementById('food_dropdown_trigger');
    if (wrap) {
        wrap.scrollIntoView({ behavior: 'smooth', block: 'center' });
        if (trigger) {
            trigger.classList.remove('is-pulsing');
            void trigger.offsetWidth;
            trigger.classList.add('is-pulsing');
        }
        setTimeout(() => {
            toggleCustomSelect('food', true);
        }, 180);
    }
}

function openCopyDayModal(sourceDayNum, sourceDayName, mealCount) {
    const days = [
        { num: 1, name: 'Monday' },
        { num: 2, name: 'Tuesday' },
        { num: 3, name: 'Wednesday' },
        { num: 4, name: 'Thursday' },
        { num: 5, name: 'Friday' },
        { num: 6, name: 'Saturday' },
        { num: 7, name: 'Sunday' }
    ];
    
    const targets = days.filter(d => d.num !== sourceDayNum);
    let checkboxesHtml = targets.map(t => `
        <label style="display: flex; align-items: center; justify-content: space-between; padding: 9px 12px; background: rgba(255,255,255,0.03); border: 1px solid var(--diet-border); border-radius: 8px; cursor: pointer; margin-bottom: 6px; transition: border-color 0.15s;">
            <span style="font-weight: 600; font-size: 13px; color: var(--ink);">${t.name}</span>
            <input type="checkbox" value="${t.num}" class="swal-target-day-cb" ${t.num <= 5 ? 'checked' : ''} style="width: 17px; height: 17px; accent-color: var(--diet-accent); cursor: pointer;">
        </label>
    `).join('');

    Swal.fire({
        title: `Copy ${sourceDayName} Menu`,
        html: `
            <div style="text-align: left; font-size: 13px;">
                <p style="color: var(--diet-muted); margin: 0 0 12px; line-height: 1.4;">Copy all <strong>${mealCount} meals</strong> from <strong>${sourceDayName}</strong> to other days:</p>
                <div style="display: flex; gap: 6px; margin-bottom: 12px; flex-wrap: wrap;">
                    <button type="button" onclick="document.querySelectorAll('.swal-target-day-cb').forEach(c => c.checked = (parseInt(c.value) <= 5));" style="padding: 4px 9px; border-radius: 5px; font-size: 11px; font-weight: 600; background: var(--surface); color: var(--ink); border: 1px solid var(--diet-border); cursor: pointer;">Select Weekdays</button>
                    <button type="button" onclick="document.querySelectorAll('.swal-target-day-cb').forEach(c => c.checked = true);" style="padding: 4px 9px; border-radius: 5px; font-size: 11px; font-weight: 600; background: var(--surface); color: var(--ink); border: 1px solid var(--diet-border); cursor: pointer;">Select All</button>
                    <button type="button" onclick="document.querySelectorAll('.swal-target-day-cb').forEach(c => c.checked = false);" style="padding: 4px 9px; border-radius: 5px; font-size: 11px; font-weight: 600; background: var(--surface); color: var(--ink); border: 1px solid var(--diet-border); cursor: pointer;">Deselect All</button>
                </div>
                <div style="max-height: 200px; overflow-y: auto; margin-bottom: 12px; padding-right: 4px;">
                    ${checkboxesHtml}
                </div>
                <label style="display: flex; align-items: center; gap: 8px; font-size: 12px; color: var(--diet-muted); cursor: pointer; padding-top: 10px; border-top: 1px solid var(--diet-border);">
                    <input type="checkbox" id="swal_replace_existing" checked style="width: 15px; height: 15px; accent-color: var(--diet-accent); cursor: pointer;">
                    <span>Replace existing meals on target days</span>
                </label>
            </div>
        `,
        showCancelButton: true,
        confirmButtonText: '⚡ Copy Menu Now',
        cancelButtonText: 'Cancel',
        confirmButtonColor: 'var(--lime-dark, #65a30d)',
        cancelButtonColor: 'var(--line, #334155)',
        background: 'var(--panel, #121721)',
        color: 'var(--ink, #ffffff)',
        reverseButtons: true,
        preConfirm: () => {
            const selected = Array.from(document.querySelectorAll('.swal-target-day-cb:checked')).map(c => c.value);
            if (selected.length === 0) {
                Swal.showValidationMessage('Please select at least one day to copy to.');
                return false;
            }
            const replace = document.getElementById('swal_replace_existing').checked ? 1 : 0;
            return { targetDays: selected, replaceExisting: replace };
        }
    }).then(result => {
        if (result && result.isConfirmed) {
            submitCopyDayForm(sourceDayNum, result.value.targetDays, result.value.replaceExisting);
        }
    });
}

function submitCopyDayForm(fromDay, targetDays, replaceExisting) {
    const form = document.createElement('form');
    form.method = 'POST';
    form.style.display = 'none';

    let html = `
        <input type="hidden" name="csrf_token" value="${escapeHtml(csrfToken)}">
        <input type="hidden" name="action" value="copy_day_menu">
        <input type="hidden" name="from_day" value="${fromDay}">
        <input type="hidden" name="replace_existing" value="${replaceExisting}">
        <input type="hidden" name="active_day" value="${fromDay}">
    `;
    targetDays.forEach(td => {
        html += `<input type="hidden" name="target_days[]" value="${td}">`;
    });
    form.innerHTML = html;
    document.body.appendChild(form);
    form.submit();
}

function confirmClearDay(dayNum, dayName) {
    Swal.fire({
        title: `Clear ${dayName}?`,
        text: `Are you sure you want to remove all meals from ${dayName}?`,
        icon: 'warning',
        iconColor: '#ef4444',
        showCancelButton: true,
        confirmButtonText: 'Yes, Clear Day',
        cancelButtonText: 'Cancel',
        confirmButtonColor: '#ef4444',
        cancelButtonColor: 'var(--line, #334155)',
        background: 'var(--panel, #121721)',
        color: 'var(--ink, #ffffff)',
        reverseButtons: true
    }).then(res => {
        if (res && res.isConfirmed) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.style.display = 'none';
            form.innerHTML = `
                <input type="hidden" name="csrf_token" value="${escapeHtml(csrfToken)}">
                <input type="hidden" name="action" value="clear_day_menu">
                <input type="hidden" name="clear_day" value="${dayNum}">
                <input type="hidden" name="active_day" value="${dayNum}">
            `;
            document.body.appendChild(form);
            form.submit();
        }
    });
}

function switchDay(dayNum) {
    dayNum = parseInt(dayNum, 10);
    if (!dayNum || dayNum < 1 || dayNum > 7) dayNum = 1;
    currentActiveDay = dayNum;

    try {
        localStorage.setItem('fittracks_builder_day', dayNum);
    } catch(e) {}

    const builderActiveDayInput = document.getElementById('builder_active_day_input');
    if (builderActiveDayInput) {
        builderActiveDayInput.value = dayNum;
    }

    // If only 1 target day was selected, auto-update it to the new active day
    if (selectedTargetDays.length === 1) {
        selectedTargetDays = [dayNum];
        syncTargetDaysUI();
    }

    document.querySelectorAll('.day-panel').forEach(panel => {
        panel.style.display = 'none';
        panel.classList.remove('active');
    });
    const activePanel = document.getElementById('day-panel-' + dayNum);
    if (activePanel) {
        activePanel.style.display = 'block';
        activePanel.classList.add('active');
    }

    document.querySelectorAll('.tab-btn').forEach(btn => {
        btn.classList.remove('active');
    });
    const activeBtn = document.querySelector('.tab-btn[data-day="' + dayNum + '"]');
    if (activeBtn) {
        activeBtn.classList.add('active');
    }

    const dayInput = document.getElementById('input_day_of_week');
    if (dayInput) {
        dayInput.value = dayNum;
    }
    const daysMapJs = {1:'Monday', 2:'Tuesday', 3:'Wednesday', 4:'Thursday', 5:'Friday', 6:'Saturday', 7:'Sunday'};
    const dayTriggerLabel = document.getElementById('day_trigger_label');
    const dayBadge = document.getElementById('day_trigger_badge');
    if (dayTriggerLabel && daysMapJs[dayNum]) {
        dayTriggerLabel.textContent = daysMapJs[dayNum];
    }
    if (dayBadge) {
        dayBadge.textContent = 'Day ' + dayNum;
    }
    document.querySelectorAll('#day_custom_menu .custom-select-option').forEach(el => {
        el.classList.toggle('is-selected', parseInt(el.getAttribute('data-day'), 10) === parseInt(dayNum, 10));
    });
}

// Online Food Search Modal Controller
let modalSearchDebounce = null;

function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

document.addEventListener("DOMContentLoaded", function() {
    const urlParams = new URLSearchParams(window.location.search);
    let initialDay = parseInt(urlParams.get('active_day'), 10);
    if (!initialDay || isNaN(initialDay)) {
        try {
            initialDay = parseInt(localStorage.getItem('fittracks_builder_day'), 10);
        } catch(e) {}
    }
    if (!initialDay || initialDay < 1 || initialDay > 7) {
        initialDay = 1;
    }
    switchDay(initialDay);
    setTargetDaysPreset('active');
    updateMacros();
    updateLocalFoodDropdown();

    // Sync hidden entry_mode with checkbox state (in case browser restored checkbox across reload)
    const customToggleInit = document.getElementById('toggle_custom_professional_entry');
    if (customToggleInit && customToggleInit.checked) {
        toggleCustomProfessionalMode(true);
    }

    // Ensure entry_mode is always synced with checkbox before submitting Add Meal form
    const modeInputEl = document.getElementById('meal_entry_mode');
    const addMealForm = modeInputEl ? modeInputEl.closest('form') : null;
    if (addMealForm) {
        addMealForm.addEventListener('submit', function(e) {
            const ct = document.getElementById('toggle_custom_professional_entry');
            const fidEl = document.getElementById('selected_food_id');
            if (ct && ct.checked) {
                modeInputEl.value = 'custom_professional';
                if (fidEl) fidEl.value = '';
            } else if (!fidEl || !fidEl.value) {
                e.preventDefault();
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'info',
                        title: 'Select a Dish or Enable Custom Entry',
                        text: 'Choose a verified dish from the Food Library dropdown, or check "Custom coach entry" to enter a custom meal.',
                        confirmButtonColor: 'var(--lime-dark, #65a30d)',
                        background: 'var(--panel, #121721)',
                        color: 'var(--ink, #ffffff)'
                    });
                } else {
                    alert('Please select a verified dish from the Food Library dropdown, or check "Custom coach entry".');
                }
            }
        });
    }

    document.addEventListener('click', function(e) {
        if (!e.target.closest('.custom-food-dropdown-wrap')) {
            closeAllDropdowns();
        }
    });

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            closeAllDropdowns();
        }
    });
});
