<?php
/**
 * FlexGrown – Authentication & Role Verification API (FR01, NFR02, NFR03)
 * Hỗ trợ 3 thực thể: User / Coach-PT (chung cổng Login/Register + xác thực mã Coach) & Admin (cổng riêng)
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/mailer.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';
$pdo = fg_db();
fg_ensure_account_schema($pdo);

if ($action === 'me' && $method === 'GET') {
    $user = fg_current_user($pdo);
    if (!$user) {
        json_ok(['authenticated' => false, 'user' => null]);
    }

    // Fetch latest bio & active goal
    $bStmt = $pdo->prepare(
        'SELECT Tuoi AS age, Chieu_Cao_Cm AS height, Can_Nang_Kg AS weight,
                Muc_Do_Van_Dong AS activityLevel, He_So_Van_Dong AS palFactor,
                BMI AS bmi, Phan_Loai_BMI AS bmiLabel, BMR AS bmr, TDEE AS tdee,
                Nuoc_Muc_Tieu_Ml AS water, Ngay_Cap_Nhat AS updatedAt
         FROM Ho_So_Sinh_Trac_Hoc
         WHERE Ma_Nguoi_Dung = ?
         ORDER BY Ngay_Cap_Nhat DESC, Ma_Ho_So DESC LIMIT 1'
    );
    $bStmt->execute([$user['id']]);
    $bio = $bStmt->fetch() ?: null;

    $gStmt = $pdo->prepare(
        'SELECT Ma_Muc_Tieu AS id, Loai_Muc_Tieu AS goalType, Can_Nang_Muc_Tieu AS targetWeight,
                Toc_Do_Kg_Tuan AS rateKgPerWeek, Calo_Muc_Tieu AS targetCalories,
                Ty_Le_Protein AS proteinPct, Ty_Le_Carb AS carbPct, Ty_Le_Fat AS fatPct,
                Ngay_Bat_Dau AS startDate
         FROM Muc_Tieu_The_Hinh
         WHERE Ma_Nguoi_Dung = ? AND Trang_Thai = 1
         ORDER BY Ma_Muc_Tieu DESC LIMIT 1'
    );
    $gStmt->execute([$user['id']]);
    $goal = $gStmt->fetch() ?: null;

    json_ok([
        'authenticated' => true,
        'user' => $user,
        'bio' => $bio,
        'goal' => $goal,
    ]);
}

if ($action === 'logout' && $method === 'POST') {
    $leaving = fg_current_user($pdo);
    if ($leaving) {
        $rl = $leaving['role'] === 'coach' ? 'Coach / PT' : 'Người dùng';
        fg_log_activity($pdo, $leaving, 'auth', 'logout', "Đăng xuất khỏi hệ thống ({$rl})");
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    json_ok(['message' => 'Đã đăng xuất thành công.']);
}

if ($action === 'register' && $method === 'POST') {
    $body = read_json_body();
    $name = trim((string)($body['name'] ?? ''));
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $password = (string)($body['password'] ?? '');
    $confirm = (string)($body['confirmPassword'] ?? '');
    $requestedRole = strtolower(trim((string)($body['accountType'] ?? 'user'))); // 'user' | 'coach'
    $coachCode = trim((string)($body['coachCode'] ?? ''));
    $specialty = trim((string)($body['specialty'] ?? ''));

    $errors = [];
    if (mb_strlen($name) < 2) $errors[] = 'Họ tên phải có ít nhất 2 ký tự.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email không hợp lệ.';
    if (strlen($password) < 6 || !preg_match('/[a-zA-Z]/', $password) || !preg_match('/\d/', $password)) {
        $errors[] = 'Mật khẩu tối thiểu 6 ký tự, gồm cả chữ và số.';
    }
    if ($password !== $confirm) $errors[] = 'Xác nhận mật khẩu không khớp.';
    if ($errors) json_error($errors[0], 422, ['errors' => $errors]);

    // Check duplicate email
    $dup = $pdo->prepare('SELECT Ma_Nguoi_Dung FROM Nguoi_Dung WHERE Email = ? LIMIT 1');
    $dup->execute([$email]);
    if ($dup->fetch()) {
        json_error('Email này đã được đăng ký trong hệ thống.', 409, ['errors' => ['Email này đã được đăng ký trong hệ thống.']]);
    }

    $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);

    // Create account as User first, then validate Coach code if requested
    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare(
            'INSERT INTO Nguoi_Dung (Ma_Vai_Tro, Ho_Ten, Email, Mat_Khau_Hash, Gioi_Tinh, Chuyen_Mon, Trang_Thai)
             VALUES (1, ?, ?, ?, "Nam", ?, 1)'
        );
        $ins->execute([$name, $email, $hash, $specialty !== '' ? $specialty : null]);
        $newId = (int)$pdo->lastInsertId();

        $assignedRole = 'user';
        $coachFallback = false;
        $notice = 'Đăng ký tài khoản Người dùng thành công!';

        if ($requestedRole === 'coach') {
            $check = fg_validate_and_consume_coach_code($pdo, $coachCode, $newId);
            if ($check['valid']) {
                $pdo->prepare('UPDATE Nguoi_Dung SET Ma_Vai_Tro = 2, Chuyen_Mon = ? WHERE Ma_Nguoi_Dung = ?')
                    ->execute([$specialty !== '' ? $specialty : 'Huấn luyện viên cá nhân (PT)', $newId]);
                $assignedRole = 'coach';
                $notice = 'Xác thực Mã thành viên Coach (' . $check['code'] . ') thành công! Chào mừng Coach/PT.';
            } else {
                $coachFallback = true;
                $notice = $check['reason'] . ' Hệ thống đã tự động tạo và chuyển bạn sang tài khoản Người dùng (User) bình thường.';
            }
        }

        $pdo->commit();
        session_regenerate_id(true);
        $_SESSION['fg_user_id'] = $newId;

        $user = fg_current_user($pdo);
        $rl = $assignedRole === 'coach' ? 'Coach / PT' : 'Người dùng';
        fg_log_activity($pdo, $user, 'auth', 'register', "Đăng ký tài khoản mới ({$rl})" . ($assignedRole === 'coach' ? " · Kích hoạt mã Coach" : ''));
        json_ok([
            'user' => $user,
            'assignedRole' => $assignedRole,
            'coachFallback' => $coachFallback,
            'isNewUser' => $assignedRole === 'user',
            'message' => $notice,
        ], 201);
    } catch (Throwable $e) {
        $pdo->rollBack();
        json_error('Lỗi tạo tài khoản: ' . $e->getMessage(), 500);
    }
}

if ($action === 'login' && $method === 'POST') {
    $body = read_json_body();
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $password = (string)($body['password'] ?? '');
    $selectedRole = strtolower(trim((string)($body['selectedRole'] ?? 'user'))); // 'user' | 'coach'
    $coachCode = trim((string)($body['coachCode'] ?? ''));

    if ($email === '' || $password === '') {
        json_error('Vui lòng nhập đầy đủ email và mật khẩu.', 422);
    }

    $stmt = $pdo->prepare(
        'SELECT u.*, r.Ten_Vai_Tro AS role
         FROM Nguoi_Dung u
         JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
         WHERE u.Email = ? LIMIT 1'
    );
    $stmt->execute([$email]);
    $row = $stmt->fetch();

    if (!$row || !password_verify($password, (string)$row['Mat_Khau_Hash'])) {
        json_error('Email hoặc mật khẩu không chính xác.', 401);
    }
    if ((int)$row['Trang_Thai'] !== 1) {
        json_error('Tài khoản này đang bị tạm khóa. Vui lòng liên hệ Quản trị viên.', 403);
    }
    // Admin must use the dedicated admin login portal
    if ($row['role'] === 'admin') {
        json_error('Tài khoản Quản trị viên vui lòng đăng nhập tại Cổng Admin riêng (pages/admin-login.html).', 403, [
            'code' => 'USE_ADMIN_PORTAL',
            'redirect' => 'admin-login.html',
        ]);
    }

    $userId = (int)$row['Ma_Nguoi_Dung'];
    $actualRole = (string)$row['role'];
    $coachFallback = false;
    $notice = 'Đăng nhập thành công! Chào mừng ' . $row['Ho_Ten'] . '.';

    // Handle role selection on shared User/Coach login screen
    if ($selectedRole === 'coach') {
        if ($actualRole === 'coach') {
            $notice = 'Đăng nhập thành công với vai trò Coach/PT – ' . $row['Ho_Ten'] . '.';
        } else {
            // Existing user trying to enter as Coach -> require valid Coach membership code
            $check = fg_validate_and_consume_coach_code($pdo, $coachCode, $userId);
            if ($check['valid']) {
                $pdo->prepare('UPDATE Nguoi_Dung SET Ma_Vai_Tro = 2, Chuyen_Mon = COALESCE(Chuyen_Mon, "Huấn luyện viên cá nhân (PT)") WHERE Ma_Nguoi_Dung = ?')
                    ->execute([$userId]);
                $actualRole = 'coach';
                $notice = 'Xác thực Mã Coach (' . $check['code'] . ') thành công! Tài khoản đã được nâng cấp lên Coach/PT.';
            } else {
                $coachFallback = true;
                $notice = $check['reason'] . ' Hệ thống tự động đăng nhập bạn bằng giao diện Người dùng (User) bình thường.';
            }
        }
    }

    session_regenerate_id(true);
    $_SESSION['fg_user_id'] = $userId;
    fg_ensure_account_schema($pdo);
    @$pdo->prepare('UPDATE Nguoi_Dung SET Lan_Dang_Nhap_Cuoi = NOW() WHERE Ma_Nguoi_Dung = ?')->execute([$userId]);
    $user = fg_current_user($pdo);
    $rl = $actualRole === 'coach' ? 'Coach / PT' : 'Người dùng';
    fg_log_activity($pdo, $user, 'auth', 'login', "Đăng nhập vào hệ thống ({$rl})");

    $bioExists = (bool)$pdo->query('SELECT 1 FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = ' . $userId . ' LIMIT 1')->fetchColumn();

    json_ok([
        'user' => $user,
        'coachFallback' => $coachFallback,
        'isNewUser' => ($actualRole === 'user' && !$bioExists),
        'message' => $notice,
    ]);
}

if ($action === 'admin_login' && $method === 'POST') {
    $body = read_json_body();
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $password = (string)($body['password'] ?? '');

    if ($email === '' || $password === '') {
        json_error('Vui lòng nhập email và mật khẩu quản trị.', 422);
    }

    $stmt = $pdo->prepare(
        'SELECT u.*, r.Ten_Vai_Tro AS role
         FROM Nguoi_Dung u
         JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
         WHERE u.Email = ? LIMIT 1'
    );
    $stmt->execute([$email]);
    $row = $stmt->fetch();

    if (!$row || !password_verify($password, (string)$row['Mat_Khau_Hash'])) {
        json_error('Thông tin đăng nhập Quản trị viên không chính xác.', 401);
    }
    if ((int)$row['Trang_Thai'] !== 1) {
        json_error('Tài khoản Quản trị viên đang bị khóa.', 403);
    }
    if ($row['role'] !== 'admin') {
        json_error('Tài khoản này không có quyền Quản trị viên (Admin). Vui lòng dùng trang đăng nhập User / Coach.', 403);
    }

    session_regenerate_id(true);
    $_SESSION['fg_user_id'] = (int)$row['Ma_Nguoi_Dung'];
    fg_ensure_account_schema($pdo);
    @$pdo->prepare('UPDATE Nguoi_Dung SET Lan_Dang_Nhap_Cuoi = NOW() WHERE Ma_Nguoi_Dung = ?')->execute([(int)$row['Ma_Nguoi_Dung']]);
    $user = fg_current_user($pdo);

    json_ok([
        'user' => $user,
        'message' => 'Đăng nhập Cổng Quản trị FlexGrown thành công.',
    ]);
}

// =========================================================================
// FORGOT PASSWORD VIA EMAIL OTP (Email hoặc Tên user đã đăng ký -> OTP -> Đổi MK)
// =========================================================================
function fg_mask_email(string $email): string {
    $parts = explode('@', $email, 2);
    if (count($parts) !== 2) return $email;
    $local = $parts[0];
    $len = strlen($local);
    $masked = $len <= 3 ? substr($local, 0, 1) . '***' : substr($local, 0, 2) . str_repeat('*', max(2, $len - 4)) . substr($local, -2);
    return $masked . '@' . $parts[1];
}

if ($action === 'forgot_password_request' && $method === 'POST') {
    $body = read_json_body();
    $identifier = trim((string)($body['identifier'] ?? ''));
    if ($identifier === '') {
        json_error('Vui lòng nhập địa chỉ Email hoặc Họ tên đã đăng ký tài khoản.', 422);
    }

    // 1. Try matching by exact email first
    $st = $pdo->prepare(
        'SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name, u.Email AS email, u.Trang_Thai AS active, r.Ten_Vai_Tro AS role
         FROM Nguoi_Dung u
         JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
         WHERE LOWER(u.Email) = LOWER(?) LIMIT 1'
    );
    $st->execute([$identifier]);
    $row = $st->fetch();

    // 2. If not matched by email, look up by registered User Name (Ho_Ten)
    if (!$row) {
        $stName = $pdo->prepare(
            'SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name, u.Email AS email, u.Trang_Thai AS active, r.Ten_Vai_Tro AS role
             FROM Nguoi_Dung u
             JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
             WHERE LOWER(TRIM(u.Ho_Ten)) = LOWER(?) LIMIT 2'
        );
        $stName->execute([$identifier]);
        $matches = $stName->fetchAll();
        if (count($matches) > 1) {
            json_error('Có nhiều tài khoản trùng họ tên này. Vui lòng nhập chính xác địa chỉ Email đã đăng ký.', 422);
        }
        $row = $matches[0] ?? null;
    }

    if (!$row) {
        json_error('Không tìm thấy tài khoản nào khớp với Email hoặc Họ tên bạn vừa nhập.', 404);
    }
    if ((int)$row['active'] !== 1) {
        json_error('Tài khoản này đang bị tạm khóa. Vui lòng liên hệ Quản trị viên.', 403);
    }

    $uid = (int)$row['id'];
    $email = (string)$row['email'];
    $name = (string)$row['name'];

    // Invalidate older unused reset OTPs for this account
    $pdo->prepare('UPDATE Xac_Thuc_Email SET Da_Su_Dung = 1 WHERE Ma_Nguoi_Dung = ? AND Loai_Yeu_Cau = "reset_password" AND Da_Su_Dung = 0')
        ->execute([$uid]);

    $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $tokenHash = hash('sha256', bin2hex(random_bytes(24)));
    $expiresAt = date('Y-m-d H:i:s', time() + 15 * 60);

    $pdo->prepare(
        'INSERT INTO Xac_Thuc_Email (Ma_Nguoi_Dung, Email, Loai_Yeu_Cau, Ma_OTP, Token_Hash, Het_Han_Luc, Da_Su_Dung)
         VALUES (?, ?, "reset_password", ?, ?, ?, 0)'
    )->execute([$uid, $email, $otp, $tokenHash, $expiresAt]);

    $subject = '[FlexGrown] Mã OTP khôi phục mật khẩu';
    $html = fg_build_reset_password_email($name, $otp);
    $mailRes = fg_send_system_mail(
        $pdo,
        $email,
        $name,
        'reset_password',
        $subject,
        $html,
        'Người dùng yêu cầu khôi phục mật khẩu qua OTP Email',
        $uid
    );

    $masked = fg_mask_email($email);
    fg_log_activity($pdo, ['id' => $uid, 'name' => $name, 'email' => $email, 'role' => $row['role']], 'auth', 'forgot_password_request', "Yêu cầu gửi mã OTP khôi phục mật khẩu tới {$email}");
    $msg = $mailRes['sent']
        ? "Đã gửi mã OTP 6 số tới email {$masked}. Vui lòng kiểm tra hộp thư và nhập mã OTP."
        : "Đã tạo email chứa mã OTP gửi tới {$masked} (chế độ Local chưa điền SMTP — bạn có thể bấm Mở xem Email ngay bên dưới để lấy mã OTP).";

    json_ok([
        'email' => $email,
        'maskedEmail' => $masked,
        'name' => $name,
        'expiresMinutes' => 15,
        'deliveryMode' => $mailRes['deliveryMode'],
        'mailId' => $mailRes['mailId'],
        'message' => $msg,
    ]);
}

if ($action === 'preview_reset_mail' && $method === 'GET') {
    $mailId = (int)($_GET['id'] ?? 0);
    $email = strtolower(trim((string)($_GET['email'] ?? '')));
    if ($mailId <= 0 || $email === '') json_error('Thiếu thông tin xem email.', 422);
    $st = $pdo->prepare(
        'SELECT * FROM Lich_Su_Email_He_Thong
         WHERE Ma_Email = ? AND LOWER(Email_Nhan) = ? AND Loai_Email = "reset_password" AND Trang_Thai_Gui <> "smtp_sent"
         LIMIT 1'
    );
    $st->execute([$mailId, $email]);
    $m = $st->fetch();
    if (!$m) json_error('Không tìm thấy email cục bộ để xem trước.', 404);
    json_ok([
        'mail' => [
            'subject' => $m['Tieu_De'],
            'toEmail' => $m['Email_Nhan'],
            'sentAt' => $m['Ngay_Gui'],
            'html' => $m['Noi_Dung_Html'],
        ],
    ]);
}

if ($action === 'forgot_password_verify_otp' && $method === 'POST') {
    $body = read_json_body();
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $otp = preg_replace('/\D+/', '', (string)($body['otp'] ?? ''));

    if ($email === '' || strlen($otp) !== 6) {
        json_error('Vui lòng nhập đủ 6 chữ số mã OTP.', 422);
    }

    $st = $pdo->prepare(
        'SELECT Ma_Xac_Thuc, Het_Han_Luc
         FROM Xac_Thuc_Email
         WHERE LOWER(Email) = ? AND Loai_Yeu_Cau = "reset_password" AND Ma_OTP = ? AND Da_Su_Dung = 0
         ORDER BY Ma_Xac_Thuc DESC LIMIT 1'
    );
    $st->execute([$email, $otp]);
    $row = $st->fetch();
    if (!$row) {
        json_error('Mã OTP không chính xác hoặc đã được sử dụng.', 422);
    }
    if (strtotime((string)$row['Het_Han_Luc']) < time()) {
        json_error('Mã OTP đã hết hạn (quá 15 phút). Vui lòng bấm Gửi lại mã mới.', 410);
    }

    json_ok(['verified' => true, 'message' => 'Xác thực mã OTP thành công! Hãy đặt mật khẩu mới của bạn.']);
}

if ($action === 'forgot_password_reset' && $method === 'POST') {
    $body = read_json_body();
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $otp = preg_replace('/\D+/', '', (string)($body['otp'] ?? ''));
    $newPw = (string)($body['newPassword'] ?? '');
    $confirm = (string)($body['confirmPassword'] ?? '');

    if ($email === '' || strlen($otp) !== 6) {
        json_error('Phiên xác thực OTP không hợp lệ. Vui lòng thử lại.', 422);
    }
    if (strlen($newPw) < 6 || !preg_match('/[a-zA-Z]/', $newPw) || !preg_match('/\d/', $newPw)) {
        json_error('Mật khẩu mới tối thiểu 6 ký tự, gồm cả chữ cái và chữ số.', 422);
    }
    if ($newPw !== $confirm) {
        json_error('Xác nhận mật khẩu mới không khớp.', 422);
    }

    $st = $pdo->prepare(
        'SELECT Ma_Xac_Thuc, Ma_Nguoi_Dung, Het_Han_Luc
         FROM Xac_Thuc_Email
         WHERE LOWER(Email) = ? AND Loai_Yeu_Cau = "reset_password" AND Ma_OTP = ? AND Da_Su_Dung = 0
         ORDER BY Ma_Xac_Thuc DESC LIMIT 1'
    );
    $st->execute([$email, $otp]);
    $row = $st->fetch();
    if (!$row) {
        json_error('Mã OTP không hợp lệ hoặc đã sử dụng.', 422);
    }
    if (strtotime((string)$row['Het_Han_Luc']) < time()) {
        json_error('Mã OTP đã hết hạn. Vui lòng gửi lại mã OTP mới.', 410);
    }

    $newHash = password_hash($newPw, PASSWORD_BCRYPT, ['cost' => 10]);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE Nguoi_Dung SET Mat_Khau_Hash = ? WHERE Ma_Nguoi_Dung = ?')
            ->execute([$newHash, (int)$row['Ma_Nguoi_Dung']]);
        $pdo->prepare('UPDATE Xac_Thuc_Email SET Da_Su_Dung = 1 WHERE Ma_Xac_Thuc = ?')
            ->execute([(int)$row['Ma_Xac_Thuc']]);
        $pdo->commit();
        $uInfo = $pdo->prepare('SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name, u.Email AS email, r.Ten_Vai_Tro AS role FROM Nguoi_Dung u JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro WHERE u.Ma_Nguoi_Dung = ? LIMIT 1');
        $uInfo->execute([(int)$row['Ma_Nguoi_Dung']]);
        if ($acc = $uInfo->fetch()) {
            fg_log_activity($pdo, $acc, 'auth', 'forgot_password_reset', 'Đặt lại mật khẩu mới thành công bằng mã OTP Email');
        }
    } catch (Throwable $e) {
        $pdo->rollBack();
        json_error('Không thể cập nhật mật khẩu lúc này: ' . $e->getMessage(), 500);
    }

    json_ok(['email' => $email, 'message' => 'Đổi mật khẩu thành công! Bạn có thể đăng nhập bằng mật khẩu mới ngay bây giờ.']);
}

json_error('Hành động không hợp lệ.', 400);
