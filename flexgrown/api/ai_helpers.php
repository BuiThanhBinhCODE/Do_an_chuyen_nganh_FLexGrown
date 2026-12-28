<?php
/**
 * FlexGrown – Shared AI Gemini JSON Caller & Safe Compressed Image Storage Helper
 * Dùng chung cho: AI Food Vision, AI Missing-Food Generator, AI Coach Meal Verification (>=80%), AI Water Scanner
 */
declare(strict_types=1);

/**
 * Validate raw uploaded image bytes, resize/compress via GD (maxDim=960px, JPEG q=80),
 * and persist into assets/uploads/{$subdir}/. Returns relative URL '../assets/uploads/...'.
 */
function fg_save_compressed_upload_image(string $rawBytes, string $subdir, string $prefix, int $maxDim = 960): string {
    $safeSub = preg_replace('/[^a-z0-9_-]/i', '', $subdir);
    if ($safeSub === '') $safeSub = 'meals';

    $info = @getimagesizefromstring($rawBytes);
    if ($info === false || empty($info[0]) || empty($info[1])) {
        json_error('Tệp ảnh không hợp lệ hoặc bị hỏng. Vui lòng chọn ảnh JPG, PNG hoặc WebP.', 422);
    }

    $dir = FG_ROOT . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . $safeSub;
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    $safePrefix = preg_replace('/[^a-z0-9_-]/i', '', $prefix) ?: 'img';
    $fileName = $safePrefix . '_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '.jpg';
    $absPath = $dir . DIRECTORY_SEPARATOR . $fileName;

    if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
        $src = @imagecreatefromstring($rawBytes);
        if ($src !== false) {
            $w = imagesx($src);
            $h = imagesy($src);
            $dstW = $w;
            $dstH = $h;
            if ($w > $maxDim || $h > $maxDim) {
                $ratio = $maxDim / max($w, $h);
                $dstW = max(1, (int)round($w * $ratio));
                $dstH = max(1, (int)round($h * $ratio));
            }
            $dst = imagecreatetruecolor($dstW, $dstH);
            $white = imagecolorallocate($dst, 255, 255, 255);
            imagefill($dst, 0, 0, $white);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $dstW, $dstH, $w, $h);
            $saved = @imagejpeg($dst, $absPath, 80);
            imagedestroy($dst);
            imagedestroy($src);
            if ($saved && is_file($absPath)) {
                return '../assets/uploads/' . $safeSub . '/' . $fileName;
            }
        }
    }

    // Fallback when GD is unavailable: write validated image bytes with matching extension
    $mime = (string)($info['mime'] ?? 'image/jpeg');
    $ext = match ($mime) {
        'image/png'  => 'png',
        'image/webp' => 'webp',
        default      => 'jpg',
    };
    $fileName = $safePrefix . '_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $ext;
    $absPath = $dir . DIRECTORY_SEPARATOR . $fileName;
    if (@file_put_contents($absPath, $rawBytes) === false) {
        json_error('Không thể lưu ảnh vào thư mục lưu trữ trên máy chủ.', 500);
    }
    return '../assets/uploads/' . $safeSub . '/' . $fileName;
}

/**
 * Safely delete a previously saved upload URL inside assets/uploads/
 */
function fg_delete_upload_rel_path(?string $relUrl): void {
    $s = trim((string)$relUrl);
    if ($s === '' || !str_starts_with($s, '../assets/uploads/') || str_contains($s, '..' . '/..')) {
        return;
    }
    $clean = substr($s, 3); // strip leading '../'
    $abs = FG_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
    if (is_file($abs)) {
        @unlink($abs);
    }
}

/**
 * Decode an uploaded image from either $_FILES['image'] or JSON body['imageBase64']
 * Returns ['bytes' => string, 'base64' => string, 'mime' => string, 'body' => array]
 */
