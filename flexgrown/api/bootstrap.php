<?php
/**
 * FlexGrown – PHP 8 Core Bootstrap (DB, .env, Auth Session, Helpers, Formula Engine)
 */
declare(strict_types=1);

// Prevent PHP notices/warnings from corrupting JSON responses on WampServer
ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

// Load .env helper
function fg_load_env_file(string $path): array {
    $vars = [];
    if (!is_file($path)) return $vars;
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) return $vars;
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $vars[trim($k)] = trim($v, " \t\n\r\0\x0B\"'");
    }
    return $vars;
}

define('FG_ROOT', dirname(__DIR__));
$FG_ENV = fg_load_env_file(FG_ROOT . DIRECTORY_SEPARATOR . '.env');
// Fallback silently to server/.env ONLY if GEMINI_API_KEY in root .env is empty
if (empty($FG_ENV['GEMINI_API_KEY'])) {
    $legacyEnv = fg_load_env_file(FG_ROOT . DIRECTORY_SEPARATOR . 'server' . DIRECTORY_SEPARATOR . '.env');
    if (!empty($legacyEnv['GEMINI_API_KEY'])) {
        $FG_ENV['GEMINI_API_KEY'] = $legacyEnv['GEMINI_API_KEY'];
    }
}

date_default_timezone_set($FG_ENV['APP_TIMEZONE'] ?? 'Asia/Ho_Chi_Minh');

function fg_env(string $key, string $default = ''): string {
    global $FG_ENV;
    if (isset($FG_ENV[$key]) && $FG_ENV[$key] !== '') return $FG_ENV[$key];
    $sys = getenv($key);
    return ($sys !== false && $sys !== '') ? (string)$sys : $default;
}

