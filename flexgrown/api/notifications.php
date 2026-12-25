<?php
/**
 * FlexGrown – Real Gmail SMTP Notifications, Behavioral Auto-Cutoff Prediction & Cron Job API (Giai đoạn 4)
 * - GET  /notifications.php                                : Cài đặt email + Tự dự đoán giờ chốt Tracking theo hành vi 7 ngày gần nhất
 * - POST /notifications.php?action=save_settings           : Lưu bật/tắt Email nhắc nước, Email tổng kết ngày, Tự học giờ chốt
 * - POST /notifications.php?action=apply_predicted_cutoff  : Áp dụng khung giờ chốt gợi ý từ 7 ngày gần nhất
 * - POST /notifications.php?action=send_test_email         : Nút "Gửi thử ngay" (water_reminder | daily_summary) qua Gmail SMTP thật để demo hội đồng
 * - GET  /notifications.php?action=run_cron&key=...        : Cron / Scheduled Job tự động gửi nhắc nước & tổng kết cuối ngày cho toàn bộ user bật tính năng
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/mailer.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = trim((string)($_GET['action'] ?? 'status'));
$pdo = fg_db();
fg_ensure_account_schema($pdo);

function fg_is_smtp_ready(): bool {
    return fg_env('SMTP_HOST', 'smtp.gmail.com') !== ''
        && trim(fg_env('SMTP_USER', '')) !== ''
        && (trim(fg_env('SMTP_APP_PASSWORD', '')) !== '' || trim(fg_env('SMTP_PASS', '')) !== '');
}

/**
 * Analyze user's latest daily meal / workout / water timestamps over the last 7 days
 * and predict optimal end-of-day Tracking cutoff time (+30m buffer, rounded to 15m, clamped 19:30–23:30).
 */
function fg_compute_predicted_cutoff(PDO $pdo, int $userId): array {
    $sql = 'SELECT d, MAX(t_min) AS latestMin
            FROM (
              SELECT nk.Ngay_An AS d, HOUR(ct.Thoi_Gian_Ghi) * 60 + MINUTE(ct.Thoi_Gian_Ghi) AS t_min
              FROM Chi_Tiet_Bua_An ct
              JOIN Nhat_Ky_An_Uong nk ON nk.Ma_Nhat_Ky_An = ct.Ma_Nhat_Ky_An
              WHERE nk.Ma_Nguoi_Dung = ? AND nk.Ngay_An >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
              UNION ALL
              SELECT nk.Ngay_Tap AS d, HOUR(ct.Thoi_Gian_Ghi) * 60 + MINUTE(ct.Thoi_Gian_Ghi) AS t_min
              FROM Chi_Tiet_Tap_Luyen ct
              JOIN Nhat_Ky_Tap_Luyen nk ON nk.Ma_Buoi_Tap = ct.Ma_Buoi_Tap
              WHERE nk.Ma_Nguoi_Dung = ? AND nk.Ngay_Tap >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
              UNION ALL
              SELECT DATE(Ngay_Uong) AS d, HOUR(Ngay_Uong) * 60 + MINUTE(Ngay_Uong) AS t_min
              FROM Nhat_Ky_Nuoc_Uong
              WHERE Ma_Nguoi_Dung = ? AND DATE(Ngay_Uong) >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
            ) merged
            GROUP BY d
            ORDER BY d DESC
            LIMIT 7';
    $st = $pdo->prepare($sql);
    $st->execute([$userId, $userId, $userId]);
    $rows = $st->fetchAll();

    if (!$rows) {
        return [
            'predictedCutoffTime' => '22:00',
            'sampleDays' => 0,
            'avgLatestTime' => null,
            'explanation' => 'Chưa có đủ dữ liệu ghi nhận 7 ngày gần nhất — hệ thống gợi ý mặc định 22:00.',
        ];
    }

    $mins = array_map(static fn($r) => (int)$r['latestMin'], $rows);
    sort($mins);
    // 75th percentile of latest daily activity so normal late dinners are included
    $idx = (int)floor((count($mins) - 1) * 0.75);
    $p75 = $mins[$idx];
    $avgMin = (int)round(array_sum($mins) / count($mins));

    // Add 30-min wind-down buffer, round up to nearest 15 minutes, clamp between 19:30 (1170) and 23:30 (1410)
    $rawTarget = $p75 + 30;
    $rounded = (int)(ceil($rawTarget / 15) * 15);
    $clamped = max(1170, min(1410, $rounded));

    $fmt = static fn(int $m): string => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
    $predStr = $fmt($clamped);
    $avgStr = $fmt($avgMin);
    $daysCount = count($rows);

    // Persist predicted cutoff into user_behavior_settings
    $pdo->prepare(
        'INSERT INTO user_behavior_settings (user_id, predicted_cutoff_time)
         VALUES (?, ?)
         ON DUPLICATE KEY UPDATE predicted_cutoff_time = VALUES(predicted_cutoff_time)'
    )->execute([$userId, $predStr . ':00']);

    return [
        'predictedCutoffTime' => $predStr,
        'sampleDays' => $daysCount,
        'avgLatestTime' => $avgStr,
        'explanation' => "Dựa trên {$daysCount} ngày gần nhất (hoạt động ăn/tập muộn nhất trung bình lúc {$avgStr}), hệ thống đề xuất chốt ngày lúc {$predStr}.",
    ];
}

