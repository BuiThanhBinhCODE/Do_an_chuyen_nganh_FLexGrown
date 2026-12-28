<?php
/**
 * FlexGrown – AI Chatbot Backend Proxy (Giai đoạn 3)
 * Đọc API key từ .env (tuyệt đối không lộ key ở Frontend)
 * Hỗ trợ tự động cả Google AI Studio (AIza...) và Vertex AI Express (AQ....) với model gemini-2.5-flash
 */
declare(strict_types=1);
@ini_set('display_errors', '0');
ob_start();
if (!headers_sent()) { header('Content-Type: application/json; charset=utf-8'); }

/** JSON Fallback sạch (HTTP 200) – chatbox luôn nhận JSON hợp lệ, không trang trắng/warning. */
function fg_ai_fallback(string $message, string $code): never {
    while (ob_get_level() > 0) { ob_end_clean(); }
    if (!headers_sent()) { header('Content-Type: application/json; charset=utf-8'); http_response_code(200); }
    echo json_encode(['ok' => false, 'error' => $message, 'reply' => '⚠️ ' . $message, 'code' => $code], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
register_shutdown_function(static function (): void {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        while (ob_get_level() > 0) { ob_end_clean(); }
        if (!headers_sent()) { header('Content-Type: application/json; charset=utf-8'); http_response_code(200); }
        echo json_encode(['ok' => false, 'error' => 'Trợ lý AI tạm thời không khả dụng trên máy chủ.', 'code' => 'FATAL'], JSON_UNESCAPED_UNICODE);
    }
});
require_once __DIR__ . '/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_error('Chỉ hỗ trợ phương thức POST.', 405);
}
fg_verify_csrf_origin();

$pdo = fg_db();
$user = fg_require_auth($pdo);

// Simple session rate limiter (max 20 requests / minute)
$now = time();
$hits = array_values(array_filter($_SESSION['fg_ai_hits'] ?? [], static fn($t) => ($now - (int)$t) < 60));
if (count($hits) >= 20) {
    json_error('Bạn gửi câu hỏi quá nhanh, vui lòng đợi 1 phút rồi hỏi tiếp nhé.', 429);
}
$hits[] = $now;
$_SESSION['fg_ai_hits'] = $hits;

$body = read_json_body();
$message = trim((string)($body['message'] ?? ''));
$history = is_array($body['history'] ?? null) ? $body['history'] : [];
$clientCtx = is_array($body['userContext'] ?? null) ? $body['userContext'] : [];

if ($message === '' || mb_strlen($message) > 1200) {
    json_error('Tin nhắn không hợp lệ (1–1200 ký tự).', 400);
}

// Enrich userContext directly from MySQL session
$liveContext = $clientCtx;
try {
    $liveContext['name'] = $user['name'];
    $liveContext['role'] = $user['role'];
    $bio = $pdo->query(
        'SELECT Tuoi AS age, Chieu_Cao_Cm AS heightCm, Can_Nang_Kg AS weightKg,
                BMI AS bmi, Phan_Loai_BMI AS bmiLabel, BMR AS bmr, TDEE AS tdee, Nuoc_Muc_Tieu_Ml AS waterMl
         FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = ' . $user['id'] . ' ORDER BY Ngay_Cap_Nhat DESC, Ma_Ho_So DESC LIMIT 1'
    )->fetch();
    if ($bio) $liveContext['biometrics'] = $bio;

    $goal = $pdo->query(
        'SELECT Loai_Muc_Tieu AS goalType, Can_Nang_Muc_Tieu AS targetWeightKg,
                Calo_Muc_Tieu AS targetCalories, Ty_Le_Protein AS proteinPct, Ty_Le_Carb AS carbPct, Ty_Le_Fat AS fatPct
         FROM Muc_Tieu_The_Hinh WHERE Ma_Nguoi_Dung = ' . $user['id'] . ' AND Trang_Thai = 1 ORDER BY Ma_Muc_Tieu DESC LIMIT 1'
    )->fetch();
    if ($goal) $liveContext['goal'] = $goal;

    $tk = $pdo->prepare(
        'SELECT Tong_Calo_Nap AS caloriesIn, Tong_Calo_Nuoc AS drinkCalories,
                Tong_Calo_Tap_Luyen AS workoutBurned, Tong_Calo_Tieu_Hao AS totalOut,
                Chenh_Lech_Calo AS netBalance, Tong_Protein_G AS proteinG,
                Tong_Carb_G AS carbG, Tong_Fat_G AS fatG, Tong_Nuoc_Ml AS waterMl
         FROM Thong_Ke_Tien_Do WHERE Ma_Nguoi_Dung = ? AND Ngay_Ghi_Nhan = CURDATE() LIMIT 1'
    );
    $tk->execute([$user['id']]);
    $today = $tk->fetch();
    if ($today) $liveContext['todayTracking'] = $today;
} catch (Throwable $e) {
    // Fallback to clientContext if optional profile query fails
}

