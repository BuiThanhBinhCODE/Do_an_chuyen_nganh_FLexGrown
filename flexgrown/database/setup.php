<?php
/**
 * FlexGrown – CLI/Browser Database Auto-Importer (Tiện ích hỗ trợ WampServer)
 * Chạy qua CLI: php database/setup.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Chỉ chạy script này qua dòng lệnh CLI: php database/setup.php');
}

$root = dirname(__DIR__);
$envFile = $root . DIRECTORY_SEPARATOR . '.env';
$env = [];
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim($v, " \t\n\r\0\x0B\"'");
    }
}

$host = $env['DB_HOST'] ?? '127.0.0.1';
$port = $env['DB_PORT'] ?? '3306';
$user = $env['DB_USER'] ?? 'root';
$pass = $env['DB_PASS'] ?? '';

$sqlPath = __DIR__ . DIRECTORY_SEPARATOR . 'database_flexgrown.sql';
if (!is_file($sqlPath)) {
    fwrite(STDERR, "Không tìm thấy file SQL: $sqlPath\n");
    exit(1);
}

try {
    $pdo = new PDO(
        "mysql:host={$host};port={$port};charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
        ]
    );
    $sql = file_get_contents($sqlPath);
    $pdo->exec($sql);
    echo "[OK] Đã tạo cơ sở dữ liệu flexgrown_db và nạp dữ liệu mẫu thành công!\n";
} catch (Throwable $e) {
    fwrite(STDERR, "[LỖI KẾT NỐI MYSQL] " . $e->getMessage() . "\n");
    fwrite(STDERR, "Hãy chắc chắn bạn đã bật WampServer (icon màu xanh lá) trước khi chạy lệnh này.\n");
    exit(1);
}
