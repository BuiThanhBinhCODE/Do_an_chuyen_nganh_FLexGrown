<?php
/**
 * FlexGrown – Coach / PT Dashboard API (Phạm vi ĐACN)
 * Quản lý bài tập & thực đơn gợi ý mẫu, xem danh sách học viên & tiến độ cơ bản
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? 'dashboard';
$pdo = fg_db();
$coach = fg_require_role(['coach', 'admin'], $pdo);
$cid = $coach['id'];

if ($method === 'GET' && $action === 'dashboard') {
    // Student list with latest biometrics, goal & today's summary
    $students = $pdo->query(
        'SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name, u.Email AS email,
                u.Gioi_Tinh AS gender, u.Ma_Coach_Phu_Trach AS coachId,
                c.Ho_Ten AS coachName,
                h.Can_Nang_Kg AS weight, h.Chieu_Cao_Cm AS height, h.BMI AS bmi,
                h.Phan_Loai_BMI AS bmiLabel, h.TDEE AS tdee, h.Nuoc_Muc_Tieu_Ml AS targetWater,
                g.Loai_Muc_Tieu AS goalType, g.Can_Nang_Muc_Tieu AS targetWeight, g.Calo_Muc_Tieu AS targetCalories,
                tk.Tong_Calo_Nap AS todayIn, tk.Tong_Calo_Tap_Luyen AS todayBurned,
                tk.Tong_Nuoc_Ml AS todayWater, tk.Da_Chot_Ngay AS todayClosed
         FROM Nguoi_Dung u
         JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro AND r.Ten_Vai_Tro = "user"
         LEFT JOIN Nguoi_Dung c ON c.Ma_Nguoi_Dung = u.Ma_Coach_Phu_Trach
         LEFT JOIN Ho_So_Sinh_Trac_Hoc h ON h.Ma_Ho_So = (
             SELECT Ma_Ho_So FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = u.Ma_Nguoi_Dung ORDER BY Ngay_Cap_Nhat DESC, Ma_Ho_So DESC LIMIT 1
         )
         LEFT JOIN Muc_Tieu_The_Hinh g ON g.Ma_Muc_Tieu = (
             SELECT Ma_Muc_Tieu FROM Muc_Tieu_The_Hinh WHERE Ma_Nguoi_Dung = u.Ma_Nguoi_Dung AND Trang_Thai = 1 ORDER BY Ma_Muc_Tieu DESC LIMIT 1
         )
         LEFT JOIN Thong_Ke_Tien_Do tk ON tk.Ma_Nguoi_Dung = u.Ma_Nguoi_Dung AND tk.Ngay_Ghi_Nhan = CURDATE()
         WHERE u.Trang_Thai = 1
         ORDER BY (u.Ma_Coach_Phu_Trach = ' . $cid . ') DESC, u.Ma_Nguoi_Dung ASC'
    )->fetchAll();

    $plans = $pdo->query(
        'SELECT td.Ma_Thuc_Don AS id, td.Ma_Coach AS coachId, u.Ho_Ten AS coachName,
                td.Ten_Thuc_Don AS name, td.Muc_Tieu AS goalType,
                td.Tong_Calo_Du_Kien AS estimatedCalories, td.Mo_Ta AS description,
                td.Chi_Tiet_Json AS detailsJson, DATE_FORMAT(td.Ngay_Tao, "%Y-%m-%d") AS createdAt
         FROM Thuc_Don_Goi_Y td
         JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = td.Ma_Coach
         WHERE td.Trang_Thai = 1
         ORDER BY td.Ma_Thuc_Don DESC'
    )->fetchAll();

    foreach ($plans as &$p) {
        $p['id'] = (int)$p['id'];
        $p['coachId'] = (int)$p['coachId'];
        $p['estimatedCalories'] = (int)$p['estimatedCalories'];
        $p['details'] = json_decode((string)$p['detailsJson'], true) ?: [];
        unset($p['detailsJson']);
    }
    unset($p);

    json_ok([
        'coach' => $coach,
        'students' => $students,
        'mealPlans' => $plans,
    ]);
}

$body = read_json_body();

if ($method === 'POST' && $action === 'assign_student') {
    $studentId = (int)($body['studentId'] ?? 0);
    $assign = !empty($body['assign']);
    if ($studentId <= 0) json_error('Thiếu mã học viên.', 422);

    $stStu = $pdo->prepare('SELECT Ho_Ten FROM Nguoi_Dung WHERE Ma_Nguoi_Dung = ? LIMIT 1');
    $stStu->execute([$studentId]);
    $stuName = (string)($stStu->fetchColumn() ?: ('#' . $studentId));

    $pdo->prepare('UPDATE Nguoi_Dung SET Ma_Coach_Phu_Trach = ? WHERE Ma_Nguoi_Dung = ? AND Ma_Vai_Tro = 1')
        ->execute([$assign ? $cid : null, $studentId]);
    fg_log_activity($pdo, $coach, 'coach', 'coach_assign_student', $assign ? "Nhận phụ trách theo dõi học viên: {$stuName}" : "Bỏ phụ trách học viên: {$stuName}");
    json_ok(['message' => $assign ? 'Đã nhận theo dõi học viên này.' : 'Đã bỏ gán theo dõi học viên.']);
}

if ($method === 'POST' && $action === 'save_meal_plan') {
    $id = (int)($body['id'] ?? 0);
    $name = trim((string)($body['name'] ?? ''));
    $goalType = in_array((string)($body['goalType'] ?? 'DuyTri'), ['GiamCan', 'DuyTri', 'TangCo'], true)
        ? (string)$body['goalType'] : 'DuyTri';
    $estKcal = max(800, (int)($body['estimatedCalories'] ?? 2000));
    $desc = trim((string)($body['description'] ?? ''));
    $details = [
        'Sang' => trim((string)($body['sang'] ?? '')),
        'Trua' => trim((string)($body['trua'] ?? '')),
        'Phu'  => trim((string)($body['phu'] ?? '')),
        'Toi'  => trim((string)($body['toi'] ?? '')),
        'GhiChu' => trim((string)($body['ghiChu'] ?? '')),
    ];

    if ($name === '') json_error('Vui lòng nhập tên thực đơn gợi ý.', 422);

    if ($id > 0) {
        $pdo->prepare(
            'UPDATE Thuc_Don_Goi_Y
             SET Ten_Thuc_Don = ?, Muc_Tieu = ?, Tong_Calo_Du_Kien = ?, Mo_Ta = ?, Chi_Tiet_Json = ?
             WHERE Ma_Thuc_Don = ?'
        )->execute([$name, $goalType, $estKcal, $desc, json_encode($details, JSON_UNESCAPED_UNICODE), $id]);
        fg_log_activity($pdo, $coach, 'coach', 'coach_save_meal_plan', "Cập nhật thực đơn gợi ý: {$name} ({$estKcal} kcal)");
        json_ok(['message' => 'Đã cập nhật thực đơn gợi ý!']);
    } else {
        $pdo->prepare(
            'INSERT INTO Thuc_Don_Goi_Y (Ma_Coach, Ten_Thuc_Don, Muc_Tieu, Tong_Calo_Du_Kien, Mo_Ta, Chi_Tiet_Json, Trang_Thai)
             VALUES (?, ?, ?, ?, ?, ?, 1)'
        )->execute([$cid, $name, $goalType, $estKcal, $desc, json_encode($details, JSON_UNESCAPED_UNICODE)]);
        fg_log_activity($pdo, $coach, 'coach', 'coach_save_meal_plan', "Tạo thực đơn gợi ý mới: {$name} ({$estKcal} kcal)");
        json_ok(['id' => (int)$pdo->lastInsertId(), 'message' => 'Đã tạo thực đơn gợi ý mới!'], 201);
    }
}

if ($method === 'DELETE' && $action === 'delete_meal_plan') {
    $id = (int)($_GET['id'] ?? ($body['id'] ?? 0));
    $stP = $pdo->prepare('SELECT Ten_Thuc_Don FROM Thuc_Don_Goi_Y WHERE Ma_Thuc_Don = ? LIMIT 1');
    $stP->execute([$id]);
    $pName = (string)($stP->fetchColumn() ?: ('#' . $id));
    $pdo->prepare('UPDATE Thuc_Don_Goi_Y SET Trang_Thai = 0 WHERE Ma_Thuc_Don = ?')->execute([$id]);
    fg_log_activity($pdo, $coach, 'coach', 'coach_delete_meal_plan', "Xóa thực đơn gợi ý: {$pName}");
    json_ok(['message' => 'Đã xóa thực đơn gợi ý.']);
}

json_error('Hành động Coach không hợp lệ.', 400);
