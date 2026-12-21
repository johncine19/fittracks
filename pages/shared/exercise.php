<?php
declare(strict_types=1);

// -----------------------------------------------------------------------
// Member physical profile helpers.
// Workout generation lives in pages/shared/workouts.php.
// -----------------------------------------------------------------------

function ensure_workout_location_column(PDO $pdo): bool
{
    static $checked = null;
    if ($checked !== null) {
        return $checked;
    }
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_profiles' AND COLUMN_NAME = 'workout_location'");
        $stmt->execute();
        if ((int) $stmt->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE member_profiles ADD COLUMN workout_location ENUM('home','gym') NOT NULL DEFAULT 'home' AFTER preferred_duration_mins");
        }
        $checked = true;
    } catch (Throwable) {
        $checked = false;
    }
    return $checked;
}

function resolve_member_workout_location(?array $profile): string
{
    $raw = strtolower(trim((string) ($profile['workout_location'] ?? '')));
    return $raw === 'gym' ? 'gym' : 'home';
}

/**
 * Built-in core Home Equipment checklist options (standardized identifier => display label).
 * Note: 'none' is a UI selection sentinel represented in DB by zero rows in `member_home_equipment`.
 *
 * @return array<string, string>
 */
function home_equipment_core_catalog(): array
{
    return [
        'none'             => 'No Equipment / Bodyweight Only',
        'dumbbells'        => 'Dumbbells',
        'resistance_bands' => 'Resistance Bands',
        'kettlebell'       => 'Kettlebell',
        'pull_up_bar'      => 'Pull-Up Bar',
        'weight_bench'     => 'Weight Bench',
        'barbell'          => 'Barbell',
        'weight_plates'    => 'Weight Plates',
        'jump_rope'        => 'Jump Rope',
        'exercise_mat'     => 'Exercise Mat',
        'stationary_bike'  => 'Stationary Bike',
        'treadmill'        => 'Treadmill',
    ];
}

/**
 * Normalizes any equipment name into a canonical snake_case identifier (<= 40 chars).
 */
function canonicalize_home_equipment_key(string $rawName): string
{
    $s = strtolower(trim($rawName));
    $s = preg_replace('/[^a-z0-9]+/', '_', $s) ?? $s;
    $s = trim($s, '_');
    if (strlen($s) > 40) {
        $s = rtrim(substr($s, 0, 40), '_');
    }
    return $s;
}

/**
 * Ensures the dynamic `home_equipment_catalog` table exists (TiDB & MySQL safe).
 */
function ensure_home_equipment_catalog_table(PDO $pdo): bool
{
    static $checked = null;
    if ($checked !== null) {
        return $checked;
    }
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'home_equipment_catalog'");
        $stmt->execute();
        if ((int) $stmt->fetchColumn() === 0) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS home_equipment_catalog (
                    equipment_key VARCHAR(40) NOT NULL PRIMARY KEY,
                    display_name VARCHAR(80) NOT NULL,
                    aliases_json TEXT DEFAULT NULL,
                    is_active TINYINT(1) NOT NULL DEFAULT 1,
                    activated_by INT UNSIGNED DEFAULT NULL,
                    activated_at TIMESTAMP NULL DEFAULT NULL,
                    deactivated_at TIMESTAMP NULL DEFAULT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY uq_home_eq_cat_display (display_name),
                    INDEX idx_home_eq_cat_active (is_active)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        }
        $checked = true;
    } catch (Throwable) {
        $checked = false;
    }
    return $checked;
}

/**
 * Internal cache holder for active dynamic home equipment rows.
 */
function _home_equipment_dynamic_cache(?array $set = null, bool $clear = false): ?array
{
    static $cache = null;
    if ($clear) {
        $cache = null;
        return null;
    }
    if ($set !== null) {
        $cache = $set;
    }
    return $cache;
}

function home_equipment_clear_catalog_cache(): void
{
    _home_equipment_dynamic_cache(null, true);
}

/**
 * Returns active dynamically-approved home equipment rows from `home_equipment_catalog`.
 *
 * @return array<string, array{equipment_key:string, display_name:string, aliases:string[], activated_by:?int, activated_at:?string}>
 */
function home_equipment_dynamic_rows(?PDO $pdo = null, bool $forceRefresh = false): array
{
    if (!$forceRefresh) {
        $cached = _home_equipment_dynamic_cache();
        if ($cached !== null) {
            return $cached;
        }
    }

    $rows = [];
    try {
        $pdo = $pdo ?? (function_exists('db') ? db() : null);
        if (!$pdo instanceof PDO || !ensure_home_equipment_catalog_table($pdo)) {
            return [];
        }
        $stmt = $pdo->query("
            SELECT equipment_key, display_name, aliases_json, activated_by, activated_at
            FROM home_equipment_catalog
            WHERE is_active = 1
            ORDER BY display_name ASC
        ");
        $core = home_equipment_core_catalog();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = canonicalize_home_equipment_key((string) ($r['equipment_key'] ?? ''));
            $lbl = trim((string) ($r['display_name'] ?? ''));
            if ($k === '' || $k === 'none' || $lbl === '' || isset($core[$k])) {
                continue;
            }
            $aliases = [];
            if (!empty($r['aliases_json'])) {
                $decoded = json_decode((string) $r['aliases_json'], true);
                if (is_array($decoded)) {
                    foreach ($decoded as $a) {
                        $aNorm = strtolower(trim((string) $a));
                        if ($aNorm !== '') {
                            $aliases[$aNorm] = true;
                        }
                    }
                }
            }
            $lblLower = strtolower(preg_replace('/\s+/', ' ', $lbl) ?? $lbl);
            $aliases[$lblLower] = true;
            $aliases[str_replace('_', ' ', $k)] = true;
            $aliases[$k] = true;
            // Basic singular/plural normalization
            if (str_ends_with($lblLower, 's') && strlen($lblLower) > 3) {
                $aliases[substr($lblLower, 0, -1)] = true;
            } else {
                $aliases[$lblLower . 's'] = true;
            }

            $rows[$k] = [
                'equipment_key' => $k,
                'display_name'  => $lbl,
                'aliases'       => array_keys($aliases),
                'activated_by'  => isset($r['activated_by']) ? (int) $r['activated_by'] : null,
                'activated_at'  => $r['activated_at'] ?? null,
            ];
        }
    } catch (Throwable) {
        return [];
    }

    _home_equipment_dynamic_cache($rows);
    return $rows;
}

/**
 * Matches a normalized lowercase equipment token against active dynamically-approved equipment.
 */
function home_equipment_match_dynamic_token(string $normalizedToken): ?string
{
    $t = strtolower(trim(preg_replace('/\s+/', ' ', $normalizedToken) ?? $normalizedToken));
    if ($t === '') {
        return null;
    }
    $tUnderscore = canonicalize_home_equipment_key($t);
    foreach (home_equipment_dynamic_rows() as $key => $info) {
        if ($key === $tUnderscore || in_array($t, $info['aliases'], true)) {
            return $key;
        }
    }
    return null;
}

/**
 * Canonical Home Equipment checklist options (standardized identifier => display label).
 * Merges the 12 core built-in options with all active admin-approved equipment in `home_equipment_catalog`.
 *
 * @return array<string, string>
 */
function home_equipment_catalog(?PDO $pdo = null, bool $forceRefresh = false): array
{
    $catalog = home_equipment_core_catalog();
    foreach (home_equipment_dynamic_rows($pdo, $forceRefresh) as $key => $info) {
        if (!isset($catalog[$key])) {
            $catalog[$key] = $info['display_name'];
        }
    }
    return $catalog;
}

/**
 * Persistable standardized equipment keys (excludes the UI-only 'none' sentinel).
 */
function home_equipment_allowed_keys(): array
{
    return array_values(array_filter(
        array_keys(home_equipment_catalog()),
        static fn(string $k): bool => $k !== 'none'
    ));
}

function ensure_home_equipment_table(PDO $pdo): bool
{
    static $checked = null;
    if ($checked !== null) {
        return $checked;
    }
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_home_equipment'");
        $stmt->execute();
        if ((int) $stmt->fetchColumn() === 0) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS member_home_equipment (
                    user_id INT UNSIGNED NOT NULL,
                    equipment_key VARCHAR(40) NOT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (user_id, equipment_key),
                    INDEX idx_home_equip_key (equipment_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        }
        $checked = true;
    } catch (Throwable) {
        $checked = false;
    }
    return $checked;
}

/**
 * Server-side validation and canonical normalization of submitted home equipment selections.
 * Rejects unsupported/manipulated values and conflicting 'none' + equipment combinations.
 *
 * @return array{valid:bool, equipment:string[], invalid:string[], error:?string}
 */
function validate_home_equipment_selection(mixed $rawInput): array
{
    $catalog = home_equipment_catalog();
    $allowedOrder = home_equipment_allowed_keys();

    if ($rawInput === null || $rawInput === '' || $rawInput === []) {
        return ['valid' => true, 'equipment' => [], 'invalid' => [], 'error' => null];
    }

    if (is_string($rawInput)) {
        $items = array_filter(array_map('trim', explode(',', $rawInput)), static fn(string $v): bool => $v !== '');
    } elseif (is_array($rawInput)) {
        $items = [];
        foreach ($rawInput as $val) {
            if (!is_scalar($val)) {
                return [
                    'valid' => false,
                    'equipment' => [],
                    'invalid' => ['(non-scalar)'],
                    'error' => 'Invalid equipment selection format.',
                ];
            }
            $s = trim((string) $val);
            if ($s !== '') {
                $items[] = $s;
            }
        }
    } else {
        return [
            'valid' => false,
            'equipment' => [],
            'invalid' => ['(invalid-type)'],
            'error' => 'Invalid equipment selection format.',
        ];
    }

    $invalid = [];
    $selectedMap = [];
    $hasNone = false;

    foreach ($items as $item) {
        $norm = strtolower(trim($item));
        if (!array_key_exists($norm, $catalog)) {
            $invalid[] = $item;
            continue;
        }
        if ($norm === 'none') {
            $hasNone = true;
            continue;
        }
        $selectedMap[$norm] = true;
    }

    if (!empty($invalid)) {
        return [
            'valid' => false,
            'equipment' => [],
            'invalid' => array_values(array_unique($invalid)),
            'error' => 'Unsupported home equipment selection detected. Please choose from the available options.',
        ];
    }

    if ($hasNone && !empty($selectedMap)) {
        return [
            'valid' => false,
            'equipment' => [],
            'invalid' => ['none'],
            'error' => 'No Equipment cannot be combined with other equipment selections.',
        ];
    }

    // Preserve canonical catalog order for deterministic change detection
    $normalized = [];
    foreach ($allowedOrder as $key) {
        if (isset($selectedMap[$key])) {
            $normalized[] = $key;
        }
    }

    return ['valid' => true, 'equipment' => $normalized, 'invalid' => [], 'error' => null];
}

/**
 * Fetches canonical sorted equipment keys saved for a member.
 * Empty array means bodyweight-only.
 *
 * @return string[]
 */
function get_member_home_equipment(int $userId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    if ($userId <= 0 || !ensure_home_equipment_table($pdo)) {
        return [];
    }

    $allowedOrder = home_equipment_allowed_keys();
    $allowedSet = array_flip($allowedOrder);

    try {
        $stmt = $pdo->prepare('SELECT equipment_key FROM member_home_equipment WHERE user_id = ?');
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $found = [];
        foreach ($rows as $rowKey) {
            $k = strtolower(trim((string) $rowKey));
            if (isset($allowedSet[$k])) {
                $found[$k] = true;
            }
        }
        $ordered = [];
        foreach ($allowedOrder as $key) {
            if (isset($found[$key])) {
                $ordered[] = $key;
            }
        }
        return $ordered;
    } catch (Throwable) {
        return [];
    }
}

/**
 * Validates and persists a member's home equipment selections, reporting whether they changed.
 *
 * @return array{changed:bool, previous:string[], current:string[]}
 */
function save_member_home_equipment(int $userId, mixed $rawSelection, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $validation = validate_home_equipment_selection($rawSelection);
    if (!$validation['valid']) {
        throw new InvalidArgumentException($validation['error'] ?? 'Invalid home equipment selection.');
    }

    $newKeys = $validation['equipment'];
    $previousKeys = get_member_home_equipment($userId, $pdo);
    $changed = ($previousKeys !== $newKeys);

    if ($changed && ensure_home_equipment_table($pdo)) {
        $startedTx = false;
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }
        try {
            $pdo->prepare('DELETE FROM member_home_equipment WHERE user_id = ?')->execute([$userId]);
            if (!empty($newKeys)) {
                $ins = $pdo->prepare('INSERT IGNORE INTO member_home_equipment (user_id, equipment_key) VALUES (?, ?)');
                foreach ($newKeys as $key) {
                    $ins->execute([$userId, $key]);
                }
            }
            if ($startedTx) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        member_profile($userId, true);
    }

    return [
        'changed'  => $changed,
        'previous' => $previousKeys,
        'current'  => $newKeys,
    ];
}

/**
 * Returns human-readable display labels for saved home equipment keys.
 *
 * @param string[] $equipmentKeys
 * @return string[]
 */
