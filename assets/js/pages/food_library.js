/**
 * Food Library Controller
 * Extracted from food_library.php
 */

const FT_CSRF_TOKEN = (window.FOOD_LIBRARY_CONFIG && window.FOOD_LIBRARY_CONFIG.csrfToken)
    ? window.FOOD_LIBRARY_CONFIG.csrfToken
    : (document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '');
const FT_CURRENT_USER_ROLE = (window.FOOD_LIBRARY_CONFIG && window.FOOD_LIBRARY_CONFIG.currentUserRole)
    ? window.FOOD_LIBRARY_CONFIG.currentUserRole
    : '';
const FT_CURRENT_GYM_ID = (window.FOOD_LIBRARY_CONFIG && window.FOOD_LIBRARY_CONFIG.currentGymId)
    ? window.FOOD_LIBRARY_CONFIG.currentGymId
    : 0;
const FT_FOODS_MAP = (window.FOOD_LIBRARY_CONFIG && window.FOOD_LIBRARY_CONFIG.foodsMap)
    ? window.FOOD_LIBRARY_CONFIG.foodsMap
    : {};

let currentViewIngredientsFood = null;

async function openViewIngredientsModal(foodId) {
    let food = FT_FOODS_MAP[foodId];
    if (!food || !food.ingredients_data) {
        try {
            const res = await fetch('index.php?page=food_library&tab=library&action=get_ingredients&food_id=' + encodeURIComponent(foodId));
            const data = await res.json();
            if (data.success && data.food) {
                food = data.food;
                FT_FOODS_MAP[foodId] = food;
            }
        } catch (e) {
            console.error('Failed to fetch ingredients', e);
        }
    }

    if (!food) {
        Swal.fire({
            icon: 'error',
            title: 'Error',
            text: 'Could not load ingredients for this dish.',
            background: 'var(--bg)',
            color: 'var(--ink)'
        });
        return;
    }

    currentViewIngredientsFood = food;

    // Populate Hero Header
    const heroImg = document.getElementById('ing-modal-hero-img');
    const mealBadge = document.getElementById('ing-modal-meal-type');
    const dietBadge = document.getElementById('ing-modal-diet-type');
    const titleEl = document.getElementById('ing-modal-title');
    const servingEl = document.getElementById('ing-modal-serving');
    const calEl = document.getElementById('ing-modal-cals');
    const proteinEl = document.getElementById('ing-modal-protein');
    const carbsEl = document.getElementById('ing-modal-carbs');
    const fatEl = document.getElementById('ing-modal-fat');

    if (heroImg) heroImg.src = food.photo_url || 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?auto=format&fit=crop&w=600&q=80';
    if (mealBadge) mealBadge.textContent = food.meal_type || 'Meal';
    if (dietBadge) {
        if (food.dietary_restriction && food.dietary_restriction !== 'none') {
            dietBadge.textContent = food.dietary_restriction;
            dietBadge.style.display = 'inline-block';
        } else {
            dietBadge.style.display = 'none';
        }
    }
    if (titleEl) titleEl.textContent = food.name;
    if (servingEl) servingEl.textContent = food.serving_size || '1 serving';
    if (calEl) calEl.textContent = (food.calories || 0) + ' kcal';
    if (proteinEl) proteinEl.textContent = (food.protein_g || 0) + 'g';
    if (carbsEl) carbsEl.textContent = (food.carbs_g || 0) + 'g';
    if (fatEl) fatEl.textContent = (food.fat_g || 0) + 'g';

    const statusBadge = document.getElementById('ing-modal-status-badge');
    if (statusBadge) {
        const vStatus = food.verification_status || (food.source === 'system' ? 'verified' : 'unverified');
        if (vStatus === 'verified') {
            statusBadge.className = 'food-vbadge vbadge-verified';
            statusBadge.innerHTML = '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> Verified Nutrition';
        } else if (vStatus === 'rejected') {
            statusBadge.className = 'food-vbadge vbadge-rejected';
            statusBadge.innerHTML = '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg> Rejected Submission';
        } else {
            statusBadge.className = 'food-vbadge vbadge-unverified';
            statusBadge.innerHTML = '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg> Unverified (Pending Review)';
        }
    }

    const rejNoteEl = document.getElementById('ing-modal-rejection-note');
    if (rejNoteEl) {
        const auditBlockers = (food.approval_audit && Array.isArray(food.approval_audit.blockers)) ? food.approval_audit.blockers : [];
        const notesHtmlParts = [];
        if (food.verification_status === 'rejected' && food.rejection_reason) {
            notesHtmlParts.push('<div><strong style="color: #ef4444;">Admin Rejection Note:</strong> ' + escapeHtml(food.rejection_reason) + '</div>');
        }
        if (auditBlockers.length > 0 && document.getElementById('modal-review-audit')) {
            notesHtmlParts.push(
                '<div style="display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap;' + (notesHtmlParts.length ? ' margin-top:6px; padding-top:6px; border-top:1px dashed rgba(239,68,68,0.28);' : '') + '">' +
                '<span><strong style="color:#ef4444;">' + auditBlockers.length + ' Review ' + (auditBlockers.length === 1 ? 'Blocker' : 'Blockers') + ':</strong> Missing required review evidence or nutrition details.</span>' +
                '<button type="button" class="verif-audit-pill is-blocker" onclick="closeViewIngredientsModal(); openReviewAuditModal(' + parseInt(food.food_id, 10) + ');">View Audit Details</button>' +
                '</div>'
            );
        }
        if (notesHtmlParts.length > 0) {
            rejNoteEl.style.display = 'block';
            rejNoteEl.innerHTML = notesHtmlParts.join('');
        } else {
            rejNoteEl.style.display = 'none';
            rejNoteEl.innerHTML = '';
        }
    }

    // Populate Single Unified Ingredients List (2x2 Grid with Show All)
    const listEl = document.getElementById('ing-modal-items-list');
    const countEl = document.getElementById('ing-modal-items-count');
    const items = food.ingredients_data?.all || [];
    const INITIAL_LIMIT = 4;
    const hasMore = items.length > INITIAL_LIMIT;
    isIngredientsExpanded = false;

    if (countEl) countEl.textContent = items.length + (items.length === 1 ? ' item' : ' items');
    if (listEl) {
        if (items.length === 0) {
            listEl.innerHTML = '<div style="grid-column: 1 / -1; font-size: 12.5px; color: var(--muted); font-style: italic; padding: 6px 0;">No ingredients listed for this food item.</div>';
        } else {
            listEl.innerHTML = items.map((item, idx) => {
                const isExtra = idx >= INITIAL_LIMIT;
                const hideStyle = isExtra ? 'display: none;' : '';
                return `
                    <div class="ing-modal-item ${isExtra ? 'ing-modal-item-extra' : ''}" style="${hideStyle}">
                        <div style="display: flex; align-items: center; gap: 6px; min-width: 0; flex: 1;">
                            <span style="width: 5px; height: 5px; border-radius: 50%; background: #16a34a; flex-shrink: 0;"></span>
                            <span class="ing-modal-item-name" title="${escapeHtml(item.name)}">${escapeHtml(item.name)}</span>
                        </div>
                        <div style="display: flex; align-items: center; gap: 4px; flex-shrink: 0;">
                            <span class="ing-modal-item-measure">
                                ${escapeHtml(item.measure || (item.amount ? item.amount + ' ' + (item.unit || '') : '1 portion'))}
                            </span>
                            ${item.is_optional ? `<span class="ing-modal-item-opt-badge">Opt</span>` : ''}
                        </div>
                    </div>
                `;
            }).join('');
        }
    }

    const toggleContainer = document.getElementById('ing-modal-show-all-container');
    const toggleText = document.getElementById('ing-modal-show-all-text');
    const toggleIcon = document.getElementById('ing-modal-show-all-icon');
    if (toggleContainer) {
        if (hasMore) {
            toggleContainer.style.display = 'block';
            if (toggleText) toggleText.textContent = `Show all (${items.length})`;
            if (toggleIcon) toggleIcon.style.transform = 'rotate(0deg)';
        } else {
            toggleContainer.style.display = 'none';
        }
    }

    // Populate Preparation Notes
    const descBox = document.getElementById('ing-modal-desc-box');
    const descEl = document.getElementById('ing-modal-desc');
    if (food.recipe_desc && food.recipe_desc.trim()) {
        if (descBox) descBox.style.display = 'block';
        if (descEl) descEl.textContent = food.recipe_desc.trim();
    } else {
        if (descBox) descBox.style.display = 'none';
    }

    // Setup Edit Button in Footer if permitted
    const editContainer = document.getElementById('ing-modal-footer-edit-container');
    const isCustom = !food.is_global && (food.gym_id !== null && food.gym_id !== undefined && food.gym_id !== '');
    const canEdit = (FT_CURRENT_USER_ROLE === 'platform_admin' || (['gym_owner', 'trainer'].includes(FT_CURRENT_USER_ROLE) && isCustom && (!food.gym_id || String(food.gym_id) === String(window.FOOD_LIBRARY_CONFIG.currentGymId))));
    if (editContainer) {
        if (canEdit) {
            editContainer.innerHTML = `
                <button type="button" onclick="editFromIngredientsModal()" class="btn-sm btn-ghost btn-ing-modal-edit" style="color: var(--lime); border-color: rgba(132,204,22,0.35);">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                    <span>Edit Food & Ingredients</span>
                </button>
            `;
        } else {
            editContainer.innerHTML = '';
        }
    }

    // Show modal
    const modal = document.getElementById('modal-food-ingredients');
    if (modal) {
        if (modal.parentElement !== document.body) {
            document.body.appendChild(modal);
        }
        modal.style.display = 'flex';
        modal.classList.add('active');
    }
    document.body.style.overflow = 'hidden';
}