function fg_extract_uploaded_image_input(): array {
    if (!empty($_FILES['image']) && is_uploaded_file($_FILES['image']['tmp_name'])) {
        $size = (int)$_FILES['image']['size'];
        if ($size <= 0 || $size > 8 * 1024 * 1024) {
            json_error('Kích thước ảnh không hợp lệ (tối đa 8MB).', 422);
        }
        $detectedMime = mime_content_type($_FILES['image']['tmp_name']) ?: ($_FILES['image']['type'] ?? 'image/jpeg');
        if (!in_array($detectedMime, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'], true)) {
            json_error('Định dạng ảnh chưa hỗ trợ. Vui lòng chọn ảnh JPG, PNG hoặc WebP.', 422);
        }
        $rawBytes = (string)file_get_contents($_FILES['image']['tmp_name']);
        return [
            'bytes' => $rawBytes,
            'base64' => base64_encode($rawBytes),
            'mime' => $detectedMime,
            'body' => $_POST,
        ];
    }

    $body = read_json_body();
    $dataUrl = (string)($body['imageBase64'] ?? '');
    if (!preg_match('/^data:(image\/(?:jpeg|jpg|png|webp|heic|heif));base64,(.+)$/is', $dataUrl, $m)) {
        json_error('Định dạng ảnh không hợp lệ. Vui lòng chọn ảnh JPG, PNG hoặc WebP.', 422);
    }
    $mime = strtolower($m[1]) === 'image/jpg' ? 'image/jpeg' : strtolower($m[1]);
    $b64 = preg_replace('/\s+/', '', $m[2]);
    if (strlen((string)$b64) > 11 * 1024 * 1024) {
        json_error('Ảnh quá lớn (tối đa ~8MB). Vui lòng chọn ảnh nhỏ hơn.', 422);
    }
    $rawBytes = base64_decode((string)$b64, true);
    if ($rawBytes === false || $rawBytes === '') {
        json_error('Không giải mã được dữ liệu ảnh tải lên.', 422);
    }
    return [
        'bytes' => $rawBytes,
        'base64' => (string)$b64,
        'mime' => $mime,
        'body' => $body,
    ];
}

/**
 * Call Gemini generateContent expecting strict JSON output.
 * Automatically tries configured GEMINI_MODEL -> gemini-2.5-flash -> gemini-2.5-flash-lite
 * and supports both AI Studio API keys and Vertex Express AQ. keys.
 * Returns ['parsed' => array, 'model' => string]
 */
function fg_call_gemini_json(array $parts, float $temperature = 0.25, int $maxOutputTokens = 1000): array {
    $apiKey = fg_env('GEMINI_API_KEY', '');
    $model = fg_env('GEMINI_MODEL', 'gemini-3-flash-preview');
    $mode = strtolower(fg_env('GEMINI_API_MODE', 'auto'));

    if ($apiKey === '') {
        json_error(
            'Chưa cấu hình GEMINI_API_KEY trong file `.env`. Hãy lấy key miễn phí tại https://aistudio.google.com/apikey và dán vào `.env`.',
            503,
            ['code' => 'MISSING_API_KEY']
        );
    }

    $payload = [
        'contents' => [
            [
                'role' => 'user',
                'parts' => $parts,
            ],
        ],
        'generationConfig' => [
            'temperature' => $temperature,
            'maxOutputTokens' => $maxOutputTokens,
            'responseMimeType' => 'application/json',
        ],
    ];

    $callEndpoint = static function (string $targetModel, bool $useVertex) use ($apiKey, $payload): array {
        if ($useVertex) {
            $url = 'https://aiplatform.googleapis.com/v1/publishers/google/models/' . rawurlencode($targetModel) . ':generateContent?key=' . rawurlencode($apiKey);
            $headers = ['Content-Type: application/json'];
        } else {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($targetModel) . ':generateContent';
            $headers = ['Content-Type: application/json', 'x-goog-api-key: ' . $apiKey];
        }

        $execCurl = static function (bool $verifySsl) use ($url, $headers, $payload): array {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 45,
                CURLOPT_SSL_VERIFYPEER => $verifySsl,
            ]);
            $raw = curl_exec($ch);
            $err = curl_error($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return ['raw' => $raw, 'err' => $err, 'code' => $code];
        };

        $res = $execCurl(true);
        if ($res['raw'] === false && stripos($res['err'], 'SSL') !== false && fg_is_local_env()) {
            $res = $execCurl(false);
        }
        return $res;
    };

    $modelsToTry = array_values(array_unique([$model, 'gemini-3-flash-preview', 'gemini-2.5-flash', 'gemini-2.5-flash-lite']));
    $usedModel = $model;
    $res = ['raw' => false, 'err' => '', 'code' => 0];
    foreach ($modelsToTry as $candidateModel) {
        $usedModel = $candidateModel;
        if ($mode === 'vertex') {
            $res = $callEndpoint($candidateModel, true);
        } else {
            $res = $callEndpoint($candidateModel, false);
            if ($mode === 'auto' && str_starts_with($apiKey, 'AQ.') && $res['raw'] !== false && in_array($res['code'], [401, 403], true)) {
                $vRes = $callEndpoint($candidateModel, true);
                if ($vRes['raw'] !== false && $vRes['code'] >= 200 && $vRes['code'] < 300) {
                    $res = $vRes;
                }
            }
        }
        if ($res['raw'] === false || $res['code'] !== 404) break;
    }

    if ($res['raw'] === false) {
        json_error('Không kết nối được tới dịch vụ AI (' . $res['err'] . ').', 502);
    }

    $data = json_decode((string)$res['raw'], true);
    if ($res['code'] < 200 || $res['code'] >= 300) {
        $apiErrMsg = (string)($data['error']['message'] ?? '');
        if (in_array($res['code'], [401, 403], true)) {
            json_error('API Key AI trong `.env` không hợp lệ hoặc chưa kích hoạt' . ($apiErrMsg && fg_is_local_env() ? " ({$apiErrMsg})" : '') . '.', $res['code']);
        }
        if ($res['code'] === 404) {
            json_error("Model AI `{$usedModel}` không khả dụng. Hãy đặt `GEMINI_MODEL=gemini-3-flash-preview` trong `.env`.", 404);
        }
        if ($res['code'] === 429) {
            json_error('AI đang tạm chạm giới hạn miễn phí (Free Tier). Vui lòng đợi 30–60 giây rồi thử lại.', 429);
        }
        json_error('AI trả về lỗi HTTP ' . $res['code'] . ($apiErrMsg && fg_is_local_env() ? ": {$apiErrMsg}" : '.'), 502);
    }

    $outParts = $data['candidates'][0]['content']['parts'] ?? [];
    $text = '';
    if (is_array($outParts)) {
        foreach ($outParts as $p) {
            if (is_array($p) && empty($p['thought']) && isset($p['text'])) {
                $text .= (string)$p['text'];
            }
        }
    }

    $cleanJson = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($text));
    $parsed = json_decode((string)$cleanJson, true);
    if (!is_array($parsed)) {
        json_error('AI trả về định dạng chưa khớp JSON. Vui lòng thử lại.', 422);
    }

    return ['parsed' => $parsed, 'model' => $usedModel];
}