function format_home_equipment_labels(array $equipmentKeys): array
{
    $catalog = home_equipment_catalog();
    $labels = [];
    foreach ($equipmentKeys as $key) {
        $k = strtolower(trim((string) $key));
        if ($k !== 'none' && isset($catalog[$k])) {
            $labels[] = $catalog[$k];
        }
    }
    return !empty($labels) ? $labels : [$catalog['none']];
}

function format_home_equipment_summary(array $equipmentKeys): string
{
    return implode(', ', format_home_equipment_labels($equipmentKeys));
}

/**
 * Reusable visual thumbnail component for the Home Equipment Checklist (48x48px).
 * - 'none': returns empty string (text-only row for No Equipment / Bodyweight Only).
 * - Canonical equipment keys: renders local optimized WebP from `assets/images/home_equipment/<key>.webp`
 *   with an automatic inline SVG fallback if the asset is unavailable.
 */
function render_home_equipment_thumb(string $eqKey, string $eqLabel = ''): string
{
    $key = strtolower(trim($eqKey));

    if ($key === 'none') {
        return '';
    }

    $allowed = home_equipment_allowed_keys();
    $fallbackSvg = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">'
        . '<path d="M6.5 6.5h11"/><path d="M6.5 17.5h11"/>'
        . '<path d="M3 10v4"/><path d="M21 10v4"/>'
        . '<path d="M6 8v8"/><path d="M18 8v8"/>'
        . '</svg>';

    if (!in_array($key, $allowed, true)) {
        return '<span class="heq-thumb heq-thumb-fallback-wrap" aria-hidden="true">' . $fallbackSvg . '</span>';
    }

    $candidates = [
        'assets/uploads/home_equipment/' . $key . '.webp',
        'assets/images/home_equipment/' . $key . '.webp',
    ];
    $assetRelPath = null;
    foreach ($candidates as $rel) {
        $abs = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (is_file($abs)) {
            $assetRelPath = $rel . '?v=' . (@filemtime($abs) ?: 1);
            break;
        }
    }
    if ($assetRelPath === null) {
        return '<span class="heq-thumb heq-thumb-fallback-wrap" aria-hidden="true">' . $fallbackSvg . '</span>';
    }
    return '<span class="heq-thumb" aria-hidden="true">'
        . '<img class="heq-thumb-img" src="' . h($assetRelPath) . '" alt="" width="48" height="48" loading="lazy" decoding="async" '
        . 'onerror="this.style.display=\'none\'; if (this.nextElementSibling) this.nextElementSibling.style.display=\'inline-flex\';">'
        . '<span class="heq-thumb-fallback" style="display:none;">' . $fallbackSvg . '</span>'
        . '</span>';
}

/**
 * Deterministic synonym & common-typo map for searchable home equipment autocomplete.
 * Maps canonical equipment key => list of lowercase aliases/synonyms/common typos.
 *
 * @return array<string, string[]>
 */
function home_equipment_synonym_map(): array
{
    $map = [
        'none' => [
            'none', 'no equipment', 'bodyweight', 'body weight', 'bodyweight only',
            'nothing', 'zero equipment', 'calisthenics', 'floor only',
        ],
        'dumbbells' => [
            'dumbbell', 'dumbbells', 'dumbell', 'dumbells', 'dumbel', 'db',
            'hand weight', 'hand weights', 'free weight', 'free weights',
            'adjustable dumbbell', 'adjustable dumbbells', 'hex dumbbell', 'hex dumbbells',
        ],
        'resistance_bands' => [
            'resistance band', 'resistance bands', 'band', 'bands', 'loop band', 'loop bands',
            'exercise band', 'exercise bands', 'elastic band', 'elastic bands',
            'booty band', 'glute band', 'pull up band', 'theraband', 'thera band', 'tube band', 'rubber band',
        ],
        'kettlebell' => [
            'kettlebell', 'kettlebells', 'kettle bell', 'kettle bells', 'ketelbell', 'ketlebell', 'kb',
        ],
        'pull_up_bar' => [
            'pull up bar', 'pull-up bar', 'pullup bar', 'chin up bar', 'chin-up bar', 'chinup bar',
            'doorway bar', 'doorway pull up bar', 'door pull up bar', 'pullup', 'pull up',
        ],
        'weight_bench' => [
            'weight bench', 'bench', 'flat bench', 'incline bench', 'decline bench',
            'adjustable bench', 'workout bench', 'exercise bench', 'gym bench', 'fid bench',
        ],
        'barbell' => [
            'barbell', 'barbells', 'barbel', 'olympic bar', 'olympic barbell',
            'standard barbell', 'straight bar', 'long bar', 'weight bar',
        ],
        'weight_plates' => [
            'weight plate', 'weight plates', 'plate', 'plates', 'bumper plate', 'bumper plates',
            'barbell plate', 'barbell plates', 'iron plate', 'iron plates', 'weight disc', 'weight discs',
        ],
        'jump_rope' => [
            'jump rope', 'jumping rope', 'skipping rope', 'skip rope', 'speed rope', 'jumprope',
        ],
        'exercise_mat' => [
            'exercise mat', 'yoga mat', 'fitness mat', 'workout mat', 'pilates mat',
            'floor mat', 'gym mat', 'stretching mat', 'mat',
        ],
        'stationary_bike' => [
            'stationary bike', 'exercise bike', 'spin bike', 'indoor bike',
            'indoor cycle', 'cycling bike', 'recumbent bike', 'upright bike', 'peloton', 'bike',
        ],
        'treadmill' => [
            'treadmill', 'tredmill', 'treadmil', 'running machine', 'walking pad', 'walkpad', 'jogging machine',
        ],
    ];
    foreach (home_equipment_dynamic_rows() as $dynKey => $info) {
        if (!isset($map[$dynKey])) {
            $map[$dynKey] = $info['aliases'];
        }
    }
    return $map;
}

/**
 * Internal helper: resolves a single normalized equipment phrase (no slash/compound split)
 * against canonical keys, display labels, synonyms, and safe Levenshtein typo distance.
 *
 * @param array<string, string> $catalog
 * @param array<string, string[]> $synonyms
 * @return array{matched:bool, key:?string, label:?string, match_type:string}
 */
function _resolve_single_home_equipment_phrase(string $rawPhrase, array $catalog, array $synonyms): array
{
    $norm = strtolower(trim($rawPhrase));
    $norm = preg_replace('/[^a-z0-9\s\-_]/', '', $norm) ?? $norm;
    $norm = trim((string) (preg_replace('/\s+/', ' ', $norm) ?? $norm));

    if ($norm === '') {
        return ['matched' => false, 'key' => null, 'label' => null, 'match_type' => 'none'];
    }

    // 1. Exact key or display label match
    $underscored = str_replace([' ', '-'], '_', $norm);
    if (isset($catalog[$underscored])) {
        return ['matched' => true, 'key' => $underscored, 'label' => $catalog[$underscored], 'match_type' => 'exact'];
    }
    foreach ($catalog as $k => $lbl) {
        if (strtolower($lbl) === $norm) {
            return ['matched' => true, 'key' => $k, 'label' => $lbl, 'match_type' => 'exact'];
        }
    }

    // 2. Exact synonym match
    foreach ($synonyms as $k => $aliasList) {
        if (!isset($catalog[$k])) {
            continue;
        }
        foreach ($aliasList as $alias) {
            if ($alias === $norm) {
                return ['matched' => true, 'key' => $k, 'label' => $catalog[$k], 'match_type' => 'synonym'];
            }
        }
    }

    // 3. Safe typo match via Levenshtein distance (only for inputs >= 5 chars, max distance 2, never ambiguous)
    if (strlen($norm) >= 5) {
        $bestKey = null;
        $bestDist = 99;
        $maxDist = strlen($norm) >= 8 ? 2 : 1;

        foreach ($synonyms as $k => $aliasList) {
            if (!isset($catalog[$k])) {
                continue;
            }
            foreach ($aliasList as $alias) {
                if (strlen($alias) < 4) {
                    continue;
                }
                if (abs(strlen($alias) - strlen($norm)) > $maxDist) {
                    continue;
                }
                $dist = levenshtein($norm, $alias);
                if ($dist <= $maxDist && $dist < $bestDist) {
                    $bestDist = $dist;
                    $bestKey = $k;
                }
            }
        }
        if ($bestKey !== null) {
            return ['matched' => true, 'key' => $bestKey, 'label' => $catalog[$bestKey], 'match_type' => 'typo'];
        }
    }

    return ['matched' => false, 'key' => null, 'label' => null, 'match_type' => 'none'];
}

/**
 * Resolves a user-typed equipment string against canonical home equipment keys using
 * exact key/label match, synonym map, compound/slash alias normalization
 * (e.g. "Stationary / Exercise Bike" -> "stationary_bike"), and safe Levenshtein typo matching.
 *
 * @return array{matched:bool, key:?string, label:?string, match_type:string}
 */
function resolve_home_equipment_query(string $rawText): array
{
    $catalog = home_equipment_catalog();
    $synonyms = home_equipment_synonym_map();

    $trimmed = trim($rawText);
    if ($trimmed === '') {
        return ['matched' => false, 'key' => null, 'label' => null, 'match_type' => 'none'];
    }

    // Direct match first
    $direct = _resolve_single_home_equipment_phrase($trimmed, $catalog, $synonyms);
    if ($direct['matched']) {
        return $direct;
    }

    // Compound / slash-separated alias normalization (e.g. "Stationary / Exercise Bike", "Pull-Up / Chin-Up Bar")
    // Only resolves when ALL segments unambiguously map to the SAME canonical key (never collapses two different items).
    if (preg_match('/[\/\|,&]|\bor\b/i', $trimmed)) {
        $rawParts = preg_split('/\s*(?:\/|\||,|&|\bor\b)\s*/i', $trimmed) ?: [];
        $parts = array_values(array_filter(array_map('trim', $rawParts), static fn(string $s): bool => $s !== ''));

        if (count($parts) >= 2) {
            // Detect shared trailing head noun from the last segment (e.g. "Stationary" + "Exercise Bike" -> head "bike")
            $lastWords = preg_split('/\s+/', strtolower($parts[count($parts) - 1])) ?: [];
            $sharedHead = count($lastWords) >= 2 ? end($lastWords) : '';

            $matchedKeys = [];
            $allResolved = true;

            foreach ($parts as $part) {
                $segRes = _resolve_single_home_equipment_phrase($part, $catalog, $synonyms);
                if (!$segRes['matched'] && $sharedHead !== '' && !str_contains(strtolower($part), $sharedHead)) {
                    $segRes = _resolve_single_home_equipment_phrase($part . ' ' . $sharedHead, $catalog, $synonyms);
                }
                if (!$segRes['matched'] || $segRes['key'] === null) {
                    $allResolved = false;
                    break;
                }
                $matchedKeys[$segRes['key']] = true;
            }

            if ($allResolved && count($matchedKeys) === 1) {
                $canonicalKey = (string) array_key_first($matchedKeys);
                return [
                    'matched'    => true,
                    'key'        => $canonicalKey,
                    'label'      => $catalog[$canonicalKey] ?? ucwords(str_replace('_', ' ', $canonicalKey)),
                    'match_type' => 'alias_normalized',
                ];
            }
        }
    }

    return ['matched' => false, 'key' => null, 'label' => null, 'match_type' => 'none'];
}

function ensure_home_equipment_requests_table(PDO $pdo): bool
{
    static $checked = null;
    if ($checked !== null) {
        return $checked;
    }
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'home_equipment_requests'");
        $stmt->execute();
        if ((int) $stmt->fetchColumn() === 0) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS home_equipment_requests (
                    request_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    user_id INT UNSIGNED NOT NULL,
                    requested_name VARCHAR(80) NOT NULL,
                    normalized_name VARCHAR(80) NOT NULL,
                    status ENUM('pending', 'reviewed', 'added', 'declined') NOT NULL DEFAULT 'pending',
                    admin_notes VARCHAR(255) DEFAULT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY uq_user_norm_equip_req (user_id, normalized_name),
                    INDEX idx_home_eq_req_status (status, normalized_name)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        }
        $checked = true;
    } catch (Throwable) {
        $checked = false;
    }
    return $checked;
}

/**
 * Logs a member's request for unsupported home equipment (or returns the matched supported equipment
 * if the typed term matches an existing item via synonym/typo resolution).
 *
 * @return array{ok:bool, status:string, message:string, matched_key?:string, matched_label?:string, requested_name?:string}
 */