let isIngredientsExpanded = false;

function toggleIngredientsShowAll() {
    isIngredientsExpanded = !isIngredientsExpanded;
    const extraItems = document.querySelectorAll('.ing-modal-item-extra');
    const textEl = document.getElementById('ing-modal-show-all-text');
    const iconEl = document.getElementById('ing-modal-show-all-icon');
    const totalCount = currentViewIngredientsFood?.ingredients_data?.all?.length || 0;

    extraItems.forEach(el => {
        el.style.display = isIngredientsExpanded ? 'flex' : 'none';
    });

    if (textEl) {
        textEl.textContent = isIngredientsExpanded ? 'Show less' : `Show all (${totalCount})`;
    }
    if (iconEl) {
        iconEl.style.transform = isIngredientsExpanded ? 'rotate(180deg)' : 'rotate(0deg)';
    }
}

function closeViewIngredientsModal() {
    isIngredientsExpanded = false;
    const modal = document.getElementById('modal-food-ingredients');
    if (modal) {
        modal.style.display = 'none';
        modal.classList.remove('active');
    }
    document.body.style.overflow = '';
}

function editFromIngredientsModal() {
    if (currentViewIngredientsFood) {
        const foodToEdit = currentViewIngredientsFood;
        closeViewIngredientsModal();
        openEditFoodModal(foodToEdit);
    }
}

let currentFoodPhotoData = {
    foodId: null,
    foodName: '',
    mealType: '',
    customUrl: '',
    autoUrl: '',
    activeTab: 'upload',
    selectedFile: null
};

function openFoodPhotoModal(foodId, foodName, mealType, customUrl, currentUrl) {
    currentFoodPhotoData = {
        foodId: foodId,
        foodName: foodName,
        mealType: mealType,
        customUrl: customUrl || '',
        autoUrl: currentUrl || '',
        activeTab: (customUrl ? 'url' : 'upload'),
        selectedFile: null
    };

    const modal = document.getElementById('modal-food-photo');
    const nameEl = document.getElementById('modal-photo-preview-name');
    const previewImg = document.getElementById('modal-photo-preview-img');
    const badgeEl = document.getElementById('modal-photo-preview-badge');
    const urlInput = document.getElementById('modal-food-photo-url-input');
    const fileLabel = document.getElementById('food-photo-file-label');
    const fileInput = document.getElementById('modal-food-photo-file');
    const errEl = document.getElementById('modal-photo-error');

    if (nameEl) nameEl.textContent = foodName;
    if (previewImg) previewImg.src = currentUrl || 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?auto=format&fit=crop&w=600&q=80';
    if (urlInput) urlInput.value = customUrl || '';
    if (fileInput) fileInput.value = '';
    if (fileLabel) fileLabel.textContent = 'Click to select photo';
    if (errEl) {
        errEl.textContent = '';
        errEl.style.display = 'none';
    }

    if (customUrl) {
        if (badgeEl) badgeEl.textContent = customUrl.includes('imagekit') ? 'IMAGEKIT PHOTO' : 'CUSTOM WEB PHOTO';
        switchFoodPhotoTab('url');
    } else {
        if (badgeEl) badgeEl.textContent = 'AUTO-MATCHED PHOTO';
        switchFoodPhotoTab('upload');
    }

    if (modal) {
        if (modal.parentElement !== document.body) {
            document.body.appendChild(modal);
        }
        modal.style.display = 'flex';
        modal.classList.add('active');
    }
    document.body.style.overflow = 'hidden';
}

function closeFoodPhotoModal() {
    const modal = document.getElementById('modal-food-photo');
    if (modal) {
        modal.style.display = 'none';
        modal.classList.remove('active');
    }
    document.body.style.overflow = '';
    currentFoodPhotoData.selectedFile = null;
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeFoodPhotoModal();
        closeViewIngredientsModal();
    }
});

function switchFoodPhotoTab(tab) {
    currentFoodPhotoData.activeTab = tab;

    ['upload', 'url', 'reset'].forEach(t => {
        const btn = document.getElementById('tab-btn-' + t);
        const panel = document.getElementById('panel-tab-' + t);
        if (btn) btn.classList.toggle('active', t === tab);
        if (panel) panel.style.display = (t === tab) ? 'block' : 'none';
    });

    const badgeEl = document.getElementById('modal-photo-preview-badge');
    const previewImg = document.getElementById('modal-photo-preview-img');

    if (tab === 'reset') {
        if (previewImg) previewImg.src = currentFoodPhotoData.autoUrl;
        if (badgeEl) badgeEl.textContent = 'AUTO-MATCHED PHOTO (PREVIEW)';
    } else if (tab === 'url') {
        const val = document.getElementById('modal-food-photo-url-input')?.value?.trim();
        if (val) {
            if (previewImg) previewImg.src = val;
            if (badgeEl) badgeEl.textContent = 'CUSTOM URL PREVIEW';
        } else {
            if (previewImg) previewImg.src = currentFoodPhotoData.autoUrl;
            if (badgeEl) badgeEl.textContent = currentFoodPhotoData.customUrl ? 'CUSTOM PHOTO' : 'AUTO-MATCHED PHOTO';
        }
    } else if (tab === 'upload') {
        if (currentFoodPhotoData.selectedFile) {
            if (badgeEl) badgeEl.textContent = 'IMAGEKIT UPLOAD PREVIEW';
        } else {
            if (previewImg) previewImg.src = currentFoodPhotoData.autoUrl;
            if (badgeEl) badgeEl.textContent = currentFoodPhotoData.customUrl ? 'CUSTOM PHOTO' : 'AUTO-MATCHED PHOTO';
        }
    }
}

function handleFoodPhotoSelected(input) {
    const file = input.files?.[0];
    if (!file) return;

    if (!file.type.startsWith('image/')) {
        Swal.fire({
            icon: 'error',
            title: 'Invalid File',
            text: 'Please select an image file (PNG, JPG, WebP).',
            background: 'var(--bg)',
            color: 'var(--ink)'
        });
        input.value = '';
        return;
    }

    if (file.size > 5 * 1024 * 1024) {
        Swal.fire({
            icon: 'error',
            title: 'File Too Large',
            text: 'Image size must be under 5MB.',
            background: 'var(--bg)',
            color: 'var(--ink)'
        });
        input.value = '';
        return;
    }

    currentFoodPhotoData.selectedFile = file;
    const label = document.getElementById('food-photo-file-label');
    if (label) label.textContent = 'Selected: ' + file.name;

    const reader = new FileReader();
    reader.onload = function(e) {
        const previewImg = document.getElementById('modal-photo-preview-img');
        const badgeEl = document.getElementById('modal-photo-preview-badge');
        if (previewImg) previewImg.src = e.target.result;
        if (badgeEl) badgeEl.textContent = 'IMAGEKIT UPLOAD PREVIEW';
    };
    reader.readAsDataURL(file);
}

function handleFoodPhotoUrlInput(val) {
    const trimmed = val.trim();
    const previewImg = document.getElementById('modal-photo-preview-img');
    const badgeEl = document.getElementById('modal-photo-preview-badge');

    if (trimmed) {
        if (previewImg) previewImg.src = trimmed;
        if (badgeEl) badgeEl.textContent = 'CUSTOM URL PREVIEW';
    } else {
        if (previewImg) previewImg.src = currentFoodPhotoData.autoUrl;
        if (badgeEl) badgeEl.textContent = 'AUTO-MATCHED PHOTO';
    }
}

async function saveFoodPhoto() {
    const saveBtn = document.getElementById('btn-modal-save-photo');
    const errEl = document.getElementById('modal-photo-error');
    if (errEl) {
        errEl.textContent = '';
        errEl.style.display = 'none';
    }

    const mode = currentFoodPhotoData.activeTab;
    const foodId = currentFoodPhotoData.foodId;

    if (!foodId) {
        alert('Invalid food item selected.');
        return;
    }

    const formData = new FormData();
    formData.append('action', 'update_food_photo');
    formData.append('food_id', foodId);
    formData.append('photo_type', mode);
    formData.append('csrf_token', FT_CSRF_TOKEN);

    if (mode === 'upload') {
        if (!currentFoodPhotoData.selectedFile) {
            if (errEl) {
                errEl.textContent = 'Please choose an image file to upload, or switch to Image URL / Reset.';
                errEl.style.display = 'block';
            }
            return;
        }
        formData.append('photo_file', currentFoodPhotoData.selectedFile);
    } else if (mode === 'url') {
        const urlVal = document.getElementById('modal-food-photo-url-input')?.value?.trim();
        if (!urlVal) {
            if (errEl) {
                errEl.textContent = 'Please enter a valid image URL, or switch to Reset to Auto.';
                errEl.style.display = 'block';
            }
            return;
        }
        formData.append('photo_url', urlVal);
    }

    if (saveBtn) {
        saveBtn.disabled = true;
        saveBtn.textContent = 'Saving...';
    }

    try {
        const res = await fetch('index.php?page=food_library&tab=library', {
            method: 'POST',
            body: formData,
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            }
        });

        const data = await res.json();
        if (!data.success) {
            throw new Error(data.error || 'Failed to update photo');
        }

        // Success! Update card image dynamically
        const cardImg = document.getElementById('food-card-img-' + foodId);
        if (cardImg && data.resolved_url) {
            cardImg.src = data.resolved_url;
        }

        closeFoodPhotoModal();

        Swal.fire({
            icon: 'success',
            title: 'Photo Updated!',
            text: 'Meal photo has been customized successfully.',
            background: 'var(--bg)',
            color: 'var(--ink)',
            confirmButtonColor: 'var(--lime-dark)',
            timer: 2000,
            timerProgressBar: true
        });

    } catch (err) {
        if (errEl) {
            errEl.textContent = err.message;
            errEl.style.display = 'block';
        } else {
            alert(err.message);
        }
    } finally {
        if (saveBtn) {
            saveBtn.disabled = false;
            saveBtn.textContent = 'Save Photo';
        }
    }
}
function switchSwalFoodTab(tabNum) {
    const tab1Btn = document.getElementById('swal-tab-btn-1');
    const tab2Btn = document.getElementById('swal-tab-btn-2');
    const panel1 = document.getElementById('swal-tab-panel-1');
    const panel2 = document.getElementById('swal-tab-panel-2');

    if (tabNum === 1) {
        if (tab1Btn) tab1Btn.classList.add('active');
        if (tab2Btn) tab2Btn.classList.remove('active');
        if (panel1) panel1.style.display = 'flex';
        if (panel2) panel2.style.display = 'none';
    } else {
        if (tab2Btn) tab2Btn.classList.add('active');
        if (tab1Btn) tab1Btn.classList.remove('active');
        if (panel2) panel2.style.display = 'flex';
        if (panel1) panel1.style.display = 'none';
    }
}

