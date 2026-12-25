<?php
/**
 * FlexGrown – AI Food Vision Analyzer & AI Missing-Food Generator (Giai đoạn 2)
 * 1) POST /ai_food_vision.php?action=estimate_text : Phân tích tên món ăn chưa có trong DB -> trả JSON chuẩn để lưu "Món của tôi" (pending_review)
 * 2) POST /ai_food_vision.php : Nhận ảnh Upload / Camera -> lưu ảnh thật nén nhẹ vào assets/uploads/meals/ -> gọi Gemini Vision phân tích Macro
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/ai_helpers.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_error('Chỉ hỗ trợ phương thức POST.', 405);
}
fg_verify_csrf_origin();

$pdo = fg_db();
fg_ensure_account_schema($pdo);
$user = fg_require_auth($pdo);
$action = trim((string)($_GET['action'] ?? 'vision'));

// Per-session rate-limit (max 10 requests / minute)
$now = time();
$vHits = array_values(array_filter($_SESSION['fg_ai_vision_hits'] ?? [], static fn($t) => ($now - (int)$t) < 60));
if (count($vHits) >= 10) {
    json_error('Bạn gọi AI dinh dưỡng quá nhanh (tối đa 10 lượt/phút). Vui lòng đợi 1 phút rồi thử lại nhé.', 429);
}
$vHits[] = $now;
$_SESSION['fg_ai_vision_hits'] = $vHits;

// ==================== ACTION 1: AI TỰ PHÂN TÍCH & TẠO MÓN ĂN THIẾU TRONG DB ====================
if ($action === 'estimate_text') {
    $body = read_json_body();
    $foodName = trim((string)($body['foodName'] ?? ''));
    $hint = trim((string)($body['hint'] ?? ''));
    if (mb_strlen($foodName) < 2 || mb_strlen($foodName) > 140) {
        json_error('Vui lòng nhập tên món ăn cần AI phân tích (2–140 ký tự).', 422);
    }

    $groups = $pdo->query('SELECT Ma_Nhom_TP AS id, Ten_Nhom_TP AS name FROM Nhom_Thuc_Pham ORDER BY Ma_Nhom_TP ASC')->fetchAll();
    $groupGuide = implode('; ', array_map(static fn($g) => "{$g['id']} = {$g['name']}", $groups));

    $prompt = "Bạn là chuyên gia dinh dưỡng Việt Nam. Người dùng tìm món ăn sau nhưng chưa có trong cơ sở dữ liệu:\n"
        . "- Tên món người dùng nhập: \"{$foodName}\"\n"
        . ($hint !== '' ? "- Ghi chú khẩu phần/cách nấu: \"{$hint}\"\n" : '')
        . "- Danh sách mã Nhóm thực phẩm hợp lệ: {$groupGuide}\n\n"
        . "YÊU CẦU BẮT BUỘC: Chỉ trả về DUY NHẤT 1 JSON hợp lệ (KHÔNG markdown, KHÔNG văn bản thừa):\n"
        . "{\n"
        . "  \"isValidFood\": true,\n"
        . "  \"name\": \"Tên món ăn chuẩn hóa bằng tiếng Việt gọn đẹp\",\n"
        . "  \"groupId\": 1,\n"
        . "  \"unit\": \"Khẩu phần phổ biến (VD: 1 tô, 1 đĩa, 1 cái, 100g)\",\n"
        . "  \"standardGrams\": 300,\n"
        . "  \"calories\": 420,\n"
        . "  \"protein\": 24.0,\n"
        . "  \"carb\": 48.0,\n"
        . "  \"fat\": 14.0,\n"
        . "  \"coachNote\": \"Lời khuyên dinh dưỡng ngắn 1 câu bằng tiếng Việt cho người tập gym/giảm mỡ\"\n"
        . "}\n"
        . "Nếu nội dung nhập KHÔNG phải đồ ăn hay thức uống (VD: ký tự rác, đồ vật), đặt \"isValidFood\": false và giải thích trong \"coachNote\".";

    $ai = fg_call_gemini_json([['text' => $prompt]], 0.2, 700);
    $p = $ai['parsed'];

    if (isset($p['isValidFood']) && $p['isValidFood'] === false) {
        json_error((string)($p['coachNote'] ?? 'Tên nhập vào không giống món ăn hoặc thực phẩm. Vui lòng nhập rõ hơn.'), 422);
    }

    $validGroupIds = array_map(static fn($g) => (int)$g['id'], $groups);
    $gid = (int)($p['groupId'] ?? ($validGroupIds[0] ?? 1));
    if (!in_array($gid, $validGroupIds, true)) {
        $gid = $validGroupIds[0] ?? 1;
    }

    $normName = mb_substr(trim((string)($p['name'] ?? $foodName)), 0, 150);
    $unit = mb_substr(trim((string)($p['unit'] ?? '1 phần')), 0, 55);
    $grams = max(10.0, min(3000.0, round((float)($p['standardGrams'] ?? 200), 1)));
    $kcal = max(0.0, min(5000.0, round((float)($p['calories'] ?? 0), 1)));
    $pro = max(0.0, min(500.0, round((float)($p['protein'] ?? 0), 1)));
    $carb = max(0.0, min(800.0, round((float)($p['carb'] ?? 0), 1)));
    $fat = max(0.0, min(400.0, round((float)($p['fat'] ?? 0), 1)));
    $note = mb_substr(trim((string)($p['coachNote'] ?? 'Ước lượng dinh dưỡng chuẩn bởi AI FlexGrown.')), 0, 240);

    fg_log_activity($pdo, $user, 'ai', 'ai_estimate_food_text', "Nhờ AI phân tích món thiếu DB: {$normName} (~{$kcal} kcal)");

    json_ok([
        'food' => [
            'name' => $normName,
            'groupId' => $gid,
            'unit' => $unit,
            'standardGrams' => $grams,
            'calories' => $kcal,
            'protein' => $pro,
            'carb' => $carb,
            'fat' => $fat,
            'coachNote' => $note,
        ],
        'model' => $ai['model'],
    ]);
}

// ==================== ACTION 1B: AI ƯỚC LƯỢNG DUNG TÍCH LY / BÌNH NƯỚC TỪ ẢNH (GIAI ĐOẠN 4) ====================
if ($action === 'estimate_water') {
    $img = fg_extract_uploaded_image_input();
    $savedWaterUrl = fg_save_compressed_upload_image($img['bytes'], 'water', 'water_' . $user['id'], 960);

    $bevs = $pdo->query('SELECT Ma_Loai_Nuoc AS id, Ten_Loai_Nuoc AS name, So_Calo_Moi_100ml AS kcalPer100ml FROM Loai_Nuoc WHERE Trang_Thai = 1 ORDER BY Ma_Loai_Nuoc ASC')->fetchAll();
    $bevGuide = implode('; ', array_map(static fn($b) => "{$b['id']} = {$b['name']} ({$b['kcalPer100ml']} kcal/100ml)", $bevs));

    $prompt = "Bạn là chuyên gia dinh dưỡng & thể chất FlexGrown. Hãy quan sát ảnh ly/cốc/chai/bình nước này và ước lượng dung tích nước thực tế (ml) + nhận diện loại đồ uống.\n"
        . "Danh sách mã Loại đồ uống trong hệ thống: {$bevGuide}\n\n"
        . "YÊU CẦU BẮT BUỘC: Chỉ trả về DUY NHẤT 1 đối tượng JSON hợp lệ (KHÔNG markdown):\n"
        . "{\n"
        . "  \"isDrink\": true,\n"
        . "  \"drinkName\": \"Tên đồ uống ước lượng bằng tiếng Việt (VD: Bình nước lọc 500ml, Ly trà sữa ít đá)\",\n"
        . "  \"matchedBeverageId\": 1,\n"
        . "  \"estimatedMl\": 350,\n"
        . "  \"containerType\": \"Mô tả ngắn bình/ly (VD: Ly thủy tinh vừa ~350ml, đầy ~80%)\",\n"
        . "  \"feedback\": \"Nhận xét ngắn gọn 1 câu bằng tiếng Việt\"\n"
        . "}\n"
        . "Nếu ảnh KHÔNG phải ly/chai/bình nước hoặc đồ uống, đặt \"isDrink\": false và giải thích trong \"feedback\".";

    $ai = fg_call_gemini_json([
        ['text' => $prompt],
        [
            'inlineData' => [
                'mimeType' => $img['mime'],
                'data' => $img['base64'],
            ],
        ],
    ], 0.2, 650);

    $p = $ai['parsed'];
    if (isset($p['isDrink']) && $p['isDrink'] === false) {
        fg_delete_upload_rel_path($savedWaterUrl);
        json_error((string)($p['feedback'] ?? 'Ảnh tải lên không giống ly/bình nước hoặc đồ uống. Vui lòng chụp rõ hơn.'), 422);
    }

    $validIds = array_map(static fn($b) => (int)$b['id'], $bevs);
    $bevId = (int)($p['matchedBeverageId'] ?? ($validIds[0] ?? 1));
    if (!in_array($bevId, $validIds, true)) $bevId = $validIds[0] ?? 1;

    $estMl = max(50, min(3000, (int)round((float)($p['estimatedMl'] ?? 300))));
    $drinkName = mb_substr(trim((string)($p['drinkName'] ?? 'Nước uống')), 0, 120);
    fg_log_activity($pdo, $user, 'ai', 'ai_water_vision', "Quét ảnh ly/bình nước bằng AI: {$drinkName} (~{$estMl} ml)");

    json_ok([
        'savedImageUrl' => $savedWaterUrl,
        'water' => [
            'drinkName' => $drinkName,
            'matchedBeverageId' => $bevId,
            'estimatedMl' => $estMl,
            'containerType' => trim((string)($p['containerType'] ?? 'Ly / bình nước')),
            'feedback' => trim((string)($p['feedback'] ?? 'AI đã ước lượng dung tích — bạn có thể chỉnh ml trước khi lưu.')),
        ],
        'model' => $ai['model'],
    ]);
}

// ==================== ACTION 2: AI VISION UPLOAD ẢNH / CHỤP CAMERA + LƯU ẢNH THẬT ====================
$img = fg_extract_uploaded_image_input();
$userHint = trim((string)($img['body']['hint'] ?? ''));

// Save compressed real meal image to assets/uploads/meals/ BEFORE calling Vision (deleted if not food)
$savedImageUrl = fg_save_compressed_upload_image($img['bytes'], 'meals', 'meal_' . $user['id'], 960);

$visionPrompt = "Bạn là chuyên gia dinh dưỡng Việt Nam. Hãy quan sát ảnh món ăn này và ước lượng giá trị dinh dưỡng thực tế.\n"
    . ($userHint !== '' ? "Gợi ý thêm từ người dùng: {$userHint}\n" : '')
    . "YÊU CẦU BẮT BUỘC: Chỉ trả về DUY NHẤT 1 đối tượng JSON hợp lệ (KHÔNG markdown, KHÔNG giải thích ngoài JSON) theo cấu trúc sau:\n"
    . "{\n"
    . "  \"isFood\": true,\n"
    . "  \"dishName\": \"Tên món ăn bằng tiếng Việt ngắn gọn, rõ ràng (VD: Cơm tấm sườn trứng ốp la)\",\n"
    . "  \"servingLabel\": \"Khẩu phần ước lượng (VD: 1 đĩa vừa ~420g)\",\n"
    . "  \"estimatedGrams\": 420,\n"
    . "  \"calories\": 610,\n"
    . "  \"protein\": 31.5,\n"
    . "  \"carb\": 72.0,\n"
    . "  \"fat\": 20.5,\n"
    . "  \"confidence\": \"cao | trung bình | thấp\",\n"
    . "  \"components\": [\"Cơm tấm (~200g)\", \"Sườn nướng (~130g)\", \"Trứng ốp la (~50g)\"],\n"
    . "  \"nutritionNote\": \"Nhận xét dinh dưỡng ngắn gọn 1–2 câu bằng tiếng Việt cho người tập gym/giảm cân\"\n"
    . "}\n"
    . "Nếu ảnh KHÔNG phải đồ ăn/thức uống, đặt \"isFood\": false và giải thích ngắn trong \"nutritionNote\".";

$ai = fg_call_gemini_json([
    ['text' => $visionPrompt],
    [
        'inlineData' => [
            'mimeType' => $img['mime'],
            'data' => $img['base64'],
        ],
    ],
], 0.25, 950);

$parsed = $ai['parsed'];
if (isset($parsed['isFood']) && $parsed['isFood'] === false) {
    fg_delete_upload_rel_path($savedImageUrl);
    json_error((string)($parsed['nutritionNote'] ?? 'Ảnh tải lên không giống món ăn hoặc đồ uống. Vui lòng thử ảnh khác.'), 422);
}

$dishName = trim((string)($parsed['dishName'] ?? 'Món ăn chưa rõ tên'));
$estKcal = max(0, round((float)($parsed['calories'] ?? 0), 1));
fg_log_activity($pdo, $user, 'ai', 'ai_food_vision', "Phân tích ảnh món ăn bằng AI Vision: {$dishName} (~{$estKcal} kcal)");

json_ok([
    'savedImageUrl' => $savedImageUrl,
    'analysis' => [
        'dishName' => $dishName,
        'servingLabel' => trim((string)($parsed['servingLabel'] ?? '1 phần')),
        'estimatedGrams' => max(10, round((float)($parsed['estimatedGrams'] ?? 250), 1)),
        'calories' => $estKcal,
        'protein' => max(0, round((float)($parsed['protein'] ?? 0), 1)),
        'carb' => max(0, round((float)($parsed['carb'] ?? 0), 1)),
        'fat' => max(0, round((float)($parsed['fat'] ?? 0), 1)),
        'confidence' => (string)($parsed['confidence'] ?? 'trung bình'),
        'components' => is_array($parsed['components'] ?? null) ? $parsed['components'] : [],
        'nutritionNote' => (string)($parsed['nutritionNote'] ?? 'Ước lượng bởi AI – bạn có thể điều chỉnh lại trước khi lưu.'),
    ],
    'model' => $ai['model'],
]);
