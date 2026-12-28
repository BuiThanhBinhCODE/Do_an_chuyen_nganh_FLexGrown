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
fg_verify_csrf_origin();
$pdo = fg_db();
fg_ensure_account_schema($pdo);
$admin = fg_require_role(['admin'], $pdo);

if ($method === 'GET' && $action === 'overview') {
    $users = $pdo->query(
        'SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name, u.Email AS email,
                r.Ten_Vai_Tro AS role, u.Gioi_Tinh AS gender, u.Chuyen_Mon AS specialty,
                u.Avatar_Url AS avatarUrl,
                u.Diem_Uy_Tin AS reputationScore,
                u.Khoa_Nhan_Hoc_Vien AS acceptingStudentsLocked,
                u.Trang_Thai AS active, DATE_FORMAT(u.Ngay_Tao, "%Y-%m-%d") AS createdAt,
                DATE_FORMAT(u.Lan_Dang_Nhap_Cuoi, "%Y-%m-%d %H:%i") AS lastLoginAt,
                DATEDIFF(NOW(), COALESCE(u.Lan_Dang_Nhap_Cuoi, u.Ngay_Tao)) AS daysInactive,
                c.Ho_Ten AS coachName,
                (SELECT COUNT(*) FROM Nguoi_Dung st WHERE st.Ma_Coach_Phu_Trach = u.Ma_Nguoi_Dung AND st.Trang_Thai = 1) AS studentCount,
                (SELECT BMI FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = u.Ma_Nguoi_Dung ORDER BY Ngay_Cap_Nhat DESC LIMIT 1) AS bmi,
                (SELECT Can_Nang_Kg FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = u.Ma_Nguoi_Dung ORDER BY Ngay_Cap_Nhat DESC LIMIT 1) AS weight
         FROM Nguoi_Dung u
         JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
         LEFT JOIN Nguoi_Dung c ON c.Ma_Nguoi_Dung = u.Ma_Coach_Phu_Trach
         ORDER BY FIELD(r.Ten_Vai_Tro, "admin", "coach", "user"), u.Ma_Nguoi_Dung ASC'
    )->fetchAll();

    $coaches = array_values(array_filter($users, static fn($u) => $u['role'] === 'coach'));
    $members = array_values(array_filter($users, static fn($u) => $u['role'] === 'user'));

    $appRows = $pdo->query(
        'SELECT a.*, u.Ho_Ten AS userName, u.Email AS userEmail, u.Avatar_Url AS avatarUrl,
                rv.Ho_Ten AS reviewerName
         FROM coach_applications a
         JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = a.user_id
         LEFT JOIN Nguoi_Dung rv ON rv.Ma_Nguoi_Dung = a.reviewed_by
         ORDER BY FIELD(a.status, "pending", "approved", "rejected"), a.id DESC
         LIMIT 80'
    )->fetchAll();
    $coachApplications = array_map(static fn($a) => [
        'id' => (int)$a['id'],
        'userId' => (int)$a['user_id'],
        'userName' => $a['userName'],
        'userEmail' => $a['userEmail'],
        'avatarUrl' => $a['avatarUrl'],
        'specialties' => json_decode((string)$a['specialties_json'], true) ?: [],
        'quizScore' => (int)$a['quiz_score'],
        'certFiles' => json_decode((string)$a['cert_files_json'], true) ?: [],
        'portfolioPhotos' => json_decode((string)$a['portfolio_photos_json'], true) ?: [],
        'socialLinks' => json_decode((string)$a['social_links_json'], true) ?: [],
        'coachingPackages' => (string)$a['coaching_packages_text'],
        'experienceYears' => (int)$a['experience_years'],
        'bioSummary' => (string)($a['bio_summary'] ?? ''),
        'ethicsAgreed' => (int)$a['ethics_agreed'] === 1,
        'status' => (string)$a['status'],
        'rejectReason' => $a['reject_reason'],
        'reviewerName' => $a['reviewerName'],
        'reviewedAt' => $a['reviewed_at'],
        'createdAt' => $a['created_at'],
    ], $appRows);

    $reputationLogs = $pdo->query(
        'SELECT l.id, l.coach_id AS coachId, c.Ho_Ten AS coachName, c.Email AS coachEmail,
                c.Diem_Uy_Tin AS currentScore, l.delta_score AS delta, l.score_after AS scoreAfter,
                l.event_type AS eventType, l.reason, l.evidence_note AS evidenceNote, l.status,
                DATE_FORMAT(l.created_at, "%Y-%m-%d %H:%i") AS createdAt,
                a.Ho_Ten AS actorName
         FROM coach_reputation_logs l
         JOIN Nguoi_Dung c ON c.Ma_Nguoi_Dung = l.coach_id
         LEFT JOIN Nguoi_Dung a ON a.Ma_Nguoi_Dung = l.actor_id
         ORDER BY FIELD(l.status, "pending_review", "applied", "rejected"), l.id DESC
         LIMIT 80'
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

    $pendingApps = count(array_filter($coachApplications, static fn($a) => $a['status'] === 'pending'));
    $pendingRecoveries = count(array_filter($reputationLogs, static fn($r) => $r['status'] === 'pending_review'));

    $stats = [
        'totalUsers' => count($members),
        'totalCoaches' => count($coaches),
        'totalExercises' => (int)$pdo->query('SELECT COUNT(*) FROM Bai_Tap WHERE Trang_Thai = 1')->fetchColumn(),
        'totalFoods' => (int)$pdo->query('SELECT COUNT(*) FROM Thuc_Pham WHERE Trang_Thai = 1 AND La_Mon_Tuy_Chinh = 0')->fetchColumn(),
        'pendingFoods' => (int)$pdo->query('SELECT COUNT(*) FROM Thuc_Pham WHERE Trang_Thai = 1 AND Trang_Thai_Duyet = "pending_review"')->fetchColumn(),
        'pendingApplications' => $pendingApps,
        'pendingRecoveries' => $pendingRecoveries,
    ];

    json_ok([
        'stats' => $stats,
        'coaches' => $coaches,
        'users' => $members,
        'coachApplications' => $coachApplications,
        'reputationLogs' => $reputationLogs,
        'beverages' => $beverages,
        'emailLogs' => $emailLogs,
        'activityLogs' => $activityLogs,
        'activityStats' => [
            'total' => (int)($actStatsRow['total'] ?? 0),
            'coach' => (int)($actStatsRow['coachCount'] ?? 0),
            'user' => (int)($actStatsRow['userCount'] ?? 0),
            'today' => (int)($actStatsRow['todayCount'] ?? 0),
        ],
        'smtpConfigured' => (fg_env('SMTP_HOST', '') !== '' && fg_env('SMTP_USER', '') !== '' && (fg_env('SMTP_APP_PASSWORD', '') !== '' || fg_env('SMTP_PASS', '') !== '')),
        'isLocalEnv' => fg_is_local_env(),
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
    $chkRole = $pdo->prepare('SELECT r.Ten_Vai_Tro FROM Nguoi_Dung u JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro WHERE u.Ma_Nguoi_Dung = ? LIMIT 1');
    $chkRole->execute([$id]);
    if ($chkRole->fetchColumn() === 'admin') {
        json_error('Không thể khóa tài khoản Quản trị viên (Admin).', 403);
    }
    $active = !empty($body['active']) ? 1 : 0;
    $pdo->prepare('UPDATE Nguoi_Dung SET Trang_Thai = ? WHERE Ma_Nguoi_Dung = ?')->execute([$active, $id]);
    json_ok(['message' => $active ? 'Đã mở khóa tài khoản.' : 'Đã tạm khóa tài khoản.']);
}

if ($method === 'POST' && $action === 'restore_exercise') {
    $id = (int)($body['id'] ?? 0);
    if ($id <= 0) json_error('Thiếu mã bài tập cần khôi phục.', 422);
    $pdo->prepare('UPDATE Bai_Tap SET Trang_Thai = 1 WHERE Ma_Bai_Tap = ?')->execute([$id]);
    json_ok(['message' => 'Đã khôi phục bài tập về danh mục hoạt động!']);
}

if ($method === 'POST' && $action === 'restore_food') {
    $id = (int)($body['id'] ?? 0);
    if ($id <= 0) json_error('Thiếu mã món ăn cần khôi phục.', 422);
    $pdo->prepare('UPDATE Thuc_Pham SET Trang_Thai = 1 WHERE Ma_Thuc_Pham = ?')->execute([$id]);
    json_ok(['message' => 'Đã khôi phục món ăn về danh mục hoạt động!']);
}

if ($method === 'POST' && $action === 'approve_food') {
    $id = (int)($body['id'] ?? 0);
    if ($id <= 0) json_error('Thiếu mã món ăn cần duyệt.', 422);
    $st = $pdo->prepare('SELECT Ten_Thuc_Pham FROM Thuc_Pham WHERE Ma_Thuc_Pham = ? LIMIT 1');
    $st->execute([$id]);
    $fName = $st->fetchColumn();
    if (!$fName) json_error('Không tìm thấy món ăn.', 404);

    // Promote AI/User pending food to standard shared DB catalog
    $pdo->prepare(
        'UPDATE Thuc_Pham
         SET La_Mon_Tuy_Chinh = 0, Trang_Thai_Duyet = "approved", Trang_Thai = 1
         WHERE Ma_Thuc_Pham = ?'
    )->execute([$id]);
    json_ok(['message' => "Đã duyệt món \"{$fName}\" vào Danh mục chuẩn dùng chung cho toàn hệ thống!"]);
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
        'mailError' => fg_is_local_env() ? $mailRes['error'] : null,
        'message' => $msg,
    ]);
}

// ---------- ADMIN REVIEW COACH APPLICATION (Phê duyệt / Từ chối hồ sơ đăng ký Coach) ----------
if ($method === 'POST' && $action === 'review_coach_application') {
    $appId = (int)($body['id'] ?? 0);
    $decision = strtolower(trim((string)($body['decision'] ?? '')));
    $rejectReason = trim((string)($body['rejectReason'] ?? ''));

    if ($appId <= 0 || !in_array($decision, ['approve', 'reject'], true)) {
        json_error('Thiếu mã hồ sơ hoặc quyết định duyệt không hợp lệ.', 422);
    }

    $st = $pdo->prepare(
        'SELECT a.*, u.Ho_Ten AS userName, u.Email AS userEmail
         FROM coach_applications a
         JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = a.user_id
         WHERE a.id = ? LIMIT 1'
    );
    $st->execute([$appId]);
    $app = $st->fetch();
    if (!$app) json_error('Không tìm thấy hồ sơ đăng ký Coach.', 404);
    if ($app['status'] !== 'pending') {
        json_error('Hồ sơ này đã được xử lý trước đó.', 409);
    }

    if ($decision === 'reject') {
        if (mb_strlen($rejectReason) < 5) {
            json_error('Vui lòng nhập rõ lý do từ chối hồ sơ (tối thiểu 5 ký tự) để ứng viên biết cách cải thiện.', 422);
        }
        $pdo->prepare(
            'UPDATE coach_applications SET status = "rejected", reject_reason = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?'
        )->execute([$rejectReason, $admin['id'], $appId]);

        $mailHtml = fg_build_coach_app_rejected_email((string)$app['userName'], $rejectReason, $admin['name']);
        $mailRes = fg_send_system_mail(
            $pdo,
            (string)$app['userEmail'],
            (string)$app['userName'],
            'coach_app_rejected',
            '[FlexGrown] Kết quả xét duyệt hồ sơ Coach / PT',
            $mailHtml,
            $rejectReason,
            $admin['id']
        );
        json_ok([
            'mailId' => $mailRes['mailId'],
            'message' => "Đã từ chối hồ sơ Coach của {$app['userName']}, lưu lý do và gửi thông báo tới {$app['userEmail']}.",
        ]);
    }

    // Approve -> Promote User to Coach & Initialize Reputation Score = 90/100
    $specs = json_decode((string)$app['specialties_json'], true) ?: [];
    $specStr = mb_substr(implode(', ', $specs) ?: 'Huấn luyện viên cá nhân (PT)', 0, 175);
    $targetUserId = (int)$app['user_id'];

    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            'UPDATE coach_applications SET status = "approved", reject_reason = NULL, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?'
        )->execute([$admin['id'], $appId]);

        $pdo->prepare(
            'UPDATE Nguoi_Dung
             SET Ma_Vai_Tro = 2, Chuyen_Mon = ?, Danh_Hieu = COALESCE(Danh_Hieu, "Coach / PT Chính thức"),
                 Diem_Uy_Tin = 90, Khoa_Nhan_Hoc_Vien = 0
             WHERE Ma_Nguoi_Dung = ?'
        )->execute([$specStr, $targetUserId]);

        $pdo->prepare(
            'INSERT INTO coach_reputation_logs (coach_id, delta_score, score_after, event_type, reason, status, actor_id)
             VALUES (?, 0, 90, "init_approved", ?, "applied", ?)'
        )->execute([$targetUserId, "Phê duyệt hồ sơ Coach #{$appId} (Test {$app['quiz_score']}/5) · Khởi tạo Thanh Uy Tín 90/100.", $admin['id']]);

        $pdo->commit();
        $mailHtml = fg_build_coach_app_approved_email((string)$app['userName'], $admin['name']);
        fg_send_system_mail(
            $pdo,
            (string)$app['userEmail'],
            (string)$app['userName'],
            'coach_app_approved',
            '[FlexGrown] Chúc mừng! Hồ sơ Coach / PT của bạn đã được phê duyệt',
            $mailHtml,
            'Phê duyệt hồ sơ Coach #' . $appId,
            $admin['id']
        );
        json_ok(['message' => "Đã phê duyệt {$app['userName']} trở thành Coach / PT chính thức (Thanh Uy Tín khởi đầu: 90/100)!"]);
    } catch (Throwable $e) {
        $pdo->rollBack();
        json_error('Lỗi phê duyệt hồ sơ Coach.' . (fg_is_local_env() ? ' ' . $e->getMessage() : ''), 500);
    }
}