function fg_get_behavior_settings(PDO $pdo, int $userId): array {
    $st = $pdo->prepare(
        'SELECT email_water_enabled AS emailWaterEnabled,
                email_summary_enabled AS emailSummaryEnabled,
                auto_cutoff_enabled AS autoCutoffEnabled,
                TIME_FORMAT(predicted_cutoff_time, "%H:%i") AS predictedCutoffTime,
                DATE_FORMAT(last_water_email_at, "%Y-%m-%d %H:%i") AS lastWaterEmailAt,
                last_summary_email_date AS lastSummaryEmailDate
         FROM user_behavior_settings WHERE user_id = ? LIMIT 1'
    );
    $st->execute([$userId]);
    $row = $st->fetch();
    if (!$row) {
        return [
            'emailWaterEnabled' => false,
            'emailSummaryEnabled' => false,
            'autoCutoffEnabled' => true,
            'predictedCutoffTime' => null,
            'lastWaterEmailAt' => null,
            'lastSummaryEmailDate' => null,
        ];
    }
    return [
        'emailWaterEnabled' => (int)$row['emailWaterEnabled'] === 1,
        'emailSummaryEnabled' => (int)$row['emailSummaryEnabled'] === 1,
        'autoCutoffEnabled' => (int)$row['autoCutoffEnabled'] === 1,
        'predictedCutoffTime' => $row['predictedCutoffTime'] ?: null,
        'lastWaterEmailAt' => $row['lastWaterEmailAt'] ?: null,
        'lastSummaryEmailDate' => $row['lastSummaryEmailDate'] ?: null,
    ];
}

// ==================== SCHEDULED CRON JOB ENDPOINT (Water Reminders + End-of-Day Summary) ====================
if ($method === 'GET' && $action === 'run_cron') {
    $configuredSecret = fg_env('CRON_SECRET', 'flexgrown-cron-2026');
    $providedKey = (string)($_GET['key'] ?? '');
    $isCli = PHP_SAPI === 'cli';
    $curUser = !$isCli ? fg_current_user($pdo) : null;
    $isAdminUser = $curUser && $curUser['role'] === 'admin';

    if (!$isCli && !$isAdminUser && ($configuredSecret === '' || !hash_equals($configuredSecret, $providedKey))) {
        json_error('Thiếu hoặc sai mã CRON_SECRET.', 403);
    }

    $today = date('Y-m-d');
    $todayVN = date('d/m/Y');
    $nowHHMM = date('H:i');
    $waterSent = 0;
    $summarySent = 0;

    $rows = $pdo->query(
        'SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name, u.Email AS email,
                TIME_FORMAT(u.Gio_Chot_Ngay, "%H:%i") AS cutoffTime,
                s.email_water_enabled, s.email_summary_enabled, s.auto_cutoff_enabled,
                s.last_water_email_at, s.last_summary_email_date
         FROM Nguoi_Dung u
         JOIN user_behavior_settings s ON s.user_id = u.Ma_Nguoi_Dung
         WHERE u.Trang_Thai = 1 AND (s.email_water_enabled = 1 OR s.email_summary_enabled = 1)'
    )->fetchAll();

    foreach ($rows as $u) {
        $id = (int)$u['id'];
        $summary = fg_recalc_daily_summary($pdo, $id, $today);
        $bio = $pdo->query('SELECT Nuoc_Muc_Tieu_Ml AS water FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = ' . $id . ' ORDER BY Ngay_Cap_Nhat DESC LIMIT 1')->fetch();
        $goal = $pdo->query('SELECT Calo_Muc_Tieu AS targetCalories FROM Muc_Tieu_The_Hinh WHERE Ma_Nguoi_Dung = ' . $id . ' AND Trang_Thai = 1 ORDER BY Ma_Muc_Tieu DESC LIMIT 1')->fetch();
        $targetWater = $bio ? (int)$bio['water'] : 2000;
        $summary['targetWaterMl'] = $targetWater;
        $summary['targetCalories'] = $goal ? (float)$goal['targetCalories'] : $summary['tdeeBase'];

        // 1. Water Reminder Email (if enabled, between 07:30-21:30, < 90% water target, and >= 2h since last mail)
        if ((int)$u['email_water_enabled'] === 1 && $nowHHMM >= '07:30' && $nowHHMM <= '21:30' && $summary['waterMl'] < (int)($targetWater * 0.9)) {
            $lastW = $u['last_water_email_at'] ? strtotime((string)$u['last_water_email_at']) : 0;
            if ((time() - $lastW) >= 7200) {
                $html = fg_build_water_reminder_email((string)$u['name'], (int)$summary['waterMl'], $targetWater);
                fg_send_system_mail($pdo, (string)$u['email'], (string)$u['name'], 'water_reminder', '[FlexGrown] Nhắc nhở uống nước hôm nay', $html, "Đã uống {$summary['waterMl']}/{$targetWater} ml", $id);
                $pdo->prepare('UPDATE user_behavior_settings SET last_water_email_at = NOW() WHERE user_id = ?')->execute([$id]);
                $waterSent++;
            }
        }

        // 2. End-of-Day Tracking Summary Email (if enabled, past cutoff time, not sent today)
        $cutoff = (string)($u['cutoffTime'] ?: '22:00');
        if ((int)$u['email_summary_enabled'] === 1 && $nowHHMM >= $cutoff && (string)($u['last_summary_email_date'] ?? '') !== $today) {
            $html = fg_build_daily_summary_email((string)$u['name'], $todayVN, $summary);
            fg_send_system_mail($pdo, (string)$u['email'], (string)$u['name'], 'daily_summary', "[FlexGrown] Tổng kết Calo In/Out ngày {$todayVN}", $html, "Tổng kết cuối ngày ({$cutoff})", $id);
            $pdo->prepare('UPDATE user_behavior_settings SET last_summary_email_date = ? WHERE user_id = ?')->execute([$today, $id]);
            $summarySent++;
        }
    }

    json_ok([
        'date' => $today,
        'waterRemindersSent' => $waterSent,
        'dailySummariesSent' => $summarySent,
        'message' => "Cron hoàn tất: đã gửi {$waterSent} email nhắc nước và {$summarySent} email tổng kết cuối ngày.",
    ]);
}