function openAddFoodModal() {
    Swal.fire({
        title: 'Add Custom Food Item',
        width: 'min(540px, calc(100vw - 24px))',
        background: 'var(--bg)',
        color: 'var(--ink)',
        html: `
            <div class="swal-tabs-bar">
                <button type="button" class="swal-tab-btn active" id="swal-tab-btn-1" onclick="switchSwalFoodTab(1)">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><path d="M9 12h6"/><path d="M9 16h6"/></svg>
                    <span>1. General & Macros</span>
                </button>
                <button type="button" class="swal-tab-btn" id="swal-tab-btn-2" onclick="switchSwalFoodTab(2)">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                    <span>2. Photo & Details</span>
                </button>
            </div>

            <form id="foodItemForm" method="post" enctype="multipart/form-data" style="text-align: left;">
                <input type="hidden" name="csrf_token" value="${FT_CSRF_TOKEN}">
                <input type="hidden" name="action" value="create">
                
                <!-- TAB 1: General Info & Macros -->
                <div id="swal-tab-panel-1" class="swal-tab-panel" style="display: flex;">
                    <label class="swal-field-label">Dish / Product Name *
                        <input type="text" name="name" class="swal-form-control" placeholder="e.g. High Protein Chicken Teriyaki Bowl" required style="margin-top: 4px;">
                    </label>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                        <label class="swal-field-label">Meal Type *
                            <select name="meal_type" class="swal-form-control" required style="margin-top: 4px;">
                                <option value="Breakfast">Breakfast</option>
                                <option value="Lunch" selected>Lunch</option>
                                <option value="Dinner">Dinner</option>
                                <option value="Snack">Snack</option>
                            </select>
                        </label>
                        <label class="swal-field-label">Dietary Type
                            <select name="dietary_restriction" class="swal-form-control" style="margin-top: 4px;">
                                <option value="none">None</option>
                                <option value="vegetarian">Vegetarian</option>
                                <option value="vegan">Vegan</option>
                                <option value="pescatarian">Pescatarian</option>
                                <option value="halal">Halal</option>
                                <option value="gluten-free">Gluten Free</option>
                                <option value="keto">Keto</option>
                                <option value="paleo">Paleo</option>
                                <option value="nut-allergy">Nut Allergy</option>
                                <option value="dairy-free">Dairy Free</option>
                            </select>
                        </label>
                    </div>

                    <label class="swal-field-label">Serving Portion
                        <input type="text" name="serving_size" class="swal-form-control" value="1 serving" placeholder="e.g. 1 plate (200g chicken)" style="margin-top: 4px;">
                    </label>

                    <div class="swal-card-box">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                            <span style="font-size: 12px; font-weight: 700; color: var(--lime);">Nutrition per Serving</span>
                            <span style="font-size: 11px; color: var(--muted);">Auto-calculates kcal</span>
                        </div>
                        <div style="display: grid; grid-template-columns: 1fr 1fr 1fr 1fr; gap: 8px;">
                            <div>
                                <span style="font-size: 10px; color: var(--muted); display: block; margin-bottom: 3px; font-weight: 600;">Calories</span>
                                <input type="number" name="calories" id="swal_cals" value="450" required class="swal-macro-input">
                            </div>
                            <div>
                                <span style="font-size: 10px; color: var(--muted); display: block; margin-bottom: 3px; font-weight: 600;">Protein (g)</span>
                                <input type="number" step="0.1" name="protein_g" id="swal_p" value="35" oninput="calculateSwalCals()" required class="swal-macro-input">
                            </div>
                            <div>
                                <span style="font-size: 10px; color: var(--muted); display: block; margin-bottom: 3px; font-weight: 600;">Carbs (g)</span>
                                <input type="number" step="0.1" name="carbs_g" id="swal_c" value="45" oninput="calculateSwalCals()" required class="swal-macro-input">
                            </div>
                            <div>
                                <span style="font-size: 10px; color: var(--muted); display: block; margin-bottom: 3px; font-weight: 600;">Fat (g)</span>
                                <input type="number" step="0.1" name="fat_g" id="swal_f" value="12" oninput="calculateSwalCals()" required class="swal-macro-input">
                            </div>
                        </div>
                    </div>

                    ${FT_CURRENT_USER_ROLE === 'platform_admin' ? `
                        <label style="display: flex; align-items: center; gap: 8px; font-size: 12.5px; color: var(--ink); cursor: pointer;">
                            <input type="checkbox" name="is_global" value="1">
                            <span>Save as platform global staple (available to all gyms)</span>
                        </label>
                    ` : ''}

                    <button type="button" onclick="switchSwalFoodTab(2)" class="swal-tab-next-btn">
                        <span>Continue to Photo & Description</span>
                        <span style="color: var(--lime); display: inline-flex; align-items: center; gap: 4px;">Next <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg></span>
                    </button>
                </div>

                <!-- TAB 2: Photo & Details -->
                <div id="swal-tab-panel-2" class="swal-tab-panel" style="display: none;">
                    <div class="swal-card-box">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                            <span style="font-size: 12px; font-weight: 700; color: var(--lime);">Meal Image (Optional)</span>
                            <span style="font-size: 10.5px; color: var(--muted); background: color-mix(in srgb, var(--ink) 8%, transparent); padding: 2px 6px; border-radius: 4px;">ImageKit CDN</span>
                        </div>
                        <label style="display: block; font-size: 11.5px; color: var(--muted); margin-bottom: 4px; font-weight: 600;">Upload Photo File (PNG, JPG, WebP):</label>
                        <input type="file" name="food_image" accept="image/png,image/jpeg,image/webp,image/jpg" class="swal-form-control" style="padding: 7px 8px !important; font-size: 12px !important;">
                        
                        <div style="text-align: center; margin: 8px 0; font-size: 11px; color: var(--muted);">— OR paste web image URL —</div>
                        <input type="url" name="image_url" placeholder="https://images.unsplash.com/..." class="swal-form-control" style="font-size: 12px !important;">
                    </div>

                    <label class="swal-field-label">Ingredients & Portions (One per line)
                        <span style="display:block; font-size: 11px; color: var(--muted); font-weight: normal; margin-top: 2px;">
                            e.g. <span class="swal-hint-code">Sitaw — 150 g</span> or <span class="swal-hint-code">Garlic — 2 cloves (optional)</span>
                        </span>
                        <textarea name="ingredients" rows="4" placeholder="Sitaw / Yard-long beans — 150 g&#10;Firm tofu — 100 g&#10;Quinoa — 1/2 cup&#10;Garlic — 2 cloves&#10;Soy sauce — 1 tbsp&#10;Vinegar — 1 tbsp&#10;Cooking oil — 1 tsp" class="swal-form-control" style="margin-top: 4px; min-height: 90px; font-family: monospace, sans-serif; font-size: 12px; resize: vertical;"></textarea>
                    </label>

                    <label class="swal-field-label" style="margin-top: 4px;">Nutrition Source / Reference
                        <input type="text" name="nutrition_source" maxlength="255" placeholder="e.g., USDA FoodData Central (FDC), FNRI" class="swal-form-control" style="margin-top: 4px;">
                    </label>

                    <label class="swal-field-label" style="margin-top: 4px;">Nutritional Highlights & Member Guidance Note
                        <textarea name="recipe_desc" rows="2" placeholder="Nutritional highlights, health benefits, or member diet guidance..." class="swal-form-control" style="margin-top: 4px; min-height: 60px; resize: vertical;"></textarea>
                    </label>

                    <button type="button" onclick="switchSwalFoodTab(1)" style="background: transparent; border: none; color: var(--muted); font-size: 12px; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; align-self: flex-start; padding: 4px 0;">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>
                        <span style="text-decoration: underline;">Back to General Info & Macros</span>
                    </button>
                </div>
            </form>
        `,
        showCancelButton: true,
        confirmButtonText: 'Save Food Item',
        confirmButtonColor: 'var(--lime-dark)',
        cancelButtonColor: 'var(--line)',
        preConfirm: () => {
            const form = document.getElementById('foodItemForm');
            if (!form.name.value.trim()) {
                switchSwalFoodTab(1);
                Swal.showValidationMessage('Dish / Product name is required');
                return false;
            }
            form.submit();
        }
    });
}