function log_home_equipment_request(int $userId, string $rawName, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $trimmedRaw = trim($rawName);
    if (preg_match('/[<>]/', $trimmedRaw)) {
        return [
            'ok' => false,
            'status' => 'invalid',
            'message' => 'Please use only letters, numbers, spaces, or hyphens for the equipment name.',
        ];
    }

    $clean = trim(strip_tags($trimmedRaw));
    $clean = preg_replace('/\s+/', ' ', $clean) ?? $clean;

    if (strlen($clean) < 2 || strlen($clean) > 80) {
        return [
            'ok' => false,
            'status' => 'invalid',
            'message' => 'Please enter an equipment name between 2 and 80 characters.',
        ];
    }

    if (!preg_match('/^[A-Za-z0-9\s\-\/&]+$/', $clean)) {
        return [
            'ok' => false,
            'status' => 'invalid',
            'message' => 'Please use only letters, numbers, spaces, or hyphens for the equipment name.',
        ];
    }

    // Check if it already maps to a supported catalog item via exact/synonym/typo matching
    $resolved = resolve_home_equipment_query($clean);
    if ($resolved['matched'] && $resolved['key'] !== null) {
        return [
            'ok' => true,
            'status' => 'matched',
            'matched_key' => $resolved['key'],
            'matched_label' => (string) $resolved['label'],
            'message' => 'Matched "' . $clean . '" to supported equipment: ' . $resolved['label'] . '.',
        ];
    }

    if (!ensure_home_equipment_requests_table($pdo)) {
        return [
            'ok' => false,
            'status' => 'error',
            'message' => 'Unable to log equipment request right now. Please try again later.',
        ];
    }

    $normalized = strtolower($clean);
    $displayClean = ucwords($normalized);

    // Cap pending requests per member to prevent spam
    $pendingCount = (int) scalar(
        'SELECT COUNT(*) FROM home_equipment_requests WHERE user_id = ? AND status = "pending"',
        [$userId]
    );
    $alreadyExists = (bool) scalar(
        'SELECT 1 FROM home_equipment_requests WHERE user_id = ? AND normalized_name = ? LIMIT 1',
        [$userId, $normalized]
    );
    if (!$alreadyExists && $pendingCount >= 15) {
        return [
            'ok' => false,
            'status' => 'limit',
            'message' => 'You have reached the maximum of 15 pending equipment requests.',
        ];
    }

    $stmt = $pdo->prepare('
        INSERT INTO home_equipment_requests (user_id, requested_name, normalized_name, status)
        VALUES (?, ?, ?, "pending")
        ON DUPLICATE KEY UPDATE
            requested_name = VALUES(requested_name),
            updated_at = CURRENT_TIMESTAMP
    ');
    $stmt->execute([$userId, $displayClean, $normalized]);
    $reqId = (int) scalar(
        'SELECT request_id FROM home_equipment_requests WHERE user_id = ? AND normalized_name = ? LIMIT 1',
        [$userId, $normalized]
    );

    // Notify active Platform Admins on genuinely new requests (no duplicate spam on repeat submissions)
    if (!$alreadyExists && function_exists('notify_user')) {
        try {
            $memberRow = query_one('SELECT first_name, last_name FROM users WHERE user_id = ? LIMIT 1', [$userId]);
            $memberName = trim((string) (($memberRow['first_name'] ?? '') . ' ' . ($memberRow['last_name'] ?? '')));
            if ($memberName === '') {
                $memberName = 'A member';
            }
            $totalDemand = (int) scalar(
                'SELECT COUNT(DISTINCT user_id) FROM home_equipment_requests WHERE normalized_name = ?',
                [$normalized]
            );
            $demandText = $totalDemand === 1 ? '1 member requesting' : ($totalDemand . ' members requesting');
            $adminRows = query_all('SELECT user_id FROM users WHERE role = "platform_admin" AND status = "active"');
            foreach ($adminRows as $ar) {
                $adminUid = (int) ($ar['user_id'] ?? 0);
                if ($adminUid > 0) {
                    notify_user(
                        $adminUid,
                        'system',
                        'New Home Equipment Request',
                        "{$memberName} requested \"{$displayClean}\" for the Home Equipment catalog ({$demandText}). Review it in Exercises -> Member Home Equipment Requests.",
                        $reqId > 0 ? $reqId : null
                    );
                }
            }
        } catch (Throwable) {
            // Non-fatal: request is already logged
        }
    }

    return [
        'ok' => true,
        'status' => $alreadyExists ? 'already_requested' : 'requested',
        'request_id' => $reqId,
        'requested_name' => $displayClean,
        'message' => $alreadyExists
            ? '"' . $displayClean . '" is already on your requested list. Your workout plan will use your other selected equipment and bodyweight until it is added.'
            : 'Requested "' . $displayClean . '" for future catalog updates! Your workout plan will use your other selected equipment and bodyweight for now.',
    ];
}

/**
 * Allows a member to cancel one of their own pending/reviewed home equipment requests.
 * Never affects other members' requests or already-activated catalog equipment.
 *
 * @return array{ok:bool, status:string, message:string, remaining_count?:int}
 */
function cancel_home_equipment_request(int $userId, int $requestId = 0, string $rawName = '', ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    if ($userId <= 0 || !ensure_home_equipment_requests_table($pdo)) {
        return [
            'ok' => false,
            'status' => 'error',
            'message' => 'Unable to cancel equipment request right now.',
        ];
    }

    $row = null;
    if ($requestId > 0) {
        $stmt = $pdo->prepare('
            SELECT request_id, requested_name, status
            FROM home_equipment_requests
            WHERE request_id = ? AND user_id = ?
            LIMIT 1
        ');
        $stmt->execute([$requestId, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } elseif (trim($rawName) !== '') {
        $norm = strtolower(trim(preg_replace('/\s+/', ' ', strip_tags($rawName)) ?? $rawName));
        $stmt = $pdo->prepare('
            SELECT request_id, requested_name, status
            FROM home_equipment_requests
            WHERE normalized_name = ? AND user_id = ?
            LIMIT 1
        ');
        $stmt->execute([$norm, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if (!$row) {
        return [
            'ok' => false,
            'status' => 'not_found',
            'message' => 'Equipment request not found.',
        ];
    }

    $curStatus = strtolower((string) ($row['status'] ?? ''));
    if (!in_array($curStatus, ['pending', 'reviewed'], true)) {
        return [
            'ok' => false,
            'status' => 'not_cancellable',
            'message' => 'This request can no longer be cancelled.',
        ];
    }

    $del = $pdo->prepare('DELETE FROM home_equipment_requests WHERE request_id = ? AND user_id = ? AND status IN ("pending", "reviewed")');
    $del->execute([(int) $row['request_id'], $userId]);

    $remaining = (int) scalar(
        'SELECT COUNT(*) FROM home_equipment_requests WHERE user_id = ? AND status IN ("pending", "reviewed")',
        [$userId]
    );

    return [
        'ok' => true,
        'status' => 'cancelled',
        'requested_name' => (string) $row['requested_name'],
        'remaining_count' => $remaining,
        'message' => 'Cancelled your request for "' . $row['requested_name'] . '".',
    ];
}

/**
 * Fetches a member's pending/reviewed home equipment requests for UI visibility.
 *
 * @return array<int, array<string, mixed>>
 */
function get_member_home_equipment_requests(int $userId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    if ($userId <= 0 || !ensure_home_equipment_requests_table($pdo)) {
        return [];
    }
    try {
        $stmt = $pdo->prepare('
            SELECT request_id, requested_name, status, created_at
            FROM home_equipment_requests
            WHERE user_id = ? AND status IN ("pending", "reviewed")
            ORDER BY created_at DESC
            LIMIT 10
        ');
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }
}

/**
 * Normalizes a single equipment token against core home equipment, active dynamic home equipment,
 * and an optional candidate equipment key/aliases being evaluated for activation.
 */
function _resolve_home_readiness_token(string $rawToken, string $candidateKey = '', array $candidateAliases = []): ?string
{
    $t = strtolower(trim(preg_replace('/\s+/', ' ', $rawToken) ?? $rawToken));
    if ($t === '') {
        return null;
    }

    // Core built-in home equipment + bodyweight
    $coreMatch = match ($t) {
        'bodyweight', 'body weight', 'none', 'no equipment', 'wall' => '__bodyweight__',
        'dumbbell', 'dumbbells', 'db' => 'dumbbells',
        'resistance band', 'resistance bands', 'band', 'bands', 'loop band', 'loop bands' => 'resistance_bands',
        'kettlebell', 'kettlebells', 'kb' => 'kettlebell',
        'pull-up bar', 'pull up bar', 'pullup bar', 'chin-up bar', 'chin up bar' => 'pull_up_bar',
        'weight bench', 'bench', 'flat bench', 'incline bench', 'decline bench', 'adjustable bench' => 'weight_bench',
        'barbell', 'barbells', 'olympic barbell', 'standard barbell' => 'barbell',
        'weight plate', 'weight plates', 'plate', 'plates', 'bumper plate', 'bumper plates' => 'weight_plates',
        'jump rope', 'jumping rope', 'skipping rope' => 'jump_rope',
        'exercise mat', 'yoga mat', 'fitness mat', 'mat' => 'exercise_mat',
        'stationary bike', 'exercise bike', 'spin bike', 'indoor bike' => 'stationary_bike',
        'treadmill' => 'treadmill',
        default => null,
    };
    if ($coreMatch !== null) {
        return $coreMatch;
    }

    // Candidate equipment being evaluated for readiness/activation
    if ($candidateKey !== '') {
        $tKey = canonicalize_home_equipment_key($t);
        if ($tKey === $candidateKey || in_array($t, $candidateAliases, true)) {
            return $candidateKey;
        }
    }

    // Active dynamically-approved home equipment
    return home_equipment_match_dynamic_token($t);
}

/**
 * Validates strict multi-equipment and safety prerequisites for loaded barbell squat rack exercises.
 *
 * Rules:
 *  - Any squat exercise that uses a squat rack / half squat rack / power rack (and is not explicitly
 *    an unloaded / empty-bar / bodyweight exercise) MUST:
 *      1. Explicitly require ALL THREE: the rack key, `barbell`, AND `weight_plates` (AND logic).
 *         Selecting a rack alone must never assume barbell, plates, or safety accessories are owned.
 *      2. Require `requires_equipment_familiarization = 1`.
 *      3. Include explicit safety-arm / spotter-arm guidance in `safety_notes`.
 *
 * @param array<string, mixed> $ex
 * @param string[] $requiredKeys Canonical equipment keys required by one satisfiable option
 * @return array{valid:bool, reasons:string[]}
 */
function validate_loaded_rack_squat_prerequisites(array $ex, array $requiredKeys): array
{
    $nameLower = strtolower(trim((string) ($ex['name'] ?? '')));
    $equipLower = strtolower(trim((string) ($ex['equipment'] ?? '')));
    $safetyLower = strtolower(trim((string) ($ex['safety_notes'] ?? '')));

    $isSquat = str_contains($nameLower, 'squat');
    $isUnloaded = str_contains($nameLower, 'unloaded')
        || str_contains($nameLower, 'empty bar')
        || str_contains($nameLower, 'bodyweight');

    $hasRackKey = false;
    foreach ($requiredKeys as $rk) {
        if (str_contains($rk, 'rack')) {
            $hasRackKey = true;
            break;
        }
    }
    $mentionsRack = $hasRackKey || str_contains($equipLower, 'rack');

    if (!$isSquat || $isUnloaded || !$mentionsRack) {
        return ['valid' => true, 'reasons' => []];
    }

    $reasons = [];
    $keySet = array_flip($requiredKeys);

    if (!$hasRackKey || !isset($keySet['barbell']) || !isset($keySet['weight_plates'])) {
        $reasons[] = 'loaded_rack_squat_requires_rack_barbell_and_plates';
    }
    if ((int) ($ex['requires_equipment_familiarization'] ?? 0) !== 1) {
        $reasons[] = 'loaded_rack_squat_requires_familiarization';
    }
    if (!preg_match('/safety\s*(arm|arms|bar|bars|pin|pins|catch|catches)|spotter\s*(arm|arms)/i', $safetyLower)) {
        $reasons[] = 'loaded_rack_squat_requires_safety_arms_guidance';
    }

    return [
        'valid'   => empty($reasons),
        'reasons' => $reasons,
    ];
}

/**
 * Evaluates whether a single `exercises` row is strictly eligible to count toward
 * Home Equipment catalog readiness for `$targetKey`.
 *
 * Checks:
 *  - Global platform catalog (`gym_id = 0`)
 *  - Valid non-empty name, category, muscle_group, difficulty (1..3)
 *  - Valid execution instructions (`description` >= 15 chars), `safety_notes`, and `reference_source`
 *  - Valid normalized home-eligible equipment requirement that explicitly includes `$targetKey`
 *    and contains no unknown/gym-only/outdoor tokens in that requirement option
 *  - Loaded barbell squat rack exercises enforce Rack + Barbell + Weight Plates + safety arms + familiarization
 *
 * @return array{eligible:bool, matches_equipment:bool, reasons:string[]}
 */
function evaluate_exercise_home_equipment_readiness(array $ex, string $targetKey, array $targetAliases = []): array
{
    $reasons = [];
    $isGlobal = ((int) ($ex['gym_id'] ?? -1) === 0);
    if (!$isGlobal) {
        $reasons[] = 'not_global';
    }

    $equipRaw = trim((string) ($ex['equipment'] ?? ''));
    $matchesEquipment = false;
    $hasValidHomeOptionWithTarget = false;
    $rackSafetyReasons = [];

    if ($equipRaw !== '') {
        $alternatives = preg_split('/\s*\/\s*/', $equipRaw) ?: [$equipRaw];
        foreach ($alternatives as $alt) {
            $alt = trim($alt);
            if ($alt === '') {
                continue;
            }
            $parts = preg_split('/\s*(?:,|\+|&)\s*/', $alt) ?: [$alt];
            $optValid = true;
            $optIncludesTarget = false;
            $hasAnyToken = false;
            $optKeys = [];

            foreach ($parts as $part) {
                $part = trim($part);
                if ($part === '' || preg_match('/\(\s*optional\s*\)/i', $part)) {
                    continue;
                }
                $hasAnyToken = true;
                $tokKey = _resolve_home_readiness_token($part, $targetKey, $targetAliases);
                if ($tokKey === $targetKey) {
                    $matchesEquipment = true;
                    $optIncludesTarget = true;
                }
                if ($tokKey === null) {
                    $optValid = false;
                } elseif ($tokKey !== '__bodyweight__') {
                    $optKeys[$tokKey] = true;
                }
            }

            if ($optValid && $hasAnyToken && $optIncludesTarget) {
                $rackCheck = validate_loaded_rack_squat_prerequisites($ex, array_keys($optKeys));
                if (!$rackCheck['valid']) {
                    $rackSafetyReasons = array_values(array_unique(array_merge($rackSafetyReasons, $rackCheck['reasons'])));
                } else {
                    $hasValidHomeOptionWithTarget = true;
                }
            }
        }
    }

    if (!$matchesEquipment) {
        return ['eligible' => false, 'matches_equipment' => false, 'reasons' => ['equipment_mismatch']];
    }
    if (!empty($rackSafetyReasons) && !$hasValidHomeOptionWithTarget) {
        $reasons = array_merge($reasons, $rackSafetyReasons);
    } elseif (!$hasValidHomeOptionWithTarget) {
        $reasons[] = 'invalid_or_gym_only_equipment_combo';
    }

    // Valid name
    if (trim((string) ($ex['name'] ?? '')) === '') {
        $reasons[] = 'missing_name';
    }

    // Valid category
    $validCategories = ['strength', 'core', 'cardio', 'flexibility', 'mobility', 'functional', 'stretching'];
    $cat = strtolower(trim((string) ($ex['category'] ?? '')));
    if (!in_array($cat, $validCategories, true)) {
        $reasons[] = 'invalid_category';
    }

    // Valid muscle group
    if (trim((string) ($ex['muscle_group'] ?? '')) === '') {
        $reasons[] = 'missing_muscle_group';
    }

    // Valid difficulty level
    $diff = (int) ($ex['difficulty_level'] ?? 0);
    if ($diff < 1 || $diff > 3) {
        $reasons[] = 'invalid_difficulty';
    }

    // Execution instructions, safety notes, and credible reference source
    if (strlen(trim((string) ($ex['description'] ?? ''))) < 15) {
        $reasons[] = 'incomplete_instructions';
    }
    if (trim((string) ($ex['safety_notes'] ?? '')) === '') {
        $reasons[] = 'missing_safety_notes';
    }
    if (trim((string) ($ex['reference_source'] ?? '')) === '') {
        $reasons[] = 'missing_reference_source';
    }

    // Validate explicit classification overrides (if provided) and resolved pattern/phase
    $rawPattern = isset($ex['movement_pattern']) ? (string) $ex['movement_pattern'] : null;
    $rawPhase = isset($ex['workout_phase']) ? (string) $ex['workout_phase'] : null;
    $classVal = validate_exercise_classification($rawPattern, $rawPhase);
    if (!$classVal['valid']) {
        $reasons[] = 'invalid_classification_override';
    } elseif (function_exists('classify_exercise_role')) {
        $resolved = classify_exercise_role($ex);
        $validPatterns = exercise_movement_pattern_options();
        $validPhases = exercise_workout_phase_options();
        if (!isset($validPatterns[$resolved['pattern'] ?? '']) || !isset($validPhases[$resolved['phase'] ?? ''])) {
            $reasons[] = 'unresolved_classification';
        }
    }

    return [
        'eligible' => empty($reasons),
        'matches_equipment' => true,
        'reasons' => $reasons,
    ];
}

/**
 * Computes catalog readiness for a requested or active home equipment item.
 *
 * @return array{equipment_key:string, display_name:string, eligible_count:int, eligible_ids:int[], incomplete_count:int, status:string, already_supported:bool}
 */
function get_home_equipment_readiness(string $displayNameOrKey, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $displayName = trim($displayNameOrKey);
    $normLower = strtolower(preg_replace('/\s+/', ' ', $displayName) ?? $displayName);

    // Normalize aliases (including compound variants like "Stationary / Exercise Bike") to canonical key first
    $resolvedAlias = resolve_home_equipment_query($displayName);
    if ($resolvedAlias['matched'] && !empty($resolvedAlias['key']) && $resolvedAlias['key'] !== 'none') {
        $canonicalKey = (string) $resolvedAlias['key'];
        $resolvedLabel = (string) ($resolvedAlias['label'] ?? ucwords($normLower));
    } else {
        $canonicalKey = canonicalize_home_equipment_key($displayName);
        $resolvedLabel = $displayName !== '' ? ucwords($normLower) : '';
    }

    $aliases = [$normLower, strtolower($resolvedLabel), str_replace('_', ' ', $canonicalKey), $canonicalKey];
    if (str_ends_with($normLower, 's') && strlen($normLower) > 3) {
        $aliases[] = substr($normLower, 0, -1);
    } else {
        $aliases[] = $normLower . 's';
    }
    $aliases = array_values(array_unique(array_filter($aliases)));

    $catalog = home_equipment_catalog($pdo);
    $coreCatalog = home_equipment_core_catalog();
    $alreadySupported = ($canonicalKey !== '' && isset($catalog[$canonicalKey]));
    $isCoreSupported = ($canonicalKey !== '' && isset($coreCatalog[$canonicalKey]));

    $eligibleIds = [];
    $incompleteCount = 0;
    $incompleteReasonLabels = [];

    $reasonLabelMap = [
        'loaded_rack_squat_requires_rack_barbell_and_plates' => 'needs Rack + Barbell + Weight Plates',
        'loaded_rack_squat_requires_familiarization'         => 'needs Familiarization toggle',
        'loaded_rack_squat_requires_safety_arms_guidance'    => 'needs safety-arms note',
        'invalid_or_gym_only_equipment_combo'                => 'has unsupported/gym-only equipment',
        'incomplete_instructions'                            => 'needs instructions',
        'missing_safety_notes'                               => 'needs safety notes',
        'missing_reference_source'                           => 'needs reference source',
        'invalid_category'                                   => 'invalid category',
        'missing_muscle_group'                               => 'needs muscle group',
        'invalid_difficulty'                                 => 'invalid difficulty',
        'invalid_classification_override'                    => 'invalid classification',
        'unresolved_classification'                          => 'unresolved classification',
    ];

    if ($canonicalKey !== '' && $canonicalKey !== 'none') {
        $rows = $pdo->query("
            SELECT exercise_id, gym_id, name, category, muscle_group, equipment, description,
                   safety_notes, contraindications, reference_source, difficulty_level,
                   movement_pattern, workout_phase, requires_equipment_familiarization
            FROM exercises
            WHERE gym_id = 0 AND equipment IS NOT NULL AND TRIM(equipment) != ''
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $eval = evaluate_exercise_home_equipment_readiness($row, $canonicalKey, $aliases);
            if ($eval['eligible']) {
                $eligibleIds[] = (int) $row['exercise_id'];
            } elseif ($eval['matches_equipment']) {
                $incompleteCount++;
                foreach ($eval['reasons'] as $rCode) {
                    if (isset($reasonLabelMap[$rCode])) {
                        $incompleteReasonLabels[$reasonLabelMap[$rCode]] = true;
                    }
                }
            }
        }
    }

    $count = count($eligibleIds);
    $status = $count >= 3 ? 'ready' : ($count >= 1 ? 'limited' : 'blocked');

    return [
        'equipment_key'      => $canonicalKey,
        'display_name'       => $resolvedLabel,
        'eligible_count'     => $count,
        'eligible_ids'       => $eligibleIds,
        'incomplete_count'   => $incompleteCount,
        'incomplete_reasons' => array_keys($incompleteReasonLabels),
        'status'             => $status,
        'already_supported'  => $alreadySupported,
        'is_core_supported'  => $isCoreSupported,
        'alias_matched'      => (bool) ($resolvedAlias['matched'] ?? false),
    ];
}

/**
 * Server-side activation workflow when Platform Admin marks a home equipment request as Added.
 *
 * Enforces:
 *  1. Revalidates >= 1 eligible global home exercise immediately before activation.
 *  2. Prevents duplicate equipment entries and normalizes canonical key & aliases.
 *  3. Registers/activates equipment in `home_equipment_catalog`.
 *  4. Updates `home_equipment_requests.status = 'added'` ONLY after catalog activation succeeds.
 *  5. Logs audit entry via `audit_log()`.
 *  6. Notifies all members who previously requested the equipment (without auto-selecting it).
 *
 * @return array{ok:bool, error:?string, equipment_key?:string, display_name?:string, eligible_count?:int, limited_coverage?:bool, notified_users?:int}
 */
function activate_home_equipment_request(string $normalizedName, int $adminUserId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $norm = strtolower(trim(preg_replace('/\s+/', ' ', $normalizedName) ?? $normalizedName));
    if ($norm === '' || !ensure_home_equipment_requests_table($pdo) || !ensure_home_equipment_catalog_table($pdo)) {
        return ['ok' => false, 'error' => 'Invalid equipment request or catalog tables unavailable.'];
    }

    // Fetch display name and requesting users
    $reqStmt = $pdo->prepare('
        SELECT DISTINCT user_id, requested_name
        FROM home_equipment_requests
        WHERE normalized_name = ?
    ');
    $reqStmt->execute([$norm]);
    $reqRows = $reqStmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($reqRows)) {
        return ['ok' => false, 'error' => 'Equipment request not found.'];
    }

    $displayName = trim((string) ($reqRows[0]['requested_name'] ?? ucwords($norm)));
    if ($displayName === '') {
        $displayName = ucwords($norm);
    }

    // Prevent duplicate against existing core/active synonyms
    $synMatch = resolve_home_equipment_query($displayName);
    if ($synMatch['matched'] && !empty($synMatch['key']) && $synMatch['key'] !== 'none') {
        $canonicalKey = (string) $synMatch['key'];
        $displayName = (string) ($synMatch['label'] ?? $displayName);
    } else {
        $canonicalKey = canonicalize_home_equipment_key($displayName);
    }

    if ($canonicalKey === '' || $canonicalKey === 'none') {
        return ['ok' => false, 'error' => 'Could not derive a valid canonical equipment identifier.'];
    }

    // Revalidate exercise catalog readiness immediately before activation
    $readiness = get_home_equipment_readiness($displayName, $pdo);
    if ($readiness['eligible_count'] < 1) {
        $hint = $readiness['incomplete_count'] > 0
            ? " ({$readiness['incomplete_count']} matching global exercise(s) are missing required instructions, safety notes, reference source, or valid home equipment classification.)"
            : '';
        return [
            'ok' => false,
            'error' => "Cannot mark \"{$displayName}\" as Added: at least 1 eligible global home exercise with complete instructions, safety notes, and reference source is required.{$hint}",
        ];
    }

    $aliases = [$norm, strtolower($displayName), str_replace('_', ' ', $canonicalKey), $canonicalKey];
    if (str_ends_with($norm, 's') && strlen($norm) > 3) {
        $aliases[] = substr($norm, 0, -1);
    } else {
        $aliases[] = $norm . 's';
    }
    $aliasesJson = json_encode(array_values(array_unique(array_filter($aliases))));

    $coreCatalog = home_equipment_core_catalog();
    $startedTx = false;
    try {
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }

        // Register/activate in dynamic catalog if not already a core built-in item
        if (!isset($coreCatalog[$canonicalKey])) {
            $upsert = $pdo->prepare('
                INSERT INTO home_equipment_catalog (equipment_key, display_name, aliases_json, is_active, activated_by, activated_at, deactivated_at)
                VALUES (?, ?, ?, 1, ?, CURRENT_TIMESTAMP, NULL)
                ON DUPLICATE KEY UPDATE
                    display_name = VALUES(display_name),
                    aliases_json = VALUES(aliases_json),
                    is_active = 1,
                    activated_by = VALUES(activated_by),
                    activated_at = CURRENT_TIMESTAMP,
                    deactivated_at = NULL
            ');
            $upsert->execute([$canonicalKey, $displayName, $aliasesJson, $adminUserId]);
        }

        // Update request status ONLY after catalog activation succeeded
        $pdo->prepare('
            UPDATE home_equipment_requests
            SET status = "added", updated_at = CURRENT_TIMESTAMP
            WHERE normalized_name = ?
        ')->execute([$norm]);

        if ($startedTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'Failed to activate equipment in catalog: ' . $e->getMessage()];
    }

    home_equipment_clear_catalog_cache();

    // Audit log
    if (function_exists('audit_log')) {
        audit_log(
            $adminUserId,
            'activate',
            'home_equipment_catalog',
            $canonicalKey,
            json_encode([
                'display_name'   => $displayName,
                'normalized_name'=> $norm,
                'eligible_count' => $readiness['eligible_count'],
                'activated_at'   => date('c'),
            ])
        );
    }

    // Notify requesting members (never silently auto-select on their behalf)
    $notifiedUsers = 0;
    $userIds = array_values(array_unique(array_map(static fn(array $r): int => (int) $r['user_id'], $reqRows)));
    if (function_exists('notify_user')) {
        foreach ($userIds as $uid) {
            if ($uid <= 0) {
                continue;
            }
            notify_user(
                $uid,
                'system',
                'New Home Equipment Now Available!',
                "{$displayName} is now supported in FitTrack! Visit Profile -> Home Equipment to confirm and select it so your self-guided workout plan can include {$displayName} exercises."
            );
            $notifiedUsers++;
        }
    }

    return [
        'ok'               => true,
        'error'            => null,
        'equipment_key'    => $canonicalKey,
        'display_name'     => $displayName,
        'eligible_count'   => $readiness['eligible_count'],
        'limited_coverage' => ($readiness['eligible_count'] <= 2),
        'notified_users'   => $notifiedUsers,
    ];
}

/**
 * Continuous catalog integrity & request reconciliation:
 *  1. Audits every active dynamic item in `home_equipment_catalog`; if 0 eligible global home
 *     exercises remain, deactivates it (`is_active = 0`) and reverts matching `added` requests to `reviewed`.
 *  2. Audits every `home_equipment_requests` row marked `added` (including legacy rows marked before
 *     activation safeguards existed); if it does not map to a core item and has 0 eligible exercises
 *     (or is not active in `home_equipment_catalog`), reverts its status to `reviewed`.
 *  3. Normalizes any `pending`/`reviewed` alias requests that already map to a core/active canonical
 *     equipment item (e.g. "Stationary / Exercise Bike" -> `stationary_bike`) without creating duplicate
 *     catalog entries.
 *
 * @return string[] Display names of any deactivated/reverted equipment items
 */
function reconcile_dynamic_home_equipment_integrity(int $adminUserId = 0, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    if (!ensure_home_equipment_catalog_table($pdo)) {
        return [];
    }

    $deactivated = [];
    $coreCatalog = home_equipment_core_catalog();
    $activeDyn = home_equipment_dynamic_rows($pdo, true);

    // 1. Verify all active dynamic catalog items still have >= 1 eligible global home exercise
    foreach ($activeDyn as $eqKey => $info) {
        $readiness = get_home_equipment_readiness($info['display_name'], $pdo);
        if ($readiness['eligible_count'] < 1) {
            $pdo->prepare('
                UPDATE home_equipment_catalog
                SET is_active = 0, deactivated_at = CURRENT_TIMESTAMP
                WHERE equipment_key = ?
            ')->execute([$eqKey]);

            if (ensure_home_equipment_requests_table($pdo)) {
                $normDisp = strtolower(trim(preg_replace('/\s+/', ' ', $info['display_name']) ?? $info['display_name']));
                $pdo->prepare('
                    UPDATE home_equipment_requests
                    SET status = "reviewed", updated_at = CURRENT_TIMESTAMP
                    WHERE status = "added" AND (normalized_name = ? OR normalized_name = ?)
                ')->execute([$normDisp, str_replace('_', ' ', $eqKey)]);
            }

            if ($adminUserId > 0 && function_exists('audit_log')) {
                audit_log(
                    $adminUserId,
                    'deactivate',
                    'home_equipment_catalog',
                    $eqKey,
                    json_encode([
                        'display_name' => $info['display_name'],
                        'reason'       => 'zero_eligible_global_exercises_remaining',
                    ])
                );
            }
            $deactivated[] = $info['display_name'];
        }
    }

    if (!empty($deactivated)) {
        home_equipment_clear_catalog_cache();
        $activeDyn = home_equipment_dynamic_rows($pdo, true);
    }

    // 2. Audit previously-marked `added` requests (e.g. legacy rows with 0 eligible exercises)
    if (ensure_home_equipment_requests_table($pdo)) {
        try {
            $addedReqs = $pdo->query('
                SELECT normalized_name, MAX(requested_name) AS display_name
                FROM home_equipment_requests
                WHERE status = "added"
                GROUP BY normalized_name
            ')->fetchAll(PDO::FETCH_ASSOC);

            foreach ($addedReqs as $ar) {
                $normName = (string) ($ar['normalized_name'] ?? '');
                $dispName = (string) ($ar['display_name'] ?? ucwords($normName));
                if ($normName === '') {
                    continue;
                }
                $readiness = get_home_equipment_readiness($dispName, $pdo);
                $eqKey = (string) ($readiness['equipment_key'] ?? '');
                $isCore = ($eqKey !== '' && isset($coreCatalog[$eqKey]));
                if ($isCore) {
                    continue;
                }
                $isCatalogActive = ($eqKey !== '' && isset($activeDyn[$eqKey]));
                if ($readiness['eligible_count'] < 1 || !$isCatalogActive) {
                    $pdo->prepare('
                        UPDATE home_equipment_requests
                        SET status = "reviewed",
                            admin_notes = "Reverted from Added: requires at least 1 eligible global home exercise before activation.",
                            updated_at = CURRENT_TIMESTAMP
                        WHERE normalized_name = ? AND status = "added"
                    ')->execute([$normName]);

                    if ($eqKey !== '' && $isCatalogActive) {
                        $pdo->prepare('
                            UPDATE home_equipment_catalog
                            SET is_active = 0, deactivated_at = CURRENT_TIMESTAMP
                            WHERE equipment_key = ?
                        ')->execute([$eqKey]);
                        home_equipment_clear_catalog_cache();
                    }

                    if ($adminUserId > 0 && function_exists('audit_log')) {
                        audit_log(
                            $adminUserId,
                            'reconcile_revert',
                            'home_equipment_request',
                            $normName,
                            json_encode([
                                'display_name'   => $dispName,
                                'eligible_count' => (int) $readiness['eligible_count'],
                                'reason'         => 'added_without_eligible_exercises',
                            ])
                        );
                    }
                    if (!in_array($dispName, $deactivated, true)) {
                        $deactivated[] = $dispName;
                    }
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }
    }

    return $deactivated;
}

/**
 * Canonical movement-pattern identifiers matching `classify_exercise_role()` in workouts.php.
 *
 * @return array<string, string>
 */
function exercise_movement_pattern_options(): array
{
    return [
        'knee_dominant' => 'Knee-Dominant',
        'hip_dominant'  => 'Hip-Dominant',
        'upper_push'    => 'Upper Push',
        'upper_pull'    => 'Upper Pull',
        'core'          => 'Core',
        'isolation'     => 'Isolation',
        'cardio'        => 'Cardio',
        'warmup'        => 'Warm-Up / Mobility',
        'cooldown'      => 'Cooldown / Static Stretch',
    ];
}

/**
 * Canonical workout phases matching `classify_exercise_role()` in workouts.php.
 *
 * @return array<string, string>
 */
function exercise_workout_phase_options(): array
{
    return [
        'Warm-Up'               => 'Warm-Up',
        'Main Workout'          => 'Main Workout',
        'Cardio & Conditioning' => 'Cardio & Conditioning',
        'Cooldown & Stretch'    => 'Cooldown & Stretch',
    ];
}

/**
 * Validates optional explicit `movement_pattern` and `workout_phase` overrides
 * and prevents incompatible combinations (e.g. Knee-Dominant + Cooldown & Stretch).
 *
 * @return array{valid:bool, movement_pattern:?string, workout_phase:?string, error:?string}
 */
function validate_exercise_classification(?string $rawPattern, ?string $rawPhase): array
{
    $p = strtolower(trim((string) ($rawPattern ?? '')));
    $ph = trim((string) ($rawPhase ?? ''));

    $patternOpts = exercise_movement_pattern_options();
    $phaseOpts = exercise_workout_phase_options();

    $normPattern = ($p === '' || $p === 'auto') ? null : $p;
    $normPhase = ($ph === '' || strtolower($ph) === 'auto') ? null : $ph;

    if ($normPattern !== null && !isset($patternOpts[$normPattern])) {
        return ['valid' => false, 'movement_pattern' => null, 'workout_phase' => null, 'error' => 'Invalid movement pattern selected.'];
    }
    if ($normPhase !== null && !isset($phaseOpts[$normPhase])) {
        return ['valid' => false, 'movement_pattern' => null, 'workout_phase' => null, 'error' => 'Invalid workout phase selected.'];
    }

    // Compatible phases per movement pattern
    $allowedPhasesByPattern = [
        'warmup'        => ['Warm-Up'],
        'cooldown'      => ['Cooldown & Stretch'],
        'cardio'        => ['Cardio & Conditioning', 'Warm-Up'],
        'knee_dominant' => ['Main Workout'],
        'hip_dominant'  => ['Main Workout'],
        'upper_push'    => ['Main Workout'],
        'upper_pull'    => ['Main Workout'],
        'core'          => ['Main Workout', 'Warm-Up'],
        'isolation'     => ['Main Workout'],
    ];

    if ($normPattern !== null && $normPhase !== null) {
        $allowedPhases = $allowedPhasesByPattern[$normPattern] ?? ['Main Workout'];
        if (!in_array($normPhase, $allowedPhases, true)) {
            $pLabel = $patternOpts[$normPattern];
            return [
                'valid'            => false,
                'movement_pattern' => null,
                'workout_phase'    => null,
                'error'            => "Incompatible classification: {$pLabel} cannot be assigned to {$normPhase}.",
            ];
        }
    }

    return [
        'valid'            => true,
        'movement_pattern' => $normPattern,
        'workout_phase'    => $normPhase,
        'error'            => null,
    ];
}

/**
 * Ensures the separate `member_equipment_familiarization` table exists (TiDB & MySQL safe).
 */
function ensure_member_equipment_familiarization_table(PDO $pdo): bool
{
    static $checked = null;
    if ($checked !== null) {
        return $checked;
    }
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_equipment_familiarization'");
        $stmt->execute();
        if ((int) $stmt->fetchColumn() === 0) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS member_equipment_familiarization (
                    user_id INT UNSIGNED NOT NULL,
                    equipment_key VARCHAR(40) NOT NULL,
                    confirmed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (user_id, equipment_key),
                    INDEX idx_mem_eq_fam_key (equipment_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        }
        $checked = true;
    } catch (Throwable) {
        $checked = false;
    }
    return $checked;
}

/**
 * Returns canonical equipment keys for which the member has explicitly confirmed prior
 * safe-operation instruction. Missing confirmation is treated as unconfirmed.
 *
 * @return string[]
 */
function get_member_equipment_familiarization(int $userId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    if ($userId <= 0 || !ensure_member_equipment_familiarization_table($pdo)) {
        return [];
    }
    try {
        $stmt = $pdo->prepare('SELECT equipment_key FROM member_equipment_familiarization WHERE user_id = ? ORDER BY equipment_key ASC');
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $allowed = array_flip(home_equipment_allowed_keys());
        $confirmed = [];
        foreach ($rows as $k) {
            $norm = strtolower(trim((string) $k));
            if ($norm !== '' && isset($allowed[$norm])) {
                $confirmed[] = $norm;
            }
        }
        return array_values(array_unique($confirmed));
    } catch (Throwable) {
        return [];
    }
}

/**
 * Persists a member's equipment familiarization confirmations separately from equipment ownership.
 *
 * @return array{ok:bool, changed:bool, confirmed:string[], error:?string}
 */
function save_member_equipment_familiarization(int $userId, mixed $rawInput, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    if ($userId <= 0 || !ensure_member_equipment_familiarization_table($pdo)) {
        return ['ok' => false, 'changed' => false, 'confirmed' => [], 'error' => 'Familiarization storage unavailable.'];
    }

    $allowed = array_flip(home_equipment_allowed_keys());
    $items = is_array($rawInput) ? $rawInput : ($rawInput !== null && $rawInput !== '' ? [$rawInput] : []);
    $next = [];
    foreach ($items as $item) {
        if (!is_scalar($item)) {
            return ['ok' => false, 'changed' => false, 'confirmed' => [], 'error' => 'Invalid familiarization format.'];
        }
        $k = strtolower(trim((string) $item));
        if ($k === '' || $k === 'none') {
            continue;
        }
        if (!isset($allowed[$k])) {
            return ['ok' => false, 'changed' => false, 'confirmed' => [], 'error' => 'Unsupported equipment key for familiarization: ' . $k];
        }
        $next[$k] = true;
    }
    $nextList = array_keys($next);
    sort($nextList);

    $prevList = get_member_equipment_familiarization($userId, $pdo);
    sort($prevList);
    $changed = ($prevList !== $nextList);

    if (!$changed) {
        return ['ok' => true, 'changed' => false, 'confirmed' => $nextList, 'error' => null];
    }

    $startedTx = false;
    try {
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }
        $pdo->prepare('DELETE FROM member_equipment_familiarization WHERE user_id = ?')->execute([$userId]);
        if (!empty($nextList)) {
            $ins = $pdo->prepare('INSERT INTO member_equipment_familiarization (user_id, equipment_key) VALUES (?, ?)');
            foreach ($nextList as $k) {
                $ins->execute([$userId, $k]);
            }
        }
        if ($startedTx) {
            $pdo->commit();
        }
        return ['ok' => true, 'changed' => true, 'confirmed' => $nextList, 'error' => null];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'changed' => false, 'confirmed' => $prevList, 'error' => 'Failed to save familiarization preferences.'];
    }
}

/**
 * Returns canonical home equipment keys that currently have at least one global exercise
 * marked `requires_equipment_familiarization = 1`.
 *
 * @return string[]
 */
function get_equipment_keys_requiring_familiarization(?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $keys = [];
    try {
        $rows = $pdo->query("
            SELECT equipment
            FROM exercises
            WHERE gym_id = 0 AND requires_equipment_familiarization = 1
              AND equipment IS NOT NULL AND TRIM(equipment) != ''
        ")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $eqRaw) {
            $alts = preg_split('/\s*\/\s*/', (string) $eqRaw) ?: [(string) $eqRaw];
            foreach ($alts as $alt) {
                $parts = preg_split('/\s*(?:,|\+|&)\s*/', trim($alt)) ?: [trim($alt)];
                foreach ($parts as $part) {
                    $tok = _resolve_home_readiness_token($part);
                    if ($tok !== null && $tok !== '__bodyweight__') {
                        $keys[$tok] = true;
                    }
                }
            }
        }
    } catch (Throwable) {
        return [];
    }
    return array_keys($keys);
}

/**
 * Saves an admin-uploaded thumbnail for a Home Equipment item into `assets/uploads/home_equipment/<key>.webp`,
 * resizing/centering it into a clean 160x160 WebP (or storing PNG/WebP safely if GD is limited).
 *
 * @return array{ok:bool, error:?string, path?:string}
 */
function save_home_equipment_thumbnail(string $equipmentKey, array $file): array
{
    $key = canonicalize_home_equipment_key($equipmentKey);
    $catalog = home_equipment_catalog();
    if ($key === '' || $key === 'none' || !isset($catalog[$key])) {
        return ['ok' => false, 'error' => 'Equipment must be active in the catalog before uploading a thumbnail.'];
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
        return ['ok' => false, 'error' => 'Please select a valid image file.'];
    }
    if ((int) ($file['size'] ?? 0) > 5 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Thumbnail image must be 5 MB or smaller.'];
    }

    $tmp = (string) $file['tmp_name'];
    $info = @getimagesize($tmp);
    if (!$info || empty($info['mime'])) {
        return ['ok' => false, 'error' => 'Uploaded file is not a valid image.'];
    }
    $mime = strtolower((string) $info['mime']);
    if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
        return ['ok' => false, 'error' => 'Only PNG, JPG, or WebP images are supported.'];
    }

    $uploadDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'home_equipment';
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0775, true)) {
        return ['ok' => false, 'error' => 'Could not create thumbnail upload directory.'];
    }

    $destAbs = $uploadDir . DIRECTORY_SEPARATOR . $key . '.webp';
    $src = match ($mime) {
        'image/png'  => @imagecreatefrompng($tmp),
        'image/jpeg' => @imagecreatefromjpeg($tmp),
        'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmp) : false,
        default      => false,
    };

    if (!$src) {
        return ['ok' => false, 'error' => 'Failed to decode uploaded image.'];
    }

    $sw = imagesx($src);
    $sh = imagesy($src);
    $size = 160;
    $dst = imagecreatetruecolor($size, $size);
    imagealphablending($dst, false);
    imagesavealpha($dst, true);
    $trans = imagecolorallocatealpha($dst, 0, 0, 0, 127);
    imagefill($dst, 0, 0, $trans);

    $scale = min(($size * 0.88) / max(1, $sw), ($size * 0.88) / max(1, $sh));
    $nw = max(1, (int) round($sw * $scale));
    $nh = max(1, (int) round($sh * $scale));
    $dx = (int) floor(($size - $nw) / 2);
    $dy = (int) floor(($size - $nh) / 2);

    imagecopyresampled($dst, $src, $dx, $dy, 0, 0, $nw, $nh, $sw, $sh);
    $saved = function_exists('imagewebp') ? @imagewebp($dst, $destAbs, 88) : false;
    imagedestroy($src);
    imagedestroy($dst);

    if (!$saved) {
        return ['ok' => false, 'error' => 'Could not save WebP thumbnail on server.'];
    }

    return ['ok' => true, 'error' => null, 'path' => 'assets/uploads/home_equipment/' . $key . '.webp'];
}

/**
 * Explicitly deactivates a dynamically-added Home Equipment item and reverts its request to `reviewed`.
 *
 * @return array{ok:bool, error:?string}
 */
function deactivate_home_equipment_item(string $normalizedName, int $adminUserId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $norm = strtolower(trim(preg_replace('/\s+/', ' ', $normalizedName) ?? $normalizedName));
    $key = canonicalize_home_equipment_key($norm);
    $core = home_equipment_core_catalog();
    if ($key === '' || isset($core[$key])) {
        return ['ok' => false, 'error' => 'Core built-in equipment cannot be deactivated here.'];
    }
    if (!ensure_home_equipment_catalog_table($pdo)) {
        return ['ok' => false, 'error' => 'Catalog table unavailable.'];
    }

    $pdo->prepare('UPDATE home_equipment_catalog SET is_active = 0, deactivated_at = CURRENT_TIMESTAMP WHERE equipment_key = ?')
        ->execute([$key]);

    if (ensure_home_equipment_requests_table($pdo)) {
        $pdo->prepare('UPDATE home_equipment_requests SET status = "reviewed", updated_at = CURRENT_TIMESTAMP WHERE status = "added" AND normalized_name = ?')
            ->execute([$norm]);
    }

    home_equipment_clear_catalog_cache();

    if (function_exists('audit_log')) {
        audit_log($adminUserId, 'deactivate', 'home_equipment_catalog', $key, json_encode(['reason' => 'admin_manual_deactivation']));
    }

    return ['ok' => true, 'error' => null];
}

function save_member_profile(int $userId): void
{
    $pdo = db();
    $existing = member_profile($userId, true) ?? [];

    $resolveField = static function (string $key, mixed $default = null) use ($existing): mixed {
        if (array_key_exists($key, $_POST)) {
            $val = $_POST[$key];
            if (is_string($val)) {
                $val = trim($val);
            }
            return ($val !== '' && $val !== null) ? $val : $default;
        }
        return array_key_exists($key, $existing) && $existing[$key] !== null && $existing[$key] !== ''
            ? $existing[$key]
            : $default;
    };

    $sexVal = (string) $resolveField('biological_sex', 'male');
    $heightVal = (float) ($resolveField('height_cm', 0.0) ?: 0.0);
    $weightVal = (float) ($resolveField('weight_kg', 0.0) ?: 0.0);
    $neckVal = $resolveField('neck_cm', null);
    $waistVal = $resolveField('waist_cm', null);
    $hipVal = $sexVal === 'female' ? $resolveField('hip_cm', null) : null;
    $chestVal = $resolveField('chest_cm', null);
    $armVal = $resolveField('arm_cm', null);
    $ageVal = (int) ($resolveField('age', 0) ?: 0);
    $activityVal = (string) $resolveField('activity_level', 'sedentary');
    $goalVal = (string) $resolveField('primary_goal', '');

    // Resolve birth_date from either birth_date input or age input
    $birthDateVal = $existing['birth_date'] ?? null;
    if (!empty($_POST['birth_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)$_POST['birth_date']))) {
        $birthDateVal = trim((string)$_POST['birth_date']);
    } elseif ($ageVal > 0) {
        $existingAge = isset($existing['age']) ? (int)$existing['age'] : 0;
        if (empty($birthDateVal) || $existingAge !== $ageVal) {
            $birthYear = (int)date('Y') - max(10, min(120, $ageVal));
            $birthDateVal = sprintf('%04d-01-01', $birthYear);
        }
    }

    $weeklyTargetRaw = $resolveField('weekly_workout_target', null);
    $durationRaw = $resolveField('preferred_duration_mins', 45);
    $workoutLocRaw = strtolower(trim((string) $resolveField('workout_location', 'home')));
    $workoutLocVal = $workoutLocRaw === 'gym' ? 'gym' : 'home';

    // 1. Upsert core normalized member_profiles row
    if (ensure_workout_location_column($pdo)) {
        $stmt = $pdo->prepare('
            INSERT INTO member_profiles (
                user_id, birth_date, biological_sex, height_cm, activity_level, primary_goal, weekly_workout_target, preferred_duration_mins, workout_location
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                birth_date = VALUES(birth_date),
                biological_sex = VALUES(biological_sex),
                height_cm = VALUES(height_cm),
                activity_level = VALUES(activity_level),
                primary_goal = VALUES(primary_goal),
                weekly_workout_target = VALUES(weekly_workout_target),
                preferred_duration_mins = VALUES(preferred_duration_mins),
                workout_location = VALUES(workout_location)
        ');
        $stmt->execute([
            $userId,
            $birthDateVal,
            $sexVal,
            $heightVal,
            $activityVal,
            $goalVal,
            $weeklyTargetRaw !== null ? (int)$weeklyTargetRaw : null,
            $durationRaw !== null ? (int)$durationRaw : 45,
            $workoutLocVal,
        ]);
    } else {
        $stmt = $pdo->prepare('
            INSERT INTO member_profiles (
                user_id, birth_date, biological_sex, height_cm, activity_level, primary_goal, weekly_workout_target, preferred_duration_mins
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                birth_date = VALUES(birth_date),
                biological_sex = VALUES(biological_sex),
                height_cm = VALUES(height_cm),
                activity_level = VALUES(activity_level),
                primary_goal = VALUES(primary_goal),
                weekly_workout_target = VALUES(weekly_workout_target),
                preferred_duration_mins = VALUES(preferred_duration_mins)
        ');
        $stmt->execute([
            $userId,
            $birthDateVal,
            $sexVal,
            $heightVal,
            $activityVal,
            $goalVal,
            $weeklyTargetRaw !== null ? (int)$weeklyTargetRaw : null,
            $durationRaw !== null ? (int)$durationRaw : 45,
        ]);
    }

    // 2. Record body measurements in progress_logs (single source of truth for historical measurements)
    $today = date('Y-m-d');
    $w = $weightVal;
    $waist = $waistVal !== null ? (float) $waistVal : null;
    $neck = $neckVal !== null ? (float) $neckVal : null;
    $hips = ($sexVal === 'female' && $hipVal !== null) ? (float) $hipVal : null;
    $chest = $chestVal !== null ? (float) $chestVal : null;
    $arm = $armVal !== null ? (float) $armVal : null;

    // Only record body_fat_percent if explicitly provided (no auto Navy tape-measure estimation)
    $bodyFatPercent = (isset($_POST['body_fat_percent']) && trim((string)$_POST['body_fat_percent']) !== '')
        ? (float) $_POST['body_fat_percent']
        : null;

    if ($w > 0 || $neck !== null || $waist !== null || $hips !== null || $chest !== null || $arm !== null) {
        $existingLogId = scalar('SELECT log_id FROM progress_logs WHERE user_id = ? AND log_date = ? ORDER BY log_id DESC LIMIT 1', [$userId, $today]);
        if ($existingLogId) {
            $pdo->prepare('
                UPDATE progress_logs SET
                    weight_kg = IF(? > 0, ?, weight_kg),
                    body_fat_percent = COALESCE(?, body_fat_percent),
                    neck_cm = COALESCE(?, neck_cm),
                    waist_cm = COALESCE(?, waist_cm),
                    hips_cm = COALESCE(?, hips_cm),
                    chest_cm = COALESCE(?, chest_cm),
                    arm_cm = COALESCE(?, arm_cm)
                WHERE log_id = ?
            ')->execute([$w, $w, $bodyFatPercent, $neck, $waist, $hips, $chest, $arm, $existingLogId]);
        } else {
            $pdo->prepare('
                INSERT INTO progress_logs (user_id, log_date, weight_kg, body_fat_percent, neck_cm, waist_cm, hips_cm, chest_cm, arm_cm, recorded_by, notes)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ')->execute([$userId, $today, $w > 0 ? $w : 70.0, $bodyFatPercent, $neck, $waist, $hips, $chest, $arm, $userId, 'Updated via physical profile']);
        }
    }

    // 3. Sync preferred_workout_days -> member_workout_days (1NF)
    if (array_key_exists('preferred_workout_days', $_POST)) {
        $pdo->prepare('DELETE FROM member_workout_days WHERE user_id = ?')->execute([$userId]);
        $rawDays = is_array($_POST['preferred_workout_days'])
            ? implode(',', $_POST['preferred_workout_days'])
            : trim((string)$_POST['preferred_workout_days']);
        if ($rawDays !== '') {
            $days = array_filter(array_map('intval', explode(',', $rawDays)), fn($d) => $d >= 1 && $d <= 7);
            $insDay = $pdo->prepare('INSERT IGNORE INTO member_workout_days (user_id, day_of_week) VALUES (?, ?)');
            foreach (array_unique($days) as $d) {
                $insDay->execute([$userId, $d]);
            }
        }
    }

    // 4. Sync secondary_focus -> focus_areas + member_focus_areas (1NF)
    if (array_key_exists('secondary_focus', $_POST)) {
        $pdo->prepare('DELETE FROM member_focus_areas WHERE user_id = ?')->execute([$userId]);
        $rawSec = $_POST['secondary_focus'];
        $secItems = [];
        if (is_array($rawSec)) {
            $secItems = array_filter(array_map('trim', $rawSec));
        } elseif (is_string($rawSec) && trim($rawSec) !== '' && strtolower(trim($rawSec)) !== 'none') {
            $safeStr = str_replace('Biceps, Triceps & Arms', 'Biceps__COMMA__ Triceps & Arms', trim($rawSec));
            $parts = array_filter(array_map('trim', explode(',', $safeStr)));
            foreach ($parts as $p) {
                $secItems[] = str_replace('Biceps__COMMA__ Triceps & Arms', 'Biceps, Triceps & Arms', $p);
            }
        }
        foreach ($secItems as $areaName) {
            if ($areaName === '' || strtolower($areaName) === 'none') {
                continue;
            }
            $pdo->prepare('INSERT IGNORE INTO focus_areas (name) VALUES (?)')->execute([$areaName]);
            $areaId = (int) scalar('SELECT focus_area_id FROM focus_areas WHERE name = ? LIMIT 1', [$areaName]);
            if ($areaId > 0) {
                $pdo->prepare('INSERT IGNORE INTO member_focus_areas (user_id, focus_area_id) VALUES (?, ?)')->execute([$userId, $areaId]);
            }
        }
    }

    // 5. Sync dietary_restrictions -> dietary_restrictions + member_dietary_restrictions (1NF)
    if (array_key_exists('dietary_restrictions', $_POST) || empty($existing)) {
        $pdo->prepare('DELETE FROM member_dietary_restrictions WHERE user_id = ?')->execute([$userId]);
        $rawDiet = $_POST['dietary_restrictions'] ?? ($existing['dietary_restrictions'] ?? 'none');
        $dietItems = is_array($rawDiet)
            ? array_filter(array_map('trim', $rawDiet))
            : array_filter(array_map('trim', explode(',', (string)$rawDiet)));
        if (empty($dietItems)) {
            $dietItems = ['none'];
        }
        foreach ($dietItems as $rName) {
            $pdo->prepare('INSERT IGNORE INTO dietary_restrictions (name) VALUES (?)')->execute([$rName]);
            $rId = (int) scalar('SELECT restriction_id FROM dietary_restrictions WHERE name = ? LIMIT 1', [$rName]);
            if ($rId > 0) {
                $pdo->prepare('INSERT IGNORE INTO member_dietary_restrictions (user_id, restriction_id) VALUES (?, ?)')->execute([$userId, $rId]);
            }
        }
    }

    // 5b. Sync home_equipment -> member_home_equipment (1NF) ONLY when explicitly submitted in Home mode
    //     Preserves previously saved home equipment preferences whenever workout_location is 'gym'.
    if ($workoutLocVal === 'home' && (array_key_exists('home_equipment_submitted', $_POST) || array_key_exists('home_equipment', $_POST))) {
        $rawHomeEquip = $_POST['home_equipment'] ?? [];
        $eqValidation = validate_home_equipment_selection($rawHomeEquip);
        if ($eqValidation['valid']) {
            save_member_home_equipment($userId, $eqValidation['equipment'], $pdo);
        }
    }

    // 6. Sync target/current metrics -> member_goals
    $existingGoals = [];
    try {
        $egStmt = $pdo->prepare('SELECT goal_type, current_value, target_value FROM member_goals WHERE user_id = ?');
        $egStmt->execute([$userId]);
        foreach ($egStmt->fetchAll(PDO::FETCH_ASSOC) as $egRow) {
            $existingGoals[(string)$egRow['goal_type']] = $egRow;
        }
    } catch (Throwable) {}

    $upsertGoal = $pdo->prepare('
        INSERT INTO member_goals (user_id, goal_type, exercise_or_activity, current_value, target_value, unit)
        VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            exercise_or_activity = COALESCE(VALUES(exercise_or_activity), exercise_or_activity),
            current_value = COALESCE(VALUES(current_value), current_value),
            target_value = VALUES(target_value),
            unit = VALUES(unit)
    ');

    $currBfVal = $bodyFatPercent !== null
        ? $bodyFatPercent
        : (!empty($existing['body_fat_percent']) ? (float)$existing['body_fat_percent'] : null);

    $goalMappings = [
        'weight'   => ['target_key' => 'target_weight_kg',        'curr' => $w > 0 ? $w : null, 'unit' => 'kg'],
        'body_fat' => ['target_key' => 'target_body_fat_percent', 'curr' => $currBfVal,          'unit' => '%'],
        'waist'    => ['target_key' => 'target_waist_cm',         'curr' => $waist,             'unit' => 'cm'],
        'arm'      => ['target_key' => 'target_arm_cm',           'curr' => $arm,               'unit' => 'cm'],
        'chest'    => ['target_key' => 'target_chest_cm',         'curr' => $chest,             'unit' => 'cm'],
    ];

    foreach ($goalMappings as $gType => $cfg) {
        if (array_key_exists($cfg['target_key'], $_POST)) {
            $tVal = $_POST[$cfg['target_key']] !== '' && $_POST[$cfg['target_key']] !== null ? abs((float)$_POST[$cfg['target_key']]) : null;
            if ($tVal !== null) {
                $existingGoal = $existingGoals[$gType] ?? null;
                $targetChanged = !$existingGoal
                    || $existingGoal['target_value'] === null
                    || abs((float)$existingGoal['target_value'] - $tVal) >= 0.01;
                $startSnapshot = $targetChanged
                    ? $cfg['curr']
                    : (($existingGoal['current_value'] !== null && (float)$existingGoal['current_value'] > 0)
                        ? (float)$existingGoal['current_value']
                        : $cfg['curr']);
                $upsertGoal->execute([$userId, $gType, null, $startSnapshot, $tVal, $cfg['unit']]);
            } else {
                $pdo->prepare('DELETE FROM member_goals WHERE user_id = ? AND goal_type = ?')->execute([$userId, $gType]);
            }
        }
    }

    $targetEx = $resolveField('target_exercise', null);
    $currStr = $resolveField('current_strength_max_kg', null);
    $targStr = $resolveField('target_strength_max_kg', null);
    if ($targetEx !== null || $currStr !== null || $targStr !== null) {
        $upsertGoal->execute([
            $userId,
            'strength',
            $targetEx !== null ? (string)$targetEx : null,
            $currStr !== null ? (float)$currStr : null,
            $targStr !== null ? (float)$targStr : null,
            'kg',
        ]);
    }

    $endAct = $resolveField('endurance_activity', null);
    $currDist = $resolveField('current_endurance_distance_km', null);
    $targDist = $resolveField('target_endurance_distance_km', null);
    if ($endAct !== null || $currDist !== null || $targDist !== null) {
        $upsertGoal->execute([
            $userId,
            'endurance_distance',
            $endAct !== null ? (string)$endAct : null,
            $currDist !== null ? (float)$currDist : null,
            $targDist !== null ? (float)$targDist : null,
            'km',
        ]);
    }

    $currTime = $resolveField('current_endurance_time_mins', null);
    $targTime = $resolveField('target_endurance_time_mins', null);
    if ($currTime !== null || $targTime !== null) {
        $upsertGoal->execute([
            $userId,
            'endurance_time',
            $endAct !== null ? (string)$endAct : null,
            $currTime !== null ? (float)$currTime : null,
            $targTime !== null ? (float)$targTime : null,
            'mins',
        ]);
    }

    // 7. Sync trainer_assessment_notes -> trainer_assessments
    if (array_key_exists('trainer_assessment_notes', $_POST)) {
        $notesText = trim((string)$_POST['trainer_assessment_notes']);
        if ($notesText !== '') {
            $currUser = function_exists('current_user') ? current_user() : null;
            $trainerId = null;
            if ($currUser && ($currUser['role'] ?? '') === 'trainer') {
                $trainerId = (int) scalar('SELECT trainer_id FROM trainer_profiles WHERE user_id = ? LIMIT 1', [(int)$currUser['user_id']]) ?: null;
            }
            $existingAssessId = (int) scalar('SELECT assessment_id FROM trainer_assessments WHERE member_user_id = ? ORDER BY updated_at DESC, assessment_id DESC LIMIT 1', [$userId]);
            if ($existingAssessId > 0) {
                $pdo->prepare('UPDATE trainer_assessments SET notes = ?, trainer_id = COALESCE(?, trainer_id) WHERE assessment_id = ?')
                    ->execute([$notesText, $trainerId, $existingAssessId]);
            } else {
                $pdo->prepare('INSERT INTO trainer_assessments (member_user_id, trainer_id, notes) VALUES (?, ?, ?)')
                    ->execute([$userId, $trainerId, $notesText]);
            }
        }
    }

    // If measurements required for Body Fat % are now completed, clean up any pending reminder notification
    $hasAllBfMeasurements = ($neck !== null && $neck > 0 && $waist !== null && $waist > 0 && ($sexVal !== 'female' || ($hips !== null && $hips > 0)));
    if ($hasAllBfMeasurements) {
        try {
            $pdo->prepare('DELETE FROM notifications WHERE user_id = ? AND title LIKE "%Complete Your Body Measurements%"')
                ->execute([$userId]);
        } catch (Throwable) {}
    }

    // Persist selected training experience_level independently from gamification fitness_tier
    if (isset($_POST['experience_level'])) {
        $exp = max(1, min(3, (int) $_POST['experience_level']));
        $pdo->prepare('UPDATE member_profiles SET experience_level = ? WHERE user_id = ?')
            ->execute([$exp, $userId]);
    }

    // Refresh static profile cache so callers in the same request see updated data
    member_profile($userId, true);
}

function member_profile(int $userId, bool $forceRefresh = false): ?array
{
    static $profileCache = [];
    if (!$forceRefresh && array_key_exists($userId, $profileCache)) {
        return $profileCache[$userId];
    }

    $pdo = db();
    $stmt = $pdo->prepare('
        SELECT mp.*,
               CASE
                   WHEN mp.birth_date IS NOT NULL THEN TIMESTAMPDIFF(YEAR, mp.birth_date, CURDATE())
                   ELSE 25
               END AS age
        FROM member_profiles mp
        WHERE mp.user_id = ?
    ');
    $stmt->execute([$userId]);
    $profile = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$profile) {
        $profileCache[$userId] = null;
        return null;
    }

    // 1. Hydrate latest measurements from progress_logs (using latest non-null values across history)
    $profile['weight_kg'] = 0.0;
    $profile['neck_cm'] = null;
    $profile['waist_cm'] = null;
    $profile['hip_cm'] = null;
    $profile['chest_cm'] = null;
    $profile['arm_cm'] = null;
    $profile['body_fat_percent'] = null;

    try {
        $logsStmt = $pdo->prepare('
            SELECT weight_kg, body_fat_percent, neck_cm, waist_cm, hips_cm, chest_cm, arm_cm
            FROM progress_logs
            WHERE user_id = ?
            ORDER BY log_date DESC, log_id DESC
            LIMIT 10
        ');
        $logsStmt->execute([$userId]);
        $logs = $logsStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($logs as $log) {
            if (empty($profile['weight_kg']) && !empty($log['weight_kg']) && (float)$log['weight_kg'] > 0) {
                $profile['weight_kg'] = $log['weight_kg'];
            }
            if ($profile['neck_cm'] === null && !empty($log['neck_cm'])) {
                $profile['neck_cm'] = $log['neck_cm'];
            }
            if ($profile['waist_cm'] === null && !empty($log['waist_cm'])) {
                $profile['waist_cm'] = $log['waist_cm'];
            }
            if (($profile['biological_sex'] ?? 'male') === 'female' && $profile['hip_cm'] === null && !empty($log['hips_cm'])) {
                $profile['hip_cm'] = $log['hips_cm'];
            }
            if ($profile['chest_cm'] === null && !empty($log['chest_cm'])) {
                $profile['chest_cm'] = $log['chest_cm'];
            }
            if ($profile['arm_cm'] === null && !empty($log['arm_cm'])) {
                $profile['arm_cm'] = $log['arm_cm'];
            }
            if ($profile['body_fat_percent'] === null && !empty($log['body_fat_percent'])) {
                $profile['body_fat_percent'] = $log['body_fat_percent'];
            }
        }
    } catch (Throwable) {}

    // 2. Hydrate preferred_workout_days from member_workout_days
    $profile['preferred_workout_days'] = null;
    $profile['workout_days_list'] = [];
    try {
        $daysStmt = $pdo->prepare('SELECT day_of_week FROM member_workout_days WHERE user_id = ? ORDER BY day_of_week ASC');
        $daysStmt->execute([$userId]);
        $days = array_map('intval', $daysStmt->fetchAll(PDO::FETCH_COLUMN));
        if (!empty($days)) {
            $profile['workout_days_list'] = $days;
            $profile['preferred_workout_days'] = implode(',', $days);
        }
    } catch (Throwable) {}

    // 3. Hydrate secondary_focus from member_focus_areas + focus_areas
    $profile['secondary_focus'] = null;
    $profile['focus_areas_list'] = [];
    try {
        $focusStmt = $pdo->prepare('
            SELECT fa.name
            FROM member_focus_areas mfa
            JOIN focus_areas fa ON fa.focus_area_id = mfa.focus_area_id
            WHERE mfa.user_id = ?
        ');
        $focusStmt->execute([$userId]);
        $areas = $focusStmt->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($areas)) {
            $profile['focus_areas_list'] = $areas;
            $profile['secondary_focus'] = implode(', ', $areas);
        }
    } catch (Throwable) {}

    // 4. Hydrate dietary_restrictions from member_dietary_restrictions + dietary_restrictions
    $profile['dietary_restrictions'] = 'none';
    $profile['dietary_restrictions_list'] = [];
    try {
        $dietStmt = $pdo->prepare('
            SELECT dr.name
            FROM member_dietary_restrictions mdr
            JOIN dietary_restrictions dr ON dr.restriction_id = mdr.restriction_id
            WHERE mdr.user_id = ?
        ');
        $dietStmt->execute([$userId]);
        $restrictions = $dietStmt->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($restrictions)) {
            $profile['dietary_restrictions_list'] = $restrictions;
            $profile['dietary_restrictions'] = implode(', ', $restrictions);
        }
    } catch (Throwable) {}

    // 4b. Hydrate home_equipment_list from member_home_equipment (1NF; empty = bodyweight-only)
    $profile['home_equipment_list'] = get_member_home_equipment($userId, $pdo);
    $profile['home_equipment'] = !empty($profile['home_equipment_list'])
        ? implode(',', $profile['home_equipment_list'])
        : 'none';
    $profile['home_equipment_labels'] = format_home_equipment_labels($profile['home_equipment_list']);

    // 5. Hydrate goals from member_goals
    $profile['target_weight_kg'] = null;
    $profile['target_body_fat_percent'] = null;
    $profile['target_arm_cm'] = null;
    $profile['target_chest_cm'] = null;
    $profile['target_waist_cm'] = null;
    $profile['start_weight_kg'] = null;
    $profile['start_body_fat_percent'] = null;
    $profile['start_waist_cm'] = null;
    $profile['start_arm_cm'] = null;
    $profile['start_chest_cm'] = null;
    $profile['target_exercise'] = null;
    $profile['current_strength_max_kg'] = null;
    $profile['target_strength_max_kg'] = null;
    $profile['endurance_activity'] = null;
    $profile['current_endurance_distance_km'] = null;
    $profile['current_endurance_time_mins'] = null;
    $profile['target_endurance_distance_km'] = null;
    $profile['target_endurance_time_mins'] = null;
    $profile['goals'] = [];

    try {
        $goalsStmt = $pdo->prepare('SELECT * FROM member_goals WHERE user_id = ?');
        $goalsStmt->execute([$userId]);
        $goals = $goalsStmt->fetchAll(PDO::FETCH_ASSOC);
        $profile['goals'] = $goals;
        foreach ($goals as $g) {
            switch ($g['goal_type']) {
                case 'weight':
                    $profile['target_weight_kg'] = $g['target_value'];
                    $profile['start_weight_kg'] = $g['current_value'];
                    break;
                case 'body_fat':
                    $profile['target_body_fat_percent'] = $g['target_value'];
                    $profile['start_body_fat_percent'] = $g['current_value'];
                    break;
                case 'waist':
                    $profile['target_waist_cm'] = $g['target_value'];
                    $profile['start_waist_cm'] = $g['current_value'];
                    break;
                case 'arm':
                    $profile['target_arm_cm'] = $g['target_value'];
                    $profile['start_arm_cm'] = $g['current_value'];
                    break;
                case 'chest':
                    $profile['target_chest_cm'] = $g['target_value'];
                    $profile['start_chest_cm'] = $g['current_value'];
                    break;
                case 'strength':
                    $profile['target_exercise'] = $g['exercise_or_activity'];
                    $profile['current_strength_max_kg'] = $g['current_value'];
                    $profile['target_strength_max_kg'] = $g['target_value'];
                    break;
                case 'endurance_distance':
                    $profile['endurance_activity'] = $g['exercise_or_activity'];
                    $profile['current_endurance_distance_km'] = $g['current_value'];
                    $profile['target_endurance_distance_km'] = $g['target_value'];
                    break;
                case 'endurance_time':
                    if (empty($profile['endurance_activity']) && !empty($g['exercise_or_activity'])) {
                        $profile['endurance_activity'] = $g['exercise_or_activity'];
                    }
                    $profile['current_endurance_time_mins'] = $g['current_value'] !== null ? (int)$g['current_value'] : null;
                    $profile['target_endurance_time_mins'] = $g['target_value'] !== null ? (int)$g['target_value'] : null;
                    break;
            }
        }
    } catch (Throwable) {}

    // 6. Hydrate trainer_assessment_notes from trainer_assessments
    $profile['trainer_assessment_notes'] = null;
    try {
        $taStmt = $pdo->prepare('SELECT notes FROM trainer_assessments WHERE member_user_id = ? ORDER BY updated_at DESC, assessment_id DESC LIMIT 1');
        $taStmt->execute([$userId]);
        $taNotes = $taStmt->fetchColumn();
        if ($taNotes !== false) {
            $profile['trainer_assessment_notes'] = (string)$taNotes;
        }
    } catch (Throwable) {}

    $profileCache[$userId] = $profile;
    return $profile;
}

/**
 * Returns personalised exercise recommendations based on the member's profile.
 *
 * The algorithm considers:
 *  - primary_goal   → prioritises exercise categories (strength, cardio, core)
 *  - activity_level → determines how many exercises to suggest
 *  - biological_sex / weight / age → adjusts intensity descriptors
 *
 * Each recommendation includes the exercise row plus a 'recommendation' text
 * explaining *why* it was chosen and suggested sets/reps.
 *
 * @return array<int, array{exercise: array, recommendation: string, sets: int, reps: string, rest_seconds: int, priority: string}>
 */
function get_exercise_recommendations(int $userId): array
{
    $profile = member_profile($userId);
    if (!$profile) {
        return [];
    }

    $goal = map_detailed_goal_to_basic($profile['primary_goal']);
    $activityLevel = $profile['activity_level'];
    $sex           = $profile['biological_sex'];
    $weight        = (float) $profile['weight_kg'];

    // Use age directly from profile
    $age = (int) $profile['age'];

    // Fetch member's gym_id
    $pdo = db();
    $memberGymId = (int) $pdo->query('SELECT gym_id FROM gym_members WHERE user_id = ' . $userId)->fetchColumn();

    // Fetch exercises for this gym, falling back to or supplementing with universal exercises (gym_id = 0)
    if ($memberGymId > 0) {
        $stmt = $pdo->prepare('SELECT * FROM exercises WHERE gym_id = ? OR gym_id = 0 ORDER BY (gym_id = ?) DESC, category, name');
        $stmt->execute([$memberGymId, $memberGymId]);
        $exercises = $stmt->fetchAll();
    } else {
        $exercises = $pdo->query('SELECT * FROM exercises WHERE gym_id = 0 ORDER BY category, name')->fetchAll();
    }
    if (!$exercises) {
        $exercises = $pdo->query('SELECT * FROM exercises ORDER BY category, name')->fetchAll();
    }
    if (!$exercises) {
        return [];
    }

    // Categorise exercises
    $byCategory = [];
    foreach ($exercises as $ex) {
        $byCategory[$ex['category']][] = $ex;
    }

    // Determine category mix based on goal
    $categoryWeights = match ($goal) {
        'muscle_gain'    => ['strength' => 6, 'core' => 2, 'cardio' => 1],
        'fat_loss'       => ['cardio' => 5, 'strength' => 2, 'core' => 2],
        'maintenance'    => ['strength' => 3, 'cardio' => 3, 'core' => 2],
        'general_health' => ['cardio' => 3, 'strength' => 3, 'core' => 3],
        default          => ['strength' => 3, 'cardio' => 3, 'core' => 2],
    };

    // Determine total recommendation count based on activity level
    $totalCount = match ($activityLevel) {
        'sedentary'         => 4,
        'lightly_active'    => 5,
        'moderately_active' => 6,
        'very_active'       => 7,
        'extra_active'      => 8,
        default             => 5,
    };

    // Build recommendation slots proportionally
    $totalWeight = array_sum($categoryWeights);
    $slots = [];
    foreach ($categoryWeights as $cat => $w) {
        $count = max(1, (int) round(($w / $totalWeight) * $totalCount));
        $slots[$cat] = $count;
    }

    // Adjust so we don't overshoot
    while (array_sum($slots) > $totalCount) {
        // Reduce lowest-priority category
        $minCat = array_keys($slots, min($slots))[0];
        if ($slots[$minCat] > 1) {
            $slots[$minCat]--;
        } else {
            break;
        }
    }

    // Determine intensity based on age and activity level
    $intensity = 'moderate';
    if ($age < 30 && in_array($activityLevel, ['very_active', 'extra_active'])) {
        $intensity = 'high';
    } elseif ($age >= 50 || $activityLevel === 'sedentary') {
        $intensity = 'light';
    }

    // Build recommendations
    $recommendations = [];

    foreach ($slots as $cat => $count) {
        $available = $byCategory[$cat] ?? [];
        if (!$available) continue;

        shuffle($available);
        $picked = array_slice($available, 0, $count);

        foreach ($picked as $ex) {
            // Determine sets/reps/rest based on goal + intensity
            $sets = 3;
            $reps = '10-12';
            $rest = 60;
            $priority = 'recommended';

            if ($cat === 'strength') {
                if ($goal === 'muscle_gain') {
                    $sets = $intensity === 'high' ? 5 : 4;
                    $reps = $intensity === 'high' ? '6-8' : '8-10';
                    $rest = $intensity === 'high' ? 120 : 90;
                    $priority = 'high';
                } elseif ($goal === 'fat_loss') {
                    $sets = 3;
                    $reps = '12-15';
                    $rest = 45;
                } else {
                    $sets = $intensity === 'light' ? 2 : 3;
                    $reps = '10-12';
                    $rest = 60;
                }
            } elseif ($cat === 'cardio') {
                if ($goal === 'fat_loss') {
                    $sets = 1;
                    $reps = $intensity === 'high' ? '25 mins' : ($intensity === 'light' ? '15 mins' : '20 mins');
                    $rest = 0;
                    $priority = 'high';
                } else {
                    $sets = 1;
                    $reps = $intensity === 'light' ? '10 mins' : '15 mins';
                    $rest = 0;
                }
            } elseif ($cat === 'core') {
                $sets = $intensity === 'light' ? 2 : 3;
                $reps = $intensity === 'high' ? '15-20' : '10-15';
                $rest = 30;
            }

            // Build reason text
            $reason = build_recommendation_reason($ex, $goal, $activityLevel, $sex, $age, $weight, $intensity);

            $recommendations[] = [
                'exercise'       => $ex,
                'recommendation' => $reason,
                'sets'           => $sets,
                'reps'           => $reps,
                'rest_seconds'   => $rest,
                'priority'       => $priority,
                'category'       => $cat,
            ];
        }
    }

    // Sort: high priority first, then recommended
    usort($recommendations, function ($a, $b) {
        $order = ['high' => 0, 'recommended' => 1];
        return ($order[$a['priority']] ?? 2) <=> ($order[$b['priority']] ?? 2);
    });

    return $recommendations;
}

/**
 * Builds a human-readable reason string explaining why an exercise was recommended.
 */
function build_recommendation_reason(
    array  $exercise,
    string $goal,
    string $activityLevel,
    string $sex,
    int    $age,
    float  $weight,
    string $intensity
): string {
    $name      = $exercise['name'];
    $category  = $exercise['category'];
    $muscle    = $exercise['muscle_group'];
    $goalLabel = ucwords(str_replace('_', ' ', $goal));

    $reasons = [];

    // Goal-based reason
    if ($goal === 'muscle_gain' && $category === 'strength') {
        $reasons[] = "Ideal for your {$goalLabel} goal — targets {$muscle} with compound resistance.";
    } elseif ($goal === 'fat_loss' && $category === 'cardio') {
        $reasons[] = "Great for your {$goalLabel} goal — maximises calorie burn through sustained effort.";
    } elseif ($goal === 'fat_loss' && $category === 'strength') {
        $reasons[] = "Strength training preserves muscle mass during fat loss — works {$muscle}.";
    } elseif ($goal === 'muscle_gain' && $category === 'cardio') {
        $reasons[] = "Light cardio supports recovery and cardiovascular health alongside muscle building.";
    } elseif ($category === 'core') {
        $reasons[] = "Core stability supports all other exercises and improves posture.";
    } else {
        $reasons[] = "Balanced addition for your {$goalLabel} routine — engages {$muscle}.";
    }

    // Intensity note
    if ($intensity === 'light') {
        $reasons[] = "Adjusted to a lighter intensity based on your current activity level.";
    } elseif ($intensity === 'high') {
        $reasons[] = "Elevated intensity to match your high activity level.";
    }

    // Age-based note
    if ($age >= 50) {
        $reasons[] = "Lower impact variation recommended for joint health.";
    } elseif ($age < 25 && $category === 'strength') {
        $reasons[] = "Great age to build foundational strength.";
    }

    return implode(' ', $reasons);
}
