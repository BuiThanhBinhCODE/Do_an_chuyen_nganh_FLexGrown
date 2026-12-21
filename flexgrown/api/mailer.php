<?php
/**
 * FlexGrown – Zero-Dependency SMTP Mailer + Local Outbox Logger
 * - Nếu đã cấu hình SMTP_HOST/SMTP_USER/SMTP_PASS trong .env -> gửi email thật qua SMTP (Gmail App Password / Brevo / Mailtrap...)
 * - Nếu chưa cấu hình SMTP (chạy local WampServer) -> lưu đầy đủ HTML vào MySQL (Lich_Su_Email_He_Thong) & storage/mail_outbox/ để xem & bấm xác nhận ngay!
 */
declare(strict_types=1);

function fg_app_base_url(): string {
    $configured = rtrim(fg_env('APP_BASE_URL', ''), '/');
    if ($configured !== '') return $configured;
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/flexgrown/api/account.php');
    $base = preg_replace('#/api/[^/]+$#', '', $script);
    return $scheme . '://' . $host . rtrim((string)$base, '/');
}

function fg_smtp_read_response($sock): string {
    $resp = '';
    while (($line = fgets($sock, 515)) !== false) {
        $resp .= $line;
        if (isset($line[3]) && $line[3] === ' ') break;
    }
    return $resp;
}

function fg_smtp_send_real(string $toEmail, string $toName, string $subject, string $htmlBody): array {
    $host = fg_env('SMTP_HOST', '');
    $port = (int)fg_env('SMTP_PORT', '587');
    $user = trim(fg_env('SMTP_USER', ''));
    $pass = trim(fg_env('SMTP_PASS', ''));
    if (stripos($host, 'gmail.com') !== false) {
        $pass = preg_replace('/\s+/', '', $pass);
    }
    $secure = strtolower(fg_env('SMTP_SECURE', 'tls')); // 'tls' | 'ssl' | 'none'
    $fromEmail = trim(fg_env('SMTP_FROM_EMAIL', $user));
    $fromName = fg_env('SMTP_FROM_NAME', 'FlexGrown Fitness');

    if ($host === '' || $user === '' || $pass === '' || $fromEmail === '') {
        return ['sent' => false, 'mode' => 'local_outbox', 'error' => 'Chưa cấu hình SMTP trong .env (đã lưu vào Hộp thư Local để kiểm thử ngay).'];
    }

    $remote = ($secure === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
        ],
    ]);

    $sock = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$sock) {
        return ['sent' => false, 'mode' => 'failed', 'error' => "Không kết nối được SMTP ({$errno}: {$errstr})"];
    }
    stream_set_timeout($sock, 15);

    $cmd = static function (string $line, array $expect) use ($sock): array {
        fwrite($sock, $line . "\r\n");
        $resp = fg_smtp_read_response($sock);
        $code = (int)substr($resp, 0, 3);
        return ['ok' => in_array($code, $expect, true), 'code' => $code, 'resp' => trim($resp)];
    };

    try {
        $greet = fg_smtp_read_response($sock);
        if ((int)substr($greet, 0, 3) !== 220) {
            throw new RuntimeException('SMTP greeting error: ' . trim($greet));
        }

        $ehlo = $cmd('EHLO flexgrown.local', [250]);
        if (!$ehlo['ok']) throw new RuntimeException('EHLO failed: ' . $ehlo['resp']);

        if ($secure === 'tls') {
            $tls = $cmd('STARTTLS', [220]);
            if (!$tls['ok']) throw new RuntimeException('STARTTLS failed: ' . $tls['resp']);
            if (!@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Không bật được mã hóa TLS tới máy chủ SMTP.');
            }
            $ehlo2 = $cmd('EHLO flexgrown.local', [250]);
            if (!$ehlo2['ok']) throw new RuntimeException('EHLO after TLS failed: ' . $ehlo2['resp']);
        }

        $auth = $cmd('AUTH LOGIN', [334]);
        if (!$auth['ok']) throw new RuntimeException('AUTH LOGIN failed: ' . $auth['resp']);
        $uRes = $cmd(base64_encode($user), [334]);
        if (!$uRes['ok']) throw new RuntimeException('SMTP username rejected: ' . $uRes['resp']);
        $pRes = $cmd(base64_encode($pass), [235]);
        if (!$pRes['ok']) throw new RuntimeException('SMTP password/App Password bị từ chối: ' . $pRes['resp']);

        $mf = $cmd('MAIL FROM:<' . $fromEmail . '>', [250]);
        if (!$mf['ok']) throw new RuntimeException('MAIL FROM failed: ' . $mf['resp']);
        $rt = $cmd('RCPT TO:<' . $toEmail . '>', [250, 251]);
        if (!$rt['ok']) throw new RuntimeException('RCPT TO failed: ' . $rt['resp']);
        $dt = $cmd('DATA', [354]);
        if (!$dt['ok']) throw new RuntimeException('DATA failed: ' . $dt['resp']);

        $encodedSubj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $encodedFrom = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $encodedTo = $toName !== '' ? ('=?UTF-8?B?' . base64_encode($toName) . '?=' . " <{$toEmail}>") : "<{$toEmail}>";

        $headers = [
            'Date: ' . date('r'),
            "From: {$encodedFrom} <{$fromEmail}>",
            "To: {$encodedTo}",
            "Subject: {$encodedSubj}",
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
        $body = chunk_split(base64_encode($htmlBody));
        $message = implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.";

        $sent = $cmd($message, [250]);
        if (!$sent['ok']) throw new RuntimeException('SMTP DATA rejected: ' . $sent['resp']);

        @$cmd('QUIT', [221]);
        fclose($sock);
        return ['sent' => true, 'mode' => 'smtp_sent', 'error' => null];
    } catch (Throwable $e) {
        @fclose($sock);
        return ['sent' => false, 'mode' => 'failed', 'error' => $e->getMessage()];
    }
}

