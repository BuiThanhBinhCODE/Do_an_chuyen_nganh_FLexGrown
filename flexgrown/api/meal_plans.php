<?php
/**
 * FlexGrown – Structured Coach Meal Plans & AI Meal Verification (>= 80%) API (Giai đoạn 2)
 * - GET  /meal_plans.php?date=YYYY-MM-DD  : Danh sách thực đơn Việt Nam của Coach (có cấu trúc + ảnh từng món) + Thực đơn đang áp dụng + Trạng thái xác thực AI theo bữa
 * - POST /meal_plans.php?action=enroll    : Áp dụng 1 thực đơn Coach
 * - POST /meal_plans.php?action=unenroll  : Ngừng áp dụng thực đơn hiện tại
 * - POST /meal_plans.php?action=verify_meal : Chụp/Tải ảnh bữa ăn thực tế -> AI Vision đối chiếu -> Đạt >= 80% tự đánh dấu AI Verified & cộng thẳng vào Nhật ký Tracking!
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/ai_helpers.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = trim((string)($_GET['action'] ?? 'list'));
fg_verify_csrf_origin();

$pdo = fg_db();
fg_ensure_account_schema($pdo);
$user = fg_require_auth($pdo);
$uid = $user['id'];

const FG_MEAL_SLOT_LABELS = [
    'Sang' => 'Bữa Sáng',
    'Trua' => 'Bữa Trưa',
    'Toi'  => 'Bữa Tối',
    'Phu'  => 'Bữa Phụ',
];

function fg_valid_meal_date(mixed $d): string {
    return (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) ? $d : date('Y-m-d');
}

/**
 * Hydrate a meal plan's Chi_Tiet_Json with structured per-slot items, real food images, and slot/day macro totals.
 */
