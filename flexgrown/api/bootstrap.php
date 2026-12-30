<?php
/**
 * FlexGrown – PHP 8 Core Bootstrap (DB, .env, Auth Session, Helpers, Formula Engine)
 */
declare(strict_types=1);

// Prevent PHP notices/warnings from corrupting JSON responses and return structured JSON on uncaught errors
ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
set_exception_handler(static function (Throwable $e): void {
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    $msg = (strtolower((string)($GLOBALS['FG_ENV']['APP_ENV'] ?? 'production')) === 'local') ? ('Lỗi máy chủ PHP (' . get_class($e) . '): ' . $e->getMessage()) : 'Máy chủ đang gặp sự cố tạm thời. Vui lòng thử lại sau.';
    echo json_encode(['ok' => false, 'error' => $msg, 'code' => 'UNCAUGHT_EXCEPTION'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
});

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

date_default_timezone_set($FG_ENV['APP_TIMEZONE'] ?? 'Asia/Ho_Chi_Minh');

function fg_env(string $key, string $default = ''): string {
    global $FG_ENV;
    if (isset($FG_ENV[$key]) && $FG_ENV[$key] !== '') return $FG_ENV[$key];
    $sys = getenv($key);
    return ($sys !== false && $sys !== '') ? (string)$sys : $default;
}

function fg_is_local_env(): bool {
    return strtolower(fg_env('APP_ENV', 'production')) === 'local';
}

function fg_is_https(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    $fwdProto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    if ($fwdProto === 'https') {
        return true;
    }
    $fwdSsl = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')));
    if ($fwdSsl === 'on' || $fwdSsl === '1') {
        return true;
    }
    if (!empty($_SERVER['HTTP_CF_VISITOR']) && str_contains((string)$_SERVER['HTTP_CF_VISITOR'], '"https"')) {
        return true;
    }
    return (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

function fg_verify_csrf_origin(): void {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) return;
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '') return;
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
    $checkUrl = $origin !== '' ? $origin : $referer;
    if ($checkUrl === '') return;
    $parsedHost = strtolower((string)parse_url($checkUrl, PHP_URL_HOST));
    $parsedPort = parse_url($checkUrl, PHP_URL_PORT);
    $expectedHostOnly = strtolower((string)preg_replace('/:\d+$/', '', $host));
    $fullParsed = $parsedPort ? ($parsedHost . ':' . $parsedPort) : $parsedHost;
    if ($parsedHost !== $expectedHostOnly && $fullParsed !== $host) {
        json_error('Yêu cầu bị từ chối do nguồn gốc (Origin/CSRF) không hợp lệ.', 403, ['code' => 'CSRF_ORIGIN_MISMATCH']);
    }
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
    $isHttps = fg_is_https();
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
        // Synchronize MySQL session timezone with PHP Asia/Ho_Chi_Minh (+07:00)
        @$pdo->exec("SET time_zone = '+07:00'");
        return $pdo;
    } catch (PDOException $e) {
        if (fg_is_local_env()) {
            $msg = 'Không kết nối được cơ sở dữ liệu MySQL (`' . $name . '`). Hãy kiểm tra WampServer đã bật (icon màu xanh) và đã import file `database/database_flexgrown.sql` vào phpMyAdmin.';
            json_error($msg, 503, ['code' => 'DB_UNAVAILABLE', 'detail' => $e->getMessage()]);
        }
        json_error('Hệ thống đang tạm gián đoạn kết nối dữ liệu. Vui lòng thử lại sau ít phút.', 503, ['code' => 'DB_UNAVAILABLE']);
    }
}

define('FG_SCHEMA_VERSION', '2026_v5_r2');

// Auto-migrate account settings, body measurements, progress photos & email verification tables
function fg_ensure_account_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;

    // Fast path: 1 indexed primary-key lookup instead of ~30 DDL/metadata queries per request
    try {
        $ver = $pdo->query("SELECT `schema_version` FROM `fg_schema_meta` WHERE `id` = 1 LIMIT 1")->fetchColumn();
        if ($ver === FG_SCHEMA_VERSION) {
            return;
        }
    } catch (Throwable $e) {
        // Table fg_schema_meta not created yet (fresh DB import) -> proceed with one-time migration
    }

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
        if (!in_array('So_Nam_Kinh_Nghiem', $cols, true)) {
            $pdo->exec("ALTER TABLE `Nguoi_Dung` ADD COLUMN `So_Nam_Kinh_Nghiem` TINYINT UNSIGNED NOT NULL DEFAULT 2 AFTER `Chuyen_Mon`");
            $pdo->exec("UPDATE `Nguoi_Dung` SET `So_Nam_Kinh_Nghiem` = 4 WHERE `Email` = 'coach.minh@flexgrown.vn'");
            $pdo->exec("UPDATE `Nguoi_Dung` SET `So_Nam_Kinh_Nghiem` = 3 WHERE `Email` = 'coach.lan@flexgrown.vn'");
        }
        if (!in_array('Mo_Ta_Goi_Coach', $cols, true)) {
            $pdo->exec("ALTER TABLE `Nguoi_Dung` ADD COLUMN `Mo_Ta_Goi_Coach` VARCHAR(320) DEFAULT NULL AFTER `So_Nam_Kinh_Nghiem`");
            $pdo->exec("UPDATE `Nguoi_Dung` SET `Mo_Ta_Goi_Coach` = 'Kèm 1-1 tại phòng gym (350k/buổi) · Online Coaching chỉnh form & thực đơn (1.200k/tháng). Cam kết không ép mua TPBS.' WHERE `Email` = 'coach.minh@flexgrown.vn'");
            $pdo->exec("UPDATE `Nguoi_Dung` SET `Mo_Ta_Goi_Coach` = 'Kèm giảm mỡ nữ 1-1 & Online (1.000k/tháng) · Thiết kế thực đơn món Việt dễ nấu, giữ cơ bền vững.' WHERE `Email` = 'coach.lan@flexgrown.vn'");
        }
        if (!in_array('Link_MXH', $cols, true)) {
            $pdo->exec("ALTER TABLE `Nguoi_Dung` ADD COLUMN `Link_MXH` VARCHAR(255) DEFAULT NULL AFTER `Mo_Ta_Goi_Coach`");
            $pdo->exec("UPDATE `Nguoi_Dung` SET `Link_MXH` = 'https://tiktok.com/@hlv.tranquangminh' WHERE `Email` = 'coach.minh@flexgrown.vn'");
            $pdo->exec("UPDATE `Nguoi_Dung` SET `Link_MXH` = 'https://instagram.com/hlv.lethulan.fit' WHERE `Email` = 'coach.lan@flexgrown.vn'");
        }
        if (!in_array('Diem_Uy_Tin', $cols, true)) {
            $pdo->exec("ALTER TABLE `Nguoi_Dung` ADD COLUMN `Diem_Uy_Tin` INT NOT NULL DEFAULT 90 AFTER `Danh_Hieu`");
        }
        if (!in_array('Khoa_Nhan_Hoc_Vien', $cols, true)) {
            $pdo->exec("ALTER TABLE `Nguoi_Dung` ADD COLUMN `Khoa_Nhan_Hoc_Vien` TINYINT(1) NOT NULL DEFAULT 0 AFTER `Diem_Uy_Tin`");
        }
        if (!in_array('Onboarding_Done', $cols, true)) {
            $pdo->exec("ALTER TABLE `Nguoi_Dung` ADD COLUMN `Onboarding_Done` TINYINT(1) NOT NULL DEFAULT 0 AFTER `Khoa_Nhan_Hoc_Vien`");
            $pdo->exec("UPDATE `Nguoi_Dung` SET `Onboarding_Done` = 1 WHERE `Ma_Vai_Tro` IN (1, 2) OR `Ma_Nguoi_Dung` IN (SELECT DISTINCT `Ma_Nguoi_Dung` FROM `Ho_So_Sinh_Trac_Hoc`)");
        }

        // Upgrade existing tables for Phases 1-5 seamlessly
        $tpCols = $pdo->query("SHOW COLUMNS FROM `Thuc_Pham`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('Nguon_Tao', $tpCols, true)) {
            $pdo->exec("ALTER TABLE `Thuc_Pham` ADD COLUMN `Nguon_Tao` ENUM('admin','user','ai') NOT NULL DEFAULT 'admin' AFTER `La_Mon_Tuy_Chinh`");
        }
        if (!in_array('Trang_Thai_Duyet', $tpCols, true)) {
            $pdo->exec("ALTER TABLE `Thuc_Pham` ADD COLUMN `Trang_Thai_Duyet` ENUM('approved','pending_review','rejected') NOT NULL DEFAULT 'approved' AFTER `Nguon_Tao`");
        }

        $ctbaCols = $pdo->query("SHOW COLUMNS FROM `Chi_Tiet_Bua_An`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('Url_Anh_Mon', $ctbaCols, true)) {
            $pdo->exec("ALTER TABLE `Chi_Tiet_Bua_An` ADD COLUMN `Url_Anh_Mon` VARCHAR(255) DEFAULT NULL AFTER `Nguon_Ghi`");
        }
        if (!in_array('Ma_Thuc_Don_Ap_Dung', $ctbaCols, true)) {
            $pdo->exec("ALTER TABLE `Chi_Tiet_Bua_An` ADD COLUMN `Ma_Thuc_Don_Ap_Dung` INT DEFAULT NULL AFTER `Url_Anh_Mon`");
        }
        $ngCol = $pdo->query("SHOW COLUMNS FROM `Chi_Tiet_Bua_An` LIKE 'Nguon_Ghi'")->fetch();
        if ($ngCol && !str_contains((string)($ngCol['Type'] ?? ''), 'coach_verified')) {
            $pdo->exec("ALTER TABLE `Chi_Tiet_Bua_An` MODIFY COLUMN `Nguon_Ghi` ENUM('search','ai_image','ai_camera','custom','coach_verified') NOT NULL DEFAULT 'search'");
        }

        $nknCols = $pdo->query("SHOW COLUMNS FROM `Nhat_Ky_Nuoc_Uong`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('Nguon_Ghi', $nknCols, true)) {
            $pdo->exec("ALTER TABLE `Nhat_Ky_Nuoc_Uong` ADD COLUMN `Nguon_Ghi` ENUM('quick','manual','ai_scan') NOT NULL DEFAULT 'quick' AFTER `Calo_Nuoc`");
        }
        if (!in_array('Url_Anh_Nuoc', $nknCols, true)) {
            $pdo->exec("ALTER TABLE `Nhat_Ky_Nuoc_Uong` ADD COLUMN `Url_Anh_Nuoc` VARCHAR(255) DEFAULT NULL AFTER `Nguon_Ghi`");
        }

        $nktlCols = $pdo->query("SHOW COLUMNS FROM `Nhat_Ky_Tap_Luyen`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('Ten_Buoi_Tap', $nktlCols, true)) {
            $pdo->exec("ALTER TABLE `Nhat_Ky_Tap_Luyen` ADD COLUMN `Ten_Buoi_Tap` VARCHAR(160) DEFAULT NULL AFTER `Ngay_Tap`");
        }
        if (!in_array('Ma_Giao_An_Coach', $nktlCols, true)) {
            $pdo->exec("ALTER TABLE `Nhat_Ky_Tap_Luyen` ADD COLUMN `Ma_Giao_An_Coach` INT DEFAULT NULL AFTER `Ten_Buoi_Tap`");
        }
        if (!in_array('Bat_Dau_Luc', $nktlCols, true)) {
            $pdo->exec("ALTER TABLE `Nhat_Ky_Tap_Luyen` ADD COLUMN `Bat_Dau_Luc` DATETIME DEFAULT NULL AFTER `Ma_Giao_An_Coach`");
        }
        if (!in_array('Ket_Thuc_Luc', $nktlCols, true)) {
            $pdo->exec("ALTER TABLE `Nhat_Ky_Tap_Luyen` ADD COLUMN `Ket_Thuc_Luc` DATETIME DEFAULT NULL AFTER `Bat_Dau_Luc`");
        }
        if (!in_array('Thoi_Gian_Thuc_Te_Giay', $nktlCols, true)) {
            $pdo->exec("ALTER TABLE `Nhat_Ky_Tap_Luyen` ADD COLUMN `Thoi_Gian_Thuc_Te_Giay` INT DEFAULT NULL AFTER `Ket_Thuc_Luc`");
        }
        if (!in_array('Url_Anh_Checkin', $nktlCols, true)) {
            $pdo->exec("ALTER TABLE `Nhat_Ky_Tap_Luyen` ADD COLUMN `Url_Anh_Checkin` VARCHAR(255) DEFAULT NULL AFTER `Thoi_Gian_Thuc_Te_Giay`");
        }
        if (!in_array('Trang_Thai_Checkin', $nktlCols, true)) {
            $pdo->exec("ALTER TABLE `Nhat_Ky_Tap_Luyen` ADD COLUMN `Trang_Thai_Checkin` ENUM('none','pending','verified') NOT NULL DEFAULT 'none' AFTER `Url_Anh_Checkin`");
        }
        // Allow multiple workout sessions per day (replace old UNIQUE index safely)
        try {
            $ukChk = $pdo->query("SHOW INDEX FROM `Nhat_Ky_Tap_Luyen` WHERE Key_name = 'uk_nktl_user_date'")->fetch();
            if ($ukChk) {
                $idxChk = $pdo->query("SHOW INDEX FROM `Nhat_Ky_Tap_Luyen` WHERE Key_name = 'idx_nktl_user_date'")->fetch();
                if (!$idxChk) {
                    $pdo->exec("ALTER TABLE `Nhat_Ky_Tap_Luyen` ADD INDEX `idx_nktl_user_date` (`Ma_Nguoi_Dung`, `Ngay_Tap`)");
                }
                $pdo->exec("ALTER TABLE `Nhat_Ky_Tap_Luyen` DROP INDEX `uk_nktl_user_date`");
            }
        } catch (Throwable $e) {
            // Non-fatal index swap
        }

        $tdCols = $pdo->query("SHOW COLUMNS FROM `Thuc_Don_Goi_Y`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('So_Luot_Ap_Dung', $tdCols, true)) {
            $pdo->exec("ALTER TABLE `Thuc_Don_Goi_Y` ADD COLUMN `So_Luot_Ap_Dung` INT NOT NULL DEFAULT 0 AFTER `Chi_Tiet_Json`");
        }

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `So_Do_Co_The` (
              `Ma_So_Do` INT NOT NULL AUTO_INCREMENT,
              `Ma_Nguoi_Dung` INT NOT NULL,
              `Ngay_Do` DATE NOT NULL,
              `Chieu_Cao_Cm` DECIMAL(5,2) DEFAULT NULL,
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
        // Ensure existing Xac_Thuc_Email ENUM supports reset_password & attempt counter So_Lan_Thu
        $colInfo = $pdo->query("SHOW COLUMNS FROM `Xac_Thuc_Email` LIKE 'Loai_Yeu_Cau'")->fetch();
        if ($colInfo && !str_contains((string)($colInfo['Type'] ?? ''), 'reset_password')) {
            $pdo->exec("ALTER TABLE `Xac_Thuc_Email` MODIFY COLUMN `Loai_Yeu_Cau` ENUM('delete_account','reset_password') NOT NULL DEFAULT 'delete_account'");
        }
        $xteCols = $pdo->query("SHOW COLUMNS FROM `Xac_Thuc_Email`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('So_Lan_Thu', $xteCols, true)) {
            $pdo->exec("ALTER TABLE `Xac_Thuc_Email` ADD COLUMN `So_Lan_Thu` TINYINT NOT NULL DEFAULT 0 AFTER `Het_Han_Luc`");
        }
        // Ensure Bai_Tap has immutable Admin baseline METs_Chuan_Admin
        $btCols = $pdo->query("SHOW COLUMNS FROM `Bai_Tap`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('METs_Chuan_Admin', $btCols, true)) {
            $pdo->exec("ALTER TABLE `Bai_Tap` ADD COLUMN `METs_Chuan_Admin` DECIMAL(4,2) DEFAULT NULL AFTER `Chi_So_METs`");
            $pdo->exec("UPDATE `Bai_Tap` SET `METs_Chuan_Admin` = `Chi_So_METs` WHERE `METs_Chuan_Admin` IS NULL");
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

        $sdCols = $pdo->query("SHOW COLUMNS FROM `So_Do_Co_The`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('Chieu_Cao_Cm', $sdCols, true)) {
            $pdo->exec("ALTER TABLE `So_Do_Co_The` ADD COLUMN `Chieu_Cao_Cm` DECIMAL(5,2) DEFAULT NULL AFTER `Ngay_Do`");
        }

        // 6 New Architecture Tables (Phases 1-5)
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `coach_applications` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `user_id` INT NOT NULL,
              `specialties_json` TEXT NOT NULL,
              `quiz_score` TINYINT NOT NULL DEFAULT 0,
              `quiz_answers_json` TEXT DEFAULT NULL,
              `cert_files_json` TEXT DEFAULT NULL,
              `portfolio_photos_json` TEXT DEFAULT NULL,
              `social_links_json` TEXT DEFAULT NULL,
              `coaching_packages_text` TEXT NOT NULL,
              `experience_years` TINYINT NOT NULL DEFAULT 1,
              `bio_summary` TEXT DEFAULT NULL,
              `ethics_agreed` TINYINT(1) NOT NULL DEFAULT 0,
              `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
              `reject_reason` TEXT DEFAULT NULL,
              `reviewed_by` INT DEFAULT NULL,
              `reviewed_at` DATETIME DEFAULT NULL,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_ca_user_status` (`user_id`, `status`),
              KEY `idx_ca_status_time` (`status`, `created_at`),
              CONSTRAINT `fk_ca_user` FOREIGN KEY (`user_id`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE,
              CONSTRAINT `fk_ca_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `coach_reputation_logs` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `coach_id` INT NOT NULL,
              `delta_score` INT NOT NULL DEFAULT 0,
              `score_after` INT NOT NULL DEFAULT 90,
              `event_type` VARCHAR(50) NOT NULL,
              `reason` VARCHAR(255) NOT NULL,
              `evidence_note` TEXT DEFAULT NULL,
              `status` ENUM('applied','pending_review','rejected') NOT NULL DEFAULT 'applied',
              `actor_id` INT DEFAULT NULL,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_crl_coach_time` (`coach_id`, `created_at`),
              KEY `idx_crl_status` (`status`),
              CONSTRAINT `fk_crl_coach` FOREIGN KEY (`coach_id`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE,
              CONSTRAINT `fk_crl_actor` FOREIGN KEY (`actor_id`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `coach_workout_plans` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `coach_id` INT NOT NULL,
              `name` VARCHAR(160) NOT NULL,
              `goal_type` ENUM('GiamCan','DuyTri','TangCo') NOT NULL DEFAULT 'TangCo',
              `difficulty` ENUM('Dễ','Trung bình','Khó') NOT NULL DEFAULT 'Trung bình',
              `min_duration_min` INT NOT NULL DEFAULT 15,
              `description` TEXT DEFAULT NULL,
              `items_json` TEXT NOT NULL,
              `is_active` TINYINT(1) NOT NULL DEFAULT 1,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_cwp_coach` (`coach_id`, `is_active`),
              CONSTRAINT `fk_cwp_coach` FOREIGN KEY (`coach_id`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `user_meal_plan_enrollments` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `user_id` INT NOT NULL,
              `meal_plan_id` INT NOT NULL,
              `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `is_active` TINYINT(1) NOT NULL DEFAULT 1,
              PRIMARY KEY (`id`),
              KEY `idx_umpe_user` (`user_id`, `is_active`),
              CONSTRAINT `fk_umpe_user` FOREIGN KEY (`user_id`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE,
              CONSTRAINT `fk_umpe_plan` FOREIGN KEY (`meal_plan_id`) REFERENCES `Thuc_Don_Goi_Y` (`Ma_Thuc_Don`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `meal_verifications` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `user_id` INT NOT NULL,
              `meal_plan_id` INT NOT NULL,
              `meal_date` DATE NOT NULL,
              `meal_slot` ENUM('Sang','Trua','Toi','Phu') NOT NULL,
              `image_url` VARCHAR(255) NOT NULL,
              `target_summary` TEXT DEFAULT NULL,
              `ai_match_percent` TINYINT NOT NULL DEFAULT 0,
              `ai_feedback` TEXT DEFAULT NULL,
              `is_verified` TINYINT(1) NOT NULL DEFAULT 0,
              `meal_detail_id` INT DEFAULT NULL,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_mv_user_date` (`user_id`, `meal_date`, `meal_plan_id`),
              CONSTRAINT `fk_mv_user` FOREIGN KEY (`user_id`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE,
              CONSTRAINT `fk_mv_plan` FOREIGN KEY (`meal_plan_id`) REFERENCES `Thuc_Don_Goi_Y` (`Ma_Thuc_Don`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `user_behavior_settings` (
              `user_id` INT NOT NULL,
              `email_water_enabled` TINYINT(1) NOT NULL DEFAULT 0,
              `email_summary_enabled` TINYINT(1) NOT NULL DEFAULT 0,
              `auto_cutoff_enabled` TINYINT(1) NOT NULL DEFAULT 1,
              `predicted_cutoff_time` TIME DEFAULT NULL,
              `last_water_email_at` DATETIME DEFAULT NULL,
              `last_summary_email_date` DATE DEFAULT NULL,
              `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`user_id`),
              CONSTRAINT `fk_ubs_user` FOREIGN KEY (`user_id`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `coach_profile_media` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `coach_id` INT NOT NULL,
              `category` ENUM('physique_recent','certificate','training_journey','coaching_1on1') NOT NULL,
              `title` VARCHAR(180) NOT NULL,
              `caption` VARCHAR(320) DEFAULT NULL,
              `image_url` VARCHAR(255) NOT NULL,
              `captured_date` DATE DEFAULT NULL,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_cpm_coach_cat` (`coach_id`, `category`, `created_at`),
              CONSTRAINT `fk_cpm_coach` FOREIGN KEY (`coach_id`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // Auto-seed visual Coach portfolio photos (Physique 1 tuần gần đây, Chứng chỉ, Hành trình 2+ năm, Kèm 1-1)
        $cpmCnt = (int)$pdo->query("SELECT COUNT(*) FROM `coach_profile_media`")->fetchColumn();
        if ($cpmCnt === 0) {
            $cRows = $pdo->query(
                'SELECT u.Ma_Nguoi_Dung AS id, u.Email AS email
                 FROM Nguoi_Dung u
                 JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
                 WHERE r.Ten_Vai_Tro = "coach" ORDER BY u.Ma_Nguoi_Dung ASC'
            )->fetchAll();
            $insMedia = $pdo->prepare(
                'INSERT INTO coach_profile_media (coach_id, category, title, caption, image_url, captured_date)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $d2 = date('Y-m-d', strtotime('-2 days'));
            $d3 = date('Y-m-d', strtotime('-3 days'));
            $d4 = date('Y-m-d', strtotime('-4 days'));
            $d5 = date('Y-m-d', strtotime('-5 days'));
            $d18 = date('Y-m-d', strtotime('-18 days'));
            $d20 = date('Y-m-d', strtotime('-20 days'));
            foreach ($cRows as $idx => $cr) {
                $cidSeed = (int)$cr['id'];
                $em = strtolower((string)$cr['email']);
                if (str_contains($em, 'lan') || $idx === 1) {
                    $insMedia->execute([$cidSeed, 'physique_recent',  'Physique check tuần này – Giữ dáng săn chắc',       'Cập nhật thể hình 2 ngày trước sau buổi tập mông – đùi, duy trì mức mỡ khỏe mạnh & bền vững.',        '../assets/images/coaches/lan_physique_recent.jpg', $d2]);
                    $insMedia->execute([$cidSeed, 'certificate',      'Chứng chỉ Fitness & Sports Nutrition Coach',        'Bằng cấp chuyên sâu Huấn luyện thể hình & Dinh dưỡng thể thao áp dụng thực đơn món Việt.',            '../assets/images/coaches/lan_certificate.jpg',     '2024-09-10']);
                    $insMedia->execute([$cidSeed, 'training_journey', 'Hơn 3 năm rèn luyện kháng lực & thân dưới',         'Rèn luyện đều đặn với bài tập RDL & kháng lực để giữ sức bền và phòng chấn thương lưng dưới.',       '../assets/images/coaches/lan_journey_2yr.jpg',     $d18]);
                    $insMedia->execute([$cidSeed, 'coaching_1on1',    'Hướng dẫn 1-1 kỹ thuật Squat cho học viên nữ',      'Chỉnh góc đầu gối, độ sâu hông và theo dõi lịch sử tập trực tiếp qua bảng theo dõi cùng học viên.',   '../assets/images/coaches/lan_coaching_1on1.jpg',   $d4]);
                } else {
                    $insMedia->execute([$cidSeed, 'physique_recent',  'Physique check tuần này – 74kg (~11% mỡ)',         'Cập nhật thể hình thực tế 3 ngày trước sau buổi tập thân trên, duy trì siết cơ tự nhiên quanh năm.', '../assets/images/coaches/minh_physique_recent.jpg', $d3]);
                    $insMedia->execute([$cidSeed, 'certificate',      'Chứng chỉ Certified Personal Trainer (Strength)',   'Bằng cấp chuyên môn Huấn luyện viên Sức mạnh & Hypertrophy được cấp phép quốc tế.',                   '../assets/images/coaches/minh_certificate.jpg',     '2024-06-15']);
                    $insMedia->execute([$cidSeed, 'training_journey', 'Hành trình tập luyện kỷ luật hơn 4 năm',            'Thực hành kỹ thuật Deadlift chuẩn trục lưng — tập thật, nâng thật trước khi hướng dẫn học viên.',     '../assets/images/coaches/minh_journey_2yr.jpg',     $d20]);
                    $insMedia->execute([$cidSeed, 'coaching_1on1',    'Kèm 1-1 chỉnh form Đẩy ngực dốc lên cùng học viên', 'Theo sát từng set tập, hỗ trợ đỡ tạ an toàn và kiểm soát nhịp thở cho người mới bắt đầu.',            '../assets/images/coaches/minh_coaching_1on1.jpg',   $d5]);
                }
            }
        }

        // Seed initial reputation logs for existing coaches if table is empty
        $repCnt = (int)$pdo->query("SELECT COUNT(*) FROM `coach_reputation_logs`")->fetchColumn();
        if ($repCnt === 0) {
            $coaches = $pdo->query(
                'SELECT u.Ma_Nguoi_Dung AS id, u.Diem_Uy_Tin AS score FROM Nguoi_Dung u
                 JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro WHERE r.Ten_Vai_Tro = "coach"'
            )->fetchAll();
            $insRep = $pdo->prepare(
                'INSERT INTO coach_reputation_logs (coach_id, delta_score, score_after, event_type, reason, status, actor_id)
                 VALUES (?, 0, ?, "init_approved", "Khởi tạo Thanh Uy Tín mặc định sau khi được Admin phê duyệt hồ sơ Coach.", "applied", NULL)'
            );
            foreach ($coaches as $c) {
                $insRep->execute([(int)$c['id'], max(0, min(100, (int)($c['score'] ?? 90)))]);
            }
        }

        // Persist schema version marker so subsequent requests skip all DDL/metadata queries
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `fg_schema_meta` (
              `id` TINYINT NOT NULL,
              `schema_version` VARCHAR(40) NOT NULL,
              `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->prepare(
            "INSERT INTO `fg_schema_meta` (`id`, `schema_version`) VALUES (1, ?)
             ON DUPLICATE KEY UPDATE `schema_version` = VALUES(`schema_version`)"
        )->execute([FG_SCHEMA_VERSION]);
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
    // Always trust REMOTE_ADDR directly to prevent X-Forwarded-For spoofing in Admin activity logs
    $raw = trim((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    if ($raw === '::1' || $raw === '') return '127.0.0.1';
    return substr($raw, 0, 45);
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
                u.So_Nam_Kinh_Nghiem AS experienceYears,
                u.Mo_Ta_Goi_Coach AS coachingPackage,
                u.Link_MXH AS socialLink,
                u.Danh_Hieu AS title,
                u.Diem_Uy_Tin AS reputationScore,
                u.Khoa_Nhan_Hoc_Vien AS acceptingStudentsLocked,
                u.Onboarding_Done AS onboardingDone,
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
    $user['reputationScore'] = (int)($user['reputationScore'] ?? 90);
    $user['experienceYears'] = (int)($user['experienceYears'] ?? 2);
    $user['acceptingStudentsLocked'] = ((int)($user['acceptingStudentsLocked'] ?? 0) === 1 || $user['reputationScore'] < 70);
    $user['onboardingDone'] = (int)($user['onboardingDone'] ?? 0) === 1;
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
        $rs = $pdo->prepare('SELECT Url_Anh FROM Danh_Gia_Coach WHERE Ma_Nguoi_Danh_Gia = ? OR Ma_Coach = ?');
        $rs->execute([$userId, $userId]);
        foreach ($rs->fetchAll(PDO::FETCH_COLUMN) as $rImg) {
            $rStr = (string)$rImg;
            if ($rStr !== '' && str_contains($rStr, 'assets/images/reviews/')) {
                $p = FG_ROOT . DIRECTORY_SEPARATOR . str_replace(['../', '/'], ['', DIRECTORY_SEPARATOR], $rStr);
                if (is_file($p)) @unlink($p);
            }
        }
        $apps = $pdo->prepare('SELECT cert_files_json, portfolio_photos_json FROM coach_applications WHERE user_id = ?');
        $apps->execute([$userId]);
        foreach ($apps->fetchAll() as $appRow) {
            foreach (['cert_files_json', 'portfolio_photos_json'] as $col) {
                $items = json_decode((string)($appRow[$col] ?? ''), true) ?: [];
                foreach ($items as $it) {
                    $uStr = (string)($it['url'] ?? '');
                    if ($uStr !== '' && str_contains($uStr, 'assets/uploads/coach_apps/')) {
                        $p = FG_ROOT . DIRECTORY_SEPARATOR . str_replace(['../', '/'], ['', DIRECTORY_SEPARATOR], $uStr);
                        if (is_file($p)) @unlink($p);
                    }
                }
            }
        }
        // Cleanup meal scan photos & AI meal verification photos
        $mImgs = $pdo->prepare(
            'SELECT ct.Url_Anh_Mon FROM Chi_Tiet_Bua_An ct
             JOIN Nhat_Ky_An_Uong nk ON nk.Ma_Nhat_Ky_An = ct.Ma_Nhat_Ky_An
             WHERE nk.Ma_Nguoi_Dung = ? AND ct.Url_Anh_Mon IS NOT NULL'
        );
        $mImgs->execute([$userId]);
        foreach ($mImgs->fetchAll(PDO::FETCH_COLUMN) as $mUrl) {
            $s = (string)$mUrl;
            if ($s !== '' && str_contains($s, 'assets/uploads/')) {
                $p = FG_ROOT . DIRECTORY_SEPARATOR . str_replace(['../', '/'], ['', DIRECTORY_SEPARATOR], $s);
                if (is_file($p)) @unlink($p);
            }
        }
        $vImgs = $pdo->prepare('SELECT image_url FROM meal_verifications WHERE user_id = ?');
        $vImgs->execute([$userId]);
        foreach ($vImgs->fetchAll(PDO::FETCH_COLUMN) as $vUrl) {
            $s = (string)$vUrl;
            if ($s !== '' && str_contains($s, 'assets/uploads/verifications/')) {
                $p = FG_ROOT . DIRECTORY_SEPARATOR . str_replace(['../', '/'], ['', DIRECTORY_SEPARATOR], $s);
                if (is_file($p)) @unlink($p);
            }
        }
        $cImgs = $pdo->prepare('SELECT Url_Anh_Checkin FROM Nhat_Ky_Tap_Luyen WHERE Ma_Nguoi_Dung = ? AND Url_Anh_Checkin IS NOT NULL');
        $cImgs->execute([$userId]);
        foreach ($cImgs->fetchAll(PDO::FETCH_COLUMN) as $cUrl) {
            $s = (string)$cUrl;
            if ($s !== '' && str_contains($s, 'assets/uploads/checkins/')) {
                $p = FG_ROOT . DIRECTORY_SEPARATOR . str_replace(['../', '/'], ['', DIRECTORY_SEPARATOR], $s);
                if (is_file($p)) @unlink($p);
            }
        }
        $wImgs = $pdo->prepare('SELECT Url_Anh_Nuoc FROM Nhat_Ky_Nuoc_Uong WHERE Ma_Nguoi_Dung = ? AND Url_Anh_Nuoc IS NOT NULL');
        $wImgs->execute([$userId]);
        foreach ($wImgs->fetchAll(PDO::FETCH_COLUMN) as $wUrl) {
            $s = (string)$wUrl;
            if ($s !== '' && str_contains($s, 'assets/uploads/water/')) {
                $p = FG_ROOT . DIRECTORY_SEPARATOR . str_replace(['../', '/'], ['', DIRECTORY_SEPARATOR], $s);
                if (is_file($p)) @unlink($p);
            }
        }
        $cmImgs = $pdo->prepare('SELECT image_url FROM coach_profile_media WHERE coach_id = ?');
        $cmImgs->execute([$userId]);
        foreach ($cmImgs->fetchAll(PDO::FETCH_COLUMN) as $cmUrl) {
            $s = (string)$cmUrl;
            if ($s !== '' && str_contains($s, 'assets/uploads/coach_media/')) {
                $p = FG_ROOT . DIRECTORY_SEPARATOR . str_replace(['../', '/'], ['', DIRECTORY_SEPARATOR], $s);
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

// ---------- Coach Reputation Engine (Thang 0–100 · Mặc định 90 · Tự khóa nhận học viên < 70) ----------
function fg_adjust_coach_reputation(
    PDO $pdo,
    int $coachId,
    int $delta,
    string $eventType,
    string $reason,
    ?int $actorId = null,
    string $evidenceNote = '',
    string $status = 'applied'
): array {
    $st = $pdo->prepare(
        'SELECT u.Diem_Uy_Tin, r.Ten_Vai_Tro AS role, u.Ho_Ten AS name
         FROM Nguoi_Dung u JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
         WHERE u.Ma_Nguoi_Dung = ? LIMIT 1'
    );
    $st->execute([$coachId]);
    $row = $st->fetch();
    if (!$row || $row['role'] !== 'coach') {
        json_error('Tài khoản mục tiêu không phải là Coach / PT.', 404);
    }

    $current = (int)($row['Diem_Uy_Tin'] ?? 90);
    $newScore = $status === 'applied' ? max(0, min(100, $current + $delta)) : $current;
    $locked = $newScore < 70 ? 1 : 0;

    if ($status === 'applied') {
        $pdo->prepare('UPDATE Nguoi_Dung SET Diem_Uy_Tin = ?, Khoa_Nhan_Hoc_Vien = ? WHERE Ma_Nguoi_Dung = ?')
            ->execute([$newScore, $locked, $coachId]);
    }

    $pdo->prepare(
        'INSERT INTO coach_reputation_logs (coach_id, delta_score, score_after, event_type, reason, evidence_note, status, actor_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $coachId,
        $delta,
        $newScore,
        $eventType,
        mb_substr($reason, 0, 250),
        $evidenceNote !== '' ? $evidenceNote : null,
        $status,
        $actorId,
    ]);

    return [
        'logId' => (int)$pdo->lastInsertId(),
        'coachName' => (string)$row['name'],
        'oldScore' => $current,
        'newScore' => $newScore,
        'locked' => $locked === 1,
    ];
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

const FG_DEFAULT_FOOD_IMAGE = 'assets/images/foods/default_food.png';

function fg_food_image_map(): array {
    return [
        'Phở bò tái nạm'                => 'assets/images/foods/pho_bo_tai_nam.png',
        'Cơm tấm sườn nướng'            => 'assets/images/foods/com_tam_suon_nuong.png',
        'Bún bò Huế'                    => 'assets/images/foods/bun_bo_hue.png',
        'Bún chả Hà Nội'                => 'assets/images/foods/bun_cha_ha_noi.png',
        'Hủ tiếu Nam Vang'              => 'assets/images/foods/hu_tieu_nam_vang.png',
        'Bánh mì thịt nguội pate'       => 'assets/images/foods/banh_mi_thit_nguoi_pate.png',
        'Bánh mì ốp la 2 trứng'         => 'assets/images/foods/banh_mi_op_la_2_trung.png',
        'Cơm gà xối mỡ'                 => 'assets/images/foods/com_ga_xoi_mo.png',
        'Cơm gà luộc xé phay'           => 'assets/images/foods/com_ga_luoc_xe_phay.png',
        'Miến gà ta'                    => 'assets/images/foods/mien_ga_ta.png',
        'Bún đậu mắm tôm'               => 'assets/images/foods/bun_dau_mam_tom.png',
        'Cơm trắng'                     => 'assets/images/foods/com_trang.png',
        'Cơm gạo lứt'                   => 'assets/images/foods/com_gao_lut.png',
        'Khoai lang luộc'               => 'assets/images/foods/khoai_lang_luoc.png',
        'Yến mạch cán dẹt (khô)'        => 'assets/images/foods/yen_mach_can_det.png',
        'Bánh mì nguyên cám'            => 'assets/images/foods/banh_mi_nguyen_cam.png',
        'Ức gà luộc / áp chảo không da' => 'assets/images/foods/uc_ga_luoc_ap_chao.png',
        'Thịt bò thăn nạc áp chảo'      => 'assets/images/foods/thit_bo_than_nac_ap_chao.png',
        'Cá hồi phi lê áp chảo'         => 'assets/images/foods/ca_hoi_phi_le_ap_chao.png',
        'Trứng gà luộc (nguyên quả)'    => 'assets/images/foods/trung_ga_luoc.png',
        'Lòng trắng trứng luộc'         => 'assets/images/foods/long_trang_trung_luoc.png',
        'Tôm sú hấp'                    => 'assets/images/foods/tom_su_hap.png',
        'Thịt heo nạc thăn luộc'        => 'assets/images/foods/thit_heo_nac_than_luoc.png',
        'Đậu hũ trắng (đậu phụ)'        => 'assets/images/foods/dau_hu_trang.png',
        'Bông cải xanh luộc'            => 'assets/images/foods/bong_cai_xanh_luoc.png',
        'Rau muống luộc'                => 'assets/images/foods/rau_muong_luoc.png',
        'Salad rau trộn dầu giấm'       => 'assets/images/foods/salad_rau_tron_dau_giam.png',
        'Chuối tiêu chín'               => 'assets/images/foods/chuoi_tieu_chin.png',
        'Táo tươi'                      => 'assets/images/foods/tao_tuoi.png',
        'Bơ sáp'                        => 'assets/images/foods/bo_sap.png',
        'Sữa chua Hy Lạp không đường'   => 'assets/images/foods/sua_chua_hy_lap.png',
        'Hạt hạnh nhân rang mộc'        => 'assets/images/foods/hat_hanh_nhan_rang_moc.png',
        'Gỏi cuốn tôm thịt (không sốt)' => 'assets/images/foods/goi_cuon_tom_thit.png',
        'Cháo gà xé'                    => 'assets/images/foods/chao_ga_xe.png',
    ];
}

function fg_normalize_local_asset(?string $rawUrl, array $allowedPrefixes = ['assets/images/', 'assets/uploads/']): ?string {
    $s = trim((string)($rawUrl ?? ''));
    if ($s === '' || preg_match('/^(https?:|data:|blob:)/i', $s)) return null;
    $s = str_replace('\\', '/', $s);
    $s = (string)preg_replace('#/+#', '/', $s);
    if (preg_match('#(?:^|/)(assets/.+)$#i', $s, $m)) {
        $s = (string)preg_replace('#^assets/#i', 'assets/', $m[1]);
    } else {
        $s = (string)preg_replace('#^(\.\./|\./|/)+#', '', $s);
        if (preg_match('/^[a-z0-9_-]+\.(png|jpe?g|webp)$/i', $s)) {
            $s = 'assets/images/foods/' . strtolower($s);
        }
    }
    if (preg_match('#^assets/images/(foods|exercises|coaches)/#i', $s)) {
        $s = strtolower($s);
    } elseif (preg_match('#^assets/(images|uploads)/#i', $s, $pm)) {
        $s = 'assets/' . strtolower($pm[1]) . '/' . substr($s, strlen($pm[0]));
    }
    if ($s === '' || str_contains($s, '..')) return null;
    foreach ($allowedPrefixes as $prefix) {
        if (str_starts_with($s, $prefix)) return $s;
    }
    return null;
}

function fg_resolve_food_image(?string $rawUrl, string $foodName = ''): string {
    $norm = fg_normalize_local_asset($rawUrl);
    if ($norm !== null) {
        $abs = FG_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $norm);
        if (is_file($abs)) return $norm;
    }
    $map = fg_food_image_map();
    $cleanName = trim($foodName);
    if ($cleanName !== '') {
        $candidate = $map[$cleanName] ?? null;
        if ($candidate === null) {
            $lowerTarget = mb_strtolower($cleanName, 'UTF-8');
            foreach ($map as $k => $v) {
                $lk = mb_strtolower($k, 'UTF-8');
                $shortK = trim((string)preg_split('/[\/\(]/u', $lk)[0]);
                if ($lk === $lowerTarget || ($shortK !== '' && ($lowerTarget === $shortK || str_starts_with($lowerTarget, $shortK)))) {
                    $candidate = $v;
                    break;
                }
            }
        }
        if ($candidate !== null) {
            $absMap = FG_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $candidate);
            if (is_file($absMap)) return $candidate;
        }
    }
    return FG_DEFAULT_FOOD_IMAGE;
}

const FG_DEFAULT_EXERCISE_IMAGE = 'assets/images/exercises/bench-press.jpg';

function fg_exercise_image_map(): array {
    return [
        'bt001' => 'assets/images/exercises/bench-press.jpg',
        'bt002' => 'assets/images/exercises/squat.jpg',
        'bt003' => 'assets/images/exercises/deadlift.jpg',
        'bt004' => 'assets/images/exercises/overhead-press.jpg',
        'bt005' => 'assets/images/exercises/pull-up.jpg',
        'bt006' => 'assets/images/exercises/bicep-curl.jpg',
        'bt007' => 'assets/images/exercises/tricep-dip.jpg',
        'bt008' => 'assets/images/exercises/plank.jpg',
        'bt009' => 'assets/images/exercises/lunge.jpg',
        'bt010' => 'assets/images/exercises/burpee.jpg',
        'bt011' => 'assets/images/exercises/calf-raise.jpg',
        'bt012' => 'assets/images/exercises/hamstring-curl.jpg',
        'bt013' => 'assets/images/exercises/yoga-sun-salutation.jpg',
        'bt014' => 'assets/images/exercises/lat-pulldown.jpg',
        'bt015' => 'assets/images/exercises/treadmill.jpg',
        'bt016' => 'assets/images/exercises/high-knees.jpg',
        'bt017' => 'assets/images/exercises/reverse-crunch.jpg',
        'bt018' => 'assets/images/exercises/flutter-kicks.jpg',
    ];
}

function fg_resolve_exercise_image(?string $rawUrl, string $exerciseName = '', ?string $code = null, string $muscleGroup = ''): string {
    $cleanRaw = trim((string)($rawUrl ?? ''));
    if ($cleanRaw !== '' && !preg_match('/^(https?:|data:|blob:)/i', $cleanRaw)) {
        $noQuery = explode('?', $cleanRaw, 2)[0];
        $baseOnly = strtolower(basename(str_replace('\\', '/', $noQuery)));
        if (preg_match('/^[a-z0-9_-]+\.(jpe?g|png|webp)$/i', $baseOnly) && !str_contains($noQuery, '/')) {
            $tryEx = 'assets/images/exercises/' . $baseOnly;
            $absEx = FG_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $tryEx);
            if (is_file($absEx)) return $tryEx;
        }
        $norm = fg_normalize_local_asset($noQuery);
        if ($norm !== null) {
            $abs = FG_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $norm);
            if (is_file($abs)) return $norm;
        }
    }

    $codeMap = fg_exercise_image_map();
    $cleanCode = strtolower(trim((string)($code ?? '')));
    if ($cleanCode !== '' && isset($codeMap[$cleanCode])) {
        $cand = $codeMap[$cleanCode];
        if (is_file(FG_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cand))) {
            return $cand;
        }
    }

    $lowerName = mb_strtolower(trim($exerciseName), 'UTF-8');
    if ($lowerName !== '') {
        $kwRules = [
            [['reverse crunch', 'gập người ngược', 'chân giơ lên'], 'assets/images/exercises/reverse-crunch.jpg'],
            [['flutter kick', 'flutter', 'đá rung'], 'assets/images/exercises/flutter-kicks.jpg'],
            [['high knees', 'bước cao', 'nâng cao đùi', 'nâng cao đầu gối'], 'assets/images/exercises/high-knees.jpg'],
            [['treadmill', 'chạy bộ'], 'assets/images/exercises/treadmill.jpg'],
            [['lat pulldown', 'pulldown', 'kéo cáp'], 'assets/images/exercises/lat-pulldown.jpg'],
            [['yoga', 'sun salutation', 'chào mặt trời', 'cat-cow', 'con mèo', 'cobra', 'downward', 'child', 'tree pose', 'bridge'], 'assets/images/exercises/yoga-sun-salutation.jpg'],
            [['hamstring', 'leg curl', 'co chân sau'], 'assets/images/exercises/hamstring-curl.jpg'],
            [['calf raise', 'bắp chân'], 'assets/images/exercises/calf-raise.jpg'],
            [['burpee', 'nhảy sao'], 'assets/images/exercises/burpee.jpg'],
            [['lunge', 'chùng chân'], 'assets/images/exercises/lunge.jpg'],
            [['plank', 'chống đẩy giữ'], 'assets/images/exercises/plank.jpg'],
            [['tricep', 'dip', 'song song', 'tay sau'], 'assets/images/exercises/tricep-dip.jpg'],
            [['bicep', 'curl', 'cuốn tay', 'tay trước'], 'assets/images/exercises/bicep-curl.jpg'],
            [['pull-up', 'pull up', 'pullup', 'kéo xà', 'hít xà'], 'assets/images/exercises/pull-up.jpg'],
            [['overhead press', 'shoulder press', 'đẩy vai'], 'assets/images/exercises/overhead-press.jpg'],
            [['deadlift', 'nâng tạ đòn'], 'assets/images/exercises/deadlift.jpg'],
            [['squat', 'gánh tạ'], 'assets/images/exercises/squat.jpg'],
            [['bench press', 'push-up', 'push up', 'hít đất', 'đẩy ngực'], 'assets/images/exercises/bench-press.jpg'],
        ];
        foreach ($kwRules as [$keywords, $cand]) {
            foreach ($keywords as $kw) {
                if (str_contains($lowerName, $kw)) {
                    if (is_file(FG_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cand))) {
                        return $cand;
                    }
                }
            }
        }
    }

    $lowerMuscle = mb_strtolower(trim($muscleGroup), 'UTF-8');
    if ($lowerMuscle !== '') {
        $muscleFallback = [
            'ngực' => 'assets/images/exercises/bench-press.jpg',
            'lưng' => 'assets/images/exercises/lat-pulldown.jpg',
            'vai' => 'assets/images/exercises/overhead-press.jpg',
            'tay trước' => 'assets/images/exercises/bicep-curl.jpg',
            'tay sau' => 'assets/images/exercises/tricep-dip.jpg',
            'bụng' => 'assets/images/exercises/plank.jpg',
            'chân trước' => 'assets/images/exercises/squat.jpg',
            'chân sau' => 'assets/images/exercises/hamstring-curl.jpg',
            'mông' => 'assets/images/exercises/lunge.jpg',
            'bắp chân' => 'assets/images/exercises/calf-raise.jpg',
            'toàn thân' => 'assets/images/exercises/burpee.jpg',
        ];
        foreach ($muscleFallback as $mk => $cand) {
            if (str_contains($lowerMuscle, $mk)) {
                if (is_file(FG_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cand))) {
                    return $cand;
                }
            }
        }
    }

    return FG_DEFAULT_EXERCISE_IMAGE;
}
