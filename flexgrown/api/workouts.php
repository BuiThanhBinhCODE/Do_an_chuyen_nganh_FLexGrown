<?php
/**
 * FlexGrown – Workouts Catalog & Admin/Coach CRUD API (FR12, FR20)
 * Đồng bộ kèm số lần đã ghi hôm nay (Single Source of Truth) cho user đang đăng nhập
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo = fg_db();

if ($method === 'GET') {
    $includeInactive = (($_GET['all'] ?? '') === '1');
    $user = fg_require_auth($pdo);
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) ? (string)$_GET['date'] : date('Y-m-d');

    $sql = 'SELECT b.Ma_Bai_Tap AS id, b.Ma_Code_BT AS code, b.Ma_Nhom_Co AS muscleGroupId,
                   nc.Ten_Nhom_Co AS muscleGroup, b.Ten_Bai_Tap AS name,
                   b.Muc_Tieu_Phu_Hop AS goalsCsv, b.Nhom_Do_Tuoi AS ageGroupsCsv,
                   b.Do_Tuoi_Min AS ageMin, b.Do_Tuoi_Max AS ageMax,
                   b.Do_Kho AS difficulty, b.Dung_Cu AS equipment,
                   b.Chi_So_METs AS mets, b.La_Bodyweight AS isBodyweight,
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
        $goals = array_values(array_filter(array_map('trim', explode(',', (string)$r['goalsCsv']))));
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
            'isBodyweight' => (int)$r['isBodyweight'] === 1,
            'description' => $r['description'] ?? '',
            'instructions' => $instructions,
            'tips' => $r['tips'] ?? '',
            'thumbnail' => $r['thumbnail'] ?: '../assets/images/exercises/bench-press.jpg',
            'motionKey' => $r['motionKey'] ?: null,
            'bakiReview' => is_array($bakiReview) ? $bakiReview : null,
            'active' => (int)$r['active'] === 1,
            'todayLoggedCount' => $todayCounts[$id]['count'] ?? 0,
            'todayLoggedKcal' => $todayCounts[$id]['kcal'] ?? 0,
        ];
    }, $rows);

    $muscleGroups = $pdo->query('SELECT Ma_Nhom_Co AS id, Ten_Nhom_Co AS name FROM Nhom_Co ORDER BY Ma_Nhom_Co ASC')->fetchAll();

    json_ok([
        'workouts' => $workouts,
        'muscleGroups' => $muscleGroups,
        'date' => $date,
    ]);
}

// CRUD requires Admin or Coach
$actor = fg_require_role(['admin', 'coach'], $pdo);
$body = read_json_body();

if ($method === 'POST') {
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
    $thumbnail = trim((string)($body['thumbnail'] ?? '../assets/images/exercises/bench-press.jpg'));
    $motionKey = trim((string)($body['motionKey'] ?? '')) ?: null;

    if ($name === '' || $muscleGroupId <= 0 || $mets <= 0) {
        json_error('Vui lòng nhập đầy đủ Tên bài tập, Nhóm cơ và Chỉ số METs (> 0).', 422);
    }

    $code = 'bt' . str_pad((string)random_int(100, 999), 3, '0', STR_PAD_LEFT) . substr(uniqid(), -2);
    $stmt = $pdo->prepare(
        'INSERT INTO Bai_Tap
         (Ma_Code_BT, Ma_Nhom_Co, Ten_Bai_Tap, Muc_Tieu_Phu_Hop, Nhom_Do_Tuoi, Do_Kho, Dung_Cu, Chi_So_METs,
          La_Bodyweight, Mo_Ta, Huong_Dan_Json, Luu_Y, Url_Hinh_Anh, Motion_Key, Nguoi_Tao_Id, Trang_Thai)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
    );
    $stmt->execute([
        $code, $muscleGroupId, $name, $goals, $ageGroups, $difficulty, $equipment, $mets,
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

    $name = trim((string)($body['name'] ?? ''));
    $muscleGroupId = (int)($body['muscleGroupId'] ?? 0);
    $mets = (float)($body['mets'] ?? 0);
    if ($name === '' || $muscleGroupId <= 0 || $mets <= 0) {
        json_error('Tên bài tập, Nhóm cơ và METs (> 0) không hợp lệ.', 422);
    }

    $difficulty = (string)($body['difficulty'] ?? 'Trung bình');
    $equipment = trim((string)($body['equipment'] ?? 'Không cần'));
    $goals = is_array($body['goals'] ?? null) ? implode(', ', $body['goals']) : trim((string)($body['goals'] ?? 'Tăng cơ'));
    $ageGroups = is_array($body['ageGroups'] ?? null) ? implode(',', $body['ageGroups']) : trim((string)($body['ageGroups'] ?? '16-25,26-35,36-50'));
    $isBodyweight = !empty($body['isBodyweight']) ? 1 : 0;
    $description = trim((string)($body['description'] ?? ''));
    $instructions = $body['instructions'] ?? [];
    if (is_string($instructions)) {
        $instructions = array_values(array_filter(array_map('trim', explode("\n", $instructions))));
    }
    $tips = trim((string)($body['tips'] ?? ''));
    $thumbnail = trim((string)($body['thumbnail'] ?? ''));
    $active = isset($body['active']) ? ($body['active'] ? 1 : 0) : 1;

    $stmt = $pdo->prepare(
        'UPDATE Bai_Tap
         SET Ma_Nhom_Co = ?, Ten_Bai_Tap = ?, Muc_Tieu_Phu_Hop = ?, Nhom_Do_Tuoi = ?,
             Do_Kho = ?, Dung_Cu = ?, Chi_So_METs = ?, La_Bodyweight = ?,
             Mo_Ta = ?, Huong_Dan_Json = ?, Luu_Y = ?,
             Url_Hinh_Anh = COALESCE(NULLIF(?, ""), Url_Hinh_Anh),
             Trang_Thai = ?
         WHERE Ma_Bai_Tap = ?'
    );
    $stmt->execute([
        $muscleGroupId, $name, $goals, $ageGroups, $difficulty, $equipment, $mets, $isBodyweight,
        $description, json_encode($instructions, JSON_UNESCAPED_UNICODE), $tips, $thumbnail, $active, $id,
    ]);

    fg_log_activity($pdo, $actor, 'coach', 'coach_update_exercise', "Cập nhật bài tập chuyên môn: {$name} (METs {$mets})");
    json_ok(['message' => 'Đã cập nhật bài tập thành công!']);
}

if ($method === 'DELETE') {
    $id = (int)($_GET['id'] ?? ($body['id'] ?? 0));
    if ($id <= 0) json_error('Thiếu mã bài tập cần xóa.', 422);

    // Soft-delete per LC09 to preserve foreign-key integrity in workout logs
    $pdo->prepare('UPDATE Bai_Tap SET Trang_Thai = 0 WHERE Ma_Bai_Tap = ?')->execute([$id]);
    json_ok(['message' => 'Đã xóa (ẩn) bài tập khỏi danh mục hoạt động!']);
}

json_error('Phương thức không được hỗ trợ.', 405);