function openEditFoodModal(food) {
    Swal.fire({
        title: 'Edit Food Item',
        width: 'min(540px, calc(100vw - 24px))',
        background: 'var(--bg)',
        color: 'var(--ink)',
        html: `
            <div class="swal-tabs-bar">
                <button type="button" class="swal-tab-btn active" id="swal-tab-btn-1" onclick="switchSwalFoodTab(1)">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><path d="M9 12h6"/><path d="M9 16h6"/></svg>
                    <span>1. General & Macros</span>
                </button>
                <button type="button" class="swal-tab-btn" id="swal-tab-btn-2" onclick="switchSwalFoodTab(2)">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                    <span>2. Photo & Details</span>
                </button>
            </div>

            <form id="editFoodForm" method="post" enctype="multipart/form-data" style="text-align: left;">
                <input type="hidden" name="csrf_token" value="${FT_CSRF_TOKEN}">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="food_id" value="${food.food_id}">
                ${getFoodLibraryReturnInputsHtml()}
                
                <!-- TAB 1: General Info & Macros -->
                <div id="swal-tab-panel-1" class="swal-tab-panel" style="display: flex;">
                    ${food.verification_status === 'rejected' ? `
                        <div style="background: rgba(239, 68, 68, 0.12); border: 1px solid rgba(239, 68, 68, 0.3); border-radius: 8px; padding: 10px 12px; margin-bottom: 12px; font-size: 12px; color: var(--ink);">
                            <strong style="color: #ef4444;">Admin Rejection Note:</strong> ${escapeHtml(food.rejection_reason || 'Did not meet criteria.')}
                            <div style="margin-top: 4px; font-size: 11px; opacity: 0.9;">Editing and saving this food will automatically return its status to <strong>Unverified</strong> and resubmit it for Platform Admin review.</div>
                        </div>
                    ` : ''}
                    <label class="swal-field-label">Dish / Product Name *
                        <input type="text" name="name" class="swal-form-control" value="${escapeHtml(food.name)}" required style="margin-top: 4px;">
                    </label>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                        <label class="swal-field-label">Meal Type *
                            <select name="meal_type" class="swal-form-control" required style="margin-top: 4px;">
                                <option value="Breakfast" ${food.meal_type === 'Breakfast' ? 'selected' : ''}>Breakfast</option>
                                <option value="Lunch" ${food.meal_type === 'Lunch' ? 'selected' : ''}>Lunch</option>
                                <option value="Dinner" ${food.meal_type === 'Dinner' ? 'selected' : ''}>Dinner</option>
                                <option value="Snack" ${food.meal_type === 'Snack' ? 'selected' : ''}>Snack</option>
                            </select>
                        </label>
                        <label class="swal-field-label">Dietary Type
                            <select name="dietary_restriction" class="swal-form-control" style="margin-top: 4px;">
                                <option value="none" ${(!food.dietary_restriction || food.dietary_restriction === 'none') ? 'selected' : ''}>None</option>
                                <option value="vegetarian" ${food.dietary_restriction === 'vegetarian' ? 'selected' : ''}>Vegetarian</option>
                                <option value="vegan" ${food.dietary_restriction === 'vegan' ? 'selected' : ''}>Vegan</option>
                                <option value="pescatarian" ${food.dietary_restriction === 'pescatarian' ? 'selected' : ''}>Pescatarian</option>
                                <option value="halal" ${food.dietary_restriction === 'halal' ? 'selected' : ''}>Halal</option>
                                <option value="gluten-free" ${(food.dietary_restriction === 'gluten-free' || food.dietary_restriction === 'gluten free') ? 'selected' : ''}>Gluten Free</option>
                                <option value="keto" ${food.dietary_restriction === 'keto' ? 'selected' : ''}>Keto</option>
                                <option value="paleo" ${food.dietary_restriction === 'paleo' ? 'selected' : ''}>Paleo</option>
                                <option value="nut-allergy" ${(food.dietary_restriction === 'nut-allergy' || food.dietary_restriction === 'nut allergy') ? 'selected' : ''}>Nut Allergy</option>
                                <option value="dairy-free" ${(food.dietary_restriction === 'dairy-free' || food.dietary_restriction === 'dairy free') ? 'selected' : ''}>Dairy Free</option>
                            </select>
                        </label>
                    </div>

                    <label class="swal-field-label">Serving Portion
                        <input type="text" name="serving_size" class="swal-form-control" value="${escapeHtml(food.serving_size || '')}" style="margin-top: 4px;">
                    </label>

                    <div class="swal-card-box">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                            <span style="font-size: 12px; font-weight: 700; color: var(--lime);">Nutrition per Serving</span>
                            <span style="font-size: 11px; color: var(--muted);">Auto-calculates kcal</span>
                        </div>
                        <div style="display: grid; grid-template-columns: 1fr 1fr 1fr 1fr; gap: 8px;">
                            <div>
                                <span style="font-size: 10px; color: var(--muted); display: block; margin-bottom: 3px; font-weight: 600;">Calories</span>
                                <input type="number" name="calories" id="swal_cals" value="${food.calories}" required class="swal-macro-input">
                            </div>
                            <div>
                                <span style="font-size: 10px; color: var(--muted); display: block; margin-bottom: 3px; font-weight: 600;">Protein (g)</span>
                                <input type="number" step="0.1" name="protein_g" id="swal_p" value="${food.protein_g}" oninput="calculateSwalCals()" required class="swal-macro-input">
                            </div>
                            <div>
                                <span style="font-size: 10px; color: var(--muted); display: block; margin-bottom: 3px; font-weight: 600;">Carbs (g)</span>
                                <input type="number" step="0.1" name="carbs_g" id="swal_c" value="${food.carbs_g}" oninput="calculateSwalCals()" required class="swal-macro-input">
                            </div>
                            <div>
                                <span style="font-size: 10px; color: var(--muted); display: block; margin-bottom: 3px; font-weight: 600;">Fat (g)</span>
                                <input type="number" step="0.1" name="fat_g" id="swal_f" value="${food.fat_g}" oninput="calculateSwalCals()" required class="swal-macro-input">
                            </div>
                        </div>
                    </div>

                    <button type="button" onclick="switchSwalFoodTab(2)" class="swal-tab-next-btn">
                        <span>Continue to Photo & Description</span>
                        <span style="color: var(--lime); display: inline-flex; align-items: center; gap: 4px;">Next <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg></span>
                    </button>
                </div>

                <!-- TAB 2: Photo & Details -->
                <div id="swal-tab-panel-2" class="swal-tab-panel" style="display: none;">
                    <div class="swal-card-box">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                            <span style="font-size: 12px; font-weight: 700; color: var(--lime);">Meal Image</span>
                            <button type="button" aria-label="Open Photo Studio" id="editFoodPhotoStudio" style="background: rgba(132, 204, 22, 0.15); border: 1px solid rgba(132, 204, 22, 0.3); color: var(--lime); font-size: 11px; font-weight: 700; border-radius: 4px; padding: 4px 9px; cursor: pointer; display: inline-flex; align-items: center; gap: 5px;">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                            </button>
                        </div>
                        <label style="display: block; font-size: 11.5px; color: var(--muted); margin-bottom: 4px; font-weight: 600;">Upload New Photo (ImageKit):</label>
                        <input type="file" name="food_image" accept="image/png,image/jpeg,image/webp,image/jpg" class="swal-form-control" style="padding: 7px 8px !important; font-size: 12px !important;">
                        
                        <div style="text-align: center; margin: 8px 0; font-size: 11px; color: var(--muted);">— OR web image link —</div>
                        <input type="url" name="image_url" value="${escapeHtml(food.image_url || '')}" placeholder="https://..." class="swal-form-control" style="font-size: 12px !important;">
                    </div>

                    <label class="swal-field-label">Ingredients & Portions (One per line)
                        <span style="display:block; font-size: 11px; color: var(--muted); font-weight: normal; margin-top: 2px;">
                            e.g. <span class="swal-hint-code">Sitaw — 150 g</span> or <span class="swal-hint-code">Garlic — 2 cloves (optional)</span>
                        </span>
                        <textarea name="ingredients" rows="4" placeholder="Sitaw / Yard-long beans — 150 g&#10;Firm tofu — 100 g&#10;Quinoa — 1/2 cup&#10;Garlic — 2 cloves" class="swal-form-control" style="margin-top: 4px; min-height: 90px; font-family: monospace, sans-serif; font-size: 12px; resize: vertical;">${escapeHtml(food.ingredients_text || '')}</textarea>
                    </label>

                    <label class="swal-field-label" style="margin-top: 4px;">Nutrition Source / Reference
                        <input type="text" name="nutrition_source" maxlength="255" value="${escapeHtml(food.nutrition_source || '')}" placeholder="e.g., USDA FoodData Central (FDC), FNRI" class="swal-form-control" style="margin-top: 4px;">
                    </label>

                    <label class="swal-field-label" style="margin-top: 4px;">Nutritional Highlights & Member Guidance Note
                        <textarea name="recipe_desc" rows="2" placeholder="Nutritional highlights, health benefits, or member diet guidance..." class="swal-form-control" style="margin-top: 4px; min-height: 60px; resize: vertical;">${escapeHtml(food.recipe_desc || '')}</textarea>
                    </label>

                    <button type="button" onclick="switchSwalFoodTab(1)" style="background: transparent; border: none; color: var(--muted); font-size: 12px; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; align-self: flex-start; padding: 4px 0;">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>
                        <span style="text-decoration: underline;">Back to General Info & Macros</span>
                    </button>
                </div>
            </form>
        `,
        showCancelButton: true,
        confirmButtonText: 'Update Food Item',
        confirmButtonColor: 'var(--lime-dark)',
        cancelButtonColor: 'var(--line)',
        didOpen: (popup) => {
            popup.querySelector('#editFoodPhotoStudio').addEventListener('click', () => {
                Swal.close();
                const imageUrl = food.image_url || '';
                openFoodPhotoModal(food.food_id, food.name, food.meal_type, imageUrl, imageUrl);
            });
        },
        preConfirm: () => {
            const form = document.getElementById('editFoodForm');
            if (!form.name.value.trim()) {
                switchSwalFoodTab(1);
                Swal.showValidationMessage('Dish / Product name is required');
                return false;
            }
            form.submit();
        }
    });
}

