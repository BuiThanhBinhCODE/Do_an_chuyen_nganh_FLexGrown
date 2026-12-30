<?php
/**
 * FlexGrown – Coach Structured Workout Plans & Anti-Cheat Active Session API (Giai đoạn 3)
 * - GET    /workout_plans.php?date=YYYY-MM-DD : Danh sách giáo án Coach + trạng thái cooldown + phiên timer đang chạy (+ danh sách check-in chờ duyệt cho Coach)
 * - POST   /workout_plans.php?action=save_plan        : Coach/Admin tạo hoặc sửa giáo án tập nhiều bài có cấu trúc
 * - DELETE /workout_plans.php?action=delete_plan&id=X : Coach/Admin xóa giáo án
 * - POST   /workout_plans.php?action=start_session    : Bắt đầu đồng hồ bấm giờ phiên tập phía Server (kiểm tra cooldown chống spam)
 * - POST   /workout_plans.php?action=cancel_session   : Hủy phiên tập đang bấm giờ
 * - POST   /workout_plans.php?action=complete_session : Xác thực thời gian thực tế >= thời lượng tối thiểu + chống spam + lưu ảnh check-in -> ghi vào Nhật ký Tracking
 * - POST   /workout_plans.php?action=review_checkin   : Coach kiểm duyệt ảnh minh chứng buổi tập của học viên
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/ai_helpers.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = trim((string)($_GET['action'] ?? 'list'));
fg_verify_csrf_origin();

$pdo = fg_db();
fg_ensure_account_schema($pdo);
$user = fg_require_auth($pdo);
$uid = $user['id'];
$isCoachOrAdmin = in_array($user['role'], ['coach', 'admin'], true);

function fg_valid_wk_date(mixed $d): string {
    return (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) ? $d : date('Y-m-d');
}

/**
 * One-time seed of 3 structured Coach workout plans if table is freshly created & empty.
 * Includes a quick 1-minute Warmup/Core plan (great for real-time timer testing) and 2 full gym plans (12–15 min min).
 */
