<?php
/**
 * FlexGrown – Workouts Catalog & Admin/Coach CRUD API (FR12, FR20)
 * Đồng bộ kèm số lần đã ghi hôm nay (Single Source of Truth) cho user đang đăng nhập
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
fg_verify_csrf_origin();
$pdo = fg_db();
fg_ensure_account_schema($pdo);

// Tự động chuẩn hóa cột Url_Hinh_Anh của Bai_Tap trên Linux/Apache (sửa link ngoài lỗi, sai đường dẫn hoặc sai hoa/thường)
function fg_ensure_exercise_images(PDO $pdo): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $rows = $pdo->query(
            'SELECT b.Ma_Bai_Tap, b.Ma_Code_BT, b.Ten_Bai_Tap, b.Url_Hinh_Anh, nc.Ten_Nhom_Co
             FROM Bai_Tap b
             LEFT JOIN Nhom_Co nc ON nc.Ma_Nhom_Co = b.Ma_Nhom_Co'
        )->fetchAll();
        $upd = null;
        foreach ($rows as $r) {
            $cur = trim((string)($r['Url_Hinh_Anh'] ?? ''));
            $resolved = fg_resolve_exercise_image(
                $cur,
                (string)($r['Ten_Bai_Tap'] ?? ''),
                (string)($r['Ma_Code_BT'] ?? ''),
                (string)($r['Ten_Nhom_Co'] ?? '')
            );
            if ($cur !== $resolved) {
                $upd ??= $pdo->prepare('UPDATE `Bai_Tap` SET `Url_Hinh_Anh` = ? WHERE `Ma_Bai_Tap` = ?');
                $upd->execute([$resolved, (int)$r['Ma_Bai_Tap']]);
            }
        }
    } catch (Throwable $e) {
        // Read-time fg_resolve_exercise_image fallback still applies
    }
}

fg_ensure_exercise_images($pdo);

if ($method === 'GET') {
    $includeInactive = (($_GET['all'] ?? '') === '1');
    $user = fg_require_auth($pdo);
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) ? (string)$_GET['date'] : date('Y-m-d');

    $sql = 'SELECT b.Ma_Bai_Tap AS id, b.Ma_Code_BT AS code, b.Ma_Nhom_Co AS muscleGroupId,
                   nc.Ten_Nhom_Co AS muscleGroup, b.Ten_Bai_Tap AS name,
                   b.Muc_Tieu_Phu_Hop AS goalsCsv, b.Nhom_Do_Tuoi AS ageGroupsCsv,
                   b.Do_Tuoi_Min AS ageMin, b.Do_Tuoi_Max AS ageMax,
                   b.Do_Kho AS difficulty, b.Dung_Cu AS equipment,
                   b.Chi_So_METs AS mets, COALESCE(b.METs_Chuan_Admin, b.Chi_So_METs) AS adminBaseMets,
                   b.La_Bodyweight AS isBodyweight,
                   b.Mo_Ta AS description, b.Huong_Dan_Json AS instructionsJson,
                   b.Luu_Y AS tips, b.Url_Hinh_Anh AS thumbnail,
                   b.Motion_Key AS motionKey, b.Baki_Review_Json AS bakiReviewJson,
                   b.Trang_Thai AS active
            FROM Bai_Tap b
            JOIN Nhom_Co nc ON nc.Ma_Nhom_Co = b.Ma_Nhom_Co';
    if (!$includeInactive || !$user || !in_array($user['role'], ['admin', 'coach'], true)) {
        $sql .= ' WHERE b.Trang_Thai = 1';
    }
    $sql .= ' ORDER BY b.Ma_Bai_Tap ASC';

    $rows = $pdo->query($sql)->fetchAll();

    // Today's logged count per exercise (Single Source of Truth badge)
    $todayCounts = [];
    if ($user) {
        $cStmt = $pdo->prepare(
            'SELECT ct.Ma_Bai_Tap, COUNT(*) AS cnt, COALESCE(SUM(ct.Calo_Tieu_Hao), 0) AS kcal
             FROM Nhat_Ky_Tap_Luyen nk
             JOIN Chi_Tiet_Tap_Luyen ct ON ct.Ma_Buoi_Tap = nk.Ma_Buoi_Tap
             WHERE nk.Ma_Nguoi_Dung = ? AND nk.Ngay_Tap = ?
             GROUP BY ct.Ma_Bai_Tap'
        );
        $cStmt->execute([$user['id'], $date]);
        foreach ($cStmt->fetchAll() as $c) {
            $todayCounts[(int)$c['Ma_Bai_Tap']] = [
                'count' => (int)$c['cnt'],
                'kcal' => (int)round((float)$c['kcal']),
            ];
        }
    }

    $workouts = array_map(static function ($r) use ($todayCounts) {
        $id = (int)$r['id'];
        $rawGoals = array_values(array_filter(array_map('trim', explode(',', (string)$r['goalsCsv']))));
        // Normalize legacy "Duy trì sức khỏe" -> "Duy trì" so filter matches Coach & Admin consistently
        $goals = array_values(array_unique(array_map(static fn($g) => $g === 'Duy trì sức khỏe' ? 'Duy trì' : $g, $rawGoals)));
        $ageGroups = array_values(array_filter(array_map('trim', explode(',', (string)$r['ageGroupsCsv']))));
        $instructions = json_decode((string)$r['instructionsJson'], true);
        if (!is_array($instructions)) $instructions = array_values(array_filter(array_map('trim', explode("\n", (string)$r['instructionsJson']))));
        $bakiReview = json_decode((string)$r['bakiReviewJson'], true);

        return [
            'id' => $id,
            'code' => $r['code'] ?: ('bt' . str_pad((string)$id, 3, '0', STR_PAD_LEFT)),
            'muscleGroupId' => (int)$r['muscleGroupId'],
            'muscleGroup' => $r['muscleGroup'],
            'name' => $r['name'],
            'goals' => $goals,
            'ageGroups' => $ageGroups,
            'ageMin' => (int)$r['ageMin'],
            'ageMax' => (int)$r['ageMax'],
            'difficulty' => $r['difficulty'],
            'equipment' => $r['equipment'],
            'mets' => (float)$r['mets'],
            'adminBaseMets' => (float)$r['adminBaseMets'],
            'isBodyweight' => (int)$r['isBodyweight'] === 1,
            'description' => $r['description'] ?? '',
            'instructions' => $instructions,
            'tips' => $r['tips'] ?? '',
            'thumbnail' => fg_resolve_exercise_image(
                (string)($r['thumbnail'] ?? ''),
                (string)($r['name'] ?? ''),
                (string)($r['code'] ?? ''),
                (string)($r['muscleGroup'] ?? '')
            ),
            'motionKey' => $r['motionKey'] ?: null,
            'bakiReview' => is_array($bakiReview) ? $bakiReview : null,
            'active' => (int)$r['active'] === 1,
            'todayLoggedCount' => $todayCounts[$id]['count'] ?? 0,
            'todayLoggedKcal' => $todayCounts[$id]['kcal'] ?? 0,
        ];
    }, $rows);

    $muscleGroups = $pdo->query('SELECT Ma_Nhom_Co AS id, Ten_Nhom_Co AS name FROM Nhom_Co ORDER BY Ma_Nhom_Co ASC')->fetchAll();

    // Top 3 bài tập yêu thích của User (SQL GROUP BY từ lịch sử tập trong DB)
    $topFavorites = [];
    if ($user) {
        $tfStmt = $pdo->prepare(
            'SELECT bt.Ma_Bai_Tap AS workoutId, bt.Ten_Bai_Tap AS name, nc.Ten_Nhom_Co AS muscleGroup,
                    bt.Url_Hinh_Anh AS thumbnail, bt.Chi_So_METs AS mets, bt.La_Bodyweight AS isBodyweight,
                    COUNT(*) AS sessionCount,
                    MAX(ct.Muc_Ta_Kg) AS maxWeightKg,
                    ROUND(SUM(ct.Calo_Tieu_Hao), 0) AS totalCalories
             FROM Chi_Tiet_Tap_Luyen ct
             JOIN Nhat_Ky_Tap_Luyen nk ON nk.Ma_Buoi_Tap = ct.Ma_Buoi_Tap
             JOIN Bai_Tap bt ON bt.Ma_Bai_Tap = ct.Ma_Bai_Tap
             JOIN Nhom_Co nc ON nc.Ma_Nhom_Co = bt.Ma_Nhom_Co
             WHERE nk.Ma_Nguoi_Dung = ? AND bt.Trang_Thai = 1
             GROUP BY bt.Ma_Bai_Tap, bt.Ten_Bai_Tap, nc.Ten_Nhom_Co, bt.Url_Hinh_Anh, bt.Chi_So_METs, bt.La_Bodyweight
             ORDER BY sessionCount DESC, MAX(ct.Thoi_Gian_Ghi) DESC
             LIMIT 3'
        );
        $tfStmt->execute([$user['id']]);
        $topFavorites = array_map(static fn($r) => [
            'workoutId' => (int)$r['workoutId'],
            'name' => (string)$r['name'],
            'muscleGroup' => (string)$r['muscleGroup'],
            'thumbnail' => fg_resolve_exercise_image(
                (string)($r['thumbnail'] ?? ''),
                (string)($r['name'] ?? ''),
                null,
                (string)($r['muscleGroup'] ?? '')
            ),
            'mets' => (float)$r['mets'],
            'isBodyweight' => (int)$r['isBodyweight'] === 1,
            'sessionCount' => (int)$r['sessionCount'],
            'maxWeightKg' => (float)$r['maxWeightKg'],
            'totalCalories' => (int)round((float)$r['totalCalories']),
        ], $tfStmt->fetchAll());
    }

    json_ok([
        'workouts' => $workouts,
        'muscleGroups' => $muscleGroups,
        'topFavorites' => $topFavorites,
        'date' => $date,
    ]);
}

// CRUD requires Admin or Coach
$actor = fg_require_role(['admin', 'coach'], $pdo);
$body = read_json_body();

if ($method === 'POST') {
    if ($actor['role'] !== 'admin') {
        json_error('Chỉ Quản trị viên (Admin) mới được thêm bài tập gốc mới. Coach vui lòng chọn bài tập từ danh mục Admin để biên soạn!', 403);
    }
    $name = trim((string)($body['name'] ?? ''));
    $muscleGroupId = (int)($body['muscleGroupId'] ?? 0);
    $mets = (float)($body['mets'] ?? 0);
    $difficulty = (string)($body['difficulty'] ?? 'Trung bình');
    $equipment = trim((string)($body['equipment'] ?? 'Không cần'));
    $goals = is_array($body['goals'] ?? null) ? implode(', ', $body['goals']) : trim((string)($body['goals'] ?? 'Tăng cơ, Duy trì sức khỏe'));
    $ageGroups = is_array($body['ageGroups'] ?? null) ? implode(',', $body['ageGroups']) : trim((string)($body['ageGroups'] ?? '16-25,26-35,36-50'));
    $isBodyweight = !empty($body['isBodyweight']) ? 1 : 0;
    $description = trim((string)($body['description'] ?? ''));
    $instructions = $body['instructions'] ?? [];
    if (is_string($instructions)) {
        $instructions = array_values(array_filter(array_map('trim', explode("\n", $instructions))));
    }
    $tips = trim((string)($body['tips'] ?? ''));
    $thumbnail = fg_resolve_exercise_image(trim((string)($body['thumbnail'] ?? '')), $name);
    $motionKey = trim((string)($body['motionKey'] ?? '')) ?: null;

    if ($name === '' || $muscleGroupId <= 0 || $mets <= 0) {
        json_error('Vui lòng nhập đầy đủ Tên bài tập, Nhóm cơ và Chỉ số METs (> 0).', 422);
    }

    $code = 'bt' . str_pad((string)random_int(100, 999), 3, '0', STR_PAD_LEFT) . substr(uniqid(), -2);
    $stmt = $pdo->prepare(
        'INSERT INTO Bai_Tap
         (Ma_Code_BT, Ma_Nhom_Co, Ten_Bai_Tap, Muc_Tieu_Phu_Hop, Nhom_Do_Tuoi, Do_Kho, Dung_Cu, Chi_So_METs, METs_Chuan_Admin,
          La_Bodyweight, Mo_Ta, Huong_Dan_Json, Luu_Y, Url_Hinh_Anh, Motion_Key, Nguoi_Tao_Id, Trang_Thai)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
    );
    $stmt->execute([
        $code, $muscleGroupId, $name, $goals, $ageGroups, $difficulty, $equipment, $mets, $mets,
        $isBodyweight, $description, json_encode($instructions, JSON_UNESCAPED_UNICODE),
        $tips, $thumbnail, $motionKey, $actor['id'],
    ]);

    $newExId = (int)$pdo->lastInsertId();
    fg_log_activity($pdo, $actor, 'coach', 'coach_create_exercise', "Biên soạn bài tập mới: {$name} (METs {$mets})");
    json_ok(['id' => $newExId, 'message' => 'Đã thêm bài tập mới thành công!'], 201);
}

if ($method === 'PUT') {
    $id = (int)($body['id'] ?? ($_GET['id'] ?? 0));
    if ($id <= 0) json_error('Thiếu mã bài tập cần cập nhật.', 422);

    $existingStmt = $pdo->prepare('SELECT * FROM Bai_Tap WHERE Ma_Bai_Tap = ? LIMIT 1');
    $existingStmt->execute([$id]);
    $existing = $existingStmt->fetch();
    if (!$existing) json_error('Không tìm thấy bài tập này trong danh mục chuẩn của Admin.', 404);

    $isCoachOnly = ($actor['role'] === 'coach');

    // Coach cannot rename master exercise or change its primary muscle group (strictly bound to Admin catalog)
    $name = $isCoachOnly ? (string)$existing['Ten_Bai_Tap'] : trim((string)($body['name'] ?? ''));
    $muscleGroupId = $isCoachOnly ? (int)$existing['Ma_Nhom_Co'] : (int)($body['muscleGroupId'] ?? 0);
    // Use immutable METs_Chuan_Admin so Coach edits can NEVER drift beyond ±1.5 across repeated saves!
    $adminBaselineMets = (float)($existing['METs_Chuan_Admin'] ?? $existing['Chi_So_METs']);
    $mets = (float)($body['mets'] ?? $existing['Chi_So_METs']);
    if ($name === '' || $muscleGroupId <= 0 || $mets <= 0 || $mets > 20) {
        json_error('Tên bài tập, Nhóm cơ và METs (0.5–20) không hợp lệ.', 422);
    }
    if ($isCoachOnly) {
        $minMets = max(1.5, round($adminBaselineMets - 1.5, 1));
        $maxMets = min(15.0, round($adminBaselineMets + 1.5, 1));
        if ($mets < $minMets || $mets > $maxMets) {
            json_error("Chỉ số METs của bài tập này phải nằm trong khoảng ràng buộc {$minMets} – {$maxMets} (chuẩn Admin: {$adminBaselineMets}).", 422);
        }
    }

    $difficulty = (string)($body['difficulty'] ?? $existing['Do_Kho']);
    if (!in_array($difficulty, ['Dễ', 'Trung bình', 'Khó'], true)) {
        $difficulty = 'Trung bình';
    }

    $equipment = trim((string)($body['equipment'] ?? $existing['Dung_Cu']));
    if ($isCoachOnly) {
        // Validate equipment against Admin catalog options
        $validEqRows = $pdo->query('SELECT DISTINCT Dung_Cu FROM Bai_Tap WHERE Trang_Thai = 1 AND Dung_Cu IS NOT NULL AND Dung_Cu <> ""')->fetchAll(PDO::FETCH_COLUMN);
        $allowedEq = array_unique(array_merge(
            array_map('trim', $validEqRows),
            ['Không cần', 'Không cần dụng cụ', 'Thảm tập', 'Thảm Yoga', 'Xà đơn', 'Ghế / Xà kép', 'Tạ đôi (không bắt buộc)', 'Thanh đòn hoặc Tạ đôi', 'Tạ đôi hoặc Thanh EZ', 'Ghế tạ, Thanh đòn, Đĩa tạ', 'Rack Squat, Thanh đòn, Đĩa tạ', 'Thanh đòn, Đĩa tạ', 'Máy kéo cáp', 'Máy Leg Curl', 'Máy chạy bộ', 'Bậc thang hoặc Máy calf raise']
        ));
        if ($equipment === '' || !in_array($equipment, $allowedEq, true)) {
            json_error('Dụng cụ phải được chọn từ danh sách tùy chọn chuẩn do Admin cung cấp.', 422);
        }
        $bwEquipSet = ['Không cần', 'Không cần dụng cụ', 'Thảm tập', 'Thảm Yoga', 'Xà đơn', 'Ghế / Xà kép'];
        // Always sync bodyweight flag accurately from chosen equipment (no sticky 1 when switching to weights!)
        $isBodyweight = in_array($equipment, $bwEquipSet, true) ? 1 : 0;
    } else {
        $isBodyweight = !empty($body['isBodyweight']) ? 1 : 0;
    }

    // Goals: strictly enforce 3 core directions for Coach (Giảm mỡ / Duy trì / Tăng cơ)
    $rawGoals = is_array($body['goals'] ?? null)
        ? $body['goals']
        : array_values(array_filter(array_map('trim', explode(',', (string)($body['goals'] ?? '')))));
    if ($isCoachOnly) {
        $allowedGoals = ['Giảm mỡ', 'Duy trì', 'Tăng cơ'];
        $filteredGoals = array_values(array_intersect($allowedGoals, $rawGoals));
        if (!$filteredGoals) {
            json_error('Vui lòng chọn ít nhất 1 trong 3 hướng mục tiêu chuẩn: Giảm mỡ, Duy trì, Tăng cơ.', 422);
        }
        $goals = implode(', ', $filteredGoals);
    } else {
        $goals = $rawGoals ? implode(', ', $rawGoals) : 'Tăng cơ';
    }

    $ageGroups = is_array($body['ageGroups'] ?? null)
        ? implode(',', $body['ageGroups'])
        : trim((string)($body['ageGroups'] ?? ($existing['Nhom_Do_Tuoi'] ?: '16-25,26-35,36-50')));
    $description = trim((string)($body['description'] ?? ($existing['Mo_Ta'] ?? '')));
    $instructions = $body['instructions'] ?? [];
    if (is_string($instructions)) {
        $instructions = array_values(array_filter(array_map('trim', explode("\n", $instructions))));
    }
    $tips = trim((string)($body['tips'] ?? ''));
    $rawThumbInput = $isCoachOnly ? '' : trim((string)($body['thumbnail'] ?? ''));
    $thumbnail = $rawThumbInput !== '' ? fg_resolve_exercise_image($rawThumbInput, $name) : '';
    $active = $isCoachOnly ? (int)$existing['Trang_Thai'] : (isset($body['active']) ? ($body['active'] ? 1 : 0) : 1);

    $stmt = $pdo->prepare(
        'UPDATE Bai_Tap
         SET Ma_Nhom_Co = ?, Ten_Bai_Tap = ?, Muc_Tieu_Phu_Hop = ?, Nhom_Do_Tuoi = ?,
             Do_Kho = ?, Dung_Cu = ?, Chi_So_METs = ?,
             METs_Chuan_Admin = CASE WHEN ? = 1 THEN ? ELSE COALESCE(METs_Chuan_Admin, ?) END,
             La_Bodyweight = ?,
             Mo_Ta = ?, Huong_Dan_Json = ?, Luu_Y = ?,
             Url_Hinh_Anh = COALESCE(NULLIF(?, ""), Url_Hinh_Anh),
             Trang_Thai = ?
         WHERE Ma_Bai_Tap = ?'
    );
    $isAdminActor = ($actor['role'] === 'admin') ? 1 : 0;
    $stmt->execute([
        $muscleGroupId, $name, $goals, $ageGroups, $difficulty, $equipment, $mets,
        $isAdminActor, $mets, $adminBaselineMets,
        $isBodyweight,
        $description, json_encode($instructions, JSON_UNESCAPED_UNICODE), $tips, $thumbnail, $active, $id,
    ]);

    fg_log_activity($pdo, $actor, 'coach', 'coach_update_exercise', "Biên soạn chuẩn hóa bài tập: {$name} (METs {$mets} · {$goals})");
    json_ok(['message' => 'Đã cập nhật biên soạn bài tập chuẩn thành công!']);
}

if ($method === 'DELETE') {
    if ($actor['role'] !== 'admin') {
        json_error('Chỉ Quản trị viên (Admin) mới có quyền xóa/ẩn bài tập khỏi danh mục chuẩn.', 403);
    }
    $id = (int)($_GET['id'] ?? ($body['id'] ?? 0));
    $mode = strtolower(trim((string)($_GET['mode'] ?? ($body['mode'] ?? 'hide'))));
    if ($id <= 0) json_error('Thiếu mã bài tập cần xử lý.', 422);

    if ($mode === 'hard') {
        $usedStmt = $pdo->prepare('SELECT COUNT(*) FROM Chi_Tiet_Tap_Luyen WHERE Ma_Bai_Tap = ?');
        $usedStmt->execute([$id]);
        $usedCount = (int)$usedStmt->fetchColumn();
        if ($usedCount > 0) {
            json_error(
                "Không thể xóa vĩnh viễn vì bài tập này đang nằm trong {$usedCount} lượt tập lịch sử của người dùng. Hãy bấm nút \"Ẩn\" để ngừng hiển thị mà vẫn bảo toàn lịch sử!",
                409
            );
        }
        $pdo->prepare('DELETE FROM Bai_Tap WHERE Ma_Bai_Tap = ?')->execute([$id]);
        json_ok(['message' => 'Đã xóa vĩnh viễn bài tập khỏi cơ sở dữ liệu!']);
    }

    // Soft-delete (Ẩn) to preserve foreign-key integrity in workout logs
    $pdo->prepare('UPDATE Bai_Tap SET Trang_Thai = 0 WHERE Ma_Bai_Tap = ?')->execute([$id]);
    json_ok(['message' => 'Đã ẩn bài tập khỏi thư viện (có thể Khôi phục lại bất cứ lúc nào).']);
}

json_error('Phương thức không được hỗ trợ.', 405);