function fg_wrap_email_template(string $badge, string $title, string $accentHex, string $bodyHtml): string {
    $year = date('Y');
    $safeBadge = htmlspecialchars($badge, ENT_QUOTES, 'UTF-8');
    $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    return <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"></head>
<body style="margin:0;padding:24px 12px;background:#f1f5f9;font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1e293b;">
  <div style="max-width:580px;margin:0 auto;background:#ffffff;border-radius:18px;overflow:hidden;border:1px solid #e2e8f0;box-shadow:0 10px 30px rgba(15,23,42,0.08);">
    <div style="background:linear-gradient(135deg,#064e3b 0%,#059669 100%);padding:26px 28px;color:#ffffff;">
      <div style="font-size:20px;font-weight:800;letter-spacing:-0.3px;">Flex<span style="color:#6ee7b7;">Grown</span></div>
      <div style="display:inline-block;margin-top:12px;padding:4px 11px;border-radius:999px;background:rgba(255,255,255,0.16);font-size:11px;font-weight:700;letter-spacing:0.4px;text-transform:uppercase;">{$safeBadge}</div>
      <h1 style="margin:10px 0 0;font-size:21px;line-height:1.3;font-weight:800;color:#ffffff;">{$safeTitle}</h1>
    </div>
    <div style="padding:26px 28px;font-size:14px;line-height:1.68;color:#334155;">
      {$bodyHtml}
    </div>
    <div style="padding:16px 28px;background:#f8fafc;border-top:1px solid #e2e8f0;font-size:12px;color:#64748b;text-align:center;">
      Email tự động từ hệ thống <strong>FlexGrown</strong> – Theo dõi Thể chất &amp; Kiểm soát Calo &copy; {$year}
    </div>
  </div>
</body>
</html>
HTML;
}

/**
 * Send email (real SMTP if configured, else Local Outbox) and always persist in Lich_Su_Email_He_Thong + storage/mail_outbox/
 */