function fg_seed_default_workout_plans(PDO $pdo): void {
    try {
        $cnt = (int)$pdo->query('SELECT COUNT(*) FROM coach_workout_plans')->fetchColumn();
        if ($cnt > 0) return;

        $coaches = $pdo->query(
            'SELECT u.Ma_Nguoi_Dung AS id FROM Nguoi_Dung u
             JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
             WHERE r.Ten_Vai_Tro = "coach" ORDER BY u.Ma_Nguoi_Dung ASC LIMIT 2'
        )->fetchAll(PDO::FETCH_COLUMN);
        if (!$coaches) return;
        $c1 = (int)$coaches[0];
        $c2 = (int)($coaches[1] ?? $c1);

        $exRows = $pdo->query('SELECT Ma_Bai_Tap AS id, Ten_Bai_Tap AS name, La_Bodyweight AS bw FROM Bai_Tap WHERE Trang_Thai = 1 ORDER BY Ma_Bai_Tap ASC')->fetchAll();
        if (count($exRows) < 4) return;

        $findEx = static function (string $kw, int $fallbackIdx) use ($exRows): int {
            $k = mb_strtolower($kw);
            foreach ($exRows as $r) {
                if (str_contains(mb_strtolower((string)$r['name']), $k)) return (int)$r['id'];
            }
            return (int)$exRows[$fallbackIdx % count($exRows)]['id'];
        };

        $ins = $pdo->prepare(
            'INSERT INTO coach_workout_plans (coach_id, name, goal_type, difficulty, min_duration_min, description, items_json, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, 1)'
        );

        // Plan 1: Push Day (15 min minimum real timer)
        $ins->execute([
            $c1,
            'Push Day Chuẩn – Ngực, Vai & Tay sau',
            'TangCo',
            'Trung bình',
            15,
            'Giáo án đẩy chuẩn phòng gym giúp phát triển cơ ngực dày, vai tròn và tay sau khỏe. Bắt buộc bấm giờ tập thật tối thiểu 15 phút.',
            json_encode([
                ['workoutId' => $findEx('bench', 0), 'sets' => 4, 'reps' => 10, 'weightKg' => 30, 'durationMin' => 15],
                ['workoutId' => $findEx('overhead', 2), 'sets' => 3, 'reps' => 10, 'weightKg' => 15, 'durationMin' => 12],
                ['workoutId' => $findEx('push', 1), 'sets' => 3, 'reps' => 15, 'weightKg' => 0, 'durationMin' => 8],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        // Plan 2: Fat-Burn Legs & Core (12 min minimum real timer)
        $ins->execute([
            $c2,
            'Đốt mỡ Toàn thân & Chân Bụng',
            'GiamCan',
            'Trung bình',
            12,
            'Kết hợp Squat, Lunge và bài Core đốt mỡ tối đa cho người muốn giảm cân giữ cơ. Bắt buộc bấm giờ tối thiểu 12 phút.',
            json_encode([
                ['workoutId' => $findEx('squat', 4), 'sets' => 4, 'reps' => 12, 'weightKg' => 25, 'durationMin' => 14],
                ['workoutId' => $findEx('plank', 5), 'sets' => 3, 'reps' => 12, 'weightKg' => 0, 'durationMin' => 8],
                ['workoutId' => $findEx('lunge', 6), 'sets' => 3, 'reps' => 12, 'weightKg' => 10, 'durationMin' => 10],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        // Plan 3: Quick Core & Warmup (1 min minimum real timer — easy to test full flow cleanly!)
        $ins->execute([
            $c2,
            'Khởi động Nhanh & Siết Core (Buổi ngắn)',
            'DuyTri',
            'Dễ',
            1,
            'Chuỗi khởi động và kích hoạt cơ trung tâm ngắn gọn tại nhà dành cho người mới hoặc ngày bận rộn (tối thiểu 1 phút thực tế).',
            json_encode([
                ['workoutId' => $findEx('push', 1), 'sets' => 2, 'reps' => 12, 'weightKg' => 0, 'durationMin' => 5],
                ['workoutId' => $findEx('plank', 5), 'sets' => 2, 'reps' => 15, 'weightKg' => 0, 'durationMin' => 5],
            ], JSON_UNESCAPED_UNICODE),
        ]);
    } catch (Throwable $e) {
        // Non-fatal
    }
}

fg_seed_default_workout_plans($pdo);

function fg_load_exercise_map(PDO $pdo): array {
    $rows = $pdo->query(
        'SELECT b.Ma_Bai_Tap AS id, b.Ten_Bai_Tap AS name, b.Ma_Nhom_Co AS muscleGroupId,
                nc.Ten_Nhom_Co AS muscleGroup, b.Chi_So_METs AS mets,
                b.La_Bodyweight AS isBodyweight, b.Url_Hinh_Anh AS thumbnail
         FROM Bai_Tap b
         JOIN Nhom_Co nc ON nc.Ma_Nhom_Co = b.Ma_Nhom_Co'
    )->fetchAll();
    $map = [];
    foreach ($rows as $r) {
        $map[(int)$r['id']] = $r;
    }
    return $map;
}

// ==================== GET: LIST STRUCTURED COACH WORKOUT PLANS + COOLDOWN + ACTIVE TIMER ====================
if ($method === 'GET') {
    $date = fg_valid_wk_date($_GET['date'] ?? null);
    $exMap = fg_load_exercise_map($pdo);

    $bwRow = $pdo->query('SELECT Can_Nang_Kg FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = ' . $uid . ' ORDER BY Ngay_Cap_Nhat DESC, Ma_Ho_So DESC LIMIT 1')->fetch();
    $bodyWeight = $bwRow ? (float)$bwRow['Can_Nang_Kg'] : 68.0;

    // Check which plans user already completed today or within cooldown window (6h)
    $doneStmt = $pdo->prepare(
        'SELECT Ma_Giao_An_Coach AS planId, DATE_FORMAT(COALESCE(Ket_Thuc_Luc, Ngay_Tap), "%Y-%m-%d %H:%i") AS completedAt,
                Trang_Thai_Checkin AS checkinStatus
         FROM Nhat_Ky_Tap_Luyen
         WHERE Ma_Nguoi_Dung = ? AND Ma_Giao_An_Coach IS NOT NULL
           AND (Ngay_Tap = ? OR Ket_Thuc_Luc >= DATE_SUB(NOW(), INTERVAL 6 HOUR))'
    );
    $doneStmt->execute([$uid, $date]);
    $doneMap = [];
    foreach ($doneStmt->fetchAll() as $d) {
        $doneMap[(int)$d['planId']] = [
            'completedAt' => $d['completedAt'],
            'checkinStatus' => $d['checkinStatus'] ?: 'none',
        ];
    }

    $rawPlans = $pdo->query(
        'SELECT p.*, u.Ho_Ten AS coachName, u.Diem_Uy_Tin AS coachReputation
         FROM coach_workout_plans p
         JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = p.coach_id
         WHERE p.is_active = 1
         ORDER BY p.id DESC
         LIMIT 30'
    )->fetchAll();

    $plans = [];
    foreach ($rawPlans as $row) {
        $pid = (int)$row['id'];
        $rawItems = json_decode((string)$row['items_json'], true) ?: [];
        $items = [];
        $estKcal = 0;
        $estMin = 0;
        $muscles = [];

        foreach ($rawItems as $it) {
            $wid = (int)($it['workoutId'] ?? 0);
            if (!isset($exMap[$wid])) continue;
            $ex = $exMap[$wid];
            $sets = max(1, (int)($it['sets'] ?? 3));
            $reps = max(1, (int)($it['reps'] ?? 10));
            $load = max(0.0, (float)($it['weightKg'] ?? 0));
            $dur = max(1.0, (float)($it['durationMin'] ?? 10));
            $calc = fg_calc_workout_calories((float)$ex['mets'], $bodyWeight, $dur, $sets, $reps, $load, (int)$ex['isBodyweight'] === 1);

            $estKcal += $calc['caloriesBurned'];
            $estMin += (int)round($dur);
            $muscles[$ex['muscleGroup']] = true;

            $items[] = [
                'workoutId' => $wid,
                'name' => $ex['name'],
                'muscleGroup' => $ex['muscleGroup'],
                'thumbnail' => fg_resolve_exercise_image(
                    (string)($ex['thumbnail'] ?? ''),
                    (string)($ex['name'] ?? ''),
                    null,
                    (string)($ex['muscleGroup'] ?? '')
                ),
                'mets' => (float)$ex['mets'],
                'isBodyweight' => (int)$ex['isBodyweight'] === 1,
                'sets' => $sets,
                'reps' => $reps,
                'weightKg' => $load,
                'durationMin' => $dur,
                'caloriesBurned' => $calc['caloriesBurned'],
            ];
        }

        $plans[] = [
            'id' => $pid,
            'coachId' => (int)$row['coach_id'],
            'coachName' => (string)$row['coachName'],
            'coachReputation' => (int)($row['coachReputation'] ?? 90),
            'canEdit' => ($user['role'] === 'admin' || (int)$row['coach_id'] === $uid),
            'name' => (string)$row['name'],
            'goalType' => (string)$row['goal_type'],
            'difficulty' => (string)$row['difficulty'],
            'minDurationMin' => (int)$row['min_duration_min'],
            'description' => (string)($row['description'] ?? ''),
            'muscles' => array_keys($muscles),
            'estimatedDurationMin' => $estMin,
            'estimatedCalories' => $estKcal,
            'items' => $items,
            'completedToday' => isset($doneMap[$pid]),
            'completedInfo' => $doneMap[$pid] ?? null,
        ];
    }

    // Active running timer session (persists cleanly across page reloads!)
    $activeSession = null;
    if (!empty($_SESSION['fg_active_wk_session']) && is_array($_SESSION['fg_active_wk_session'])) {
        $as = $_SESSION['fg_active_wk_session'];
        $startedAt = (int)($as['startedAt'] ?? 0);
        $minSec = (int)($as['minDurationSec'] ?? 60);
        $elapsed = max(0, time() - $startedAt);
        // Expire abandoned timer after 6 hours
        if ($startedAt > 0 && $elapsed < 21600) {
            $activeSession = [
                'token' => (string)$as['token'],
                'planId' => (int)$as['planId'],
                'startedAt' => $startedAt,
                'minDurationSec' => $minSec,
                'elapsedSec' => $elapsed,
                'remainingSec' => max(0, $minSec - $elapsed),
            ];
        } else {
            unset($_SESSION['fg_active_wk_session']);
        }
    }

    // Coach check-in verification queue (only for Coach / Admin)
    $pendingCheckins = [];
    if ($isCoachOrAdmin && ($_GET['scope'] ?? '') === 'coach') {
        $chkSql = 'SELECT nk.Ma_Buoi_Tap AS sessionId, nk.Ngay_Tap AS workoutDate,
                          nk.Ten_Buoi_Tap AS sessionName, nk.Tong_Thoi_Luong_Phut AS durationMin,
                          nk.Thoi_Gian_Thuc_Te_Giay AS actualSec, nk.Tong_Calo_Tieu_Hao AS caloriesBurned,
                          nk.Url_Anh_Checkin AS checkinPhoto, nk.Trang_Thai_Checkin AS checkinStatus,
                          DATE_FORMAT(nk.Ket_Thuc_Luc, "%Y-%m-%d %H:%i") AS completedAt,
                          u.Ma_Nguoi_Dung AS studentId, u.Ho_Ten AS studentName, u.Email AS studentEmail,
                          p.name AS planName
                   FROM Nhat_Ky_Tap_Luyen nk
                   JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = nk.Ma_Nguoi_Dung
                   LEFT JOIN coach_workout_plans p ON p.id = nk.Ma_Giao_An_Coach
                   WHERE nk.Url_Anh_Checkin IS NOT NULL AND nk.Url_Anh_Checkin <> ""
                     AND nk.Trang_Thai_Checkin IN ("pending", "verified")'
                . ($user['role'] === 'coach' ? ' AND (p.coach_id = ? OR u.Ma_Coach_Phu_Trach = ?)' : '')
                . ' ORDER BY FIELD(nk.Trang_Thai_Checkin, "pending", "verified"), nk.Ma_Buoi_Tap DESC LIMIT 40';
        $chkStmt = $pdo->prepare($chkSql);
        $chkStmt->execute($user['role'] === 'coach' ? [$uid, $uid] : []);
        $pendingCheckins = $chkStmt->fetchAll();
    }

    json_ok([
        'date' => $date,
        'plans' => $plans,
        'activeSession' => $activeSession,
        'completedPlansCountToday' => count($doneMap),
        'pendingCheckins' => $pendingCheckins,
    ]);
}

// ==================== COACH / ADMIN SAVE WORKOUT PLAN ====================
if ($method === 'POST' && $action === 'save_plan') {
    if (!$isCoachOrAdmin) json_error('Chỉ Coach / Admin mới có quyền tạo giáo án tập luyện.', 403);
    $body = read_json_body();

    $id = (int)($body['id'] ?? 0);
    $name = mb_substr(trim((string)($body['name'] ?? '')), 0, 155);
    $goalType = (string)($body['goalType'] ?? 'TangCo');
    if (!in_array($goalType, ['GiamCan', 'DuyTri', 'TangCo'], true)) $goalType = 'TangCo';
    $difficulty = (string)($body['difficulty'] ?? 'Trung bình');
    if (!in_array($difficulty, ['Dễ', 'Trung bình', 'Khó'], true)) $difficulty = 'Trung bình';
    $minDur = max(1, min(120, (int)($body['minDurationMin'] ?? 15)));
    $desc = mb_substr(trim((string)($body['description'] ?? '')), 0, 600);
    $rawItems = $body['items'] ?? [];

    if ($name === '' || !is_array($rawItems) || count($rawItems) < 1 || count($rawItems) > 15) {
        json_error('Vui lòng nhập tên giáo án và chọn từ 1 đến 15 bài tập từ danh mục chuẩn.', 422);
    }

    $exMap = fg_load_exercise_map($pdo);
    $cleanItems = [];
    foreach ($rawItems as $it) {
        $wid = (int)($it['workoutId'] ?? 0);
        if (!isset($exMap[$wid])) json_error("Bài tập #{$wid} không nằm trong danh mục chuẩn của Admin.", 422);
        $cleanItems[] = [
            'workoutId' => $wid,
            'sets' => max(1, min(30, (int)($it['sets'] ?? 3))),
            'reps' => max(1, min(300, (int)($it['reps'] ?? 10))),
            'weightKg' => max(0.0, min(500.0, round((float)($it['weightKg'] ?? 0), 1))),
            'durationMin' => max(1.0, min(180.0, round((float)($it['durationMin'] ?? 10), 1))),
        ];
    }

    if ($id > 0) {
        $chk = $pdo->prepare('SELECT coach_id FROM coach_workout_plans WHERE id = ? AND is_active = 1 LIMIT 1');
        $chk->execute([$id]);
        $owner = $chk->fetchColumn();
        if ($owner === false) json_error('Không tìm thấy giáo án cần sửa.', 404);
        if ($user['role'] !== 'admin' && (int)$owner !== $uid) {
            json_error('Bạn chỉ có thể chỉnh sửa giáo án do chính mình tạo.', 403);
        }
        $pdo->prepare(
            'UPDATE coach_workout_plans
             SET name = ?, goal_type = ?, difficulty = ?, min_duration_min = ?, description = ?, items_json = ?
             WHERE id = ?'
        )->execute([$name, $goalType, $difficulty, $minDur, $desc ?: null, json_encode($cleanItems, JSON_UNESCAPED_UNICODE), $id]);
        fg_log_activity($pdo, $user, 'coach', 'coach_save_workout_plan', "Cập nhật giáo án tập: {$name} (" . count($cleanItems) . " bài · tối thiểu {$minDur}p)");
        json_ok(['id' => $id, 'message' => "Đã cập nhật giáo án \"{$name}\"!"]);
    }

    $pdo->prepare(
        'INSERT INTO coach_workout_plans (coach_id, name, goal_type, difficulty, min_duration_min, description, items_json, is_active)
         VALUES (?, ?, ?, ?, ?, ?, ?, 1)'
    )->execute([$uid, $name, $goalType, $difficulty, $minDur, $desc ?: null, json_encode($cleanItems, JSON_UNESCAPED_UNICODE)]);
    $newId = (int)$pdo->lastInsertId();
    fg_log_activity($pdo, $user, 'coach', 'coach_save_workout_plan', "Tạo giáo án tập mới: {$name} (" . count($cleanItems) . " bài · tối thiểu {$minDur}p)");
    json_ok(['id' => $newId, 'message' => "Đã tạo giáo án tập \"{$name}\" thành công!"], 201);
}

if ($method === 'DELETE' && $action === 'delete_plan') {
    if (!$isCoachOrAdmin) json_error('Không có quyền xóa giáo án.', 403);
    $id = (int)($_GET['id'] ?? 0);
    $chk = $pdo->prepare('SELECT coach_id, name FROM coach_workout_plans WHERE id = ? AND is_active = 1 LIMIT 1');
    $chk->execute([$id]);
    $row = $chk->fetch();
    if (!$row) json_error('Không tìm thấy giáo án.', 404);
    if ($user['role'] !== 'admin' && (int)$row['coach_id'] !== $uid) {
        json_error('Bạn chỉ có thể xóa giáo án do chính mình tạo.', 403);
    }
    $pdo->prepare('UPDATE coach_workout_plans SET is_active = 0 WHERE id = ?')->execute([$id]);
    json_ok(['message' => 'Đã xóa giáo án tập luyện.']);
}

// ==================== ANTI-CHEAT ACTIVE SESSION TIMER: START ====================
if ($method === 'POST' && $action === 'start_session') {
    $body = read_json_body();
    $planId = (int)($body['planId'] ?? 0);
    $date = fg_valid_wk_date($body['date'] ?? null);
    if ($planId <= 0) json_error('Thiếu mã giáo án cần bắt đầu.', 422);

    $pStmt = $pdo->prepare('SELECT * FROM coach_workout_plans WHERE id = ? AND is_active = 1 LIMIT 1');
    $pStmt->execute([$planId]);
    $plan = $pStmt->fetch();
    if (!$plan) json_error('Giáo án không tồn tại hoặc đã ngừng áp dụng.', 404);

    // Anti-cheat cooldown #1: cannot repeat same Coach plan on same date or within 6 hours
    $dupStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM Nhat_Ky_Tap_Luyen
         WHERE Ma_Nguoi_Dung = ? AND Ma_Giao_An_Coach = ?
           AND (Ngay_Tap = ? OR Ket_Thuc_Luc >= DATE_SUB(NOW(), INTERVAL 6 HOUR))'
    );
    $dupStmt->execute([$uid, $planId, $date]);
    if ((int)$dupStmt->fetchColumn() > 0) {
        json_error('Bạn đã hoàn thành giáo án này hôm nay (chặn tập ảo: giới hạn 1 lần/ngày & cooldown 6 giờ cho cùng giáo án). Hãy nghỉ hồi phục hoặc chọn giáo án khác!', 429);
    }

    // Anti-cheat cooldown #2: max 2 Coach workout plans per day
    $dailyCntStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM Nhat_Ky_Tap_Luyen
         WHERE Ma_Nguoi_Dung = ? AND Ma_Giao_An_Coach IS NOT NULL AND Ngay_Tap = ?'
    );
    $dailyCntStmt->execute([$uid, $date]);
    if ((int)$dailyCntStmt->fetchColumn() >= 2) {
        json_error('Bạn đã hoàn thành tối đa 2 giáo án Coach trong ngày hôm nay. Cơ bắp cần thời gian nghỉ hồi phục!', 429);
    }

    $minDurationSec = max(60, (int)$plan['min_duration_min'] * 60);
    $token = bin2hex(random_bytes(12));
    $startedAt = time();

    $_SESSION['fg_active_wk_session'] = [
        'token' => $token,
        'planId' => $planId,
        'startedAt' => $startedAt,
        'minDurationSec' => $minDurationSec,
    ];

    json_ok([
        'session' => [
            'token' => $token,
            'planId' => $planId,
            'startedAt' => $startedAt,
            'minDurationSec' => $minDurationSec,
            'elapsedSec' => 0,
            'remainingSec' => $minDurationSec,
        ],
        'message' => "Đã bắt đầu đồng hồ bấm giờ giáo án \"{$plan['name']}\" (yêu cầu tập thực tế tối thiểu {$plan['min_duration_min']} phút)!",
    ]);
}

if ($method === 'POST' && $action === 'cancel_session') {
    unset($_SESSION['fg_active_wk_session']);
    json_ok(['message' => 'Đã hủy phiên tập hiện tại.']);
}

// ==================== ANTI-CHEAT ACTIVE SESSION TIMER: COMPLETE + OPTIONAL CHECK-IN PHOTO ====================
if ($method === 'POST' && $action === 'complete_session') {
    $body = read_json_body();
    $planId = (int)($body['planId'] ?? 0);
    $token = trim((string)($body['sessionToken'] ?? ''));
    $date = fg_valid_wk_date($body['date'] ?? null);
    $notes = mb_substr(trim((string)($body['notes'] ?? '')), 0, 240);

    $sess = $_SESSION['fg_active_wk_session'] ?? null;
    if (!is_array($sess) || (int)($sess['planId'] ?? 0) !== $planId || !hash_equals((string)($sess['token'] ?? ''), $token)) {
        json_error('Phiên bấm giờ tập không hợp lệ hoặc đã hết hạn. Vui lòng bấm "Bắt đầu phiên tập" trước khi hoàn tất!', 422);
    }

    $startedAt = (int)$sess['startedAt'];
    $minSec = (int)$sess['minDurationSec'];
    $elapsedSec = max(0, time() - $startedAt);

    // STRICT SERVER-SIDE ANTI-CHEAT TIMER GATE (blocks instant click-spamming!)
    if ($elapsedSec < $minSec) {
        $rem = $minSec - $elapsedSec;
        $remMin = (int)floor($rem / 60);
        $remSec = $rem % 60;
        $remStr = sprintf('%02d:%02d', $remMin, $remSec);
        json_error(
            "Chưa đủ thời lượng tập tối thiểu theo giáo án! Còn thiếu {$remStr} nữa mới có thể xác nhận hoàn thành (chống bấm tập ảo).",
            422,
            ['remainingSec' => $rem, 'elapsedSec' => $elapsedSec, 'minDurationSec' => $minSec]
        );
    }

    // Re-check cooldown inside complete to prevent double-submit race
    $dupStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM Nhat_Ky_Tap_Luyen
         WHERE Ma_Nguoi_Dung = ? AND Ma_Giao_An_Coach = ?
           AND (Ngay_Tap = ? OR Ket_Thuc_Luc >= DATE_SUB(NOW(), INTERVAL 6 HOUR))'
    );
    $dupStmt->execute([$uid, $planId, $date]);
    if ((int)$dupStmt->fetchColumn() > 0) {
        unset($_SESSION['fg_active_wk_session']);
        json_error('Giáo án này đã được ghi nhận hoàn thành hôm nay rồi.', 429);
    }

    $pStmt = $pdo->prepare('SELECT * FROM coach_workout_plans WHERE id = ? AND is_active = 1 LIMIT 1');
    $pStmt->execute([$planId]);
    $plan = $pStmt->fetch();
    if (!$plan) json_error('Không tìm thấy giáo án.', 404);

    // Optional Check-in Photo upload (gym / watch / workout proof for Coach verification)
    $checkinUrl = null;
    $checkinStatus = 'none';
    $checkinB64 = trim((string)($body['checkinImageBase64'] ?? ''));
    if ($checkinB64 !== '') {
        if (!preg_match('/^data:(image\/(?:jpeg|jpg|png|webp));base64,(.+)$/is', $checkinB64, $m)) {
            json_error('Ảnh check-in minh chứng không hợp lệ (chỉ hỗ trợ JPG, PNG, WebP).', 422);
        }
        $rawBytes = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
        if ($rawBytes === false || strlen($rawBytes) > 8 * 1024 * 1024) {
            json_error('Ảnh check-in quá lớn (tối đa 8MB) hoặc bị lỗi.', 422);
        }
        $checkinUrl = fg_save_compressed_upload_image($rawBytes, 'checkins', "checkin_{$uid}_p{$planId}", 960);
        $checkinStatus = 'pending';
    }

    $exMap = fg_load_exercise_map($pdo);
    $bwRow = $pdo->query('SELECT Can_Nang_Kg FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = ' . $uid . ' ORDER BY Ngay_Cap_Nhat DESC, Ma_Ho_So DESC LIMIT 1')->fetch();
    $bodyWeight = $bwRow ? (float)$bwRow['Can_Nang_Kg'] : 68.0;

    // Allow user to customize actual sets/reps/weights performed, fallback to plan defaults
    $inputItems = (isset($body['items']) && is_array($body['items']) && count($body['items']) > 0)
        ? $body['items']
        : (json_decode((string)$plan['items_json'], true) ?: []);

    $prepared = [];
    $totDuration = 0.0;
    $totCalories = 0;

    foreach ($inputItems as $it) {
        $wid = (int)($it['workoutId'] ?? 0);
        if (!isset($exMap[$wid])) continue;
        $ex = $exMap[$wid];
        $sets = max(1, min(50, (int)($it['sets'] ?? 3)));
        $reps = max(1, min(500, (int)($it['reps'] ?? 10)));
        $load = max(0.0, min(500.0, (float)($it['weightKg'] ?? 0)));
        $dur = max(1.0, min(180.0, (float)($it['durationMin'] ?? 10)));
        $calc = fg_calc_workout_calories((float)$ex['mets'], $bodyWeight, $dur, $sets, $reps, $load, (int)$ex['isBodyweight'] === 1);
        $totDuration += $dur;
        $totCalories += $calc['caloriesBurned'];
        $prepared[] = [
            'workoutId' => $wid,
            'sets' => $sets,
            'reps' => $reps,
            'load' => $load,
            'dur' => $dur,
            'calc' => $calc,
        ];
    }

    if (!$prepared) json_error('Giáo án không có bài tập hợp lệ.', 422);

    $startedSql = date('Y-m-d H:i:s', $startedAt);
    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            'INSERT INTO Nhat_Ky_Tap_Luyen
             (Ma_Nguoi_Dung, Ngay_Tap, Ten_Buoi_Tap, Ma_Giao_An_Coach, Bat_Dau_Luc, Ket_Thuc_Luc,
              Thoi_Gian_Thuc_Te_Giay, Url_Anh_Checkin, Trang_Thai_Checkin, Tong_Thoi_Luong_Phut, Tong_Calo_Tieu_Hao)
             VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?)'
        )->execute([
            $uid, $date, mb_substr('Giáo án: ' . $plan['name'], 0, 155), $planId,
            $startedSql, $elapsedSec, $checkinUrl, $checkinStatus,
            round($totDuration), $totCalories,
        ]);
        $sessionId = (int)$pdo->lastInsertId();

        $ins = $pdo->prepare(
            'INSERT INTO Chi_Tiet_Tap_Luyen
             (Ma_Buoi_Tap, Ma_Bai_Tap, So_Set, So_Rep, Muc_Ta_Kg, Thoi_Luong_Phut, Total_Volume_Kg, He_So_Cuong_Do, Calo_Tieu_Hao, Ghi_Chu)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($prepared as $p) {
            $ins->execute([
                $sessionId, $p['workoutId'], $p['sets'], $p['reps'], $p['load'], $p['dur'],
                $p['calc']['totalVolumeKg'], $p['calc']['intensityFactor'], $p['calc']['caloriesBurned'],
                $notes ?: null,
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        if ($checkinUrl) fg_delete_upload_rel_path($checkinUrl);
        json_error('Lỗi lưu hoàn thành giáo án.' . (fg_is_local_env() ? ' ' . $e->getMessage() : ''), 500);
    }

    unset($_SESSION['fg_active_wk_session']);
    $summary = fg_recalc_daily_summary($pdo, $uid, $date);
    $elapsedMinStr = max(1, (int)round($elapsedSec / 60)) . ' phút';
    fg_log_activity(
        $pdo,
        $user,
        'tracking',
        'complete_coach_workout_plan',
        "Hoàn thành giáo án Coach \"{$plan['name']}\" (bấm giờ thực {$elapsedMinStr} · {$totCalories} kcal)" . ($checkinUrl ? ' [Có ảnh check-in]' : '')
    );

    json_ok([
        'sessionId' => $sessionId,
        'totalCaloriesBurned' => $totCalories,
        'elapsedSec' => $elapsedSec,
        'checkinPhoto' => $checkinUrl,
        'checkinStatus' => $checkinStatus,
        'summary' => $summary,
        'message' => "Chúc mừng! Đã hoàn thành giáo án \"{$plan['name']}\" (tiêu hao {$totCalories} kcal) và ghi vào Nhật ký hôm nay!" . ($checkinUrl ? ' Ảnh check-in đã gửi tới Coach kiểm duyệt.' : ''),
    ], 201);
}

// ==================== COACH REVIEW STUDENT CHECK-IN PHOTO ====================
if ($method === 'POST' && $action === 'review_checkin') {
    if (!$isCoachOrAdmin) json_error('Chỉ Coach / Admin mới có quyền duyệt check-in buổi tập.', 403);
    $body = read_json_body();
    $sessionId = (int)($body['sessionId'] ?? 0);
    $decision = strtolower(trim((string)($body['decision'] ?? '')));
    if ($sessionId <= 0 || !in_array($decision, ['verify', 'reject'], true)) {
        json_error('Yêu cầu duyệt check-in không hợp lệ.', 422);
    }

    $st = $pdo->prepare(
        'SELECT nk.Ma_Buoi_Tap, nk.Ten_Buoi_Tap, nk.Trang_Thai_Checkin, u.Ho_Ten AS studentName,
                u.Ma_Coach_Phu_Trach AS studentCoachId, p.coach_id AS planCoachId
         FROM Nhat_Ky_Tap_Luyen nk
         JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = nk.Ma_Nguoi_Dung
         LEFT JOIN coach_workout_plans p ON p.id = nk.Ma_Giao_An_Coach
         WHERE nk.Ma_Buoi_Tap = ? LIMIT 1'
    );
    $st->execute([$sessionId]);
    $row = $st->fetch();
    if (!$row) json_error('Không tìm thấy buổi tập check-in.', 404);
    if ($user['role'] === 'coach' && (int)$row['planCoachId'] !== $uid && (int)$row['studentCoachId'] !== $uid) {
        json_error('Bạn không phụ trách học viên hoặc giáo án này.', 403);
    }

    $newStatus = $decision === 'verify' ? 'verified' : 'none';
    $pdo->prepare('UPDATE Nhat_Ky_Tap_Luyen SET Trang_Thai_Checkin = ? WHERE Ma_Buoi_Tap = ?')->execute([$newStatus, $sessionId]);
    fg_log_activity($pdo, $user, 'coach', 'review_workout_checkin', ($decision === 'verify' ? 'Xác nhận ảnh check-in buổi tập của ' : 'Từ chối ảnh check-in của ') . $row['studentName']);

    json_ok([
        'status' => $newStatus,
        'message' => $decision === 'verify'
            ? "Đã xác nhận minh chứng buổi tập thật của học viên {$row['studentName']}!"
            : "Đã từ chối ảnh check-in của {$row['studentName']}.",
    ]);
}

json_error('Hành động giáo án tập không hợp lệ.', 400);