function fg_hydrate_meal_plan(array $row, array $foodLookup): array {
    $details = json_decode((string)($row['detailsJson'] ?? ''), true);
    if (!is_array($details)) $details = [];

    $slots = ['Sang', 'Trua', 'Phu', 'Toi'];
    $structured = ['Sang' => [], 'Trua' => [], 'Phu' => [], 'Toi' => []];
    $slotSummaries = [];
    $totKcal = 0.0;
    $totP = 0.0;
    $totC = 0.0;
    $totF = 0.0;

    foreach ($slots as $slot) {
        $rawItems = (isset($details['items'][$slot]) && is_array($details['items'][$slot])) ? $details['items'][$slot] : [];
        $sKcal = 0.0;
        $sP = 0.0;
        $sC = 0.0;
        $sF = 0.0;

        foreach ($rawItems as $it) {
            $fid = (int)($it['foodId'] ?? 0);
            $fDb = $fid > 0 && isset($foodLookup[$fid]) ? $foodLookup[$fid] : null;
            $servings = max(0.25, (float)($it['servings'] ?? 1));
            $name = trim((string)($it['name'] ?? ($fDb['name'] ?? 'Món ăn')));
            $unit = trim((string)($it['unit'] ?? ($fDb['unit'] ?? '1 phần')));
            $kcal = isset($it['calories']) ? (float)$it['calories'] : ($fDb ? round((float)$fDb['calories'] * $servings, 1) : 0.0);
            $pro  = isset($it['protein'])  ? (float)$it['protein']  : ($fDb ? round((float)$fDb['protein'] * $servings, 1) : 0.0);
            $carb = isset($it['carb'])     ? (float)$it['carb']     : ($fDb ? round((float)$fDb['carb'] * $servings, 1) : 0.0);
            $fat  = isset($it['fat'])      ? (float)$it['fat']      : ($fDb ? round((float)$fDb['fat'] * $servings, 1) : 0.0);
            $img  = trim((string)($it['imageUrl'] ?? ($fDb['imageUrl'] ?? '')));
            if ($img === '') $img = '../assets/images/foods/default_food.png';

            $structured[$slot][] = [
                'foodId' => $fid ?: null,
                'name' => $name,
                'unit' => $unit,
                'servings' => $servings,
                'calories' => round($kcal, 1),
                'protein' => round($pro, 1),
                'carb' => round($carb, 1),
                'fat' => round($fat, 1),
                'imageUrl' => $img,
            ];
            $sKcal += $kcal;
            $sP += $pro;
            $sC += $carb;
            $sF += $fat;
        }

        // Legacy fallback if a plan only had text for a slot
        $legacyText = trim((string)($details[$slot] ?? ''));
        if (empty($structured[$slot]) && $legacyText !== '') {
            $estSlotKcal = round(((int)$row['estimatedCalories']) / 3.5);
            $structured[$slot][] = [
                'foodId' => null,
                'name' => $legacyText,
                'unit' => '1 bữa chuẩn',
                'servings' => 1,
                'calories' => $estSlotKcal,
                'protein' => round(($estSlotKcal * 0.28) / 4, 1),
                'carb' => round(($estSlotKcal * 0.47) / 4, 1),
                'fat' => round(($estSlotKcal * 0.25) / 9, 1),
                'imageUrl' => '../assets/images/foods/default_food.png',
            ];
            $sKcal = $estSlotKcal;
            $sP = round(($estSlotKcal * 0.28) / 4, 1);
            $sC = round(($estSlotKcal * 0.47) / 4, 1);
            $sF = round(($estSlotKcal * 0.25) / 9, 1);
        }

        $slotSummaries[$slot] = [
            'label' => FG_MEAL_SLOT_LABELS[$slot],
            'text' => $legacyText ?: implode(' + ', array_map(static fn($x) => $x['name'], $structured[$slot])),
            'items' => $structured[$slot],
            'calories' => (int)round($sKcal),
            'protein' => round($sP, 1),
            'carb' => round($sC, 1),
            'fat' => round($sF, 1),
        ];
        $totKcal += $sKcal;
        $totP += $sP;
        $totC += $sC;
        $totF += $sF;
    }

    $macros = $details['macros'] ?? [
        'calories' => (int)round($totKcal ?: (float)$row['estimatedCalories']),
        'protein' => round($totP, 1),
        'carb' => round($totC, 1),
        'fat' => round($totF, 1),
    ];

    return [
        'id' => (int)$row['id'],
        'name' => (string)$row['name'],
        'goalType' => (string)$row['goalType'],
        'estimatedCalories' => (int)($macros['calories'] ?? $row['estimatedCalories']),
        'macros' => [
            'calories' => (int)round((float)($macros['calories'] ?? $row['estimatedCalories'])),
            'protein' => round((float)($macros['protein'] ?? $totP), 1),
            'carb' => round((float)($macros['carb'] ?? $totC), 1),
            'fat' => round((float)($macros['fat'] ?? $totF), 1),
        ],
        'description' => (string)($row['description'] ?? ''),
        'coachNote' => (string)($details['GhiChu'] ?? ''),
        'enrollCount' => (int)($row['enrollCount'] ?? 0),
        'coachId' => (int)$row['coachId'],
        'coachName' => (string)$row['coachName'],
        'coachAvatar' => $row['coachAvatar'] ?: null,
        'coachReputation' => (int)($row['coachReputation'] ?? 90),
        'slots' => $slotSummaries,
    ];
}

function fg_load_food_lookup(PDO $pdo): array {
    $rows = $pdo->query(
        'SELECT Ma_Thuc_Pham AS id, Ten_Thuc_Pham AS name, Don_Vi_Tinh AS unit,
                Calo AS calories, Protein_G AS protein, Carb_G AS carb, Fat_G AS fat,
                Url_Hinh_Anh AS imageUrl
         FROM Thuc_Pham'
    )->fetchAll();
    $map = [];
    foreach ($rows as $r) {
        $map[(int)$r['id']] = $r;
    }
    return $map;
}