$apiKey = fg_env('GEMINI_API_KEY', '');
$model = fg_env('GEMINI_MODEL', 'gemini-3-flash-preview');
$mode = strtolower(fg_env('GEMINI_API_MODE', 'auto'));

if ($apiKey === '') {
    fg_ai_fallback(
        'Chưa cấu hình GEMINI_API_KEY trong file `.env`. Hãy vào https://aistudio.google.com/apikey lấy key miễn phí rồi dán vào dòng GEMINI_API_KEY trong file `.env` ở thư mục gốc dự án.',
        'MISSING_API_KEY'
    );
}

$systemPrompt = "Bạn là **Trợ lý AI FlexGrown** – chuyên gia thể hình & dinh dưỡng Việt Nam thân thiện trên nền tảng web FlexGrown.\n"
    . "QUY TẮC TRẢ LỜI:\n"
    . "1. Trả lời bằng **tiếng Việt tự nhiên, súc tích, dễ hiểu** (ưu tiên gạch đầu dòng ngắn gọn, khoảng 80–220 từ trừ khi người dùng xin giải thích chi tiết).\n"
    . "2. Chuyên môn hỗ trợ:\n"
    . "   - Giải thích chỉ số **BMI (WHO Châu Á), BMR (Mifflin-St Jeor), TDEE (PAL), Macro (Protein/Carb/Fat)** và nhu cầu nước uống.\n"
    . "   - Tư vấn **kỹ thuật bài tập** (Set, Rep, mức tạ, Total Volume, cách tính Calo động kết hợp METs và Hệ số cường độ), gợi ý lịch tập phù hợp mục tiêu & độ tuổi.\n"
    . "   - Tư vấn **dinh dưỡng & món ăn Việt Nam** (ước lượng calo, gợi ý thay thế món ăn lành mạnh hơn, cân bằng Macro theo mục tiêu Giảm mỡ / Duy trì / Tăng cơ, lưu ý calo ẩn từ đồ uống có đường).\n"
    . "   - Hướng dẫn dùng các tính năng FlexGrown: Hồ sơ & Mục tiêu, Thư viện Bài tập (có mô phỏng Baki Hanma), Dinh dưỡng (tìm kiếm/tải ảnh/chụp camera AI), Nhật ký Tracking In/Out & Chốt ngày.\n"
    . "3. Không kê đơn thuốc hay chẩn đoán bệnh lý; nếu có chấn thương nặng/bệnh nền, khuyên đi khám bác sĩ.\n"
    . "4. Nếu người dùng đã có dữ liệu hồ sơ/tracking bên dưới, hãy cá nhân hóa lời khuyên theo đúng số liệu thực tế của họ.\n"
    . "DỮ LIỆU NGƯỜI DÙNG HIỆN TẠI: " . json_encode($liveContext, JSON_UNESCAPED_UNICODE);

// Build multi-turn Gemini contents
$contents = [];
$pushTurn = static function (string $role, string $text) use (&$contents): void {
    $clean = mb_substr(trim($text), 0, 1000);
    if ($clean === '') return;
    $count = count($contents);
    if ($count > 0 && $contents[$count - 1]['role'] === $role) {
        $contents[$count - 1]['parts'][0]['text'] .= "\n" . $clean;
    } else {
        $contents[] = ['role' => $role, 'parts' => [['text' => $clean]]];
    }
};

foreach (array_slice($history, -8) as $item) {
    if (!is_array($item) || !isset($item['content']) || !is_string($item['content'])) continue;
    $role = (($item['role'] ?? '') === 'user') ? 'user' : 'model';
    if (empty($contents) && $role !== 'user') continue;
    $pushTurn($role, $item['content']);
}
$pushTurn('user', $message);

$payload = [
    'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
    'contents' => $contents,
    'generationConfig' => [
        'temperature' => 0.55,
        'maxOutputTokens' => 1024,
    ],
];