// ---------- ADMIN ADJUST COACH REPUTATION SCORE (+/- kèm Log minh bạch, tự khóa < 70) ----------
if ($method === 'POST' && $action === 'adjust_coach_reputation') {
    $coachId = (int)($body['coachId'] ?? 0);
    $eventType = trim((string)($body['eventType'] ?? ''));
    $delta = (int)($body['delta'] ?? 0);
    $reason = trim((string)($body['reason'] ?? ''));
    $evidence = trim((string)($body['evidenceNote'] ?? ''));

    $allowedEvents = [
        'violation_tpbs'              => ['defaultDelta' => -25, 'label' => 'Vi phạm: Ép bán thực phẩm bổ sung bất chấp'],
        'violation_neglect'           => ['defaultDelta' => -15, 'label' => 'Vi phạm: Bỏ bê / không theo sát học viên'],
        'violation_bad_plan'          => ['defaultDelta' => -15, 'label' => 'Vi phạm: Giáo án/thực đơn sai kỹ thuật gây rủi ro'],
        'student_verified_completion' => ['defaultDelta' => 5,   'label' => 'Thưởng: Học viên hoàn thành lộ trình có AI Verified & đánh giá tốt'],
        'admin_bonus'                 => ['defaultDelta' => 10,  'label' => 'Cộng điểm uy tín sau rà soát chất lượng'],
    ];
    if ($coachId <= 0 || !isset($allowedEvents[$eventType])) {
        json_error('Thiếu Coach hoặc loại sự kiện uy tín không hợp lệ.', 422);
    }
    if ($delta === 0) $delta = $allowedEvents[$eventType]['defaultDelta'];
    $delta = max(-40, min(30, $delta));
    if ($reason === '') $reason = $allowedEvents[$eventType]['label'];

    $res = fg_adjust_coach_reputation($pdo, $coachId, $delta, $eventType, $reason, $admin['id'], $evidence, 'applied');
    $lockNotice = $res['locked']
        ? ' ⚠️ Điểm < 70: Hệ thống đã TỰ ĐỘNG KHÓA nhận học viên mới & ẩn khỏi đề xuất!'
        : ' ✓ Đủ chuẩn hoạt động & nhận học viên mới.';

    json_ok([
        'result' => $res,
        'message' => "Đã cập nhật Uy tín của {$res['coachName']}: {$res['oldScore']} → {$res['newScore']}/100." . $lockNotice,
    ]);
}

