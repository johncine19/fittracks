<?php
declare(strict_types=1);

function exercises_page(): void
{
    $user = require_roles(['platform_admin', 'gym_owner', 'trainer']);
    $pdo = db();
    verify_csrf();

    $gymId = null;
    $gyms = [];
    if (in_array($user['role'], ['gym_owner', 'trainer'], true)) {
        $gymId = get_user_gym_id($user);
        if (!$gymId) {
            flash('No gym assigned to your account.', 'danger');
            redirect('dashboard');
        }
    } else {
        // Platform admin can select a gym when creating an exercise
        $gyms = $pdo->query('SELECT gym_id, name FROM gyms ORDER BY name ASC')->fetchAll();
    }

    $action = $_GET['action'] ?? 'list';

    // ── Check Exercise Duplicate (AJAX) ─────────────────────────
    if ($action === 'check_duplicate') {
        header('Content-Type: application/json; charset=UTF-8');
        $targetGymId = $gymId;
        if (!$targetGymId && $user['role'] === 'platform_admin') {
            $targetGymId = (int) ($_GET['gym_id'] ?? 0);
        }
        $checkName = trim((string) ($_GET['name'] ?? ''));
        $excludeId = (int) ($_GET['exclude_id'] ?? 0);

        if ($checkName === '') {
            echo json_encode(['exists' => false]);
            exit;
        }

        $chkSql = 'SELECT exercise_id, name, gym_id FROM exercises WHERE (gym_id = ? OR gym_id = 0 OR gym_id IS NULL) AND LOWER(TRIM(name)) = LOWER(TRIM(?))';
        $chkParams = [$targetGymId, $checkName];
        if ($excludeId > 0) {
            $chkSql .= ' AND exercise_id != ?';
            $chkParams[] = $excludeId;
        }
        $chkSql .= ' LIMIT 1';
        $match = query_one($chkSql, $chkParams);

        if ($match) {
            $isGlobal = ((int)$match['gym_id'] === 0);
            echo json_encode([
                'exists' => true,
                'exercise_id' => (int)$match['exercise_id'],
                'is_global' => $isGlobal,
                'message' => 'An exercise named "' . htmlspecialchars($match['name']) . '" already exists ' . ($isGlobal ? 'in the global library.' : 'in your gym library.')
            ]);
        } else {
            echo json_encode(['exists' => false]);
        }
        exit;
    }

    // ── API Ninjas Exercise Search (AJAX) ────────────────────────
    if ($action === 'search_ninja') {
        header('Content-Type: application/json; charset=UTF-8');

        // Rate Limit: 20 searches per minute per gym/user to conserve API quota and prevent abuse
        $searchRateLimitKey = 'ninja_search:' . $user['user_id'];
        if (RateLimiter::tooManyAttempts($searchRateLimitKey, 20, 60)) {
            $retryAfter = max(1, RateLimiter::secondsRemaining($searchRateLimitKey, 60));
            http_response_code(429);
            echo json_encode([
                'success' => false,
                'rate_limited' => true,
                'retry_after' => $retryAfter,
                'error' => "Rate limit reached: Up to 20 searches per minute allowed. Please wait {$retryAfter} second(s) before searching again."
            ]);
            exit;
        }
        RateLimiter::hit($searchRateLimitKey, 60);

        $apiKey = (string) (app_env('API_NINJAS_KEY') ?: (app_env('CALORIENINJAS_API_KEY') ?: (getenv('API_NINJAS_KEY') ?: '')));
        if ($apiKey === '') {
            echo json_encode([
                'success' => false,
                'error' => 'API Ninjas key is not configured in .env. Please set API_NINJAS_KEY in your .env file.'
            ]);
            exit;
        }

        $targetGymId = $gymId;
        if (!$targetGymId && $user['role'] === 'platform_admin') {
            $targetGymId = (int) ($_GET['gym_id'] ?? 0);
        }

        $qName = trim((string) ($_GET['q'] ?? ''));
        $qMuscle = trim((string) ($_GET['muscle'] ?? ''));
        $qType = trim((string) ($_GET['type'] ?? ''));
        $qDifficulty = trim((string) ($_GET['difficulty'] ?? ''));
        $offset = max(0, (int) ($_GET['offset'] ?? 0));

        $apiParams = [];
        if ($qName !== '') $apiParams['name'] = $qName;
        if ($qMuscle !== '') $apiParams['muscle'] = strtolower($qMuscle);
        if ($qType !== '') $apiParams['type'] = strtolower($qType);
        if ($qDifficulty !== '') $apiParams['difficulty'] = strtolower($qDifficulty);
        if ($offset > 0) $apiParams['offset'] = $offset;

        if (empty($apiParams)) {
            $apiParams['type'] = 'strength';
        }

        $url = 'https://api.api-ninjas.com/v1/exercises?' . http_build_query($apiParams);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 12);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'X-Api-Key: ' . $apiKey
        ]);

        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($curlErr) {
            echo json_encode(['success' => false, 'error' => 'Network error connecting to API Ninjas: ' . $curlErr]);
            exit;
        }

        if ($httpCode !== 200) {
            $errMsg = 'API Ninjas request failed (HTTP ' . $httpCode . ')';
            if ($httpCode === 401 || $httpCode === 403) {
                $errMsg = 'Invalid API Ninjas Key. Please check API_NINJAS_KEY in .env.';
            } elseif ($httpCode === 400) {
                $errMsg = 'Invalid search parameters sent to API Ninjas.';
            }
            echo json_encode(['success' => false, 'error' => $errMsg]);
            exit;
        }

        $rawList = json_decode((string)$resp, true);
        if (!is_array($rawList)) {
            echo json_encode(['success' => false, 'error' => 'Failed to parse exercise data from API Ninjas.']);
            exit;
        }

        $existingNames = [];
        if (!empty($rawList)) {
            $names = array_filter(array_map(fn($item) => trim((string)($item['name'] ?? '')), $rawList));
            if (!empty($names)) {
                $inClause = implode(',', array_fill(0, count($names), '?'));
                $chkParams = array_merge([$targetGymId], array_values($names));
                $chkStmt = $pdo->prepare("SELECT LOWER(name) FROM exercises WHERE (gym_id = ? OR gym_id = 0 OR gym_id IS NULL) AND LOWER(name) IN ($inClause)");
                $chkStmt->execute(array_map('strtolower', $chkParams));
                $existingNames = $chkStmt->fetchAll(PDO::FETCH_COLUMN);
            }
        }

        $formatted = [];
        foreach ($rawList as $item) {
            $name = trim((string)($item['name'] ?? ''));
            if ($name === '') continue;

            $type = trim((string)($item['type'] ?? ''));
            $muscle = trim((string)($item['muscle'] ?? ''));
            $diffStr = strtolower(trim((string)($item['difficulty'] ?? 'beginner')));
            $diffLevel = match($diffStr) {
                'expert' => 3,
                'intermediate' => 2,
                default => 1,
            };

            $equip = '';
            if (!empty($item['equipments']) && is_array($item['equipments'])) {
                $equip = implode(', ', array_map('ucwords', $item['equipments']));
            } elseif (!empty($item['equipment'])) {
                $equip = ucwords(trim((string)$item['equipment']));
            }
            if ($equip === '') {
                $equip = 'Bodyweight';
            }

            $instructions = trim((string)($item['instructions'] ?? ''));
            $safety = trim((string)($item['safety_info'] ?? ''));
            $desc = $instructions;
            if ($safety !== '') {
                $desc .= ($desc !== '' ? "

Safety: " : "") . $safety;
            }

            $alreadyIn = in_array(strtolower($name), $existingNames, true);

            $formatted[] = [
                'name' => $name,
                'category' => ucwords(str_replace('_', ' ', $type ?: 'Strength')),
                'muscle_group' => ucwords(str_replace('_', ' ', $muscle ?: 'General')),
                'equipment' => $equip,
                'difficulty' => ucfirst($diffStr),
                'difficulty_level' => $diffLevel,
                'description' => $desc,
                'already_imported' => $alreadyIn,
            ];
        }

        echo json_encode([
            'success' => true,
            'exercises' => $formatted,
            'count' => count($formatted),
            'offset' => $offset,
            'target_gym_id' => $targetGymId
        ]);
        exit;
    }

    
    // Self-heal orphaned global exercises (e.g. from legacy fix_db.php migration that assigned initial global exercises to deleted gym #1)
    if (empty($_SESSION['exercises_global_scope_healed'])) {
        try {
            $orphanedCount = (int) scalar('SELECT COUNT(*) FROM exercises e LEFT JOIN gyms g ON e.gym_id = g.gym_id WHERE e.gym_id IS NULL OR (e.gym_id > 0 AND g.gym_id IS NULL)');
            if ($orphanedCount > 0) {
                try {
                    $pdo->exec('ALTER TABLE exercises DROP FOREIGN KEY fk_exercises_gym');
                } catch (Throwable) {}
                try {
                    $pdo->exec('ALTER TABLE exercises MODIFY COLUMN gym_id INT UNSIGNED NOT NULL DEFAULT 0');
                } catch (Throwable) {}
                $pdo->exec('UPDATE exercises e LEFT JOIN gyms g ON e.gym_id = g.gym_id SET e.gym_id = 0 WHERE e.gym_id IS NULL OR (e.gym_id > 0 AND g.gym_id IS NULL)');
            }
            $_SESSION['exercises_global_scope_healed'] = 1;
        } catch (Throwable) {}
    }

    // Build filter queries based on role
    $catQuery = 'SELECT DISTINCT category FROM exercises WHERE category IS NOT NULL AND category != ""';
    $mgQuery = 'SELECT DISTINCT muscle_group FROM exercises WHERE muscle_group IS NOT NULL AND muscle_group != ""';
    $filterParams = [];
    if ($gymId) {
        $catQuery .= ' AND gym_id = ?';
        $mgQuery .= ' AND gym_id = ?';
        $filterParams[] = $gymId;
    } elseif ($user['role'] === 'platform_admin') {
        $catQuery .= ' AND (gym_id = 0 OR gym_id IS NULL)';
        $mgQuery .= ' AND (gym_id = 0 OR gym_id IS NULL)';
    }
    $catQuery .= ' ORDER BY category';
    $mgQuery .= ' ORDER BY muscle_group';
    
    $catStmt = $pdo->prepare($catQuery);
    $catStmt->execute($filterParams);
    $allCategories = $catStmt->fetchAll(PDO::FETCH_COLUMN);
    
    $mgStmt = $pdo->prepare($mgQuery);
    $mgStmt->execute($filterParams);
    $allMuscleGroups = $mgStmt->fetchAll(PDO::FETCH_COLUMN);

    $returnQuery = ['page' => 'exercises'];
    foreach (['p', 'q', 'cat', 'muscle', 'diff', 'scope'] as $rk) {
        if (isset($_GET[$rk]) && $_GET[$rk] !== '') {
            $returnQuery[$rk] = $_GET[$rk];
        }
    }
    $exercisesReturnUrl = 'index.php?' . http_build_query($returnQuery);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $postAction = post('action');

        // ── Single Exercise Import from API Ninjas (AJAX) ────────
        if ($postAction === 'import_ninja') {
            header('Content-Type: application/json; charset=UTF-8');

            // Rate Limit: 30 imports per minute per gym/user
            $importRateLimitKey = 'ninja_import:' . $user['user_id'];
            if (RateLimiter::tooManyAttempts($importRateLimitKey, 30, 60)) {
                $retryAfter = max(1, RateLimiter::secondsRemaining($importRateLimitKey, 60));
                http_response_code(429);
                echo json_encode([
                    'success' => false,
                    'rate_limited' => true,
                    'retry_after' => $retryAfter,
                    'error' => "Import rate limit reached. Please wait {$retryAfter} second(s) before importing more exercises."
                ]);
                exit;
            }
            RateLimiter::hit($importRateLimitKey, 60);

            $targetGymId = $gymId;
            if ($targetGymId === null && $user['role'] === 'platform_admin') {
                $targetGymId = (post('gym_id') !== '' && post('gym_id') !== null) ? (int) post('gym_id') : 0;
            }

            $name = trim((string) post('name'));
            $category = trim((string) post('category'));
            $muscle_group = trim((string) post('muscle_group'));
            $equipment = trim((string) post('equipment'));
            $difficulty_level = max(1, min(3, (int) post('difficulty_level')));
            $description = trim((string) post('description'));

            if ($name === '') {
                echo json_encode(['success' => false, 'error' => 'Exercise name is required.']);
                exit;
            }

            $exists = scalar('SELECT exercise_id FROM exercises WHERE (gym_id = ? OR gym_id = 0 OR gym_id IS NULL) AND LOWER(TRIM(name)) = LOWER(TRIM(?))', [$targetGymId, $name]);
            if ($exists) {
                echo json_encode(['success' => true, 'already_existed' => true, 'exercise_id' => (int)$exists, 'message' => 'Exercise is already in your library.']);
                exit;
            }

            $stmt = $pdo->prepare('INSERT INTO exercises (name, category, muscle_group, equipment, difficulty_level, description, gym_id) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([
                $name,
                $category ?: null,
                $muscle_group ?: null,
                $equipment ?: null,
                $difficulty_level,
                $description ?: null,
                $targetGymId
            ]);
            $newId = (int) $pdo->lastInsertId();

            audit_log($user['user_id'], 'import_ninja', 'exercise', (string) $newId, json_encode(['name' => $name, 'gym_id' => $targetGymId]));
            echo json_encode(['success' => true, 'exercise_id' => $newId, 'name' => $name, 'message' => 'Exercise imported successfully!']);
            exit;
        }

        // ── Batch Exercises Import from API Ninjas (AJAX) ─────────
        if ($postAction === 'batch_import_ninja') {
            header('Content-Type: application/json; charset=UTF-8');

            // Rate Limit: 30 imports per minute per gym/user
            $importRateLimitKey = 'ninja_import:' . $user['user_id'];
            if (RateLimiter::tooManyAttempts($importRateLimitKey, 30, 60)) {
                $retryAfter = max(1, RateLimiter::secondsRemaining($importRateLimitKey, 60));
                http_response_code(429);
                echo json_encode([
                    'success' => false,
                    'rate_limited' => true,
                    'retry_after' => $retryAfter,
                    'error' => "Import rate limit reached. Please wait {$retryAfter} second(s) before importing more exercises."
                ]);
                exit;
            }
            RateLimiter::hit($importRateLimitKey, 60);

            $targetGymId = $gymId;
            if ($targetGymId === null && $user['role'] === 'platform_admin') {
                $targetGymId = (post('gym_id') !== '' && post('gym_id') !== null) ? (int) post('gym_id') : 0;
            }

            $rawPayload = post('exercises_json') ?? '';
            $items = json_decode((string)$rawPayload, true);
            if (!is_array($items) || empty($items)) {
                echo json_encode(['success' => false, 'error' => 'No exercises selected for import.']);
                exit;
            }
            if (count($items) > 50) {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => 'You can import a maximum of 50 exercises per batch.']);
                exit;
            }

            $importedCount = 0;
            $skippedCount = 0;
            $stmt = $pdo->prepare('INSERT INTO exercises (name, category, muscle_group, equipment, difficulty_level, description, gym_id) VALUES (?, ?, ?, ?, ?, ?, ?)');

            foreach ($items as $item) {
                $name = trim((string)($item['name'] ?? ''));
                if ($name === '') continue;

                $exists = scalar('SELECT exercise_id FROM exercises WHERE (gym_id = ? OR gym_id = 0 OR gym_id IS NULL) AND LOWER(TRIM(name)) = LOWER(TRIM(?))', [$targetGymId, $name]);
                if ($exists) {
                    $skippedCount++;
                    continue;
                }

                $category = trim((string)($item['category'] ?? ''));
                $muscle_group = trim((string)($item['muscle_group'] ?? ''));
                $equipment = trim((string)($item['equipment'] ?? ''));
                $difficulty_level = max(1, min(3, (int)($item['difficulty_level'] ?? 1)));
                $description = trim((string)($item['description'] ?? ''));

                $stmt->execute([
                    $name,
                    $category ?: null,
                    $muscle_group ?: null,
                    $equipment ?: null,
                    $difficulty_level,
                    $description ?: null,
                    $targetGymId
                ]);
                $newId = (int) $pdo->lastInsertId();
                audit_log($user['user_id'], 'import_ninja', 'exercise', (string) $newId, json_encode(['name' => $name, 'gym_id' => $targetGymId]));
                $importedCount++;
            }

            echo json_encode([
                'success' => true,
                'imported_count' => $importedCount,
                'skipped_count' => $skippedCount,
                'message' => "Successfully imported {$importedCount} exercise(s)." . ($skippedCount > 0 ? " ({$skippedCount} already in library skipped)" : "")
            ]);
            exit;
        }
        
        if ($postAction === 'create' || $postAction === 'edit') {
            $name = trim((string) post('name'));
            $category = trim((string) post('category'));
            $muscle_group = trim((string) post('muscle_group'));
            $equipment = trim((string) post('equipment'));
            $difficulty_level = max(1, min(3, (int) post('difficulty_level', 1)));
            $description = trim((string) post('description'));
            $safety_notes = trim((string) post('safety_notes'));
            $contraindications = trim((string) post('contraindications'));
            $reference_source = trim((string) post('reference_source'));
            $rawMovementPattern = trim((string) post('movement_pattern'));
            $rawWorkoutPhase = trim((string) post('workout_phase'));
            $requiresFamiliarization = post('requires_equipment_familiarization') ? 1 : 0;

            $classCheck = function_exists('validate_exercise_classification')
                ? validate_exercise_classification($rawMovementPattern !== '' ? $rawMovementPattern : null, $rawWorkoutPhase !== '' ? $rawWorkoutPhase : null)
                : ['valid' => true, 'movement_pattern' => null, 'workout_phase' => null, 'error' => null];
            if (!$classCheck['valid']) {
                flash((string) ($classCheck['error'] ?? 'Invalid exercise classification.'), 'danger');
                redirect($exercisesReturnUrl);
            }
            $movementPatternVal = $classCheck['movement_pattern'];
            $workoutPhaseVal = $classCheck['workout_phase'];
            
            // For platform admin creating an exercise, they can pick a gym or Global (0)
            $targetGymId = $gymId;
            if ($targetGymId === null && $user['role'] === 'platform_admin') {
                $targetGymId = (post('gym_id') !== '' && post('gym_id') !== null) ? (int) post('gym_id') : 0;
            }
            
            if (!$name) {
                flash('Exercise name is required.', 'danger');
            } elseif ($targetGymId === null) {
                flash('You must select a gym or Global for this exercise.', 'danger');
            } else {
                $urlInput = trim((string) post('animation_url_input'));
                if ($urlInput !== '' && preg_match('/(?:youtube\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/|live\/)|youtu\.be\/)([A-Za-z0-9_-]{11})/', $urlInput, $ytMatch)) {
                    $urlInput = 'https://www.youtube.com/watch?v=' . $ytMatch[1];
                }
                if ($urlInput !== '' && strlen($urlInput) > 255) {
                    flash('Animation URL must be 255 characters or fewer.', 'danger');
                    redirect($exercisesReturnUrl);
                }
                if (mb_strlen($name) > 80) {
                    flash('Exercise name must be 80 characters or fewer (currently ' . mb_strlen($name) . ').', 'danger');
                    redirect($exercisesReturnUrl);
                }
                if ($equipment !== '' && mb_strlen($equipment) > 80) {
                    flash('Equipment list must be 80 characters or fewer (currently ' . mb_strlen($equipment) . ').', 'danger');
                    redirect($exercisesReturnUrl);
                }
                if ($reference_source !== '') {
                    // Strip noisy UTM tracking query params if present
                    $reference_source = preg_replace('/([?&])utm_[a-z0-9_]+=[^&\s]*/i', '', $reference_source) ?? $reference_source;
                    $reference_source = rtrim(trim($reference_source), '?&');
                    if (mb_strlen($reference_source) > 255) {
                        flash('Reference Source must be 255 characters or fewer (currently ' . mb_strlen($reference_source) . '). Please shorten the citation or URL.', 'danger');
                        redirect($exercisesReturnUrl);
                    }
                }
                try {
                if ($postAction === 'create') {
                    $dupCheck = query_one('SELECT exercise_id, gym_id FROM exercises WHERE (gym_id = ? OR gym_id = 0 OR gym_id IS NULL) AND LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1', [$targetGymId, $name]);
                    if ($dupCheck) {
                        $isGlobal = ((int)$dupCheck['gym_id'] === 0);
                        flash('An exercise named "' . htmlspecialchars($name) . '" already exists ' . ($isGlobal ? 'in the global library.' : 'in your gym library.') . ' Duplicates are not allowed.', 'danger');
                        redirect($exercisesReturnUrl);
                    }
                    $stmt = $pdo->prepare('INSERT INTO exercises (name, category, muscle_group, equipment, difficulty_level, description, safety_notes, contraindications, reference_source, movement_pattern, workout_phase, requires_equipment_familiarization, gym_id, animation_url) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                    $stmt->execute([$name, $category, $muscle_group, $equipment ?: null, $difficulty_level, $description, $safety_notes ?: null, $contraindications ?: null, $reference_source ?: null, $movementPatternVal, $workoutPhaseVal, $requiresFamiliarization, $targetGymId, $urlInput ?: null]);
                    $newId = (int) $pdo->lastInsertId();
                    
                    if (isset($_FILES['animation']) && $_FILES['animation']['error'] !== UPLOAD_ERR_NO_FILE) {
                        try {
                            require_once __DIR__ . '/../../core/file_handler.php';
                            $animFile = FileUpload::storeExerciseAnimation($_FILES['animation'], $newId);
                            $pdo->prepare('UPDATE exercises SET animation_url = ? WHERE exercise_id = ?')->execute([$animFile, $newId]);
                        } catch (Throwable $e) {
                            flash($e->getMessage(), 'warning');
                        }
                    }

                    audit_log($user['user_id'], 'create', 'exercise', (string) $newId, json_encode(['name' => $name, 'category' => $category, 'gym_id' => $targetGymId]));
                    flash('Exercise created successfully.');
                } else {
                    $editId = (int) post('exercise_id');
                    // Ensure permission
                    $exGymId = scalar('SELECT gym_id FROM exercises WHERE exercise_id = ?', [$editId]);
                    if (in_array($user['role'], ['gym_owner', 'trainer'], true) && (string)$exGymId !== (string)$gymId) {
                        flash('Permission denied.', 'danger');
                    } else {
                        $dupCheck = query_one('SELECT exercise_id, gym_id FROM exercises WHERE (gym_id = ? OR gym_id = 0 OR gym_id IS NULL) AND LOWER(TRIM(name)) = LOWER(TRIM(?)) AND exercise_id != ? LIMIT 1', [$targetGymId, $name, $editId]);
                        if ($dupCheck) {
                            $isGlobal = ((int)$dupCheck['gym_id'] === 0);
                            flash('Cannot save: an exercise named "' . htmlspecialchars($name) . '" already exists ' . ($isGlobal ? 'in the global library.' : 'in your gym library.') . '.', 'danger');
                            redirect($exercisesReturnUrl);
                        }
                        if ($user['role'] === 'platform_admin') {
                            $stmt = $pdo->prepare('UPDATE exercises SET name = ?, category = ?, muscle_group = ?, equipment = ?, difficulty_level = ?, description = ?, safety_notes = ?, contraindications = ?, reference_source = ?, movement_pattern = ?, workout_phase = ?, requires_equipment_familiarization = ?, gym_id = ? WHERE exercise_id = ?');
                            $stmt->execute([$name, $category, $muscle_group, $equipment ?: null, $difficulty_level, $description, $safety_notes ?: null, $contraindications ?: null, $reference_source ?: null, $movementPatternVal, $workoutPhaseVal, $requiresFamiliarization, (int)$targetGymId, $editId]);
                        } else {
                            $stmt = $pdo->prepare('UPDATE exercises SET name = ?, category = ?, muscle_group = ?, equipment = ?, difficulty_level = ?, description = ?, safety_notes = ?, contraindications = ?, reference_source = ?, movement_pattern = ?, workout_phase = ?, requires_equipment_familiarization = ? WHERE exercise_id = ?');
                            $stmt->execute([$name, $category, $muscle_group, $equipment ?: null, $difficulty_level, $description, $safety_notes ?: null, $contraindications ?: null, $reference_source ?: null, $movementPatternVal, $workoutPhaseVal, $requiresFamiliarization, $editId]);
                        }
                        
                        if ($urlInput) {
                            $pdo->prepare('UPDATE exercises SET animation_url = ? WHERE exercise_id = ?')->execute([$urlInput, $editId]);
                        }
                        
                        if (isset($_FILES['animation']) && $_FILES['animation']['error'] !== UPLOAD_ERR_NO_FILE) {
                            try {
                                require_once __DIR__ . '/../../core/file_handler.php';
                                $animFile = FileUpload::storeExerciseAnimation($_FILES['animation'], $editId);
                                $pdo->prepare('UPDATE exercises SET animation_url = ? WHERE exercise_id = ?')->execute([$animFile, $editId]);
                            } catch (Throwable $e) {
                                flash($e->getMessage(), 'warning');
                            }
                        }

                        audit_log($user['user_id'], 'edit', 'exercise', (string) $editId, json_encode(['name' => $name]));
                        $deactivatedEq = ($user['role'] === 'platform_admin' && function_exists('reconcile_dynamic_home_equipment_integrity'))
                            ? reconcile_dynamic_home_equipment_integrity((int)$user['user_id'], $pdo)
                            : [];
                        if (!empty($deactivatedEq)) {
                            flash('Exercise updated. Note: ' . implode(', ', $deactivatedEq) . ' was deactivated from the Home Equipment checklist because no eligible global exercises remain.', 'warning');
                        } else {
                            flash('Exercise updated successfully.');
                        }
                    }
                }
                } catch (PDOException $e) {
                    error_log('Exercise save error: ' . $e->getMessage());
                    flash('Could not save exercise: one of the fields exceeded the allowed length or failed database validation. Please shorten long text/URLs and try again.', 'danger');
                    redirect($exercisesReturnUrl);
                }
                if ($postAction === 'create' && post('save_and_add') === '1' && $equipment !== '') {
                    $sep = str_contains($exercisesReturnUrl, '?') ? '&' : '?';
                    redirect($exercisesReturnUrl . $sep . 'prefill_equip=' . rawurlencode($equipment));
                }
                if ($postAction === 'create' && post('return_to_requests') === '1') {
                    $sep = str_contains($exercisesReturnUrl, '?') ? '&' : '?';
                    redirect($exercisesReturnUrl . $sep . 'open_requests=1');
                }
                redirect($exercisesReturnUrl);
            }
        } elseif ($postAction === 'upload_home_equipment_thumb' && $user['role'] === 'platform_admin') {
            $eqKey = (string) post('equipment_key');
            if (function_exists('save_home_equipment_thumbnail')) {
                $upRes = save_home_equipment_thumbnail($eqKey, $_FILES['thumb_file'] ?? []);
                if ($upRes['ok']) {
                    audit_log($user['user_id'], 'update', 'home_equipment_thumbnail', canonicalize_home_equipment_key($eqKey));
                    flash('Home equipment thumbnail updated! Members will now see the new image in their checklist.', 'success');
                } else {
                    flash((string) ($upRes['error'] ?? 'Could not upload thumbnail.'), 'danger');
                }
            }
            $sep = str_contains($exercisesReturnUrl, '?') ? '&' : '?';
            redirect($exercisesReturnUrl . $sep . 'open_requests=1');
        } elseif ($postAction === 'update_home_equipment_request' && $user['role'] === 'platform_admin') {
            $normName = strtolower(trim((string) post('normalized_name')));
            $newStatus = strtolower(trim((string) post('req_status')));
            $allowedStatuses = ['pending', 'reviewed', 'added', 'declined', 'deactivate', 'delete'];
            if ($normName !== '' && in_array($newStatus, $allowedStatuses, true) && function_exists('ensure_home_equipment_requests_table') && ensure_home_equipment_requests_table($pdo)) {
                $curPendingOrAdded = (string) scalar('SELECT status FROM home_equipment_requests WHERE normalized_name = ? ORDER BY FIELD(status, "added", "pending", "reviewed", "declined") LIMIT 1', [$normName]);
                if ($newStatus === 'delete') {
                    $delReadiness = function_exists('get_home_equipment_readiness')
                        ? get_home_equipment_readiness($normName, $pdo)
                        : ['is_core_supported' => false];
                    $isNormCoreAlias = !empty($delReadiness['is_core_supported']) && $curPendingOrAdded === 'added';
                    if ($curPendingOrAdded !== 'declined' && !$isNormCoreAlias) {
                        flash('Only declined or normalized alias requests can be deleted. Decline or deactivate it first.', 'warning');
                    } else {
                        $delDisplay = (string) (scalar('SELECT MAX(requested_name) FROM home_equipment_requests WHERE normalized_name = ?', [$normName]) ?: ucwords($normName));
                        $delStmt = $pdo->prepare('DELETE FROM home_equipment_requests WHERE normalized_name = ?');
                        $delStmt->execute([$normName]);
                        $deletedRows = $delStmt->rowCount();
                        audit_log(
                            $user['user_id'],
                            'delete',
                            'home_equipment_request',
                            $normName,
                            json_encode([
                                'display_name'    => $delDisplay,
                                'previous_status' => $curPendingOrAdded,
                                'rows_deleted'    => $deletedRows,
                            ])
                        );
                        flash('Equipment request "' . $delDisplay . '" deleted from the request log.', 'success');
                    }
                } elseif ($newStatus === 'deactivate' && function_exists('deactivate_home_equipment_item')) {
                    $deactRes = deactivate_home_equipment_item($normName, (int) $user['user_id'], $pdo);
                    if ($deactRes['ok']) {
                        flash('"' . ucwords($normName) . '" was deactivated from the Home Equipment checklist and reverted to Reviewed.', 'warning');
                    } else {
                        flash((string) ($deactRes['error'] ?? 'Unable to deactivate equipment.'), 'danger');
                    }
                } elseif ($curPendingOrAdded === 'added' && in_array($newStatus, ['reviewed', 'declined', 'pending'], true)) {
                    flash('"' . ucwords($normName) . '" is already active in the catalog. Use Deactivate Equipment from the menu if you need to remove it.', 'warning');
                } elseif ($newStatus === 'added' && function_exists('activate_home_equipment_request')) {
                    $actRes = activate_home_equipment_request($normName, (int) $user['user_id'], $pdo);
                    if (!$actRes['ok']) {
                        flash((string) ($actRes['error'] ?? 'Cannot activate equipment yet.'), 'danger');
                    } else {
                        $msg = '"' . $actRes['display_name'] . '" activated in the Home Equipment catalog (' . (int) $actRes['eligible_count'] . ' eligible exercise(s))';
                        if ((int) ($actRes['notified_users'] ?? 0) > 0) {
                            $msg .= ' and ' . (int) $actRes['notified_users'] . ' requesting member(s) notified.';
                        } else {
                            $msg .= '.';
                        }
                        if (!empty($actRes['limited_coverage'])) {
                            $msg .= ' Limited coverage: consider adding more exercises for better workout variety.';
                        }
                        flash($msg, 'success');
                    }
                } elseif ($newStatus === 'declined') {
                    $declineReason = trim(preg_replace('/\s+/', ' ', (string) post('decline_reason')));
                    if (strlen($declineReason) > 220) {
                        $declineReason = substr($declineReason, 0, 220);
                    }
                    $reqUsers = query_all(
                        'SELECT DISTINCT user_id, requested_name FROM home_equipment_requests WHERE normalized_name = ? AND status != "declined"',
                        [$normName]
                    );
                    $displayLabel = !empty($reqUsers[0]['requested_name'])
                        ? (string) $reqUsers[0]['requested_name']
                        : ucwords($normName);

                    $pdo->prepare('UPDATE home_equipment_requests SET status = "declined", updated_at = CURRENT_TIMESTAMP WHERE normalized_name = ?')
                        ->execute([$normName]);

                    $notifiedUsers = 0;
                    if (function_exists('notify_user') && !empty($reqUsers)) {
                        $notifiedIds = [];
                        foreach ($reqUsers as $ru) {
                            $uid = (int) ($ru['user_id'] ?? 0);
                            if ($uid <= 0 || isset($notifiedIds[$uid])) {
                                continue;
                            }
                            $notifiedIds[$uid] = true;
                            $bodyMsg = "Your request to add \"{$displayLabel}\" to the Home Equipment checklist was not approved at this time.";
                            if ($declineReason !== '') {
                                $bodyMsg .= " Reason: {$declineReason}.";
                            }
                            $bodyMsg .= " Your self-guided workout plan will continue using your other selected equipment and bodyweight exercises.";
                            notify_user($uid, 'system', 'Home Equipment Request Update', $bodyMsg);
                            $notifiedUsers++;
                        }
                    }

                    audit_log(
                        $user['user_id'],
                        'update',
                        'home_equipment_request',
                        $normName,
                        json_encode([
                            'status'         => 'declined',
                            'reason'         => $declineReason !== '' ? $declineReason : null,
                            'notified_users' => $notifiedUsers,
                        ])
                    );
                    $flashMsg = 'Equipment request "' . $displayLabel . '" declined';
                    $flashMsg .= $notifiedUsers > 0
                        ? ' and ' . $notifiedUsers . ' requesting member(s) notified.'
                        : '.';
                    flash($flashMsg, 'success');
                } else {
                    $pdo->prepare('UPDATE home_equipment_requests SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE normalized_name = ?')
                        ->execute([$newStatus, $normName]);
                    audit_log($user['user_id'], 'update', 'home_equipment_request', $normName, json_encode(['status' => $newStatus]));
                    flash('Equipment request "' . ucwords($normName) . '" marked as ' . ucfirst($newStatus) . '.', 'success');
                }
            }
            unset($_SESSION['sidebar_badges_' . (int)$user['user_id'] . '_0']);
            $sep = str_contains($exercisesReturnUrl, '?') ? '&' : '?';
            redirect($exercisesReturnUrl . $sep . 'open_requests=1');
        } elseif ($postAction === 'delete') {
            $delId = (int) post('exercise_id');
            $exRow = query_one('SELECT exercise_id, gym_id, name FROM exercises WHERE exercise_id = ?', [$delId]);
            if (!$exRow) {
                flash('Exercise not found.', 'danger');
                redirect($exercisesReturnUrl);
            }

            if (in_array($user['role'], ['gym_owner', 'trainer'], true) && (string)$exRow['gym_id'] !== (string)$gymId) {
                flash('Permission denied.', 'danger');
                redirect($exercisesReturnUrl);
            }

            $exName = $exRow['name'];
            $targetGym = $exRow['gym_id'] ?: $gymId;

            // 1. If this exercise is a duplicate of another exercise in the same gym (or global catalog),
            // safely remap foreign references to the primary exercise so active workouts are preserved.
            $altExerciseId = (int) scalar(
                'SELECT exercise_id FROM exercises WHERE gym_id = ? AND LOWER(TRIM(name)) = LOWER(TRIM(?)) AND exercise_id != ? ORDER BY exercise_id ASC LIMIT 1',
                [$targetGym, $exName, $delId]
            );
            if (!$altExerciseId) {
                $altExerciseId = (int) scalar(
                    'SELECT exercise_id FROM exercises WHERE (gym_id = 0 OR gym_id IS NULL) AND LOWER(TRIM(name)) = LOWER(TRIM(?)) AND exercise_id != ? ORDER BY exercise_id ASC LIMIT 1',
                    [$exName, $delId]
                );
            }

            if ($altExerciseId > 0) {
                try {
                    $pdo->prepare('UPDATE training_plan_exercises SET exercise_id = ? WHERE exercise_id = ?')->execute([$altExerciseId, $delId]);
                    $pdo->prepare('UPDATE exercise_completions SET exercise_id = ? WHERE exercise_id = ?')->execute([$altExerciseId, $delId]);
                } catch (Throwable $e) {
                    error_log('Failed remapping duplicate exercise: ' . $e->getMessage());
                }
            }

            // 2. Check if any blocking foreign key references remain
            $tpeCount = (int) scalar('SELECT COUNT(*) FROM training_plan_exercises WHERE exercise_id = ?', [$delId]);
            $compCount = (int) scalar('SELECT COUNT(*) FROM exercise_completions WHERE exercise_id = ?', [$delId]);

            if ($tpeCount > 0 || $compCount > 0) {
                flash('Cannot delete "' . htmlspecialchars((string)$exName) . '" because it is currently assigned to ' . $tpeCount . ' active workout plan(s) or member log(s). Please remove or replace it in those plans first.', 'warning');
                redirect($exercisesReturnUrl);
            }

            // 3. Delete exercise safely with try/catch
            try {
                $stmt = $pdo->prepare('DELETE FROM exercises WHERE exercise_id = ?');
                $stmt->execute([$delId]);
                audit_log($user['user_id'], 'delete', 'exercise', (string) $delId);
                $deactivatedEq = ($user['role'] === 'platform_admin' && function_exists('reconcile_dynamic_home_equipment_integrity'))
                    ? reconcile_dynamic_home_equipment_integrity((int)$user['user_id'], $pdo)
                    : [];
                if (!empty($deactivatedEq)) {
                    flash('Exercise "' . htmlspecialchars((string)$exName) . '" deleted. ' . implode(', ', $deactivatedEq) . ' was deactivated from the Home Equipment checklist because no eligible global exercises remain.', 'warning');
                } else {
                    flash('Exercise "' . htmlspecialchars((string)$exName) . '" deleted successfully.');
                }
            } catch (Throwable $e) {
                error_log('Failed to delete exercise ' . $delId . ': ' . $e->getMessage());
                flash('Unable to delete exercise: related records depend on it.', 'danger');
            }
            redirect($exercisesReturnUrl);
        }
    }

    render_header('Exercises', $user);
    
    // Combined standard & existing taxonomy lists
    $standardMuscles = ['Chest', 'Biceps', 'Triceps', 'Forearms', 'Quadriceps', 'Hamstrings', 'Calves', 'Glutes', 'Lats', 'Middle Back', 'Lower Back', 'Traps', 'Neck', 'Abdominals', 'Abductors', 'Adductors'];
    $combinedMuscles = array_unique(array_merge($standardMuscles, array_filter($allMuscleGroups)));
    sort($combinedMuscles);

    $standardTypes = ['Strength', 'Cardio', 'Powerlifting', 'Olympic Lifting', 'Plyometrics', 'Stretching', 'Strongman'];
    $combinedTypes = array_unique(array_merge($standardTypes, array_filter($allCategories)));
    sort($combinedTypes);

    $q = trim((string) ($_GET['q'] ?? ''));
    $cat = trim((string) ($_GET['cat'] ?? ''));
    $muscle = trim((string) ($_GET['muscle'] ?? ''));
    $diff = trim((string) ($_GET['diff'] ?? ''));
    $equipFilter = trim((string) ($_GET['equipment'] ?? ''));
    $scope = ($user['role'] === 'platform_admin') ? 'global' : '';

    $csrfStr = csrf_field();

    $sql = 'SELECT e.*, g.name AS gym_name FROM exercises e LEFT JOIN gyms g ON e.gym_id = g.gym_id WHERE 1=1';
    $countSql = 'SELECT COUNT(*) FROM exercises e LEFT JOIN gyms g ON e.gym_id = g.gym_id WHERE 1=1';
    $params = [];
    
    if ($gymId) {
        $sql .= ' AND e.gym_id = ?';
        $countSql .= ' AND e.gym_id = ?';
        $params[] = $gymId;
    } elseif ($user['role'] === 'platform_admin') {
        $sql .= ' AND (e.gym_id = 0 OR e.gym_id IS NULL)';
        $countSql .= ' AND (e.gym_id = 0 OR e.gym_id IS NULL)';
    }
    
    if ($q !== '') {
        $sql .= ' AND (e.name LIKE ? OR e.equipment LIKE ?)';
        $countSql .= ' AND (e.name LIKE ? OR e.equipment LIKE ?)';
        $params[] = '%' . $q . '%';
        $params[] = '%' . $q . '%';
    }
    if ($equipFilter !== '') {
        $eqClean = strtolower(preg_replace('/\s+/', ' ', $equipFilter) ?? $equipFilter);
        $eqSing = (str_ends_with($eqClean, 's') && strlen($eqClean) > 3) ? substr($eqClean, 0, -1) : $eqClean;
        $sql .= ' AND (LOWER(COALESCE(e.equipment, "")) LIKE ? OR LOWER(COALESCE(e.equipment, "")) LIKE ?)';
        $countSql .= ' AND (LOWER(COALESCE(e.equipment, "")) LIKE ? OR LOWER(COALESCE(e.equipment, "")) LIKE ?)';
        $params[] = '%' . $eqClean . '%';
        $params[] = '%' . $eqSing . '%';
    }
    if ($cat !== '') {
        $sql .= ' AND LOWER(e.category) = LOWER(?)';
        $countSql .= ' AND LOWER(e.category) = LOWER(?)';
        $params[] = $cat;
    }
    if ($muscle !== '') {
        $sql .= ' AND LOWER(e.muscle_group) = LOWER(?)';
        $countSql .= ' AND LOWER(e.muscle_group) = LOWER(?)';
        $params[] = $muscle;
    }
    if ($diff !== '' && is_numeric($diff)) {
        $sql .= ' AND e.difficulty_level = ?';
        $countSql .= ' AND e.difficulty_level = ?';
        $params[] = (int) $diff;
    }
    
    $stmtCount = $pdo->prepare($countSql);
    $stmtCount->execute($params);
    $total = (int) $stmtCount->fetchColumn();
    
    $pageNum = max(1, (int)($_GET['p'] ?? 1));
    $limit = 12;
    $offset = ($pageNum - 1) * $limit;
    $totalPages = (int) ceil($total / $limit);

    $sql .= ' ORDER BY COALESCE(e.difficulty_level, 1) ASC, e.name ASC LIMIT ' . $limit . ' OFFSET ' . $offset;
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $exercises = $stmt->fetchAll();
    ?>

    <style>
        .ex-card { 
            background: var(--panel-soft); 
            border: 1px solid var(--line); 
            border-radius: 16px; 
            padding: 0; 
            transition: all 0.2s ease; 
            display: flex; 
            flex-direction: column; 
            position: relative; 
            overflow: hidden; 
            height: 100%; 
            box-sizing: border-box; 
        }
        .ex-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: var(--ex-accent, var(--lime));
            opacity: 0.85;
            z-index: 3;
            transition: opacity 0.2s ease;
        }
        .ex-card:hover { 
            border-color: color-mix(in srgb, var(--ex-accent, var(--lime)) 45%, var(--line)); 
            transform: translateY(-3px); 
            box-shadow: 0 12px 28px rgba(0,0,0,0.22); 
        }
        .ex-card:hover::before {
            opacity: 1;
        }
        .ex-card-thumb-wrap {
            position: relative;
            width: 100%;
            height: 152px;
            background: radial-gradient(circle at 50% 35%, color-mix(in srgb, var(--ex-accent, #38bdf8) 14%, #0b1320) 0%, #050a10 80%);
            overflow: hidden;
            flex-shrink: 0;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            border-bottom: 1px solid var(--line);
        }
        .ex-card-thumb {
            width: 100%;
            height: 100%;
            object-fit: contain;
            object-position: center;
            display: block;
            transition: transform 0.35s ease, opacity 0.2s ease;
            opacity: 0.94;
        }
        .ex-card:hover .ex-card-thumb {
            transform: scale(1.04);
            opacity: 1;
        }
        .ex-thumb-badge-group {
            position: absolute;
            top: 12px;
            left: 10px;
            right: 10px;
            display: flex;
            justify-content: space-between;
            gap: 6px;
            align-items: center;
            z-index: 2;
            pointer-events: none;
        }
        .ex-thumb-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 10.5px;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            padding: 4px 9px;
            border-radius: 999px;
            background: rgba(9, 13, 22, 0.78);
            backdrop-filter: blur(6px);
            color: #f8fafc;
            border: 1px solid color-mix(in srgb, var(--ex-accent, #94a3b8) 45%, rgba(255, 255, 255, 0.14));
            box-shadow: 0 2px 6px rgba(0,0,0,0.3);
        }
        .ex-thumb-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: var(--ex-accent, var(--lime));
            flex-shrink: 0;
        }
        .ex-diff-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 10.5px;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            padding: 4px 9px;
            border-radius: 999px;
            backdrop-filter: blur(6px);
            box-shadow: 0 2px 6px rgba(0,0,0,0.3);
        }
        .ex-diff-pill.is-beginner {
            background: rgba(16, 185, 129, 0.22);
            color: #6ee7b7;
            border: 1px solid rgba(16, 185, 129, 0.5);
        }
        .ex-diff-pill.is-intermediate {
            background: rgba(245, 158, 11, 0.22);
            color: #fcd34d;
            border: 1px solid rgba(245, 158, 11, 0.5);
        }
        .ex-diff-pill.is-expert {
            background: rgba(239, 68, 68, 0.24);
            color: #fca5a5;
            border: 1px solid rgba(239, 68, 68, 0.5);
        }
        .ex-thumb-pill-anim {
            position: absolute;
            bottom: 10px;
            right: 10px;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 11px;
            font-weight: 700;
            padding: 4px 9px;
            border-radius: 999px;
            background: rgba(163, 230, 53, 0.94);
            color: #0d1302;
            box-shadow: 0 2px 8px rgba(0,0,0,0.4);
            z-index: 2;
            text-decoration: none;
            transition: transform 0.15s ease, background 0.15s ease;
        }
        .ex-thumb-pill-anim:hover {
            background: #bef264;
            transform: scale(1.05);
            color: #000;
        }
        .ex-card-body {
            padding: 16px 18px 14px;
            display: flex;
            flex-direction: column;
            flex-grow: 1;
            gap: 10px;
        }
        .ex-card-head {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 10px;
        }
        .ex-card-title {
            margin: 0;
            font-size: 16.5px;
            font-weight: 700;
            color: var(--ink);
            line-height: 1.3;
            cursor: pointer;
        }
        .ex-card-title:hover {
            color: var(--ex-accent, var(--lime));
        }
        .ex-card-actions {
            display: flex;
            gap: 6px;
            flex-shrink: 0;
        }
        .ex-card-action-btn {
            width: 30px;
            height: 30px;
            padding: 0 !important;
            border-radius: 8px;
            background: var(--surface);
            border: 1px solid var(--line);
            color: var(--muted);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: all 0.15s ease;
        }
        .ex-card-action-btn:hover {
            color: var(--ink);
            border-color: var(--lime);
        }
        .ex-card-action-btn.is-del:hover {
            color: #ef4444;
            border-color: rgba(239, 68, 68, 0.45);
            background: rgba(239, 68, 68, 0.1);
        }
        .ex-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 280px), 1fr)); gap: 16px; align-items: stretch; }
        .ex-meta-group {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            align-items: center;
        }
        .ex-meta-tag {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 4px 9px;
            border-radius: 7px;
            background: var(--surface);
            border: 1px solid var(--line);
            font-size: 11.5px;
            line-height: 1.2;
            color: var(--ink);
            font-weight: 600;
        }
        .ex-meta-tag svg {
            color: var(--muted);
            flex-shrink: 0;
        }
        .ex-desc-clamp {
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
            line-height: 1.5;
            font-size: 13px;
            color: var(--muted);
            margin: 0;
            flex-grow: 1;
        }
        .ex-card-footer {
            padding: 11px 18px;
            border-top: 1px solid var(--line);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            background: color-mix(in srgb, var(--surface) 45%, transparent);
        }
        .ex-see-more-btn {
            background: transparent !important;
            border: none !important;
            color: var(--ink) !important;
            font-size: 12px !important;
            font-weight: 700 !important;
            cursor: pointer !important;
            padding: 0 !important;
            margin: 0 !important;
            display: inline-flex !important;
            align-items: center !important;
            gap: 5px !important;
            box-shadow: none !important;
            outline: none !important;
            min-height: auto !important;
            height: auto !important;
            border-radius: 0 !important;
            transition: color 0.15s ease, transform 0.15s ease !important;
        }
        .ex-see-more-btn:hover {
            color: var(--ex-accent, var(--lime)) !important;
        }
        .ex-see-more-btn svg {
            transition: transform 0.15s ease;
        }
        .ex-see-more-btn:hover svg {
            transform: translateX(3px);
        }
        .exercises-banner {
            background: var(--panel);
            border: 1px solid var(--line);
            border-radius: 12px;
            padding: 20px 24px;
            margin-bottom: 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
        }
        .exercises-banner-copy {
            min-width: 0;
        }
        .exercises-banner-action {
            flex: 0 0 auto;
        }
        .exercises-title {
            display: flex;
            align-items: center;
            gap: 11px;
            margin: 0;
            color: var(--ink);
            font-size: 22px;
            font-weight: 750;
            letter-spacing: -0.025em;
        }
        .exercises-banner-description {
            margin: 8px 0 0;
            color: var(--muted);
            font-size: 14px;
        }
        .exercises-new-button {
            min-height: 42px;
            padding: 9px 14px;
            border: 1px solid var(--lime-dark, #9fd21c);
            border-radius: 8px;
            background: var(--lime, #c7ff22);
            color: #080b0d;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: background 0.18s ease, border-color 0.18s ease;
        }
        .exercises-ninja-button {
            width: 42px;
            height: 42px;
            min-height: 42px;
            padding: 0;
            border: 1px solid rgba(56, 189, 248, 0.4);
            border-radius: 10px;
            background: rgba(56, 189, 248, 0.12);
            color: #0284c7;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            position: relative;
            flex-shrink: 0;
            transition: all 0.18s ease;
        }
        .exercises-ninja-button:hover {
            background: rgba(56, 189, 248, 0.22);
            border-color: #38bdf8;
            color: #0369a1;
            box-shadow: 0 4px 12px rgba(56, 189, 248, 0.22);
            transform: translateY(-1px);
        }
        .exercises-req-button {
            width: 42px;
            height: 42px;
            min-height: 42px;
            padding: 0;
            border: 1px solid color-mix(in srgb, var(--lime) 40%, transparent);
            border-radius: 10px;
            background: color-mix(in srgb, var(--lime) 10%, transparent);
            color: var(--lime);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            position: relative;
            flex-shrink: 0;
            transition: all 0.18s ease;
        }
        .exercises-req-button:hover {
            border-color: var(--lime);
            background: color-mix(in srgb, var(--lime) 18%, transparent);
            box-shadow: 0 4px 12px color-mix(in srgb, var(--lime) 20%, transparent);
            transform: translateY(-1px);
        }
        .exercises-req-badge {
            position: absolute;
            top: -6px;
            right: -6px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 19px;
            height: 19px;
            padding: 0 5px;
            border-radius: 999px;
            font-size: 10.5px;
            font-weight: 800;
            line-height: 1;
            box-sizing: border-box;
            box-shadow: 0 2px 6px rgba(15, 23, 42, 0.18);
        }
        .exercises-req-badge.has-pending {
            background: #f59e0b;
            color: #ffffff;
            border: 2px solid var(--panel, #ffffff);
        }
        .exercises-req-badge.is-zero {
            background: var(--lime);
            color: var(--lime-btn-text, #ffffff);
            border: 2px solid var(--panel, #ffffff);
        }
        .heq-act-cell {
            display: inline-flex;
            align-items: center;
            justify-content: flex-end;
            gap: 6px;
        }
        .heq-primary-btn {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 5px 11px;
            font-size: 11.5px;
            font-weight: 700;
            line-height: 1.2;
            min-height: 30px;
            height: auto;
            border-radius: 8px;
            white-space: nowrap;
            cursor: pointer;
            transition: background 0.15s ease, border-color 0.15s ease;
        }
        .heq-primary-btn.is-add-ex {
            border: 1px solid rgba(56, 189, 248, 0.45);
            background: rgba(56, 189, 248, 0.12);
            color: #0284c7;
        }
        .heq-primary-btn.is-add-ex:hover {
            background: rgba(56, 189, 248, 0.2);
            border-color: #38bdf8;
        }
        .heq-primary-btn.is-activate {
            border: 1px solid color-mix(in srgb, var(--lime) 45%, transparent);
            background: color-mix(in srgb, var(--lime) 14%, transparent);
            color: var(--lime);
        }
        .heq-primary-btn.is-activate:hover {
            background: color-mix(in srgb, var(--lime) 22%, transparent);
            border-color: var(--lime);
        }
        .heq-kebab-btn {
            width: 30px;
            height: 30px;
            min-height: 30px;
            padding: 0;
            border-radius: 8px;
            border: 1px solid var(--line);
            background: var(--panel);
            color: var(--muted);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            flex-shrink: 0;
            transition: border-color 0.15s ease, color 0.15s ease, background 0.15s ease;
        }
        .heq-kebab-btn:hover,
        .heq-kebab-btn[aria-expanded="true"] {
            color: var(--ink);
            border-color: var(--ink);
            background: var(--panel-soft);
        }
        .heq-kebab-menu {
            position: fixed;
            z-index: 100020;
            min-width: 175px;
            padding: 5px;
            border-radius: 10px;
            border: 1px solid var(--line);
            background: var(--panel);
            box-shadow: 0 12px 28px rgba(15, 23, 42, 0.18);
            display: none;
            flex-direction: column;
            gap: 2px;
        }
        .heq-kebab-menu.is-open {
            display: flex;
        }
        .heq-kebab-item {
            width: 100%;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding: 7px 10px;
            min-height: 0;
            height: auto;
            border: none;
            border-radius: 7px;
            background: transparent;
            color: var(--ink);
            font-size: 12px;
            font-weight: 600;
            text-align: left;
            cursor: pointer;
            transition: background 0.12s ease;
        }
        .heq-kebab-item:hover:not(:disabled) {
            background: var(--panel-soft);
        }
        .heq-kebab-item.is-danger {
            color: #ef4444;
        }
        .heq-kebab-item.is-danger:hover:not(:disabled) {
            background: rgba(239, 68, 68, 0.1);
        }
        .heq-kebab-item:disabled {
            opacity: 0.45;
            cursor: not-allowed;
        }
        .heq-kebab-hint {
            font-size: 10px;
            font-weight: 600;
            color: var(--muted);
        }
        #exSaveAndAddBtn {
            flex: 1 1 180px;
            background: color-mix(in srgb, var(--lime) 12%, var(--panel-soft));
            border: 1.5px solid color-mix(in srgb, var(--lime) 52%, var(--line));
            color: var(--ink);
            font-weight: 700;
            transition: background 0.15s ease, border-color 0.15s ease;
        }
        #exSaveAndAddBtn:hover {
            background: color-mix(in srgb, var(--lime) 20%, var(--panel-soft));
            border-color: var(--lime);
        }
        .ninja-modal-dialog {
            max-width: 900px;
            width: 95vw;
            max-height: 90vh;
            border-radius: 16px;
            background: var(--panel);
            border: 1px solid var(--line);
            color: var(--ink);
            padding: 0;
            overflow: hidden;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35);
        }
        .ninja-modal-dialog[open] {
            display: flex;
            flex-direction: column;
        }
        .ninja-modal-dialog::backdrop {
            background: rgba(15, 23, 42, 0.65);
            backdrop-filter: blur(4px);
        }
        .ninja-modal-header {
            padding: 18px 22px;
            border-bottom: 1px solid var(--line);
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 14px;
            background: var(--panel);
            flex-shrink: 0;
        }
        .ninja-header-icon {
            width: 40px;
            height: 40px;
            border-radius: 11px;
            background: linear-gradient(135deg, rgba(56, 189, 248, 0.16), rgba(99, 102, 241, 0.16));
            border: 1px solid rgba(56, 189, 248, 0.28);
            color: #0ea5e9;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .ninja-header-badge {
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            padding: 2px 7px;
            border-radius: 999px;
            background: rgba(56, 189, 248, 0.12);
            color: #0284c7;
            border: 1px solid rgba(56, 189, 248, 0.25);
        }
        .ninja-close-btn {
            background: var(--surface);
            border: 1px solid var(--line);
            color: var(--ink);
            cursor: pointer;
            width: 36px;
            height: 36px;
            padding: 0 !important;
            border-radius: 9px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: all 0.15s ease;
            flex-shrink: 0;
        }
        .ninja-close-btn svg {
            width: 18px;
            height: 18px;
            flex-shrink: 0;
            display: block;
        }
        .ninja-close-btn:hover {
            background: var(--bg);
            border-color: var(--lime);
            color: var(--ink);
        }
        .ninja-done-btn {
            height: 36px;
            padding: 0 20px !important;
            border-radius: 8px;
            border: 1px solid var(--line);
            background: var(--surface);
            color: var(--ink);
            font-size: 13px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .ninja-done-btn:hover {
            background: var(--bg);
            border-color: var(--lime);
        }
        .ninja-search-panel {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 12px;
            padding: 14px 16px;
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        .ninja-scope-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            padding-bottom: 12px;
            border-bottom: 1px solid var(--line);
        }
        .ninja-scope-label {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            font-size: 12.5px;
            font-weight: 600;
            color: var(--muted);
            white-space: nowrap;
        }
        .ninja-scope-select {
            flex: 1;
            min-width: 240px;
            max-width: 420px;
            height: 36px;
            padding: 0 12px;
            font-size: 13px;
            line-height: normal;
            border-radius: 8px;
            border: 1px solid var(--line);
            background: var(--bg);
            color: var(--ink);
        }
        .ninja-search-grid {
            display: grid;
            grid-template-columns: 2fr 1.05fr 1.05fr 0.95fr auto;
            gap: 10px;
            align-items: end;
        }
        .ninja-field-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--muted);
            margin-bottom: 5px;
            display: block;
        }
        .ninja-input-wrap {
            position: relative;
            display: flex;
            align-items: center;
        }
        .ninja-input-icon {
            position: absolute;
            left: 11px;
            color: var(--muted);
            pointer-events: none;
        }
        .ninja-field-control {
            width: 100%;
            height: 38px;
            padding: 0 12px;
            font-size: 13px;
            line-height: normal;
            border-radius: 8px;
            border: 1px solid var(--line);
            background: var(--bg);
            color: var(--ink);
            box-sizing: border-box;
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }
        .ninja-field-control.has-icon {
            padding-left: 34px;
        }
        .ninja-field-control:focus,
        .ninja-scope-select:focus {
            outline: none;
            border-color: var(--lime);
            box-shadow: 0 0 0 2px color-mix(in srgb, var(--lime) 20%, transparent);
        }
        .ninja-search-submit {
            height: 38px;
            padding: 0 18px;
            border-radius: 8px;
            border: none;
            background: var(--lime);
            color: var(--bg);
            font-size: 13px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            cursor: pointer;
            white-space: nowrap;
            transition: filter 0.15s ease, transform 0.1s ease;
        }
        .ninja-search-submit:hover {
            filter: brightness(1.06);
        }
        .ninja-search-submit:active {
            transform: scale(0.98);
        }
        .ninja-popular-row {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
            align-items: center;
            padding-top: 2px;
        }
        .ninja-chip {
            background: var(--bg);
            border: 1px solid var(--line);
            color: var(--muted);
            border-radius: 999px;
            padding: 4px 11px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.15s ease;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .ninja-chip:hover {
            border-color: var(--lime);
            color: var(--ink);
            background: color-mix(in srgb, var(--lime) 10%, var(--bg));
        }
        .ninja-empty-card {
            text-align: center;
            padding: 42px 24px;
            border-radius: 12px;
            background: var(--surface);
            border: 1px dashed var(--line);
            color: var(--muted);
        }
        .ninja-empty-icon {
            width: 52px;
            height: 52px;
            border-radius: 14px;
            background: rgba(56, 189, 248, 0.1);
            border: 1px solid rgba(56, 189, 248, 0.2);
            color: #0ea5e9;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 14px;
        }
        .ninja-empty-meta {
            margin-top: 14px;
            display: inline-flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 8px;
            font-size: 11.5px;
            color: var(--muted);
        }
        .ninja-empty-tag {
            padding: 3px 9px;
            border-radius: 999px;
            background: var(--bg);
            border: 1px solid var(--line);
            font-weight: 500;
        }
        @media (max-width: 760px) {
            .ninja-search-grid {
                grid-template-columns: 1fr 1fr;
            }
            .ninja-search-grid > div:first-child,
            .ninja-search-grid > div:last-child {
                grid-column: span 2;
            }
            .ninja-search-submit {
                width: 100%;
            }
        }
        .ninja-card {
            background: var(--panel-soft);
            border: 1px solid var(--line);
            border-radius: 12px;
            padding: 16px;
            transition: all 0.18s ease;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 10px;
            height: 100%;
            box-sizing: border-box;
        }
        .ninja-card:hover {
            border-color: rgba(255, 255, 255, 0.18);
            background: color-mix(in srgb, var(--panel-soft) 85%, var(--surface));
        }
        .ninja-card.already-imported {
            opacity: 0.75;
            border-style: dashed;
        }

        .exercises-new-button:hover {
            background: var(--lime-dark, #9fd21c);
            border-color: var(--lime-dark, #9fd21c);
        }
        .exercises-filter-form {
            display: grid;
            grid-template-columns: 2fr 1.05fr 1.05fr 0.95fr auto;
            gap: 12px;
            align-items: end;
            margin-bottom: 22px;
            padding: 14px 16px;
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 12px;
            position: relative;
            z-index: 50;
        }
        .exercises-filter-group {
            display: flex;
            flex-direction: column;
            gap: 5px;
            min-width: 0;
        }
        .exercises-filter-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--muted);
        }
        .exercises-search-field {
            position: relative;
            display: flex;
            align-items: center;
        }
        .exercises-search-icon {
            position: absolute;
            left: 11px;
            color: var(--muted);
            pointer-events: none;
        }
        .exercises-filter-control {
            width: 100%;
            height: 38px;
            padding: 0 12px;
            font-size: 13px;
            line-height: normal;
            border-radius: 8px;
            border: 1px solid var(--line);
            background: var(--bg);
            color: var(--ink);
            box-sizing: border-box;
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }
        .exercises-filter-control.has-icon {
            padding-left: 34px;
        }
        .exercises-filter-control:focus {
            outline: none;
            border-color: var(--lime);
            box-shadow: 0 0 0 2px color-mix(in srgb, var(--lime) 20%, transparent);
        }
        .exercises-filter-actions {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .exercises-filter-button {
            height: 38px;
            padding: 0 16px;
            border-radius: 8px;
            background: var(--lime);
            color: var(--bg);
            border: none;
            font-size: 13px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            cursor: pointer;
            white-space: nowrap;
            transition: filter 0.15s ease, transform 0.1s ease;
        }
        .exercises-filter-button:hover {
            filter: brightness(1.06);
        }
        .exercises-filter-button:active {
            transform: scale(0.98);
        }
        .exercises-clear-button {
            height: 38px;
            padding: 0 14px;
            border-radius: 8px;
            background: var(--bg);
            border: 1px solid var(--line);
            color: var(--muted);
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            white-space: nowrap;
            box-sizing: border-box;
            transition: all 0.15s ease;
        }
        .exercises-clear-button:hover {
            color: var(--ink);
            border-color: var(--lime);
        }
        .exercises-category-dropdown {
            position: relative;
            z-index: 55;
        }
        @media (max-width: 900px) {
            .exercises-filter-form {
                grid-template-columns: 1fr 1fr;
            }
            .exercises-filter-group.is-search,
            .exercises-filter-actions {
                grid-column: span 2;
            }
            .exercises-filter-actions .exercises-filter-button,
            .exercises-filter-actions .exercises-clear-button {
                flex: 1;
            }
        }
        .ex-modal-textarea {
            font-size: 13px !important;
            line-height: 1.55 !important;
            padding: 10px 12px !important;
            min-height: 104px;
            max-height: 240px;
            resize: vertical;
            overflow-y: auto !important;
            scrollbar-width: thin;
            scrollbar-color: rgba(100, 116, 139, 0.55) transparent;
        }
        .ex-modal-textarea::-webkit-scrollbar {
            width: 7px;
        }
        .ex-modal-textarea::-webkit-scrollbar-track {
            background: transparent;
            margin: 4px 0;
        }
        .ex-modal-textarea::-webkit-scrollbar-thumb {
            background: rgba(100, 116, 139, 0.5);
            border-radius: 999px;
        }
        .ex-modal-textarea::-webkit-scrollbar-thumb:hover {
            background: rgba(100, 116, 139, 0.78);
        }
        @media (max-width: 768px) {
            .ex-modal-row-3 { grid-template-columns: 1fr !important; }
            .exercises-banner {
                align-items: stretch;
                padding: 16px 14px;
                gap: 14px;
            }
            .exercises-title {
                gap: 9px;
                font-size: 20px;
            }
            .exercises-banner-description {
                margin-top: 7px;
                font-size: 13px;
            }
            .exercises-banner-action {
                width: 100%;
                display: flex;
                flex-direction: row !important;
                align-items: center !important;
                flex-wrap: nowrap !important;
                gap: 10px;
            }
            .exercises-req-button,
            .exercises-ninja-button {
                flex-shrink: 0 !important;
            }
            .exercises-new-button {
                flex: 1 1 auto !important;
                justify-content: center !important;
            }
            .exercises-filter-form {
                grid-template-columns: 1fr 1fr !important;
                padding: 12px !important;
                gap: 10px !important;
            }
            .exercises-filter-group.is-search,
            .exercises-filter-group.is-diff,
            .exercises-filter-actions {
                grid-column: span 2 !important;
            }
            .ninja-search-grid {
                grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) !important;
                gap: 10px !important;
            }
            .ninja-search-grid > div {
                min-width: 0 !important;
            }
            .ninja-search-grid > div:first-child,
            .ninja-search-grid > div:nth-child(4),
            .ninja-search-grid > div:last-child {
                grid-column: 1 / -1 !important;
            }
            .ninja-search-grid select,
            .ninja-search-grid input {
                width: 100% !important;
                min-width: 0 !important;
                box-sizing: border-box !important;
            }
            .ninja-search-grid button {
                width: 100% !important;
                justify-content: center !important;
            }
            #ninjaModal .ninja-modal-header {
                padding: 14px 16px !important;
                align-items: flex-start !important;
            }
        }
        @media (max-width: 640px) {
            #homeEquipRequestsModal {
                width: calc(100vw - 20px) !important;
                max-width: calc(100vw - 20px) !important;
                max-height: 90vh !important;
                border-radius: 16px !important;
            }
            #homeEquipRequestsModal .ninja-modal-header {
                padding: 14px 16px !important;
                align-items: flex-start !important;
            }
            #homeEquipRequestsModal .heq-modal-body {
                padding: 14px 16px 18px !important;
            }
            #homeEquipRequestsModal .heq-toolbar {
                display: grid !important;
                grid-template-columns: 1fr 1fr !important;
                gap: 8px !important;
            }
            #homeEquipRequestsModal .heq-search-wrap {
                grid-column: 1 / -1 !important;
                width: 100% !important;
                min-width: 0 !important;
            }
            #homeEquipRequestsModal #heqStatusFilter,
            #homeEquipRequestsModal #heqReadinessFilter {
                width: 100% !important;
                min-width: 0 !important;
            }
            #heqRequestsTable,
            #heqRequestsTable tbody {
                display: block !important;
                width: 100% !important;
            }
            #heqRequestsTable thead {
                display: none !important;
            }
            #heqRequestsTable tr.heq-req-row {
                display: block !important;
                padding: 12px !important;
                margin-bottom: 10px !important;
                border: 1px solid var(--line) !important;
                border-radius: 12px !important;
                background: color-mix(in srgb, var(--panel-soft, var(--panel)) 65%, transparent) !important;
            }
            #heqRequestsTable tr.heq-req-row td {
                display: flex !important;
                align-items: center !important;
                justify-content: space-between !important;
                gap: 10px !important;
                padding: 5px 0 !important;
                text-align: right !important;
                white-space: normal !important;
            }
            #heqRequestsTable tr.heq-req-row td::before {
                content: attr(data-label);
                font-size: 11px;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.04em;
                color: var(--muted);
                text-align: left;
                flex-shrink: 0;
            }
            #heqRequestsTable tr.heq-req-row td.heq-td-name {
                font-size: 14px !important;
                padding-top: 0 !important;
                padding-bottom: 8px !important;
                margin-bottom: 4px !important;
                border-bottom: 1px solid var(--line);
                justify-content: flex-start !important;
                text-align: left !important;
            }
            #heqRequestsTable tr.heq-req-row td.heq-td-name::before {
                display: none !important;
            }
            #heqRequestsTable tr.heq-req-row td.heq-td-actions {
                margin-top: 8px !important;
                padding-top: 10px !important;
                padding-bottom: 0 !important;
                border-top: 1px solid var(--line);
                justify-content: flex-end !important;
            }
            #heqRequestsTable tr.heq-req-row td.heq-td-actions::before {
                display: none !important;
            }
            #heqRequestsTable tr.heq-req-row td.heq-td-actions .heq-act-cell {
                width: 100% !important;
                justify-content: space-between !important;
            }
            #heqRequestsTable tr.heq-req-row td.heq-td-actions .heq-primary-btn,
            #heqRequestsTable tr.heq-req-row td.heq-td-actions form {
                flex: 1 1 auto !important;
            }
            #heqRequestsTable tr.heq-req-row td.heq-td-actions form .heq-primary-btn {
                width: 100% !important;
            }
            #heqRequestsTable tr.heq-req-row td .heq-readiness-cell {
                align-items: flex-end !important;
            }
            #heqPaginationBar {
                flex-direction: column !important;
                align-items: stretch !important;
                gap: 8px !important;
            }
            #heqPaginationBar > div {
                width: 100% !important;
                justify-content: space-between !important;
            }
        }
    </style>

    <?php
    $showHomeEquipRequests = ($user['role'] === 'platform_admin' && function_exists('ensure_home_equipment_requests_table') && ensure_home_equipment_requests_table($pdo));
    $equipReqRows = [];
    $pendingReqTotal = 0;
    if ($showHomeEquipRequests) {
        try {
            // Continuously enforce catalog readiness (reverts any previously-added equipment with 0 eligible exercises)
            if (function_exists('reconcile_dynamic_home_equipment_integrity')) {
                reconcile_dynamic_home_equipment_integrity((int) $user['user_id'], $pdo);
            }
            $equipReqRows = $pdo->query("
                SELECT normalized_name,
                       MAX(requested_name) AS display_name,
                       COUNT(DISTINCT user_id) AS member_count,
                       SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_count,
                       MAX(status) AS latest_status,
                       MAX(created_at) AS last_requested_at
                FROM home_equipment_requests
                GROUP BY normalized_name
                ORDER BY pending_count DESC, member_count DESC, last_requested_at DESC
                LIMIT 200
            ")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($equipReqRows as $er) {
                if ((int)($er['pending_count'] ?? 0) > 0) {
                    $pendingReqTotal++;
                }
            }
        } catch (Throwable) {}
    }
    // Latest global exercise safety/contraindication/reference templates per equipment (for Save & Add Another and + Add Exercise)
    $heqEquipmentTemplates = [];
    if ($showHomeEquipRequests) {
        try {
            $tplRows = $pdo->query("
                SELECT name, equipment, safety_notes, contraindications, reference_source, requires_equipment_familiarization
                FROM exercises
                WHERE gym_id = 0
                  AND equipment IS NOT NULL AND TRIM(equipment) != ''
                  AND (
                      (safety_notes IS NOT NULL AND TRIM(safety_notes) != '')
                      OR (contraindications IS NOT NULL AND TRIM(contraindications) != '')
                      OR (reference_source IS NOT NULL AND TRIM(reference_source) != '')
                  )
                ORDER BY exercise_id DESC
            ")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($tplRows as $tr) {
                $eqRaw = trim((string) ($tr['equipment'] ?? ''));
                if ($eqRaw === '') {
                    continue;
                }
                $tplPayload = [
                    'source_name'       => (string) ($tr['name'] ?? ''),
                    'safety_notes'      => (string) ($tr['safety_notes'] ?? ''),
                    'contraindications' => (string) ($tr['contraindications'] ?? ''),
                    'reference_source'  => (string) ($tr['reference_source'] ?? ''),
                    'requires_fam'      => (int) ($tr['requires_equipment_familiarization'] ?? 0),
                ];
                $exactKey = strtolower(preg_replace('/\s+/', ' ', $eqRaw) ?? $eqRaw);
                if (!isset($heqEquipmentTemplates[$exactKey])) {
                    $heqEquipmentTemplates[$exactKey] = $tplPayload;
                }
                if (function_exists('canonicalize_home_equipment_key')) {
                    $canonWhole = canonicalize_home_equipment_key($eqRaw);
                    if ($canonWhole !== '' && !isset($heqEquipmentTemplates[$canonWhole])) {
                        $heqEquipmentTemplates[$canonWhole] = $tplPayload;
                    }
                    foreach (preg_split('/\s*(?:,|\/|\+|&)\s*/', $eqRaw) ?: [] as $tok) {
                        $tokCanon = canonicalize_home_equipment_key($tok);
                        if ($tokCanon !== '' && !isset($heqEquipmentTemplates[$tokCanon])) {
                            $heqEquipmentTemplates[$tokCanon] = $tplPayload;
                        }
                    }
                }
            }
        } catch (Throwable) {}
    }
    ?>

    <div>
        <div class="exercises-banner animate-fade-in">
            <div class="exercises-banner-copy">
                <h1 class="exercises-title">
                    Exercises Database
                </h1>
                <p class="exercises-banner-description">
                    <?= $gymId ? 'Manage your gym\'s custom and API-imported exercises used in workout plans.' : 'Manage the global library of exercises used for workout templates.' ?>
                </p>
            </div>
            <div class="exercises-banner-action" style="display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
                <?php if ($showHomeEquipRequests): ?>
                <button type="button" class="exercises-req-button" onclick="openHomeEquipRequestsModal()" title="Member Home Equipment Requests (<?= $pendingReqTotal > 0 ? ($pendingReqTotal . ' pending') : 'All caught up' ?>)" aria-label="Member Home Equipment Requests">
                    <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/></svg>
                    <span class="exercises-req-badge <?= $pendingReqTotal > 0 ? 'has-pending' : 'is-zero' ?>"><?= $pendingReqTotal ?></span>
                </button>
                <?php endif; ?>
                <button type="button" class="exercises-ninja-button" onclick="openNinjaModal()" title="Import from API Ninjas" aria-label="Import from API Ninjas">
                    <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                </button>
                <button type="button" class="exercises-new-button" onclick="openNewExerciseModal()">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    New Exercise
                </button>
            </div>
        </div>

        <?php if ($showHomeEquipRequests): ?>
        <dialog id="homeEquipRequestsModal" class="ninja-modal-dialog" style="max-width: 960px;">
            <div class="ninja-modal-header" style="display:flex; justify-content:space-between; align-items:center; gap:12px; padding:18px 22px; border-bottom:1px solid var(--line);">
                <div style="display:flex; align-items:center; gap:10px; min-width:0; flex-wrap:wrap;">
                    <div style="display:inline-flex; align-items:center; gap:8px; min-width:0;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--lime)" stroke-width="2.2" style="flex-shrink:0;"><path d="M6.5 6.5h11"/><path d="M6.5 17.5h11"/><path d="M3 10v4"/><path d="M21 10v4"/><path d="M6 8v8"/><path d="M18 8v8"/></svg>
                        <h2 style="margin:0; font-size:16.5px; font-weight:800; color:var(--ink); line-height:1.25;">Member Home Equipment Requests</h2>
                    </div>
                    <span style="font-size: 11.5px; font-weight: 700; padding: 3px 10px; border-radius: 999px; white-space:nowrap; <?= $pendingReqTotal > 0 ? 'background: rgba(245, 158, 11, 0.14); color: #d97706; border: 1px solid rgba(245, 158, 11, 0.35);' : 'background: color-mix(in srgb, var(--lime) 12%, transparent); color: var(--lime); border: 1px solid color-mix(in srgb, var(--lime) 32%, transparent);' ?>">
                        <?= $pendingReqTotal > 0 ? ($pendingReqTotal . ' pending') : 'All caught up' ?>
                    </span>
                </div>
                <button type="button" onclick="closeHomeEquipRequestsModal()" aria-label="Close modal" style="background:transparent; border:none; color:var(--muted); cursor:pointer; font-size:22px; line-height:1; padding:4px 8px; border-radius:8px; flex-shrink:0;">&times;</button>
            </div>
            <div class="heq-modal-body" style="padding: 16px 22px 22px; overflow-y: auto;">
                <?php if (empty($equipReqRows)): ?>
                    <p style="margin: 0; font-size: 13px; color: var(--muted);">No unsupported home equipment requests logged by members yet.</p>
                <?php else: ?>
                    <p style="margin: 0 0 12px 0; font-size: 12.5px; color: var(--muted); line-height: 1.5;">
                        At least <strong>1 eligible global home exercise</strong> (with instructions, safety notes, and reference source) is required before activating equipment via <strong>Mark Added</strong>. Activating adds it to the member checklist and notifies requesting members.
                    </p>
                    <div class="heq-toolbar" style="display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-bottom:12px;">
                        <div class="heq-search-wrap" style="position:relative; flex:1 1 220px; min-width:180px;">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--muted)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="position:absolute; left:10px; top:50%; transform:translateY(-50%); pointer-events:none;"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                            <input type="search" id="heqSearchInput" class="form-control" placeholder="Search requested equipment..." autocomplete="off" style="padding-left:32px; height:36px; font-size:12.5px; margin:0;">
                        </div>
                        <select id="heqStatusFilter" class="form-control" aria-label="Filter by status" style="width:auto; min-width:142px; height:36px; font-size:12.5px; margin:0;">
                            <option value="all">All Statuses</option>
                            <option value="pending">Pending</option>
                            <option value="reviewed">Reviewed</option>
                            <option value="added">Added / Normalized</option>
                            <option value="declined">Declined</option>
                        </select>
                        <select id="heqReadinessFilter" class="form-control" aria-label="Filter by readiness" style="width:auto; min-width:152px; height:36px; font-size:12.5px; margin:0;">
                            <option value="all">All Readiness</option>
                            <option value="blocked">Needs Exercise (0)</option>
                            <option value="limited">Limited (1–2)</option>
                            <option value="ready">Ready (3+)</option>
                            <option value="core_alias">Core Alias</option>
                        </select>
                    </div>
                    <div style="overflow-x: auto;">
                        <table id="heqRequestsTable" style="width: 100%; border-collapse: collapse; font-size: 12.5px;">
                            <thead>
                                <tr style="text-align: left; color: var(--muted); border-bottom: 1px solid var(--line);">
                                    <th style="padding: 8px;">Requested Equipment</th>
                                    <th style="padding: 8px;">Demand</th>
                                    <th style="padding: 8px;">Catalog Readiness</th>
                                    <th style="padding: 8px;">Status</th>
                                    <th style="padding: 8px;">Last Requested</th>
                                    <th style="padding: 8px; text-align: right;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($equipReqRows as $req):
                                    $st = ((int)$req['pending_count'] > 0) ? 'pending' : (string)$req['latest_status'];
                                    $isAlreadyAdded = ($st === 'added');
                                    $eqKey = function_exists('canonicalize_home_equipment_key')
                                        ? canonicalize_home_equipment_key((string)$req['display_name'])
                                        : strtolower(str_replace(' ', '_', (string)$req['display_name']));
                                    $stBadge = match ($st) {
                                        'added' => 'background: color-mix(in srgb, var(--lime) 14%, transparent); color: var(--lime); border: 1px solid color-mix(in srgb, var(--lime) 35%, transparent);',
                                        'reviewed' => 'background: rgba(56,189,248,0.14); color: #0284c7; border: 1px solid rgba(56,189,248,0.32);',
                                        'declined' => 'background: rgba(239,68,68,0.12); color: #ef4444; border: 1px solid rgba(239,68,68,0.3);',
                                        default => 'background: rgba(245,158,11,0.14); color: #d97706; border: 1px solid rgba(245,158,11,0.35);',
                                    };
                                    $readiness = function_exists('get_home_equipment_readiness')
                                        ? get_home_equipment_readiness((string)$req['display_name'], $pdo)
                                        : ['eligible_count' => 0, 'incomplete_count' => 0, 'status' => 'blocked', 'is_core_supported' => false, 'display_name' => (string)$req['display_name']];
                                    $eligCount = (int)($readiness['eligible_count'] ?? 0);
                                    $incCount = (int)($readiness['incomplete_count'] ?? 0);
                                    $isCoreAlias = !empty($readiness['is_core_supported']);
                                    $canonicalLabel = (string)($readiness['display_name'] ?? $req['display_name']);
                                    $canActivate = ($eligCount >= 1);
                                    $readinessBadgeStyle = match (true) {
                                        $isCoreAlias => 'background: color-mix(in srgb, var(--lime) 14%, transparent); color: var(--lime); border: 1px solid color-mix(in srgb, var(--lime) 35%, transparent);',
                                        ($readiness['status'] ?? 'blocked') === 'ready' => 'background: color-mix(in srgb, var(--lime) 14%, transparent); color: var(--lime); border: 1px solid color-mix(in srgb, var(--lime) 35%, transparent);',
                                        ($readiness['status'] ?? 'blocked') === 'limited' => 'background: rgba(245,158,11,0.14); color: #d97706; border: 1px solid rgba(245,158,11,0.35);',
                                        default => 'background: rgba(239,68,68,0.10); color: #ef4444; border: 1px solid rgba(239,68,68,0.28);',
                                    };
                                    $readinessLabel = $isCoreAlias
                                        ? ('Core Alias → ' . $canonicalLabel . ' (' . $eligCount . ' eligible)')
                                        : match ($readiness['status'] ?? 'blocked') {
                                            'ready' => $eligCount . ' eligible • Ready',
                                            'limited' => $eligCount . ' eligible • Limited',
                                            default => '0 eligible • Needs Exercise',
                                        };
                                    $incReasons = is_array($readiness['incomplete_reasons'] ?? null) ? $readiness['incomplete_reasons'] : [];
                                    $incReasonText = !empty($incReasons) ? implode(', ', array_slice($incReasons, 0, 2)) : 'needs safety/ref';
                                    $blockedTitle = $incCount > 0
                                        ? "Blocked: {$incCount} matching exercise(s) incomplete (" . (!empty($incReasons) ? implode('; ', $incReasons) : 'needs instructions, safety notes, or reference source') . ")."
                                        : 'Blocked: Add at least 1 eligible global home exercise for this equipment first.';
                                    $viewEquipTarget = $isCoreAlias ? $canonicalLabel : (string)$req['display_name'];
                                    $viewEquipUrl = 'index.php?page=exercises&equipment=' . rawurlencode($viewEquipTarget);
                                    $totalMatchedEx = $eligCount + $incCount;
                                ?>
                                    <tr class="heq-req-row"
                                        data-heq-name="<?= h(strtolower($req['display_name'] . ' ' . $canonicalLabel)) ?>"
                                        data-heq-status="<?= h($st) ?>"
                                        data-heq-readiness="<?= h($isCoreAlias ? 'core_alias' : ($readiness['status'] ?? 'blocked')) ?>"
                                        style="border-bottom: 1px solid var(--line, rgba(148,163,184,0.12));">
                                        <td class="heq-td-name" data-label="Equipment" style="padding: 9px 8px; font-weight: 700; color: var(--ink);"><?= h($req['display_name']) ?></td>
                                        <td data-label="Demand" style="padding: 9px 8px; color: var(--ink); white-space: nowrap;"><?= (int)$req['member_count'] ?> member<?= (int)$req['member_count'] === 1 ? '' : 's' ?></td>
                                        <td data-label="Readiness" style="padding: 9px 8px;">
                                            <div class="heq-readiness-cell" style="display:flex; flex-direction:column; align-items:flex-start; gap:2px;">
                                            <?php if ($totalMatchedEx > 0): ?>
                                                <a href="<?= h($viewEquipUrl) ?>" style="display:inline-flex; align-items:center; gap:4px; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 999px; white-space:nowrap; text-decoration:none; cursor:pointer; <?= $readinessBadgeStyle ?>" title="Click to view <?= $totalMatchedEx ?> exercise(s) for <?= h($viewEquipTarget) ?>">
                                                    <span><?= h($readinessLabel) ?></span>
                                                    <span aria-hidden="true" style="font-size:10px; opacity:0.8;">&nearr;</span>
                                                </a>
                                            <?php else: ?>
                                                <span style="display:inline-flex; align-items:center; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 999px; white-space:nowrap; <?= $readinessBadgeStyle ?>" title="<?= h($blockedTitle) ?>">
                                                    <?= h($readinessLabel) ?>
                                                </span>
                                            <?php endif; ?>
                                            <?php if ($incCount > 0 && !$canActivate): ?>
                                                <div style="font-size: 10.5px; color: var(--muted); margin-top: 3px;"><?= $incCount ?> incomplete (<?= h($incReasonText) ?>)</div>
                                            <?php endif; ?>
                                            </div>
                                        </td>
                                        <td data-label="Status" style="padding: 9px 8px;"><span style="font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 999px; <?= $stBadge ?>"><?= h($isCoreAlias && $isAlreadyAdded ? 'Normalized' : ucfirst($st)) ?></span></td>
                                        <td data-label="Requested" style="padding: 9px 8px; color: var(--muted); white-space: nowrap;"><?= h(date('M j, Y', strtotime((string)$req['last_requested_at']))) ?></td>
                                        <td class="heq-td-actions" data-label="Actions" style="padding: 9px 8px; text-align: right; white-space: nowrap;">
                                            <div class="heq-act-cell">
                                                <?php if ($isCoreAlias && !$isAlreadyAdded): ?>
                                                    <form method="post" action="index.php?page=exercises" style="margin: 0;">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="update_home_equipment_request">
                                                        <input type="hidden" name="normalized_name" value="<?= h($req['normalized_name']) ?>">
                                                        <button type="submit" name="req_status" value="added" class="heq-primary-btn is-activate" title="Resolve alias to existing core equipment (<?= h($canonicalLabel) ?>) without creating a duplicate and notify requesting members">Normalize to <?= h($canonicalLabel) ?></button>
                                                    </form>
                                                <?php elseif ($isCoreAlias && $isAlreadyAdded): ?>
                                                    <span style="font-size: 11.5px; color: var(--muted); font-weight: 600;">Core Equipment</span>
                                                <?php elseif ($isAlreadyAdded): ?>
                                                    <button type="button" class="heq-primary-btn is-add-ex" onclick="openNewExerciseModalWithEquipment(<?= h(json_encode((string)$req['display_name'])) ?>)" title="Create another global exercise pre-filled with <?= h($req['display_name']) ?>">+ Add Exercise</button>
                                                <?php elseif ($canActivate): ?>
                                                    <form method="post" action="index.php?page=exercises" style="margin: 0;">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="update_home_equipment_request">
                                                        <input type="hidden" name="normalized_name" value="<?= h($req['normalized_name']) ?>">
                                                        <button type="submit" name="req_status" value="added" class="heq-primary-btn is-activate" title="Activate in Home Equipment catalog and notify requesting members">Mark Added</button>
                                                    </form>
                                                <?php else: ?>
                                                    <button type="button" class="heq-primary-btn is-add-ex" onclick="openNewExerciseModalWithEquipment(<?= h(json_encode((string)$req['display_name'])) ?>)" title="Create a global exercise pre-filled with <?= h($req['display_name']) ?>">+ Add Exercise</button>
                                                <?php endif; ?>

                                                <button type="button" class="heq-kebab-btn" aria-label="More actions for <?= h($req['display_name']) ?>" aria-expanded="false" onclick="toggleHeqKebab(this, event)">
                                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="12" cy="19" r="2"/></svg>
                                                </button>

                                                <div class="heq-kebab-menu" role="menu">
                                                    <?php if ($totalMatchedEx > 0): ?>
                                                        <a href="<?= h($viewEquipUrl) ?>" class="heq-kebab-item" role="menuitem" style="text-decoration:none;">
                                                            <span>View Exercises (<?= $totalMatchedEx ?>)</span>
                                                        </a>
                                                    <?php endif; ?>
                                                    <?php if ($isCoreAlias && $isAlreadyAdded): ?>
                                                        <form method="post" action="index.php?page=exercises" style="margin: 0;">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="update_home_equipment_request">
                                                            <input type="hidden" name="normalized_name" value="<?= h($req['normalized_name']) ?>">
                                                            <input type="hidden" name="req_status" value="delete">
                                                            <button type="button" class="heq-kebab-item is-danger" role="menuitem" onclick="closeAllHeqKebabs(); confirmDeleteHeqRequest(this.form, <?= h(json_encode((string) $req['display_name'])) ?>)"><span>Delete Request</span></button>
                                                        </form>
                                                    <?php elseif ($isAlreadyAdded): ?>
                                                        <button type="button" class="heq-kebab-item" role="menuitem" onclick="closeAllHeqKebabs(); triggerHeqThumbUpload(<?= h(json_encode($eqKey)) ?>)">
                                                            <span>Upload / Change Thumbnail</span>
                                                        </button>
                                                        <form method="post" action="index.php?page=exercises" style="margin: 0;">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="update_home_equipment_request">
                                                            <input type="hidden" name="normalized_name" value="<?= h($req['normalized_name']) ?>">
                                                            <input type="hidden" name="req_status" value="deactivate">
                                                            <button type="button" class="heq-kebab-item is-danger" role="menuitem" onclick="closeAllHeqKebabs(); confirmDeactivateHeqEquipment(this.form, <?= h(json_encode((string) $req['display_name'])) ?>)"><span>Deactivate Equipment</span></button>
                                                        </form>
                                                    <?php else: ?>
                                                        <?php if ($canActivate): ?>
                                                            <button type="button" class="heq-kebab-item" role="menuitem" onclick="closeAllHeqKebabs(); openNewExerciseModalWithEquipment(<?= h(json_encode((string)$req['display_name'])) ?>)">
                                                                <span>+ Add Exercise</span>
                                                            </button>
                                                        <?php else: ?>
                                                            <button type="button" class="heq-kebab-item" role="menuitem" disabled title="<?= h($blockedTitle) ?>">
                                                                <span>Mark Added</span>
                                                                <span class="heq-kebab-hint">Needs 1+</span>
                                                            </button>
                                                        <?php endif; ?>
                                                        <form method="post" action="index.php?page=exercises" style="margin: 0;">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="update_home_equipment_request">
                                                            <input type="hidden" name="normalized_name" value="<?= h($req['normalized_name']) ?>">
                                                            <button type="submit" name="req_status" value="reviewed" class="heq-kebab-item" role="menuitem"><span>Mark Reviewed</span></button>
                                                        </form>
                                                        <?php if ($st === 'declined'): ?>
                                                            <form method="post" action="index.php?page=exercises" style="margin: 0;">
                                                                <?= csrf_field() ?>
                                                                <input type="hidden" name="action" value="update_home_equipment_request">
                                                                <input type="hidden" name="normalized_name" value="<?= h($req['normalized_name']) ?>">
                                                                <input type="hidden" name="req_status" value="delete">
                                                                <button type="button" class="heq-kebab-item is-danger" role="menuitem" onclick="closeAllHeqKebabs(); confirmDeleteHeqRequest(this.form, <?= h(json_encode((string) $req['display_name'])) ?>)"><span>Delete Request</span></button>
                                                            </form>
                                                        <?php else: ?>
                                                            <form method="post" action="index.php?page=exercises" style="margin: 0;" class="heq-decline-form">
                                                                <?= csrf_field() ?>
                                                                <input type="hidden" name="action" value="update_home_equipment_request">
                                                                <input type="hidden" name="normalized_name" value="<?= h($req['normalized_name']) ?>">
                                                                <input type="hidden" name="req_status" value="declined">
                                                                <input type="hidden" name="decline_reason" value="">
                                                                <button type="button" class="heq-kebab-item is-danger" role="menuitem" onclick="closeAllHeqKebabs(); confirmDeclineHeqRequest(this.form, <?= h(json_encode((string) $req['display_name'])) ?>, <?= (int) $req['member_count'] ?>)"><span>Decline Request</span></button>
                                                            </form>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr id="heqEmptyFilterRow" style="display:none;">
                                    <td colspan="6" style="padding: 20px 8px; text-align: center; color: var(--muted); font-size: 12.5px;">
                                        No equipment requests match your search or filter.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div id="heqPaginationBar" style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; margin-top:12px; padding-top:10px; border-top:1px solid var(--line); font-size:12px; color:var(--muted);">
                        <span id="heqPageInfo"></span>
                        <div style="display:flex; align-items:center; gap:6px;">
                            <button type="button" id="heqPrevPageBtn" class="heq-primary-btn" style="padding:4px 10px; font-size:12px;">&larr; Prev</button>
                            <span id="heqPageNumLabel" style="font-weight:700; color:var(--ink); padding:0 6px;"></span>
                            <button type="button" id="heqNextPageBtn" class="heq-primary-btn" style="padding:4px 10px; font-size:12px;">Next &rarr;</button>
                        </div>
                    </div>
                <?php endif; ?>
                <form id="heqThumbUploadForm" method="post" action="<?= h($exercisesReturnUrl) ?>" enctype="multipart/form-data" style="display:none;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="upload_home_equipment_thumb">
                    <input type="hidden" name="equipment_key" id="heqThumbUploadKey" value="">
                    <input type="file" name="thumb_file" id="heqThumbUploadInput" accept="image/png,image/jpeg,image/webp">
                </form>
            </div>
        </dialog>
        <script>
            function confirmDeactivateHeqEquipment(form, displayName) {
                if (!form) return;
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        target: document.getElementById('homeEquipRequestsModal') || document.body,
                        icon: 'warning',
                        title: 'Deactivate "' + displayName + '"?',
                        text: 'This removes "' + displayName + '" from the member Home Equipment checklist and reverts its request status to Reviewed. Existing workout logs and exercises will be preserved.',
                        showCancelButton: true,
                        confirmButtonText: 'Yes, deactivate',
                        cancelButtonText: 'Cancel',
                        confirmButtonColor: '#ef4444',
                        reverseButtons: true
                    }).then(function(result) {
                        if (result.isConfirmed) {
                            form.submit();
                        }
                    });
                } else if (window.confirm('Deactivate ' + displayName + ' from the member Home Equipment checklist? Existing workout logs will be preserved.')) {
                    form.submit();
                }
            }
            function confirmDeleteHeqRequest(form, displayName) {
                if (!form) return;
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        target: document.getElementById('homeEquipRequestsModal') || document.body,
                        icon: 'warning',
                        title: 'Delete "' + displayName + '" request?',
                        text: 'This removes the request entry from the Member Home Equipment Requests log. Existing exercises, core catalog equipment, and workout history are not affected.',
                        showCancelButton: true,
                        confirmButtonText: 'Yes, delete request',
                        cancelButtonText: 'Cancel',
                        confirmButtonColor: '#ef4444',
                        reverseButtons: true
                    }).then(function(result) {
                        if (result.isConfirmed) {
                            form.submit();
                        }
                    });
                } else if (window.confirm('Delete "' + displayName + '" from the equipment request log?')) {
                    form.submit();
                }
            }
            function confirmDeclineHeqRequest(form, displayName, demandCount) {
                if (!form) return;
                const memberWord = demandCount === 1 ? '1 requesting member' : (demandCount + ' requesting members');
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        target: document.getElementById('homeEquipRequestsModal') || document.body,
                        icon: 'warning',
                        title: 'Decline "' + displayName + '"?',
                        text: 'This will mark the request as declined and notify ' + memberWord + '.',
                        input: 'textarea',
                        inputLabel: 'Optional reason (shown to requesting members)',
                        inputPlaceholder: 'e.g., Not suitable for safe self-guided home workouts...',
                        inputAttributes: { maxlength: 220, rows: 3 },
                        showCancelButton: true,
                        confirmButtonText: 'Decline & Notify',
                        cancelButtonText: 'Cancel',
                        confirmButtonColor: '#ef4444'
                    }).then(function(result) {
                        if (result.isConfirmed) {
                            const reasonInput = form.querySelector('input[name="decline_reason"]');
                            if (reasonInput) reasonInput.value = (result.value || '').trim();
                            form.submit();
                        }
                    });
                } else {
                    const reason = window.prompt('Decline "' + displayName + '" and notify ' + memberWord + '?\nOptional reason (leave blank for default message):', '');
                    if (reason !== null) {
                        const reasonInput = form.querySelector('input[name="decline_reason"]');
                        if (reasonInput) reasonInput.value = reason.trim();
                        form.submit();
                    }
                }
            }
            function triggerHeqThumbUpload(eqKey) {
                const keyEl = document.getElementById('heqThumbUploadKey');
                const fileEl = document.getElementById('heqThumbUploadInput');
                if (!keyEl || !fileEl) return;
                keyEl.value = eqKey || '';
                fileEl.value = '';
                fileEl.onchange = function() {
                    if (fileEl.files && fileEl.files.length > 0) {
                        document.getElementById('heqThumbUploadForm').submit();
                    }
                };
                fileEl.click();
            }
            function openHomeEquipRequestsModal() {
                const m = document.getElementById('homeEquipRequestsModal');
                if (m) m.showModal();
            }
            function closeHomeEquipRequestsModal() {
                closeAllHeqKebabs();
                const m = document.getElementById('homeEquipRequestsModal');
                if (m) m.close();
            }
            function closeAllHeqKebabs() {
                document.querySelectorAll('.heq-kebab-menu.is-open').forEach(menu => menu.classList.remove('is-open'));
                document.querySelectorAll('.heq-kebab-btn[aria-expanded="true"]').forEach(btn => btn.setAttribute('aria-expanded', 'false'));
            }
            function toggleHeqKebab(btn, ev) {
                if (ev) ev.stopPropagation();
                const cell = btn.closest('.heq-act-cell');
                const menu = cell ? cell.querySelector('.heq-kebab-menu') : null;
                if (!menu) return;
                const wasOpen = menu.classList.contains('is-open');
                closeAllHeqKebabs();
                if (wasOpen) return;

                menu.classList.add('is-open');
                btn.setAttribute('aria-expanded', 'true');
                const rect = btn.getBoundingClientRect();
                const menuW = menu.offsetWidth || 175;
                const menuH = menu.offsetHeight || 110;
                const left = Math.max(12, Math.min(window.innerWidth - menuW - 12, rect.right - menuW));
                const spaceBelow = window.innerHeight - rect.bottom;
                const top = (spaceBelow < menuH + 12 && rect.top > menuH + 12)
                    ? (rect.top - menuH - 6)
                    : (rect.bottom + 6);
                menu.style.left = left + 'px';
                menu.style.top = top + 'px';
            }
            window.__heqEquipmentTemplates = <?= json_encode($heqEquipmentTemplates, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

            function findEquipmentTemplate(equipmentName) {
                const map = window.__heqEquipmentTemplates || {};
                const raw = String(equipmentName || '').trim().toLowerCase().replace(/\s+/g, ' ');
                if (!raw) return null;
                if (map[raw]) return map[raw];
                const canon = raw.replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
                if (canon && map[canon]) return map[canon];
                if (canon.endsWith('s') && canon.length > 3 && map[canon.slice(0, -1)]) {
                    return map[canon.slice(0, -1)];
                }
                return null;
            }

            function openNewExerciseModalWithEquipment(equipmentName) {
                closeHomeEquipRequestsModal();
                if (typeof openNewExerciseModal === 'function') {
                    openNewExerciseModal();
                }
                const eqInput = document.getElementById('exEquipment');
                if (eqInput) {
                    eqInput.value = equipmentName || '';
                }
                const gymSel = document.getElementById('exGymId');
                if (gymSel) gymSel.value = '0';
                const retReq = document.getElementById('exReturnToRequests');
                if (retReq) retReq.value = '1';

                // Carry over safety notes, contraindications, reference source & familiarization from latest exercise using this equipment (Description stays blank)
                const tpl = findEquipmentTemplate(equipmentName);
                const noticeEl = document.getElementById('exTemplateNotice');
                if (tpl) {
                    const safetyEl = document.getElementById('exSafetyNotes');
                    const contraEl = document.getElementById('exContraindications');
                    const refEl = document.getElementById('exReferenceSource');
                    const famEl = document.getElementById('exRequiresFam');
                    if (safetyEl && tpl.safety_notes) safetyEl.value = tpl.safety_notes;
                    if (contraEl && tpl.contraindications) contraEl.value = tpl.contraindications;
                    if (refEl && tpl.reference_source) refEl.value = tpl.reference_source;
                    if (famEl) famEl.checked = Number(tpl.requires_fam || 0) === 1;
                    if (noticeEl) {
                        const srcTxt = tpl.source_name ? (' ("' + tpl.source_name + '")') : '';
                        noticeEl.textContent = 'Carried over Safety Notes, Contraindications & Reference from your latest ' + (equipmentName || 'equipment') + ' exercise' + srcTxt + '. Review before saving; enter fresh Description instructions for this movement.';
                        noticeEl.style.display = 'block';
                    }
                } else if (noticeEl) {
                    noticeEl.style.display = 'none';
                }

                const nameInput = document.getElementById('exName');
                if (nameInput) nameInput.focus();
            }
            document.addEventListener('DOMContentLoaded', function() {
                const m = document.getElementById('homeEquipRequestsModal');
                if (m) {
                    m.addEventListener('click', function(e) {
                        if (e.target === m) {
                            closeHomeEquipRequestsModal();
                        } else if (!e.target.closest('.heq-kebab-menu') && !e.target.closest('.heq-kebab-btn')) {
                            closeAllHeqKebabs();
                        }
                    });
                    m.addEventListener('close', closeAllHeqKebabs);
                }
                window.addEventListener('resize', closeAllHeqKebabs);

                // Search, Filter & Pagination inside Member Home Equipment Requests modal
                const heqSearch = document.getElementById('heqSearchInput');
                const heqStatus = document.getElementById('heqStatusFilter');
                const heqReadiness = document.getElementById('heqReadinessFilter');
                const heqRows = Array.from(document.querySelectorAll('#heqRequestsTable tbody tr.heq-req-row'));
                const heqEmptyRow = document.getElementById('heqEmptyFilterRow');
                const heqPageBar = document.getElementById('heqPaginationBar');
                const heqPageInfo = document.getElementById('heqPageInfo');
                const heqPageNumLabel = document.getElementById('heqPageNumLabel');
                const heqPrevBtn = document.getElementById('heqPrevPageBtn');
                const heqNextBtn = document.getElementById('heqNextPageBtn');

                const HEQ_PAGE_SIZE = 6;
                let heqCurrentPage = 1;

                function renderHeqTable(resetPage) {
                    if (!heqRows.length) return;
                    if (resetPage) heqCurrentPage = 1;
                    const q = (heqSearch ? heqSearch.value : '').trim().toLowerCase();
                    const stVal = heqStatus ? heqStatus.value : 'all';
                    const rdVal = heqReadiness ? heqReadiness.value : 'all';

                    const matched = heqRows.filter(function(row) {
                        const rName = row.getAttribute('data-heq-name') || '';
                        const rSt = row.getAttribute('data-heq-status') || '';
                        const rRd = row.getAttribute('data-heq-readiness') || '';
                        if (q && !rName.includes(q)) return false;
                        if (stVal !== 'all' && rSt !== stVal) return false;
                        if (rdVal !== 'all' && rRd !== rdVal) return false;
                        return true;
                    });

                    const total = matched.length;
                    const totalPages = Math.max(1, Math.ceil(total / HEQ_PAGE_SIZE));
                    if (heqCurrentPage > totalPages) heqCurrentPage = totalPages;
                    const startIdx = (heqCurrentPage - 1) * HEQ_PAGE_SIZE;
                    const endIdx = Math.min(total, startIdx + HEQ_PAGE_SIZE);

                    const visibleSet = new Set(matched.slice(startIdx, endIdx));
                    heqRows.forEach(function(row) {
                        row.style.display = visibleSet.has(row) ? '' : 'none';
                    });
                    if (heqEmptyRow) {
                        heqEmptyRow.style.display = total === 0 ? '' : 'none';
                    }
                    if (heqPageBar) {
                        heqPageBar.style.display = total > 0 ? 'flex' : 'none';
                    }
                    if (heqPageInfo) {
                        heqPageInfo.textContent = total === 0
                            ? '0 requests'
                            : ('Showing ' + (startIdx + 1) + '–' + endIdx + ' of ' + total + ' request' + (total === 1 ? '' : 's'));
                    }
                    if (heqPageNumLabel) {
                        heqPageNumLabel.textContent = 'Page ' + heqCurrentPage + ' of ' + totalPages;
                    }
                    if (heqPrevBtn) {
                        heqPrevBtn.disabled = heqCurrentPage <= 1;
                        heqPrevBtn.style.opacity = heqCurrentPage <= 1 ? '0.45' : '1';
                    }
                    if (heqNextBtn) {
                        heqNextBtn.disabled = heqCurrentPage >= totalPages;
                        heqNextBtn.style.opacity = heqCurrentPage >= totalPages ? '0.45' : '1';
                    }
                    closeAllHeqKebabs();
                }

                if (heqSearch) heqSearch.addEventListener('input', function() { renderHeqTable(true); });
                if (heqStatus) heqStatus.addEventListener('change', function() { renderHeqTable(true); });
                if (heqReadiness) heqReadiness.addEventListener('change', function() { renderHeqTable(true); });
                if (heqPrevBtn) heqPrevBtn.addEventListener('click', function() { if (heqCurrentPage > 1) { heqCurrentPage--; renderHeqTable(false); } });
                if (heqNextBtn) heqNextBtn.addEventListener('click', function() { heqCurrentPage++; renderHeqTable(false); });
                renderHeqTable(true);
            });
        </script>
        <?php endif; ?>

        <form method="get" class="animate-fade-in exercises-filter-form">
            <input type="hidden" name="page" value="exercises">
            
            <!-- Search input -->
            <div class="exercises-filter-group is-search">
                <label for="exFilterSearch" class="exercises-filter-label">Search</label>
                <div class="exercises-search-field">
                    <svg class="exercises-search-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input id="exFilterSearch" type="text" name="q" class="exercises-filter-control has-icon" placeholder="Search exercises or equipment..." value="<?= h($q) ?>">
                </div>
            </div>
            
            <!-- Target Muscle Filter -->
            <div class="exercises-filter-group">
                <label for="exFilterMuscle" class="exercises-filter-label">Muscle</label>
                <select id="exFilterMuscle" name="muscle" class="exercises-filter-control" onchange="this.form.submit()">
                    <option value="">All Muscles</option>
                    <?php foreach ($combinedMuscles as $m): ?>
                        <option value="<?= h($m) ?>" <?= (strcasecmp($muscle, $m) === 0 ? 'selected' : '') ?>><?= h(ucwords($m)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Exercise Type Filter -->
            <div class="exercises-filter-group">
                <label for="exFilterType" class="exercises-filter-label">Type</label>
                <select id="exFilterType" name="cat" class="exercises-filter-control" onchange="this.form.submit()">
                    <option value="">All Types</option>
                    <?php foreach ($combinedTypes as $c): ?>
                        <option value="<?= h($c) ?>" <?= (strcasecmp($cat, $c) === 0 ? 'selected' : '') ?>><?= h(ucwords($c)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Difficulty Filter -->
            <div class="exercises-filter-group is-diff">
                <label for="exFilterDiff" class="exercises-filter-label">Difficulty</label>
                <select id="exFilterDiff" name="diff" class="exercises-filter-control" onchange="this.form.submit()">
                    <option value="">All Levels</option>
                    <option value="1" <?= selected($diff, '1') ?>>Beginner</option>
                    <option value="2" <?= selected($diff, '2') ?>>Intermediate</option>
                    <option value="3" <?= selected($diff, '3') ?>>Expert</option>
                </select>
            </div>
            
            <div class="exercises-filter-actions">
                <button type="submit" class="exercises-filter-button">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
                    <span>Filter</span>
                </button>
                <?php if ($q !== '' || $cat !== '' || $muscle !== '' || $diff !== '' || $equipFilter !== ''): ?>
                    <a href="index.php?page=exercises" class="exercises-clear-button">Clear</a>
                <?php endif; ?>
            </div>
        </form>

        <?php if ($equipFilter !== ''): ?>
            <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; padding:10px 14px; margin-bottom:16px; border-radius:12px; background: color-mix(in srgb, var(--lime) 10%, transparent); border: 1px solid color-mix(in srgb, var(--lime) 30%, transparent);">
                <div style="display:flex; align-items:center; gap:8px; font-size:13px; color:var(--ink);">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--lime)" stroke-width="2.2"><path d="M6.5 6.5h11"/><path d="M6.5 17.5h11"/><path d="M3 10v4"/><path d="M21 10v4"/><path d="M6 8v8"/><path d="M18 8v8"/></svg>
                    <span>Showing <strong><?= $total ?></strong> exercise<?= $total === 1 ? '' : 's' ?> for equipment: <strong><?= h($equipFilter) ?></strong></span>
                </div>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <?php if ($showHomeEquipRequests): ?>
                        <button type="button" class="heq-primary-btn is-add-ex" onclick="openNewExerciseModalWithEquipment(<?= h(json_encode($equipFilter)) ?>)">+ Add Exercise</button>
                        <button type="button" class="exercises-clear-button" style="height:32px; font-size:12px;" onclick="openHomeEquipRequestsModal()">&larr; Back to Equipment Requests</button>
                    <?php endif; ?>
                    <a href="index.php?page=exercises" class="exercises-clear-button" style="height:32px; font-size:12px;">Clear Filter</a>
                </div>
            </div>
        <?php endif; ?>

        <div class="animate-fade-in">
            <?php if (!$exercises): ?>
                <div class="empty-state">
                    <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <p>No exercises found matching your criteria.</p>
                </div>
            <?php else: ?>
                <div class="ex-grid">
                    <?php foreach ($exercises as $ex): 
                        $safeJson = htmlspecialchars(json_encode($ex)); 
                        $photoUrl = get_exercise_image_url($ex['animation_url'] ?? null, $ex['name'], $ex['muscle_group'] ?? '', $ex['category'] ?? '');
                        $hasAnimation = !empty($ex['animation_url']);
                        $diffLevel = (int)($ex['difficulty_level'] ?? 1);
                        $diffMap = [1 => 'Beginner', 2 => 'Intermediate', 3 => 'Expert'];
                        $diffLabel = $diffMap[$diffLevel] ?? 'Beginner';
                        $diffCls = match ($diffLevel) {
                            2 => 'is-intermediate',
                            3 => 'is-expert',
                            default => 'is-beginner',
                        };
                        $exAccent = match ($diffLevel) {
                            2 => '#f59e0b',
                            3 => '#ef4444',
                            default => '#10b981',
                        };
                    ?>
                        <div class="ex-card" style="--ex-accent: <?= $exAccent ?>;">
                            <!-- Exercise Visual Thumbnail Banner -->
                            <div class="ex-card-thumb-wrap" onclick="openExerciseDetailsModal(<?= $safeJson ?>)" title="Click to view details">
                                <img class="ex-card-thumb" 
                                     src="<?= h($photoUrl) ?>" 
                                     alt="<?= h($ex['name']) ?>" 
                                     loading="lazy"
                                     onerror="this.onerror=null; this.src='assets/images/default exercise.png';">
                                
                                <div class="ex-thumb-badge-group">
                                    <?php if (!empty($ex['category'])): ?>
                                        <span class="ex-thumb-pill">
                                            <span class="ex-thumb-dot"></span>
                                            <?= h(ucwords((string)$ex['category'])) ?>
                                        </span>
                                    <?php else: ?>
                                        <span></span>
                                    <?php endif; ?>
                                    <span class="ex-diff-pill <?= $diffCls ?>"><?= h($diffLabel) ?></span>
                                </div>

                                <?php if ($hasAnimation): ?>
                                    <?php 
                                        $animUrl = (str_starts_with($ex['animation_url'], 'http://') || str_starts_with($ex['animation_url'], 'https://'))
                                            ? $ex['animation_url']
                                            : 'assets/exercise_animations/' . $ex['animation_url'];
                                    ?>
                                    <a href="<?= h($animUrl) ?>" target="_blank" onclick="event.stopPropagation();" class="ex-thumb-pill-anim" title="View exercise animation">
                                        <svg width="10" height="10" viewBox="0 0 24 24" fill="currentColor"><polygon points="5 3 19 12 5 21 5 3"/></svg>
                                        <span>Animation</span>
                                    </a>
                                <?php endif; ?>
                            </div>

                            <div class="ex-card-body">
                                <div class="ex-card-head">
                                    <div style="min-width: 0;">
                                        <h3 class="ex-card-title" onclick="openExerciseDetailsModal(<?= $safeJson ?>)"><?= h($ex['name']) ?></h3>
                                        <?php if ($user['role'] === 'platform_admin'): ?>
                                            <div style="font-size: 11px; color: var(--muted); margin-top: 3px; font-weight: 600;">
                                                Global Catalog
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <?php 
                                    $isGlobalEx = empty($ex['gym_id']) || (int)$ex['gym_id'] === 0 || empty($ex['gym_name']);
                                    $canManageEx = ($user['role'] === 'platform_admin' || (!$isGlobalEx && (int)$ex['gym_id'] === (int)$gymId));
                                    ?>
                                    <?php if ($canManageEx): ?>
                                        <div class="ex-card-actions">
                                            <button type="button" class="ex-card-action-btn" onclick="editExercise(<?= $safeJson ?>)" title="Edit Exercise">
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                            </button>
                                            <button type="button" class="ex-card-action-btn is-del" onclick="confirmDeleteExercise(<?= (int)$ex['exercise_id'] ?>, <?= htmlspecialchars(json_encode($ex['name']), ENT_QUOTES) ?>)" title="Delete Exercise">
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                            </button>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                
                                <div class="ex-meta-group">
                                    <?php if (!empty($ex['muscle_group'])): ?>
                                        <span class="ex-meta-tag" title="Target Muscle">
                                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="3"/></svg>
                                            <span><?= h(ucwords((string)$ex['muscle_group'])) ?></span>
                                        </span>
                                    <?php endif; ?>
                                    <?php if (!empty($ex['equipment'])): ?>
                                        <span class="ex-meta-tag" title="Equipment">
                                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M6 5v14M18 5v14M2 9v6M22 9v6M6 12h12"/></svg>
                                            <span><?= h(ucwords((string)$ex['equipment'])) ?></span>
                                        </span>
                                    <?php endif; ?>
                                    <?php
                                    if ($user['role'] === 'platform_admin') {
                                        if (!function_exists('classify_exercise_role')) {
                                            require_once __DIR__ . '/../shared/workouts.php';
                                        }
                                        $resolvedRole = classify_exercise_role($ex);
                                        $patternMap = function_exists('exercise_movement_pattern_options') ? exercise_movement_pattern_options() : [];
                                        $resolvedPatLabel = $patternMap[$resolvedRole['pattern'] ?? ''] ?? ucwords(str_replace('_', ' ', (string)($resolvedRole['pattern'] ?? '')));
                                        $resolvedPhaseLabel = (string)($resolvedRole['phase'] ?? 'Main Workout');
                                        $isExplicitClass = (($resolvedRole['source'] ?? 'auto') === 'explicit');
                                    ?>
                                        <span class="ex-meta-tag" title="Resolved recommendation engine classification (<?= $isExplicitClass ? 'Explicit override' : 'Auto-detected' ?>)" style="<?= $isExplicitClass ? 'border-color: color-mix(in srgb, var(--lime) 45%, transparent); color: var(--lime);' : '' ?>">
                                            <span><?= h($resolvedPatLabel) ?> &middot; <?= h($resolvedPhaseLabel) ?></span>
                                            <span style="opacity:0.7; font-size:10px;">(<?= $isExplicitClass ? 'Explicit' : 'Auto' ?>)</span>
                                        </span>
                                        <?php if ((int)($ex['requires_equipment_familiarization'] ?? 0) === 1): ?>
                                            <span class="ex-meta-tag" title="Requires member confirmation of prior safe-operation instruction" style="border-color: rgba(245, 158, 11, 0.45); color: #d97706;">
                                                <span>Familiarization Req.</span>
                                            </span>
                                        <?php endif; ?>
                                    <?php } ?>
                                </div>

                                <?php $descText = trim((string)($ex['description'] ?? '')); ?>
                                <p class="ex-desc-clamp">
                                    <?= nl2br(h($descText ?: 'No description provided.')) ?>
                                </p>
                            </div>

                            <div class="ex-card-footer">
                                <button type="button" class="ex-see-more-btn" onclick="openExerciseDetailsModal(<?= $safeJson ?>)">
                                    <span>View instructions</span>
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php if ($totalPages > 1): ?>
                    <div style="margin-top: 32px;">
                        <?php 
                        $queryString = '&q=' . urlencode($q) . '&cat=' . urlencode($cat) . '&muscle=' . urlencode($muscle) . '&diff=' . urlencode($diff) . ($equipFilter !== '' ? '&equipment=' . urlencode($equipFilter) : '') . ($scope !== '' ? '&scope=' . urlencode($scope) : '');
                        render_pagination($pageNum, $totalPages, '?page=exercises' . $queryString); 
                        ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- Hidden Delete Form for SweetAlert -->
    <form id="deleteExerciseForm" method="post" action="<?= h($exercisesReturnUrl) ?>" style="display:none;">
        <?= $csrfStr ?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="exercise_id" id="deleteExerciseId" value="">
    </form>

    <!-- Exercise Details Modal -->
    <dialog id="exerciseDetailsModal" class="ninja-modal-dialog" style="max-width: 640px;">
        <div class="modal-header" style="padding: 18px 22px; border-bottom: 1px solid var(--line); display:flex; justify-content:space-between; align-items:flex-start; background: var(--panel);">
            <div>
                <h3 id="exDetailName" style="margin:0; font-size:20px; font-weight:750; color:var(--ink);">Exercise Details</h3>
                <div id="exDetailMeta" class="ex-meta-group" style="margin-top:8px;"></div>
            </div>
            <button type="button" class="modal-close" onclick="document.getElementById('exerciseDetailsModal').close()" style="background:transparent; border:none; color:var(--muted); cursor:pointer; padding:6px; border-radius:6px; display:flex; align-items:center;">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
            </button>
        </div>
        <div class="modal-body" style="padding: 22px; max-height: calc(85vh - 120px); overflow-y: auto; display:flex; flex-direction:column; gap:16px;">
            <div id="exDetailAnimBox" style="display:none; text-align:center; padding:12px; background:rgba(0,0,0,0.2); border-radius:8px; border:1px solid var(--line);">
                <video id="exDetailVideo" style="max-height:220px; max-width:100%; border-radius:6px; display:none;" autoplay loop muted playsinline></video>
                <img id="exDetailImg" style="max-height:220px; max-width:100%; object-fit:contain; border-radius:6px; display:none;" alt="Exercise Animation">
                <iframe id="exDetailIframe" style="width:100%; height:240px; border:none; border-radius:6px; display:none;" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe>
            </div>

            <div>
                <h4 style="margin:0 0 8px; font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; color:var(--muted);">Instructions & Safety Notes</h4>
                <div id="exDetailDesc" style="font-size:14px; line-height:1.65; color:var(--ink); background:color-mix(in srgb, var(--surface) 60%, transparent); padding:16px; border-radius:10px; border:1px solid var(--line); white-space:pre-wrap;"></div>
            </div>
        </div>
        <div class="modal-footer" style="padding: 14px 22px; border-top: 1px solid var(--line); display:flex; justify-content:flex-end; background: var(--panel);">
            <button type="button" class="btn btn-secondary" onclick="document.getElementById('exerciseDetailsModal').close()" style="padding:8px 20px; border-radius:8px; font-weight:600; cursor:pointer;">
                Close
            </button>
        </div>
    </dialog>

    <!-- API Ninjas Exercise Import Modal -->
    <dialog id="ninjaModal" class="ninja-modal-dialog">
        <div class="ninja-modal-header">
            <div style="display:flex; align-items:center; gap:12px; min-width:0;">
                <div class="ninja-header-icon">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
                </div>
                <div style="min-width:0;">
                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        <h3 style="margin:0; font-size:17px; font-weight:700; color:var(--ink);">Import from API Ninjas</h3>
                        <span class="ninja-header-badge">Verified Library</span>
                    </div>
                    <p style="margin:3px 0 0; font-size:12.5px; color:var(--muted);">Search and import verified exercises with instructions directly into your gym library.</p>
                </div>
            </div>
            <button type="button" class="ninja-close-btn" onclick="closeNinjaModal()" aria-label="Close modal">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
            </button>
        </div>

        <div class="modal-body" style="padding: 18px 22px; flex: 1; min-height: 0; overflow-y: auto; display:flex; flex-direction:column; gap:16px;">
            <!-- Search Toolbar -->
            <form id="ninjaSearchForm" class="ninja-search-panel" onsubmit="event.preventDefault(); triggerNinjaSearch();">
                <input type="hidden" id="ninjaGymSelect" value="<?= $user['role'] === 'platform_admin' ? 0 : (int)$gymId ?>">

                <div class="ninja-search-grid">
                    <div>
                        <label for="ninjaSearchName" class="ninja-field-label">Exercise Name / Keyword</label>
                        <div class="ninja-input-wrap">
                            <svg class="ninja-input-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                            <input type="text" id="ninjaSearchName" class="ninja-field-control has-icon" placeholder="e.g. Bench press, Squat, Curl, Row...">
                        </div>
                    </div>
                    <div>
                        <label for="ninjaSearchMuscle" class="ninja-field-label">Target Muscle</label>
                        <select id="ninjaSearchMuscle" class="ninja-field-control">
                            <option value="">All Muscles</option>
                            <option value="chest">Chest</option>
                            <option value="biceps">Biceps</option>
                            <option value="triceps">Triceps</option>
                            <option value="forearms">Forearms</option>
                            <option value="quadriceps">Quadriceps (Quads)</option>
                            <option value="hamstrings">Hamstrings</option>
                            <option value="calves">Calves</option>
                            <option value="glutes">Glutes</option>
                            <option value="lats">Lats</option>
                            <option value="middle_back">Middle Back</option>
                            <option value="lower_back">Lower Back</option>
                            <option value="traps">Traps</option>
                            <option value="neck">Neck</option>
                            <option value="abdominals">Abdominals (Abs)</option>
                            <option value="abductors">Abductors</option>
                            <option value="adductors">Adductors</option>
                        </select>
                    </div>
                    <div>
                        <label for="ninjaSearchType" class="ninja-field-label">Exercise Type</label>
                        <select id="ninjaSearchType" class="ninja-field-control">
                            <option value="">All Types</option>
                            <option value="strength">Strength</option>
                            <option value="cardio">Cardio</option>
                            <option value="powerlifting">Powerlifting</option>
                            <option value="olympic_weightlifting">Olympic Lifting</option>
                            <option value="plyometrics">Plyometrics</option>
                            <option value="stretching">Stretching</option>
                            <option value="strongman">Strongman</option>
                        </select>
                    </div>
                    <div>
                        <label for="ninjaSearchDifficulty" class="ninja-field-label">Difficulty</label>
                        <select id="ninjaSearchDifficulty" class="ninja-field-control">
                            <option value="">All Levels</option>
                            <option value="beginner">Beginner</option>
                            <option value="intermediate">Intermediate</option>
                            <option value="expert">Expert</option>
                        </select>
                    </div>
                    <div>
                        <button type="submit" id="ninjaSearchBtn" class="ninja-search-submit">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                            <span>Search</span>
                        </button>
                    </div>
                </div>

                <!-- Quick suggestion chips -->
                <div class="ninja-popular-row">
                    <span style="font-size:10.5px; color:var(--muted); text-transform:uppercase; letter-spacing:0.05em; font-weight:700; margin-right:2px;">Popular:</span>
                    <button type="button" class="ninja-chip" onclick="quickNinjaFilter('chest')">Chest</button>
                    <button type="button" class="ninja-chip" onclick="quickNinjaFilter('biceps')">Biceps</button>
                    <button type="button" class="ninja-chip" onclick="quickNinjaFilter('triceps')">Triceps</button>
                    <button type="button" class="ninja-chip" onclick="quickNinjaFilter('quadriceps')">Quads & Legs</button>
                    <button type="button" class="ninja-chip" onclick="quickNinjaFilter('lats')">Back & Lats</button>
                    <button type="button" class="ninja-chip" onclick="quickNinjaFilter('abdominals')">Abs & Core</button>
                    <button type="button" class="ninja-chip" onclick="quickNinjaFilter('', 'cardio')">Cardio</button>
                </div>
            </form>

            <!-- Batch actions bar -->
            <div id="ninjaBatchBar" style="display:none; justify-content:space-between; align-items:center; padding:10px 14px; background:var(--surface); border:1px solid var(--line); border-radius:10px;">
                <div style="display:flex; align-items:center; gap:12px;">
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:13px; font-weight:600; margin:0; user-select:none;">
                        <input type="checkbox" id="ninjaSelectAll" onchange="toggleSelectAllNinja(this)" style="width:16px; height:16px; accent-color: var(--lime); cursor:pointer;">
                        Select All Available
                    </label>
                    <span id="ninjaResultsCount" style="font-size:12px; color:var(--muted);"></span>
                </div>
                <button type="button" id="ninjaBatchBtn" onclick="importBatchNinjaExercises()" disabled class="btn btn-sm" style="background:var(--lime); color:var(--bg); font-weight:700; border-radius:7px; padding:6px 14px; display:inline-flex; align-items:center; gap:6px; cursor:pointer; opacity:0.5; transition:all 0.15s ease;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    <span>Import Selected (<span id="ninjaSelectedCount">0</span>)</span>
                </button>
            </div>

            <!-- Results List Container -->
            <div id="ninjaResultsList" style="min-height:180px; display:flex; flex-direction:column; gap:12px;">
                <!-- Initial state -->
                <div id="ninjaInitialState" class="ninja-empty-card">
                    <div class="ninja-empty-icon">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    </div>
                    <h4 style="margin:0 0 6px; color:var(--ink); font-size:15px; font-weight:700;">Search verified exercises</h4>
                    <p style="margin:0; font-size:13px; max-width:440px; margin-inline:auto; line-height:1.5;">Enter a keyword above or select a popular muscle group to browse and import exercises with step-by-step instructions.</p>
                    <div class="ninja-empty-meta">
                        <span class="ninja-empty-tag">Step-by-step instructions</span>
                        <span class="ninja-empty-tag">Target muscle</span>
                        <span class="ninja-empty-tag">Difficulty &amp; equipment</span>
                    </div>
                </div>

                <!-- Loading state -->
                <div id="ninjaLoadingState" class="ninja-empty-card" style="display:none;">
                    <div style="width:28px; height:28px; margin:0 auto 12px; border: 3px solid rgba(56,189,248,0.2); border-top-color: #0ea5e9; border-radius: 50%; animation: ninjaSpin 0.75s linear infinite;"></div>
                    <p style="margin:0; font-size:13px; font-weight:600; color:var(--ink);">Fetching exercises from API Ninjas...</p>
                </div>

                <!-- Error state -->
                <div id="ninjaErrorState" style="display:none; text-align:center; padding:24px 20px; background:rgba(239, 68, 68, 0.1); border:1px solid rgba(239, 68, 68, 0.25); border-radius:10px; color:#f87171;">
                    <p id="ninjaErrorMessage" style="margin:0; font-size:13px; font-weight:600;"></p>
                </div>

                <!-- Empty state -->
                <div id="ninjaEmptyState" class="ninja-empty-card" style="display:none;">
                    <p style="margin:0; font-size:13.5px; font-weight:600; color:var(--ink);">No matching exercises found</p>
                    <p style="margin:4px 0 0; font-size:12.5px;">Try different keywords, muscle groups, or clear a filter.</p>
                </div>

                <!-- Dynamic Cards rendered here -->
                <div id="ninjaCardsContainer" style="display:flex; flex-direction:column; gap:10px;"></div>
            </div>
        </div>

        <div class="modal-footer" style="padding: 14px 22px; border-top: 1px solid var(--line); display:flex; justify-content:space-between; align-items:center; background: var(--panel); flex-shrink: 0;">
            <div id="ninjaImportStatus" style="font-size:13px; font-weight:600; color:var(--lime);"></div>
            <button type="button" class="ninja-done-btn" onclick="closeNinjaModal()">
                Done
            </button>
        </div>
    </dialog>

    <!-- Modal -->
    <dialog id="exModal" class="modal">
        <div class="modal-header">
            <h3 id="exModalTitle" style="margin:0; font-size:20px;">Exercise</h3>
            <button type="button" class="modal-close" onclick="document.getElementById('exModal').close()">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
            </button>
        </div>
        <div class="modal-body">
            <form id="exForm" method="post" action="<?= h($exercisesReturnUrl) ?>" enctype="multipart/form-data" style="display:flex; flex-direction:column; gap:16px;">
                <?= $csrfStr ?>
                <input type="hidden" name="action" id="exFormAction" value="create">
                <input type="hidden" name="exercise_id" id="exFormId" value="">
                <input type="hidden" name="return_to_requests" id="exReturnToRequests" value="0">
                <div id="exTemplateNotice" style="display:none; padding: 9px 12px; border-radius: 9px; font-size: 12px; line-height: 1.45; background: color-mix(in srgb, var(--lime) 10%, transparent); border: 1px solid color-mix(in srgb, var(--lime) 32%, transparent); color: var(--ink); margin-bottom: 4px;"></div>
                
                <label><span class="label-title">Name <span class="req-star">*</span></span> <input type="text" name="name" id="exName" class="form-control" placeholder="e.g. Barbell Squat" required autocomplete="off"></label>
                <div id="exNameDuplicateWarning" style="display:none; color:#ef4444; font-size:12px; margin-top:-8px; margin-bottom:4px; font-weight:500; align-items:center; gap:6px;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink:0;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <span id="exNameDuplicateText">An exercise with this name already exists.</span>
                </div>
                
                <?php if ($user['role'] === 'platform_admin'): ?>
                <input type="hidden" name="gym_id" id="exGymId" value="0">
                <?php endif; ?>
                
                <div class="ex-modal-row-3" style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:14px;">
                    <label><span class="label-title">Target Muscle <span class="req-star">*</span></span>
                        <select name="muscle_group" id="exMuscle" class="form-control" required style="height:42px;">
                            <option value="">-- Select Muscle --</option>
                            <option value="Chest">Chest</option>
                            <option value="Biceps">Biceps</option>
                            <option value="Triceps">Triceps</option>
                            <option value="Forearms">Forearms</option>
                            <option value="Quadriceps">Quadriceps (Quads)</option>
                            <option value="Hamstrings">Hamstrings</option>
                            <option value="Calves">Calves</option>
                            <option value="Glutes">Glutes</option>
                            <option value="Lats">Lats</option>
                            <option value="Middle Back">Middle Back</option>
                            <option value="Lower Back">Lower Back</option>
                            <option value="Traps">Traps</option>
                            <option value="Neck">Neck</option>
                            <option value="Abdominals">Abdominals (Abs)</option>
                            <option value="Abductors">Abductors</option>
                            <option value="Adductors">Adductors</option>
                        </select>
                    </label>
                    <label><span class="label-title">Exercise Type <span class="req-star">*</span></span>
                        <select name="category" id="exCat" class="form-control" required style="height:42px;">
                            <option value="">-- Select Type --</option>
                            <option value="Strength">Strength</option>
                            <option value="Core">Core</option>
                            <option value="Cardio">Cardio</option>
                            <option value="Flexibility">Flexibility</option>
                            <option value="Mobility">Mobility</option>
                            <option value="Functional">Functional</option>
                            <option value="Powerlifting">Powerlifting</option>
                            <option value="Olympic Lifting">Olympic Lifting</option>
                            <option value="Plyometrics">Plyometrics</option>
                            <option value="Stretching">Stretching</option>
                            <option value="Strongman">Strongman</option>
                        </select>
                    </label>
                    <label><span class="label-title">Difficulty <span class="req-star">*</span></span>
                        <select name="difficulty_level" id="exDifficulty" class="form-control" required style="height:42px;">
                            <option value="1">Beginner</option>
                            <option value="2">Intermediate</option>
                            <option value="3">Expert</option>
                        </select>
                    </label>
                </div>
                
                <label><span class="label-title">Equipment</span>
                    <input type="text" name="equipment" id="exEquipment" class="form-control" placeholder="e.g. Barbell, Dumbbell, Cable Machine, Bodyweight">
                </label>

                <div style="padding: 12px 14px; border-radius: 10px; border: 1px solid var(--line); background: var(--panel-soft); display: flex; flex-direction: column; gap: 10px;">
                    <div style="display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap;">
                        <span style="font-size: 12.5px; font-weight: 800; color: var(--ink); letter-spacing: 0.01em;">Exercise Classification</span>
                        <span style="font-size: 11px; color: var(--muted);">Leave on Auto-detect unless overriding specialized movements</span>
                    </div>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                        <label style="margin:0;"><span class="label-title">Movement Pattern</span>
                            <select name="movement_pattern" id="exMovementPattern" class="form-control" style="height:40px;">
                                <option value="">Auto-detect (Default)</option>
                                <?php foreach ((function_exists('exercise_movement_pattern_options') ? exercise_movement_pattern_options() : []) as $patKey => $patLabel): ?>
                                    <option value="<?= h($patKey) ?>"><?= h($patLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label style="margin:0;"><span class="label-title">Workout Phase</span>
                            <select name="workout_phase" id="exWorkoutPhase" class="form-control" style="height:40px;">
                                <option value="">Auto-detect (Default)</option>
                                <?php foreach ((function_exists('exercise_workout_phase_options') ? exercise_workout_phase_options() : []) as $phKey => $phLabel): ?>
                                    <option value="<?= h($phKey) ?>"><?= h($phLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    </div>
                    <label style="display:flex; align-items:flex-start; gap:8px; margin:2px 0 0; cursor:pointer; user-select:none;">
                        <input type="checkbox" name="requires_equipment_familiarization" id="exRequiresFam" value="1" style="margin-top:3px; width:15px; height:15px; accent-color:var(--lime); flex-shrink:0;">
                        <span style="font-size:12px; color:var(--ink); line-height:1.4;">
                            <strong>Requires Equipment Familiarization</strong>
                            <span style="display:block; font-size:11px; color:var(--muted);">Exclude from self-guided home workouts until the member confirms prior safe-operation instruction for this equipment.</span>
                        </span>
                    </label>
                </div>
                
                <label>Description <textarea name="description" id="exDesc" class="form-control ex-modal-textarea" placeholder="Step-by-step execution instructions and form cues..." rows="4"></textarea></label>

                <label>Safety Notes <span style="color:var(--muted); font-size:12px;">(Required for Home Equipment activation readiness)</span>
                    <textarea name="safety_notes" id="exSafetyNotes" class="form-control ex-modal-textarea" placeholder="Key joint alignment, breathing, and control precautions..." rows="4"></textarea>
                </label>

                <label>Contraindications <span style="color:var(--muted); font-size:12px;">(Optional injury/condition precautions)</span>
                    <input type="text" name="contraindications" id="exContraindications" class="form-control" placeholder="e.g. Acute lower-back pain, recent shoulder injury">
                </label>

                <label>Reference Source <span style="color:var(--muted); font-size:12px;">(Required for Home Equipment activation readiness • max 255 chars)</span>
                    <input type="text" name="reference_source" id="exReferenceSource" class="form-control" maxlength="255" placeholder="e.g. ACSM's Guidelines for Exercise Testing and Prescription (11th ed., 2021)">
                </label>
                
                <label>Upload Animation File <span style="color:var(--muted); font-size:12px;">(MP4, WebM, GIF, WebP - Max 15MB)</span>
                    <input type="file" name="animation" id="exAnimation" class="form-control" accept="video/mp4,video/webm,image/gif,image/webp">
                </label>
                
                <label style="margin-top:-6px;">
                    <span style="color:var(--muted); font-size:12px; font-weight:600;">Or Animation URL <span style="font-weight:normal;">(YouTube, ImageKit, Cloudinary, or direct video/GIF link)</span></span>
                    <input type="url" name="animation_url_input" id="exAnimationUrlInput" class="form-control" placeholder="https://youtube.com/watch?v=... or https://.../anim.mp4">
                </label>

                <div id="exCurrentAnimContainer" style="display:none; font-size: 13px; padding: 12px; background: color-mix(in srgb, var(--surface) 60%, transparent); border-radius: 8px; border: 1px solid var(--line);">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                        <span style="color:var(--muted); font-weight:600;">Current Animation Preview:</span> 
                        <a id="exCurrentAnimLink" href="#" target="_blank" style="color:var(--lime); font-weight: 600; text-decoration: underline;">Open Link ↗</a>
                    </div>
                    <div id="exPreviewBox" style="display:flex; justify-content:center; align-items:center; min-height:140px; max-height:240px; background:rgba(0,0,0,0.25); border-radius:6px; overflow:hidden; border:1px solid var(--line);">
                        <video id="exPreviewVideo" style="max-height:200px; max-width:100%; border-radius:6px; display:none;" autoplay loop muted playsinline></video>
                        <img id="exPreviewImg" style="max-height:200px; max-width:100%; object-fit:contain; border-radius:6px; display:none;" alt="Preview">
                        <iframe id="exPreviewIframe" style="width:100%; height:220px; border:none; border-radius:6px; display:none;" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe>
                        <span id="exPreviewError" style="display:none; color:var(--muted); font-size:12px;">Preview unavailable</span>
                    </div>
                </div>

                <div style="display:flex; flex-wrap:wrap; gap:10px; margin-top:8px;">
                    <button type="submit" class="btn btn-primary" style="flex:1 1 180px;">Save Exercise</button>
                    <button type="submit" id="exSaveAndAddBtn" name="save_and_add" value="1" class="btn btn-secondary" title="Save this exercise and immediately open a new form with the same equipment pre-filled">Save &amp; Add Another</button>
                </div>
            </form>
        </div>
    </dialog>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const urlParams = new URLSearchParams(window.location.search);
        const prefillEquip = urlParams.get('prefill_equip');
        const openRequests = urlParams.get('open_requests');
        if (prefillEquip) {
            urlParams.delete('prefill_equip');
            const cleanQs = urlParams.toString();
            window.history.replaceState({}, '', window.location.pathname + (cleanQs ? '?' + cleanQs : ''));
            if (typeof openNewExerciseModalWithEquipment === 'function') {
                openNewExerciseModalWithEquipment(prefillEquip);
            }
        } else if (openRequests === '1') {
            urlParams.delete('open_requests');
            const cleanQs = urlParams.toString();
            window.history.replaceState({}, '', window.location.pathname + (cleanQs ? '?' + cleanQs : ''));
            if (typeof openHomeEquipRequestsModal === 'function') {
                openHomeEquipRequestsModal();
            }
        }
        const exNameInput = document.getElementById('exName');
        if (exNameInput) {
            exNameInput.addEventListener('input', checkExerciseDuplicate);
            exNameInput.addEventListener('blur', checkExerciseDuplicate);
        }

        const exForm = document.getElementById('exForm');
        if (exForm) {
            exForm.addEventListener('submit', function(e) {
                if (isDuplicateExName) {
                    e.preventDefault();
                    const warnText = document.getElementById('exNameDuplicateText');
                    const msg = (warnText && warnText.textContent) ? warnText.textContent : 'An exercise with this name already exists.';
                    if (window.Swal) {
                        Swal.fire({
                            icon: 'warning',
                            title: 'Duplicate Exercise',
                            text: msg,
                            confirmButtonColor: '#f59e0b'
                        });
                    } else {
                        alert(msg);
                    }
                    if (exNameInput) exNameInput.focus();
                    return;
                }
                const animUrlEl = document.getElementById('exAnimationUrlInput');
                if (animUrlEl) {
                    let animUrl = animUrlEl.value.trim();
                    const ytMatch = animUrl.match(/(?:youtube\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/|live\/)|youtu\.be\/)([A-Za-z0-9_-]{11})/);
                    if (ytMatch) {
                        animUrl = 'https://www.youtube.com/watch?v=' + ytMatch[1];
                        animUrlEl.value = animUrl;
                    }
                    if (animUrl.length > 255) {
                        e.preventDefault();
                        const lenMsg = 'Animation URL must be 255 characters or fewer.';
                        if (window.Swal) {
                            Swal.fire({ icon: 'warning', title: 'URL Too Long', text: lenMsg, confirmButtonColor: '#f59e0b' });
                        } else {
                            alert(lenMsg);
                        }
                        animUrlEl.focus();
                    }
                }
            });
        }
    });

    function confirmDeleteExercise(id, name) {
        if (window.Swal) {
            Swal.fire({
                title: 'Delete Exercise?',
                text: 'Are you sure you want to delete "' + name + '"? This action cannot be undone.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#ef4444',
                cancelButtonColor: '#374151',
                confirmButtonText: 'Yes, delete it',
                cancelButtonText: 'Cancel',
                reverseButtons: true,
                focusCancel: true
            }).then((result) => {
                if (result.isConfirmed) {
                    document.getElementById('deleteExerciseId').value = id;
                    document.getElementById('deleteExerciseForm').submit();
                }
            });
        } else {
            if (confirm('Are you sure you want to delete "' + name + '"?')) {
                document.getElementById('deleteExerciseId').value = id;
                document.getElementById('deleteExerciseForm').submit();
            }
        }
    }

    function openExerciseDetailsModal(ex) {
        if (!ex) return;
        document.getElementById('exDetailName').innerText = ex.name || 'Exercise Details';
        
        const metaWrap = document.getElementById('exDetailMeta');
        let metaHtml = '';
        if (ex.muscle_group) {
            metaHtml += `<span class="ex-meta-tag"><span class="ex-meta-label">Target:</span><span class="ex-meta-value">${escapeHtml(ex.muscle_group)}</span></span>`;
        }
        if (ex.category) {
            metaHtml += `<span class="ex-meta-tag"><span class="ex-meta-label">Type:</span><span class="ex-meta-value">${escapeHtml(ex.category)}</span></span>`;
        }
        if (ex.equipment) {
            metaHtml += `<span class="ex-meta-tag"><span class="ex-meta-label">Equip:</span><span class="ex-meta-value">${escapeHtml(ex.equipment)}</span></span>`;
        }
        if (ex.difficulty_level) {
            const diffs = {1: 'Beginner', 2: 'Intermediate', 3: 'Expert'};
            metaHtml += `<span class="ex-meta-tag"><span class="ex-meta-label">Level:</span><span class="ex-meta-value">${diffs[ex.difficulty_level] || 'All Levels'}</span></span>`;
        }
        metaWrap.innerHTML = metaHtml;

        const descBox = document.getElementById('exDetailDesc');
        descBox.innerText = ex.description ? ex.description : 'No description or instructions provided.';

        const animBox = document.getElementById('exDetailAnimBox');
        const video = document.getElementById('exDetailVideo');
        const img = document.getElementById('exDetailImg');
        const iframe = document.getElementById('exDetailIframe');
        animBox.style.display = 'none';
        renderExerciseMediaPreview(ex.animation_url, { videoEl: video, imgEl: img, iframeEl: iframe });
        if (ex.animation_url && ex.animation_url.trim() !== '') {
            animBox.style.display = 'block';
        }

        const modal = document.getElementById('exerciseDetailsModal');
        if (modal) {
            if (!modal.dataset.mediaCleanupBound) {
                modal.dataset.mediaCleanupBound = '1';
                modal.addEventListener('close', () => {
                    if (iframe) iframe.src = '';
                    if (video) { try { video.pause(); } catch(e) {} }
                });
            }
            modal.showModal();
        }
    }

    function getYouTubeEmbedUrl(url) {
        if (!url || typeof url !== 'string') return null;
        const match = url.trim().match(/(?:youtube\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/|live\/)|youtu\.be\/)([A-Za-z0-9_-]{11})/);
        if (!match) return null;
        return `https://www.youtube.com/embed/${match[1]}?rel=0&modestbranding=1&playsinline=1`;
    }

    function renderExerciseMediaPreview(rawUrl, els) {
        const { videoEl, imgEl, iframeEl, errorEl } = els;
        if (videoEl) { videoEl.style.display = 'none'; try { videoEl.pause(); } catch(e) {} videoEl.removeAttribute('src'); }
        if (imgEl) { imgEl.style.display = 'none'; imgEl.removeAttribute('src'); }
        if (iframeEl) { iframeEl.style.display = 'none'; iframeEl.src = ''; }
        if (errorEl) errorEl.style.display = 'none';

        if (!rawUrl || rawUrl.trim() === '') return null;
        const raw = rawUrl.trim();
        const src = (raw.startsWith('http://') || raw.startsWith('https://'))
            ? raw
            : (raw.startsWith('assets/') ? raw : 'assets/exercise_animations/' + raw);

        const ytEmbed = getYouTubeEmbedUrl(raw);
        if (ytEmbed && iframeEl) {
            iframeEl.src = ytEmbed;
            iframeEl.style.display = 'block';
            return src;
        }

        const cleanUrl = raw.split('?')[0].toLowerCase();
        const isImg = cleanUrl.endsWith('.gif') || cleanUrl.endsWith('.webp') || cleanUrl.endsWith('.png') || cleanUrl.endsWith('.jpg') || cleanUrl.endsWith('.jpeg');
        if (isImg && imgEl) {
            imgEl.onload = () => { imgEl.style.display = 'block'; };
            imgEl.onerror = () => { if (errorEl) errorEl.style.display = 'block'; };
            imgEl.src = src;
        } else if (videoEl) {
            videoEl.muted = true;
            videoEl.setAttribute('playsinline', '');
            videoEl.onloadeddata = () => { videoEl.style.display = 'block'; videoEl.play().catch(()=>{}); };
            videoEl.onerror = () => { if (errorEl) errorEl.style.display = 'block'; };
            videoEl.src = src;
            try { videoEl.load(); } catch(e) {}
        }
        return src;
    }

    function resolveExerciseImageJs(name, muscle, category) {
        return 'assets/images/default exercise.png';
    }

    function setSelectValueCaseInsensitive(selectEl, value) {
        if (!selectEl) return;
        if (!value) { selectEl.value = ''; return; }
        const lower = String(value).toLowerCase().trim();
        for (let i = 0; i < selectEl.options.length; i++) {
            if (selectEl.options[i].value.toLowerCase().trim() === lower) {
                selectEl.selectedIndex = i;
                return;
            }
        }
        const newOpt = document.createElement('option');
        newOpt.value = value;
        newOpt.textContent = value;
        selectEl.appendChild(newOpt);
        selectEl.value = value;
    }

    let exNameCheckTimer = null;
    let isDuplicateExName = false;

    function resetExerciseDuplicateWarning() {
        isDuplicateExName = false;
        const warning = document.getElementById('exNameDuplicateWarning');
        const input = document.getElementById('exName');
        if (warning) warning.style.display = 'none';
        if (input) input.style.borderColor = '';
    }

    function checkExerciseDuplicate() {
        clearTimeout(exNameCheckTimer);
        const input = document.getElementById('exName');
        const warning = document.getElementById('exNameDuplicateWarning');
        const warnText = document.getElementById('exNameDuplicateText');
        if (!input || !warning || !warnText) return;

        const val = (input.value || '').trim();
        const excludeId = document.getElementById('exFormId').value || 0;
        const gymIdSelect = document.getElementById('exGymId');
        const gymId = gymIdSelect ? gymIdSelect.value : '';

        if (!val || val.length < 2) {
            warning.style.display = 'none';
            input.style.borderColor = '';
            isDuplicateExName = false;
            return;
        }

        exNameCheckTimer = setTimeout(() => {
            let url = 'index.php?page=exercises&action=check_duplicate&name=' + encodeURIComponent(val) + '&exclude_id=' + encodeURIComponent(excludeId);
            if (gymId) url += '&gym_id=' + encodeURIComponent(gymId);

            fetch(url)
                .then(res => res.json())
                .then(data => {
                    if (data.exists) {
                        isDuplicateExName = true;
                        warnText.textContent = data.message || 'An exercise with this name already exists.';
                        warning.style.display = 'flex';
                        input.style.borderColor = '#ef4444';
                    } else {
                        isDuplicateExName = false;
                        warning.style.display = 'none';
                        input.style.borderColor = '';
                    }
                })
                .catch(() => {
                    isDuplicateExName = false;
                });
        }, 250);
    }

    function openNewExerciseModal() {
        resetExerciseDuplicateWarning();
        document.getElementById('exForm').reset();
        document.getElementById('exFormAction').value = 'create';
        document.getElementById('exFormId').value = '';
        document.getElementById('exEquipment').value = '';
        if (document.getElementById('exCat')) document.getElementById('exCat').value = 'Strength';
        if (document.getElementById('exMuscle')) document.getElementById('exMuscle').value = '';
        if (document.getElementById('exDifficulty')) document.getElementById('exDifficulty').value = '1';
        if (document.getElementById('exGymId')) document.getElementById('exGymId').value = '0';
        const saveAddBtn = document.getElementById('exSaveAndAddBtn');
        if (saveAddBtn) saveAddBtn.style.display = '';
        const tplNotice = document.getElementById('exTemplateNotice');
        if (tplNotice) tplNotice.style.display = 'none';
        const retReq = document.getElementById('exReturnToRequests');
        if (retReq) retReq.value = '0';
        document.getElementById('exModalTitle').innerText = 'Add New Exercise';
        document.getElementById('exCurrentAnimContainer').style.display = 'none';
        document.getElementById('exPreviewVideo').style.display = 'none';
        document.getElementById('exPreviewImg').style.display = 'none';
        document.getElementById('exModal').showModal();
    }

    function editExercise(ex) {
        resetExerciseDuplicateWarning();
        document.getElementById('exForm').reset();
        document.getElementById('exFormAction').value = 'edit';
        document.getElementById('exModalTitle').innerText = 'Edit Exercise';
        const saveAddBtn = document.getElementById('exSaveAndAddBtn');
        if (saveAddBtn) saveAddBtn.style.display = 'none';
        const tplNotice = document.getElementById('exTemplateNotice');
        if (tplNotice) tplNotice.style.display = 'none';
        const retReq = document.getElementById('exReturnToRequests');
        if (retReq) retReq.value = '0';
        
        document.getElementById('exFormId').value = ex.exercise_id;
        document.getElementById('exName').value = ex.name;
        setSelectValueCaseInsensitive(document.getElementById('exCat'), ex.category || 'Strength');
        setSelectValueCaseInsensitive(document.getElementById('exMuscle'), ex.muscle_group || '');
        if (document.getElementById('exDifficulty')) {
            document.getElementById('exDifficulty').value = ex.difficulty_level || 1;
        }
        document.getElementById('exEquipment').value = ex.equipment || '';
        document.getElementById('exDesc').value = ex.description || '';
        if (document.getElementById('exSafetyNotes')) document.getElementById('exSafetyNotes').value = ex.safety_notes || '';
        if (document.getElementById('exContraindications')) document.getElementById('exContraindications').value = ex.contraindications || '';
        if (document.getElementById('exReferenceSource')) document.getElementById('exReferenceSource').value = ex.reference_source || '';
        if (document.getElementById('exMovementPattern')) document.getElementById('exMovementPattern').value = ex.movement_pattern || '';
        if (document.getElementById('exWorkoutPhase')) document.getElementById('exWorkoutPhase').value = ex.workout_phase || '';
        if (document.getElementById('exRequiresFam')) document.getElementById('exRequiresFam').checked = Number(ex.requires_equipment_familiarization || 0) === 1;
        
        var gymIdSelect = document.getElementById('exGymId');
        if (gymIdSelect) {
            gymIdSelect.value = (ex.gym_id && Number(ex.gym_id) > 0 && ex.gym_name) ? String(ex.gym_id) : '0';
        }

        const animContainer = document.getElementById('exCurrentAnimContainer');
        const animLink = document.getElementById('exCurrentAnimLink');
        const previewVideo = document.getElementById('exPreviewVideo');
        const previewImg = document.getElementById('exPreviewImg');
        const previewIframe = document.getElementById('exPreviewIframe');
        const previewError = document.getElementById('exPreviewError');
        const urlInput = document.getElementById('exAnimationUrlInput');

        const src = renderExerciseMediaPreview(ex.animation_url, {
            videoEl: previewVideo,
            imgEl: previewImg,
            iframeEl: previewIframe,
            errorEl: previewError
        });

        if (src) {
            const raw = ex.animation_url.trim();
            animLink.href = src;
            animContainer.style.display = 'block';
            urlInput.value = (raw.startsWith('http://') || raw.startsWith('https://')) ? raw : '';
        } else {
            animContainer.style.display = 'none';
            urlInput.value = '';
        }

        const exModal = document.getElementById('exModal');
        if (exModal) {
            if (!exModal.dataset.mediaCleanupBound) {
                exModal.dataset.mediaCleanupBound = '1';
                exModal.addEventListener('close', () => {
                    if (previewIframe) previewIframe.src = '';
                    if (previewVideo) { try { previewVideo.pause(); } catch(e) {} }
                });
            }
            exModal.showModal();
        }
    }

    // ── API Ninjas Modal & Import Client Logic ───────────────────
    let currentNinjaResults = [];
    let hasImportedAny = false;
    const csrfToken = <?= json_encode(csrf_token()) ?>;

    function openNinjaModal() {
        const statusEl = document.getElementById('ninjaImportStatus');
        if (statusEl) statusEl.innerText = '';
        hasImportedAny = false;
        const detailsModal = document.getElementById('exerciseDetailsModal');
        if (detailsModal) {
            detailsModal.addEventListener('click', function(e) {
                if (e.target === this) this.close();
            });
        }
        const modal = document.getElementById('ninjaModal');
        if (modal) {
            modal.showModal();
        } else {
            console.error('Modal #ninjaModal not found');
        }
    }

    function closeNinjaModal() {
        const modal = document.getElementById('ninjaModal');
        if (modal) {
            modal.close();
        }
        if (hasImportedAny) {
            window.location.reload();
        }
    }

    document.addEventListener('DOMContentLoaded', function() {
        const modal = document.getElementById('ninjaModal');
        if (modal) {
            modal.addEventListener('click', function(e) {
                if (e.target === this) {
                    closeNinjaModal();
                }
            });
        }
    });

    function quickNinjaFilter(muscle, type = '') {
        const muscleSelect = document.getElementById('ninjaSearchMuscle');
        const typeSelect = document.getElementById('ninjaSearchType');
        const nameInput = document.getElementById('ninjaSearchName');
        
        if (muscleSelect) muscleSelect.value = muscle;
        if (typeSelect) typeSelect.value = type;
        if (nameInput) nameInput.value = '';
        triggerNinjaSearch();
    }

    async function triggerNinjaSearch() {
        const name = (document.getElementById('ninjaSearchName').value || '').trim();
        const muscle = document.getElementById('ninjaSearchMuscle').value;
        const type = document.getElementById('ninjaSearchType').value;
        const difficulty = document.getElementById('ninjaSearchDifficulty').value;
        const gymEl = document.getElementById('ninjaGymSelect');
        const targetGymId = gymEl ? gymEl.value : '';

        const initialEl = document.getElementById('ninjaInitialState');
        const loadingEl = document.getElementById('ninjaLoadingState');
        const errorEl = document.getElementById('ninjaErrorState');
        const emptyEl = document.getElementById('ninjaEmptyState');
        const container = document.getElementById('ninjaCardsContainer');
        const batchBar = document.getElementById('ninjaBatchBar');

        initialEl.style.display = 'none';
        errorEl.style.display = 'none';
        emptyEl.style.display = 'none';
        container.innerHTML = '';
        batchBar.style.display = 'none';
        loadingEl.style.display = 'block';

        const params = new URLSearchParams({
            page: 'exercises',
            action: 'search_ninja',
            q: name,
            muscle: muscle,
            type: type,
            difficulty: difficulty,
            gym_id: targetGymId
        });

        try {
            const resp = await fetch('index.php?' + params.toString(), {
                headers: { 'Accept': 'application/json' }
            });
            const data = await resp.json();
            loadingEl.style.display = 'none';

            if (!data.success) {
                errorEl.style.display = 'block';
                document.getElementById('ninjaErrorMessage').innerText = data.error || 'Failed to search exercises.';
                if (data.rate_limited && data.retry_after) {
                    const btn = document.getElementById('ninjaSearchBtn');
                    if (btn) {
                        btn.disabled = true;
                        let left = parseInt(data.retry_after, 10);
                        const origHtml = btn.innerHTML;
                        const timer = setInterval(() => {
                            left--;
                            if (left <= 0) {
                                clearInterval(timer);
                                btn.disabled = false;
                                btn.innerHTML = origHtml;
                                errorEl.style.display = 'none';
                            } else {
                                btn.innerText = `Wait ${left}s`;
                            }
                        }, 1000);
                    }
                }
                return;
            }

            currentNinjaResults = data.exercises || [];
            if (currentNinjaResults.length === 0) {
                emptyEl.style.display = 'block';
                return;
            }

            renderNinjaResults(currentNinjaResults);
        } catch (err) {
            loadingEl.style.display = 'none';
            errorEl.style.display = 'block';
            document.getElementById('ninjaErrorMessage').innerText = 'Request error: ' + err.message;
        }
    }

    function renderNinjaResults(exercises) {
        const container = document.getElementById('ninjaCardsContainer');
        const batchBar = document.getElementById('ninjaBatchBar');
        const countSpan = document.getElementById('ninjaResultsCount');
        const selectAllCb = document.getElementById('ninjaSelectAll');

        container.innerHTML = '';
        batchBar.style.display = 'flex';
        countSpan.innerText = exercises.length + ' exercises found';
        if (selectAllCb) selectAllCb.checked = false;
        updateBatchImportButton();

        exercises.forEach((ex, idx) => {
            const card = document.createElement('div');
            card.className = 'ninja-card' + (ex.already_imported ? ' already-imported' : '');
            card.id = 'ninja-card-' + idx;

            let diffBadge = '';
            if (ex.difficulty_level === 1) {
                diffBadge = '<span class="ex-pill" style="background:rgba(34,197,94,0.15); color:#4ade80;">Beginner</span>';
            } else if (ex.difficulty_level === 2) {
                diffBadge = '<span class="ex-pill" style="background:rgba(234,179,8,0.15); color:#facc15;">Intermediate</span>';
            } else {
                diffBadge = '<span class="ex-pill" style="background:rgba(239,68,68,0.15); color:#f87171;">Expert</span>';
            }

            let equipBadge = '';
            if (ex.equipment) {
                equipBadge = `<span class="ex-pill" style="background:rgba(168,85,247,0.15); color:#c084fc;">${escapeHtml(ex.equipment)}</span>`;
            }

            const actionHtml = ex.already_imported 
                ? `<span class="badge" style="background:rgba(255,255,255,0.06); color:var(--muted); border:1px solid var(--line); font-size:12px; font-weight:600; padding:5px 10px; border-radius:6px; display:inline-flex; align-items:center; gap:4px;">✓ In Library</span>`
                : `<button type="button" class="btn btn-sm btn-primary" onclick="importSingleNinjaExercise(this, ${idx})" style="font-weight:700; border-radius:6px; padding:6px 14px; font-size:12px;">+ Import</button>`;

            const cbHtml = ex.already_imported 
                ? `<input type="checkbox" disabled style="width:16px; height:16px; opacity:0.3; cursor:not-allowed;">`
                : `<input type="checkbox" class="ninja-item-cb" data-idx="${idx}" onchange="updateBatchImportButton()" style="width:16px; height:16px; accent-color: var(--lime); cursor:pointer;">`;

            card.innerHTML = `
                <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px;">
                    <div style="display:flex; align-items:center; gap:10px;">
                        ${cbHtml}
                        <h4 style="margin:0; font-size:15px; font-weight:700; color:var(--ink);">${escapeHtml(ex.name)}</h4>
                    </div>
                    <div id="ninja-action-${idx}">
                        ${actionHtml}
                    </div>
                </div>

                <div class="ex-meta-group" style="margin-top:2px;">
                    <span class="ex-meta-tag">
                        <span class="ex-meta-label">Target:</span>
                        <span class="ex-meta-value">${escapeHtml(ex.muscle_group)}</span>
                    </span>
                    <span class="ex-meta-tag">
                        <span class="ex-meta-label">Type:</span>
                        <span class="ex-meta-value">${escapeHtml(ex.category)}</span>
                    </span>
                    ${ex.equipment ? `
                        <span class="ex-meta-tag">
                            <span class="ex-meta-label">Equip:</span>
                            <span class="ex-meta-value">${escapeHtml(ex.equipment)}</span>
                        </span>
                    ` : ''}
                    <span class="ex-meta-tag">
                        <span class="ex-meta-label">Level:</span>
                        <span class="ex-meta-value">${escapeHtml(ex.difficulty)}</span>
                    </span>
                </div>

                ${ex.description ? `
                    <details style="font-size:13px; color:var(--muted); line-height:1.5; margin-top:2px; background:rgba(0,0,0,0.15); border-radius:6px; padding:6px 10px;">
                        <summary style="cursor:pointer; font-weight:600; color:var(--ink); font-size:12px; outline:none;">Show Form Instructions</summary>
                        <p style="margin:8px 0 0; white-space:pre-wrap;">${escapeHtml(ex.description)}</p>
                    </details>
                ` : ''}
            `;

            container.appendChild(card);
        });
    }

    function toggleSelectAllNinja(cb) {
        const checkboxes = document.querySelectorAll('.ninja-item-cb');
        checkboxes.forEach(c => {
            if (!c.disabled) c.checked = cb.checked;
        });
        updateBatchImportButton();
    }

    function updateBatchImportButton() {
        const checked = document.querySelectorAll('.ninja-item-cb:checked');
        const countSpan = document.getElementById('ninjaSelectedCount');
        const btn = document.getElementById('ninjaBatchBtn');
        if (countSpan) countSpan.innerText = checked.length;
        if (btn) {
            btn.disabled = checked.length === 0;
            btn.style.opacity = checked.length === 0 ? '0.5' : '1';
        }
    }

    async function importSingleNinjaExercise(btn, idx) {
        const ex = currentNinjaResults[idx];
        if (!ex) return;

        const origText = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = 'Importing...';

        const gymEl = document.getElementById('ninjaGymSelect');
        const targetGymId = gymEl ? gymEl.value : '';

        const formData = new FormData();
        formData.append('csrf_token', csrfToken);
        formData.append('action', 'import_ninja');
        formData.append('gym_id', targetGymId);
        formData.append('name', ex.name);
        formData.append('category', ex.category);
        formData.append('muscle_group', ex.muscle_group);
        formData.append('equipment', ex.equipment || '');
        formData.append('difficulty_level', ex.difficulty_level || 1);
        formData.append('description', ex.description || '');

        try {
            const resp = await fetch('index.php?page=exercises', {
                method: 'POST',
                headers: { 'Accept': 'application/json' },
                body: formData
            });
            const data = await resp.json();

            if (data.success) {
                hasImportedAny = true;
                ex.already_imported = true;
                const actionWrap = document.getElementById('ninja-action-' + idx);
                if (actionWrap) {
                    actionWrap.innerHTML = `<span class="badge" style="background:rgba(132,204,22,0.15); color:#84cc16; border:1px solid rgba(132,204,22,0.3); font-size:12px; font-weight:600; padding:5px 10px; border-radius:6px; display:inline-flex; align-items:center; gap:4px;">✓ Imported</span>`;
                }
                const card = document.getElementById('ninja-card-' + idx);
                if (card) {
                    card.classList.add('already-imported');
                    const cb = card.querySelector('.ninja-item-cb');
                    if (cb) {
                        cb.checked = false;
                        cb.disabled = true;
                    }
                }
                updateBatchImportButton();
                document.getElementById('ninjaImportStatus').innerText = `✓ "${ex.name}" added to gym library!`;
            } else {
                btn.disabled = false;
                btn.innerHTML = origText;
                alert(data.error || 'Failed to import exercise.');
            }
        } catch (err) {
            btn.disabled = false;
            btn.innerHTML = origText;
            alert('Import error: ' + err.message);
        }
    }

    async function importBatchNinjaExercises() {
        const checked = Array.from(document.querySelectorAll('.ninja-item-cb:checked'));
        if (checked.length === 0) return;

        const btn = document.getElementById('ninjaBatchBtn');
        const origHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = 'Importing...';

        const gymEl = document.getElementById('ninjaGymSelect');
        const targetGymId = gymEl ? gymEl.value : '';

        const selectedItems = checked.map(c => {
            const idx = parseInt(c.dataset.idx, 10);
            return currentNinjaResults[idx];
        }).filter(Boolean);

        const formData = new FormData();
        formData.append('csrf_token', csrfToken);
        formData.append('action', 'batch_import_ninja');
        formData.append('gym_id', targetGymId);
        formData.append('exercises_json', JSON.stringify(selectedItems));

        try {
            const resp = await fetch('index.php?page=exercises', {
                method: 'POST',
                headers: { 'Accept': 'application/json' },
                body: formData
            });
            const data = await resp.json();

            if (data.success) {
                hasImportedAny = true;
                checked.forEach(c => {
                    const idx = parseInt(c.dataset.idx, 10);
                    if (currentNinjaResults[idx]) {
                        currentNinjaResults[idx].already_imported = true;
                    }
                    const actionWrap = document.getElementById('ninja-action-' + idx);
                    if (actionWrap) {
                        actionWrap.innerHTML = `<span class="badge" style="background:rgba(132,204,22,0.15); color:#84cc16; border:1px solid rgba(132,204,22,0.3); font-size:12px; font-weight:600; padding:5px 10px; border-radius:6px;">✓ Imported</span>`;
                    }
                    const card = document.getElementById('ninja-card-' + idx);
                    if (card) {
                        card.classList.add('already-imported');
                        c.checked = false;
                        c.disabled = true;
                    }
                });
                updateBatchImportButton();
                document.getElementById('ninjaImportStatus').innerText = data.message || `Imported ${data.imported_count} exercises!`;
            } else {
                alert(data.error || 'Failed to batch import.');
            }
        } catch (err) {
            alert('Batch import error: ' + err.message);
        } finally {
            btn.disabled = false;
            btn.innerHTML = origHtml;
        }
    }

    function escapeHtml(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
    </script>
    <?php
    render_footer();
}
