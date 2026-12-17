<?php
declare(strict_types=1);

/**
 * Idempotent Migration & Catalog Seeder:
 *  1. Creates `member_home_equipment` (1NF normalized per-member home equipment selections).
 *  2. Adds `safety_notes`, `contraindications`, and `reference_source` nullable columns to `exercises`.
 *  3. Applies verified equipment classification fixes on global (`gym_id = 0`) exercises
 *     (separating unloaded barbell moves from loaded barbell + weight plate lifts and bench requirements).
 *  4. Seeds curated home-equipment exercises with execution cues, safety precautions,
 *     contraindications, and credible exercise science references (NSCA, ACSM, ACE, ExRx.net).
 *  5. Backfills safety/contraindication/reference metadata on existing home-eligible global exercises
 *     where those fields are currently NULL.
 *
 * Safe to run repeatedly on both local MySQL 8 and TiDB Cloud.
 */

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require_once __DIR__ . '/../../core/bootstrap.php';
}

function migrate_home_equipment_system(?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $stats = [
        'table_created' => false,
        'columns_added' => [],
        'classifications_updated' => 0,
        'exercises_inserted' => 0,
        'exercises_skipped' => 0,
        'metadata_backfilled' => 0,
    ];

    // 1. Create normalized member_home_equipment table
    $tblExists = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_home_equipment'"
    )->fetchColumn();

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS member_home_equipment (
            user_id INT UNSIGNED NOT NULL,
            equipment_key VARCHAR(40) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, equipment_key),
            INDEX idx_home_equip_key (equipment_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    if ($tblExists === 0) {
        $stats['table_created'] = true;
    }

    // 1b. Create normalized home_equipment_requests log table (for member-requested missing equipment)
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

    // 1c. Create dynamic home_equipment_catalog table (for admin-activated home equipment items)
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

    // 1d. Create separate member_equipment_familiarization table (ownership never implies familiarization)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS member_equipment_familiarization (
            user_id INT UNSIGNED NOT NULL,
            equipment_key VARCHAR(40) NOT NULL,
            confirmed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, equipment_key),
            INDEX idx_mem_eq_fam_key (equipment_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 2. Add nullable safety, classification override, & familiarization metadata columns to exercises
    $colCheckStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exercises' AND COLUMN_NAME = ?"
    );
    $columnsToAdd = [
        'safety_notes'                       => 'ALTER TABLE exercises ADD COLUMN safety_notes TEXT DEFAULT NULL AFTER description',
        'contraindications'                  => 'ALTER TABLE exercises ADD COLUMN contraindications TEXT DEFAULT NULL AFTER safety_notes',
        'reference_source'                   => 'ALTER TABLE exercises ADD COLUMN reference_source VARCHAR(255) DEFAULT NULL AFTER contraindications',
        'movement_pattern'                   => 'ALTER TABLE exercises ADD COLUMN movement_pattern VARCHAR(32) DEFAULT NULL AFTER reference_source',
        'workout_phase'                      => 'ALTER TABLE exercises ADD COLUMN workout_phase VARCHAR(40) DEFAULT NULL AFTER movement_pattern',
        'requires_equipment_familiarization' => 'ALTER TABLE exercises ADD COLUMN requires_equipment_familiarization TINYINT(1) NOT NULL DEFAULT 0 AFTER workout_phase',
    ];
    foreach ($columnsToAdd as $colName => $ddl) {
        $colCheckStmt->execute([$colName]);
        if ((int) $colCheckStmt->fetchColumn() === 0) {
            $pdo->exec($ddl);
            $stats['columns_added'][] = $colName;
        }
    }

    // 3. Apply verified equipment classification fixes on global catalog (gym_id = 0)
    //    Ensures Barbell (unloaded) vs Barbell + Weight Plates (loaded), Bench/Rack requirements,
    //    and strict separation of Outdoor vs indoor Home Bodyweight exercises.
    $classificationFixes = [
        // Previously missing Bench despite name "over bench"
        'Palms-down wrist curl over bench'    => 'Barbell, Bench / Dumbbells, Bench',
        // Hidden support/bench requirements previously misclassified as Bodyweight
        'Chair / Bench Tricep Dips'           => 'Weight Bench',
        'Incline Push-Up'                     => 'Weight Bench',
        'Decline Push-Up'                     => 'Weight Bench',
        'Bulgarian Split Squat (Bodyweight)'  => 'Weight Bench',
        // Outdoor-specific cardio (not assumed available for indoor Home workouts)
        'Trail Running/Walking'               => 'Outdoor',
        // Loaded barbell lifts requiring Weight Plates (and Bench/Rack where applicable)
        'Deadlift'                            => 'Barbell, Weight Plate',
        'Barbell row'                         => 'Barbell, Weight Plate',
        'Power Snatch'                        => 'Barbell, Weight Plate',
        'Narrow-stance squat'                 => 'Barbell, Weight Plate, Squat Rack',
        'Bench press'                         => 'Barbell, Weight Plate, Bench',
        'Barbell Bench Press - Medium Grip'   => 'Barbell, Weight Plate, Bench',
        'Close-grip bench press'              => 'Barbell, Weight Plate, Bench',
        'Neck Press'                          => 'Barbell, Weight Plate, Bench',
        'Deadlift with Bands'                 => 'Barbell, Weight Plate, Resistance Bands',
        'Clean and press'                     => 'Barbell, Weight Plate / Dumbbells',
        'Squat'                               => 'Barbell, Weight Plate, Squat Rack',
    ];
    $fixStmt = $pdo->prepare(
        "UPDATE exercises SET equipment = ? WHERE gym_id = 0 AND LOWER(TRIM(name)) = LOWER(?) AND COALESCE(equipment, '') != ?"
    );
    foreach ($classificationFixes as $exName => $correctEquip) {
        $fixStmt->execute([$correctEquip, $exName, $correctEquip]);
        $stats['classifications_updated'] += $fixStmt->rowCount();
    }

    // 4. Seed curated home-equipment exercises (idempotent by lowercase name within gym_id = 0)
    $existing = [];
    $stmtEx = $pdo->query("SELECT LOWER(TRIM(name)) FROM exercises WHERE gym_id = 0");
    foreach ($stmtEx->fetchAll(PDO::FETCH_COLUMN) as $n) {
        $existing[(string) $n] = true;
    }

    // Credible reference sources
    $refNSCA = 'NSCA Essentials of Strength Training and Conditioning (4th ed.)';
    $refACSM = "ACSM's Guidelines for Exercise Testing and Prescription (11th ed.)";
    $refACE  = 'ACE Exercise Library (American Council on Exercise)';
    $refExRx = 'ExRx.net Kinesiology Exercise Directory';

    // Format:
    // [name, category, category_id, muscle_group, muscle_group_id, equipment, difficulty_level, description, safety_notes, contraindications, reference_source]
    // category_id: 1=Strength, 2=Core, 3=Cardio, 4=Functional, 5=Flexibility
    // muscle_group_id: 1=Legs, 2=Chest, 3=Posterior Chain, 4=Back, 5=Abdominals, 6=Full Body, 7=Shoulders, 8=Arms, 9=Obliques
    $newExercises = [
        // --- Bodyweight & Indoor-Wall Essentials (zero unconfirmed chairs/benches) ---
        [
            'Incline Push-Up', 'strength', 1, 'chest', 2, 'Weight Bench', 1,
            'Place hands on a stable weight bench, keep your body in a straight line from head to heels, lower chest toward the edge, and press back up.',
            'Keep wrists neutral, elbows angled roughly 45 degrees from the torso, and brace the core to prevent lower-back sagging.',
            'Acute wrist, elbow, or anterior shoulder pain; modify range of motion or stop if sharp joint pain occurs.',
            $refACE
        ],
        [
            'Decline Push-Up', 'strength', 1, 'chest', 2, 'Weight Bench', 2,
            'Elevate feet on a stable weight bench with hands on the floor shoulder-width apart; lower chest with control and press up.',
            'Maintain a rigid plank line without letting the hips drop or the neck crane downward.',
            'Rotator cuff impingement, uncontrolled hypertension (head-down posture), or wrist instability.',
            $refNSCA
        ],
        [
            'Bulgarian Split Squat (Bodyweight)', 'strength', 1, 'legs', 1, 'Weight Bench', 2,
            'Rest the top of your back foot on a stable weight bench behind you, lower until the front thigh is near parallel, and drive through the front foot.',
            'Track the front knee in line with the second toe and maintain an upright or slight forward torso lean.',
            'Acute patellofemoral knee pain, ankle instability, or severe balance impairments.',
            $refNSCA
        ],
        [
            'Wall Push-Up', 'strength', 1, 'chest', 2, 'Bodyweight', 1,
            'Stand an arm\'s length facing a stable, unobstructed indoor wall with hands shoulder-width apart at chest height; bend elbows to bring chest toward the wall and press smoothly back.',
            'Use a solid, unobstructed wall (avoid doors or glass), keep core braced so hips do not sag, and keep elbows angled about 45 degrees.',
            'Acute wrist, elbow, or anterior shoulder pain; adjust foot distance closer to the wall to reduce load.',
            $refACE
        ],
        [
            'Knee Push-Up', 'strength', 1, 'chest', 2, 'Bodyweight', 1,
            'Start on hands and knees on the floor with hands slightly wider than shoulders and body straight from head to knees; lower chest smoothly toward the floor and press back up.',
            'Keep hips aligned with torso without arching the lower back, keep elbows ~45 degrees from ribs, and cushion knees if needed.',
            'Acute wrist, shoulder, or patellar kneeling pain; substitute Wall Push-Up if kneeling is uncomfortable.',
            $refACE
        ],
        [
            'Bodyweight Split Squat', 'strength', 1, 'legs', 1, 'Bodyweight', 1,
            'Stand in a long staggered stance with both feet on the floor; lower your back knee straight down toward the floor while keeping torso tall, then drive up through the front foot.',
            'Keep front knee tracking over the second toe and heels grounded on the front foot; complete equal reps on both legs.',
            'Acute knee or ankle pain, or balance instability; stand near a stable wall for light fingertip balance if needed.',
            $refNSCA
        ],
        [
            'Bodyweight Good Morning', 'strength', 1, 'posterior chain', 3, 'Bodyweight', 1,
            'Stand with feet hip-width apart and fingertips lightly behind ears or across chest; soften knees, hinge hips backward with a flat back until you feel a hamstring stretch, then squeeze glutes to stand tall.',
            'Maintain a strictly neutral spine and stop hinging before the lower back rounds.',
            'Acute lumbar disc irritation or acute hamstring strain.',
            $refNSCA
        ],
        [
            'Prone Floor Lat Pull', 'strength', 1, 'back', 4, 'Bodyweight', 1,
            'Lie face down on the floor with arms extended overhead and chest lifted slightly; bend elbows to pull them back toward your ribs while squeezing shoulder blades down and together, then extend forward.',
            'Keep forehead looking down toward the floor to preserve neutral neck alignment and avoid straining the lower back.',
            'Acute lumbar extension intolerance or painful overhead shoulder impingement.',
            $refACE
        ],
        [
            'Low-Impact March in Place', 'cardio', 3, 'full body', 6, 'Bodyweight', 1,
            'Stand tall with core engaged and march briskly in place, lifting knees to comfortable hip height while swinging bent arms rhythmically to elevate heart rate.',
            'Maintain upright posture, wear supportive shoes or train on a non-slip floor, and keep breathing steady.',
            'Uncontrolled cardiovascular symptoms (chest pain or dizziness) or severe balance impairment.',
            $refACSM
        ],
        [
            'Standing Quadriceps Stretch', 'flexibility', 5, 'legs', 1, 'Bodyweight', 1,
            'Stand tall beside a stable wall for balance if needed, bend one knee to grasp the ankle behind you, keep knees together, and gently tuck hips forward to stretch the front thigh.',
            'Avoid arching the lower back or pulling forcefully on the knee joint; hold steadily and repeat on both sides.',
            'Acute knee ligament or meniscus injury, or painful end-range knee flexion.',
            $refACSM
        ],
        [
            'Child\'s Pose Back Stretch', 'flexibility', 5, 'back', 4, 'Bodyweight', 1,
            'Kneel on the floor, sit hips gently back toward your heels, and reach arms forward along the floor while resting your torso comfortably between thighs and breathing deeply.',
            'Keep movements gentle and breathe slowly into the ribs; widen knees if hip or abdominal compression feels tight.',
            'Acute knee flexion pain, acute ankle sprain, or severe hip impingement.',
            $refACE
        ],
        [
            'Standing Chest & Shoulder Stretch', 'flexibility', 5, 'chest', 2, 'Bodyweight', 1,
            'Stand tall with feet hip-width apart, interlace fingers gently behind your lower back (or pull elbows back with palms open), draw shoulder blades together, and open the chest without arching the lower back.',
            'Keep ribs stacked over pelvis and stretch to mild tension only—never force the shoulders into sharp pain.',
            'Acute anterior shoulder instability or recent rotator cuff surgery.',
            $refACSM
        ],
        [
            'Single-Leg Glute Bridge', 'strength', 1, 'posterior chain', 3, 'Bodyweight', 2,
            'Lie supine with one knee bent and the opposite leg extended; drive through the planted heel to lift hips until torso and thigh align.',
            'Avoid lumbar hyperextension at the top; squeeze glutes and keep pelvis level side-to-side.',
            'Acute hamstring strain or symptomatic sacroiliac joint irritation.',
            $refACE
        ],
        [
            'Wall Sit', 'strength', 1, 'legs', 1, 'Bodyweight', 1,
            'Lean your back flat against a stable, unobstructed indoor wall, walk feet forward shoulder-width apart, and slide down until knees bend up to 90 degrees while holding steadily.',
            'Use a solid unobstructed wall on a non-slip floor, stack knees over ankles rather than past toes, and breathe steadily without holding your breath.',
            'Uncontrolled hypertension (prolonged isometric holds) or acute anterior knee pain; hold a shallower knee angle if needed.',
            $refACSM
        ],
        [
            'Reverse Snow Angels', 'strength', 1, 'back', 4, 'Bodyweight', 1,
            'Lie face down with arms extended overhead, lift chest slightly, and sweep straight arms smoothly in an arc toward your hips while squeezing shoulder blades.',
            'Keep forehead neutral toward the floor to avoid cervical strain and move smoothly without jerking.',
            'Acute lumbar extension intolerance or painful shoulder impingement.',
            $refACE
        ],
        [
            'Bird Dog', 'core', 2, 'posterior chain', 3, 'Bodyweight', 1,
            'From hands and knees, simultaneously extend opposite arm and leg until level with the torso, pause briefly, and return with control.',
            'Keep hips and shoulders square to the floor; avoid arching the lower back as the leg extends.',
            'Acute wrist pain (perform on fists or forearms) or symptomatic knee pain when kneeling.',
            $refACE
        ],
        [
            'Side Plank', 'core', 2, 'obliques', 9, 'Bodyweight', 1,
            'Support your body on one forearm and the side of your foot, lifting hips to form a straight line from head to ankles.',
            'Stack the elbow directly beneath the shoulder and keep hips pressed forward without rolling backward.',
            'Acute shoulder instability or painful lateral elbow/shoulder conditions; regress to kneeling side plank if needed.',
            $refACE
        ],
        [
            'Hollow Body Hold', 'core', 2, 'abdominals', 5, 'Bodyweight', 2,
            'Lie supine, press the lower back firmly into the floor, lift shoulder blades and straight legs slightly off the floor, and hold.',
            'Stop the set or tuck knees if the lower back lifts off the floor; maintain steady breathing.',
            'Acute lumbar disc irritation, diastasis recti, or neck strain.',
            $refExRx
        ],
        [
            'Bear Crawl', 'functional', 4, 'full body', 6, 'Bodyweight', 2,
            'Start on hands and toes with knees hovering an inch above the floor and crawl forward moving opposite hand and foot together.',
            'Keep hips level and torso braced; take short controlled steps rather than rushing.',
            'Acute wrist, shoulder, or knee joint pain.',
            $refACE
        ],

        // --- Exercise Mat (floor-cushioned core, glutes, mobility) ---
        [
            'Mat Glute Bridge March', 'strength', 1, 'posterior chain', 3, 'Exercise Mat', 1,
            'Hold a glute bridge on an exercise mat and alternate lifting one foot a few inches off the floor while keeping hips level.',
            'Keep ribs down and pelvis level; avoid rocking side-to-side or arching the lower back.',
            'Acute lower-back pain or acute hamstring strain.',
            $refACE
        ],
        [
            'Mat Pilates Hundred', 'core', 2, 'abdominals', 5, 'Exercise Mat', 1,
            'Lie on an exercise mat with legs in tabletop or extended, curl shoulders slightly off the mat, and pulse straight arms rhythmically while breathing steadily.',
            'Maintain neutral-to-imprinted lumbar contact on the mat and relax the neck by supporting from the upper abs.',
            'Cervical spine pain, osteoporosis with flexion intolerance, or unmanaged diastasis recti.',
            $refACE
        ],
        [
            'Mat Cat-Cow Mobility Flow', 'flexibility', 5, 'back', 4, 'Exercise Mat', 1,
            'Kneel on an exercise mat on hands and knees; alternate gently rounding the spine upward on exhale and arching smoothly on inhale.',
            'Move slowly within a comfortable, pain-free range of motion without forcing end-range extension.',
            'Acute severe spinal disc herniation or painful wrist weight-bearing.',
            $refACSM
        ],
        [
            'Mat Kneeling Hip Flexor Stretch', 'flexibility', 5, 'legs', 1, 'Exercise Mat', 1,
            'Kneel with one knee cushioned on an exercise mat and the other foot planted forward; gently tuck the pelvis and shift hips forward to feel a stretch in the front hip.',
            'Keep torso upright and avoid hyperextending the lower back; hold steadily without bouncing.',
            'Acute anterior knee pain when kneeling or acute hip labral impingement.',
            $refACSM
        ],
        [
            'Mat Side-Lying Clamshells', 'strength', 1, 'legs', 1, 'Exercise Mat', 1,
            'Lie on your side on an exercise mat with knees bent and feet stacked; rotate the top knee open while keeping pelvis still, then lower slowly.',
            'Prevent the top hip from rolling backward so gluteus medius performs the work.',
            'Acute lateral hip bursitis if lying directly on the tender hip.',
            $refACE
        ],
        [
            'Mat V-Up', 'core', 2, 'abdominals', 5, 'Exercise Mat', 2,
            'Lie flat on an exercise mat with arms extended overhead; simultaneously raise torso and straight legs to reach hands toward toes, then lower smoothly.',
            'Avoid jerking with momentum; regress to bent-knee tuck-ups if the lower back strains.',
            'Acute lumbar spine pain, hip flexor tendinopathy, or spinal flexion contraindications.',
            $refExRx
        ],

        // --- Dumbbells (fills back, posterior chain, legs L2, shoulders, triceps) ---
        [
            'Dumbbell Goblet Squat', 'strength', 1, 'legs', 1, 'Dumbbells', 1,
            'Hold one dumbbell vertically against your chest with both hands, squat down keeping chest tall and knees tracking over toes, then stand smoothly.',
            'Keep heels planted flat and brace the core before descending; stop at a depth where your lower back stays neutral.',
            'Acute knee or hip joint pain; reduce range of motion or load as needed.',
            $refNSCA
        ],
        [
            'Dumbbell Romanian Deadlift', 'strength', 1, 'posterior chain', 3, 'Dumbbells', 1,
            'Hold dumbbells in front of thighs with soft knees; hinge hips backward with a flat back until hamstrings feel a firm stretch, then drive hips forward.',
            'Keep dumbbells close to your legs and maintain a neutral spine—never round the lower back to chase extra depth.',
            'Acute lumbar disc injury or acute hamstring strain.',
            $refNSCA
        ],
        [
            'Dumbbell Bent-Over Row', 'strength', 1, 'back', 4, 'Dumbbells', 1,
            'Hinge forward at the hips with a flat back holding dumbbells at arm length; pull weights toward your lower ribs while squeezing shoulder blades together.',
            'Keep neck neutral and avoid shrugging shoulders or jerking the torso upward.',
            'Acute lower-back pain (use chest/bench-supported variation instead).',
            $refNSCA
        ],
        [
            'Dumbbell Shoulder Press', 'strength', 1, 'shoulders', 7, 'Dumbbells', 1,
            'Hold dumbbells at shoulder height with palms forward or neutral; brace core and press overhead until elbows are nearly straight, then lower with control.',
            'Avoid excessive lower-back arching; keep ribs stacked over pelvis throughout each rep.',
            'Acute shoulder impingement, rotator cuff tear, or painful overhead mobility limitation.',
            $refNSCA
        ],
        [
            'Dumbbell Overhead Triceps Extension', 'strength', 1, 'triceps', 8, 'Dumbbells', 1,
            'Hold a dumbbell overhead with both hands (or single arm), keep upper arms steady near ears, lower the weight behind the head, and extend elbows smoothly.',
            'Keep elbows tucked without flaring sharply and avoid arching the lower back.',
            'Acute elbow tendinopathy or painful overhead shoulder mobility restriction.',
            $refExRx
        ],
        [
            'Dumbbell Bulgarian Split Squat', 'strength', 1, 'legs', 1, 'Dumbbells', 2,
            'Hold dumbbells at your sides with the rear foot elevated on a sturdy surface; lower into a controlled split squat and drive up through the front heel.',
            'Select loads you can control smoothly; keep front knee aligned with toes and torso stable.',
            'Acute knee pain, ankle instability, or balance impairment.',
            $refNSCA
        ],
        [
            'Dumbbell Renegade Row', 'strength', 1, 'back', 4, 'Dumbbells', 2,
            'Set up in a high plank holding hex dumbbells with feet wide for stability; row one dumbbell to the hip while keeping hips square, then alternate.',
            'Use flat-sided hex dumbbells that cannot roll; brace core tightly to prevent hip twisting.',
            'Wrist pain under load, acute shoulder instability, or uncontrolled lower-back sagging.',
            $refACE
        ],

        // --- Dumbbells + Weight Bench (AND combo exercises) ---
        [
            'Single-Arm Dumbbell Row (Bench-Supported)', 'strength', 1, 'back', 4, 'Dumbbells, Weight Bench', 1,
            'Place one hand and knee on a weight bench for support with a flat back; pull a dumbbell with the free arm toward your hip and lower smoothly.',
            'Avoid twisting the torso to heave the weight; keep shoulders level and pull with the lats.',
            'Acute shoulder or elbow pain; choose manageable weight to preserve strict alignment.',
            $refNSCA
        ],
        [
            'Dumbbell Step-Up (Bench)', 'strength', 1, 'legs', 1, 'Dumbbells, Weight Bench', 1,
            'Hold dumbbells at your sides, place one full foot firmly on a sturdy weight bench, drive through that leg to stand tall, and step down with control.',
            'Ensure the bench is stable and does not tip; avoid pushing off forcefully with the trailing foot.',
            'Acute knee pain, balance impairment, or unstable bench setup.',
            $refNSCA
        ],
        [
            'Dumbbell Seated Shoulder Press (Bench)', 'strength', 1, 'shoulders', 7, 'Dumbbells, Weight Bench', 1,
            'Sit upright on a weight bench with feet planted, hold dumbbells at ear level, and press overhead with controlled tempo.',
            'Keep core braced and avoid flaring ribs or banging dumbbells together overhead.',
            'Acute shoulder impingement or painful overhead range of motion.',
            $refExRx
        ],
        [
            'Dumbbell Pullover', 'strength', 1, 'chest', 2, 'Dumbbells, Weight Bench', 2,
            'Lie supine on a weight bench holding one dumbbell overhead with slightly bent elbows; lower the weight in a controlled arc behind your head and pull back over the chest.',
            'Keep ribs anchored to avoid hyperextending the lumbar spine and stop if shoulder feels strained at bottom range.',
            'Anterior shoulder instability or rotator cuff impingement.',
            $refExRx
        ],

        // --- Resistance Bands (full standalone coverage across all muscle groups) ---
        [
            'Resistance Band Chest Press', 'strength', 1, 'chest', 2, 'Resistance Bands', 1,
            'Wrap a resistance band across your upper back or secure it behind you at chest height; press handles forward until arms extend, then return slowly.',
            'Inspect band for tears before use, keep wrists straight, and control the return phase without snapping.',
            'Acute anterior shoulder or pectoral strain; avoid damaged bands.',
            $refACE
        ],
        [
            'Resistance Band Seated Row', 'strength', 1, 'back', 4, 'Resistance Bands', 1,
            'Sit tall with legs extended and loop a resistance band securely around the mid-foot; pull handles toward your lower ribs squeezing shoulder blades together.',
            'Ensure the band is securely anchored around footwear so it cannot slip toward your face; keep spine upright.',
            'Acute elbow or wrist pain; do not pull with rounded lumbar spine.',
            $refACE
        ],
        [
            'Resistance Band Pull-Apart', 'strength', 1, 'back', 4, 'Resistance Bands', 1,
            'Hold a resistance band at shoulder height with straight arms; pull hands apart until the band touches your chest while squeezing upper back muscles.',
            'Keep shoulders down away from ears and avoid arching the lower back as tension increases.',
            'Acute shoulder impingement or painful horizontal abduction.',
            $refACE
        ],
        [
            'Resistance Band Squat', 'strength', 1, 'legs', 1, 'Resistance Bands', 1,
            'Stand on the center of a resistance band with feet shoulder-width apart, loop ends over shoulders, squat to comfortable depth, and drive up against band tension.',
            'Keep knees aligned with toes and control the ascent and descent smoothly.',
            'Acute knee or lower-back pain; reduce band tension if form breaks down.',
            $refACE
        ],
        [
            'Resistance Band Romanian Deadlift', 'strength', 1, 'posterior chain', 3, 'Resistance Bands', 1,
            'Stand on a resistance band holding both ends with a flat back; hinge hips backward with soft knees and drive hips forward squeezing glutes.',
            'Keep spine neutral throughout the hinge and grip band evenly on both sides.',
            'Acute lumbar disc irritation or acute hamstring strain.',
            $refACE
        ],
        [
            'Resistance Band Overhead Press', 'strength', 1, 'shoulders', 7, 'Resistance Bands', 1,
            'Stand securely on a resistance band, bring handles to shoulder height, and press overhead while bracing the core.',
            'Check footing security before pressing and keep ribs stacked over hips without leaning back.',
            'Acute shoulder impingement or painful overhead lifting.',
            $refACE
        ],
        [
            'Resistance Band Biceps Curl', 'strength', 1, 'biceps', 8, 'Resistance Bands', 1,
            'Stand on a resistance band with palms facing forward and elbows pinned at your sides; curl handles toward shoulders and lower slowly.',
            'Avoid swinging your torso to overcome peak band tension at the top.',
            'Acute biceps tendinopathy or elbow joint pain.',
            $refACE
        ],
        [
            'Resistance Band Triceps Pushdown', 'strength', 1, 'triceps', 8, 'Resistance Bands', 1,
            'Anchor a resistance band safely overhead (or hold behind neck/door anchor), keep elbows tucked, and extend forearms downward until arms are straight.',
            'Verify the overhead anchor cannot slip before applying tension and keep wrists neutral.',
            'Acute elbow tendinopathy or painful triceps extension.',
            $refACE
        ],
        [
            'Resistance Band Pallof Press', 'core', 2, 'obliques', 9, 'Resistance Bands', 2,
            'Anchor a band at chest height to your side; hold the handle at your sternum, step out to create tension, and press straight forward while resisting rotation.',
            'Brace abs and glutes tightly so hips and shoulders stay square; breathe evenly.',
            'Acute symptomatic rotational back pain; start with light band resistance.',
            $refNSCA
        ],
        [
            'Resistance Band Lateral Walk', 'strength', 1, 'legs', 1, 'Resistance Bands', 1,
            'Place a looped resistance band around thighs or ankles, drop into a quarter squat, and take controlled lateral steps keeping constant tension.',
            'Keep toes pointing forward and prevent knees from collapsing inward.',
            'Acute lateral hip bursitis or ankle instability.',
            $refACE
        ],

        // --- Kettlebell (L1–L3 foundational coverage) ---
        [
            'Kettlebell Goblet Squat', 'strength', 1, 'legs', 1, 'Kettlebell', 1,
            'Hold a kettlebell by the horns close to your chest, squat with an upright torso until thighs approach parallel, and stand tall.',
            'Keep heels grounded and elbows tucked inside knees at the bottom; maintain a neutral spine.',
            'Acute knee, hip, or lower-back pain.',
            $refNSCA
        ],
        [
            'Kettlebell Deadlift', 'strength', 1, 'posterior chain', 3, 'Kettlebell', 1,
            'Stand with a kettlebell between your feet, hinge hips back with a flat spine to grip the handle, brace core, and stand tall squeezing glutes.',
            'Keep shins nearly vertical and shoulders packed down; never round the lower back.',
            'Acute lumbar disc injury or acute hamstring tear.',
            $refACE
        ],
        [
            'Kettlebell Two-Hand Swing', 'functional', 4, 'posterior chain', 3, 'Kettlebell', 2,
            'Hinge at the hips and explosively snap hips forward to swing the kettlebell to chest height using hip drive rather than arm lift.',
            'Keep back flat, avoid squatting the swing or hyperextending the lower back at lockout, and clear surrounding floor space.',
            'Acute lower-back injury, poor hip-hinge mechanics, or uncontrolled shoulder pain.',
            $refNSCA
        ],
        [
            'Kettlebell Single-Arm Row', 'strength', 1, 'back', 4, 'Kettlebell', 1,
            'Take a staggered stance, brace your free forearm on your front thigh, and row the kettlebell toward your hip with a neutral spine.',
            'Keep shoulders level without twisting the torso and lower with full control.',
            'Acute lumbar strain or elbow/wrist tendinopathy.',
            $refACE
        ],
        [
            'Kettlebell Overhead Press', 'strength', 1, 'shoulders', 7, 'Kettlebell', 2,
            'Clean a kettlebell to the rack position with wrist straight; brace core and press straight overhead until the arm locks out cleanly.',
            'Keep wrist neutral (not bent back) and avoid leaning sideways or hyperextending the lumbar spine.',
            'Acute shoulder impingement, rotator cuff injury, or painful overhead mobility restriction.',
            $refNSCA
        ],
        [
            'Kettlebell Halo', 'core', 2, 'shoulders', 7, 'Kettlebell', 1,
            'Hold a light kettlebell upside down by the horns at chest height and circle it slowly around your head in both directions while keeping torso still.',
            'Use a light manageable bell, keep ribs braced down, and maintain clearance around your head.',
            'Acute shoulder impingement, cervical spine pain, or painful overhead mobility.',
            $refACE
        ],
        [
            'Kettlebell Turkish Get-Up', 'functional', 4, 'full body', 6, 'Kettlebell', 3,
            'From lying supine with one kettlebell pressed overhead, transition step-by-step to standing and back down while keeping eyes on the locked-out bell.',
            'Master unweighted movement first, keep the working wrist straight, and never rush transitions.',
            'Acute shoulder instability, knee pain on kneeling transitions, or wrist pain under overhead load.',
            $refNSCA
        ],

        // --- Pull-Up Bar (L1–L2 approachable progressions) ---
        [
            'Dead Hang', 'strength', 1, 'back', 4, 'Pull-up Bar', 1,
            'Grip a sturdy pull-up bar slightly wider than shoulder-width and hang with arms extended while breathing steadily to build grip and shoulder health.',
            'Verify the pull-up bar is securely mounted before bearing full weight and step down smoothly rather than dropping.',
            'Acute shoulder dislocation/instability or painful shoulder impingement.',
            $refExRx
        ],
        [
            'Scapular Pull-Ups', 'strength', 1, 'back', 4, 'Pull-up Bar', 1,
            'Hang from a pull-up bar with straight arms and pull shoulder blades down and back to lift your body a few inches without bending elbows.',
            'Keep core lightly braced to avoid swinging and move smoothly through controlled scapular depression.',
            'Acute shoulder impingement or unstable bar mounting.',
            $refACE
        ],
        [
            'Hanging Knee Raise', 'core', 2, 'abdominals', 5, 'Pull-up Bar', 1,
            'Hang from a pull-up bar with braced shoulders and curl knees upward toward your chest by tilting the pelvis, then lower slowly without swinging.',
            'Eliminate body swing between reps and verify pull-up bar security before starting.',
            'Acute shoulder instability, grip pain, or hip flexor strain.',
            $refExRx
        ],
        [
            'Standard Pull-Up', 'strength', 1, 'back', 4, 'Pull-up Bar', 2,
            'Grip the pull-up bar with palms facing away slightly wider than shoulders; pull chest toward the bar driving elbows down, then lower to full control.',
            'Avoid kipping or craning the chin sharply over the bar; ensure the bar supports your full bodyweight.',
            'Acute shoulder impingement, medial/lateral epicondylitis, or unsecured doorway bar.',
            $refNSCA
        ],
        [
            'Chin-Up', 'strength', 1, 'biceps', 8, 'Pull-up Bar', 2,
            'Grip the pull-up bar with palms facing you at shoulder width; pull smoothly until chin clears the bar and lower under full control.',
            'Keep shoulders packed down and avoid bouncing at the bottom of the hang.',
            'Acute biceps tendinopathy, elbow tendinitis, or shoulder impingement.',
            $refNSCA
        ],
        [
            'Negative Pull-Up', 'strength', 1, 'back', 4, 'Pull-up Bar', 1,
            'Use a sturdy step to start with chin above the pull-up bar, engage your lats, and lower yourself as slowly as possible (3-5 seconds) to straight arms.',
            'Ensure your step/box is stable and avoid dropping abruptly at the bottom of the eccentric phase.',
            'Acute shoulder or elbow tendinopathy; limit volume to avoid excessive muscle soreness.',
            $refACE
        ],

        // --- Weight Bench (standalone bench exercises without weights) ---
        [
            'Bench Elevated Push-Up', 'strength', 1, 'chest', 2, 'Weight Bench', 1,
            'Place hands shoulder-width on a stable weight bench with body straight from head to heels; lower chest to the bench edge and press back up.',
            'Ensure the bench cannot slide on the floor and keep elbows tracked ~45 degrees from ribs.',
            'Acute wrist or anterior shoulder pain.',
            $refACE
        ],
        [
            'Bench Step-Up', 'strength', 1, 'legs', 1, 'Weight Bench', 1,
            'Step one full foot onto a stable weight bench, drive up through the lead heel until standing tall, and step down with control.',
            'Confirm bench stability before stepping and avoid pushing excessively off the rear toes.',
            'Acute knee pain or severe balance impairment.',
            $refNSCA
        ],
        [
            'Bench Bulgarian Split Squat', 'strength', 1, 'legs', 1, 'Weight Bench', 2,
            'Rest the top of your trailing foot on a weight bench behind you, lower into a controlled single-leg squat, and press back up through the front foot.',
            'Keep front knee aligned with toes and adjust stance distance so the lower back does not arch.',
            'Acute patellofemoral knee pain or ankle instability.',
            $refNSCA
        ],
        [
            'Bench Hip Thrust (Bodyweight)', 'strength', 1, 'posterior chain', 3, 'Weight Bench', 1,
            'Rest upper back across the long edge of a stable weight bench with feet flat on the floor; drive hips upward until torso and thighs are level.',
            'Brace the bench against a wall or heavy anchor so it cannot slide backward; keep chin slightly tucked.',
            'Acute lumbar extension pain or neck discomfort if head hangs back.',
            $refNSCA
        ],
        [
            'Bench Triceps Dip', 'strength', 1, 'triceps', 8, 'Weight Bench', 1,
            'Grip the front edge of a stable weight bench behind you with hips close to the bench; bend elbows to lower gently and press back up.',
            'Do not drop shoulders below elbow height to protect the anterior shoulder capsule; keep back close to the bench.',
            'Anterior shoulder impingement, rotator cuff injury, or wrist extension pain.',
            $refExRx
        ],

        // --- Barbell (Unloaded / Empty-Bar Safe Exercises) ---
        [
            'Barbell Good Morning (Unloaded)', 'strength', 1, 'posterior chain', 3, 'Barbell', 1,
            'Rest an unloaded barbell comfortably across your upper traps, keep knees soft, hinge hips back with a flat spine until torso nears 45 degrees, and stand tall.',
            'Keep barbell unloaded unless progressing with plates and rack; never round the lumbar spine.',
            'Acute lower-back injury, cervical spine sensitivity to bar placement, or acute hamstring strain.',
            $refNSCA
        ],
        [
            'Barbell Romanian Deadlift (Unloaded)', 'strength', 1, 'posterior chain', 3, 'Barbell', 1,
            'Hold an unloaded barbell in front of thighs with a shoulder-width grip; hinge hips backward keeping the bar close to the legs, then drive hips forward.',
            'Maintain a flat back and stop lowering as soon as hip movement stops to avoid lumbar rounding.',
            'Acute lumbar disc irritation or acute hamstring strain.',
            $refNSCA
        ],
        [
            'Barbell Overhead Press (Unloaded)', 'strength', 1, 'shoulders', 7, 'Barbell', 1,
            'Hold an unloaded barbell at the front of the shoulders with elbows slightly forward; brace core and press straight overhead cleanly.',
            'Keep glutes and abs engaged to prevent lower-back hyperextension; clear your chin smoothly on the vertical bar path.',
            'Acute shoulder impingement or painful overhead range of motion.',
            $refNSCA
        ],
        [
            'Barbell Bent-Over Row (Unloaded)', 'strength', 1, 'back', 4, 'Barbell', 1,
            'Hinge forward holding an unloaded barbell with a flat back; pull the bar to your lower ribs squeezing shoulder blades together and lower smoothly.',
            'Maintain a neutral spine and avoid jerking with the lower back.',
            'Acute lower-back pain or acute elbow/wrist strain.',
            $refNSCA
        ],
        [
            'Barbell Front Squat (Unloaded)', 'strength', 1, 'legs', 1, 'Barbell', 1,
            'Clean an unloaded barbell to the front-rack position across the front deltoids; squat down keeping elbows high and torso upright, then stand tall.',
            'Use a cross-arm grip if wrist mobility is tight and keep heels planted firmly on the floor.',
            'Acute knee, wrist, or shoulder pain.',
            $refNSCA
        ],

        // --- Weight Plates (Standalone Plate-Only Exercises) ---
        [
            'Weight Plate Goblet Squat', 'strength', 1, 'legs', 1, 'Weight Plate', 1,
            'Grip a single weight plate firmly at chest height with both hands, squat down keeping torso upright and knees tracking over toes, then drive up.',
            'Keep a secure two-handed grip on the plate edges and keep heels flat throughout.',
            'Acute knee or hip joint pain.',
            $refACE
        ],
        [
            'Weight Plate Front Raise', 'strength', 1, 'shoulders', 7, 'Weight Plate', 1,
            'Hold a weight plate at the 3 and 9 o-clock positions in front of thighs; raise with straight arms to shoulder height and lower smoothly.',
            'Avoid swinging your torso backward; stop at shoulder height if you feel pinching.',
            'Anterior shoulder impingement or rotator cuff pain.',
            $refExRx
        ],
        [
            'Weight Plate Russian Twist', 'core', 2, 'obliques', 9, 'Weight Plate', 1,
            'Sit with knees bent and torso slightly leaned back holding a weight plate at chest level; rotate torso smoothly side-to-side under control.',
            'Keep spine long rather than slumped and keep heels grounded if the lower back feels strained.',
            'Acute lumbar disc pathology or painful spinal rotation.',
            $refACE
        ],
        [
            'Weight Plate Halo', 'strength', 1, 'shoulders', 7, 'Weight Plate', 1,
            'Hold a light weight plate with both hands at chest height and orbit it smoothly around your head in alternating directions while bracing your core.',
            'Keep ribs braced down and use a manageable plate weight to avoid shoulder strain.',
            'Acute shoulder impingement or cervical spine discomfort.',
            $refACE
        ],
        [
            'Weight Plate Ground-to-Overhead', 'functional', 4, 'full body', 6, 'Weight Plate', 2,
            'Grip a weight plate at the sides, hinge with a flat back to lower it near mid-shin, then drive through hips and press smoothly overhead.',
            'Maintain neutral lumbar alignment at the bottom and clear your face safely on the press.',
            'Acute lower-back injury or overhead shoulder pain.',
            $refACE
        ],
        [
            'Weight Plate Bent-Over Row', 'strength', 1, 'back', 4, 'Weight Plate', 1,
            'Hinge forward with a flat back holding a weight plate by its edges; pull the plate toward your lower ribs squeezing shoulder blades, then lower slowly.',
            'Keep neck aligned with spine and ensure a dry, secure grip on the plate.',
            'Acute lower-back pain.',
            $refExRx
        ],

        // --- Barbell + Weight Plates (Loaded Barbell Exercises) ---
        [
            'Loaded Barbell Romanian Deadlift', 'strength', 1, 'posterior chain', 3, 'Barbell, Weight Plate', 2,
            'Load weight plates with collars onto a barbell, stand tall, hinge hips backward keeping the bar against thighs/shins, and drive hips forward.',
            'Always secure plates with collars, brace the core before each rep, and maintain a flat back.',
            'Acute lumbar disc injury or acute hamstring strain.',
            $refNSCA
        ],
        [
            'Loaded Barbell Floor Press', 'strength', 1, 'chest', 2, 'Barbell, Weight Plate', 2,
            'Lie supine on the floor with a loaded barbell (plates secured with collars) at safe clearance; press upward and lower until triceps gently touch the floor.',
            'Use weight plates tall enough to clear your chest safely without a rack, secure collars, and control the descent.',
            'Acute anterior shoulder or elbow pain; do not attempt maximal loads without safety clearance.',
            $refNSCA
        ],
        [
            'Loaded Barbell Overhead Press', 'strength', 1, 'shoulders', 7, 'Barbell, Weight Plate', 2,
            'Clean a plate-loaded barbell to front shoulders, brace abs and glutes, and press straight overhead to full lockout, then lower with control.',
            'Secure plates with collars and choose a weight you can safely clean from the floor without a rack.',
            'Acute shoulder impingement, lower-back extension pain, or wrist instability.',
            $refNSCA
        ],
        [
            'Loaded Barbell Hip Thrust', 'strength', 1, 'posterior chain', 3, 'Barbell, Weight Plate, Weight Bench', 2,
            'Position upper back against a secured weight bench with a padded loaded barbell across the hip crease; drive through heels to full hip extension.',
            'Use a bar pad or folded towel across hips, secure plates with collars, and brace the bench against sliding.',
            'Acute lumbar extension pain or hip crease tenderness without padding.',
            $refNSCA
        ],

        // --- Jump Rope ---
        [
            'Basic Bounce Jump Rope', 'cardio', 3, 'full body', 6, 'Jump Rope', 1,
            'Turn the jump rope smoothly from the wrists and jump 1-2 inches off the floor landing softly on the balls of your feet.',
            'Wear supportive athletic shoes, jump on a forgiving surface, and keep overhead ceiling clearance.',
            'Acute Achilles tendinopathy, plantar fasciitis, stress fractures, or symptomatic knee/ankle impact pain.',
            $refACSM
        ],
        [
            'Jump Rope HIIT Intervals', 'cardio', 3, 'full body', 6, 'Jump Rope', 2,
            'Alternate brisk 30-second jump rope work intervals with 30-second active marching recovery periods for conditioning.',
            'Warm up ankles and calves first, land softly with slight knee bend, and scale intervals to match fitness level.',
            'Uncontrolled cardiovascular conditions, acute lower-limb impact injuries, or severe joint pain.',
            $refACSM
        ],

        // --- Stationary Bike ---
        [
            'Stationary Bike Steady-State Ride', 'cardio', 3, 'legs', 1, 'Stationary Bike', 1,
            'Adjust saddle height so the knee has a slight 25-35 degree bend at the bottom of the pedal stroke and pedal at a steady moderate cadence.',
            'Properly adjust seat and handlebar height to prevent knee or lower-back discomfort; keep hydration nearby.',
            'Uncontrolled cardiovascular symptoms (chest pain/dizziness) or acute patellofemoral pain at high resistance.',
            $refACSM
        ],
        [
            'Stationary Bike HIIT Sprints', 'cardio', 3, 'legs', 1, 'Stationary Bike', 2,
            'After a 5-minute warm-up, alternate 20-30 second high-resistance sprint intervals with 60-90 seconds of easy recovery spinning.',
            'Keep torso stable without excessive rocking and include a 5-minute gradual cool-down afterward.',
            'Uncontrolled hypertension, unstable cardiovascular disease, or acute knee joint flare-ups.',
            $refACSM
        ],

        // --- Treadmill ---
        [
            'Treadmill Incline Brisk Walk', 'cardio', 3, 'legs', 1, 'Treadmill', 1,
            'Walk briskly on a treadmill at a comfortable 3-8% incline with upright posture and natural arm swing without gripping the handrails.',
            'Always clip the treadmill safety stop key to clothing, start at a slow belt speed, and avoid leaning heavily on rails.',
            'Acute Achilles/calf strain, severe balance issues, or uncontrolled cardiovascular symptoms.',
            $refACSM
        ],
        [
            'Treadmill Tempo Run', 'cardio', 3, 'full body', 6, 'Treadmill', 2,
            'After a gradual warm-up walk/jog, run at a steady challenging pace (RPE 7/10) for 15-25 minutes, then cool down with a slow walk.',
            'Attach the safety key, maintain midfoot landing underneath your center of mass, and never step off a moving belt.',
            'Acute lower-limb impact injuries (shin splints, stress fracture, runner knee) or uncontrolled cardiac conditions.',
            $refACSM
        ],
    ];

    $insStmt = $pdo->prepare('
        INSERT INTO exercises (
            gym_id, name, category, category_id, muscle_group, muscle_group_id,
            equipment, difficulty_level, description, safety_notes, contraindications, reference_source
        ) VALUES (0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');

    foreach ($newExercises as $row) {
        [$name, $cat, $catId, $mg, $mgId, $equip, $diff, $desc, $safety, $contra, $ref] = $row;
        $key = strtolower(trim($name));
        if (isset($existing[$key])) {
            $stats['exercises_skipped']++;
            continue;
        }
        $insStmt->execute([$name, $cat, $catId, $mg, $mgId, $equip, $diff, $desc, $safety, $contra, $ref]);
        $existing[$key] = true;
        $stats['exercises_inserted']++;
    }

    // 5. Backfill safety_notes, contraindications, reference_source on existing global exercises where NULL
    $existingMetaBackfill = [
        'Bodyweight Squat' => [
            'Keep heels planted flat, brace core, and track knees over toes without caving inward.',
            'Acute knee or hip joint pain; reduce squat depth or use a chair box squat if needed.',
            $refNSCA,
        ],
        'Reverse Lunges' => [
            'Step back smoothly keeping torso upright and front knee aligned over the midfoot.',
            'Acute knee pain or balance instability; hold a wall or sturdy chair for balance.',
            $refACE,
        ],
        'Glute Bridge' => [
            'Drive through heels and squeeze glutes at the top without over-arching the lower back.',
            'Acute hamstring strain or symptomatic lumbar extension pain.',
            $refACE,
        ],
        'Standing Calf Raises' => [
            'Pause briefly at full heel elevation and lower with control; hold a wall for balance.',
            'Acute Achilles tendinopathy, calf strain, or plantar fasciitis.',
            $refExRx,
        ],
        'Pike Push-ups' => [
            'Keep core tight and lower head gently toward the triangle ahead of hands without flaring elbows sharply.',
            'Acute shoulder impingement, wrist pain, or uncontrolled hypertension (inverted head posture).',
            $refACE,
        ],
        'Prone Y-T-W Raises' => [
            'Keep forehead neutral toward the floor and lift smoothly using upper-back muscles rather than jerking.',
            'Acute shoulder impingement or lumbar extension discomfort.',
            $refACE,
        ],
        'Chair / Bench Tricep Dips' => [
            'Use a non-sliding sturdy surface and stop lowering once upper arms reach parallel to protect shoulders.',
            'Anterior shoulder impingement, rotator cuff injury, or wrist extension pain.',
            $refExRx,
        ],
        'Pushups' => [
            'Keep body in a straight plank line with elbows angled ~45 degrees from ribs; avoid lower-back sagging.',
            'Acute wrist, elbow, or anterior shoulder pain; elevate hands on an incline to regress.',
            $refNSCA,
        ],
        'Push-Ups - Close Triceps Position' => [
            'Keep wrists comfortable and elbows close to sides without collapsing the shoulders forward.',
            'Acute elbow tendinopathy, wrist pain, or anterior shoulder impingement.',
            $refExRx,
        ],
        'Single-Arm Push-Up' => [
            'Widen stance for anti-rotation stability and maintain full-body tension throughout the rep.',
            'Shoulder instability, wrist pain, or insufficient bilateral push-up base strength.',
            $refExRx,
        ],
        'Plank' => [
            'Maintain a neutral spine from ears to ankles, brace abs and glutes, and breathe steadily.',
            'Uncontrolled hypertension (prolonged isometric hold) or acute shoulder/lower-back pain.',
            $refACE,
        ],
        'Elbow plank' => [
            'Stack elbows directly beneath shoulders, keep hips level, and avoid letting the lower back sag.',
            'Uncontrolled hypertension or acute shoulder/lumbar pain.',
            $refACE,
        ],
        'Dead bug' => [
            'Press the lower back gently into the floor as opposite arm and leg extend; move slowly.',
            'Acute hip flexor pain or lumbar disc irritation if back arches off floor.',
            $refACE,
        ],
        'Superman' => [
            'Lift chest and thighs smoothly a few inches off the floor while keeping neck neutral looking down.',
            'Acute lumbar extension intolerance, spondylolisthesis, or facet joint pain.',
            $refACE,
        ],
        'Russian twists' => [
            'Keep chest tall and rotate through the ribcage under control rather than rounding the lower back.',
            'Acute lumbar disc herniation or painful spinal rotation.',
            $refACE,
        ],
        'Mountain Climbers' => [
            'Keep shoulders stacked over wrists and hips steady without bouncing up and down.',
            'Acute wrist pain, shoulder instability, or uncontrolled cardiovascular conditions.',
            $refACE,
        ],
        'Jumping Jacks' => [
            'Land softly on the balls of the feet with slight knee bend and wear supportive footwear.',
            'Acute ankle/knee impact injuries, stress fractures, or pelvic floor impact sensitivity (step-out modification).',
            $refACSM,
        ],
        'High Knees' => [
            'Stay tall, land softly on forefeet, and pump arms rhythmically at a controlled pace.',
            'Acute knee, ankle, or Achilles impact injuries; regress to high-knee marching.',
            $refACSM,
        ],
        'Burpee' => [
            'Brace core when stepping or jumping into plank to avoid lower-back sagging; step back instead of jumping to lower impact.',
            'Acute wrist, knee, or lower-back pain, or uncontrolled hypertension.',
            $refACE,
        ],
        'Dumbbell floor press' => [
            'Control dumbbells safely into position and touch triceps softly to the floor before pressing.',
            'Acute anterior shoulder or elbow pain.',
            $refNSCA,
        ],
        'Dumbbell lunges' => [
            'Keep torso upright, front knee aligned with toes, and step with controlled balance.',
            'Acute knee pain or ankle instability.',
            $refNSCA,
        ],
        'Bicep curls' => [
            'Keep elbows pinned near sides and avoid swinging the torso to lift the dumbbells.',
            'Acute biceps tendinopathy or wrist/elbow joint pain.',
            $refExRx,
        ],
        'Hammer Curls' => [
            'Maintain neutral wrists and steady elbows throughout concentric and eccentric phases.',
            'Acute forearm or elbow tendinopathy.',
            $refExRx,
        ],
        'Lateral raise' => [
            'Lift dumbbells smoothly to shoulder height with a slight elbow bend; avoid shrugging traps.',
            'Acute shoulder impingement or supraspinatus tendinopathy.',
            $refExRx,
        ],
        'Dumbbell Bench Press' => [
            'Plant feet firmly, retract shoulder blades onto the bench, and control dumbbells at the bottom.',
            'Acute anterior shoulder impingement or rotator cuff injury.',
            $refNSCA,
        ],
        'Dumbbell Flyes' => [
            'Maintain a slight bend in elbows and stop lowering once hands reach chest level to avoid overstretching shoulders.',
            'Anterior shoulder instability or pectoral strain.',
            $refExRx,
        ],
        'Hanging leg raise' => [
            'Verify pull-up bar stability, engage shoulders, and control the descent without swinging.',
            'Acute shoulder instability, grip pain, or lower-back strain from swinging.',
            $refExRx,
        ],
        'Jump rope' => [
            'Land softly on forefeet with slight knee bend and keep overhead clearance.',
            'Acute Achilles, ankle, or knee impact injuries.',
            $refACSM,
        ],
        'Stationary bike' => [
            'Set saddle height for a slight knee bend at bottom stroke and warm up gradually.',
            'Uncontrolled cardiovascular symptoms or acute knee pain under excessive resistance.',
            $refACSM,
        ],
        'Treadmill intervals' => [
            'Clip the safety stop key, warm up before fast intervals, and never step off a moving belt.',
            'Acute lower-limb impact injuries or uncontrolled cardiovascular conditions.',
            $refACSM,
        ],
        'Deadlift' => [
            'Secure weight plates with collars, brace the core, keep bar close to shins, and maintain a neutral spine.',
            'Acute lumbar disc herniation or acute hamstring strain.',
            $refNSCA,
        ],
        'Barbell row' => [
            'Secure plates with collars, hinge with a flat back, and pull without jerking the lower spine.',
            'Acute lower-back injury.',
            $refNSCA,
        ],
        'Bench press' => [
            'Secure plates with collars, keep feet planted and shoulders retracted, and use safety pins or a spotter for heavy loads.',
            'Acute anterior shoulder impingement or rotator cuff injury; never attempt near-max loads alone without safeties.',
            $refNSCA,
        ],
        'Barbell Curl' => [
            'Keep elbows tucked at your sides and avoid leaning backward to heave the bar.',
            'Acute wrist, elbow, or biceps tendon pain.',
            $refExRx,
        ],
        'Overhead press' => [
            'Brace abs and glutes tightly to keep ribs down and maintain a straight vertical bar path.',
            'Acute shoulder impingement or painful overhead mobility limitation.',
            $refNSCA,
        ],
        // Remaining 41 legacy home-eligible global exercises (ensuring 100% safety/contraindication/source coverage)
        'Bicycling' => [
            'Adjust seat height for a slight knee bend at bottom pedal stroke and maintain steady cadence.',
            'Uncontrolled cardiovascular symptoms or acute patellofemoral knee pain under high resistance.',
            $refACSM,
        ],
        'Jumping rope' => [
            'Land softly on the balls of the feet with slight knee bend on a forgiving non-slip surface.',
            'Acute Achilles tendinopathy, plantar fasciitis, stress fractures, or knee/ankle impact pain.',
            $refACSM,
        ],
        'Treadmill running' => [
            'Clip the treadmill safety stop key before starting, warm up gradually, and never step off a moving belt.',
            'Acute lower-limb impact injuries (shin splints, stress fracture, runner knee) or uncontrolled cardiac conditions.',
            $refACSM,
        ],
        'Bottoms Up' => [
            'Keep lower back controlled on the floor and lift hips smoothly using lower abdominals without swinging legs.',
            'Acute lumbar spine irritation or hip flexor strain.',
            $refExRx,
        ],
        'Cocoons' => [
            'Move with smooth abdominal control and keep the lower back pressed gently toward the floor as legs extend.',
            'Acute lumbar disc irritation, cervical strain, or unmanaged diastasis recti.',
            $refExRx,
        ],
        'Spider crawl' => [
            'Maintain a level plank torso without letting hips sag or rock excessively while bringing knee toward elbow.',
            'Acute wrist, shoulder, or lower-back pain.',
            $refACE,
        ],
        'Stomach Vacuum' => [
            'Exhale gently and draw the navel inward without straining the neck or holding breath to dizziness.',
            'Uncontrolled hypertension, pregnancy, or dizziness with breath-holding.',
            $refExRx,
        ],
        'Windmills' => [
            'Keep eyes on the top hand, hinge hips back smoothly, and start unweighted until shoulder and hamstring mobility are comfortable.',
            'Acute shoulder instability, acute lumbar pain, or acute hamstring strain.',
            $refACE,
        ],
        'Decline reverse crunch' => [
            'Grip the top bench pad securely and curl the pelvis smoothly without jerking momentum.',
            'Uncontrolled hypertension (inverted decline angle) or acute lumbar disc pathology.',
            $refExRx,
        ],
        'Dumbbell spell caster' => [
            'Use light controllable dumbbells, brace the core, and rotate smoothly through the hips and torso without snapping the lower back.',
            'Acute lumbar disc injury or painful spinal rotation.',
            $refExRx,
        ],
        'Dumbbell V-Sit Cross Jab' => [
            'Keep chest lifted and spine long while leaning back slightly; use light dumbbells and stop if lower back rounds.',
            'Acute lower-back pain or hip flexor strain.',
            $refACE,
        ],
        'Groiners' => [
            'Step one foot smoothly outside the hand from a controlled plank position without bouncing into the hip stretch.',
            'Acute hip impingement, groin strain, or wrist pain under load.',
            $refACE,
        ],
        'Leg-Up Hamstring Stretch' => [
            'Keep the lower back relaxed on the floor and hold a mild stretch without locking or forcing the knee.',
            'Acute hamstring tear or sciatic nerve irritation when pulling leg high.',
            $refACSM,
        ],
        'Quadruped Hip Circles' => [
            'Keep torso steady and hands stacked under shoulders while drawing slow, pain-free hip circles.',
            'Acute hip labral impingement or painful kneeling on hard floors.',
            $refACE,
        ],
        'Side Wrist Pull' => [
            'Stand tall with core lightly braced and lean gently to one side without twisting or forcing the shoulder.',
            'Acute shoulder impingement or lateral rib/oblique strain.',
            $refACSM,
        ],
        'Standing Hip Circles' => [
            'Move smoothly through a comfortable pain-free range of motion with knees softly unlocked.',
            'Acute hip joint inflammation or symptomatic lower-back pain.',
            $refACE,
        ],
        'Standing leg swing' => [
            'Stand beside a stable wall for balance and swing the leg smoothly within a comfortable range without rounding the lower back.',
            'Acute hamstring or hip-flexor strain, or balance instability without support.',
            $refACSM,
        ],
        'Power Snatch' => [
            'Secure plates with collars, keep bar close to the body, and master technique with light loads before progressing.',
            'Acute shoulder, wrist, or lumbar spine injury; requires solid overhead mobility.',
            $refNSCA,
        ],
        'Deadlift with Bands' => [
            'Secure weight plates with collars and ensure bands are evenly anchored so tension stays symmetrical on both sides.',
            'Acute lumbar disc herniation or acute hamstring strain.',
            $refNSCA,
        ],
        'Barbell forward lunge' => [
            'Use an unloaded barbell or light manageable load, step into a stable track, and keep torso upright.',
            'Acute knee pain, ankle instability, or balance impairment.',
            $refNSCA,
        ],
        'Wide-grip barbell curl' => [
            'Keep elbows tucked softly near ribs and avoid swinging the torso backward during the curl.',
            'Acute wrist, elbow, or biceps tendon pain.',
            $refExRx,
        ],
        'Palms-down wrist curl over bench' => [
            'Rest forearms flat on the bench using light manageable load and move smoothly through pain-free wrist extension.',
            'Acute lateral epicondylitis (tennis elbow) or wrist sprain.',
            $refExRx,
        ],
        'Clean and press' => [
            'Keep spine neutral during the pull, brace core before pressing overhead, and secure plates with collars if using a loaded barbell.',
            'Acute shoulder impingement, wrist instability, or lower-back injury.',
            $refNSCA,
        ],
        'Barbell Bench Press - Medium Grip' => [
            'Secure plates with collars, keep shoulder blades retracted and feet planted, and never attempt maximal loads alone without safeties.',
            'Acute anterior shoulder impingement or rotator cuff injury.',
            $refNSCA,
        ],
        'Close-grip bench press' => [
            'Use shoulder-width grip (not overly narrow) to protect wrists, secure collars, and control the bar to the lower chest.',
            'Acute wrist, elbow, or anterior shoulder pain.',
            $refNSCA,
        ],
        'Neck Press' => [
            'Use conservative weight with strict scapular retraction and stop well above any shoulder pinching sensation.',
            'Rotator cuff impingement or anterior shoulder instability (high-risk angle for sensitive shoulders).',
            $refExRx,
        ],
        'Weighted bench dip' => [
            'Place the weight plate securely on thighs and stop lowering once upper arms reach parallel to protect the front shoulder.',
            'Anterior shoulder impingement, rotator cuff injury, or wrist extension pain.',
            $refExRx,
        ],
        'Concentration curl' => [
            'Brace the working upper arm steadily against the inner thigh and curl smoothly without shrugging the shoulder.',
            'Acute biceps tendinopathy or elbow joint pain.',
            $refExRx,
        ],
        'Biceps curl to shoulder press' => [
            'Keep core braced, curl dumbbells smoothly without swinging, then press straight overhead without arching the lower back.',
            'Acute shoulder impingement, rotator cuff pain, or elbow tendinopathy.',
            $refACE,
        ],
        'Dumbbell front raise to lateral raise' => [
            'Use light controllable dumbbells, maintain a slight elbow bend, and stop at shoulder height without shrugging.',
            'Acute shoulder impingement or supraspinatus tendinopathy.',
            $refACE,
        ],
        'Zottman Curl' => [
            'Keep elbows pinned at your sides, rotate forearms smoothly at the top, and lower slowly under control.',
            'Acute forearm/elbow tendinopathy or wrist pain.',
            $refExRx,
        ],
        'Decline Dumbbell Flyes' => [
            'Maintain a slight bend in elbows, control dumbbells on the decline bench, and stop at chest level to avoid shoulder overstretch.',
            'Anterior shoulder instability, pectoral strain, or uncontrolled hypertension.',
            $refExRx,
        ],
        'Flexor incline dumbbell hammer curl' => [
            'Keep shoulders back against the incline bench and wrists neutral while curling with smooth control.',
            'Acute elbow tendinopathy or biceps tendon irritation.',
            $refExRx,
        ],
        'Incline dumbbell bench press' => [
            'Set bench to a moderate 30-45 degree incline, plant feet firmly, and lower dumbbells smoothly to upper chest level.',
            'Acute anterior shoulder impingement or rotator cuff injury.',
            $refNSCA,
        ],
        'Incline Hammer Curls' => [
            'Keep upper arms steady against gravity on the incline bench and avoid swinging dumbbells forward.',
            'Acute biceps tendinopathy or elbow joint pain.',
            $refExRx,
        ],
        'Kettlebell Pistol Squat' => [
            'Master assisted bodyweight single-leg squats first and keep the working knee tracking steadily over the toes.',
            'Acute knee, ankle, or hip joint pain, or limited ankle mobility/balance.',
            $refNSCA,
        ],
        'Alternating Front/Behind-Neck Pull-Up' => [
            'Verify pull-up bar stability, move with strict control, and avoid forcing the head forward on behind-neck reps.',
            'Limited shoulder external rotation, cervical spine pain, or shoulder impingement.',
            $refExRx,
        ],
        'Upside-down pull-up' => [
            'Use only a securely anchored pull-up bar with high grip and core control; avoid sudden dropping.',
            'Uncontrolled hypertension (inverted posture), shoulder instability, or insufficient pull-up strength.',
            $refExRx,
        ],
        'Wide-Grip Rear Pull-Up' => [
            'Ensure bar stability and avoid excessive neck flexion or shoulder shrugging during the pull.',
            'Shoulder impingement, limited overhead mobility, or cervical strain.',
            $refExRx,
        ],
        'Dumbbell farmer\'s walk' => [
            'Pick up dumbbells with a flat back, stand tall with shoulders packed down, and walk smoothly on a clear floor path.',
            'Acute lower-back pain, grip/wrist injury, or cluttered walking space.',
            $refNSCA,
        ],
    ];

    $metaStmt = $pdo->prepare(
        "UPDATE exercises
         SET safety_notes = COALESCE(safety_notes, ?),
             contraindications = COALESCE(contraindications, ?),
             reference_source = COALESCE(reference_source, ?)
         WHERE gym_id = 0
           AND LOWER(TRIM(name)) = LOWER(?)
           AND (safety_notes IS NULL OR contraindications IS NULL OR reference_source IS NULL)"
    );
    foreach ($existingMetaBackfill as $exName => [$safety, $contra, $ref]) {
        $metaStmt->execute([$safety, $contra, $ref, $exName]);
        $stats['metadata_backfilled'] += $metaStmt->rowCount();
    }

    // 6. Upgrade overly brief (<55 char) legacy descriptions into clear beginner-friendly execution cues
    $detailedDescriptions = [
        'Wall Sit' => 'Lean your back flat against a stable, unobstructed indoor wall, walk feet forward shoulder-width apart, and slide down until knees bend up to 90 degrees while holding steadily.',
        'Jump rope' => 'Hold jump rope handles lightly at hip height, turn the rope smoothly from your wrists, and jump 1-2 inches off the floor landing softly on the balls of your feet.',
        'Stationary bike' => 'Adjust saddle height for a slight knee bend at the bottom of the pedal stroke, sit tall with light grip on handlebars, and pedal at a steady controlled cadence.',
        'Treadmill intervals' => 'After a gentle 3-5 minute walk warm-up, alternate brisk effort intervals with comfortable recovery walking on the treadmill with the safety clip attached.',
        'Dead bug' => 'Lie on your back with arms pointed toward the ceiling and knees bent 90 degrees above hips; brace abs flat into the floor while slowly extending opposite arm and leg, then alternate.',
        'Elbow plank' => 'Rest on forearms with elbows directly beneath shoulders and toes planted; brace abs and glutes to hold a straight line from head to heels while breathing steadily.',
        'Plank' => 'Support your body on straight arms (hands under shoulders) and toes, bracing your core and glutes to hold a flat line from head to heels without sagging hips.',
        'Russian twists' => 'Sit with knees bent and heels lightly grounded, lean torso back slightly with a long spine, and rotate smoothly side-to-side through the ribcage under control.',
        'Hanging leg raise' => 'Hang from a sturdy pull-up bar with shoulders engaged, brace your core, and lift legs smoothly upward without swinging before lowering slowly.',
        'Side Wrist Pull' => 'Stand tall with feet hip-width apart, raise both arms overhead, gently hold one wrist with the opposite hand, and lean smoothly to the side to stretch torso and lats.',
        'Standing leg swing' => 'Stand beside a stable wall for balance, keep torso upright, and swing one straight leg smoothly forward and back to dynamically warm up hamstrings and hip flexors.',
        'Barbell Curl' => 'Stand tall holding an unloaded barbell with an underhand shoulder-width grip, keep elbows tucked near your ribs, curl smoothly toward shoulders, and lower under control.',
        'Overhead press' => 'Hold weights at shoulder height with core braced and ribs stacked over hips; press straight overhead until elbows are nearly locked, then lower smoothly to shoulders.',
        'Bicep curls' => 'Stand tall holding dumbbells at your sides with palms forward, keep elbows pinned near your ribs, curl weights toward shoulders without swinging, and lower slowly.',
        'Dumbbell lunges' => 'Hold dumbbells at your sides, step forward into a lunge until both knees approach 90 degrees with torso tall, then drive through the front foot back to standing.',
        'Lateral raise' => 'Stand tall holding light dumbbells at your sides with slightly bent elbows; raise arms out to the sides to shoulder height smoothly, pause briefly, and lower with control.',
        'Barbell row' => 'Hinge forward at the hips with a flat back holding a loaded barbell with collars; pull the bar toward your lower ribs squeezing shoulder blades together, then lower smoothly.',
        'Deadlift' => 'Stand with mid-foot under a plate-loaded barbell, hinge hips back with a flat spine to grip the bar, brace core, and drive through the floor to stand tall.',
        'Bench press' => 'Lie on a weight bench with feet planted and shoulder blades retracted, lower the loaded barbell smoothly to mid-chest, and press upward with controlled tempo.',
        'Leg-Up Hamstring Stretch' => 'Lie on your back with one leg resting comfortably on the floor and raise the opposite leg toward the ceiling, supporting behind the thigh to feel a gentle hamstring stretch.',
    ];
    $descUpd = $pdo->prepare(
        "UPDATE exercises SET description = ? WHERE gym_id = 0 AND LOWER(TRIM(name)) = LOWER(?) AND (description IS NULL OR CHAR_LENGTH(TRIM(description)) < 55 OR LOWER(TRIM(name)) = 'wall sit')"
    );
    foreach ($detailedDescriptions as $exName => $betterDesc) {
        $descUpd->execute([$betterDesc, $exName]);
    }

    // 7. Backfill explicit movement_pattern / workout_phase for audited specialized exercises
    //    that would otherwise fall into generic 'isolation', and flag technical Olympic / KB moves
    //    as requiring equipment familiarization (only when NULL / 0 so admin overrides are preserved).
    $explicitClassBackfill = [
        'Mat Side-Lying Clamshells' => ['hip_dominant', 'Main Workout', 0],
        'Dumbbell farmer\'s walk'   => ['core', 'Main Workout', 0],
        'Weight Plate Halo'         => ['core', 'Main Workout', 0],
        'Kettlebell Turkish Get-Up' => ['core', 'Main Workout', 1],
        'Power Snatch'              => ['hip_dominant', 'Main Workout', 1],
        'Clean and press'           => ['upper_push', 'Main Workout', 1],
        'Axle Clean And Press'      => ['upper_push', 'Main Workout', 1],
    ];
    $classBackfillStmt = $pdo->prepare(
        "UPDATE exercises
         SET movement_pattern = COALESCE(movement_pattern, ?),
             workout_phase = COALESCE(workout_phase, ?),
             requires_equipment_familiarization = GREATEST(requires_equipment_familiarization, ?)
         WHERE gym_id = 0 AND LOWER(TRIM(name)) = LOWER(?)"
    );
    foreach ($explicitClassBackfill as $exName => [$pat, $ph, $reqFam]) {
        $classBackfillStmt->execute([$pat, $ph, $reqFam, $exName]);
    }

    return $stats;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $res = migrate_home_equipment_system(db());
    echo "Home Equipment Migration Complete:\n";
    echo json_encode($res, JSON_PRETTY_PRINT) . "\n";
}
