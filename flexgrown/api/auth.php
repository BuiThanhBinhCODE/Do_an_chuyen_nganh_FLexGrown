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
fg_verify_csrf_origin();

if ($action === 'config' && $method === 'GET') {
    json_ok([
        'isLocalEnv' => fg_is_local_env(),
    ]);
}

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

    // Every new account starts cleanly as User (Ma_Vai_Tro = 1). Becoming Coach requires formal application & Admin review!
    try {
        $ins = $pdo->prepare(
            'INSERT INTO Nguoi_Dung (Ma_Vai_Tro, Ho_Ten, Email, Mat_Khau_Hash, Gioi_Tinh, Onboarding_Done, Trang_Thai)
             VALUES (1, ?, ?, ?, "Nam", 0, 1)'
        );
        $ins->execute([$name, $email, $hash]);
        $newId = (int)$pdo->lastInsertId();

        session_regenerate_id(true);
        $_SESSION['fg_user_id'] = $newId;

        $user = fg_current_user($pdo);
        fg_log_activity($pdo, $user, 'auth', 'register', 'Đăng ký tài khoản Người dùng mới');
        json_ok([
            'user' => $user,
            'assignedRole' => 'user',
            'isNewUser' => true,
            'message' => 'Đăng ký tài khoản thành công! Chào mừng bạn đến với FlexGrown.',
        ], 201);
    } catch (Throwable $e) {
        json_error('Lỗi tạo tài khoản. Vui lòng thử lại sau.' . (fg_is_local_env() ? ' ' . $e->getMessage() : ''), 500);
    }
}

if ($action === 'login' && $method === 'POST') {
    $body = read_json_body();
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $password = (string)($body['password'] ?? '');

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
    $notice = $actualRole === 'coach'
        ? 'Đăng nhập thành công với vai trò Coach / PT – ' . $row['Ho_Ten'] . '.'
        : 'Đăng nhập thành công! Chào mừng ' . $row['Ho_Ten'] . '.';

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
        'isNewUser' => ($actualRole === 'user' && (!$bioExists || !$user['onboardingDone'])),
        'message' => $notice,
    ]);
}