// ==================== AUTHENTICATED USER NOTIFICATION ENDPOINTS ====================
fg_verify_csrf_origin();
$user = fg_require_auth($pdo);
$uid = $user['id'];

if ($method === 'GET') {
    $prediction = fg_compute_predicted_cutoff($pdo, $uid);
    $settings = fg_get_behavior_settings($pdo, $uid);

    // If auto_cutoff_enabled & we have >= 2 real days of behavioral data, seamlessly keep cutoff up to date if unchanged manually
    json_ok([
        'settings' => $settings,
        'prediction' => $prediction,
        'currentCutoffTime' => $user['cutoffTime'] ?: '22:00',
        'userEmail' => $user['email'],
        'smtpConfigured' => fg_is_smtp_ready(),
    ]);
}

$body = read_json_body();

if ($method === 'POST' && $action === 'save_settings') {
    $waterOn = !empty($body['emailWaterEnabled']) ? 1 : 0;
    $summaryOn = !empty($body['emailSummaryEnabled']) ? 1 : 0;
    $autoCutoff = !empty($body['autoCutoffEnabled']) ? 1 : 0;

    $pdo->prepare(
        'INSERT INTO user_behavior_settings (user_id, email_water_enabled, email_summary_enabled, auto_cutoff_enabled)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
          email_water_enabled = VALUES(email_water_enabled),
          email_summary_enabled = VALUES(email_summary_enabled),
          auto_cutoff_enabled = VALUES(auto_cutoff_enabled)'
    )->execute([$uid, $waterOn, $summaryOn, $autoCutoff]);

    $pred = fg_compute_predicted_cutoff($pdo, $uid);
    if ($autoCutoff === 1 && $pred['sampleDays'] >= 2) {
        $pdo->prepare('UPDATE Nguoi_Dung SET Gio_Chot_Ngay = ? WHERE Ma_Nguoi_Dung = ?')
            ->execute([$pred['predictedCutoffTime'] . ':00', $uid]);
    }

    json_ok([
        'settings' => fg_get_behavior_settings($pdo, $uid),
        'prediction' => $pred,
        'message' => 'Đã lưu cài đặt thông báo Gmail & tự học giờ chốt ngày!',
    ]);
}