// Call Gemini API (auto: Google AI Studio first for both AIza... & AQ.... keys, fallback Vertex if needed)
function fg_call_gemini_endpoint(string $apiKey, string $model, bool $useVertex, array $payload): array {
    if ($useVertex) {
        $url = 'https://aiplatform.googleapis.com/v1/publishers/google/models/' . rawurlencode($model) . ':generateContent?key=' . rawurlencode($apiKey);
        $headers = ['Content-Type: application/json'];
    } else {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent';
        $headers = ['Content-Type: application/json', 'x-goog-api-key: ' . $apiKey];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $raw = curl_exec($ch);
    $curlErr = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    // Local Windows WampServer CA bundle fallback ONLY in APP_ENV=local
    if ($raw === false && stripos($curlErr, 'SSL') !== false && fg_is_local_env()) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $raw = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    }

    return ['ok' => ($raw !== false), 'status' => $httpCode, 'raw' => $raw, 'curlError' => $curlErr];
}

function fg_call_gemini(string $apiKey, string $model, string $mode, array $payload): array {
    if ($mode === 'vertex') {
        return fg_call_gemini_endpoint($apiKey, $model, true, $payload);
    }
    $res = fg_call_gemini_endpoint($apiKey, $model, false, $payload);
    // Only fallback to Vertex Express if auto mode & AQ. key got 401/403 from AI Studio
    if ($mode === 'auto' && str_starts_with($apiKey, 'AQ.') && $res['ok'] && in_array($res['status'], [401, 403], true)) {
        $vRes = fg_call_gemini_endpoint($apiKey, $model, true, $payload);
        if ($vRes['ok'] && $vRes['status'] >= 200 && $vRes['status'] < 300) {
            return $vRes;
        }
    }
    return $res;
}

$modelsToTry = array_values(array_unique([$model, 'gemini-3-flash-preview', 'gemini-2.5-flash', 'gemini-2.5-flash-lite']));
$usedModel = $model;
$res = ['ok' => false, 'status' => 0, 'raw' => false, 'curlError' => ''];
foreach ($modelsToTry as $candidateModel) {
    $usedModel = $candidateModel;
    $res = fg_call_gemini($apiKey, $candidateModel, $mode, $payload);
    if (!$res['ok'] || $res['status'] !== 404) break;
}
if (!$res['ok']) {
    fg_ai_fallback('Không kết nối được tới máy chủ AI Google (' . $res['curlError'] . '). Host có thể đang chặn kết nối ra ngoài, vui lòng thử lại sau.', 'CURL_FAILED');
}

$data = json_decode((string)$res['raw'], true);
if ($res['status'] < 200 || $res['status'] >= 300) {
    $apiErrMsg = (string)($data['error']['message'] ?? '');
    if ($res['status'] === 401 || $res['status'] === 403) {
        json_error('API Key trong `.env` không hợp lệ hoặc chưa được cấp quyền' . ($apiErrMsg && fg_is_local_env() ? " ({$apiErrMsg})" : '') . '. Hãy kiểm tra lại key tại https://aistudio.google.com/apikey.', $res['status']);
    }
    if ($res['status'] === 404) {
        json_error("Model AI `{$usedModel}` không khả dụng trên tài khoản này. Hãy đặt `GEMINI_MODEL=gemini-3-flash-preview` trong `.env`.", 404);
    }
    if ($res['status'] === 429) {
        json_error('API AI đang chạm giới hạn miễn phí (Free Tier rate limit). Vui lòng đợi khoảng 30–60 giây rồi thử lại nhé!', 429);
    }
    fg_ai_fallback('Dịch vụ AI tạm thời gặp lỗi (' . $res['status'] . '): ' . (fg_is_local_env() && $apiErrMsg ? $apiErrMsg : 'Vui lòng thử lại sau.'), 'UPSTREAM_ERROR');
}

$parts = $data['candidates'][0]['content']['parts'] ?? [];
$reply = '';
if (is_array($parts)) {
    foreach ($parts as $p) {
        if (is_array($p) && empty($p['thought']) && isset($p['text']) && is_string($p['text'])) {
            $reply .= $p['text'];
        }
    }
}
$reply = trim($reply) ?: 'Xin lỗi, mình chưa tạo được câu trả lời lúc này. Bạn hãy thử hỏi lại rõ hơn nhé!';

$qShort = mb_strlen($message) > 90 ? (mb_substr($message, 0, 90) . '…') : $message;
fg_log_activity($pdo, $user, 'ai', 'ai_chat', "Hỏi Trợ lý AI FlexGrown: \"{$qShort}\"");
while (ob_get_level() > 0) { ob_end_clean(); }
json_ok(['reply' => $reply, 'model' => $usedModel]);