if ($action === 'complete_onboarding' && $method === 'POST') {
    $u = fg_require_auth($pdo);
    $pdo->prepare('UPDATE Nguoi_Dung SET Onboarding_Done = 1 WHERE Ma_Nguoi_Dung = ?')->execute([$u['id']]);
    json_ok(['user' => fg_current_user($pdo), 'message' => 'Đã hoàn tất bước làm quen FlexGrown!']);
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
    // Never allow public password reset for Admin accounts!
    if ($row['role'] === 'admin') {
        json_error('Tài khoản Quản trị viên (Admin) không hỗ trợ đặt lại mật khẩu qua cổng công khai vì lý do bảo mật.', 403);
    }

    $uid = (int)$row['id'];
    $email = (string)$row['email'];
    $name = (string)$row['name'];

    // Rate-limit: 60s cooldown per account & max 5 requests per hour (prevents email bombing)
    $rlStmt = $pdo->prepare(
        'SELECT COUNT(*) AS cnt, MAX(Ngay_Tao) AS lastAt
         FROM Xac_Thuc_Email
         WHERE Ma_Nguoi_Dung = ? AND Loai_Yeu_Cau = "reset_password" AND Ngay_Tao >= DATE_SUB(NOW(), INTERVAL 1 HOUR)'
    );
    $rlStmt->execute([$uid]);
    $rl = $rlStmt->fetch();
    if ($rl && !empty($rl['lastAt']) && (time() - strtotime((string)$rl['lastAt'])) < 60) {
        $wait = max(1, 60 - (time() - strtotime((string)$rl['lastAt'])));
        json_error("Vui lòng đợi {$wait} giây trước khi yêu cầu gửi lại mã OTP mới.", 429);
    }
    if ($rl && (int)$rl['cnt'] >= 5) {
        json_error('Bạn đã yêu cầu gửi mã OTP quá 5 lần trong 1 giờ. Vui lòng thử lại sau.', 429);
    }

    // Invalidate older unused reset OTPs for this account
    $pdo->prepare('UPDATE Xac_Thuc_Email SET Da_Su_Dung = 1 WHERE Ma_Nguoi_Dung = ? AND Loai_Yeu_Cau = "reset_password" AND Da_Su_Dung = 0')
        ->execute([$uid]);

    $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $rawResetToken = bin2hex(random_bytes(24));
    $tokenHash = hash('sha256', $rawResetToken);
    $expiresAt = date('Y-m-d H:i:s', time() + 15 * 60);

    $pdo->prepare(
        'INSERT INTO Xac_Thuc_Email (Ma_Nguoi_Dung, Email, Loai_Yeu_Cau, Ma_OTP, Token_Hash, Het_Han_Luc, So_Lan_Thu, Da_Su_Dung)
         VALUES (?, ?, "reset_password", ?, ?, ?, 0, 0)'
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

    if ($mailRes['deliveryMode'] === 'failed') {
        json_error('Hệ thống tạm thời chưa gửi được Email OTP qua máy chủ SMTP. Vui lòng thử lại sau ít phút.', 503);
    }

    $masked = fg_mask_email($email);
    $canPreviewLocal = (fg_is_local_env() && $mailRes['deliveryMode'] === 'local_outbox');
    if ($canPreviewLocal) {
        $_SESSION['fg_local_reset_mail_' . $tokenHash] = (int)$mailRes['mailId'];
    }

    fg_log_activity($pdo, ['id' => $uid, 'name' => $name, 'email' => $email, 'role' => $row['role']], 'auth', 'forgot_password_request', "Yêu cầu gửi mã OTP khôi phục mật khẩu tới {$masked}");
    $msg = $mailRes['sent']
        ? "Đã gửi mã OTP 6 số tới email {$masked}. Vui lòng kiểm tra hộp thư (hoặc Spam) và nhập mã OTP."
        : "Đã tạo email chứa mã OTP gửi tới {$masked} (chế độ Local chưa điền SMTP — bạn có thể bấm Mở xem Email ngay bên dưới để lấy mã OTP).";

    // NEVER return raw unmasked email or enumerable mailId in JSON response!
    json_ok([
        'resetToken' => $rawResetToken,
        'maskedEmail' => $masked,
        'expiresMinutes' => 15,
        'deliveryMode' => $mailRes['deliveryMode'],
        'canPreviewLocal' => $canPreviewLocal,
        'message' => $msg,
    ]);
}

if ($action === 'preview_reset_mail' && $method === 'GET') {
    // Strictly available ONLY in local development when SMTP is unconfigured, bound to opaque resetToken + session!
    if (!fg_is_local_env()) {
        json_error('Tính năng xem trước Email cục bộ bị tắt trên môi trường triển khai.', 403);
    }
    $resetToken = trim((string)($_GET['resetToken'] ?? ''));
    if (strlen($resetToken) < 20) json_error('Phiên xem trước không hợp lệ.', 422);
    $tokenHash = hash('sha256', $resetToken);
    $mailId = (int)($_SESSION['fg_local_reset_mail_' . $tokenHash] ?? 0);
    if ($mailId <= 0) json_error('Không tìm thấy email cục bộ trong phiên này.', 404);

    $st = $pdo->prepare(
        'SELECT * FROM Lich_Su_Email_He_Thong
         WHERE Ma_Email = ? AND Loai_Email = "reset_password" AND Trang_Thai_Gui = "local_outbox"
         LIMIT 1'
    );
    $st->execute([$mailId]);
    $m = $st->fetch();
    if (!$m) json_error('Không tìm thấy email cục bộ để xem trước.', 404);
    json_ok([
        'mail' => [
            'subject' => $m['Tieu_De'],
            'toEmail' => fg_mask_email((string)$m['Email_Nhan']),
            'sentAt' => $m['Ngay_Gui'],
            'html' => $m['Noi_Dung_Html'],
        ],
    ]);
}

if ($action === 'forgot_password_verify_otp' && $method === 'POST') {
    $body = read_json_body();
    $resetToken = trim((string)($body['resetToken'] ?? ''));
    $otp = preg_replace('/\D+/', '', (string)($body['otp'] ?? ''));

    if (strlen($resetToken) < 20 || strlen($otp) !== 6) {
        json_error('Vui lòng nhập đủ 6 chữ số mã OTP.', 422);
    }

    $tokenHash = hash('sha256', $resetToken);
    $st = $pdo->prepare(
        'SELECT Ma_Xac_Thuc, Ma_OTP, So_Lan_Thu, Het_Han_Luc
         FROM Xac_Thuc_Email
         WHERE Token_Hash = ? AND Loai_Yeu_Cau = "reset_password" AND Da_Su_Dung = 0
         ORDER BY Ma_Xac_Thuc DESC LIMIT 1'
    );
    $st->execute([$tokenHash]);
    $row = $st->fetch();
    if (!$row) {
        json_error('Phiên OTP không tồn tại, đã hết hiệu lực hoặc đã bị khóa do nhập sai quá nhiều lần.', 422);
    }
    if (strtotime((string)$row['Het_Han_Luc']) < time()) {
        json_error('Mã OTP đã hết hạn (quá 15 phút). Vui lòng bấm Gửi lại mã mới.', 410);
    }
    if ((int)$row['So_Lan_Thu'] >= 5) {
        $pdo->prepare('UPDATE Xac_Thuc_Email SET Da_Su_Dung = 1 WHERE Ma_Xac_Thuc = ?')->execute([(int)$row['Ma_Xac_Thuc']]);
        json_error('Bạn đã nhập sai OTP quá 5 lần. Mã OTP đã bị hủy, vui lòng gửi lại mã mới.', 429);
    }
    if (!hash_equals((string)$row['Ma_OTP'], $otp)) {
        $nextTries = (int)$row['So_Lan_Thu'] + 1;
        $lock = $nextTries >= 5 ? 1 : 0;
        $pdo->prepare('UPDATE Xac_Thuc_Email SET So_Lan_Thu = ?, Da_Su_Dung = IF(? = 1, 1, Da_Su_Dung) WHERE Ma_Xac_Thuc = ?')
            ->execute([$nextTries, $lock, (int)$row['Ma_Xac_Thuc']]);
        $remain = max(0, 5 - $nextTries);
        $errMsg = $remain > 0
            ? "Mã OTP không chính xác (còn {$remain} lần thử)."
            : 'Bạn đã nhập sai OTP 5 lần. Mã OTP đã bị hủy, vui lòng yêu cầu mã mới.';
        json_error($errMsg, $remain > 0 ? 422 : 429);
    }

    json_ok(['verified' => true, 'message' => 'Xác thực mã OTP thành công! Hãy đặt mật khẩu mới của bạn.']);
}

if ($action === 'forgot_password_reset' && $method === 'POST') {
    $body = read_json_body();
    $resetToken = trim((string)($body['resetToken'] ?? ''));
    $otp = preg_replace('/\D+/', '', (string)($body['otp'] ?? ''));
    $newPw = (string)($body['newPassword'] ?? '');
    $confirm = (string)($body['confirmPassword'] ?? '');

    if (strlen($resetToken) < 20 || strlen($otp) !== 6) {
        json_error('Phiên xác thực OTP không hợp lệ. Vui lòng thử lại.', 422);
    }
    if (strlen($newPw) < 6 || !preg_match('/[a-zA-Z]/', $newPw) || !preg_match('/\d/', $newPw)) {
        json_error('Mật khẩu mới tối thiểu 6 ký tự, gồm cả chữ cái và chữ số.', 422);
    }
    if ($newPw !== $confirm) {
        json_error('Xác nhận mật khẩu mới không khớp.', 422);
    }

    $tokenHash = hash('sha256', $resetToken);
    $st = $pdo->prepare(
        'SELECT x.Ma_Xac_Thuc, x.Ma_Nguoi_Dung, x.Ma_OTP, x.So_Lan_Thu, x.Het_Han_Luc, r.Ten_Vai_Tro AS role
         FROM Xac_Thuc_Email x
         JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = x.Ma_Nguoi_Dung
         JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
         WHERE x.Token_Hash = ? AND x.Loai_Yeu_Cau = "reset_password" AND x.Da_Su_Dung = 0
         ORDER BY x.Ma_Xac_Thuc DESC LIMIT 1'
    );
    $st->execute([$tokenHash]);
    $row = $st->fetch();
    if (!$row || $row['role'] === 'admin') {
        json_error('Phiên OTP không hợp lệ hoặc đã sử dụng.', 422);
    }
    if (strtotime((string)$row['Het_Han_Luc']) < time()) {
        json_error('Mã OTP đã hết hạn. Vui lòng gửi lại mã OTP mới.', 410);
    }
    if ((int)$row['So_Lan_Thu'] >= 5 || !hash_equals((string)$row['Ma_OTP'], $otp)) {
        $nextTries = (int)$row['So_Lan_Thu'] + 1;
        $lock = $nextTries >= 5 ? 1 : 0;
        $pdo->prepare('UPDATE Xac_Thuc_Email SET So_Lan_Thu = ?, Da_Su_Dung = IF(? = 1, 1, Da_Su_Dung) WHERE Ma_Xac_Thuc = ?')
            ->execute([$nextTries, $lock, (int)$row['Ma_Xac_Thuc']]);
        json_error('Mã OTP không hợp lệ hoặc đã vượt quá số lần thử cho phép.', 422);
    }

    $newHash = password_hash($newPw, PASSWORD_BCRYPT, ['cost' => 10]);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE Nguoi_Dung SET Mat_Khau_Hash = ? WHERE Ma_Nguoi_Dung = ?')
            ->execute([$newHash, (int)$row['Ma_Nguoi_Dung']]);
        $pdo->prepare('UPDATE Xac_Thuc_Email SET Da_Su_Dung = 1 WHERE Ma_Xac_Thuc = ?')
            ->execute([(int)$row['Ma_Xac_Thuc']]);
        $pdo->commit();
        unset($_SESSION['fg_local_reset_mail_' . $tokenHash]);
        $uInfo = $pdo->prepare('SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name, u.Email AS email, r.Ten_Vai_Tro AS role FROM Nguoi_Dung u JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro WHERE u.Ma_Nguoi_Dung = ? LIMIT 1');
        $uInfo->execute([(int)$row['Ma_Nguoi_Dung']]);
        if ($acc = $uInfo->fetch()) {
            fg_log_activity($pdo, $acc, 'auth', 'forgot_password_reset', 'Đặt lại mật khẩu mới thành công bằng mã OTP Email');
        }
    } catch (Throwable $e) {
        $pdo->rollBack();
        json_error('Không thể cập nhật mật khẩu lúc này.' . (fg_is_local_env() ? ' ' . $e->getMessage() : ''), 500);
    }

    json_ok(['message' => 'Đổi mật khẩu thành công! Bạn có thể đăng nhập bằng mật khẩu mới ngay bây giờ.']);
}

json_error('Hành động không hợp lệ.', 400);
