<?php
/**
 * FlexGrown – Coach Application API (Thay thế hoàn toàn cơ chế Mã Coach cũ)
 * Luồng: User điền Chuyên môn + 5 câu test kiến thức + Upload Chứng chỉ (Ảnh/PDF) +
 *        Ảnh năng lực / Before-After + Link MXH + Gói/Giá minh bạch + Cam kết đạo đức
 *        -> Admin duyệt nâng quyền Coach (khởi tạo Thanh Uy Tín 90/100).
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? 'status';
fg_verify_csrf_origin();
$pdo = fg_db();
fg_ensure_account_schema($pdo);
$user = fg_require_auth($pdo);
$uid = $user['id'];

// 5 câu trắc nghiệm kiến thức cốt lõi (đáp án chấm độc quyền trên Server)
const FG_COACH_QUIZ_BANK = [
    [
        'id' => 1,
        'topic' => 'Giải phẫu & Cơ sinh học',
        'question' => 'Bài tập Bench Press (Đẩy ngực tạ đòn) tác động nhóm cơ chính và nhóm cơ phụ hỗ trợ nào?',
        'options' => [
            'Lưng rộng (cơ chính), Tay trước & Bụng (cơ phụ)',
            'Ngực lớn (cơ chính), Vai trước & Tay sau (cơ phụ)',
            'Vai giữa (cơ chính), Cẳng tay & Đùi trước (cơ phụ)',
            'Chỉ tác động duy nhất vào cơ tay sau (Triceps)',
        ],
        'correct' => 1,
    ],
    [
        'id' => 2,
        'topic' => 'Dinh dưỡng & Cân bằng Calo',
        'question' => 'Khi thiết lập thâm hụt Calo để giảm mỡ an toàn cho người mới tập, nguyên tắc khoa học đúng là gì?',
        'options' => [
            'Cắt bỏ hoàn toàn tinh bột (0g Carb) và chỉ ăn dưới 800 kcal/ngày',
            'Thâm hụt khoảng 300–500 kcal so với TDEE, không hạ thấp hơn BMR và đảm bảo đủ Đạm (Protein)',
            'Ăn vượt TDEE +500 kcal rồi uống thực phẩm chức năng đốt mỡ',
            'Nhịn ăn hoàn toàn 3 ngày đầu để ép cân nhanh',
        ],
        'correct' => 1,
    ],
    [
        'id' => 3,
        'topic' => 'Kỹ thuật & Phòng tránh chấn thương',
        'question' => 'Khi thực hiện bài Squat (Gánh tạ), lỗi kỹ thuật nào gây áp lực xấu và rủi ro chấn thương khớp gối lớn nhất?',
        'options' => [
            'Mở mũi chân nhẹ 15–30° và giữ cột sống trung lập',
            'Hít sâu gồng chặt vùng bụng (Bracing) trước khi hạ hông',
            'Đầu gối chụm sụp vào trong (Knee Valgus) và nhấc gót chân khỏi sàn khi xuống sâu',
            'Đẩy lực đều qua giữa bàn chân và gót chân khi đứng lên',
        ],
        'correct' => 2,
    ],
    [
        'id' => 4,
        'topic' => 'Sinh lý phục hồi',
        'question' => 'Trong mục tiêu tăng cơ (Hypertrophy), một nhóm cơ lớn vừa tập nặng cần khoảng thời gian phục hồi tối thiểu bao lâu?',
        'options' => [
            'Chỉ cần nghỉ 6 tiếng rồi tập nặng tiếp',
            'Khoảng 48–72 giờ kèm giấc ngủ đủ và nạp đủ Protein',
            'Bắt buộc phải nghỉ trọn 2 tuần mới được tập lại',
            'Không cần nghỉ ngơi nếu uống đủ nước tăng lực',
        ],
        'correct' => 1,
    ],
    [
        'id' => 5,
        'topic' => 'Đạo đức nghề nghiệp Coach',
        'question' => 'Học viên mới hỏi mua thực phẩm bổ sung (TPBS) đốt mỡ đắt tiền thay bữa ăn chính để giảm cân nhanh, Coach chuẩn mực cần xử lý ra sao?',
        'options' => [
            'Khuyến khích mua ngay combo đắt nhất để đạt hiệu quả tức thì',
            'Ép học viên mua TPBS mới nhận hướng dẫn tiếp',
            'Giải thích minh bạch TPBS chỉ mang tính hỗ trợ, ưu tiên thức ăn tự nhiên, tổng Calo/Macro và lịch tập bền vững',
            'Cam kết giảm 10 kg trong 7 ngày bằng thực đơn nhịn ăn + viên uống',
        ],
        'correct' => 2,
    ],
];

function fg_save_coach_app_file(string $dataUrl, int $uid, string $prefix, int $idx, bool $allowPdf): string {
    if (!preg_match('#^data:([a-zA-Z0-9.+/-]+);base64,(.+)$#s', $dataUrl, $m)) {
        json_error('Định dạng tệp tải lên không hợp lệ.', 422);
    }
    $mime = strtolower(trim($m[1]));
    $allowed = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'];
    if ($allowPdf) $allowed[] = 'application/pdf';
    if (!in_array($mime, $allowed, true)) {
        json_error($allowPdf
            ? 'Chứng chỉ chỉ chấp nhận định dạng JPG, PNG, WebP hoặc PDF.'
            : 'Ảnh hồ sơ năng lực chỉ chấp nhận định dạng JPG, PNG hoặc WebP.', 422);
    }

    $bytes = base64_decode($m[2], true);
    if ($bytes === false || strlen($bytes) < 64) {
        json_error('Tệp tải lên bị hỏng hoặc rỗng.', 422);
    }
    if (strlen($bytes) > 5 * 1024 * 1024) {
        json_error('Mỗi tệp đính kèm không được vượt quá 5MB.', 422);
    }

    $dir = FG_ROOT . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'coach_apps';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);

    $token = time() . '_' . $idx . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
    if ($mime === 'application/pdf') {
        if (strncmp($bytes, '%PDF-', 5) !== 0) {
            json_error('Tệp PDF không hợp lệ (sai chữ ký tệp).', 422);
        }
        $fname = "{$prefix}_{$uid}_{$token}.pdf";
        if (@file_put_contents($dir . DIRECTORY_SEPARATOR . $fname, $bytes) === false) {
            json_error('Không lưu được tệp PDF chứng chỉ lên máy chủ.', 500);
        }
        return '../assets/uploads/coach_apps/' . $fname;
    }

    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
        json_error('Máy chủ PHP chưa bật thư viện GD để xử lý ảnh.', 503);
    }
    $src = @imagecreatefromstring($bytes);
    if (!$src) {
        json_error('Tệp ảnh không hợp lệ hoặc bị hỏng.', 422);
    }
    $sw = imagesx($src);
    $sh = imagesy($src);
    $maxDim = 1400;
    if ($sw > $maxDim || $sh > $maxDim) {
        $scale = $maxDim / max($sw, $sh);
        $nw = max(1, (int)round($sw * $scale));
        $nh = max(1, (int)round($sh * $scale));
    } else {
        $nw = $sw;
        $nh = $sh;
    }
    $dst = imagecreatetruecolor($nw, $nh);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $sw, $sh);
    imagedestroy($src);

    $fname = "{$prefix}_{$uid}_{$token}.jpg";
    $ok = @imagejpeg($dst, $dir . DIRECTORY_SEPARATOR . $fname, 85);
    imagedestroy($dst);
    if (!$ok) json_error('Không lưu được ảnh hồ sơ lên máy chủ.', 500);

    return '../assets/uploads/coach_apps/' . $fname;
}

if ($method === 'GET' && $action === 'status') {
    $st = $pdo->prepare(
        'SELECT a.*, r.Ho_Ten AS reviewerName
         FROM coach_applications a
         LEFT JOIN Nguoi_Dung r ON r.Ma_Nguoi_Dung = a.reviewed_by
         WHERE a.user_id = ?
         ORDER BY a.id DESC LIMIT 1'
    );
    $st->execute([$uid]);
    $row = $st->fetch();
    $latest = null;
    if ($row) {
        $latest = [
            'id' => (int)$row['id'],
            'specialties' => json_decode((string)$row['specialties_json'], true) ?: [],
            'quizScore' => (int)$row['quiz_score'],
            'certFiles' => json_decode((string)$row['cert_files_json'], true) ?: [],
            'portfolioPhotos' => json_decode((string)$row['portfolio_photos_json'], true) ?: [],
            'socialLinks' => json_decode((string)$row['social_links_json'], true) ?: [],
            'coachingPackages' => (string)$row['coaching_packages_text'],
            'experienceYears' => (int)$row['experience_years'],
            'bioSummary' => (string)($row['bio_summary'] ?? ''),
            'ethicsAgreed' => (int)$row['ethics_agreed'] === 1,
            'status' => (string)$row['status'],
            'rejectReason' => $row['reject_reason'],
            'reviewerName' => $row['reviewerName'],
            'reviewedAt' => $row['reviewed_at'],
            'createdAt' => $row['created_at'],
        ];
    }

    // Strip correct answers before sending quiz to frontend
    $publicQuiz = array_map(static fn($q) => [
        'id' => $q['id'],
        'topic' => $q['topic'],
        'question' => $q['question'],
        'options' => $q['options'],
    ], FG_COACH_QUIZ_BANK);

    json_ok([
        'isCoach' => $user['role'] === 'coach',
        'isAdmin' => $user['role'] === 'admin',
        'reputationScore' => $user['reputationScore'],
        'latestApplication' => $latest,
        'quizQuestions' => $publicQuiz,
        'minQuizPass' => 4,
    ]);
}

if ($method === 'POST' && $action === 'submit') {
    if ($user['role'] === 'coach') {
        json_error('Tài khoản của bạn đã là Coach / PT chính thức.', 422);
    }
    if ($user['role'] === 'admin') {
        json_error('Tài khoản Quản trị viên không cần nộp hồ sơ Coach.', 422);
    }

    $pend = $pdo->prepare('SELECT id FROM coach_applications WHERE user_id = ? AND status = "pending" LIMIT 1');
    $pend->execute([$uid]);
    if ($pend->fetch()) {
        json_error('Bạn đang có một hồ sơ đăng ký Coach chờ Admin phê duyệt. Vui lòng đợi kết quả trước khi nộp lại.', 409);
    }

    $body = read_json_body();
    $specialties = array_values(array_unique(array_filter(array_map(
        static fn($s) => mb_substr(trim((string)$s), 0, 60),
        is_array($body['specialties'] ?? null) ? $body['specialties'] : []
    ))));
    if (empty($specialties)) {
        json_error('Vui lòng chọn ít nhất 1 lĩnh vực chuyên môn (Giảm mỡ, Tăng cơ, Phục hồi...).', 422);
    }

    // Grade 5-question knowledge quiz strictly on server
    $answers = is_array($body['quizAnswers'] ?? null) ? $body['quizAnswers'] : [];
    if (count($answers) !== count(FG_COACH_QUIZ_BANK)) {
        json_error('Vui lòng hoàn thành đầy đủ cả 5 câu hỏi trắc nghiệm kiến thức chuyên môn.', 422);
    }
    $quizScore = 0;
    $gradedDetail = [];
    foreach (FG_COACH_QUIZ_BANK as $idx => $q) {
        $chosen = isset($answers[$idx]) ? (int)$answers[$idx] : -1;
        $isRight = ($chosen === $q['correct']);
        if ($isRight) $quizScore++;
        $gradedDetail[] = ['id' => $q['id'], 'chosen' => $chosen, 'correct' => $isRight];
    }
    if ($quizScore < 4) {
        json_error(
            "Bạn đạt {$quizScore}/5 câu trắc nghiệm kiến thức. Yêu cầu tối thiểu 4/5 câu đúng để đảm bảo chất lượng chuyên môn trước khi gửi hồ sơ duyệt!",
            422,
            ['quizScore' => $quizScore, 'minPass' => 4]
        );
    }

    // Validate & store certificates (JPG/PNG/WebP/PDF)
    $rawCerts = is_array($body['certFiles'] ?? null) ? $body['certFiles'] : [];
    if (empty($rawCerts) || count($rawCerts) > 4) {
        json_error('Vui lòng tải lên từ 1 đến 4 tệp chứng chỉ chuyên môn (NASM, ACE, ISSA hoặc khóa đào tạo – Ảnh/PDF).', 422);
    }
    $certUrls = [];
    foreach ($rawCerts as $i => $item) {
        $dataUrl = is_array($item) ? (string)($item['dataUrl'] ?? '') : (string)$item;
        $label = is_array($item) ? mb_substr(trim((string)($item['name'] ?? '')), 0, 120) : ('Chứng chỉ #' . ($i + 1));
        $url = fg_save_coach_app_file($dataUrl, $uid, 'cert', $i + 1, true);
        $certUrls[] = ['name' => $label ?: ('Chứng chỉ #' . ($i + 1)), 'url' => $url, 'isPdf' => str_ends_with($url, '.pdf')];
    }

    // Validate & store portfolio / Before-After photos
    $rawPortfolio = is_array($body['portfolioPhotos'] ?? null) ? $body['portfolioPhotos'] : [];
    if (empty($rawPortfolio) || count($rawPortfolio) > 4) {
        json_error('Vui lòng tải lên từ 1 đến 4 ảnh hồ sơ năng lực thực tế (ngoại hình kỷ luật / Case Study Before-After).', 422);
    }
    $portfolioUrls = [];
    foreach ($rawPortfolio as $i => $item) {
        $dataUrl = is_array($item) ? (string)($item['dataUrl'] ?? '') : (string)$item;
        $caption = is_array($item) ? mb_substr(trim((string)($item['caption'] ?? '')), 0, 140) : ('Hồ sơ năng lực #' . ($i + 1));
        $url = fg_save_coach_app_file($dataUrl, $uid, 'portfolio', $i + 1, false);
        $portfolioUrls[] = ['caption' => $caption ?: ('Ảnh năng lực #' . ($i + 1)), 'url' => $url];
    }

    // Validate social channels
    $rawSocial = is_array($body['socialLinks'] ?? null) ? $body['socialLinks'] : [];
    $cleanSocial = [];
    foreach (['tiktok', 'facebook', 'instagram'] as $net) {
        $val = trim((string)($rawSocial[$net] ?? ''));
        if ($val !== '') {
            if (!preg_match('#^https?://#i', $val)) $val = 'https://' . $val;
            if (!filter_var($val, FILTER_VALIDATE_URL)) {
                json_error("Đường dẫn {$net} không hợp lệ.", 422);
            }
            $cleanSocial[$net] = mb_substr($val, 0, 220);
        }
    }

    $packages = trim((string)($body['coachingPackages'] ?? ''));
    if (mb_strlen($packages) < 15) {
        json_error('Vui lòng mô tả rõ gói Coaching (1-1 / nhóm nhỏ / online) và định giá minh bạch (tối thiểu 15 ký tự).', 422);
    }
    $expYears = max(0, min(40, (int)($body['experienceYears'] ?? 1)));
    $bioSummary = mb_substr(trim((string)($body['bioSummary'] ?? '')), 0, 600);
    $ethicsAgreed = !empty($body['ethicsAgreed']);
    if (!$ethicsAgreed) {
        json_error('Bạn bắt buộc phải đọc và tích chọn Cam kết đạo đức nghề nghiệp Coach FlexGrown.', 422);
    }

    $pdo->prepare(
        'INSERT INTO coach_applications
         (user_id, specialties_json, quiz_score, quiz_answers_json, cert_files_json, portfolio_photos_json,
          social_links_json, coaching_packages_text, experience_years, bio_summary, ethics_agreed, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, "pending")'
    )->execute([
        $uid,
        json_encode($specialties, JSON_UNESCAPED_UNICODE),
        $quizScore,
        json_encode($gradedDetail, JSON_UNESCAPED_UNICODE),
        json_encode($certUrls, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        json_encode($portfolioUrls, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        json_encode($cleanSocial, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $packages,
        $expYears,
        $bioSummary !== '' ? $bioSummary : null,
    ]);

    $appId = (int)$pdo->lastInsertId();
    fg_log_activity($pdo, $user, 'coach', 'submit_coach_application', "Nộp hồ sơ đăng ký trở thành Coach/PT (#{$appId} · Test {$quizScore}/5 · " . implode(', ', $specialties) . ')');

    json_ok([
        'applicationId' => $appId,
        'quizScore' => $quizScore,
        'message' => "Đã gửi hồ sơ đăng ký Coach thành công (Điểm kiến thức: {$quizScore}/5)! Admin sẽ xem xét chứng chỉ và phê duyệt sớm nhất.",
    ], 201);
}

json_error('Hành động không hợp lệ.', 400);