// ---------- ADMIN REVIEW COACH REPUTATION RECOVERY REQUEST ----------
if ($method === 'POST' && $action === 'review_reputation_recovery') {
    $logId = (int)($body['logId'] ?? 0);
    $decision = strtolower(trim((string)($body['decision'] ?? '')));
    $bonus = max(5, min(35, (int)($body['bonusPoints'] ?? 15)));
    $adminNote = trim((string)($body['adminNote'] ?? ''));

    if ($logId <= 0 || !in_array($decision, ['approve', 'reject'], true)) {
        json_error('Yêu cầu duyệt khôi phục không hợp lệ.', 422);
    }

    $st = $pdo->prepare('SELECT * FROM coach_reputation_logs WHERE id = ? AND event_type = "recovery_request" AND status = "pending_review" LIMIT 1');
    $st->execute([$logId]);
    $req = $st->fetch();
    if (!$req) json_error('Không tìm thấy yêu cầu khôi phục đang chờ duyệt.', 404);

    if ($decision === 'reject') {
        $pdo->prepare('UPDATE coach_reputation_logs SET status = "rejected", evidence_note = CONCAT(COALESCE(evidence_note, ""), "\n[Admin từ chối]: ", ?), actor_id = ? WHERE id = ?')
            ->execute([$adminNote ?: 'Chưa đủ minh chứng cải thiện chất lượng.', $admin['id'], $logId]);
        json_ok(['message' => 'Đã từ chối yêu cầu khôi phục uy tín.']);
    }

    $pdo->prepare('UPDATE coach_reputation_logs SET status = "applied", actor_id = ? WHERE id = ?')->execute([$admin['id'], $logId]);
    $res = fg_adjust_coach_reputation(
        $pdo,
        (int)$req['coach_id'],
        $bonus,
        'recovery_approved',
        'Admin phê duyệt hồ sơ cải thiện & khôi phục Thanh Uy Tín (+' . $bonus . ' điểm)' . ($adminNote !== '' ? " · {$adminNote}" : ''),
        $admin['id']
    );
    json_ok([
        'result' => $res,
        'message' => "Đã duyệt khôi phục Uy tín cho {$res['coachName']}: {$res['oldScore']} → {$res['newScore']}/100" . ($res['locked'] ? ' (vẫn dưới 70).' : ' — Đã mở khóa nhận học viên mới!'),
    ]);
}

if ($method === 'POST' && $action === 'save_beverage') {
    $id = (int)($body['id'] ?? 0);
    $name = trim((string)($body['name'] ?? ''));
    $kcal = (float)($body['kcalPer100ml'] ?? 0);
    $active = isset($body['active']) ? ($body['active'] ? 1 : 0) : 1;

    if ($name === '' || $kcal < 0 || $kcal > 500) {
        json_error('Tên đồ uống không được trống và Calo/100ml phải từ 0 đến 500.', 422);
    }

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

if ($method === 'POST' && $action === 'toggle_beverage') {
    $id = (int)($body['id'] ?? 0);
    if ($id <= 0) json_error('Thiếu mã đồ uống.', 422);
    $active = !empty($body['active']) ? 1 : 0;
    $pdo->prepare('UPDATE Loai_Nuoc SET Trang_Thai = ? WHERE Ma_Loai_Nuoc = ?')->execute([$active, $id]);
    json_ok(['message' => $active ? 'Đã hiện lại loại đồ uống.' : 'Đã ẩn loại đồ uống khỏi danh sách chọn.']);
}

json_error('Hành động Admin không hợp lệ.', 400);