function calculateSwalCals() {
    const p = parseFloat(document.getElementById('swal_p')?.value) || 0;
    const c = parseFloat(document.getElementById('swal_c')?.value) || 0;
    const f = parseFloat(document.getElementById('swal_f')?.value) || 0;
    const cals = document.getElementById('swal_cals');
    if (cals) {
        cals.value = Math.round((p * 4) + (c * 4) + (f * 9));
    }
}

function escapeHtml(str) {
    if (!str) return '';
    return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}



/**
 * Confirmation Alert for Approving a Food Submission (Platform or Gym)
 */
function confirmApproveFood(foodId, foodName, returnTab = 'verifications', expectedRecipeVersion = null) {
    const csrfToken = (window.FOOD_LIBRARY_CONFIG && window.FOOD_LIBRARY_CONFIG.csrfToken)
        ? window.FOOD_LIBRARY_CONFIG.csrfToken
        : (document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '');
    const mappedFood = (typeof FT_FOODS_MAP !== 'undefined' && (FT_FOODS_MAP[foodId] || FT_FOODS_MAP[String(foodId)])) || null;
    const existingNutritionSource = mappedFood && mappedFood.nutrition_source ? String(mappedFood.nutrition_source) : '';

    if (typeof Swal !== 'undefined') {
        Swal.fire({
            title: 'Approve Food for Catalog?',
            html: `
                <div style="text-align:left; font-size:13px;">
                    <p style="margin:0 0 10px 0;">Confirm nutrition, ingredient, and dietary tag review for <strong>${escapeHtml(foodName)}</strong>.</p>
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                        <label for="swal_reviewer_creds" style="font-size:12px; color:var(--muted);">Reviewer Credentials <span style="opacity:0.85;">(name, degree/license, role)</span></label>
                        <span id="swal_creds_counter" style="font-size:11px; color:var(--muted);">0 / 160</span>
                    </div>
                    <input id="swal_reviewer_creds" type="text" maxlength="160" class="swal2-input" style="margin:0 0 10px 0; width:100%; box-sizing:border-box; font-size:13px;" placeholder="e.g., Julie Ann Albutra — BSIT Food Tech, QA">
                    <label for="swal_nutrition_source" style="display:block; font-size:12px; color:var(--muted); margin-bottom:4px;">Nutrition Source <span style="opacity:0.85;">(required if not yet documented)</span></label>
                    <input id="swal_nutrition_source" type="text" maxlength="255" class="swal2-input" value="${escapeHtml(existingNutritionSource)}" style="margin:0 0 10px 0; width:100%; box-sizing:border-box; font-size:13px;" placeholder="e.g., USDA FoodData Central (FDC) / FNRI">
                    <label for="swal_review_notes" style="display:block; font-size:12px; color:var(--muted); margin-bottom:4px;">Review Notes &amp; Nutrition Reference <span style="opacity:0.85;">(mandatory for Halal / Allergy claims)</span></label>
                    <textarea id="swal_review_notes" class="swal2-textarea" style="margin:0; width:100%; box-sizing:border-box; height:78px; font-size:13px;" placeholder="e.g., Nutrition reference: USDA FoodData Central (FDC). Verified ingredient portions, sourcing/label checks, and cross-contact review..."></textarea>
                </div>
            `,
            didOpen: () => {
                const credsInput = document.getElementById('swal_reviewer_creds');
                const counterEl = document.getElementById('swal_creds_counter');
                if (credsInput && counterEl) {
                    const updateCount = () => {
                        const len = credsInput.value.length;
                        counterEl.textContent = len + ' / 160';
                        counterEl.style.color = len >= 150 ? '#f59e0b' : 'var(--muted)';
                    };
                    credsInput.addEventListener('input', updateCount);
                    updateCount();
                }
            },
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Approve & Mark Verified',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#84cc16',
            cancelButtonColor: '#64748b',
            background: 'var(--surface)',
            color: 'var(--ink)',
            customClass: {
                confirmButton: 'btn-swal-approve'
            },
            preConfirm: () => {
                const credentials = (document.getElementById('swal_reviewer_creds')?.value || '').trim();
                const nutritionSource = (document.getElementById('swal_nutrition_source')?.value || '').trim();
                const notes = (document.getElementById('swal_review_notes')?.value || '').trim();
                if (credentials.length < 3) {
                    Swal.showValidationMessage('Reviewer credentials/qualifications are required.');
                    return false;
                }
                return {
                    credentials: credentials,
                    nutritionSource: nutritionSource,
                    notes: notes,
                    expectedRecipeVersion: expectedRecipeVersion
                };
            }
        }).then((result) => {
            if (result.isConfirmed) {
                submitFoodVerificationForm('approve_food', foodId, returnTab, csrfToken, null, result.value || {});
            }
        });
    } else {
        const creds = prompt(`Enter reviewer credentials for "${foodName}" (required):`);
        if (creds && creds.trim().length >= 3) {
            submitFoodVerificationForm('approve_food', foodId, returnTab, csrfToken, null, {
                credentials: creds.trim(),
                notes: '',
                expectedRecipeVersion: expectedRecipeVersion
            });
        }
    }
}

/**
 * Confirmation & Reason Alert for Rejecting a Custom Food Submission
 */
function promptRejectFood(foodId, foodName, returnTab = 'verifications', isCurrentlyVerified = false) {
    const csrfToken = (window.FOOD_LIBRARY_CONFIG && window.FOOD_LIBRARY_CONFIG.csrfToken)
        ? window.FOOD_LIBRARY_CONFIG.csrfToken
        : (document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '');

    const title = isCurrentlyVerified ? 'Revoke Approval & Reject?' : 'Reject Custom Food?';
    const subtext = isCurrentlyVerified
        ? `This custom food is currently <strong>Verified</strong>. Are you sure you want to revoke its approval and reject it?<br><span class="food-reject-feedback-hint">Provide a feedback reason explaining why verification is being revoked:</span>`
        : `Are you sure you want to reject <strong>${escapeHtml(foodName)}</strong>?<br><span class="food-reject-feedback-hint">Provide a feedback reason so the submitter can adjust and resubmit:</span>`;
    const confirmBtnText = isCurrentlyVerified ? 'Yes, Revoke & Reject' : 'Confirm Rejection';

    if (typeof Swal !== 'undefined') {
        Swal.fire({
            title: title,
            html: subtext,
            icon: 'warning',
            input: 'textarea',
            inputPlaceholder: 'e.g., Incomplete ingredients list, inaccurate calorie or macro breakdown...',
            inputAttributes: {
                'aria-label': 'Rejection reason',
                'style': 'height: 85px; font-size: 13px; border-radius: 8px; background: var(--bg); color: var(--ink); border: 1px solid var(--line);'
            },
            showCancelButton: true,
            confirmButtonText: confirmBtnText,
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#ef4444',
            cancelButtonColor: '#64748b',
            background: 'var(--surface)',
            color: 'var(--ink)',
            customClass: {
                popup: 'food-verification-reject-modal'
            },
            preConfirm: (reason) => {
                if (!reason || !reason.trim()) {
                    Swal.showValidationMessage('Please provide a reason for the rejection');
                    return false;
                }
                return reason.trim();
            }
        }).then((result) => {
            if (result.isConfirmed) {
                submitFoodVerificationForm('reject_food', foodId, returnTab, csrfToken, result.value);
            }
        });
    } else {
        const reason = prompt(isCurrentlyVerified ? `Provide a reason for revoking approval of "${foodName}":` : `Provide a reason for rejecting "${foodName}":`);
        if (reason && reason.trim()) {
            submitFoodVerificationForm('reject_food', foodId, returnTab, csrfToken, reason.trim());
        }
    }
}

function getFoodLibraryReturnInputsHtml(explicitTab = null) {
    const params = new URLSearchParams(window.location.search);
    const activeTab = explicitTab || params.get('tab') || (window.FOOD_LIBRARY_CONFIG && window.FOOD_LIBRARY_CONFIG.activeTab) || 'library';
    let html = `<input type="hidden" name="return_tab" value="${escapeHtml(activeTab)}">`;
    if (activeTab === 'verifications') {
        ['v_status', 'v_scope', 'v_gym', 'v_q', 'v_p'].forEach(key => {
            const val = params.get(key);
            if (val !== null && val !== '') {
                html += `<input type="hidden" name="${key}" value="${escapeHtml(val)}">`;
            }
        });
    }
    return html;
}