// ==================== GET: LIST STRUCTURED COACH MEAL PLANS + ACTIVE ENROLLMENT + TODAY VERIFICATIONS ====================
if ($method === 'GET') {
    $date = fg_valid_meal_date($_GET['date'] ?? null);
    $foodLookup = fg_load_food_lookup($pdo);

    $rawPlans = $pdo->query(
        'SELECT td.Ma_Thuc_Don AS id, td.Ma_Coach AS coachId, td.Ten_Thuc_Don AS name,
                td.Muc_Tieu AS goalType, td.Tong_Calo_Du_Kien AS estimatedCalories,
                td.Mo_Ta AS description, td.Chi_Tiet_Json AS detailsJson,
                td.So_Luot_Ap_Dung AS enrollCount,
                u.Ho_Ten AS coachName, u.Avatar_Url AS coachAvatar, u.Diem_Uy_Tin AS coachReputation
         FROM Thuc_Don_Goi_Y td
         JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = td.Ma_Coach
         WHERE td.Trang_Thai = 1
         ORDER BY td.So_Luot_Ap_Dung DESC, td.Ma_Thuc_Don DESC
         LIMIT 20'
    )->fetchAll();

    $plans = array_map(static fn($r) => fg_hydrate_meal_plan($r, $foodLookup), $rawPlans);

    $enStmt = $pdo->prepare(
        'SELECT id, meal_plan_id AS mealPlanId, DATE_FORMAT(started_at, "%Y-%m-%d %H:%i") AS startedAt
         FROM user_meal_plan_enrollments
         WHERE user_id = ? AND is_active = 1
         ORDER BY id DESC LIMIT 1'
    );
    $enStmt->execute([$uid]);
    $enrollment = $enStmt->fetch() ?: null;
    $activePlanId = $enrollment ? (int)$enrollment['mealPlanId'] : null;

    $verificationsBySlot = [];
    if ($activePlanId) {
        $vStmt = $pdo->prepare(
            'SELECT id, meal_slot AS mealSlot, image_url AS imageUrl, ai_match_percent AS matchPercent,
                    ai_feedback AS feedback, is_verified AS isVerified, meal_detail_id AS mealDetailId,
                    DATE_FORMAT(created_at, "%H:%i") AS verifiedTime
             FROM meal_verifications
             WHERE user_id = ? AND meal_plan_id = ? AND meal_date = ?
             ORDER BY is_verified DESC, id DESC'
        );
        $vStmt->execute([$uid, $activePlanId, $date]);
        foreach ($vStmt->fetchAll() as $v) {
            $slot = (string)$v['mealSlot'];
            // Prefer verified record if exists, else latest attempt
            if (!isset($verificationsBySlot[$slot])) {
                $verificationsBySlot[$slot] = [
                    'id' => (int)$v['id'],
                    'mealSlot' => $slot,
                    'imageUrl' => $v['imageUrl'],
                    'matchPercent' => (int)$v['matchPercent'],
                    'feedback' => (string)($v['feedback'] ?? ''),
                    'isVerified' => (int)$v['isVerified'] === 1,
                    'mealDetailId' => $v['mealDetailId'] !== null ? (int)$v['mealDetailId'] : null,
                    'verifiedTime' => $v['verifiedTime'],
                ];
            }
        }
    }

    json_ok([
        'date' => $date,
        'plans' => $plans,
        'activeEnrollment' => $enrollment ? [
            'id' => (int)$enrollment['id'],
            'mealPlanId' => $activePlanId,
            'startedAt' => $enrollment['startedAt'],
        ] : null,
        'verificationsBySlot' => $verificationsBySlot,
    ]);
}

