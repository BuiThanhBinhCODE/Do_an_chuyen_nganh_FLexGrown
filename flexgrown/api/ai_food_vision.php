<?php
/**
 * FlexGrown – AI Food Vision Analyzer (Giai đoạn 3 – Cách 2 Upload ảnh & Cách 3 Camera điện thoại)
 * Nhận ảnh món ăn qua Backend Proxy, gọi Gemini Vision (gemini-2.5-flash) trả về JSON chuẩn
 * để người dùng xem lại & chỉnh sửa trước khi lưu vào Nhật ký Tracking hôm nay
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_error('Chỉ hỗ trợ phương thức POST.', 405);
}

// Require authenticated user to prevent abuse
$pdo = fg_db();
$user = fg_require_auth($pdo);

$apiKey = fg_env('GEMINI_API_KEY', '');
$model = fg_env('GEMINI_MODEL', 'gemini-3.5-flash-lite');
$mode = strtolower(fg_env('GEMINI_API_MODE', 'auto'));

if ($apiKey === '') {
    json_error(
        'Chưa cấu hình GEMINI_API_KEY trong file `.env`. Hãy lấy key miễn phí tại https://aistudio.google.com/apikey và dán vào `.env` để dùng AI nhận diện ảnh món ăn.',
        503,
        ['code' => 'MISSING_API_KEY']
    );
}

// Support both multipart/form-data file upload and JSON base64 dataUrl
$imageBase64 = '';
$mimeType = 'image/jpeg';
$userHint = '';

if (!empty($_FILES['image']) && is_uploaded_file($_FILES['image']['tmp_name'])) {
    $size = (int)$_FILES['image']['size'];
    if ($size <= 0 || $size > 8 * 1024 * 1024) {
        json_error('Kích thước ảnh không hợp lệ (tối đa 8MB).', 422);
    }
    $detectedMime = mime_content_type($_FILES['image']['tmp_name']) ?: ($_FILES['image']['type'] ?? 'image/jpeg');
    if (!in_array($detectedMime, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'], true)) {
        json_error('Định dạng ảnh chưa hỗ trợ. Vui lòng chọn ảnh JPG, PNG hoặc WebP.', 422);
    }
    $mimeType = $detectedMime;
    $imageBase64 = base64_encode((string)file_get_contents($_FILES['image']['tmp_name']));
    $userHint = trim((string)($_POST['hint'] ?? ''));
} else {
    $body = read_json_body();
    $dataUrl = (string)($body['imageBase64'] ?? '');
    $userHint = trim((string)($body['hint'] ?? ''));
    if (preg_match('/^data:(image\/[a-zA-Z0-9.+-]+);base64,(.+)$/s', $dataUrl, $m)) {
        $mimeType = strtolower($m[1]);
        $imageBase64 = preg_replace('/\s+/', '', $m[2]);
    } else {
        json_error('Vui lòng tải ảnh hoặc chụp ảnh món ăn hợp lệ.', 422);
    }
    if (strlen($imageBase64) > 11 * 1024 * 1024) {
        json_error('Ảnh quá lớn (tối đa ~8MB). Vui lòng chọn ảnh nhỏ hơn.', 422);
    }
}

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

$payload = [
    'contents' => [
        [
            'role' => 'user',
            'parts' => [
                ['text' => $visionPrompt],
                [
                    'inlineData' => [
                        'mimeType' => $mimeType,
                        'data' => $imageBase64,
                    ],
                ],
            ],
        ],
    ],
    'generationConfig' => [
        'temperature' => 0.25,
        'maxOutputTokens' => 900,
        'responseMimeType' => 'application/json',
    ],
];

$callVisionEndpoint = static function (bool $useVertex) use ($apiKey, $model, $payload): array {
    if ($useVertex) {
        $url = 'https://aiplatform.googleapis.com/v1/publishers/google/models/' . rawurlencode($model) . ':generateContent?key=' . rawurlencode($apiKey);
        $headers = ['Content-Type: application/json'];
    } else {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent';
        $headers = ['Content-Type: application/json', 'x-goog-api-key: ' . $apiKey];
    }

    $execCurl = static function (bool $verifySsl) use ($url, $headers, $payload): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 40,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['raw' => $raw, 'err' => $err, 'code' => $code];
    };

    $res = $execCurl(true);
    if ($res['raw'] === false && stripos($res['err'], 'SSL') !== false) {
        $res = $execCurl(false);
    }
    return $res;
};

if ($mode === 'vertex') {
    $res = $callVisionEndpoint(true);
} else {
    $res = $callVisionEndpoint(false);
    if ($mode === 'auto' && str_starts_with($apiKey, 'AQ.') && $res['raw'] !== false && in_array($res['code'], [401, 403], true)) {
        $vRes = $callVisionEndpoint(true);
        if ($vRes['raw'] !== false && $vRes['code'] >= 200 && $vRes['code'] < 300) {
            $res = $vRes;
        }
    }
}

if ($res['raw'] === false) {
    json_error('Không kết nối được tới AI Vision (' . $res['err'] . ').', 502);
}

$data = json_decode((string)$res['raw'], true);
if ($res['code'] < 200 || $res['code'] >= 300) {
    $apiErrMsg = (string)($data['error']['message'] ?? '');
    if (in_array($res['code'], [401, 403], true)) {
        json_error('API Key AI trong `.env` không hợp lệ hoặc chưa kích hoạt' . ($apiErrMsg ? " ({$apiErrMsg})" : '') . '. Hãy kiểm tra lại GEMINI_API_KEY trong `.env`.', $res['code']);
    }
    if ($res['code'] === 404) {
        json_error("Model AI `{$model}` không khả dụng. Hãy đặt `GEMINI_MODEL=gemini-3.5-flash-lite` trong `.env`.", 404);
    }
    if ($res['code'] === 429) {
        json_error('AI Vision đang tạm chạm giới hạn miễn phí (Free Tier). Vui lòng đợi 30–60 giây rồi thử phân tích lại.', 429);
    }
    json_error('AI Vision trả về lỗi HTTP ' . $res['code'] . ($apiErrMsg ? ": {$apiErrMsg}" : '.'), 502);
}

$parts = $data['candidates'][0]['content']['parts'] ?? [];
$text = '';
if (is_array($parts)) {
    foreach ($parts as $p) {
        if (is_array($p) && empty($p['thought']) && isset($p['text'])) {
            $text .= (string)$p['text'];
        }
    }
}

// Strip accidental markdown fences if any
$cleanJson = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($text));
$parsed = json_decode((string)$cleanJson, true);
if (!is_array($parsed)) {
    json_error('AI chưa phân tích được định dạng dinh dưỡng từ ảnh này. Hãy thử chụp rõ món ăn hơn hoặc nhập tay.', 422);
}

if (isset($parsed['isFood']) && $parsed['isFood'] === false) {
    json_error((string)($parsed['nutritionNote'] ?? 'Ảnh tải lên không giống món ăn hoặc đồ uống. Vui lòng thử ảnh khác.'), 422);
}

$dishName = trim((string)($parsed['dishName'] ?? 'Món ăn chưa rõ tên'));
$estKcal = max(0, round((float)($parsed['calories'] ?? 0), 1));
fg_log_activity($pdo, $user, 'ai', 'ai_food_vision', "Phân tích ảnh món ăn bằng AI Vision: {$dishName} (~{$estKcal} kcal)");
json_ok([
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
    'model' => $model,
]);
