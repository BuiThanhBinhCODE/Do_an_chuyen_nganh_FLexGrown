<?php
/**
 * FlexGrown – Admin Dashboard API (FR19, FR20, FR21)
 * Chỉ tài khoản vai trò Admin được phép truy cập
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/mailer.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? 'overview';
$pdo = fg_db();
fg_ensure_account_schema($pdo);
$admin = fg_require_role(['admin'], $pdo);

if ($method === 'GET' && $action === 'overview') {
    $users = $pdo->query(
        'SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name, u.Email AS email,
                r.Ten_Vai_Tro AS role, u.Gioi_Tinh AS gender, u.Chuyen_Mon AS specialty,
                u.Avatar_Url AS avatarUrl,
                u.Trang_Thai AS active, DATE_FORMAT(u.Ngay_Tao, "%Y-%m-%d") AS createdAt,
                DATE_FORMAT(u.Lan_Dang_Nhap_Cuoi, "%Y-%m-%d %H:%i") AS lastLoginAt,
                DATEDIFF(NOW(), COALESCE(u.Lan_Dang_Nhap_Cuoi, u.Ngay_Tao)) AS daysInactive,
                c.Ho_Ten AS coachName,
                (SELECT BMI FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = u.Ma_Nguoi_Dung ORDER BY Ngay_Cap_Nhat DESC LIMIT 1) AS bmi,
                (SELECT Can_Nang_Kg FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = u.Ma_Nguoi_Dung ORDER BY Ngay_Cap_Nhat DESC LIMIT 1) AS weight
         FROM Nguoi_Dung u
         JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
         LEFT JOIN Nguoi_Dung c ON c.Ma_Nguoi_Dung = u.Ma_Coach_Phu_Trach
         ORDER BY FIELD(r.Ten_Vai_Tro, "admin", "coach", "user"), u.Ma_Nguoi_Dung ASC'
    )->fetchAll();

    $coaches = array_values(array_filter($users, static fn($u) => $u['role'] === 'coach'));
    $members = array_values(array_filter($users, static fn($u) => $u['role'] === 'user'));

    $coachCodes = $pdo->query(
        'SELECT mc.Ma_Code_Id AS id, mc.Ma_Coach AS code, mc.Mo_Ta AS description,
                mc.So_Lan_Toi_Da AS maxUses, mc.So_Lan_Da_Dung AS usedCount,
                mc.Trang_Thai AS active, u.Email AS assignedEmail,
                DATE_FORMAT(mc.Ngay_Kich_Hoat, "%Y-%m-%d %H:%i") AS activatedAt
         FROM Ma_Thanh_Vien_Coach mc
         LEFT JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = mc.Ma_Nguoi_Dung_Su_Dung
         ORDER BY mc.Ma_Code_Id ASC'
    )->fetchAll();

    $beverages = $pdo->query(
        'SELECT Ma_Loai_Nuoc AS id, Ten_Loai_Nuoc AS name, So_Calo_Moi_100ml AS kcalPer100ml, Trang_Thai AS active
         FROM Loai_Nuoc ORDER BY Ma_Loai_Nuoc ASC'
    )->fetchAll();

    $emailLogs = $pdo->query(
        'SELECT Ma_Email AS id, Email_Nhan AS toEmail, Ten_Nguoi_Nhan AS toName,
                Loai_Email AS type, Tieu_De AS subject, Ly_Do AS reason,
                Trang_Thai_Gui AS deliveryMode, Chi_Tiet_Loi AS error,
                DATE_FORMAT(Ngay_Gui, "%Y-%m-%d %H:%i") AS sentAt
         FROM Lich_Su_Email_He_Thong
         ORDER BY Ma_Email DESC LIMIT 40'
    )->fetchAll();

    $activityLogs = $pdo->query(
        'SELECT h.Ma_Hoat_Dong AS id, h.Ma_Nguoi_Dung AS userId,
                h.Ho_Ten AS name, h.Email AS email, h.Vai_Tro AS role,
                h.Nhom_Hoat_Dong AS category, h.Hanh_Dong AS actionKey,
                h.Mo_Ta AS description, h.Dia_Chi_IP AS ip,
                DATE_FORMAT(h.Thoi_Gian, "%Y-%m-%d %H:%i") AS createdAt,
                DATE_FORMAT(h.Thoi_Gian, "%Y-%m-%d") AS createdDate,
                u.Avatar_Url AS avatarUrl
         FROM Lich_Su_Hoat_Dong h
         LEFT JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = h.Ma_Nguoi_Dung
         WHERE h.Vai_Tro IN ("coach", "user")
         ORDER BY h.Thoi_Gian DESC, h.Ma_Hoat_Dong DESC
         LIMIT 200'
    )->fetchAll();

    $actStatsRow = $pdo->query(
        'SELECT COUNT(*) AS total,
                SUM(CASE WHEN Vai_Tro = "coach" THEN 1 ELSE 0 END) AS coachCount,
                SUM(CASE WHEN Vai_Tro = "user" THEN 1 ELSE 0 END) AS userCount,
                SUM(CASE WHEN DATE(Thoi_Gian) = CURDATE() THEN 1 ELSE 0 END) AS todayCount
         FROM Lich_Su_Hoat_Dong
         WHERE Vai_Tro IN ("coach", "user")'
    )->fetch();

    $stats = [
        'totalUsers' => count($members),
        'totalCoaches' => count($coaches),
        'totalExercises' => (int)$pdo->query('SELECT COUNT(*) FROM Bai_Tap WHERE Trang_Thai = 1')->fetchColumn(),
        'totalFoods' => (int)$pdo->query('SELECT COUNT(*) FROM Thuc_Pham WHERE Trang_Thai = 1 AND La_Mon_Tuy_Chinh = 0')->fetchColumn(),
        'activeCoachCodes' => (int)$pdo->query('SELECT COUNT(*) FROM Ma_Thanh_Vien_Coach WHERE Trang_Thai = 1 AND So_Lan_Da_Dung < So_Lan_Toi_Da')->fetchColumn(),
    ];

    json_ok([
        'stats' => $stats,
        'coaches' => $coaches,
        'users' => $members,
        'coachCodes' => $coachCodes,
        'beverages' => $beverages,
        'emailLogs' => $emailLogs,
        'activityLogs' => $activityLogs,
        'activityStats' => [
            'total' => (int)($actStatsRow['total'] ?? 0),
            'coach' => (int)($actStatsRow['coachCount'] ?? 0),
            'user' => (int)($actStatsRow['userCount'] ?? 0),
            'today' => (int)($actStatsRow['todayCount'] ?? 0),
        ],
        'smtpConfigured' => (fg_env('SMTP_HOST', '') !== '' && fg_env('SMTP_USER', '') !== '' && fg_env('SMTP_PASS', '') !== ''),
    ]);
}

if ($method === 'GET' && $action === 'preview_mail') {
    $mailId = (int)($_GET['id'] ?? 0);
    $st = $pdo->prepare('SELECT * FROM Lich_Su_Email_He_Thong WHERE Ma_Email = ? LIMIT 1');
    $st->execute([$mailId]);
    $m = $st->fetch();
    if (!$m) json_error('Không tìm thấy bản ghi email.', 404);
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

$body = read_json_body();

if ($method === 'POST' && $action === 'toggle_user_status') {
    $id = (int)($body['id'] ?? 0);
    if ($id <= 0 || $id === $admin['id']) {
        json_error('Không thể khóa chính tài khoản Admin đang đăng nhập.', 422);
    }
    $active = !empty($body['active']) ? 1 : 0;
    $pdo->prepare('UPDATE Nguoi_Dung SET Trang_Thai = ? WHERE Ma_Nguoi_Dung = ?')->execute([$active, $id]);
    json_ok(['message' => $active ? 'Đã mở khóa tài khoản.' : 'Đã tạm khóa tài khoản.']);
}

// ---------- ADMIN DELETE USER / COACH + SEND NOTIFICATION EMAIL WITH REASON ----------
if ($method === 'POST' && $action === 'delete_user') {
    $id = (int)($body['id'] ?? 0);
    $reason = trim((string)($body['reason'] ?? ''));
    $extraNote = trim((string)($body['extraNote'] ?? ''));

    if ($id <= 0 || $id === $admin['id']) {
        json_error('Không thể xóa chính tài khoản Admin đang đăng nhập.', 422);
    }
    if ($reason === '') {
        json_error('Vui lòng chọn hoặc nhập lý do xóa tài khoản để gửi thông báo tới email người dùng.', 422);
    }

    $st = $pdo->prepare(
        'SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name, u.Email AS email, r.Ten_Vai_Tro AS role
         FROM Nguoi_Dung u
         JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
         WHERE u.Ma_Nguoi_Dung = ? LIMIT 1'
    );
    $st->execute([$id]);
    $target = $st->fetch();
    if (!$target) {
        json_error('Tài khoản không tồn tại hoặc đã bị xóa trước đó.', 404);
    }
    if ($target['role'] === 'admin') {
        json_error('Không thể xóa tài khoản có vai trò Quản trị viên (Admin).', 403);
    }

    // Delete uploaded files & user row (CASCADE removes all logs/measurements/photos)
    fg_cleanup_user_uploads($pdo, $id);
    $pdo->prepare('DELETE FROM Nguoi_Dung WHERE Ma_Nguoi_Dung = ?')->execute([$id]);
    fg_sync_coach_codes_json($pdo);

    // Send notification email with chosen reason
    $subject = '[FlexGrown] Thông báo tài khoản của bạn đã bị xóa khỏi hệ thống';
    $html = fg_build_admin_deleted_email(
        (string)$target['name'],
        (string)$target['email'],
        $reason,
        $extraNote !== '' ? $extraNote : null,
        $admin['name']
    );

    $mailRes = fg_send_system_mail(
        $pdo,
        (string)$target['email'],
        (string)$target['name'],
        'admin_delete_notice',
        $subject,
        $html,
        $reason . ($extraNote !== '' ? ' | Ghi chú: ' . $extraNote : ''),
        $admin['id']
    );

    $msg = $mailRes['sent']
        ? "Đã xóa tài khoản {$target['name']} và gửi email thông báo lý do tới {$target['email']}!"
        : "Đã xóa tài khoản {$target['name']} và lưu email thông báo lý do cho {$target['email']} vào Lịch sử Email hệ thống (bạn có thể bấm Xem email ngay).";

    json_ok([
        'deletedUser' => $target,
        'reason' => $reason,
        'deliveryMode' => $mailRes['deliveryMode'],
        'mailId' => $mailRes['mailId'],
        'mailError' => $mailRes['error'],
        'message' => $msg,
    ]);
}

if ($method === 'POST' && $action === 'create_coach_code') {
    $code = strtoupper(trim((string)($body['code'] ?? '')));
    $desc = trim((string)($body['description'] ?? 'Mã thành viên Coach mới'));
    $maxUses = max(1, (int)($body['maxUses'] ?? 1));

    if ($code === '') {
        $code = 'FG-COACH-' . date('Y') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    }
    if (!preg_match('/^[A-Z0-9\-_]{5,40}$/', $code)) {
        json_error('Mã Coach chỉ gồm chữ in hoa, số, dấu gạch ngang (5–40 ký tự).', 422);
    }

    try {
        $pdo->prepare(
            'INSERT INTO Ma_Thanh_Vien_Coach (Ma_Coach, Mo_Ta, So_Lan_Toi_Da, So_Lan_Da_Dung, Trang_Thai)
             VALUES (?, ?, ?, 0, 1)'
        )->execute([$code, $desc, $maxUses]);
        fg_sync_coach_codes_json($pdo);
        json_ok(['code' => $code, 'message' => "Đã tạo mã Coach {$code} và đồng bộ vào config/coach_codes.json!"], 201);
    } catch (PDOException $e) {
        json_error('Mã Coach này đã tồn tại.', 409);
    }
}

if ($method === 'POST' && $action === 'toggle_coach_code') {
    $id = (int)($body['id'] ?? 0);
    $active = !empty($body['active']) ? 1 : 0;
    $pdo->prepare('UPDATE Ma_Thanh_Vien_Coach SET Trang_Thai = ? WHERE Ma_Code_Id = ?')->execute([$active, $id]);
    fg_sync_coach_codes_json($pdo);
    json_ok(['message' => 'Đã cập nhật trạng thái mã Coach!']);
}

if ($method === 'POST' && $action === 'save_beverage') {
    $id = (int)($body['id'] ?? 0);
    $name = trim((string)($body['name'] ?? ''));
    $kcal = max(0.0, (float)($body['kcalPer100ml'] ?? 0));
    $active = isset($body['active']) ? ($body['active'] ? 1 : 0) : 1;

    if ($name === '') json_error('Vui lòng nhập tên loại đồ uống.', 422);

    if ($id > 0) {
        $pdo->prepare('UPDATE Loai_Nuoc SET Ten_Loai_Nuoc = ?, So_Calo_Moi_100ml = ?, Trang_Thai = ? WHERE Ma_Loai_Nuoc = ?')
            ->execute([$name, $kcal, $active, $id]);
        json_ok(['message' => 'Đã cập nhật loại đồ uống!']);
    } else {
        $pdo->prepare('INSERT INTO Loai_Nuoc (Ten_Loai_Nuoc, So_Calo_Moi_100ml, Trang_Thai) VALUES (?, ?, 1)')
            ->execute([$name, $kcal]);
        json_ok(['id' => (int)$pdo->lastInsertId(), 'message' => 'Đã thêm loại đồ uống mới!'], 201);
    }
}

json_error('Hành động Admin không hợp lệ.', 400);