if ($method === 'POST' && $action === 'apply_predicted_cutoff') {
    $pred = fg_compute_predicted_cutoff($pdo, $uid);
    $cutoff = $pred['predictedCutoffTime'];
    $pdo->prepare('UPDATE Nguoi_Dung SET Gio_Chot_Ngay = ? WHERE Ma_Nguoi_Dung = ?')->execute([$cutoff . ':00', $uid]);
    fg_recalc_daily_summary($pdo, $uid, date('Y-m-d'));
    json_ok([
        'cutoffTime' => $cutoff,
        'message' => "Đã cập nhật khung giờ chốt ngày tự động theo thói quen 7 ngày qua: {$cutoff}!",
    ]);
}

if ($method === 'POST' && $action === 'send_test_email') {
    $type = trim((string)($body['type'] ?? 'daily_summary'));
    if (!in_array($type, ['water_reminder', 'daily_summary'], true)) {
        json_error('Loại email thử nghiệm không hợp lệ (water_reminder | daily_summary).', 422);
    }

    // Rate limit test emails (max 5 / 2 minutes)
    $now = time();
    $hits = array_values(array_filter($_SESSION['fg_test_mail_hits'] ?? [], static fn($t) => ($now - (int)$t) < 120));
    if (count($hits) >= 5) {
        json_error('Bạn gửi email thử hơi nhanh (tối đa 5 email / 2 phút). Vui lòng đợi lát rồi thử lại.', 429);
    }
    $hits[] = $now;
    $_SESSION['fg_test_mail_hits'] = $hits;

    $date = (isset($body['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$body['date'])) ? (string)$body['date'] : date('Y-m-d');
    $dateVN = date('d/m/Y', strtotime($date));
    $summary = fg_recalc_daily_summary($pdo, $uid, $date);
    $bio = $pdo->query('SELECT Nuoc_Muc_Tieu_Ml AS water FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = ' . $uid . ' ORDER BY Ngay_Cap_Nhat DESC LIMIT 1')->fetch();
    $goal = $pdo->query('SELECT Calo_Muc_Tieu AS targetCalories FROM Muc_Tieu_The_Hinh WHERE Ma_Nguoi_Dung = ' . $uid . ' AND Trang_Thai = 1 ORDER BY Ma_Muc_Tieu DESC LIMIT 1')->fetch();
    $targetWater = $bio ? (int)$bio['water'] : 2000;
    $summary['targetWaterMl'] = $targetWater;
    $summary['targetCalories'] = $goal ? (float)$goal['targetCalories'] : $summary['tdeeBase'];

    $tk = $pdo->prepare('SELECT Nhan_Xet_Ngay FROM Thong_Ke_Tien_Do WHERE Ma_Nguoi_Dung = ? AND Ngay_Ghi_Nhan = ? LIMIT 1');
    $tk->execute([$uid, $date]);
    $summary['feedback'] = (string)($tk->fetchColumn() ?: '');

    if ($type === 'water_reminder') {
        $subject = '[FlexGrown] Nhắc nhở uống nước hôm nay';
        $html = fg_build_water_reminder_email($user['name'], (int)$summary['waterMl'], $targetWater);
        $reason = "Gửi thử Email nhắc uống nước ({$summary['waterMl']}/{$targetWater} ml)";
    } else {
        $subject = "[FlexGrown] Tổng kết Calo In/Out ngày {$dateVN}";
        $html = fg_build_daily_summary_email($user['name'], $dateVN, $summary);
        $reason = "Gửi thử Email tổng kết Tracking ngày {$dateVN}";
    }

    $mailRes = fg_send_system_mail($pdo, $user['email'], $user['name'], $type, $subject, $html, $reason, $uid);
    fg_log_activity($pdo, $user, 'tracking', 'send_test_email', $reason . ' → ' . $user['email']);

    $canLocalOutbox = fg_is_local_env() && $mailRes['deliveryMode'] === 'local_outbox';
    $msg = $mailRes['sent']
        ? "Đã gửi Email thật tới {$user['email']}! Hãy kiểm tra Hộp thư đến (hoặc mục Spam)."
        : ($canLocalOutbox
            ? "Đã tạo Email mẫu gửi tới {$user['email']} (chưa cấu hình SMTP_APP_PASSWORD trong .env nên lưu vào Hộp thư Local — bấm Xem trước ngay!)."
            : (fg_is_local_env()
                ? "Không gửi được SMTP ({$mailRes['error']}) — đã lưu bản ghi vào Lịch sử Email."
                : "Không gửi được Email lúc này. Vui lòng thử lại sau."));

    json_ok([
        'mailId' => $mailRes['mailId'],
        'sent' => $mailRes['sent'],
        'deliveryMode' => $mailRes['deliveryMode'],
        'canPreviewLocal' => $canLocalOutbox,
        'error' => fg_is_local_env() ? $mailRes['error'] : null,
        'message' => $msg,
    ]);
}

json_error('Hành động thông báo không hợp lệ.', 400);