// Start JSON API headers & secure session
if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
}

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    $savePath = session_save_path();
    if (!$savePath || !is_writable($savePath)) {
        session_save_path(sys_get_temp_dir());
    }
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_name('FLEXGROWN_SID');
    session_set_cookie_params([
        'lifetime' => 86400 * 7,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function json_ok(array $data = [], int $status = 200): never {
    http_response_code($status);
    echo json_encode(array_merge(['ok' => true], $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_error(string $message, int $status = 400, array $extra = []): never {
    http_response_code($status);
    echo json_encode(array_merge(['ok' => false, 'error' => $message], $extra), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function read_json_body(): array {
    $raw = file_get_contents('php://input');
    if (!$raw) return [];
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

// Singleton PDO connection
function fg_db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    $host = fg_env('DB_HOST', '127.0.0.1');
    $port = fg_env('DB_PORT', '3306');
    $name = fg_env('DB_NAME', 'flexgrown_db');
    $user = fg_env('DB_USER', 'root');
    $pass = fg_env('DB_PASS', '');

    try {
        $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        return $pdo;
    } catch (PDOException $e) {
        $msg = 'Không kết nối được cơ sở dữ liệu MySQL (`' . $name . '`). Hãy kiểm tra WampServer đã bật (icon màu xanh) và đã import file `database/database_flexgrown.sql` vào phpMyAdmin.';
        json_error($msg, 503, ['code' => 'DB_UNAVAILABLE', 'detail' => fg_env('APP_ENV') === 'local' ? $e->getMessage() : null]);
    }
}

// Auto-migrate account settings, body measurements, progress photos & email verification tables
function fg_ensure_account_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `Nguoi_Dung`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('Avatar_Url', $cols, true)) {
            $pdo->exec("ALTER TABLE `Nguoi_Dung` ADD COLUMN `Avatar_Url` VARCHAR(255) DEFAULT NULL AFTER `Ngay_Sinh`");
        }
        if (!in_array('Tieu_Su', $cols, true)) {
            $pdo->exec("ALTER TABLE `Nguoi_Dung` ADD COLUMN `Tieu_Su` VARCHAR(300) DEFAULT NULL AFTER `Avatar_Url`");
        }
        if (!in_array('Don_Vi_Do', $cols, true)) {
            $pdo->exec("ALTER TABLE `Nguoi_Dung` ADD COLUMN `Don_Vi_Do` ENUM('metric','imperial') NOT NULL DEFAULT 'metric' AFTER `Gio_Chot_Ngay`");
        }
        if (!in_array('Ngay_Dau_Tuan', $cols, true)) {
            $pdo->exec("ALTER TABLE `Nguoi_Dung` ADD COLUMN `Ngay_Dau_Tuan` ENUM('mon','sun') NOT NULL DEFAULT 'mon' AFTER `Don_Vi_Do`");
        }
        if (!in_array('Lan_Dang_Nhap_Cuoi', $cols, true)) {
            $pdo->exec("ALTER TABLE `Nguoi_Dung` ADD COLUMN `Lan_Dang_Nhap_Cuoi` DATETIME DEFAULT NULL AFTER `Ngay_Tao`");
        }
        if (!in_array('Danh_Hieu', $cols, true)) {
            $pdo->exec("ALTER TABLE `Nguoi_Dung` ADD COLUMN `Danh_Hieu` VARCHAR(120) DEFAULT NULL AFTER `Chuyen_Mon`");
        }
        if (!in_array('Ma_Coach_Thuong', $cols, true)) {
            $pdo->exec("ALTER TABLE `Nguoi_Dung` ADD COLUMN `Ma_Coach_Thuong` VARCHAR(40) DEFAULT NULL AFTER `Danh_Hieu`");
        }

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `So_Do_Co_The` (
              `Ma_So_Do` INT NOT NULL AUTO_INCREMENT,
              `Ma_Nguoi_Dung` INT NOT NULL,
              `Ngay_Do` DATE NOT NULL,
              `Phan_Tram_Mo` DECIMAL(4,1) DEFAULT NULL,
              `Vong_Co_Cm` DECIMAL(5,1) DEFAULT NULL,
              `Vai_Cm` DECIMAL(5,1) DEFAULT NULL,
              `Nguc_Cm` DECIMAL(5,1) DEFAULT NULL,
              `Vong_Eo_Cm` DECIMAL(5,1) DEFAULT NULL,
              `Hong_Cm` DECIMAL(5,1) DEFAULT NULL,
              `Bap_Tay_Trai_Cm` DECIMAL(5,1) DEFAULT NULL,
              `Bap_Tay_Phai_Cm` DECIMAL(5,1) DEFAULT NULL,
              `Dui_Trai_Cm` DECIMAL(5,1) DEFAULT NULL,
              `Dui_Phai_Cm` DECIMAL(5,1) DEFAULT NULL,
              `Bap_Chan_Cm` DECIMAL(5,1) DEFAULT NULL,
              `Ghi_Chu` VARCHAR(255) DEFAULT NULL,
              `Ngay_Tao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`Ma_So_Do`),
              KEY `idx_sdct_user_date` (`Ma_Nguoi_Dung`, `Ngay_Do`),
              CONSTRAINT `fk_sdct_nd` FOREIGN KEY (`Ma_Nguoi_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `Anh_Tien_Do` (
              `Ma_Anh` INT NOT NULL AUTO_INCREMENT,
              `Ma_Nguoi_Dung` INT NOT NULL,
              `Url_Anh` VARCHAR(255) NOT NULL,
              `Ngay_Chup` DATE NOT NULL,
              `Can_Nang_Kg` DECIMAL(5,2) DEFAULT NULL,
              `Ghi_Chu` VARCHAR(255) DEFAULT NULL,
              `Ngay_Tao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`Ma_Anh`),
              KEY `idx_atd_user_date` (`Ma_Nguoi_Dung`, `Ngay_Chup`),
              CONSTRAINT `fk_atd_nd` FOREIGN KEY (`Ma_Nguoi_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `Xac_Thuc_Email` (
              `Ma_Xac_Thuc` INT NOT NULL AUTO_INCREMENT,
              `Ma_Nguoi_Dung` INT NOT NULL,
              `Email` VARCHAR(150) NOT NULL,
              `Loai_Yeu_Cau` ENUM('delete_account','reset_password') NOT NULL DEFAULT 'delete_account',
              `Ma_OTP` VARCHAR(10) NOT NULL,
              `Token_Hash` VARCHAR(128) NOT NULL,
              `Het_Han_Luc` DATETIME NOT NULL,
              `Da_Su_Dung` TINYINT(1) NOT NULL DEFAULT 0,
              `Ngay_Tao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`Ma_Xac_Thuc`),
              KEY `idx_xte_user` (`Ma_Nguoi_Dung`, `Loai_Yeu_Cau`),
              KEY `idx_xte_token` (`Token_Hash`),
              CONSTRAINT `fk_xte_nd` FOREIGN KEY (`Ma_Nguoi_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        // Ensure existing Xac_Thuc_Email ENUM supports reset_password
        $colInfo = $pdo->query("SHOW COLUMNS FROM `Xac_Thuc_Email` LIKE 'Loai_Yeu_Cau'")->fetch();
        if ($colInfo && !str_contains((string)($colInfo['Type'] ?? ''), 'reset_password')) {
            $pdo->exec("ALTER TABLE `Xac_Thuc_Email` MODIFY COLUMN `Loai_Yeu_Cau` ENUM('delete_account','reset_password') NOT NULL DEFAULT 'delete_account'");
        }

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `Lich_Su_Email_He_Thong` (
              `Ma_Email` INT NOT NULL AUTO_INCREMENT,
              `Email_Nhan` VARCHAR(150) NOT NULL,
              `Ten_Nguoi_Nhan` VARCHAR(120) DEFAULT NULL,
              `Loai_Email` VARCHAR(40) NOT NULL,
              `Tieu_De` VARCHAR(220) NOT NULL,
              `Noi_Dung_Html` MEDIUMTEXT NOT NULL,
              `Ly_Do` TEXT DEFAULT NULL,
              `Trang_Thai_Gui` VARCHAR(30) NOT NULL DEFAULT 'local_outbox',
              `Chi_Tiet_Loi` VARCHAR(255) DEFAULT NULL,
              `Nguoi_Thuc_Hien_Id` INT DEFAULT NULL,
              `Ngay_Gui` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`Ma_Email`),
              KEY `idx_lse_email` (`Email_Nhan`, `Ngay_Gui`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `Lich_Su_Hoat_Dong` (
              `Ma_Hoat_Dong` INT NOT NULL AUTO_INCREMENT,
              `Ma_Nguoi_Dung` INT DEFAULT NULL,
              `Ho_Ten` VARCHAR(120) NOT NULL,
              `Email` VARCHAR(150) NOT NULL,
              `Vai_Tro` VARCHAR(20) NOT NULL DEFAULT 'user',
              `Nhom_Hoat_Dong` VARCHAR(40) NOT NULL,
              `Hanh_Dong` VARCHAR(80) NOT NULL,
              `Mo_Ta` VARCHAR(255) NOT NULL,
              `Dia_Chi_IP` VARCHAR(45) DEFAULT NULL,
              `Thoi_Gian` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`Ma_Hoat_Dong`),
              KEY `idx_lshd_time` (`Thoi_Gian`),
              KEY `idx_lshd_role_time` (`Vai_Tro`, `Thoi_Gian`),
              KEY `idx_lshd_user_time` (`Ma_Nguoi_Dung`, `Thoi_Gian`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // One-time backfill from existing real DB records if activity table is freshly created & empty
        $actCount = (int)$pdo->query("SELECT COUNT(*) FROM `Lich_Su_Hoat_Dong`")->fetchColumn();
        if ($actCount === 0) {
            fg_backfill_initial_activity_logs($pdo);
        }

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `Danh_Gia_Coach` (
              `Ma_Danh_Gia` INT NOT NULL AUTO_INCREMENT,
              `Ma_Coach` INT NOT NULL,
              `Ma_Nguoi_Danh_Gia` INT NOT NULL,
              `So_Sao` TINYINT NOT NULL,
              `Tieu_De` VARCHAR(160) DEFAULT NULL,
              `Noi_Dung` TEXT NOT NULL,
              `Tags_Json` VARCHAR(255) DEFAULT NULL,
              `Url_Anh` VARCHAR(255) DEFAULT NULL,
              `Ngay_Tao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `Ngay_Cap_Nhat` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`Ma_Danh_Gia`),
              KEY `idx_dgc_coach` (`Ma_Coach`, `Ngay_Tao`),
              KEY `idx_dgc_author` (`Ma_Nguoi_Danh_Gia`),
              CONSTRAINT `fk_dgc_coach` FOREIGN KEY (`Ma_Coach`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE,
              CONSTRAINT `fk_dgc_author` FOREIGN KEY (`Ma_Nguoi_Danh_Gia`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // One-time seed sample Coach reviews if table is freshly created & empty
        $revCount = (int)$pdo->query("SELECT COUNT(*) FROM `Danh_Gia_Coach`")->fetchColumn();
        if ($revCount === 0) {
            fg_seed_initial_coach_reviews($pdo);
        }
    } catch (Throwable $e) {
        // Ignore if schema check fails transiently
    }
}

function fg_seed_initial_coach_reviews(PDO $pdo): void {
    try {
        $coaches = $pdo->query(
            'SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name FROM Nguoi_Dung u
             JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
             WHERE r.Ten_Vai_Tro = "coach" AND u.Trang_Thai = 1 ORDER BY u.Ma_Nguoi_Dung ASC LIMIT 3'
        )->fetchAll();
        $users = $pdo->query(
            'SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name FROM Nguoi_Dung u
             JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
             WHERE r.Ten_Vai_Tro = "user" AND u.Trang_Thai = 1 ORDER BY u.Ma_Nguoi_Dung ASC LIMIT 2'
        )->fetchAll();
        if (empty($coaches) || empty($users)) return;

        $ins = $pdo->prepare(
            'INSERT INTO Danh_Gia_Coach (Ma_Coach, Ma_Nguoi_Danh_Gia, So_Sao, Tieu_De, Noi_Dung, Tags_Json, Url_Anh)
             VALUES (?, ?, ?, ?, ?, ?, NULL)'
        );
        $c1 = (int)$coaches[0]['id'];
        $u1 = (int)$users[0]['id'];
        $ins->execute([
            $c1, $u1, 5,
            'Sửa kỹ thuật Bench Press & Squat rất chi tiết',
            'Theo thực đơn tăng cơ và bài tập chuẩn của Coach Minh được 3 tuần, mức tạ đẩy ngực lên rõ rệt và không còn đau vai nữa. Rất tận tâm theo sát tiến độ mỗi ngày!',
            json_encode(['Sửa form chuẩn', 'Giáo án hiệu quả', 'Tận tâm'], JSON_UNESCAPED_UNICODE),
        ]);
        if (isset($coaches[1])) {
            $c2 = (int)$coaches[1]['id'];
            $ins->execute([
                $c2, $u1, 5,
                'Thực đơn Việt Nam dễ ăn, giảm mỡ không mệt',
                'Các thực đơn gợi ý món Việt của Coach Lan cực kỳ thực tế cho sinh viên/dân văn phòng, dễ tính Calo & Macro mà vẫn ăn ngon miệng mỗi ngày.',
                json_encode(['Thực đơn dễ ăn', 'Giữ lửa tốt', 'Tận tâm'], JSON_UNESCAPED_UNICODE),
            ]);
            // Coach-to-Coach peer review
            $ins->execute([
                $c1, $c2, 5,
                'Chuyên môn Hypertrophy vững, kỷ luật tập luyện cao',
                'Đánh giá cao các bài tập chuẩn hóa METs và giáo án tăng sức mạnh của Coach Minh — rất bài bản và an toàn cho người mới bắt đầu.',
                json_encode(['Sửa form chuẩn', 'Giữ lửa tốt'], JSON_UNESCAPED_UNICODE),
            ]);
        }
    } catch (Throwable $e) {
        // Non-fatal
    }
}

/**
 * Compute daily & weekly workout streaks from Nhat_Ky_Tap_Luyen
 */
function fg_compute_workout_streaks(PDO $pdo, int $userId): array {
    $st = $pdo->prepare(
        'SELECT DISTINCT Ngay_Tap FROM Nhat_Ky_Tap_Luyen
         WHERE Ma_Nguoi_Dung = ? AND Tong_Calo_Tieu_Hao > 0
         ORDER BY Ngay_Tap DESC LIMIT 180'
    );
    $st->execute([$userId]);
    $dates = $st->fetchAll(PDO::FETCH_COLUMN);
    if (!$dates) {
        return ['dayStreak' => 0, 'bestDayStreak' => 0, 'weekStreak' => 0, 'lastWorkoutDate' => null];
    }

    $dateSet = array_flip($dates);
    $today = new DateTimeImmutable('today');
    $yesterday = $today->modify('-1 day');

    // Current consecutive day streak (counts if trained today or yesterday)
    $dayStreak = 0;
    $cursor = isset($dateSet[$today->format('Y-m-d')])
        ? $today
        : (isset($dateSet[$yesterday->format('Y-m-d')]) ? $yesterday : null);
    while ($cursor !== null && isset($dateSet[$cursor->format('Y-m-d')])) {
        $dayStreak++;
        $cursor = $cursor->modify('-1 day');
    }

    // Best consecutive day streak
    $asc = array_reverse($dates);
    $best = 0;
    $run = 0;
    $prevTs = null;
    foreach ($asc as $dStr) {
        $ts = strtotime($dStr);
        if ($prevTs !== null && ($ts - $prevTs) === 86400) {
            $run++;
        } else {
            $run = 1;
        }
        if ($run > $best) $best = $run;
        $prevTs = $ts;
    }

    // Weekly streak (consecutive ISO weeks with >= 1 session)
    $weekSet = [];
    foreach ($dates as $dStr) {
        $weekSet[date('o-W', strtotime($dStr))] = true;
    }
    $weekStreak = 0;
    $wCur = new DateTimeImmutable('monday this week');
    for ($w = 0; $w < 52; $w++) {
        $key = $wCur->format('o-W');
        if (isset($weekSet[$key])) {
            $weekStreak++;
            $wCur = $wCur->modify('-7 days');
        } elseif ($w === 0) {
            $wCur = $wCur->modify('-7 days');
        } else {
            break;
        }
    }

    return [
        'dayStreak' => $dayStreak,
        'bestDayStreak' => $best,
        'weekStreak' => $weekStreak,
        'lastWorkoutDate' => (string)$dates[0],
    ];
}

/**
 * Compute Coach Competitive Rank Score & Tier (Stars + Reviews + Workout Streak + Students)
 */
function fg_compute_coach_rank(float $avgRating, int $reviewCount, int $dayStreak, int $totalSessions, int $studentCount): array {
    // Bayesian weighted star score (0..65 pts) prevents 1 review from unfairly beating many 4.9★ reviews
    $priorMean = 4.0;
    $priorWeight = 2.0;
    $bayesian = $reviewCount > 0
        ? (($avgRating * $reviewCount) + ($priorMean * $priorWeight)) / ($reviewCount + $priorWeight)
        : 0.0;
    $starPts = $reviewCount > 0 ? round(($bayesian / 5.0) * 65.0, 1) : 25.0;
    $volumePts = round(min(15.0, $reviewCount * 3.0), 1);
    $streakPts = round(min(14.0, $dayStreak * 2.0) + min(6.0, $studentCount * 1.5 + min(3.0, $totalSessions * 0.3)), 1);
    $score = round(min(100.0, $starPts + $volumePts + $streakPts), 1);

    if ($score >= 82.0 || ($avgRating >= 4.8 && $reviewCount >= 3 && $dayStreak >= 5)) {
        $tier = ['key' => 'diamond', 'label' => 'Hạng Kim Cương', 'short' => 'Kim Cương', 'icon' => 'fa-gem', 'color' => 'cyan'];
    } elseif ($score >= 68.0 || ($avgRating >= 4.5 && $reviewCount >= 2)) {
        $tier = ['key' => 'gold', 'label' => 'Hạng Vàng', 'short' => 'Vàng', 'icon' => 'fa-crown', 'color' => 'amber'];
    } elseif ($score >= 54.0 || $reviewCount >= 1) {
        $tier = ['key' => 'silver', 'label' => 'Hạng Bạc', 'short' => 'Bạc', 'icon' => 'fa-medal', 'color' => 'slate'];
    } else {
        $tier = ['key' => 'bronze', 'label' => 'Hạng Đồng', 'short' => 'Đồng', 'icon' => 'fa-shield-halved', 'color' => 'orange'];
    }

    return [
        'score' => $score,
        'starPts' => $starPts,
        'volumePts' => $volumePts,
        'streakPts' => $streakPts,
        'tier' => $tier,
    ];
}

function fg_client_ip(): string {
    $raw = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    $first = trim(explode(',', $raw)[0]);
    if ($first === '::1' || $first === '') return '127.0.0.1';
    return substr($first, 0, 45);
}

/**
 * Record web activity of Coach & User for Admin Activity History
 */
function fg_log_activity(PDO $pdo, ?array $actor, string $category, string $action, string $description, bool $includeAdmin = false): void {
    if (!$actor) return;
    $role = strtolower((string)($actor['role'] ?? 'user'));
    if (!$includeAdmin && $role === 'admin') return;
    try {
        fg_ensure_account_schema($pdo);
        $uid = isset($actor['id']) && (int)$actor['id'] > 0 ? (int)$actor['id'] : null;
        $name = mb_substr(trim((string)($actor['name'] ?? 'Thành viên')), 0, 120);
        $email = mb_substr(trim((string)($actor['email'] ?? '')), 0, 150);
        $desc = mb_substr(trim($description), 0, 250);
        $pdo->prepare(
            'INSERT INTO Lich_Su_Hoat_Dong
             (Ma_Nguoi_Dung, Ho_Ten, Email, Vai_Tro, Nhom_Hoat_Dong, Hanh_Dong, Mo_Ta, Dia_Chi_IP)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$uid, $name, $email, $role, $category, $action, $desc, fg_client_ip()]);
    } catch (Throwable $e) {
        // Never block main user action if activity logging fails
    }
}

function fg_backfill_initial_activity_logs(PDO $pdo): void {
    try {
        $ins = $pdo->prepare(
            'INSERT INTO Lich_Su_Hoat_Dong
             (Ma_Nguoi_Dung, Ho_Ten, Email, Vai_Tro, Nhom_Hoat_Dong, Hanh_Dong, Mo_Ta, Dia_Chi_IP, Thoi_Gian)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        // 1. Existing registrations & last logins of Coach & User
        $users = $pdo->query(
            'SELECT u.Ma_Nguoi_Dung, u.Ho_Ten, u.Email, r.Ten_Vai_Tro AS role, u.Ngay_Tao, u.Lan_Dang_Nhap_Cuoi
             FROM Nguoi_Dung u JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
             WHERE r.Ten_Vai_Tro IN ("user","coach") ORDER BY u.Ma_Nguoi_Dung ASC'
        )->fetchAll();
        foreach ($users as $u) {
            $roleLabel = $u['role'] === 'coach' ? 'Coach / PT' : 'Người dùng';
            $ins->execute([$u['Ma_Nguoi_Dung'], $u['Ho_Ten'], $u['Email'], $u['role'], 'auth', 'register', "Đăng ký tài khoản {$roleLabel}", '127.0.0.1', $u['Ngay_Tao']]);
            if (!empty($u['Lan_Dang_Nhap_Cuoi'])) {
                $ins->execute([$u['Ma_Nguoi_Dung'], $u['Ho_Ten'], $u['Email'], $u['role'], 'auth', 'login', "Đăng nhập hệ thống ({$roleLabel})", '127.0.0.1', $u['Lan_Dang_Nhap_Cuoi']]);
            }
        }

        // 2. Existing Coach meal plans
        $plans = $pdo->query(
            'SELECT td.Ten_Thuc_Don, td.Tong_Calo_Du_Kien, td.Ngay_Tao, u.Ma_Nguoi_Dung, u.Ho_Ten, u.Email, r.Ten_Vai_Tro AS role
             FROM Thuc_Don_Goi_Y td
             JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = td.Ma_Coach
             JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
             WHERE r.Ten_Vai_Tro = "coach" ORDER BY td.Ma_Thuc_Don DESC LIMIT 10'
        )->fetchAll();
        foreach ($plans as $p) {
            $ins->execute([$p['Ma_Nguoi_Dung'], $p['Ho_Ten'], $p['Email'], 'coach', 'coach', 'coach_save_meal_plan', "Biên soạn thực đơn gợi ý: {$p['Ten_Thuc_Don']} ({$p['Tong_Calo_Du_Kien']} kcal)", '127.0.0.1', $p['Ngay_Tao']]);
        }

        // 3. Recent biometrics updates
        $bios = $pdo->query(
            'SELECT h.Can_Nang_Kg, h.BMI, h.TDEE, h.Ngay_Cap_Nhat, u.Ma_Nguoi_Dung, u.Ho_Ten, u.Email, r.Ten_Vai_Tro AS role
             FROM Ho_So_Sinh_Trac_Hoc h
             JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = h.Ma_Nguoi_Dung
             JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
             WHERE r.Ten_Vai_Tro IN ("user","coach") ORDER BY h.Ngay_Cap_Nhat DESC LIMIT 8'
        )->fetchAll();
        foreach ($bios as $b) {
            $ins->execute([$b['Ma_Nguoi_Dung'], $b['Ho_Ten'], $b['Email'], $b['role'], 'profile', 'save_bio', "Cập nhật sinh trắc học ({$b['Can_Nang_Kg']} kg · BMI {$b['BMI']} · TDEE " . round((float)$b['TDEE']) . " kcal)", '127.0.0.1', $b['Ngay_Cap_Nhat']]);
        }

        // 4. Recent meals & workouts
        $meals = $pdo->query(
            'SELECT ct.Ten_Mon_Ghi_Nhan, ct.Calo_Quy_Doi, nk.Loai_Bua, ct.Thoi_Gian_Ghi, u.Ma_Nguoi_Dung, u.Ho_Ten, u.Email, r.Ten_Vai_Tro AS role
             FROM Chi_Tiet_Bua_An ct
             JOIN Nhat_Ky_An_Uong nk ON nk.Ma_Nhat_Ky_An = ct.Ma_Nhat_Ky_An
             JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = nk.Ma_Nguoi_Dung
             JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
             WHERE r.Ten_Vai_Tro IN ("user","coach") ORDER BY ct.Ma_CT_Bua_An DESC LIMIT 8'
        )->fetchAll();
        foreach ($meals as $m) {
            $ins->execute([$m['Ma_Nguoi_Dung'], $m['Ho_Ten'], $m['Email'], $m['role'], 'tracking', 'log_meal', "Ghi nhận bữa ăn: {$m['Ten_Mon_Ghi_Nhan']} (" . round((float)$m['Calo_Quy_Doi']) . " kcal)", '127.0.0.1', $m['Thoi_Gian_Ghi']]);
        }

        $wos = $pdo->query(
            'SELECT bt.Ten_Bai_Tap, ct.So_Set, ct.So_Rep, ct.Calo_Tieu_Hao, ct.Thoi_Gian_Ghi, u.Ma_Nguoi_Dung, u.Ho_Ten, u.Email, r.Ten_Vai_Tro AS role
             FROM Chi_Tiet_Tap_Luyen ct
             JOIN Nhat_Ky_Tap_Luyen nk ON nk.Ma_Buoi_Tap = ct.Ma_Buoi_Tap
             JOIN Bai_Tap bt ON bt.Ma_Bai_Tap = ct.Ma_Bai_Tap
             JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = nk.Ma_Nguoi_Dung
             JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
             WHERE r.Ten_Vai_Tro IN ("user","coach") ORDER BY ct.Ma_CT_Tap DESC LIMIT 8'
        )->fetchAll();
        foreach ($wos as $w) {
            $ins->execute([$w['Ma_Nguoi_Dung'], $w['Ho_Ten'], $w['Email'], $w['role'], 'tracking', 'log_workout', "Ghi nhận tập luyện: {$w['Ten_Bai_Tap']} ({$w['So_Set']}×{$w['So_Rep']} · " . round((float)$w['Calo_Tieu_Hao']) . " kcal)", '127.0.0.1', $w['Thoi_Gian_Ghi']]);
        }
    } catch (Throwable $e) {
        // Non-fatal
    }
}

// Current logged-in user (refreshed from DB to ensure role/status is always accurate)
function fg_current_user(?PDO $pdo = null): ?array {
    if (empty($_SESSION['fg_user_id'])) return null;
    $uid = (int)$_SESSION['fg_user_id'];
    $pdo = $pdo ?? fg_db();
    fg_ensure_account_schema($pdo);
    $stmt = $pdo->prepare(
        'SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name, u.Email AS email,
                r.Ten_Vai_Tro AS role, u.Ma_Vai_Tro AS roleId,
                u.Gioi_Tinh AS gender, u.Ngay_Sinh AS birthDate,
                u.Avatar_Url AS avatarUrl, u.Tieu_Su AS bioText,
                u.Ma_Coach_Phu_Trach AS coachId, u.Chuyen_Mon AS specialty,
                u.Danh_Hieu AS title, u.Ma_Coach_Thuong AS rewardCoachCode,
                TIME_FORMAT(u.Gio_Chot_Ngay, "%H:%i") AS cutoffTime,
                u.Don_Vi_Do AS unitSystem, u.Ngay_Dau_Tuan AS weekStart,
                u.Trang_Thai AS active, u.Ngay_Tao AS createdAt,
                u.Lan_Dang_Nhap_Cuoi AS lastLoginAt
         FROM Nguoi_Dung u
         JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
         WHERE u.Ma_Nguoi_Dung = ? LIMIT 1'
    );
    $stmt->execute([$uid]);
    $user = $stmt->fetch();
    if (!$user || (int)$user['active'] !== 1) {
        unset($_SESSION['fg_user_id']);
        return null;
    }
    $user['id'] = (int)$user['id'];
    $user['roleId'] = (int)$user['roleId'];
    $user['active'] = (int)$user['active'] === 1;
    $user['coachId'] = $user['coachId'] !== null ? (int)$user['coachId'] : null;
    return $user;
}

// Helper: delete uploaded avatar & progress photos for a user before deleting account
function fg_cleanup_user_uploads(PDO $pdo, int $userId): void {
    try {
        $u = $pdo->prepare('SELECT Avatar_Url FROM Nguoi_Dung WHERE Ma_Nguoi_Dung = ?');
        $u->execute([$userId]);
        $av = (string)($u->fetchColumn() ?: '');
        if ($av !== '' && str_contains($av, 'assets/images/avatars/')) {
            $p = FG_ROOT . DIRECTORY_SEPARATOR . str_replace(['../', '/'], ['', DIRECTORY_SEPARATOR], $av);
            if (is_file($p)) @unlink($p);
        }
        $ps = $pdo->prepare('SELECT Url_Anh FROM Anh_Tien_Do WHERE Ma_Nguoi_Dung = ?');
        $ps->execute([$userId]);
        foreach ($ps->fetchAll(PDO::FETCH_COLUMN) as $img) {
            $imgStr = (string)$img;
            if ($imgStr !== '' && str_contains($imgStr, 'assets/images/progress/')) {
                $p = FG_ROOT . DIRECTORY_SEPARATOR . str_replace(['../', '/'], ['', DIRECTORY_SEPARATOR], $imgStr);
                if (is_file($p)) @unlink($p);
            }
        }
    } catch (Throwable $e) {
        // Non-fatal file cleanup
    }
}

function fg_require_auth(?PDO $pdo = null): array {
    $u = fg_current_user($pdo);
    if (!$u) json_error('Vui lòng đăng nhập để tiếp tục.', 401, ['code' => 'UNAUTHENTICATED']);
    return $u;
}

function fg_require_role(array $allowedRoles, ?PDO $pdo = null): array {
    $u = fg_require_auth($pdo);
    if (!in_array($u['role'], $allowedRoles, true)) {
        json_error('Bạn không có quyền thực hiện thao tác này.', 403, ['code' => 'FORBIDDEN']);
    }
    return $u;
}

// ---------- Coach Codes Sync (DB <-> config/coach_codes.json) ----------
function fg_coach_codes_path(): string {
    return FG_ROOT . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'coach_codes.json';
}

function fg_sync_coach_codes_json(PDO $pdo): void {
    try {
        $rows = $pdo->query(
            'SELECT c.Ma_Coach AS code, c.Mo_Ta AS description, c.So_Lan_Toi_Da AS maxUses,
                    c.So_Lan_Da_Dung AS usedCount, c.Trang_Thai AS active, u.Email AS assignedEmail
             FROM Ma_Thanh_Vien_Coach c
             LEFT JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = c.Ma_Nguoi_Dung_Su_Dung
             ORDER BY c.Ma_Code_Id ASC'
        )->fetchAll();

        $payload = [
            'updatedAt' => date('c'),
            'note' => 'Danh sách Mã thành viên Coach/PT hợp lệ đồng bộ tự động với bảng Ma_Thanh_Vien_Coach trong MySQL.',
            'codes' => array_map(static fn($r) => [
                'code' => $r['code'],
                'description' => $r['description'],
                'maxUses' => (int)$r['maxUses'],
                'usedCount' => (int)$r['usedCount'],
                'active' => (int)$r['active'] === 1,
                'assignedEmail' => $r['assignedEmail'],
            ], $rows),
        ];
        @file_put_contents(
            fg_coach_codes_path(),
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    } catch (Throwable $e) {
        // Non-fatal if filesystem is read-only
    }
}

function fg_validate_and_consume_coach_code(PDO $pdo, string $rawCode, int $userId): array {
    $code = strtoupper(trim($rawCode));
    if ($code === '') {
        return ['valid' => false, 'reason' => 'Bạn chưa nhập Mã thành viên Coach.'];
    }

    // Check DB first
    $stmt = $pdo->prepare('SELECT * FROM Ma_Thanh_Vien_Coach WHERE UPPER(Ma_Coach) = ? LIMIT 1');
    $stmt->execute([$code]);
    $row = $stmt->fetch();

    // If not in DB, check config/coach_codes.json in case admin added a code directly to file
    if (!$row && is_file(fg_coach_codes_path())) {
        $json = json_decode((string)file_get_contents(fg_coach_codes_path()), true);
        if (isset($json['codes']) && is_array($json['codes'])) {
            foreach ($json['codes'] as $item) {
                if (strtoupper(trim((string)($item['code'] ?? ''))) === $code) {
                    $ins = $pdo->prepare(
                        'INSERT INTO Ma_Thanh_Vien_Coach (Ma_Coach, Mo_Ta, So_Lan_Toi_Da, So_Lan_Da_Dung, Trang_Thai)
                         VALUES (?, ?, ?, ?, ?)'
                    );
                    $ins->execute([
                        $code,
                        (string)($item['description'] ?? 'Đồng bộ từ coach_codes.json'),
                        max(1, (int)($item['maxUses'] ?? 1)),
                        max(0, (int)($item['usedCount'] ?? 0)),
                        !empty($item['active']) ? 1 : 0,
                    ]);
                    $stmt->execute([$code]);
                    $row = $stmt->fetch();
                    break;
                }
            }
        }
    }

    if (!$row) {
        return ['valid' => false, 'reason' => 'Mã thành viên Coach không tồn tại trong hệ thống.'];
    }
    if ((int)$row['Trang_Thai'] !== 1) {
        return ['valid' => false, 'reason' => 'Mã thành viên Coach này đã bị vô hiệu hóa.'];
    }
    if ((int)$row['So_Lan_Da_Dung'] >= (int)$row['So_Lan_Toi_Da']) {
        return ['valid' => false, 'reason' => 'Mã thành viên Coach này đã hết lượt sử dụng.'];
    }

    // Consume 1 use
    $upd = $pdo->prepare(
        'UPDATE Ma_Thanh_Vien_Coach
         SET So_Lan_Da_Dung = So_Lan_Da_Dung + 1,
             Ma_Nguoi_Dung_Su_Dung = COALESCE(Ma_Nguoi_Dung_Su_Dung, ?),
             Ngay_Kich_Hoat = COALESCE(Ngay_Kich_Hoat, NOW())
         WHERE Ma_Code_Id = ?'
    );
    $upd->execute([$userId, $row['Ma_Code_Id']]);
    fg_sync_coach_codes_json($pdo);

    return ['valid' => true, 'code' => $row['Ma_Coach']];
}

// ---------- Biometrics Calculator (BR01, BR02, BR03) ----------
function fg_pal_factor(string $level): float {
    return match ($level) {
        'sedentary'   => 1.200,
        'light'       => 1.375,
        'moderate'    => 1.550,
        'active'      => 1.725,
        'very_active' => 1.900,
        default       => 1.550,
    };
}

function fg_bmi_category(float $bmi): string {
    if ($bmi < 18.5) return 'Thiếu cân';
    if ($bmi < 23.0) return 'Bình thường';
    if ($bmi < 25.0) return 'Thừa cân';
    if ($bmi < 30.0) return 'Béo phì độ I';
    if ($bmi < 35.0) return 'Béo phì độ II';
    return 'Béo phì độ III';
}

function fg_calc_biometrics(string $gender, int $age, float $heightCm, float $weightKg, string $activityLevel): array {
    $hM = $heightCm / 100.0;
    $bmi = round($weightKg / ($hM * $hM), 1);
    $bmiLabel = fg_bmi_category($bmi);

    $isMale = ($gender === 'male' || $gender === 'Nam');
    $bmr = $isMale
        ? (10 * $weightKg) + (6.25 * $heightCm) - (5 * $age) + 5
        : (10 * $weightKg) + (6.25 * $heightCm) - (5 * $age) - 161;
    $bmr = round($bmr);

    $pal = fg_pal_factor($activityLevel);
    $tdee = round($bmr * $pal);

    $waterPerKg = match ($activityLevel) {
        'active', 'very_active' => 40,
        'moderate'              => 35,
        default                 => 33,
    };
    $waterMl = $weightKg > 0 ? (int)round($weightKg * $waterPerKg) : 2000;

    return [
        'bmi' => $bmi,
        'bmiLabel' => $bmiLabel,
        'bmr' => $bmr,
        'tdee' => $tdee,
        'palFactor' => $pal,
        'waterMl' => $waterMl,
    ];
}

// ---------- Dynamic Workout Calorie Engine (Giai đoạn 2 – Single Formula shared with JS) ----------
function fg_calc_workout_calories(
    float $mets,
    float $bodyWeightKg,
    float $durationMin,
    int $sets,
    int $reps,
    float $loadKg,
    bool $isBodyweight = false
): array {
    $bw = $bodyWeightKg > 0 ? $bodyWeightKg : 68.0;
    $dur = max(1.0, $durationMin);
    $s = max(1, $sets);
    $r = max(1, $reps);
    $load = max(0.0, $loadKg);

    $baseKcal = $mets * $bw * ($dur / 60.0);
    $totalReps = $s * $r;
    $totalVolumeKg = round($s * $r * $load, 1);

    if ($load > 0) {
        $workDensityFactor = min(0.55, ($totalVolumeKg / max(1.0, $bw * 60.0)) * 0.28);
        $repSetFactor = min(0.25, ($totalReps / 100.0) * 0.14);
        $loadRatioFactor = min(0.30, ($load / max(20.0, $bw)) * 0.18);
        $intensityFactor = round(max(0.85, min(1.85, 0.85 + $workDensityFactor + $repSetFactor + $loadRatioFactor)), 3);
        $mode = 'weighted';
    } else {
        $setFactor = min(0.35, ($s / 10.0) * 0.25);
        $repDensity = $totalReps / $dur;
        $repFactor = min(0.45, ($totalReps / 120.0) * 0.30 + min(0.15, ($repDensity / 20.0) * 0.15));
        $intensityFactor = round(max(0.82, min(1.65, 0.82 + $setFactor + $repFactor)), 3);
        $mode = 'bodyweight';
    }

    $calories = (int)round($baseKcal * $intensityFactor);
    return [
        'baseKcal' => round($baseKcal, 1),
        'totalReps' => $totalReps,
        'totalVolumeKg' => $totalVolumeKg,
        'intensityFactor' => $intensityFactor,
        'caloriesBurned' => $calories,
        'mode' => $mode,
    ];
}

// ---------- Single Source of Truth Daily Summary Recalculation ----------
function fg_recalc_daily_summary(PDO $pdo, int $userId, string $date): array {
    // 1. Meal totals
    $mStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(ct.Calo_Quy_Doi), 0) AS mealKcal,
                COALESCE(SUM(ct.Protein_G), 0) AS proteinG,
                COALESCE(SUM(ct.Carb_G), 0) AS carbG,
                COALESCE(SUM(ct.Fat_G), 0) AS fatG
         FROM Nhat_Ky_An_Uong nk
         JOIN Chi_Tiet_Bua_An ct ON ct.Ma_Nhat_Ky_An = nk.Ma_Nhat_Ky_An
         WHERE nk.Ma_Nguoi_Dung = ? AND nk.Ngay_An = ?'
    );
    $mStmt->execute([$userId, $date]);
    $m = $mStmt->fetch() ?: ['mealKcal' => 0, 'proteinG' => 0, 'carbG' => 0, 'fatG' => 0];

    // Update each Nhat_Ky_An_Uong.Tong_Calo_Bua for consistency
    $pdo->prepare(
        'UPDATE Nhat_Ky_An_Uong nk
         SET nk.Tong_Calo_Bua = COALESCE((
            SELECT SUM(ct.Calo_Quy_Doi) FROM Chi_Tiet_Bua_An ct WHERE ct.Ma_Nhat_Ky_An = nk.Ma_Nhat_Ky_An
         ), 0)
         WHERE nk.Ma_Nguoi_Dung = ? AND nk.Ngay_An = ?'
    )->execute([$userId, $date]);

    // 2. Water & sugary drink totals
    $wStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(Luong_Nuoc_Ml), 0) AS waterMl,
                COALESCE(SUM(Calo_Nuoc), 0) AS drinkKcal
         FROM Nhat_Ky_Nuoc_Uong
         WHERE Ma_Nguoi_Dung = ? AND DATE(Ngay_Uong) = ?'
    );
    $wStmt->execute([$userId, $date]);
    $w = $wStmt->fetch() ?: ['waterMl' => 0, 'drinkKcal' => 0];

    // 3. Workout totals
    $tStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(ct.Calo_Tieu_Hao), 0) AS workoutKcal,
                COALESCE(SUM(ct.Thoi_Luong_Phut), 0) AS workoutMin
         FROM Nhat_Ky_Tap_Luyen nk
         JOIN Chi_Tiet_Tap_Luyen ct ON ct.Ma_Buoi_Tap = nk.Ma_Buoi_Tap
         WHERE nk.Ma_Nguoi_Dung = ? AND nk.Ngay_Tap = ?'
    );
    $tStmt->execute([$userId, $date]);
    $t = $tStmt->fetch() ?: ['workoutKcal' => 0, 'workoutMin' => 0];

    $pdo->prepare(
        'UPDATE Nhat_Ky_Tap_Luyen nk
         SET nk.Tong_Thoi_Luong_Phut = COALESCE((SELECT SUM(Thoi_Luong_Phut) FROM Chi_Tiet_Tap_Luyen WHERE Ma_Buoi_Tap = nk.Ma_Buoi_Tap), 0),
             nk.Tong_Calo_Tieu_Hao   = COALESCE((SELECT SUM(Calo_Tieu_Hao)   FROM Chi_Tiet_Tap_Luyen WHERE Ma_Buoi_Tap = nk.Ma_Buoi_Tap), 0)
         WHERE nk.Ma_Nguoi_Dung = ? AND nk.Ngay_Tap = ?'
    )->execute([$userId, $date]);

    // 4. Latest bio + user cutoff
    $bStmt = $pdo->prepare(
        'SELECT Can_Nang_Kg, BMR, TDEE, Nuoc_Muc_Tieu_Ml
         FROM Ho_So_Sinh_Trac_Hoc
         WHERE Ma_Nguoi_Dung = ?
         ORDER BY Ngay_Cap_Nhat DESC, Ma_Ho_So DESC LIMIT 1'
    );
    $bStmt->execute([$userId]);
    $bio = $bStmt->fetch();

    $uStmt = $pdo->prepare('SELECT TIME_FORMAT(Gio_Chot_Ngay, "%H:%i:%s") AS cutoff FROM Nguoi_Dung WHERE Ma_Nguoi_Dung = ?');
    $uStmt->execute([$userId]);
    $cutoff = ($uStmt->fetch()['cutoff'] ?? '22:00:00');

    $weight = $bio ? (float)$bio['Can_Nang_Kg'] : null;
    $tdeeBase = $bio ? (float)$bio['TDEE'] : 2000.0;
    $mealKcal = round((float)$m['mealKcal'], 1);
    $drinkKcal = round((float)$w['drinkKcal'], 1);
    $totalIn = round($mealKcal + $drinkKcal, 1);
    $workoutKcal = round((float)$t['workoutKcal'], 1);
    $totalOut = round($tdeeBase + $workoutKcal, 1);
    $netBalance = round($totalIn - $totalOut, 1);

    // Upsert Thong_Ke_Tien_Do
    $upsert = $pdo->prepare(
        'INSERT INTO Thong_Ke_Tien_Do
         (Ma_Nguoi_Dung, Ngay_Ghi_Nhan, Can_Nang_Ghi_Nhan, Tong_Calo_Nap, Tong_Calo_Nuoc, TDEE_Nen,
          Tong_Calo_Tap_Luyen, Tong_Calo_Tieu_Hao, Chenh_Lech_Calo,
          Tong_Protein_G, Tong_Carb_G, Tong_Fat_G, Tong_Nuoc_Ml, Gio_Chot_Ngay)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
          Can_Nang_Ghi_Nhan = COALESCE(VALUES(Can_Nang_Ghi_Nhan), Can_Nang_Ghi_Nhan),
          Tong_Calo_Nap = VALUES(Tong_Calo_Nap),
          Tong_Calo_Nuoc = VALUES(Tong_Calo_Nuoc),
          TDEE_Nen = VALUES(TDEE_Nen),
          Tong_Calo_Tap_Luyen = VALUES(Tong_Calo_Tap_Luyen),
          Tong_Calo_Tieu_Hao = VALUES(Tong_Calo_Tieu_Hao),
          Chenh_Lech_Calo = VALUES(Chenh_Lech_Calo),
          Tong_Protein_G = VALUES(Tong_Protein_G),
          Tong_Carb_G = VALUES(Tong_Carb_G),
          Tong_Fat_G = VALUES(Tong_Fat_G),
          Tong_Nuoc_Ml = VALUES(Tong_Nuoc_Ml),
          Gio_Chot_Ngay = VALUES(Gio_Chot_Ngay)'
    );
    $upsert->execute([
        $userId, $date, $weight, $totalIn, $drinkKcal, $tdeeBase,
        $workoutKcal, $totalOut, $netBalance,
        round((float)$m['proteinG'], 1), round((float)$m['carbG'], 1), round((float)$m['fatG'], 1),
        (int)$w['waterMl'], $cutoff,
    ]);

    return [
        'date' => $date,
        'mealCalories' => $mealKcal,
        'drinkCalories' => $drinkKcal,
        'totalCaloriesIn' => $totalIn,
        'tdeeBase' => $tdeeBase,
        'workoutCaloriesBurned' => $workoutKcal,
        'totalCaloriesOut' => $totalOut,
        'netBalance' => $netBalance,
        'proteinG' => round((float)$m['proteinG'], 1),
        'carbG' => round((float)$m['carbG'], 1),
        'fatG' => round((float)$m['fatG'], 1),
        'waterMl' => (int)$w['waterMl'],
        'workoutMinutes' => (int)round((float)$t['workoutMin']),
    ];
}