function fg_send_system_mail(
    PDO $pdo,
    string $toEmail,
    string $toName,
    string $mailType,
    string $subject,
    string $htmlBody,
    ?string $reason = null,
    ?int $actorId = null
): array {
    $res = fg_smtp_send_real($toEmail, $toName, $subject, $htmlBody);
    $status = $res['mode']; // 'smtp_sent' | 'local_outbox' | 'failed'
    $errMsg = $res['error'];

    // Save HTML file into storage/mail_outbox/ for easy local inspection/testing
    $outDir = FG_ROOT . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'mail_outbox';
    if (!is_dir($outDir)) @mkdir($outDir, 0775, true);
    $fileName = date('Ymd_His') . '_' . preg_replace('/[^a-z0-9_]/i', '', $mailType) . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '.html';
    @file_put_contents($outDir . DIRECTORY_SEPARATOR . $fileName, $htmlBody);

    $mailId = 0;
    try {
        $ins = $pdo->prepare(
            'INSERT INTO Lich_Su_Email_He_Thong
             (Email_Nhan, Ten_Nguoi_Nhan, Loai_Email, Tieu_De, Noi_Dung_Html, Ly_Do, Trang_Thai_Gui, Chi_Tiet_Loi, Nguoi_Thuc_Hien_Id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([$toEmail, $toName, $mailType, $subject, $htmlBody, $reason, $status, $errMsg, $actorId]);
        $mailId = (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        // Non-fatal if logging table fails
    }

    return [
        'mailId' => $mailId,
        'sent' => $res['sent'],
        'deliveryMode' => $status,
        'error' => $errMsg,
        'outboxFile' => '../storage/mail_outbox/' . $fileName,
    ];
}

function fg_build_delete_verify_email(string $name, string $otp, string $verifyUrl): string {
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeOtp = htmlspecialchars($otp, ENT_QUOTES, 'UTF-8');
    $safeUrl = htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8');
    $time = date('H:i \n\g\à\y d/m/Y');
    $isLocalUrl = (bool)preg_match('#^https?://(localhost|127\.0\.0\.1)(:|/|$)#i', $verifyUrl);

    $linkSection = $isLocalUrl ? '' : <<<HTML
<div style="text-align:center;margin:22px 0;">
  <a href="{$safeUrl}" target="_blank" rel="noopener" style="display:inline-block;padding:13px 26px;border-radius:12px;background:#dc2626;color:#ffffff;text-decoration:none;font-weight:800;font-size:14px;">Xác nhận xóa tài khoản vĩnh viễn</a>
</div>
<p style="font-size:12px;color:#64748b;word-break:break-all;">Nếu nút không bấm được, hãy sao chép đường dẫn này dán vào trình duyệt:<br><a href="{$safeUrl}" target="_blank" rel="noopener" style="color:#059669;">{$safeUrl}</a></p>
HTML;
    $otpHint = $isLocalUrl
        ? 'Nhập mã OTP 6 số này vào hộp thoại xác nhận trên trang Cài đặt FlexGrown để hoàn tất.'
        : 'Nhập mã OTP 6 số này trên trang Cài đặt hoặc bấm nút xác nhận bên dưới:';

    $body = <<<HTML
<p style="margin-top:0;">Xin chào <strong>{$safeName}</strong>,</p>
<p>Hệ thống FlexGrown vừa nhận được yêu cầu <strong>xóa vĩnh viễn tài khoản</strong> của bạn vào lúc <strong>{$time}</strong>. Toàn bộ hồ sơ sinh trắc học, số đo cơ thể, ảnh tiến độ và nhật ký Tracking sẽ bị xóa hoàn toàn và <strong>không thể khôi phục</strong>.</p>
<div style="margin:20px 0;padding:20px;border-radius:14px;background:#fef2f2;border:1px solid #fecaca;text-align:center;">
  <div style="font-size:12px;font-weight:700;color:#b91c1c;text-transform:uppercase;letter-spacing:0.5px;">Mã OTP xác nhận xóa tài khoản (hiệu lực 15 phút)</div>
  <div style="margin:10px 0 6px;font-size:34px;font-weight:900;letter-spacing:9px;color:#991b1b;font-family:monospace;">{$safeOtp}</div>
  <div style="font-size:12px;color:#7f1d1d;">{$otpHint}</div>
</div>
{$linkSection}
<p style="font-size:13px;color:#475569;margin-bottom:0;"><strong>Lưu ý bảo mật:</strong> Tuyệt đối không chia sẻ mã OTP này cho bất kỳ ai. Nếu bạn <em>không</em> thực hiện yêu cầu này, hãy bỏ qua email và đổi mật khẩu tài khoản ngay lập tức.</p>
HTML;
    return fg_wrap_email_template('Xác thực bảo mật tài khoản', 'Mã OTP xác nhận xóa tài khoản FlexGrown', '#dc2626', $body);
}

function fg_build_admin_deleted_email(string $name, string $email, string $reason, ?string $extraNote, string $adminName): string {
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    $safeReason = htmlspecialchars($reason, ENT_QUOTES, 'UTF-8');
    $safeAdmin = htmlspecialchars($adminName, ENT_QUOTES, 'UTF-8');
    $time = date('H:i \n\g\à\y d/m/Y');
    $noteBlock = ($extraNote !== null && trim($extraNote) !== '')
        ? '<div style="margin-top:10px;padding-top:10px;border-top:1px dashed #fdba74;font-size:13px;color:#7c2d12;"><strong>Ghi chú bổ sung:</strong> ' . nl2br(htmlspecialchars(trim($extraNote), ENT_QUOTES, 'UTF-8')) . '</div>'
        : '';

    $body = <<<HTML
<p style="margin-top:0;">Xin chào <strong>{$safeName}</strong>,</p>
<p>Chúng tôi gửi email này để thông báo rằng tài khoản FlexGrown gắn với địa chỉ <strong>{$safeEmail}</strong> đã được Quản trị viên (<strong>{$safeAdmin}</strong>) xóa khỏi hệ thống vào lúc <strong>{$time}</strong>.</p>
<div style="margin:20px 0;padding:18px;border-radius:14px;background:#fff7ed;border:1px solid #fed7aa;">
  <div style="font-size:12px;font-weight:800;color:#c2410c;text-transform:uppercase;letter-spacing:0.4px;margin-bottom:6px;">Lý do xóa tài khoản</div>
  <div style="font-size:15px;font-weight:700;color:#7c2d12;">{$safeReason}</div>
  {$noteBlock}
</div>
<p style="font-size:13px;color:#475569;">Toàn bộ dữ liệu cá nhân liên quan đến tài khoản đã được dọn dẹp theo chính sách bảo mật dữ liệu sức khỏe của FlexGrown. Nếu bạn cần hỗ trợ hoặc muốn đăng ký lại tài khoản mới, bạn luôn có thể quay lại FlexGrown bất cứ lúc nào.</p>
<p style="font-size:13px;color:#64748b;margin-bottom:0;">Trân trọng,<br><strong>Ban Quản trị FlexGrown</strong></p>
HTML;
    return fg_wrap_email_template('Thông báo từ Quản trị viên', 'Thông báo tài khoản FlexGrown của bạn đã bị xóa', '#ea580c', $body);
}

function fg_build_reset_password_email(string $name, string $otp): string {
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeOtp = htmlspecialchars($otp, ENT_QUOTES, 'UTF-8');
    $time = date('H:i \n\g\à\y d/m/Y');
    $body = <<<HTML
<p style="margin-top:0;">Xin chào <strong>{$safeName}</strong>,</p>
<p>Hệ thống FlexGrown vừa nhận được yêu cầu <strong>đặt lại mật khẩu</strong> cho tài khoản của bạn vào lúc <strong>{$time}</strong>.</p>
<div style="margin:20px 0;padding:20px;border-radius:14px;background:#ecfdf5;border:1px solid #a7f3d0;text-align:center;">
  <div style="font-size:12px;font-weight:700;color:#047857;text-transform:uppercase;letter-spacing:0.5px;">Mã OTP khôi phục mật khẩu (hiệu lực 15 phút)</div>
  <div style="margin:10px 0 6px;font-size:34px;font-weight:900;letter-spacing:9px;color:#065f46;font-family:monospace;">{$safeOtp}</div>
  <div style="font-size:12px;color:#065f46;">Nhập mã 6 số này vào màn hình Quên mật khẩu trên FlexGrown để tạo mật khẩu mới.</div>
</div>
<p style="font-size:13px;color:#475569;margin-bottom:0;"><strong>Lưu ý bảo mật:</strong> Tuyệt đối không chia sẻ mã OTP này cho bất kỳ ai. Nếu bạn không yêu cầu đổi mật khẩu, hãy bỏ qua email này.</p>
HTML;
    return fg_wrap_email_template('Khôi phục mật khẩu', 'Mã OTP đặt lại mật khẩu FlexGrown', '#059669', $body);
}
