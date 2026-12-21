<?php
/**
 * FlexGrown – User "Bạn & Cài đặt" API
 * - Tổng quan cá nhân (Lịch tập tháng, Streak, Kỷ lục 1RM, Phục hồi nhóm cơ, Thành tích)
 * - Avatar (Upload & Resize PNG/JPG), Chỉnh sửa hồ sơ, Đổi mật khẩu, Cài đặt cá nhân, Xuất dữ liệu
 * - Số đo cơ thể chi tiết (So_Do_Co_The) & Ảnh tiến độ (Anh_Tien_Do)
 * - Xóa tài khoản tự phục vụ có xác thực OTP / Link qua Email (Xac_Thuc_Email + mailer.php)
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/mailer.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? 'overview';
$pdo = fg_db();
fg_ensure_account_schema($pdo);

// =========================================================================
// 1. PUBLIC TOKEN ENDPOINTS (Cho phép bấm link xác nhận xóa ngay từ Email)
// =========================================================================
if ($method === 'GET' && $action === 'check_delete_token') {
    $token = trim((string)($_GET['token'] ?? ''));
    if ($token === '' || strlen($token) < 20) {
        json_error('Liên kết xác nhận không hợp lệ.', 422);
    }
    $hash = hash('sha256', $token);
    $stmt = $pdo->prepare(
        'SELECT x.Ma_Xac_Thuc, x.Ma_Nguoi_Dung, x.Email, x.Het_Han_Luc, x.Da_Su_Dung,
                u.Ho_Ten AS name, r.Ten_Vai_Tro AS role
         FROM Xac_Thuc_Email x
         JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = x.Ma_Nguoi_Dung
         JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
         WHERE x.Token_Hash = ? AND x.Loai_Yeu_Cau = "delete_account"
         LIMIT 1'
    );
    $stmt->execute([$hash]);
    $row = $stmt->fetch();
    if (!$row) {
        json_error('Liên kết xác nhận không tồn tại hoặc tài khoản đã được xóa trước đó.', 404);
    }
    if ((int)$row['Da_Su_Dung'] === 1) {
        json_error('Liên kết xác nhận này đã được sử dụng.', 410);
    }
    if (strtotime((string)$row['Het_Han_Luc']) < time()) {
        json_error('Liên kết xác nhận đã hết hạn (quá 15 phút). Vui lòng tạo yêu cầu xóa mới trong mục Cài đặt.', 410);
    }
    json_ok([
        'valid' => true,
        'name' => $row['name'],
        'email' => $row['Email'],
        'role' => $row['role'],
        'expiresAt' => $row['Het_Han_Luc'],
    ]);
}

if ($method === 'POST' && $action === 'confirm_delete_account') {
    $body = read_json_body();
    $token = trim((string)($body['token'] ?? ''));
    $otp = preg_replace('/\D+/', '', (string)($body['otp'] ?? ''));

    $row = null;
    if ($token !== '') {
        $hash = hash('sha256', $token);
        $stmt = $pdo->prepare(
            'SELECT x.*, u.Ho_Ten AS name, r.Ten_Vai_Tro AS role
             FROM Xac_Thuc_Email x
             JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = x.Ma_Nguoi_Dung
             JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
             WHERE x.Token_Hash = ? AND x.Loai_Yeu_Cau = "delete_account" AND x.Da_Su_Dung = 0
             LIMIT 1'
        );
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        if (!$row) {
            json_error('Liên kết xác nhận không hợp lệ, đã sử dụng hoặc tài khoản đã bị xóa.', 404);
        }
    } elseif ($otp !== '') {
        $me = fg_require_auth($pdo);
        $stmt = $pdo->prepare(
            'SELECT x.*, u.Ho_Ten AS name, r.Ten_Vai_Tro AS role
             FROM Xac_Thuc_Email x
             JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = x.Ma_Nguoi_Dung
             JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
             WHERE x.Ma_Nguoi_Dung = ? AND x.Ma_OTP = ? AND x.Loai_Yeu_Cau = "delete_account" AND x.Da_Su_Dung = 0
             ORDER BY x.Ma_Xac_Thuc DESC LIMIT 1'
        );
        $stmt->execute([$me['id'], $otp]);
        $row = $stmt->fetch();
        if (!$row) {
            json_error('Mã xác nhận 6 số không chính xác hoặc đã hết hiệu lực.', 422);
        }
    } else {
        json_error('Vui lòng nhập mã xác nhận 6 số từ email hoặc mở liên kết xác nhận.', 422);
    }

    if (strtotime((string)$row['Het_Han_Luc']) < time()) {
        json_error('Mã / liên kết xác nhận đã hết hạn (quá 15 phút). Vui lòng yêu cầu gửi lại.', 410);
    }
    if ($row['role'] === 'admin') {
        json_error('Không thể tự xóa tài khoản Quản trị viên (Admin) tại đây.', 403);
    }

    $targetId = (int)$row['Ma_Nguoi_Dung'];
    $targetEmail = (string)$row['Email'];
    $targetName = (string)$row['name'];

    fg_cleanup_user_uploads($pdo, $targetId);
    $pdo->prepare('DELETE FROM Nguoi_Dung WHERE Ma_Nguoi_Dung = ?')->execute([$targetId]);
    fg_sync_coach_codes_json($pdo);
    fg_log_activity($pdo, ['id' => null, 'name' => $targetName, 'email' => $targetEmail, 'role' => $row['role']], 'account', 'self_delete_account', "Tự xác nhận OTP và xóa vĩnh viễn tài khoản ({$targetEmail})");

    // Destroy PHP session if currently logged into the deleted account
    if (isset($_SESSION['fg_user_id']) && (int)$_SESSION['fg_user_id'] === $targetId) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
    }

    json_ok([
        'deletedEmail' => $targetEmail,
        'deletedName' => $targetName,
        'message' => 'Xác nhận thành công! Tài khoản của bạn và toàn bộ dữ liệu liên quan đã được xóa vĩnh viễn.',
    ]);
}

// =========================================================================
// 2. AUTHENTICATED ENDPOINTS
// =========================================================================
$user = fg_require_auth($pdo);
$uid = $user['id'];

function fg_decode_image_upload(array $body, string $fileKey, string $base64Key, int $maxBytes): array {
    if (!empty($_FILES[$fileKey]) && is_uploaded_file($_FILES[$fileKey]['tmp_name'])) {
        $size = (int)$_FILES[$fileKey]['size'];
        if ($size <= 0 || $size > $maxBytes) {
            json_error('Dung lượng ảnh vượt quá giới hạn cho phép.', 422);
        }
        $raw = (string)file_get_contents($_FILES[$fileKey]['tmp_name']);
        return ['bytes' => $raw];
    }
    $dataUrl = (string)($body[$base64Key] ?? '');
    if (preg_match('/^data:image\/(?:jpeg|jpg|png|webp);base64,(.+)$/is', $dataUrl, $m)) {
        $raw = base64_decode(preg_replace('/\s+/', '', $m[1]), true);
        if ($raw === false || strlen($raw) === 0 || strlen($raw) > $maxBytes) {
            json_error('Ảnh không hợp lệ hoặc quá dung lượng cho phép.', 422);
        }
        return ['bytes' => $raw];
    }
    json_error('Vui lòng chọn tệp ảnh hợp lệ (JPG, PNG hoặc WebP).', 422);
}

// ---------- OVERVIEW ("Bạn" Hub – Lyfta-inspired stats + calendar + PR + recovery + achievements) ----------
if ($method === 'GET' && $action === 'overview') {
    $monthParam = (string)($_GET['month'] ?? date('Y-m'));
    if (!preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
        $monthParam = date('Y-m');
    }

    // Latest bio & goal
    $bStmt = $pdo->prepare(
        'SELECT Tuoi AS age, Chieu_Cao_Cm AS height, Can_Nang_Kg AS weight,
                Muc_Do_Van_Dong AS activityLevel, He_So_Van_Dong AS palFactor,
                BMI AS bmi, Phan_Loai_BMI AS bmiLabel, BMR AS bmr, TDEE AS tdee,
                Nuoc_Muc_Tieu_Ml AS water, Ngay_Cap_Nhat AS updatedAt
         FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = ?
         ORDER BY Ngay_Cap_Nhat DESC, Ma_Ho_So DESC LIMIT 1'
    );
    $bStmt->execute([$uid]);
    $bio = $bStmt->fetch() ?: null;

    $gStmt = $pdo->prepare(
        'SELECT Loai_Muc_Tieu AS goalType, Can_Nang_Muc_Tieu AS targetWeight,
                Calo_Muc_Tieu AS targetCalories, Ty_Le_Protein AS proteinPct,
                Ty_Le_Carb AS carbPct, Ty_Le_Fat AS fatPct
         FROM Muc_Tieu_The_Hinh WHERE Ma_Nguoi_Dung = ? AND Trang_Thai = 1
         ORDER BY Ma_Muc_Tieu DESC LIMIT 1'
    );
    $gStmt->execute([$uid]);
    $goal = $gStmt->fetch() ?: null;

    // Aggregate workout stats
    $wAgg = $pdo->prepare(
        'SELECT COUNT(DISTINCT nk.Ma_Buoi_Tap) AS totalSessions,
                COALESCE(SUM(ct.Thoi_Luong_Phut), 0) AS totalMinutes,
                COALESCE(SUM(ct.Total_Volume_Kg), 0) AS totalVolumeKg,
                COALESCE(SUM(ct.Calo_Tieu_Hao), 0) AS totalCaloriesBurned
         FROM Nhat_Ky_Tap_Luyen nk
         JOIN Chi_Tiet_Tap_Luyen ct ON ct.Ma_Buoi_Tap = nk.Ma_Buoi_Tap
         WHERE nk.Ma_Nguoi_Dung = ?'
    );
    $wAgg->execute([$uid]);
    $agg = $wAgg->fetch() ?: ['totalSessions' => 0, 'totalMinutes' => 0, 'totalVolumeKg' => 0, 'totalCaloriesBurned' => 0];

    // Workout dates in requested month
    $mStmt = $pdo->prepare(
        'SELECT nk.Ngay_Tap AS date, COUNT(ct.Ma_CT_Tap) AS exercises,
                COALESCE(SUM(ct.Thoi_Luong_Phut), 0) AS minutes,
                COALESCE(SUM(ct.Total_Volume_Kg), 0) AS volumeKg,
                COALESCE(SUM(ct.Calo_Tieu_Hao), 0) AS kcal
         FROM Nhat_Ky_Tap_Luyen nk
         JOIN Chi_Tiet_Tap_Luyen ct ON ct.Ma_Buoi_Tap = nk.Ma_Buoi_Tap
         WHERE nk.Ma_Nguoi_Dung = ? AND DATE_FORMAT(nk.Ngay_Tap, "%Y-%m") = ?
         GROUP BY nk.Ngay_Tap ORDER BY nk.Ngay_Tap ASC'
    );
    $mStmt->execute([$uid, $monthParam]);
    $calendarDays = $mStmt->fetchAll();

    // Weekly streak (consecutive ISO weeks with >= 1 workout)
    $wkStmt = $pdo->prepare(
        'SELECT DISTINCT YEARWEEK(Ngay_Tap, 1) AS yw FROM Nhat_Ky_Tap_Luyen WHERE Ma_Nguoi_Dung = ? ORDER BY yw DESC LIMIT 52'
    );
    $wkStmt->execute([$uid]);
    $weeksWorked = array_map('intval', $wkStmt->fetchAll(PDO::FETCH_COLUMN));
    $weeklyStreak = 0;
    $checkDt = new DateTimeImmutable('today');
    $curYW = (int)$checkDt->format('oW');
    if (!in_array($curYW, $weeksWorked, true)) {
        $checkDt = $checkDt->modify('-7 days');
    }
    while (in_array((int)$checkDt->format('oW'), $weeksWorked, true)) {
        $weeklyStreak++;
        $checkDt = $checkDt->modify('-7 days');
    }

    // Last 7 days workout chart (duration / volume / sessions)
    $chartStmt = $pdo->prepare(
        'SELECT nk.Ngay_Tap AS date,
                COUNT(ct.Ma_CT_Tap) AS setsLogged,
                COALESCE(SUM(ct.Thoi_Luong_Phut), 0) AS minutes,
                COALESCE(SUM(ct.Total_Volume_Kg), 0) AS volumeKg
         FROM Nhat_Ky_Tap_Luyen nk
         JOIN Chi_Tiet_Tap_Luyen ct ON ct.Ma_Buoi_Tap = nk.Ma_Buoi_Tap
         WHERE nk.Ma_Nguoi_Dung = ? AND nk.Ngay_Tap >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
         GROUP BY nk.Ngay_Tap ORDER BY nk.Ngay_Tap ASC'
    );
    $chartStmt->execute([$uid]);
    $chartMap = [];
    foreach ($chartStmt->fetchAll() as $cr) {
        $chartMap[$cr['date']] = $cr;
    }
    $weeklyChart = [];
    for ($i = 6; $i >= 0; $i--) {
        $d = (new DateTimeImmutable('today'))->modify("-{$i} days")->format('Y-m-d');
        $c = $chartMap[$d] ?? null;
        $weeklyChart[] = [
            'date' => $d,
            'label' => date('d/m', strtotime($d)),
            'minutes' => $c ? (int)round((float)$c['minutes']) : 0,
            'volumeKg' => $c ? (int)round((float)$c['volumeKg']) : 0,
            'sessions' => $c ? 1 : 0,
        ];
    }

    // Personal Records (1RM Epley per exercise – Lyfta #1 & #23)
    $prStmt = $pdo->prepare(
        'SELECT bt.Ma_Bai_Tap AS workoutId, bt.Ten_Bai_Tap AS name, nc.Ten_Nhom_Co AS muscleGroup,
                bt.Url_Hinh_Anh AS thumbnail,
                MAX(ct.Muc_Ta_Kg) AS maxWeightKg,
                MAX(ROUND(ct.Muc_Ta_Kg * (1 + ct.So_Rep / 30), 1)) AS est1RM,
                MAX(ct.So_Rep) AS maxReps,
                MAX(nk.Ngay_Tap) AS lastDate,
                COUNT(*) AS timesLogged
         FROM Chi_Tiet_Tap_Luyen ct
         JOIN Nhat_Ky_Tap_Luyen nk ON nk.Ma_Buoi_Tap = ct.Ma_Buoi_Tap
         JOIN Bai_Tap bt ON bt.Ma_Bai_Tap = ct.Ma_Bai_Tap
         JOIN Nhom_Co nc ON nc.Ma_Nhom_Co = bt.Ma_Nhom_Co
         WHERE nk.Ma_Nguoi_Dung = ?
         GROUP BY bt.Ma_Bai_Tap, bt.Ten_Bai_Tap, nc.Ten_Nhom_Co, bt.Url_Hinh_Anh
         ORDER BY est1RM DESC, timesLogged DESC LIMIT 10'
    );
    $prStmt->execute([$uid]);
    $personalRecords = $prStmt->fetchAll();

    // Muscle recovery (based on hours since last session per muscle group – Lyfta #15/#29)
    $mgAll = $pdo->query('SELECT Ma_Nhom_Co AS id, Ten_Nhom_Co AS name FROM Nhom_Co ORDER BY Ma_Nhom_Co ASC LIMIT 8')->fetchAll();
    $recStmt = $pdo->prepare(
        'SELECT bt.Ma_Nhom_Co AS mgId, MAX(ct.Thoi_Gian_Ghi) AS lastTrained
         FROM Chi_Tiet_Tap_Luyen ct
         JOIN Nhat_Ky_Tap_Luyen nk ON nk.Ma_Buoi_Tap = ct.Ma_Buoi_Tap
         JOIN Bai_Tap bt ON bt.Ma_Bai_Tap = ct.Ma_Bai_Tap
         WHERE nk.Ma_Nguoi_Dung = ?
         GROUP BY bt.Ma_Nhom_Co'
    );
    $recStmt->execute([$uid]);
    $lastTrainedMap = [];
    foreach ($recStmt->fetchAll() as $r) {
        $lastTrainedMap[(int)$r['mgId']] = (string)$r['lastTrained'];
    }
    $muscleRecovery = [];
    $nowTs = time();
    foreach ($mgAll as $mg) {
        $lt = $lastTrainedMap[(int)$mg['id']] ?? null;
        if (!$lt) {
            $pct = 100;
            $status = 'Sẵn sàng';
        } else {
            $hrs = max(0, ($nowTs - strtotime($lt)) / 3600);
            if ($hrs >= 48) { $pct = 100; $status = 'Sẵn sàng'; }
            elseif ($hrs >= 24) { $pct = (int)round(55 + (($hrs - 24) / 24) * 45); $status = 'Đang phục hồi'; }
            else { $pct = (int)round(25 + ($hrs / 24) * 30); $status = 'Mới tập'; }
        }
        $muscleRecovery[] = [
            'id' => (int)$mg['id'],
            'name' => $mg['name'],
            'recoveryPct' => $pct,
            'status' => $status,
            'lastTrained' => $lt,
        ];
    }

    // Achievements / Milestones (Lyfta #16/#30)
    $closedDays = (int)$pdo->query('SELECT COUNT(*) FROM Thong_Ke_Tien_Do WHERE Ma_Nguoi_Dung = ' . $uid . ' AND Da_Chot_Ngay = 1')->fetchColumn();
    $measCount = (int)$pdo->query('SELECT COUNT(*) FROM So_Do_Co_The WHERE Ma_Nguoi_Dung = ' . $uid)->fetchColumn();
    $photoCount = (int)$pdo->query('SELECT COUNT(*) FROM Anh_Tien_Do WHERE Ma_Nguoi_Dung = ' . $uid)->fetchColumn();
    $totalSessions = (int)$agg['totalSessions'];
    $totalVol = (float)$agg['totalVolumeKg'];

    $achievements = [
        ['key' => 'first_wk',  'icon' => 'fa-dumbbell',      'title' => 'Khởi động đầu tiên',  'desc' => 'Hoàn thành buổi tập đầu tiên',       'unlocked' => $totalSessions >= 1,  'progress' => min(1, $totalSessions) . '/1'],
        ['key' => 'three_wk',  'icon' => 'fa-fire',          'title' => 'Bắt nhịp đều đặn',    'desc' => 'Hoàn thành 3 buổi tập',              'unlocked' => $totalSessions >= 3,  'progress' => min(3, $totalSessions) . '/3'],
        ['key' => 'ten_wk',    'icon' => 'fa-trophy',        'title' => 'Chiến binh Gym',       'desc' => 'Hoàn thành 10 buổi tập',             'unlocked' => $totalSessions >= 10, 'progress' => min(10, $totalSessions) . '/10'],
        ['key' => 'vol_1k',    'icon' => 'fa-weight-hanging','title' => 'Nâng 1.000 kg',        'desc' => 'Tổng khối lượng tạ đạt 1.000 kg',    'unlocked' => $totalVol >= 1000,    'progress' => min(1000, (int)round($totalVol)) . '/1000 kg'],
        ['key' => 'vol_10k',   'icon' => 'fa-crown',         'title' => 'Lực sĩ 10 tấn',        'desc' => 'Tổng khối lượng tạ đạt 10.000 kg',   'unlocked' => $totalVol >= 10000,   'progress' => min(10000, (int)round($totalVol)) . '/10000 kg'],
        ['key' => 'close_day', 'icon' => 'fa-flag-checkered','title' => 'Kỷ luật chốt ngày',    'desc' => 'Chốt tổng kết ngày In/Out đầu tiên', 'unlocked' => $closedDays >= 1,     'progress' => min(1, $closedDays) . '/1'],
        ['key' => 'body_meas', 'icon' => 'fa-ruler',         'title' => 'Theo dõi số đo',       'desc' => 'Ghi nhận ít nhất 1 lần số đo cơ thể','unlocked' => $measCount >= 1,      'progress' => min(1, $measCount) . '/1'],
        ['key' => 'photo_1',   'icon' => 'fa-camera',        'title' => 'Lưu giữ thay đổi',     'desc' => 'Tải lên ảnh tiến độ đầu tiên',       'unlocked' => $photoCount >= 1,     'progress' => min(1, $photoCount) . '/1'],
    ];

    // Measurements list
    $msStmt = $pdo->prepare(
        'SELECT Ma_So_Do AS id, Ngay_Do AS date, Phan_Tram_Mo AS bodyFat,
                Vong_Co_Cm AS neck, Vai_Cm AS shoulder, Nguc_Cm AS chest,
                Vong_Eo_Cm AS waist, Hong_Cm AS hip,
                Bap_Tay_Trai_Cm AS leftArm, Bap_Tay_Phai_Cm AS rightArm,
                Dui_Trai_Cm AS leftThigh, Dui_Phai_Cm AS rightThigh,
                Bap_Chan_Cm AS calf, Ghi_Chu AS note
         FROM So_Do_Co_The WHERE Ma_Nguoi_Dung = ?
         ORDER BY Ngay_Do DESC, Ma_So_Do DESC LIMIT 20'
    );
    $msStmt->execute([$uid]);
    $measurements = $msStmt->fetchAll();

    // Progress photos list
    $phStmt = $pdo->prepare(
        'SELECT Ma_Anh AS id, Url_Anh AS imageUrl, Ngay_Chup AS date,
                Can_Nang_Kg AS weightKg, Ghi_Chu AS note
         FROM Anh_Tien_Do WHERE Ma_Nguoi_Dung = ?
         ORDER BY Ngay_Chup DESC, Ma_Anh DESC LIMIT 24'
    );
    $phStmt->execute([$uid]);
    $progressPhotos = $phStmt->fetchAll();

    // Water reminder
    $wrStmt = $pdo->prepare(
        'SELECT TIME_FORMAT(Gio_Bat_Dau, "%H:%i") AS startTime,
                TIME_FORMAT(Gio_Ket_Thuc, "%H:%i") AS endTime,
                Chu_Ky_Phut AS intervalMin, Trang_Thai_Bat AS enabled
         FROM Cau_Hinh_Nhac_Nuoc WHERE Ma_Nguoi_Dung = ? LIMIT 1'
    );
    $wrStmt->execute([$uid]);
    $waterReminder = $wrStmt->fetch() ?: ['startTime' => '07:30', 'endTime' => '21:30', 'intervalMin' => 90, 'enabled' => 1];

    // Pending delete verification?
    $pdStmt = $pdo->prepare(
        'SELECT Ma_Xac_Thuc AS id, Het_Han_Luc AS expiresAt
         FROM Xac_Thuc_Email
         WHERE Ma_Nguoi_Dung = ? AND Loai_Yeu_Cau = "delete_account" AND Da_Su_Dung = 0 AND Het_Han_Luc > NOW()
         ORDER BY Ma_Xac_Thuc DESC LIMIT 1'
    );
    $pdStmt->execute([$uid]);
    $pendingDelete = $pdStmt->fetch() ?: null;

    $streaks = fg_compute_workout_streaks($pdo, $uid);
    $unlockedCount = count(array_filter($achievements, static fn($a) => !empty($a['unlocked'])));
    $requiredForCoach = count($achievements); // 8/8 thành tích
    $coachPromotion = [
        'unlockedCount' => $unlockedCount,
        'requiredCount' => $requiredForCoach,
        'eligible' => ($unlockedCount >= $requiredForCoach),
        'alreadyCoach' => in_array($user['role'], ['coach', 'admin'], true),
        'title' => $user['title'] ?? null,
        'rewardTitle' => 'Chiến binh FlexGrown · Master 8/8',
        'rewardCoachCode' => $user['rewardCoachCode'] ?? null,
    ];

    json_ok([
        'user' => $user,
        'bio' => $bio,
        'goal' => $goal,
        'month' => $monthParam,
        'stats' => [
            'totalSessions' => $totalSessions,
            'totalMinutes' => (int)round((float)$agg['totalMinutes']),
            'totalVolumeKg' => (int)round($totalVol),
            'totalCaloriesBurned' => (int)round((float)$agg['totalCaloriesBurned']),
            'weeklyStreak' => $weeklyStreak,
            'dayStreak' => $streaks['dayStreak'],
            'bestDayStreak' => $streaks['bestDayStreak'],
            'prCount' => count($personalRecords),
            'monthSessions' => count($calendarDays),
        ],
        'calendarDays' => $calendarDays,
        'weeklyChart' => $weeklyChart,
        'personalRecords' => $personalRecords,
        'muscleRecovery' => $muscleRecovery,
        'achievements' => $achievements,
        'coachPromotion' => $coachPromotion,
        'measurements' => $measurements,
        'progressPhotos' => $progressPhotos,
        'waterReminder' => $waterReminder,
        'pendingDelete' => $pendingDelete,
        'smtpConfigured' => (fg_env('SMTP_HOST', '') !== '' && fg_env('SMTP_USER', '') !== '' && fg_env('SMTP_PASS', '') !== ''),
    ]);
}

// ---------- PREVIEW LOCAL MAIL (Owner or Admin only) ----------
if ($method === 'GET' && $action === 'preview_mail') {
    $mailId = (int)($_GET['id'] ?? 0);
    if ($mailId <= 0) json_error('Thiếu mã email.', 422);
    $stmt = $pdo->prepare('SELECT * FROM Lich_Su_Email_He_Thong WHERE Ma_Email = ? LIMIT 1');
    $stmt->execute([$mailId]);
    $m = $stmt->fetch();
    if (!$m) json_error('Không tìm thấy email.', 404);
    if ($user['role'] !== 'admin' && strtolower((string)$m['Email_Nhan']) !== strtolower($user['email'])) {
        json_error('Bạn không có quyền xem email này.', 403);
    }
    json_ok([
        'mail' => [
            'id' => (int)$m['Ma_Email'],
            'toEmail' => $m['Email_Nhan'],
            'toName' => $m['Ten_Nguoi_Nhan'],
            'type' => $m['Loai_Email'],
            'subject' => $m['Tieu_De'],
            'reason' => $m['Ly_Do'],
            'deliveryMode' => $m['Trang_Thai_Gui'],
            'error' => $m['Chi_Tiet_Loi'],
            'sentAt' => $m['Ngay_Gui'],
            'html' => $m['Noi_Dung_Html'],
        ],
    ]);
}

// ---------- EXPORT PERSONAL DATA (JSON – Lyfta #12) ----------
if ($method === 'GET' && $action === 'export_data') {
    $bios = $pdo->prepare('SELECT * FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = ? ORDER BY Ngay_Cap_Nhat DESC');
    $bios->execute([$uid]);
    $meas = $pdo->prepare('SELECT * FROM So_Do_Co_The WHERE Ma_Nguoi_Dung = ? ORDER BY Ngay_Do DESC');
    $meas->execute([$uid]);
    $sums = $pdo->prepare('SELECT * FROM Thong_Ke_Tien_Do WHERE Ma_Nguoi_Dung = ? ORDER BY Ngay_Ghi_Nhan DESC LIMIT 90');
    $sums->execute([$uid]);
    json_ok([
        'exportedAt' => date('c'),
        'user' => $user,
        'biometricsHistory' => $bios->fetchAll(),
        'bodyMeasurements' => $meas->fetchAll(),
        'dailySummaries' => $sums->fetchAll(),
    ]);
}

$body = read_json_body();

// ---------- UPLOAD AVATAR ----------
if ($method === 'POST' && $action === 'upload_avatar') {
    $upload = fg_decode_image_upload($body, 'avatar', 'imageBase64', 3 * 1024 * 1024);
    $src = @imagecreatefromstring($upload['bytes']);
    if (!$src) {
        json_error('Không đọc được nội dung ảnh. Hãy thử ảnh JPG hoặc PNG khác.', 422);
    }
    $sw = imagesx($src);
    $sh = imagesy($src);
    $side = min($sw, $sh);
    $sx = (int)floor(($sw - $side) / 2);
    $sy = (int)floor(($sh - $side) / 2);

    $dst = imagecreatetruecolor(320, 320);
    imagealphablending($dst, false);
    imagesavealpha($dst, true);
    $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
    imagefilledrectangle($dst, 0, 0, 320, 320, $transparent);
    imagecopyresampled($dst, $src, 0, 0, $sx, $sy, 320, 320, $side, $side);
    imagedestroy($src);

    $dir = FG_ROOT . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'avatars';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);

    // Delete old custom avatar if any
    $old = (string)($user['avatarUrl'] ?? '');
    if ($old !== '' && str_contains($old, 'assets/images/avatars/')) {
        $oldPath = FG_ROOT . DIRECTORY_SEPARATOR . str_replace(['../', '/'], ['', DIRECTORY_SEPARATOR], $old);
        if (is_file($oldPath)) @unlink($oldPath);
    }

    $fname = 'avatar_' . $uid . '_' . time() . '.png';
    $saved = @imagepng($dst, $dir . DIRECTORY_SEPARATOR . $fname, 6);
    imagedestroy($dst);
    if (!$saved) {
        json_error('Không lưu được file ảnh đại diện lên thư mục máy chủ.', 500);
    }

    $relUrl = '../assets/images/avatars/' . $fname;
    $pdo->prepare('UPDATE Nguoi_Dung SET Avatar_Url = ? WHERE Ma_Nguoi_Dung = ?')->execute([$relUrl, $uid]);
    $freshUser = fg_current_user($pdo);
    fg_log_activity($pdo, $freshUser, 'account', 'upload_avatar', 'Cập nhật ảnh đại diện (Avatar) mới');

    json_ok([
        'avatarUrl' => $relUrl,
        'user' => $freshUser,
        'message' => 'Đã cập nhật ảnh đại diện (Avatar) thành công!',
    ]);
}

if ($method === 'POST' && $action === 'remove_avatar') {
    $old = (string)($user['avatarUrl'] ?? '');
    if ($old !== '' && str_contains($old, 'assets/images/avatars/')) {
        $oldPath = FG_ROOT . DIRECTORY_SEPARATOR . str_replace(['../', '/'], ['', DIRECTORY_SEPARATOR], $old);
        if (is_file($oldPath)) @unlink($oldPath);
    }
    $pdo->prepare('UPDATE Nguoi_Dung SET Avatar_Url = NULL WHERE Ma_Nguoi_Dung = ?')->execute([$uid]);
    fg_log_activity($pdo, $user, 'account', 'remove_avatar', 'Gỡ ảnh đại diện về mặc định');
    json_ok([
        'user' => fg_current_user($pdo),
        'message' => 'Đã gỡ ảnh đại diện về mặc định.',
    ]);
}

// ---------- UPDATE PROFILE (Tên, Ngày sinh, Giới tính, Tiểu sử) ----------
if ($method === 'POST' && $action === 'update_profile') {
    $name = trim((string)($body['name'] ?? ''));
    $gender = ((string)($body['gender'] ?? 'Nam') === 'Nữ' || (string)($body['gender'] ?? '') === 'female') ? 'Nữ' : 'Nam';
    $birthDate = trim((string)($body['birthDate'] ?? ''));
    $bioText = mb_substr(trim((string)($body['bioText'] ?? '')), 0, 280);
    $specialty = mb_substr(trim((string)($body['specialty'] ?? '')), 0, 160);

    if (mb_strlen($name) < 2) {
        json_error('Họ tên phải có ít nhất 2 ký tự.', 422);
    }
    if ($birthDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $birthDate)) {
        json_error('Định dạng ngày sinh không hợp lệ (YYYY-MM-DD).', 422);
    }

    $pdo->prepare(
        'UPDATE Nguoi_Dung
         SET Ho_Ten = ?, Gioi_Tinh = ?, Ngay_Sinh = ?, Tieu_Su = ?, Chuyen_Mon = COALESCE(?, Chuyen_Mon)
         WHERE Ma_Nguoi_Dung = ?'
    )->execute([
        $name,
        $gender,
        $birthDate !== '' ? $birthDate : null,
        $bioText !== '' ? $bioText : null,
        ($user['role'] === 'coach' && $specialty !== '') ? $specialty : null,
        $uid,
    ]);

    $updatedProfile = fg_current_user($pdo);
    fg_log_activity($pdo, $updatedProfile, 'account', 'update_profile', "Cập nhật hồ sơ cá nhân ({$name})");
    json_ok([
        'user' => $updatedProfile,
        'message' => 'Đã cập nhật thông tin hồ sơ thành công!',
    ]);
}

// ---------- CHANGE PASSWORD ----------
if ($method === 'POST' && $action === 'change_password') {
    $cur = (string)($body['currentPassword'] ?? '');
    $newPw = (string)($body['newPassword'] ?? '');
    $confirm = (string)($body['confirmPassword'] ?? '');

    if ($cur === '' || $newPw === '') {
        json_error('Vui lòng nhập đầy đủ mật khẩu hiện tại và mật khẩu mới.', 422);
    }
    if (strlen($newPw) < 6 || !preg_match('/[a-zA-Z]/', $newPw) || !preg_match('/\d/', $newPw)) {
        json_error('Mật khẩu mới cần tối thiểu 6 ký tự, gồm cả chữ cái và chữ số.', 422);
    }
    if ($newPw !== $confirm) {
        json_error('Xác nhận mật khẩu mới không khớp.', 422);
    }

    $hashStmt = $pdo->prepare('SELECT Mat_Khau_Hash FROM Nguoi_Dung WHERE Ma_Nguoi_Dung = ? LIMIT 1');
    $hashStmt->execute([$uid]);
    $storedHash = (string)$hashStmt->fetchColumn();
    if (!password_verify($cur, $storedHash)) {
        json_error('Mật khẩu hiện tại không chính xác.', 401);
    }

    $newHash = password_hash($newPw, PASSWORD_BCRYPT, ['cost' => 10]);
    $pdo->prepare('UPDATE Nguoi_Dung SET Mat_Khau_Hash = ? WHERE Ma_Nguoi_Dung = ?')->execute([$newHash, $uid]);
    fg_log_activity($pdo, $user, 'account', 'change_password', 'Đổi mật khẩu tài khoản trong phần Cài đặt');
    json_ok(['message' => 'Đã đổi mật khẩu thành công!']);
}

// ---------- UPDATE PREFERENCES (Đơn vị đo, Ngày đầu tuần, Giờ chốt ngày) ----------
if ($method === 'POST' && $action === 'update_preferences') {
    $unitSystem = (($body['unitSystem'] ?? 'metric') === 'imperial') ? 'imperial' : 'metric';
    $weekStart = (($body['weekStart'] ?? 'mon') === 'sun') ? 'sun' : 'mon';
    $cutoff = trim((string)($body['cutoffTime'] ?? '22:00'));
    if (!preg_match('/^\d{2}:\d{2}$/', $cutoff)) $cutoff = '22:00';

    $pdo->prepare(
        'UPDATE Nguoi_Dung SET Don_Vi_Do = ?, Ngay_Dau_Tuan = ?, Gio_Chot_Ngay = ? WHERE Ma_Nguoi_Dung = ?'
    )->execute([$unitSystem, $weekStart, $cutoff . ':00', $uid]);

    if (isset($body['waterReminderEnabled'])) {
        $enabled = !empty($body['waterReminderEnabled']) ? 1 : 0;
        $pdo->prepare(
            'INSERT INTO Cau_Hinh_Nhac_Nuoc (Ma_Nguoi_Dung, Gio_Bat_Dau, Gio_Ket_Thuc, Chu_Ky_Phut, Trang_Thai_Bat)
             VALUES (?, "07:30:00", "21:30:00", 90, ?)
             ON DUPLICATE KEY UPDATE Trang_Thai_Bat = VALUES(Trang_Thai_Bat)'
        )->execute([$uid, $enabled]);
    }

    json_ok([
        'user' => fg_current_user($pdo),
        'message' => 'Đã lưu tùy chọn cài đặt cá nhân!',
    ]);
}

// ---------- BODY MEASUREMENTS CRUD (Lyfta "Số đo") ----------
if ($method === 'POST' && $action === 'save_measurement') {
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($body['date'] ?? '')) ? (string)$body['date'] : date('Y-m-d');
    $numOrNull = static function ($v): ?float {
        if ($v === '' || $v === null) return null;
        $f = (float)$v;
        return ($f > 0 && $f < 500) ? round($f, 1) : null;
    };

    $vals = [
        $uid,
        $date,
        $numOrNull($body['bodyFat'] ?? null),
        $numOrNull($body['neck'] ?? null),
        $numOrNull($body['shoulder'] ?? null),
        $numOrNull($body['chest'] ?? null),
        $numOrNull($body['waist'] ?? null),
        $numOrNull($body['hip'] ?? null),
        $numOrNull($body['leftArm'] ?? null),
        $numOrNull($body['rightArm'] ?? null),
        $numOrNull($body['leftThigh'] ?? null),
        $numOrNull($body['rightThigh'] ?? null),
        $numOrNull($body['calf'] ?? null),
        mb_substr(trim((string)($body['note'] ?? '')), 0, 240) ?: null,
    ];

    $hasAnyMetric = false;
    for ($i = 2; $i <= 12; $i++) {
        if ($vals[$i] !== null) { $hasAnyMetric = true; break; }
    }
    if (!$hasAnyMetric) {
        json_error('Vui lòng nhập ít nhất 1 chỉ số số đo cơ thể (VD: Vòng eo, % mỡ, Ngực, Bắp tay...).', 422);
    }

    $pdo->prepare(
        'INSERT INTO So_Do_Co_The
         (Ma_Nguoi_Dung, Ngay_Do, Phan_Tram_Mo, Vong_Co_Cm, Vai_Cm, Nguc_Cm, Vong_Eo_Cm, Hong_Cm,
          Bap_Tay_Trai_Cm, Bap_Tay_Phai_Cm, Dui_Trai_Cm, Dui_Phai_Cm, Bap_Chan_Cm, Ghi_Chu)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute($vals);
    fg_log_activity($pdo, $user, 'profile', 'save_measurement', 'Ghi nhận số đo cơ thể ngày ' . date('d/m/Y', strtotime($date)));

    json_ok(['id' => (int)$pdo->lastInsertId(), 'message' => 'Đã ghi nhận số đo cơ thể thành công!'], 201);
}

if ($method === 'DELETE' && $action === 'delete_measurement') {
    $id = (int)($_GET['id'] ?? 0);
    $pdo->prepare('DELETE FROM So_Do_Co_The WHERE Ma_So_Do = ? AND Ma_Nguoi_Dung = ?')->execute([$id, $uid]);
    json_ok(['message' => 'Đã xóa bản ghi số đo cơ thể.']);
}

// ---------- PROGRESS PHOTOS CRUD (Lyfta "Ảnh thay đổi") ----------
if ($method === 'POST' && $action === 'upload_progress_photo') {
    $upload = fg_decode_image_upload($body, 'photo', 'imageBase64', 6 * 1024 * 1024);
    $src = @imagecreatefromstring($upload['bytes']);
    if (!$src) json_error('Không đọc được tệp ảnh tiến độ.', 422);

    $sw = imagesx($src);
    $sh = imagesy($src);
    $maxDim = 1200;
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

    $dir = FG_ROOT . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'progress';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);

    $fname = 'prog_' . $uid . '_' . time() . '_' . substr(bin2hex(random_bytes(2)), 0, 4) . '.jpg';
    $saved = @imagejpeg($dst, $dir . DIRECTORY_SEPARATOR . $fname, 86);
    imagedestroy($dst);
    if (!$saved) json_error('Không lưu được ảnh tiến độ lên máy chủ.', 500);

    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($body['date'] ?? '')) ? (string)$body['date'] : date('Y-m-d');
    $weightKg = (isset($body['weightKg']) && $body['weightKg'] !== '') ? round((float)$body['weightKg'], 2) : null;
    $note = mb_substr(trim((string)($body['note'] ?? '')), 0, 240) ?: null;
    $relUrl = '../assets/images/progress/' . $fname;

    $pdo->prepare(
        'INSERT INTO Anh_Tien_Do (Ma_Nguoi_Dung, Url_Anh, Ngay_Chup, Can_Nang_Kg, Ghi_Chu) VALUES (?, ?, ?, ?, ?)'
    )->execute([$uid, $relUrl, $date, $weightKg, $note]);
    fg_log_activity($pdo, $user, 'profile', 'upload_progress_photo', 'Tải lên ảnh tiến độ vóc dáng ngày ' . date('d/m/Y', strtotime($date)));

    json_ok(['id' => (int)$pdo->lastInsertId(), 'imageUrl' => $relUrl, 'message' => 'Đã lưu ảnh tiến độ vóc dáng!'], 201);
}

if ($method === 'DELETE' && $action === 'delete_progress_photo') {
    $id = (int)($_GET['id'] ?? 0);
    $st = $pdo->prepare('SELECT Url_Anh FROM Anh_Tien_Do WHERE Ma_Anh = ? AND Ma_Nguoi_Dung = ? LIMIT 1');
    $st->execute([$id, $uid]);
    $url = (string)($st->fetchColumn() ?: '');
    if ($url !== '' && str_contains($url, 'assets/images/progress/')) {
        $p = FG_ROOT . DIRECTORY_SEPARATOR . str_replace(['../', '/'], ['', DIRECTORY_SEPARATOR], $url);
        if (is_file($p)) @unlink($p);
    }
    $pdo->prepare('DELETE FROM Anh_Tien_Do WHERE Ma_Anh = ? AND Ma_Nguoi_Dung = ?')->execute([$id, $uid]);
    json_ok(['message' => 'Đã xóa ảnh tiến độ.']);
}

// ---------- CLAIM 8/8 ACHIEVEMENT REWARD (Danh hiệu + Personal Coach Key) ----------
if ($method === 'POST' && $action === 'claim_coach_reward') {
    $agg = $pdo->query(
        'SELECT COUNT(DISTINCT nk.Ma_Buoi_Tap) AS totalSessions,
                COALESCE(SUM(ct.Total_Volume_Kg), 0) AS totalVolumeKg
         FROM Nhat_Ky_Tap_Luyen nk
         LEFT JOIN Chi_Tiet_Tap_Luyen ct ON ct.Ma_Buoi_Tap = nk.Ma_Buoi_Tap
         WHERE nk.Ma_Nguoi_Dung = ' . $uid
    )->fetch();
    $closedDays = (int)$pdo->query('SELECT COUNT(*) FROM Thong_Ke_Tien_Do WHERE Ma_Nguoi_Dung = ' . $uid . ' AND Da_Chot_Ngay = 1')->fetchColumn();
    $measCount = (int)$pdo->query('SELECT COUNT(*) FROM So_Do_Co_The WHERE Ma_Nguoi_Dung = ' . $uid)->fetchColumn();
    $photoCount = (int)$pdo->query('SELECT COUNT(*) FROM Anh_Tien_Do WHERE Ma_Nguoi_Dung = ' . $uid)->fetchColumn();
    $totalSessions = (int)$agg['totalSessions'];
    $totalVol = (float)$agg['totalVolumeKg'];

    $checks = [
        $totalSessions >= 1,
        $totalSessions >= 3,
        $totalSessions >= 10,
        $totalVol >= 1000,
        $totalVol >= 10000,
        $closedDays >= 1,
        $measCount >= 1,
        $photoCount >= 1,
    ];
    $unlocked = count(array_filter($checks));
    if ($unlocked < 8) {
        json_error("Bạn mới mở khóa {$unlocked}/8 thành tích. Hãy hoàn thành đủ 8/8 thành tích để nhận Danh hiệu & Mã Coach Key đặc quyền!", 422);
    }

    $rewardTitle = 'Chiến binh FlexGrown · Master 8/8';
    $code = (string)($user['rewardCoachCode'] ?? '');
    if ($code === '') {
        $code = 'FG-MASTER-' . $uid . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        $pdo->prepare(
            'INSERT INTO Ma_Thanh_Vien_Coach (Ma_Coach, Mo_Ta, So_Lan_Toi_Da, So_Lan_Da_Dung, Trang_Thai)
             VALUES (?, ?, 1, 0, 1)'
        )->execute([$code, "Mã Coach đặc quyền thưởng 8/8 thành tích cho {$user['name']}"]);
        $pdo->prepare('UPDATE Nguoi_Dung SET Danh_Hieu = ?, Ma_Coach_Thuong = ? WHERE Ma_Nguoi_Dung = ?')
            ->execute([$rewardTitle, $code, $uid]);
        fg_sync_coach_codes_json($pdo);
        fg_log_activity($pdo, $user, 'account', 'claim_coach_reward', "Mở khóa đủ 8/8 thành tích · Nhận danh hiệu '{$rewardTitle}' & Coach Key {$code}");
    } elseif (empty($user['title'])) {
        $pdo->prepare('UPDATE Nguoi_Dung SET Danh_Hieu = ? WHERE Ma_Nguoi_Dung = ?')->execute([$rewardTitle, $uid]);
    }

    json_ok([
        'title' => $rewardTitle,
        'coachCode' => $code,
        'user' => fg_current_user($pdo),
        'message' => "Chúc mừng! Bạn đã nhận danh hiệu \"{$rewardTitle}\" và Mã Coach Key cá nhân: {$code}",
    ]);
}

// ---------- UPGRADE USER -> COACH USING COACH KEY ----------
if ($method === 'POST' && $action === 'upgrade_to_coach') {
    if ($user['role'] === 'admin') {
        json_error('Tài khoản Admin không cần chuyển vai trò Coach.', 422);
    }
    if ($user['role'] === 'coach') {
        json_error('Tài khoản của bạn đã là Coach / PT chính thức rồi!', 422);
    }

    $code = strtoupper(trim((string)($body['coachCode'] ?? ($user['rewardCoachCode'] ?? ''))));
    $specialty = mb_substr(trim((string)($body['specialty'] ?? '')), 0, 160);
    if ($specialty === '') $specialty = 'Huấn luyện viên cá nhân (PT)';

    $check = fg_validate_and_consume_coach_code($pdo, $code, $uid);
    if (!$check['valid']) {
        json_error($check['reason'], 422);
    }

    $newTitle = !empty($user['title']) ? $user['title'] : 'Coach / PT Chính thức';
    $pdo->prepare(
        'UPDATE Nguoi_Dung SET Ma_Vai_Tro = 2, Chuyen_Mon = ?, Danh_Hieu = COALESCE(Danh_Hieu, ?) WHERE Ma_Nguoi_Dung = ?'
    )->execute([$specialty, $newTitle, $uid]);

    $fresh = fg_current_user($pdo);
    fg_log_activity($pdo, $fresh, 'coach', 'upgrade_to_coach', "Thăng cấp thành công từ User lên Coach / PT bằng mã {$check['code']} (Chuyên môn: {$specialty})");

    json_ok([
        'user' => $fresh,
        'code' => $check['code'],
        'message' => 'Chúc mừng thăng cấp Coach / PT thành công! Huy hiệu Coach đã gắn vào Avatar và bạn đã xuất hiện trên Bảng xếp hạng Coach.',
    ]);
}

// ---------- REQUEST SELF-DELETE ACCOUNT (Send Verify OTP & Link via Email) ----------
if ($method === 'POST' && $action === 'request_delete_account') {
    if ($user['role'] === 'admin') {
        json_error('Tài khoản Quản trị viên (Admin) không hỗ trợ tự xóa tại mục này.', 403);
    }

    // Mark old unused requests as used
    $pdo->prepare('UPDATE Xac_Thuc_Email SET Da_Su_Dung = 1 WHERE Ma_Nguoi_Dung = ? AND Loai_Yeu_Cau = "delete_account" AND Da_Su_Dung = 0')
        ->execute([$uid]);

    $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $rawToken = bin2hex(random_bytes(24));
    $tokenHash = hash('sha256', $rawToken);
    $expiresAt = date('Y-m-d H:i:s', time() + 15 * 60);

    $pdo->prepare(
        'INSERT INTO Xac_Thuc_Email (Ma_Nguoi_Dung, Email, Loai_Yeu_Cau, Ma_OTP, Token_Hash, Het_Han_Luc, Da_Su_Dung)
         VALUES (?, ?, "delete_account", ?, ?, ?, 0)'
    )->execute([$uid, $user['email'], $otp, $tokenHash, $expiresAt]);

    $verifyUrl = fg_app_base_url() . '/pages/verify-delete.html?token=' . urlencode($rawToken);
    $subject = '[FlexGrown] Xác nhận yêu cầu xóa vĩnh viễn tài khoản';
    $html = fg_build_delete_verify_email($user['name'], $otp, $verifyUrl);

    $mailRes = fg_send_system_mail(
        $pdo,
        $user['email'],
        $user['name'],
        'delete_verify',
        $subject,
        $html,
        'Người dùng tự yêu cầu xóa tài khoản',
        $uid
    );
    fg_log_activity($pdo, $user, 'account', 'request_delete_account', "Yêu cầu gửi OTP xác nhận xóa tài khoản tới {$user['email']}");

    $msg = $mailRes['sent']
        ? "Đã gửi mã OTP 6 số xác nhận xóa tài khoản tới {$user['email']}. Vui lòng kiểm tra Hộp thư đến (hoặc mục Thư rác/Spam)."
        : "Đã tạo email xác nhận gửi tới {$user['email']} (chưa gửi được SMTP nên đã lưu vào Hộp thư Local để bạn xem ngay).";

    json_ok([
        'email' => $user['email'],
        'expiresMinutes' => 15,
        'deliveryMode' => $mailRes['deliveryMode'],
        'mailId' => $mailRes['mailId'],
        'mailError' => $mailRes['error'],
        'message' => $msg,
    ]);
}

json_error('Hành động không hợp lệ.', 400);