// ==================== POST: ENROLL / UNENROLL / VERIFY MEAL WITH AI VISION (>= 80%) ====================
if ($method === 'POST' && $action === 'enroll') {
    $body = read_json_body();
    $planId = (int)($body['mealPlanId'] ?? 0);
    if ($planId <= 0) json_error('Thiếu mã thực đơn cần áp dụng.', 422);

    $pStmt = $pdo->prepare('SELECT Ma_Thuc_Don, Ten_Thuc_Don FROM Thuc_Don_Goi_Y WHERE Ma_Thuc_Don = ? AND Trang_Thai = 1 LIMIT 1');
    $pStmt->execute([$planId]);
    $plan = $pStmt->fetch();
    if (!$plan) json_error('Thực đơn này không tồn tại hoặc đã ngừng áp dụng.', 404);

    // Check if user already enrolled in this exact plan previously (so count stays realistic)
    $prevStmt = $pdo->prepare('SELECT id, is_active FROM user_meal_plan_enrollments WHERE user_id = ? AND meal_plan_id = ? LIMIT 1');
    $prevStmt->execute([$uid, $planId]);
    $prev = $prevStmt->fetch();

    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE user_meal_plan_enrollments SET is_active = 0 WHERE user_id = ?')->execute([$uid]);
        if ($prev) {
            $pdo->prepare('UPDATE user_meal_plan_enrollments SET is_active = 1, started_at = NOW() WHERE id = ?')->execute([(int)$prev['id']]);
        } else {
            $pdo->prepare('INSERT INTO user_meal_plan_enrollments (user_id, meal_plan_id, is_active) VALUES (?, ?, 1)')->execute([$uid, $planId]);
            $pdo->prepare('UPDATE Thuc_Don_Goi_Y SET So_Luot_Ap_Dung = So_Luot_Ap_Dung + 1 WHERE Ma_Thuc_Don = ?')->execute([$planId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        json_error('Lỗi áp dụng thực đơn: ' . $e->getMessage(), 500);
    }

    fg_log_activity($pdo, $user, 'tracking', 'enroll_meal_plan', "Áp dụng thực đơn Coach: {$plan['Ten_Thuc_Don']}");
    json_ok(['mealPlanId' => $planId, 'message' => "Đã áp dụng thực đơn \"{$plan['Ten_Thuc_Don']}\"! Chụp ảnh từng bữa (đạt ≥80%) để AI xác thực & cộng Calo tự động nhé."]);
}

if ($method === 'POST' && $action === 'unenroll') {
    $pdo->prepare('UPDATE user_meal_plan_enrollments SET is_active = 0 WHERE user_id = ?')->execute([$uid]);
    json_ok(['message' => 'Đã ngừng áp dụng thực đơn hiện tại.']);
}

if ($method === 'POST' && $action === 'verify_meal') {
    // Rate limit AI verification calls (max 10/min)
    $now = time();
    $vHits = array_values(array_filter($_SESSION['fg_ai_verify_hits'] ?? [], static fn($t) => ($now - (int)$t) < 60));
    if (count($vHits) >= 10) {
        json_error('Bạn xác thực ảnh quá nhanh (tối đa 10 lượt/phút). Đợi 1 phút rồi thử lại nhé.', 429);
    }
    $vHits[] = $now;
    $_SESSION['fg_ai_verify_hits'] = $vHits;

    $img = fg_extract_uploaded_image_input();
    $body = $img['body'];
    $planId = (int)($body['mealPlanId'] ?? 0);
    $mealSlot = (string)($body['mealSlot'] ?? '');
    $date = fg_valid_meal_date($body['date'] ?? null);

    if ($planId <= 0 || !isset(FG_MEAL_SLOT_LABELS[$mealSlot])) {
        json_error('Thiếu mã thực đơn hoặc buổi ăn (Sáng/Trưa/Tối/Phụ) cần xác thực.', 422);
    }

    $pStmt = $pdo->prepare(
        'SELECT td.Ma_Thuc_Don AS id, td.Ma_Coach AS coachId, td.Ten_Thuc_Don AS name,
                td.Muc_Tieu AS goalType, td.Tong_Calo_Du_Kien AS estimatedCalories,
                td.Mo_Ta AS description, td.Chi_Tiet_Json AS detailsJson,
                td.So_Luot_Ap_Dung AS enrollCount,
                u.Ho_Ten AS coachName, u.Avatar_Url AS coachAvatar, u.Diem_Uy_Tin AS coachReputation
         FROM Thuc_Don_Goi_Y td
         JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = td.Ma_Coach
         WHERE td.Ma_Thuc_Don = ? AND td.Trang_Thai = 1 LIMIT 1'
    );
    $pStmt->execute([$planId]);
    $planRow = $pStmt->fetch();
    if (!$planRow) json_error('Không tìm thấy thực đơn Coach.', 404);

    $hydrated = fg_hydrate_meal_plan($planRow, fg_load_food_lookup($pdo));
    $slotInfo = $hydrated['slots'][$mealSlot];
    if (empty($slotInfo['items'])) {
        json_error('Bữa này chưa có món ăn trong thực đơn của Coach.', 422);
    }

    // Build target meal description for Gemini Vision comparison
    $targetDishLines = [];
    foreach ($slotInfo['items'] as $it) {
        $qtyLbl = ($it['servings'] == 1.0) ? $it['unit'] : ($it['servings'] . ' × ' . $it['unit']);
        $targetDishLines[] = "- {$it['name']} ({$qtyLbl}, ~{$it['calories']} kcal, P {$it['protein']}g / C {$it['carb']}g / F {$it['fat']}g)";
    }
    $targetSummary = implode("\n", $targetDishLines);
    $slotLabel = FG_MEAL_SLOT_LABELS[$mealSlot];

    // Save compressed real photo into assets/uploads/verifications/
    $savedUrl = fg_save_compressed_upload_image($img['bytes'], 'verifications', "ver_{$uid}_{$mealSlot}", 960);

    $prompt = "Bạn là chuyên gia thẩm định bữa ăn dinh dưỡng FlexGrown.\n"
        . "Người dùng đang theo thực đơn Coach \"{$hydrated['name']}\" — {$slotLabel}.\n"
        . "CÁC MÓN ĂN MỤC TIÊU CỦA BỮA NÀY:\n{$targetSummary}\n"
        . "Tổng mục tiêu bữa này: ~{$slotInfo['calories']} kcal (Protein {$slotInfo['protein']}g, Carb {$slotInfo['carb']}g, Fat {$slotInfo['fat']}g).\n\n"
        . "NHIỆM VỤ: So sánh bức ảnh bữa ăn thực tế người dùng chụp với bữa ăn mục tiêu ở trên theo tiêu chí khoa học (đúng món hoặc nhóm thực phẩm tương đương về Đạm / Tinh bột / Rau xanh & khẩu phần hợp lý).\n"
        . "Quy tắc chấm điểm matchPercent (0–100):\n"
        . "- 85–100: Đúng hầu hết món ăn mục tiêu, đủ nhóm chất & khẩu phần hợp lý.\n"
        . "- 80–84: Trùng khớp rất tốt (có thể đổi loại rau/cách chế biến nhẹ nhưng vẫn đủ đạm, tinh bột, rau đúng mục tiêu).\n"
        . "- 50–79: Thiếu nhóm chất quan trọng (VD thiếu đạm hoặc thiếu rau) hoặc món khác khá nhiều/nhiều dầu mỡ hơn mục tiêu.\n"
        . "- 0–49: Món ăn hoàn toàn khác mục tiêu, đồ ăn vặt/đồ uống có đường không đúng kế hoạch, hoặc không phải bữa ăn.\n\n"
        . "YÊU CẦU BẮT BUỘC: Chỉ trả về DUY NHẤT 1 đối tượng JSON hợp lệ (KHÔNG markdown):\n"
        . "{\n"
        . "  \"isFood\": true,\n"
        . "  \"matchPercent\": 88,\n"
        . "  \"detectedDishName\": \"Tên ngắn gọn bữa ăn thực tế nhìn thấy trong ảnh\",\n"
        . "  \"detectedItems\": [\"Ức gà áp chảo\", \"Cơm gạo lứt\", \"Bông cải xanh luộc\"],\n"
        . "  \"groupsStatus\": {\"protein\": \"đủ | thiếu | không áp dụng\", \"carb\": \"đủ | thiếu | không áp dụng\", \"veggies\": \"đủ | thiếu | không áp dụng\"},\n"
        . "  \"missingOrExcess\": \"Nêu ngắn gọn món/nhóm chất còn thiếu hoặc vượt mức (nếu đạt tốt thì ghi: Đầy đủ nhóm chất theo kế hoạch)\",\n"
        . "  \"feedback\": \"Nhận xét ngắn gọn 1–2 câu bằng tiếng Việt rõ ràng, khách quan\",\n"
        . "  \"estimatedCalories\": 520,\n"
        . "  \"estimatedProtein\": 36,\n"
        . "  \"estimatedCarb\": 54,\n"
        . "  \"estimatedFat\": 14\n"
        . "}";

    $ai = fg_call_gemini_json([
        ['text' => $prompt],
        [
            'inlineData' => [
                'mimeType' => $img['mime'],
                'data' => $img['base64'],
            ],
        ],
    ], 0.2, 950);

    $p = $ai['parsed'];
    $isFood = !isset($p['isFood']) || $p['isFood'] !== false;
    $matchPercent = $isFood ? max(0, min(100, (int)round((float)($p['matchPercent'] ?? 0)))) : 0;
    $isVerified = ($isFood && $matchPercent >= 80);

    $detectedDish = mb_substr(trim((string)($p['detectedDishName'] ?? ($slotInfo['text'] ?: $slotLabel))), 0, 160);
    $detectedItems = is_array($p['detectedItems'] ?? null) ? $p['detectedItems'] : [];
    $groupsStatus = is_array($p['groupsStatus'] ?? null) ? $p['groupsStatus'] : ['protein' => 'không rõ', 'carb' => 'không rõ', 'veggies' => 'không rõ'];
    $missingOrExcess = trim((string)($p['missingOrExcess'] ?? ''));
    $feedback = trim((string)($p['feedback'] ?? ($isVerified ? 'Bữa ăn đạt chuẩn thực đơn Coach!' : 'Bữa ăn chưa khớp ≥ 80% với thực đơn mục tiêu.')));
    $estKcal = max(0.0, round((float)($p['estimatedCalories'] ?? $slotInfo['calories']), 1));
    $estPro  = max(0.0, round((float)($p['estimatedProtein'] ?? $slotInfo['protein']), 1));
    $estCarb = max(0.0, round((float)($p['estimatedCarb'] ?? $slotInfo['carb']), 1));
    $estFat  = max(0.0, round((float)($p['estimatedFat'] ?? $slotInfo['fat']), 1));

    $mealDetailId = null;
    $alreadyLogged = false;
    $summary = null;

    if ($isVerified) {
        // Prevent duplicate auto-logging if user already verified this exact slot today
        $dupStmt = $pdo->prepare(
            'SELECT meal_detail_id FROM meal_verifications
             WHERE user_id = ? AND meal_plan_id = ? AND meal_date = ? AND meal_slot = ? AND is_verified = 1 AND meal_detail_id IS NOT NULL
             LIMIT 1'
        );
        $dupStmt->execute([$uid, $planId, $date, $mealSlot]);
        $existingDetailId = $dupStmt->fetchColumn();

        if ($existingDetailId) {
            $mealDetailId = (int)$existingDetailId;
            $alreadyLogged = true;
        } else {
            // Auto-add verified Coach meal directly to Single Source of Truth Daily Tracking!
            $pdo->prepare(
                'INSERT INTO Nhat_Ky_An_Uong (Ma_Nguoi_Dung, Ngay_An, Loai_Bua, Tong_Calo_Bua)
                 VALUES (?, ?, ?, 0)
                 ON DUPLICATE KEY UPDATE Ma_Nhat_Ky_An = LAST_INSERT_ID(Ma_Nhat_Ky_An)'
            )->execute([$uid, $date, $mealSlot]);
            $mealLogId = (int)$pdo->lastInsertId();

            $firstFoodId = !empty($slotInfo['items'][0]['foodId']) ? (int)$slotInfo['items'][0]['foodId'] : null;
            $logTitle = mb_substr("{$slotLabel} ({$hydrated['name']}): {$slotInfo['text']}", 0, 175);

            $pdo->prepare(
                'INSERT INTO Chi_Tiet_Bua_An
                 (Ma_Nhat_Ky_An, Ma_Thuc_Pham, Ten_Mon_Ghi_Nhan, Don_Vi_Hien_Thi, So_Luong, Khoi_Luong_Gram,
                  Calo_Quy_Doi, Protein_G, Carb_G, Fat_G, Nguon_Ghi, Url_Anh_Mon, Ma_Thuc_Don_Ap_Dung)
                 VALUES (?, ?, ?, ?, 1, NULL, ?, ?, ?, ?, "coach_verified", ?, ?)'
            )->execute([
                $mealLogId,
                $firstFoodId,
                $logTitle,
                "AI Verified {$matchPercent}%",
                $slotInfo['calories'],
                $slotInfo['protein'],
                $slotInfo['carb'],
                $slotInfo['fat'],
                $savedUrl,
                $planId,
            ]);
            $mealDetailId = (int)$pdo->lastInsertId();
            $summary = fg_recalc_daily_summary($pdo, $uid, $date);
        }
    }

    // Persist verification audit record
    $pdo->prepare(
        'INSERT INTO meal_verifications
         (user_id, meal_plan_id, meal_date, meal_slot, image_url, target_summary, ai_match_percent, ai_feedback, is_verified, meal_detail_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $uid,
        $planId,
        $date,
        $mealSlot,
        $savedUrl,
        $targetSummary,
        $matchPercent,
        $feedback . ($missingOrExcess !== '' ? " | {$missingOrExcess}" : ''),
        $isVerified ? 1 : 0,
        $mealDetailId,
    ]);

    fg_log_activity(
        $pdo,
        $user,
        'ai',
        'ai_verify_coach_meal',
        $isVerified
            ? "Xác thực AI thành công {$slotLabel} ({$matchPercent}%) theo thực đơn \"{$hydrated['name']}\" — tự động cộng {$slotInfo['calories']} kcal"
            : "Xác thực AI {$slotLabel} đạt {$matchPercent}% (<80%) theo thực đơn \"{$hydrated['name']}\""
    );

    json_ok([
        'verification' => [
            'isFood' => $isFood,
            'isVerified' => $isVerified,
            'alreadyLogged' => $alreadyLogged,
            'matchPercent' => $matchPercent,
            'threshold' => 80,
            'mealSlot' => $mealSlot,
            'slotLabel' => $slotLabel,
            'savedImageUrl' => $savedUrl,
            'detectedDishName' => $detectedDish,
            'detectedItems' => $detectedItems,
            'groupsStatus' => $groupsStatus,
            'missingOrExcess' => $missingOrExcess,
            'feedback' => $feedback,
            'planMealMacros' => [
                'calories' => $slotInfo['calories'],
                'protein' => $slotInfo['protein'],
                'carb' => $slotInfo['carb'],
                'fat' => $slotInfo['fat'],
            ],
            'estimatedOffPlan' => [
                'name' => $detectedDish,
                'calories' => $estKcal,
                'protein' => $estPro,
                'carb' => $estCarb,
                'fat' => $estFat,
            ],
            'mealDetailId' => $mealDetailId,
        ],
        'summary' => $summary,
        'model' => $ai['model'],
        'message' => $isVerified
            ? ($alreadyLogged
                ? "Đạt {$matchPercent}% (AI Verified)! Bữa này đã được cộng vào Nhật ký hôm nay trước đó."
                : "Xuất sắc! Đạt {$matchPercent}% (≥80%) — Đã đánh dấu Hoàn thành (AI Verified) & tự động cộng {$slotInfo['calories']} kcal vào Nhật ký hôm nay!")
            : "Mức trùng khớp đạt {$matchPercent}% (cần ≥80%). Bạn có thể chụp lại ảnh khác hoặc ghi nhận thành bữa ăn ngoài kế hoạch.",
    ]);
}

json_error('Hành động thực đơn Coach không hợp lệ.', 400);