function submitFoodVerificationForm(action, foodId, returnTab, csrfToken, rejectionReason = null, reviewMeta = null) {
    const form = document.createElement('form');
    form.method = 'POST';
    const effectiveTab = returnTab || (new URLSearchParams(window.location.search)).get('tab') || 'verifications';
    form.action = 'index.php?page=food_library&tab=' + encodeURIComponent(effectiveTab);
    form.style.display = 'none';

    let html = `
        <input type="hidden" name="csrf_token" value="${csrfToken}">
        <input type="hidden" name="action" value="${escapeHtml(action)}">
        ${getFoodLibraryReturnInputsHtml(effectiveTab)}
        <input type="hidden" name="food_id" value="${foodId}">
    `;
    if (rejectionReason !== null) {
        html += `<input type="hidden" name="rejection_reason" value="${escapeHtml(rejectionReason)}">`;
    }
    if (reviewMeta && typeof reviewMeta === 'object') {
        if (reviewMeta.credentials) {
            html += `<input type="hidden" name="reviewer_credentials" value="${escapeHtml(reviewMeta.credentials)}">`;
        }
        if (reviewMeta.nutritionSource) {
            html += `<input type="hidden" name="nutrition_source" value="${escapeHtml(reviewMeta.nutritionSource)}">`;
        }
        if (reviewMeta.notes) {
            html += `<input type="hidden" name="review_notes" value="${escapeHtml(reviewMeta.notes)}">`;
        }
        if (reviewMeta.expectedRecipeVersion) {
            html += `<input type="hidden" name="expected_recipe_version" value="${escapeHtml(String(reviewMeta.expectedRecipeVersion))}">`;
        }
    }
    form.innerHTML = html;
    document.body.appendChild(form);
    form.submit();
}

window.confirmApproveFood = confirmApproveFood;
window.promptApproveFood = confirmApproveFood;
window.confirmRejectFood = promptRejectFood;
window.promptRejectFood = promptRejectFood;

/**
 * Structured Review Audit & Verification Details Modal
 * Keeps verification table rows compact while showing full blockers, warnings, rejection notes, and evidence.
 */
let currentReviewAuditFood = null;

function openReviewAuditModal(foodId) {
    const food = FT_FOODS_MAP[foodId] || FT_FOODS_MAP[String(foodId)];
    const modal = document.getElementById('modal-review-audit');
    if (!food || !modal) return;

    currentReviewAuditFood = food;

    const titleEl = document.getElementById('audit-modal-title');
    const subtitleEl = document.getElementById('audit-modal-subtitle');
    const bodyEl = document.getElementById('audit-modal-body');
    const actionsEl = document.getElementById('audit-modal-actions');

    const vStatus = food.verification_status || 'unverified';
    const scopeLabel = (food.gym_id === null || food.gym_id === undefined || food.gym_id === '')
        ? 'Platform Catalog (Global)'
        : (food.gym_name || 'Gym Custom Food');
    const recipeVersion = parseInt(food.recipe_version, 10) || 1;
    const approvedVersion = food.approved_recipe_version ? parseInt(food.approved_recipe_version, 10) : null;

    if (titleEl) titleEl.textContent = food.name || 'Food Review Details';
    if (subtitleEl) subtitleEl.textContent = `${scopeLabel} • ${food.meal_type || 'Meal'} • Recipe v${recipeVersion}`;

    let statusBadgeHtml = '';
    if (vStatus === 'verified') {
        statusBadgeHtml = '<span class="food-vbadge vbadge-verified">Verified</span>';
    } else if (vStatus === 'rejected') {
        statusBadgeHtml = '<span class="food-vbadge vbadge-rejected">Rejected</span>';
    } else {
        statusBadgeHtml = '<span class="food-vbadge vbadge-unverified">Pending Review</span>';
    }

    const dietLabel = (food.dietary_restriction && food.dietary_restriction !== 'none')
        ? food.dietary_restriction
        : 'Unrestricted';

    const audit = food.approval_audit || {};
    const blockers = Array.isArray(audit.blockers) ? audit.blockers : [];
    const warnings = Array.isArray(audit.warnings) ? audit.warnings : [];

    let html = `
        <div class="verif-audit-meta-row">
            <div class="verif-audit-meta-tags">
                <span class="verif-audit-chip">${escapeHtml(food.meal_type || 'Meal')}</span>
                <span class="verif-audit-chip">${escapeHtml(dietLabel)}</span>
                <span class="verif-audit-chip">v${recipeVersion}${approvedVersion ? ` (approved v${approvedVersion})` : ''}</span>
            </div>
            <div>${statusBadgeHtml}</div>
        </div>
    `;

    if (vStatus === 'rejected' && food.rejection_reason) {
        html += `
            <div class="verif-audit-section is-blocker">
                <div class="verif-audit-section-head">
                    <span>Admin Rejection Note</span>
                </div>
                <div style="font-size: 13px; line-height: 1.5; color: var(--ink); word-break: break-word;">
                    ${escapeHtml(food.rejection_reason)}
                </div>
            </div>
        `;
    }

    if (blockers.length > 0) {
        html += `
            <div class="verif-audit-section is-blocker">
                <div class="verif-audit-section-head">
                    <span>Review Blockers (${blockers.length})</span>
                    <span style="font-size: 10.5px; font-weight: 700; opacity: 0.9;">Must resolve before approval</span>
                </div>
                <ul class="verif-audit-list">
                    ${blockers.map((msg, idx) => `
                        <li>
                            <span class="verif-audit-list-bullet">${idx + 1}</span>
                            <span>${escapeHtml(msg)}</span>
                        </li>
                    `).join('')}
                </ul>
            </div>
        `;
    }

    if (warnings.length > 0) {
        html += `
            <div class="verif-audit-section is-warning">
                <div class="verif-audit-section-head">
                    <span>Review Notes &amp; Advisories (${warnings.length})</span>
                </div>
                <ul class="verif-audit-list">
                    ${warnings.map((msg, idx) => `
                        <li>
                            <span class="verif-audit-list-bullet">${idx + 1}</span>
                            <span>${escapeHtml(msg)}</span>
                        </li>
                    `).join('')}
                </ul>
            </div>
        `;
    }

    if (blockers.length === 0 && warnings.length === 0 && !(vStatus === 'rejected' && food.rejection_reason)) {
        html += `
            <div class="verif-audit-section is-ok">
                <div class="verif-audit-section-head">
                    <span>Audit Checks Passed</span>
                </div>
                <div style="font-size: 12.5px; color: var(--ink); line-height: 1.45;">
                    No blocking safety or nutrition audit issues were detected for this recipe revision.
                </div>
            </div>
        `;
    }

    const sourceVal = (food.nutrition_source || '').trim();
    const credsVal = (food.reviewer_credentials || '').trim();
    const notesVal = (food.review_notes || '').trim();
    const reviewerVal = (food.reviewer_name || '').trim();
    const verifiedAtVal = (food.verified_at || '').trim();

    html += `
        <div class="verif-audit-evidence-grid">
            <div class="verif-audit-evidence-item">
                <div class="verif-audit-evidence-lbl">Nutrition Source</div>
                <div class="verif-audit-evidence-val ${sourceVal ? '' : 'is-missing'}">${sourceVal ? escapeHtml(sourceVal) : 'Not documented'}</div>
            </div>
            <div class="verif-audit-evidence-item">
                <div class="verif-audit-evidence-lbl">Reviewer Credentials</div>
                <div class="verif-audit-evidence-val ${credsVal ? '' : 'is-missing'}">${credsVal ? escapeHtml(credsVal) : 'Not recorded'}</div>
            </div>
            <div class="verif-audit-evidence-item">
                <div class="verif-audit-evidence-lbl">Last Reviewed By</div>
                <div class="verif-audit-evidence-val ${reviewerVal || verifiedAtVal ? '' : 'is-missing'}">
                    ${reviewerVal ? escapeHtml(reviewerVal) : (verifiedAtVal ? 'Platform Admin' : 'Not yet reviewed')}
                    ${verifiedAtVal ? `<div style="font-size: 11px; color: var(--muted); margin-top: 2px;">${escapeHtml(verifiedAtVal)}</div>` : ''}
                </div>
            </div>
            <div class="verif-audit-evidence-item">
                <div class="verif-audit-evidence-lbl">Serving &amp; Calories</div>
                <div class="verif-audit-evidence-val">${escapeHtml(food.serving_size || '1 serving')} • <strong>${escapeHtml(String(food.calories || 0))} kcal</strong></div>
            </div>
            <div class="verif-audit-evidence-item is-full">
                <div class="verif-audit-evidence-lbl">Documented Review Evidence / Notes</div>
                <div class="verif-audit-evidence-val ${notesVal ? '' : 'is-missing'}">${notesVal ? escapeHtml(notesVal) : 'No review evidence notes saved yet.'}</div>
            </div>
        </div>
    `;

    if (bodyEl) bodyEl.innerHTML = html;

    if (actionsEl) {
        let btns = `
            <button type="button" class="btn-verif-inspect" onclick="inspectRecipeFromReviewAuditModal()">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 2a10 10 0 1 0 10 10H12V2z"></path><path d="M12 12 2.1 10.5"></path><path d="M12 12V2"></path></svg>
                <span>Inspect Recipe</span>
            </button>
            <button type="button" class="btn-verif-edit" onclick="editFromReviewAuditModal()">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                <span>Edit Food</span>
            </button>
        `;
        if (vStatus !== 'verified') {
            btns += `
                <button type="button" class="btn-verif-approve" onclick="approveFromReviewAuditModal()">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                    <span>Approve</span>
                </button>
            `;
        }
        actionsEl.innerHTML = btns;
    }

    if (modal.parentElement !== document.body) {
        document.body.appendChild(modal);
    }
    modal.style.display = 'flex';
    modal.classList.add('active');
    document.body.style.overflow = 'hidden';
}

