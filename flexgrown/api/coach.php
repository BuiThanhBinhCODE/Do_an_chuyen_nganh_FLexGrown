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

    // Master catalogs managed by Admin (strict constraints for Coach authoring)
    $adminFoods = $pdo->query(
        'SELECT tp.Ma_Thuc_Pham AS id, tp.Ma_Nhom_TP AS groupId, nt.Ten_Nhom_TP AS groupName,
                tp.Ten_Thuc_Pham AS name, tp.Don_Vi_Tinh AS unit, tp.Khoi_Luong_Chuan_G AS standardGrams,
                tp.Calo AS calories, tp.Protein_G AS protein, tp.Carb_G AS carb, tp.Fat_G AS fat,
                tp.Url_Hinh_Anh AS imageUrl
         FROM Thuc_Pham tp
         JOIN Nhom_Thuc_Pham nt ON nt.Ma_Nhom_TP = tp.Ma_Nhom_TP
         WHERE tp.La_Mon_Tuy_Chinh = 0 AND tp.Trang_Thai = 1
         ORDER BY tp.Ma_Nhom_TP ASC, tp.Ten_Thuc_Pham ASC'
    )->fetchAll();
    foreach ($adminFoods as &$f) {
        $f['id'] = (int)$f['id'];
        $f['groupId'] = (int)$f['groupId'];
        $f['standardGrams'] = (float)$f['standardGrams'];
        $f['calories'] = (float)$f['calories'];
        $f['protein'] = (float)$f['protein'];
        $f['carb'] = (float)$f['carb'];
        $f['fat'] = (float)$f['fat'];
        if (empty($f['imageUrl'])) $f['imageUrl'] = '../assets/images/foods/default_food.png';
    }
    unset($f);

    $foodGroups = $pdo->query('SELECT Ma_Nhom_TP AS id, Ten_Nhom_TP AS name FROM Nhom_Thuc_Pham ORDER BY Ma_Nhom_TP ASC')->fetchAll();
    $adminEquipments = $pdo->query(
        'SELECT DISTINCT Dung_Cu FROM Bai_Tap WHERE Trang_Thai = 1 AND Dung_Cu IS NOT NULL AND Dung_Cu <> "" ORDER BY Dung_Cu ASC'
    )->fetchAll(PDO::FETCH_COLUMN);

    json_ok([
        'coach' => $coach,
        'students' => $students,
        'mealPlans' => $plans,
        'adminFoods' => $adminFoods,
        'foodGroups' => $foodGroups,
        'adminEquipments' => array_values($adminEquipments),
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
    $goalType = (string)($body['goalType'] ?? '');
    if (!in_array($goalType, ['GiamCan', 'DuyTri', 'TangCo'], true)) {
        json_error('Mục tiêu thực đơn phải thuộc 1 trong 3 hướng chuẩn: Giảm mỡ, Duy trì hoặc Tăng cơ.', 422);
    }
    $desc = trim((string)($body['description'] ?? ''));
    $ghiChu = trim((string)($body['ghiChu'] ?? ''));

    if ($name === '') json_error('Vui lòng nhập tên thực đơn gợi ý.', 422);

    // STRICT CONSTRAINT: Every dish in Sang/Trua/Phu/Toi MUST come from Admin's standard Thuc_Pham catalog
    $mealItems = is_array($body['mealItems'] ?? null) ? $body['mealItems'] : null;
    if (!$mealItems) {
        json_error('Thực đơn phải chọn món từ Danh mục món ăn chuẩn do Admin cung cấp (không nhập tự do).', 422);
    }

    $slots = ['Sang', 'Trua', 'Phu', 'Toi'];
    $allIds = [];
    foreach ($slots as $slot) {
        if (!empty($mealItems[$slot]) && is_array($mealItems[$slot])) {
            foreach ($mealItems[$slot] as $entry) {
                $fid = (int)($entry['foodId'] ?? 0);
                if ($fid > 0) $allIds[$fid] = true;
            }
        }
    }
    if (empty($allIds)) {
        json_error('Vui lòng chọn ít nhất 1 món ăn từ Danh mục chuẩn của Admin cho thực đơn.', 422);
    }

    $idList = array_keys($allIds);
    $placeholders = implode(',', array_fill(0, count($idList), '?'));
    $fStmt = $pdo->prepare(
        "SELECT Ma_Thuc_Pham AS id, Ten_Thuc_Pham AS name, Don_Vi_Tinh AS unit,
                Calo AS calories, Protein_G AS protein, Carb_G AS carb, Fat_G AS fat,
                Url_Hinh_Anh AS imageUrl
         FROM Thuc_Pham
         WHERE Ma_Thuc_Pham IN ({$placeholders}) AND La_Mon_Tuy_Chinh = 0 AND Trang_Thai = 1"
    );
    $fStmt->execute($idList);
    $foodMap = [];
    foreach ($fStmt->fetchAll() as $row) {
        $foodMap[(int)$row['id']] = $row;
    }

    // Recompute exact Calories & Macros on server directly from Admin DB records
    $totalKcal = 0.0;
    $totalP = 0.0;
    $totalC = 0.0;
    $totalF = 0.0;
    $structured = ['Sang' => [], 'Trua' => [], 'Phu' => [], 'Toi' => []];
    $slotTexts = ['Sang' => '', 'Trua' => '', 'Phu' => '', 'Toi' => ''];

    foreach ($slots as $slot) {
        $parts = [];
        $entries = (!empty($mealItems[$slot]) && is_array($mealItems[$slot])) ? $mealItems[$slot] : [];
        foreach ($entries as $entry) {
            $fid = (int)($entry['foodId'] ?? 0);
            if (!isset($foodMap[$fid])) {
                json_error("Món ăn #{$fid} không nằm trong Danh mục chuẩn của Admin.", 422);
            }
            $servings = round(max(0.25, min(10.0, (float)($entry['servings'] ?? 1))), 2);
            $f = $foodMap[$fid];
            $kcal = round((float)$f['calories'] * $servings, 1);
            $pro  = round((float)$f['protein'] * $servings, 1);
            $carb = round((float)$f['carb'] * $servings, 1);
            $fat  = round((float)$f['fat'] * $servings, 1);

            $totalKcal += $kcal;
            $totalP += $pro;
            $totalC += $carb;
            $totalF += $fat;

            $structured[$slot][] = [
                'foodId' => $fid,
                'name' => $f['name'],
                'unit' => $f['unit'],
                'servings' => $servings,
                'calories' => $kcal,
                'protein' => $pro,
                'carb' => $carb,
                'fat' => $fat,
                'imageUrl' => $f['imageUrl'] ?: '../assets/images/foods/default_food.png',
            ];
            $qtyStr = ($servings == 1.0) ? $f['unit'] : ($servings . ' × ' . $f['unit']);
            $parts[] = "{$f['name']} ({$qtyStr} · " . round($kcal) . " kcal)";
        }
        $slotTexts[$slot] = implode(' + ', $parts);
    }

    $estKcal = (int)round($totalKcal);
    if ($estKcal < 300 || $estKcal > 5500) {
        json_error("Tổng năng lượng thực đơn ({$estKcal} kcal) nằm ngoài ngưỡng hợp lý (300 – 5.500 kcal). Vui lòng điều chỉnh số món hoặc khẩu phần.", 422);
    }

    $details = [
        'Sang' => $slotTexts['Sang'],
        'Trua' => $slotTexts['Trua'],
        'Phu'  => $slotTexts['Phu'],
        'Toi'  => $slotTexts['Toi'],
        'GhiChu' => $ghiChu,
        'items' => $structured,
        'macros' => [
            'calories' => $estKcal,
            'protein' => round($totalP, 1),
            'carb' => round($totalC, 1),
            'fat' => round($totalF, 1),
        ],
    ];

    if ($id > 0) {
        $pdo->prepare(
            'UPDATE Thuc_Don_Goi_Y
             SET Ten_Thuc_Don = ?, Muc_Tieu = ?, Tong_Calo_Du_Kien = ?, Mo_Ta = ?, Chi_Tiet_Json = ?
             WHERE Ma_Thuc_Don = ?'
        )->execute([$name, $goalType, $estKcal, $desc, json_encode($details, JSON_UNESCAPED_UNICODE), $id]);
        fg_log_activity($pdo, $coach, 'coach', 'coach_save_meal_plan', "Cập nhật thực đơn gợi ý: {$name} ({$estKcal} kcal · tự tính từ món Admin)");
        json_ok(['estimatedCalories' => $estKcal, 'macros' => $details['macros'], 'message' => "Đã cập nhật thực đơn chuẩn ({$estKcal} kcal)!"]);
    } else {
        $pdo->prepare(
            'INSERT INTO Thuc_Don_Goi_Y (Ma_Coach, Ten_Thuc_Don, Muc_Tieu, Tong_Calo_Du_Kien, Mo_Ta, Chi_Tiet_Json, Trang_Thai)
             VALUES (?, ?, ?, ?, ?, ?, 1)'
        )->execute([$cid, $name, $goalType, $estKcal, $desc, json_encode($details, JSON_UNESCAPED_UNICODE)]);
        fg_log_activity($pdo, $coach, 'coach', 'coach_save_meal_plan', "Tạo thực đơn gợi ý mới: {$name} ({$estKcal} kcal · tự tính từ món Admin)");
        json_ok(['id' => (int)$pdo->lastInsertId(), 'estimatedCalories' => $estKcal, 'macros' => $details['macros'], 'message' => "Đã tạo thực đơn chuẩn ({$estKcal} kcal)!"], 201);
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