function closeReviewAuditModal() {
    const modal = document.getElementById('modal-review-audit');
    if (modal) {
        modal.style.display = 'none';
        modal.classList.remove('active');
    }
    document.body.style.overflow = '';
}

function editFromReviewAuditModal() {
    if (!currentReviewAuditFood) return;
    const food = currentReviewAuditFood;
    closeReviewAuditModal();
    openEditFoodModal(food);
}

function inspectRecipeFromReviewAuditModal() {
    if (!currentReviewAuditFood) return;
    const foodId = currentReviewAuditFood.food_id;
    closeReviewAuditModal();
    openViewIngredientsModal(foodId);
}

function approveFromReviewAuditModal() {
    if (!currentReviewAuditFood) return;
    const food = currentReviewAuditFood;
    closeReviewAuditModal();
    confirmApproveFood(food.food_id, food.name, 'verifications', parseInt(food.recipe_version, 10) || 1);
}

document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    const bulkModal = document.getElementById('modal-bulk-food-approval');
    if (bulkModal && bulkModal.style.display === 'flex') {
        closeBulkApprovalModal();
        return;
    }
    const auditModal = document.getElementById('modal-review-audit');
    if (auditModal && auditModal.style.display === 'flex') {
        closeReviewAuditModal();
        return;
    }
    const ingModal = document.getElementById('modal-food-ingredients');
    if (ingModal && ingModal.style.display === 'flex') {
        closeViewIngredientsModal();
    }
});

function syncBulkApprovalModalSummary() {
    const mirror = document.getElementById('bulk-modal-count-mirror');
    const chipsWrap = document.getElementById('bulk-modal-selected-chips');
    const selectedChoices = Array.from(document.querySelectorAll('.bulk-food-choice'))
        .filter(c => c.checked && !c.disabled);
    if (mirror) {
        mirror.textContent = selectedChoices.length + ' selected';
    }
    if (chipsWrap) {
        if (selectedChoices.length === 0) {
            chipsWrap.innerHTML = '<span class="bulk-selected-empty">No eligible foods selected yet. Close this modal or use Select All Eligible on the table first.</span>';
        } else {
            chipsWrap.innerHTML = selectedChoices.map(c =>
                `<span class="bulk-selected-chip">${escapeHtml(c.dataset.name || ('Food #' + c.value))} <span class="bulk-selected-chip-ver">v${escapeHtml(c.dataset.version || '1')}</span></span>`
            ).join('');
        }
    }
}

function openBulkApprovalModal() {
    const modal = document.getElementById('modal-bulk-food-approval');
    if (!modal) return;
    syncBulkApprovalModalSummary();
    if (modal.parentElement !== document.body) {
        document.body.appendChild(modal);
    }
    modal.style.display = 'flex';
    modal.classList.add('active');
    document.body.style.overflow = 'hidden';
}

function closeBulkApprovalModal() {
    const modal = document.getElementById('modal-bulk-food-approval');
    if (modal) {
        modal.style.display = 'none';
        modal.classList.remove('active');
    }
    document.body.style.overflow = '';
}

window.openReviewAuditModal = openReviewAuditModal;
window.closeReviewAuditModal = closeReviewAuditModal;
window.editFromReviewAuditModal = editFromReviewAuditModal;
window.inspectRecipeFromReviewAuditModal = inspectRecipeFromReviewAuditModal;
window.approveFromReviewAuditModal = approveFromReviewAuditModal;
window.openBulkApprovalModal = openBulkApprovalModal;
window.closeBulkApprovalModal = closeBulkApprovalModal;

/**
 * Mobile Top Navigation Tab Dropdown
 * Uses FitDropdown to switch between Food Catalog, Online Search, and Approvals on mobile
 */
function initMobileFoodTabDropdown() {
    const container = document.getElementById('mobileFoodTabDropdown');
    if (!container || typeof FitDropdown === 'undefined') return;

    const config = window.FOOD_LIBRARY_CONFIG || {};
    const activeTab = config.activeTab || 'library';
    const isPlatformAdmin = (config.currentUserRole === 'platform_admin');
    const pendingCount = parseInt(config.pendingCount, 10) || 0;

    const items = [
        {
            id: 'library',
            label: isPlatformAdmin ? 'Food Catalog' : 'My Gym Foods',
            icon: '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8h1a4 4 0 0 1 0 8h-1"></path><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"></path><line x1="6" y1="1" x2="6" y2="4"></line><line x1="10" y1="1" x2="10" y2="4"></line><line x1="14" y1="1" x2="14" y2="4"></line></svg>'
        }];

    if (isPlatformAdmin) {
        items.push({
            id: 'verifications',
            label: pendingCount > 0 ? ('Food Review & Approvals (' + pendingCount + ')') : 'Food Review & Approvals',
            subtitle: pendingCount > 0 ? (pendingCount + ' pending') : '',
            icon: '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/></svg>'
        });
    } else {
        items.push({
            id: 'import',
            label: 'Import Platform Foods',
            icon: '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>'
        });
    }

    window.mobileFoodTabDropdown = new FitDropdown({
        container: '#mobileFoodTabDropdown',
        name: 'food_tab',
        id: 'mobile_food_tab_select',
        value: activeTab,
        searchable: false,
        zIndex: 90,
        items: items,
        onChange: function(item) {
            const tabId = (item && typeof item === 'object') ? item.id : item;
            if (!tabId || tabId === activeTab) return;
            window.location.href = 'index.php?page=food_library&tab=' + encodeURIComponent(tabId);
        }
    });
}

/**
 * Mobile Filter Dropdown for Custom Food Verifications
 * Uses FitDropdown to select verification statuses seamlessly on mobile
 */
function initMobileVerifDropdown() {
    const container = document.getElementById('mobileVerifFilterDropdown');
    if (!container || typeof FitDropdown === 'undefined') return;

    const config = window.FOOD_LIBRARY_CONFIG || {};
    const pendingCount = parseInt(config.pendingCount, 10) || 0;
    const verifiedCount = parseInt(config.verifiedCount, 10) || 0;
    const rejectedCount = parseInt(config.rejectedCount, 10) || 0;
    const currentStatus = config.vStatus || 'all';

    const items = [
        {
            id: 'unverified',
            label: 'Pending Review (' + pendingCount + ')',
            icon: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>'
        },
        {
            id: 'all',
            label: 'All Submissions',
            icon: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>'
        },
        {
            id: 'verified',
            label: 'Verified (' + verifiedCount + ')',
            icon: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#84cc16" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="9 12 11 14 15 10"/></svg>'
        },
        {
            id: 'rejected',
            label: 'Rejected (' + rejectedCount + ')',
            icon: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#ef4444" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>'
        }
    ];

    window.mobileVerifDropdown = new FitDropdown({
        container: '#mobileVerifFilterDropdown',
        name: 'v_status',
        id: 'mobile_v_status_select',
        value: currentStatus,
        searchable: false,
        zIndex: 80,
        items: items,
        onChange: function(item) {
            const statusVal = (item && typeof item === 'object') ? item.id : item;
            if (statusVal === undefined || statusVal === null) return;

            const url = new URL(window.location.href);
            url.searchParams.set('page', 'food_library');
            url.searchParams.set('tab', 'verifications');
            url.searchParams.set('v_status', statusVal);
            url.searchParams.delete('v_p');
            url.searchParams.delete('p');

            const scopeSelect = document.querySelector('select[name="v_scope"]');
            if (scopeSelect && scopeSelect.value && scopeSelect.value !== 'all') {
                url.searchParams.set('v_scope', scopeSelect.value);
            } else {
                url.searchParams.delete('v_scope');
            }

            const qInput = document.querySelector('input[name="v_q"]');
            if (qInput && qInput.value.trim()) {
                url.searchParams.set('v_q', qInput.value.trim());
            } else {
                url.searchParams.delete('v_q');
            }

            const gymSelect = document.querySelector('select[name="v_gym"]');
            if (gymSelect && gymSelect.value && gymSelect.value !== '0') {
                url.searchParams.set('v_gym', gymSelect.value);
            } else {
                url.searchParams.delete('v_gym');
            }

            window.location.href = url.toString();
        }
    });
}

function initMobileFoodDropdowns() {
    initMobileFoodTabDropdown();
    initMobileVerifDropdown();
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initMobileFoodDropdowns);
} else {
    initMobileFoodDropdowns();
}

// ========================================================
// Batch Selection & Multi-Food Import System
let foodImportPending = false;

document.addEventListener('submit', (event) => {
    const action = event.target.elements.namedItem('action')?.value;
    if (event.defaultPrevented || !['import_food', 'import_selected_foods', 'import_all_platform_foods'].includes(action)) return;
    if (foodImportPending) {
        event.preventDefault();
        return;
    }

    if (!window.Swal) return;
    foodImportPending = true;
    Swal.fire({
        title: action === 'import_food' ? 'Importing food…' : 'Importing foods…',
        text: 'Adding to your gym’s food library.',
        showConfirmButton: false,
        allowOutsideClick: false,
        allowEscapeKey: false,
        didOpen: () => Swal.showLoading()
    });
});

// A browser history restore can bring back the page with the spinner open.
window.addEventListener('pageshow', () => {
    if (foodImportPending) {
        foodImportPending = false;
        Swal.close();
    }
});

// ========================================================
function onFoodItemCheckboxChange(cb, foodId) {
    const card = document.getElementById('food-card-' + foodId);
    if (card) {
        if (cb.checked) {
            card.classList.add('is-selected');
        } else {
            card.classList.remove('is-selected');
        }
    }
    updateImportSelectionUI();
}

function toggleSelectAllImport(masterCb) {
    const isChecked = masterCb.checked;
    const checkboxes = document.querySelectorAll('.food-item-checkbox');
    checkboxes.forEach(cb => {
        cb.checked = isChecked;
        const foodId = cb.value;
        const card = document.getElementById('food-card-' + foodId);
        if (card) {
            if (isChecked) {
                card.classList.add('is-selected');
            } else {
                card.classList.remove('is-selected');
            }
        }
    });
    updateImportSelectionUI();
}

function clearImportSelection() {
    const masterCb = document.getElementById('selectAllImportCheckbox');
    if (masterCb) masterCb.checked = false;
    const checkboxes = document.querySelectorAll('.food-item-checkbox');
    checkboxes.forEach(cb => {
        cb.checked = false;
        const foodId = cb.value;
        const card = document.getElementById('food-card-' + foodId);
        if (card) card.classList.remove('is-selected');
    });
    updateImportSelectionUI();
}

function updateImportSelectionUI() {
    const checked = document.querySelectorAll('.food-item-checkbox:checked');
    const total = document.querySelectorAll('.food-item-checkbox');
    const count = checked.length;

    const countBadge = document.getElementById('importSelectionCountBadge');
    if (countBadge) {
        countBadge.textContent = count + ' selected';
        if (count > 0) {
            countBadge.style.color = 'var(--ink)';
            countBadge.style.borderColor = 'var(--lime)';
            countBadge.style.background = 'rgba(74, 222, 128, 0.1)';
        } else {
            countBadge.style.color = 'var(--muted)';
            countBadge.style.borderColor = 'var(--line)';
            countBadge.style.background = 'rgba(255,255,255,0.05)';
        }
    }

    const clearBtn = document.getElementById('btnClearSelection');
    if (clearBtn) {
        clearBtn.style.display = count > 0 ? 'inline-block' : 'none';
    }

    const importBtn = document.getElementById('btnImportSelected');
    const importBtnText = document.getElementById('btnImportSelectedText');
    if (importBtn && importBtnText) {
        if (count > 0) {
            importBtn.disabled = false;
            importBtn.style.opacity = '1';
            importBtn.style.cursor = 'pointer';
            importBtnText.textContent = 'Import Selected (' + count + ')';
        } else {
            importBtn.disabled = true;
            importBtn.style.opacity = '0.45';
            importBtn.style.cursor = 'not-allowed';
            importBtnText.textContent = 'Import Selected (0)';
        }
    }

    const masterCb = document.getElementById('selectAllImportCheckbox');
    if (masterCb && total.length > 0) {
        masterCb.checked = (count === total.length);
        masterCb.indeterminate = (count > 0 && count < total.length);
    }
}

function submitImportSelected() {
    const checked = document.querySelectorAll('.food-item-checkbox:checked');
    if (checked.length === 0) {
        if (window.Swal) {
            Swal.fire({
                icon: 'info',
                title: 'No Foods Selected',
                text: 'Please select one or more food items using the checkboxes.',
                background: 'var(--bg)',
                color: 'var(--ink)'
            });
        } else {
            alert('Please select one or more food items using the checkboxes.');
        }
        return false;
    }

    const container = document.getElementById('hiddenFoodInputs');
    if (!container) return false;
    container.innerHTML = '';

    checked.forEach(cb => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'food_ids[]';
        input.value = cb.value;
        container.appendChild(input);
    });

    return true;
}

function validateImportSelectedSubmit() {
    return submitImportSelected();
}

function confirmDeleteFood(form, foodName) {
    if (typeof Swal !== 'undefined') {
        Swal.fire({
            title: 'Delete Food Item?',
            html: `Are you sure you want to delete <strong>${escapeHtml(foodName || 'this food item')}</strong>? This action cannot be undone.`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Yes, Delete',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#ef4444',
            cancelButtonColor: '#64748b',
            background: 'var(--surface)',
            color: 'var(--ink)'
        }).then((result) => {
            if (result.isConfirmed) {
                form.submit();
            }
        });
        return false;
    }
    return confirm(`Delete "${foodName || 'this food item'}"?`);
}

window.onFoodItemCheckboxChange = onFoodItemCheckboxChange;
window.toggleSelectAllImport = toggleSelectAllImport;
window.clearImportSelection = clearImportSelection;
window.updateImportSelectionUI = updateImportSelectionUI;
window.submitImportSelected = submitImportSelected;
window.validateImportSelectedSubmit = validateImportSelectedSubmit;
window.confirmDeleteFood = confirmDeleteFood;

// Bulk approval uses the existing authenticated, CSRF-protected food review endpoint.
// Submit one food at a time to avoid request timeouts on remote database connections.
(function initBulkFoodApproval() {
    const panel = document.getElementById('bulk-food-approval');
    if (!panel) return;
    const form = document.getElementById('bulk-food-form');
    const choices = Array.from(document.querySelectorAll('.bulk-food-choice'));
    const selectAll = document.getElementById('bulk-food-select-all');
    const clear = document.getElementById('bulk-food-clear');
    const submit = document.getElementById('bulk-food-submit');
    const confirm = document.getElementById('bulk-food-confirm');
    const creds = document.getElementById('bulk-food-creds');
    const notes = document.getElementById('bulk-food-notes');
    const progress = document.getElementById('bulk-food-progress');
    const results = document.getElementById('bulk-food-results');
    const refresh = document.getElementById('bulk-food-refresh');
    let running = false;
    const selected = () => choices.filter(c => c.checked && !c.disabled);
    function update() {
        document.getElementById('bulk-food-count').textContent = selected().length + ' selected';
        submit.disabled = running || !selected().length || !confirm.checked;
        if (typeof syncBulkApprovalModalSummary === 'function') {
            syncBulkApprovalModalSummary();
        }
    }
    function selectionChanged() { confirm.checked = false; update(); }
    choices.forEach(c => c.addEventListener('change', selectionChanged));
    selectAll.addEventListener('click', () => { choices.forEach(c => { if (!c.disabled) c.checked = true; }); selectionChanged(); });
    clear.addEventListener('click', () => { choices.forEach(c => { c.checked = false; }); selectionChanged(); });
    confirm.addEventListener('change', update);
    creds.addEventListener('input', selectionChanged);
    notes.addEventListener('input', selectionChanged);
    refresh.addEventListener('click', () => window.location.reload());
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (running || !confirm.checked || !form.reportValidity()) return;
        const queue = selected();
        if (!queue.length) return;
        const credentials = creds.value.trim();
        const reviewNotes = notes.value.trim();
        if (!credentials || !reviewNotes || !window.FOOD_LIBRARY_CONFIG?.csrfToken) {
            progress.textContent = 'Reviewer credentials, notes and a valid session are required.';
            return;
        }
        running = true;
        const controls = [selectAll, clear, confirm, creds, notes, ...choices];
        const priorDisabled = controls.map(c => c.disabled);
        controls.forEach(c => { c.disabled = true; });
        submit.disabled = true;
        results.replaceChildren();
        refresh.hidden = true;
        let approved = 0, failed = 0, uncertain = 0;
        const append = (message, tone) => {
            const li = document.createElement('li');
            li.textContent = message;
            if (tone && li.classList) {
                li.classList.add(tone);
            }
            results.appendChild(li);
        };
        const warn = e => { e.preventDefault(); e.returnValue = ''; };
        window.addEventListener('beforeunload', warn);
        try {
            for (const choice of queue) {
                progress.textContent = 'Approving ' + (approved + failed + 1) + ' of ' + queue.length + '…';
                const body = new URLSearchParams({
                    action: 'bulk_approve_platform_food',
                    csrf_token: window.FOOD_LIBRARY_CONFIG.csrfToken,
                    food_id: choice.value,
                    expected_recipe_version: choice.dataset.version,
                    reviewer_credentials: credentials,
                    review_notes: reviewNotes,
                    review_confirmed: '1'
                });
                let result;
                try {
                    const response = await fetch('index.php?page=food_library&tab=verifications', {
                        method: 'POST', body, credentials: 'same-origin',
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                    });
                    if (!response.ok || response.redirected) throw new Error('Session or request failed.');
                    result = await response.json();
                    if (typeof result.success !== 'boolean') throw new Error('Unexpected response.');
                } catch (error) {
                    uncertain = 1;
                    append(choice.dataset.name + ': outcome not confirmed. Refresh before retrying. Queue stopped.', 'is-uncertain');
                    break;
                }
                if (result.success) {
                    approved++;
                    choice.checked = false;
                    append(choice.dataset.name + ': approved (v' + result.approved_recipe_version + ').', 'is-approved');
                } else {
                    failed++;
                    append(choice.dataset.name + ': not approved — ' + (result.error || 'Review required.'), 'is-failed');
                }
            }
        } finally {
            window.removeEventListener('beforeunload', warn);
            controls.forEach((c, index) => { c.disabled = priorDisabled[index]; });
            // Require refresh after processing so displayed versions/statuses are never reused.
            choices.forEach(c => { c.disabled = true; c.checked = false; });
            selectAll.disabled = clear.disabled = confirm.disabled = true;
            confirm.checked = false;
            running = false;
            progress.textContent = approved + ' approved, ' + failed + ' not approved, ' + uncertain +
                ' unconfirmed, ' + (queue.length - approved - failed - uncertain) + ' not attempted. Refresh the food list before another batch.';
            refresh.hidden = false;
            update();
        }
    });
    update();
})();


