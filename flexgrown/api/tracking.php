<?php
/**
 * FlexGrown – Single Source of Truth Daily Tracking API (Giai đoạn 2)
 * Tổng hợp duy nhất: Bữa ăn (Sáng/Trưa/Tối/Phụ) + Nước uống & Calo có đường + Buổi tập (Volume & Cường độ) + Chốt ngày In/Out
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';
fg_verify_csrf_origin();
$pdo = fg_db();
$user = fg_require_auth($pdo);
$uid = $user['id'];

function fg_valid_date(mixed $d): string {
    return (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) ? $d : date('Y-m-d');
}

if ($method === 'GET') {
    $date = fg_valid_date($_GET['date'] ?? null);

    // Ensure summary row is up-to-date
    $summary = fg_recalc_daily_summary($pdo, $uid, $date);

    // 1. Meal logs for date
    $mStmt = $pdo->prepare(
        'SELECT ct.Ma_CT_Bua_An AS id, nk.Loai_Bua AS mealType, ct.Ma_Thuc_Pham AS foodId,
                ct.Ten_Mon_Ghi_Nhan AS name, ct.Don_Vi_Hien_Thi AS unit,
                ct.So_Luong AS quantity, ct.Khoi_Luong_Gram AS grams,
                ct.Calo_Quy_Doi AS calories, ct.Protein_G AS protein,
                ct.Carb_G AS carb, ct.Fat_G AS fat, ct.Nguon_Ghi AS source,
                COALESCE(
                    NULLIF(ct.Url_Anh_Mon, ""),
                    NULLIF(tp.Url_Hinh_Anh, ""),
                    (SELECT tp2.Url_Hinh_Anh FROM Thuc_Pham tp2 WHERE tp2.Ten_Thuc_Pham = ct.Ten_Mon_Ghi_Nhan AND tp2.Url_Hinh_Anh IS NOT NULL AND tp2.Url_Hinh_Anh <> "" LIMIT 1),
                    "assets/images/foods/default_food.png"
                ) AS imageUrl,
                ct.Ma_Thuc_Don_Ap_Dung AS mealPlanId,
                DATE_FORMAT(ct.Thoi_Gian_Ghi, "%H:%i") AS loggedTime
         FROM Nhat_Ky_An_Uong nk
         JOIN Chi_Tiet_Bua_An ct ON ct.Ma_Nhat_Ky_An = nk.Ma_Nhat_Ky_An
         LEFT JOIN Thuc_Pham tp ON tp.Ma_Thuc_Pham = ct.Ma_Thuc_Pham
         WHERE nk.Ma_Nguoi_Dung = ? AND nk.Ngay_An = ?
         ORDER BY FIELD(nk.Loai_Bua, "Sang", "Trua", "Toi", "Phu"), ct.Ma_CT_Bua_An ASC'
    );
    $mStmt->execute([$uid, $date]);
    $meals = array_map(static fn($r) => [
        'id' => (int)$r['id'],
        'mealType' => $r['mealType'],
        'foodId' => $r['foodId'] !== null ? (int)$r['foodId'] : null,
        'name' => $r['name'],
        'unit' => $r['unit'],
        'quantity' => (float)$r['quantity'],
        'grams' => $r['grams'] !== null ? (float)$r['grams'] : null,
        'calories' => round((float)$r['calories'], 1),
        'protein' => round((float)$r['protein'], 1),
        'carb' => round((float)$r['carb'], 1),
        'fat' => round((float)$r['fat'], 1),
        'source' => $r['source'],
        'imageUrl' => $r['imageUrl'] ?: null,
        'mealPlanId' => $r['mealPlanId'] !== null ? (int)$r['mealPlanId'] : null,
        'loggedTime' => $r['loggedTime'],
    ], $mStmt->fetchAll());

    // 2. Water logs for date
    $wStmt = $pdo->prepare(
        'SELECT nk.Ma_Nhat_Ky_Nuoc AS id, nk.Ma_Loai_Nuoc AS beverageId,
                ln.Ten_Loai_Nuoc AS beverageName, ln.So_Calo_Moi_100ml AS kcalPer100ml,
                nk.Luong_Nuoc_Ml AS ml, nk.Calo_Nuoc AS calories,
                nk.Nguon_Ghi AS source, nk.Url_Anh_Nuoc AS imageUrl,
                DATE_FORMAT(nk.Ngay_Uong, "%H:%i") AS loggedTime
         FROM Nhat_Ky_Nuoc_Uong nk
         JOIN Loai_Nuoc ln ON ln.Ma_Loai_Nuoc = nk.Ma_Loai_Nuoc
         WHERE nk.Ma_Nguoi_Dung = ? AND DATE(nk.Ngay_Uong) = ?
         ORDER BY nk.Ma_Nhat_Ky_Nuoc DESC'
    );
    $wStmt->execute([$uid, $date]);
    $waters = array_map(static fn($r) => [
        'id' => (int)$r['id'],
        'beverageId' => (int)$r['beverageId'],
        'beverageName' => $r['beverageName'],
        'kcalPer100ml' => (float)$r['kcalPer100ml'],
        'ml' => (int)$r['ml'],
        'calories' => round((float)$r['calories'], 1),
        'source' => (string)($r['source'] ?? 'quick'),
        'imageUrl' => $r['imageUrl'] ?: null,
        'loggedTime' => $r['loggedTime'],
    ], $wStmt->fetchAll());

    // Water reminder config
    $remStmt = $pdo->prepare(
        'SELECT TIME_FORMAT(Gio_Bat_Dau, "%H:%i") AS startTime,
                TIME_FORMAT(Gio_Ket_Thuc, "%H:%i") AS endTime,
                Chu_Ky_Phut AS intervalMin, Trang_Thai_Bat AS enabled
         FROM Cau_Hinh_Nhac_Nuoc WHERE Ma_Nguoi_Dung = ? LIMIT 1'
    );
    $remStmt->execute([$uid]);
    $waterReminder = $remStmt->fetch() ?: [
        'startTime' => '07:30',
        'endTime' => '21:30',
        'intervalMin' => 90,
        'enabled' => 1,
    ];
    $waterReminder['intervalMin'] = (int)$waterReminder['intervalMin'];
    $waterReminder['enabled'] = (int)$waterReminder['enabled'] === 1;

    // 3. Workout logs for date (with session grouping & Coach plan check-in info)
    $tStmt = $pdo->prepare(
        'SELECT ct.Ma_CT_Tap AS id, ct.Ma_Buoi_Tap AS sessionId,
                nk.Ten_Buoi_Tap AS sessionName, nk.Ma_Giao_An_Coach AS coachPlanId,
                nk.Url_Anh_Checkin AS checkinPhoto, nk.Trang_Thai_Checkin AS checkinStatus,
                ct.Ma_Bai_Tap AS workoutId, bt.Ten_Bai_Tap AS workoutName,
                bt.Ma_Nhom_Co AS muscleGroupId, nc.Ten_Nhom_Co AS muscleGroup,
                bt.Chi_So_METs AS mets, bt.La_Bodyweight AS isBodyweight,
                ct.So_Set AS sets, ct.So_Rep AS reps, ct.Muc_Ta_Kg AS weightKg,
                ct.Thoi_Luong_Phut AS durationMin, ct.Total_Volume_Kg AS totalVolumeKg,
                ct.He_So_Cuong_Do AS intensityFactor, ct.Calo_Tieu_Hao AS caloriesBurned,
                ct.Ghi_Chu AS notes, DATE_FORMAT(ct.Thoi_Gian_Ghi, "%H:%i") AS loggedTime
         FROM Nhat_Ky_Tap_Luyen nk
         JOIN Chi_Tiet_Tap_Luyen ct ON ct.Ma_Buoi_Tap = nk.Ma_Buoi_Tap
         JOIN Bai_Tap bt ON bt.Ma_Bai_Tap = ct.Ma_Bai_Tap
         JOIN Nhom_Co nc ON nc.Ma_Nhom_Co = bt.Ma_Nhom_Co
         WHERE nk.Ma_Nguoi_Dung = ? AND nk.Ngay_Tap = ?
         ORDER BY ct.Ma_Buoi_Tap DESC, ct.Ma_CT_Tap ASC'
    );
    $tStmt->execute([$uid, $date]);
    $workouts = array_map(static fn($r) => [
        'id' => (int)$r['id'],
        'sessionId' => (int)$r['sessionId'],
        'sessionName' => $r['sessionName'] ?: null,
        'coachPlanId' => $r['coachPlanId'] !== null ? (int)$r['coachPlanId'] : null,
        'checkinPhoto' => $r['checkinPhoto'] ?: null,
        'checkinStatus' => (string)($r['checkinStatus'] ?? 'none'),
        'workoutId' => (int)$r['workoutId'],
        'workoutName' => $r['workoutName'],
        'muscleGroupId' => (int)$r['muscleGroupId'],
        'muscleGroup' => $r['muscleGroup'],
        'mets' => (float)$r['mets'],
        'isBodyweight' => (int)$r['isBodyweight'] === 1,
        'sets' => (int)$r['sets'],
        'reps' => (int)$r['reps'],
        'weightKg' => (float)$r['weightKg'],
        'durationMin' => (float)$r['durationMin'],
        'totalVolumeKg' => (float)$r['totalVolumeKg'],
        'intensityFactor' => (float)$r['intensityFactor'],
        'caloriesBurned' => (int)round((float)$r['caloriesBurned']),
        'notes' => $r['notes'] ?? '',
        'loggedTime' => $r['loggedTime'],
    ], $tStmt->fetchAll());

    // 4. Bio, Goal & Day close status
    $bio = $pdo->query(
        'SELECT Can_Nang_Kg AS weight, BMI AS bmi, BMR AS bmr, TDEE AS tdee, Nuoc_Muc_Tieu_Ml AS water
         FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = ' . $uid . ' ORDER BY Ngay_Cap_Nhat DESC, Ma_Ho_So DESC LIMIT 1'
    )->fetch() ?: null;

    $goal = $pdo->query(
        'SELECT Loai_Muc_Tieu AS goalType, Can_Nang_Muc_Tieu AS targetWeight,
                Calo_Muc_Tieu AS targetCalories, Ty_Le_Protein AS proteinPct,
                Ty_Le_Carb AS carbPct, Ty_Le_Fat AS fatPct
         FROM Muc_Tieu_The_Hinh WHERE Ma_Nguoi_Dung = ' . $uid . ' AND Trang_Thai = 1 ORDER BY Ma_Muc_Tieu DESC LIMIT 1'
    )->fetch() ?: null;

    $tkStmt = $pdo->prepare(
        'SELECT TIME_FORMAT(Gio_Chot_Ngay, "%H:%i") AS cutoffTime,
                Da_Chot_Ngay AS isClosed, Thoi_Diem_Chot AS closedAt, Nhan_Xet_Ngay AS feedback
         FROM Thong_Ke_Tien_Do WHERE Ma_Nguoi_Dung = ? AND Ngay_Ghi_Nhan = ? LIMIT 1'
    );
    $tkStmt->execute([$uid, $date]);
    $tk = $tkStmt->fetch() ?: ['cutoffTime' => $user['cutoffTime'] ?: '22:00', 'isClosed' => 0, 'closedAt' => null, 'feedback' => null];

    $targetKcal = $goal ? (float)$goal['targetCalories'] : ($bio ? (float)$bio['tdee'] : 2000.0);
    $pPct = $goal ? (float)$goal['proteinPct'] : 30.0;
    $cPct = $goal ? (float)$goal['carbPct'] : 45.0;
    $fPct = $goal ? (float)$goal['fatPct'] : 25.0;

    $summary['targetCalories'] = round($targetKcal);
    $summary['targetProteinG'] = round(($targetKcal * $pPct / 100.0) / 4.0);
    $summary['targetCarbG'] = round(($targetKcal * $cPct / 100.0) / 4.0);
    $summary['targetFatG'] = round(($targetKcal * $fPct / 100.0) / 9.0);
    $summary['targetWaterMl'] = $bio ? (int)$bio['water'] : 2000;
    $summary['goalType'] = $goal['goalType'] ?? 'DuyTri';
    $summary['cutoffTime'] = $tk['cutoffTime'] ?: '22:00';
    $summary['isClosed'] = (int)$tk['isClosed'] === 1;
    $summary['closedAt'] = $tk['closedAt'];
    $summary['feedback'] = $tk['feedback'];
    $summary['userWeightKg'] = $bio ? (float)$bio['weight'] : 68.0;

    // 5. 7-day history for trend chart
    $histStmt = $pdo->prepare(
        'SELECT Ngay_Ghi_Nhan AS date, Can_Nang_Ghi_Nhan AS weight,
                Tong_Calo_Nap AS caloriesIn, Tong_Calo_Tieu_Hao AS caloriesOut,
                Tong_Calo_Tap_Luyen AS workoutCalories, Chenh_Lech_Calo AS netBalance,
                Tong_Nuoc_Ml AS waterMl, Da_Chot_Ngay AS isClosed, Nhan_Xet_Ngay AS feedback
         FROM Thong_Ke_Tien_Do
         WHERE Ma_Nguoi_Dung = ? AND Ngay_Ghi_Nhan <= ?
         ORDER BY Ngay_Ghi_Nhan DESC LIMIT 7'
    );
    $histStmt->execute([$uid, $date]);
    $history = array_reverse($histStmt->fetchAll());

    $beverages = $pdo->query('SELECT Ma_Loai_Nuoc AS id, Ten_Loai_Nuoc AS name, So_Calo_Moi_100ml AS kcalPer100ml FROM Loai_Nuoc WHERE Trang_Thai = 1 ORDER BY Ma_Loai_Nuoc ASC')->fetchAll();

    // Distinct muscle group IDs trained on this date (for 2D anatomical body highlight)
    $trainedMuscleIds = array_values(array_unique(array_map(static fn($w) => (int)$w['muscleGroupId'], $workouts)));

    json_ok([
        'date' => $date,
        'summary' => $summary,
        'bio' => $bio,
        'goal' => $goal,
        'meals' => $meals,
        'waters' => $waters,
        'waterReminder' => $waterReminder,
        'workouts' => $workouts,
        'trainedMuscleIds' => $trainedMuscleIds,
        'beverages' => $beverages,
        'history7d' => $history,
    ]);
}

$body = read_json_body();

// ---------------- MEAL LOGS ----------------
if ($action === 'log_meal' && $method === 'POST') {
    $date = fg_valid_date($body['date'] ?? null);
    $mealType = (string)($body['mealType'] ?? 'Trua');
    if (!in_array($mealType, ['Sang', 'Trua', 'Toi', 'Phu'], true)) $mealType = 'Trua';

    $foodId = !empty($body['foodId']) ? (int)$body['foodId'] : null;
    $name = trim((string)($body['name'] ?? ''));
    $unit = trim((string)($body['unit'] ?? '1 khẩu phần'));
    $quantity = (float)($body['quantity'] ?? 1);
    if ($quantity <= 0 || $quantity > 50) {
        json_error('Số lượng khẩu phần phải từ 0.1 đến 50.', 422);
    }
    $grams = null;
    if (isset($body['grams']) && $body['grams'] !== '' && $body['grams'] !== null) {
        $gVal = (float)$body['grams'];
        if ($gVal <= 0 || $gVal > 5000) {
            json_error('Khối lượng món ăn phải từ 1 đến 5.000 gram.', 422);
        }
        $grams = round($gVal, 1);
    }
    $source = in_array((string)($body['source'] ?? 'search'), ['search', 'ai_image', 'ai_camera', 'custom', 'coach_verified'], true)
        ? (string)$body['source'] : 'search';

    $rawImgUrl = trim((string)($body['imageUrl'] ?? ''));
    $imageUrl = ($rawImgUrl !== '' && (str_starts_with($rawImgUrl, '../assets/uploads/') || str_starts_with($rawImgUrl, '../assets/images/')) && !str_contains($rawImgUrl, '..' . '/..'))
        ? $rawImgUrl : null;
    $mealPlanId = !empty($body['mealPlanId']) ? (int)$body['mealPlanId'] : null;

    $calories = (float)($body['calories'] ?? -1);
    $protein = (float)($body['protein'] ?? 0);
    $carb = (float)($body['carb'] ?? 0);
    $fat = (float)($body['fat'] ?? 0);

    // Always compute server-side from DB when logging a catalog food via search (never trust client-forged kcal)
    if ($foodId && ($source === 'search' || $calories < 0 || $name === '')) {
        $fStmt = $pdo->prepare('SELECT * FROM Thuc_Pham WHERE Ma_Thuc_Pham = ? LIMIT 1');
        $fStmt->execute([$foodId]);
        $f = $fStmt->fetch();
        if (!$f) json_error('Không tìm thấy món ăn trong danh mục.', 404);
        $ratio = ($grams !== null && (float)$f['Khoi_Luong_Chuan_G'] > 0)
            ? ($grams / (float)$f['Khoi_Luong_Chuan_G'])
            : $quantity;
        $name = (string)$f['Ten_Thuc_Pham'];
        $unit = $grams !== null ? ($grams . 'g') : ($quantity . ' × ' . $f['Don_Vi_Tinh']);
        $calories = round((float)$f['Calo'] * $ratio, 1);
        $protein = round((float)$f['Protein_G'] * $ratio, 1);
        $carb = round((float)$f['Carb_G'] * $ratio, 1);
        $fat = round((float)$f['Fat_G'] * $ratio, 1);
        if ($imageUrl === null && !empty($f['Url_Hinh_Anh'])) {
            $imageUrl = (string)$f['Url_Hinh_Anh'];
        }
    }

    if ($name === '' || $calories < 0 || $calories > 10000 || $protein < 0 || $protein > 1000 || $carb < 0 || $carb > 1000 || $fat < 0 || $fat > 1000) {
        json_error('Tên món ăn hoặc chỉ số Calo (0–10.000) / Macro (0–1.000g) không hợp lệ.', 422);
    }

    // Ensure Nhat_Ky_An_Uong header exists
    $pdo->prepare(
        'INSERT INTO Nhat_Ky_An_Uong (Ma_Nguoi_Dung, Ngay_An, Loai_Bua, Tong_Calo_Bua)
         VALUES (?, ?, ?, 0)
         ON DUPLICATE KEY UPDATE Ma_Nhat_Ky_An = LAST_INSERT_ID(Ma_Nhat_Ky_An)'
    )->execute([$uid, $date, $mealType]);
    $mealLogId = (int)$pdo->lastInsertId();

    $ins = $pdo->prepare(
        'INSERT INTO Chi_Tiet_Bua_An
         (Ma_Nhat_Ky_An, Ma_Thuc_Pham, Ten_Mon_Ghi_Nhan, Don_Vi_Hien_Thi, So_Luong, Khoi_Luong_Gram, Calo_Quy_Doi, Protein_G, Carb_G, Fat_G, Nguon_Ghi, Url_Anh_Mon, Ma_Thuc_Don_Ap_Dung)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $ins->execute([$mealLogId, $foodId, $name, $unit, $quantity, $grams, $calories, $protein, $carb, $fat, $source, $imageUrl, $mealPlanId]);
    $detailId = (int)$pdo->lastInsertId();

    $summary = fg_recalc_daily_summary($pdo, $uid, $date);
    $mealLabels = ['Sang' => 'Sáng', 'Trua' => 'Trưa', 'Toi' => 'Tối', 'Phu' => 'Phụ'];
    $mLbl = $mealLabels[$mealType] ?? $mealType;
    $srcLbl = $source === 'ai_image' ? ' [Ảnh AI]' : ($source === 'ai_camera' ? ' [Camera AI]' : '');
    fg_log_activity($pdo, $user, 'tracking', 'log_meal', "Ghi nhận bữa {$mLbl}: {$name} ({$calories} kcal){$srcLbl}");
    json_ok(['id' => $detailId, 'summary' => $summary, 'message' => "Đã ghi nhận {$name} ({$calories} kcal) vào Nhật ký hôm nay!"], 201);
}

if ($action === 'update_meal' && $method === 'PUT') {
    $id = (int)($body['id'] ?? ($_GET['id'] ?? 0));
    if ($id <= 0) json_error('Thiếu mã bản ghi bữa ăn.', 422);

    $chk = $pdo->prepare(
        'SELECT ct.Ma_CT_Bua_An, nk.Ngay_An, nk.Ma_Nguoi_Dung
         FROM Chi_Tiet_Bua_An ct
         JOIN Nhat_Ky_An_Uong nk ON nk.Ma_Nhat_Ky_An = ct.Ma_Nhat_Ky_An
         WHERE ct.Ma_CT_Bua_An = ? LIMIT 1'
    );
    $chk->execute([$id]);
    $row = $chk->fetch();
    if (!$row || (int)$row['Ma_Nguoi_Dung'] !== $uid) json_error('Không tìm thấy bản ghi bữa ăn.', 404);

    $name = trim((string)($body['name'] ?? ''));
    $unit = trim((string)($body['unit'] ?? '1 khẩu phần'));
    $quantity = max(0.1, min(50.0, (float)($body['quantity'] ?? 1)));
    $grams = (isset($body['grams']) && $body['grams'] !== '' && $body['grams'] !== null)
        ? max(1.0, min(5000.0, (float)$body['grams']))
        : null;
    $calories = (float)($body['calories'] ?? -1);
    $protein = (float)($body['protein'] ?? 0);
    $carb = (float)($body['carb'] ?? 0);
    $fat = (float)($body['fat'] ?? 0);

    if ($name === '' || $calories < 0 || $calories > 10000 || $protein < 0 || $protein > 1000 || $carb < 0 || $carb > 1000 || $fat < 0 || $fat > 1000) {
        json_error('Tên món hoặc chỉ số Calo (0–10.000) / Macro (0–1.000g) không hợp lệ.', 422);
    }

    $pdo->prepare(
        'UPDATE Chi_Tiet_Bua_An
         SET Ten_Mon_Ghi_Nhan = ?, Don_Vi_Hien_Thi = ?, So_Luong = ?,
             Khoi_Luong_Gram = COALESCE(?, Khoi_Luong_Gram),
             Calo_Quy_Doi = ?, Protein_G = ?, Carb_G = ?, Fat_G = ?
         WHERE Ma_CT_Bua_An = ?'
    )->execute([$name, $unit, $quantity, $grams, $calories, $protein, $carb, $fat, $id]);

    $summary = fg_recalc_daily_summary($pdo, $uid, (string)$row['Ngay_An']);
    fg_log_activity($pdo, $user, 'tracking', 'update_meal', "Chỉnh sửa bữa ăn: {$name} ({$calories} kcal)");
    json_ok(['summary' => $summary, 'message' => 'Đã cập nhật dòng nhật ký món ăn!']);
}

if ($action === 'delete_meal' && $method === 'DELETE') {
    $id = (int)($_GET['id'] ?? ($body['id'] ?? 0));
    $chk = $pdo->prepare(
        'SELECT ct.Ma_CT_Bua_An, ct.Ma_Nhat_Ky_An, nk.Ngay_An, nk.Ma_Nguoi_Dung
         FROM Chi_Tiet_Bua_An ct
         JOIN Nhat_Ky_An_Uong nk ON nk.Ma_Nhat_Ky_An = ct.Ma_Nhat_Ky_An
         WHERE ct.Ma_CT_Bua_An = ? LIMIT 1'
    );
    $chk->execute([$id]);
    $row = $chk->fetch();
    if (!$row || (int)$row['Ma_Nguoi_Dung'] !== $uid) json_error('Không tìm thấy bản ghi bữa ăn.', 404);

    $pdo->prepare('DELETE FROM Chi_Tiet_Bua_An WHERE Ma_CT_Bua_An = ?')->execute([$id]);
    // Remove empty parent Nhat_Ky_An_Uong header if no meal items remain
    $remMeal = $pdo->prepare('SELECT COUNT(*) FROM Chi_Tiet_Bua_An WHERE Ma_Nhat_Ky_An = ?');
    $remMeal->execute([(int)$row['Ma_Nhat_Ky_An']]);
    if ((int)$remMeal->fetchColumn() === 0) {
        $pdo->prepare('DELETE FROM Nhat_Ky_An_Uong WHERE Ma_Nhat_Ky_An = ?')->execute([(int)$row['Ma_Nhat_Ky_An']]);
    }
    $summary = fg_recalc_daily_summary($pdo, $uid, (string)$row['Ngay_An']);
    fg_log_activity($pdo, $user, 'tracking', 'delete_meal', 'Xóa 1 món khỏi nhật ký ăn uống ngày ' . date('d/m/Y', strtotime((string)$row['Ngay_An'])));
    json_ok(['summary' => $summary, 'message' => 'Đã xóa món khỏi nhật ký hôm nay.']);
}

// ---------------- WATER LOGS & REMINDER (FR09–FR11, BR05, BR06) ----------------
if ($action === 'log_water' && $method === 'POST') {
    $date = fg_valid_date($body['date'] ?? null);
    $beverageId = (int)($body['beverageId'] ?? 1);
    $ml = (int)($body['ml'] ?? 0);
    if ($ml <= 0 || $ml > 5000) json_error('Dung tích nước phải từ 1 đến 5000 ml.', 422);

    $bStmt = $pdo->prepare('SELECT Ten_Loai_Nuoc, So_Calo_Moi_100ml FROM Loai_Nuoc WHERE Ma_Loai_Nuoc = ? LIMIT 1');
    $bStmt->execute([$beverageId]);
    $bev = $bStmt->fetch();
    if (!$bev) json_error('Loại đồ uống không tồn tại.', 404);

    $kcal = round(($ml / 100.0) * (float)$bev['So_Calo_Moi_100ml'], 1);
    $dt = ($date === date('Y-m-d')) ? date('Y-m-d H:i:s') : ($date . ' 12:00:00');
    $wSource = in_array((string)($body['source'] ?? 'quick'), ['quick', 'manual', 'ai_scan'], true) ? (string)$body['source'] : 'quick';
    $rawWImg = trim((string)($body['imageUrl'] ?? ''));
    $wImg = ($rawWImg !== '' && str_starts_with($rawWImg, '../assets/uploads/water/') && !str_contains($rawWImg, '..' . '/..')) ? $rawWImg : null;

    $pdo->prepare(
        'INSERT INTO Nhat_Ky_Nuoc_Uong (Ma_Nguoi_Dung, Ma_Loai_Nuoc, Ngay_Uong, Luong_Nuoc_Ml, Calo_Nuoc, Nguon_Ghi, Url_Anh_Nuoc)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$uid, $beverageId, $dt, $ml, $kcal, $wSource, $wImg]);

    $summary = fg_recalc_daily_summary($pdo, $uid, $date);
    fg_log_activity($pdo, $user, 'tracking', 'log_water', "Ghi nhận nước uống: +{$ml}ml {$bev['Ten_Loai_Nuoc']}" . ($kcal > 0 ? " (+{$kcal} kcal)" : ''));
    $msg = $kcal > 0
        ? "Đã ghi +{$ml}ml {$bev['Ten_Loai_Nuoc']} (+{$kcal} kcal từ đồ uống có đường vào tổng Calo nạp)."
        : "Đã ghi +{$ml}ml {$bev['Ten_Loai_Nuoc']}!";
    json_ok(['id' => (int)$pdo->lastInsertId(), 'calories' => $kcal, 'summary' => $summary, 'message' => $msg], 201);
}

if ($action === 'delete_water' && $method === 'DELETE') {
    $id = (int)($_GET['id'] ?? ($body['id'] ?? 0));
    $chk = $pdo->prepare('SELECT Ma_Nguoi_Dung, DATE(Ngay_Uong) AS d FROM Nhat_Ky_Nuoc_Uong WHERE Ma_Nhat_Ky_Nuoc = ? LIMIT 1');
    $chk->execute([$id]);
    $row = $chk->fetch();
    if (!$row || (int)$row['Ma_Nguoi_Dung'] !== $uid) json_error('Không tìm thấy bản ghi nước uống.', 404);

    $pdo->prepare('DELETE FROM Nhat_Ky_Nuoc_Uong WHERE Ma_Nhat_Ky_Nuoc = ?')->execute([$id]);
    $summary = fg_recalc_daily_summary($pdo, $uid, (string)$row['d']);
    json_ok(['summary' => $summary, 'message' => 'Đã xóa dòng nhật ký nước uống.']);
}

if ($action === 'save_water_reminder' && $method === 'POST') {
    $start = trim((string)($body['startTime'] ?? '07:30'));
    $end = trim((string)($body['endTime'] ?? '21:30'));
    $interval = (int)($body['intervalMin'] ?? 90);
    $enabled = !empty($body['enabled']) ? 1 : 0;

    if (!preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end)) {
        json_error('Định dạng giờ không hợp lệ (HH:MM).', 422);
    }
    if ($start >= $end) {
        json_error('Giờ bắt đầu phải nhỏ hơn giờ kết thúc (BR06).', 422);
    }
    if ($interval <= 0 || $interval > 480) {
        json_error('Chu kỳ nhắc nhở phải từ 1 đến 480 phút.', 422);
    }

    $pdo->prepare(
        'INSERT INTO Cau_Hinh_Nhac_Nuoc (Ma_Nguoi_Dung, Gio_Bat_Dau, Gio_Ket_Thuc, Chu_Ky_Phut, Trang_Thai_Bat)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
          Gio_Bat_Dau = VALUES(Gio_Bat_Dau),
          Gio_Ket_Thuc = VALUES(Gio_Ket_Thuc),
          Chu_Ky_Phut = VALUES(Chu_Ky_Phut),
          Trang_Thai_Bat = VALUES(Trang_Thai_Bat)'
    )->execute([$uid, $start . ':00', $end . ':00', $interval, $enabled]);

    json_ok(['message' => 'Đã lưu cấu hình nhắc nhở uống nước!']);
}

// ---------------- WORKOUT SESSION CART (Giai đoạn 3 – Ghi trọn 1 buổi tập gồm nhiều bài) ----------------
if ($action === 'log_workout_session' && $method === 'POST') {
    $date = fg_valid_date($body['date'] ?? null);
    $sessionName = mb_substr(trim((string)($body['sessionName'] ?? 'Buổi tập hôm nay')), 0, 150);
    if ($sessionName === '') $sessionName = 'Buổi tập hôm nay';

    $items = $body['items'] ?? [];
    if (!is_array($items) || count($items) < 1 || count($items) > 25) {
        json_error('Buổi tập hôm nay cần chọn từ 1 đến 25 bài tập.', 422);
    }

    $bwRow = $pdo->query('SELECT Can_Nang_Kg FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = ' . $uid . ' ORDER BY Ngay_Cap_Nhat DESC, Ma_Ho_So DESC LIMIT 1')->fetch();
    $bodyWeight = $bwRow ? (float)$bwRow['Can_Nang_Kg'] : 68.0;

    $wIds = array_values(array_unique(array_map(static fn($x) => (int)($x['workoutId'] ?? 0), $items)));
    $wIds = array_filter($wIds, static fn($x) => $x > 0);
    if (!$wIds) json_error('Danh sách bài tập không hợp lệ.', 422);

    $ph = implode(',', array_fill(0, count($wIds), '?'));
    $wStmt = $pdo->prepare("SELECT Ma_Bai_Tap, Ten_Bai_Tap, Chi_So_METs, La_Bodyweight FROM Bai_Tap WHERE Ma_Bai_Tap IN ({$ph})");
    $wStmt->execute(array_values($wIds));
    $wMap = [];
    foreach ($wStmt->fetchAll() as $w) {
        $wMap[(int)$w['Ma_Bai_Tap']] = $w;
    }

    $preparedItems = [];
    $totDuration = 0.0;
    $totCalories = 0;

    foreach ($items as $idx => $it) {
        $wid = (int)($it['workoutId'] ?? 0);
        if (!isset($wMap[$wid])) {
            json_error('Bài tập #' . ($idx + 1) . ' không tồn tại trong thư viện.', 404);
        }
        $sets = (int)($it['sets'] ?? 0);
        $reps = (int)($it['reps'] ?? 0);
        $loadKg = (float)($it['weightKg'] ?? 0);
        $durationMin = (float)($it['durationMin'] ?? 0);
        $notes = mb_substr(trim((string)($it['notes'] ?? '')), 0, 240);

        if ($sets < 1 || $sets > 50 || $reps < 1 || $reps > 500 || $loadKg < 0 || $loadKg > 500 || $durationMin < 1 || $durationMin > 480) {
            json_error("Thông số của bài \"{$wMap[$wid]['Ten_Bai_Tap']}\" ngoài ngưỡng hợp lệ (Set 1–50, Rep 1–500, Tạ 0–500kg, Phút 1–480).", 422);
        }

        $calc = fg_calc_workout_calories(
            (float)$wMap[$wid]['Chi_So_METs'],
            $bodyWeight,
            $durationMin,
            $sets,
            $reps,
            $loadKg,
            (int)$wMap[$wid]['La_Bodyweight'] === 1
        );
        $totDuration += $durationMin;
        $totCalories += $calc['caloriesBurned'];
        $preparedItems[] = [
            'workoutId' => $wid,
            'name' => $wMap[$wid]['Ten_Bai_Tap'],
            'sets' => $sets,
            'reps' => $reps,
            'loadKg' => $loadKg,
            'durationMin' => $durationMin,
            'calc' => $calc,
            'notes' => $notes ?: null,
        ];
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            'INSERT INTO Nhat_Ky_Tap_Luyen
             (Ma_Nguoi_Dung, Ngay_Tap, Ten_Buoi_Tap, Tong_Thoi_Luong_Phut, Tong_Calo_Tieu_Hao, Ket_Thuc_Luc)
             VALUES (?, ?, ?, ?, ?, NOW())'
        )->execute([$uid, $date, $sessionName, round($totDuration), $totCalories]);
        $sessionId = (int)$pdo->lastInsertId();

        $ins = $pdo->prepare(
            'INSERT INTO Chi_Tiet_Tap_Luyen
             (Ma_Buoi_Tap, Ma_Bai_Tap, So_Set, So_Rep, Muc_Ta_Kg, Thoi_Luong_Phut, Total_Volume_Kg, He_So_Cuong_Do, Calo_Tieu_Hao, Ghi_Chu)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($preparedItems as $p) {
            $ins->execute([
                $sessionId, $p['workoutId'], $p['sets'], $p['reps'], $p['loadKg'], $p['durationMin'],
                $p['calc']['totalVolumeKg'], $p['calc']['intensityFactor'], $p['calc']['caloriesBurned'], $p['notes'],
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        json_error('Lỗi lưu buổi tập: ' . $e->getMessage(), 500);
    }

    $summary = fg_recalc_daily_summary($pdo, $uid, $date);
    $cnt = count($preparedItems);
    fg_log_activity($pdo, $user, 'tracking', 'log_workout', "Hoàn tất buổi tập \"{$sessionName}\" ({$cnt} bài · " . round($totDuration) . " phút · {$totCalories} kcal)");
    json_ok([
        'sessionId' => $sessionId,
        'exerciseCount' => $cnt,
        'totalDurationMin' => round($totDuration),
        'totalCaloriesBurned' => $totCalories,
        'summary' => $summary,
        'message' => "Đã lưu buổi tập \"{$sessionName}\" ({$cnt} bài · tiêu hao {$totCalories} kcal) vào Nhật ký hôm nay!",
    ], 201);
}

// ---------------- WORKOUT LOGS (Single exercise log fallback) ----------------
if ($action === 'log_workout' && $method === 'POST') {
    $date = fg_valid_date($body['date'] ?? null);
    $workoutId = (int)($body['workoutId'] ?? 0);
    $sets = (int)($body['sets'] ?? 0);
    $reps = (int)($body['reps'] ?? 0);
    $loadKg = (float)($body['weightKg'] ?? 0);
    $durationMin = (float)($body['durationMin'] ?? 0);
    $notes = mb_substr(trim((string)($body['notes'] ?? '')), 0, 240);

    if ($workoutId <= 0 || $sets < 1 || $sets > 50 || $reps < 1 || $reps > 500 || $loadKg < 0 || $loadKg > 500 || $durationMin < 1 || $durationMin > 480) {
        json_error('Thông số buổi tập ngoài ngưỡng hợp lệ (Set: 1–50, Rep: 1–500, Tạ: 0–500 kg, Thời lượng: 1–480 phút).', 422);
    }

    $wStmt = $pdo->prepare('SELECT Ma_Bai_Tap, Ten_Bai_Tap, Chi_So_METs, La_Bodyweight FROM Bai_Tap WHERE Ma_Bai_Tap = ? LIMIT 1');
    $wStmt->execute([$workoutId]);
    $workout = $wStmt->fetch();
    if (!$workout) json_error('Không tìm thấy bài tập.', 404);

    $bwRow = $pdo->query('SELECT Can_Nang_Kg FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = ' . $uid . ' ORDER BY Ngay_Cap_Nhat DESC, Ma_Ho_So DESC LIMIT 1')->fetch();
    $bodyWeight = $bwRow ? (float)$bwRow['Can_Nang_Kg'] : 68.0;

    $calc = fg_calc_workout_calories(
        (float)$workout['Chi_So_METs'],
        $bodyWeight,
        $durationMin,
        $sets,
        $reps,
        $loadKg,
        (int)$workout['La_Bodyweight'] === 1
    );

    // Ensure session header for date
    $pdo->prepare(
        'INSERT INTO Nhat_Ky_Tap_Luyen (Ma_Nguoi_Dung, Ngay_Tap, Tong_Thoi_Luong_Phut, Tong_Calo_Tieu_Hao)
         VALUES (?, ?, 0, 0)
         ON DUPLICATE KEY UPDATE Ma_Buoi_Tap = LAST_INSERT_ID(Ma_Buoi_Tap)'
    )->execute([$uid, $date]);
    $sessionId = (int)$pdo->lastInsertId();

    $ins = $pdo->prepare(
        'INSERT INTO Chi_Tiet_Tap_Luyen
         (Ma_Buoi_Tap, Ma_Bai_Tap, So_Set, So_Rep, Muc_Ta_Kg, Thoi_Luong_Phut, Total_Volume_Kg, He_So_Cuong_Do, Calo_Tieu_Hao, Ghi_Chu)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $ins->execute([
        $sessionId, $workoutId, $sets, $reps, $loadKg, $durationMin,
        $calc['totalVolumeKg'], $calc['intensityFactor'], $calc['caloriesBurned'], $notes ?: null,
    ]);
    $detailId = (int)$pdo->lastInsertId();

    $summary = fg_recalc_daily_summary($pdo, $uid, $date);
    $loadTxt = $loadKg > 0 ? ", {$loadKg}kg" : ' (Bodyweight)';
    fg_log_activity($pdo, $user, 'tracking', 'log_workout', "Ghi nhận tập luyện: {$workout['Ten_Bai_Tap']} ({$sets}×{$reps}{$loadTxt} · {$calc['caloriesBurned']} kcal)");
    json_ok([
        'id' => $detailId,
        'calc' => $calc,
        'summary' => $summary,
        'message' => "Đã ghi nhận {$workout['Ten_Bai_Tap']} – tiêu hao {$calc['caloriesBurned']} kcal vào Nhật ký!",
    ], 201);
}

if ($action === 'update_workout' && $method === 'PUT') {
    $id = (int)($body['id'] ?? ($_GET['id'] ?? 0));
    $chk = $pdo->prepare(
        'SELECT ct.Ma_CT_Tap, nk.Ngay_Tap, nk.Ma_Nguoi_Dung, bt.Chi_So_METs, bt.La_Bodyweight
         FROM Chi_Tiet_Tap_Luyen ct
         JOIN Nhat_Ky_Tap_Luyen nk ON nk.Ma_Buoi_Tap = ct.Ma_Buoi_Tap
         JOIN Bai_Tap bt ON bt.Ma_Bai_Tap = ct.Ma_Bai_Tap
         WHERE ct.Ma_CT_Tap = ? LIMIT 1'
    );
    $chk->execute([$id]);
    $row = $chk->fetch();
    if (!$row || (int)$row['Ma_Nguoi_Dung'] !== $uid) json_error('Không tìm thấy bản ghi bài tập.', 404);

    $sets = (int)($body['sets'] ?? 0);
    $reps = (int)($body['reps'] ?? 0);
    $loadKg = (float)($body['weightKg'] ?? 0);
    $durationMin = (float)($body['durationMin'] ?? 0);
    $notes = mb_substr(trim((string)($body['notes'] ?? '')), 0, 240);

    if ($sets < 1 || $sets > 50 || $reps < 1 || $reps > 500 || $loadKg < 0 || $loadKg > 500 || $durationMin < 1 || $durationMin > 480) {
        json_error('Thông số buổi tập ngoài ngưỡng hợp lệ (Set: 1–50, Rep: 1–500, Tạ: 0–500 kg, Thời lượng: 1–480 phút).', 422);
    }

    $bwRow = $pdo->query('SELECT Can_Nang_Kg FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = ' . $uid . ' ORDER BY Ngay_Cap_Nhat DESC, Ma_Ho_So DESC LIMIT 1')->fetch();
    $bodyWeight = $bwRow ? (float)$bwRow['Can_Nang_Kg'] : 68.0;

    $calc = fg_calc_workout_calories((float)$row['Chi_So_METs'], $bodyWeight, $durationMin, $sets, $reps, $loadKg, (int)$row['La_Bodyweight'] === 1);

    $pdo->prepare(
        'UPDATE Chi_Tiet_Tap_Luyen
         SET So_Set = ?, So_Rep = ?, Muc_Ta_Kg = ?, Thoi_Luong_Phut = ?,
             Total_Volume_Kg = ?, He_So_Cuong_Do = ?, Calo_Tieu_Hao = ?, Ghi_Chu = ?
         WHERE Ma_CT_Tap = ?'
    )->execute([$sets, $reps, $loadKg, $durationMin, $calc['totalVolumeKg'], $calc['intensityFactor'], $calc['caloriesBurned'], $notes ?: null, $id]);

    $summary = fg_recalc_daily_summary($pdo, $uid, (string)$row['Ngay_Tap']);
    fg_log_activity($pdo, $user, 'tracking', 'update_workout', "Cập nhật buổi tập ({$sets}×{$reps} · {$calc['caloriesBurned']} kcal)");
    json_ok(['calc' => $calc, 'summary' => $summary, 'message' => 'Đã cập nhật buổi tập và tính lại Calo tiêu hao!']);
}

if ($action === 'delete_workout' && $method === 'DELETE') {
    $id = (int)($_GET['id'] ?? ($body['id'] ?? 0));
    $chk = $pdo->prepare(
        'SELECT ct.Ma_CT_Tap, ct.Ma_Buoi_Tap, nk.Ngay_Tap, nk.Ma_Nguoi_Dung
         FROM Chi_Tiet_Tap_Luyen ct
         JOIN Nhat_Ky_Tap_Luyen nk ON nk.Ma_Buoi_Tap = ct.Ma_Buoi_Tap
         WHERE ct.Ma_CT_Tap = ? LIMIT 1'
    );
    $chk->execute([$id]);
    $row = $chk->fetch();
    if (!$row || (int)$row['Ma_Nguoi_Dung'] !== $uid) json_error('Không tìm thấy bản ghi tập luyện.', 404);

    $pdo->prepare('DELETE FROM Chi_Tiet_Tap_Luyen WHERE Ma_CT_Tap = ?')->execute([$id]);
    // Clean up empty parent session so deleted workouts NEVER leave ghost streak/achievement days!
    $remWk = $pdo->prepare('SELECT COUNT(*) FROM Chi_Tiet_Tap_Luyen WHERE Ma_Buoi_Tap = ?');
    $remWk->execute([(int)$row['Ma_Buoi_Tap']]);
    if ((int)$remWk->fetchColumn() === 0) {
        $pdo->prepare('DELETE FROM Nhat_Ky_Tap_Luyen WHERE Ma_Buoi_Tap = ?')->execute([(int)$row['Ma_Buoi_Tap']]);
    }
    $summary = fg_recalc_daily_summary($pdo, $uid, (string)$row['Ngay_Tap']);
    fg_log_activity($pdo, $user, 'tracking', 'delete_workout', 'Xóa 1 buổi tập khỏi nhật ký ngày ' . date('d/m/Y', strtotime((string)$row['Ngay_Tap'])));
    json_ok(['summary' => $summary, 'message' => 'Đã xóa buổi tập khỏi nhật ký hôm nay.']);
}

// ---------------- CUTOFF TIME & CLOSE DAY SUMMARY ----------------
if ($action === 'update_cutoff' && $method === 'POST') {
    $cutoff = trim((string)($body['cutoffTime'] ?? '22:00'));
    if (!preg_match('/^\d{2}:\d{2}$/', $cutoff)) {
        json_error('Khung giờ chốt ngày không hợp lệ (HH:MM).', 422);
    }
    $pdo->prepare('UPDATE Nguoi_Dung SET Gio_Chot_Ngay = ? WHERE Ma_Nguoi_Dung = ?')->execute([$cutoff . ':00', $uid]);
    $date = fg_valid_date($body['date'] ?? null);
    fg_recalc_daily_summary($pdo, $uid, $date);
    json_ok(['cutoffTime' => $cutoff, 'message' => "Đã cập nhật khung giờ chốt ngày mặc định: {$cutoff}."]);
}

if ($action === 'close_day' && $method === 'POST') {
    $date = fg_valid_date($body['date'] ?? null);
    $summary = fg_recalc_daily_summary($pdo, $uid, $date);

    $goal = $pdo->query(
        'SELECT Loai_Muc_Tieu AS goalType, Calo_Muc_Tieu AS targetCalories
         FROM Muc_Tieu_The_Hinh WHERE Ma_Nguoi_Dung = ' . $uid . ' AND Trang_Thai = 1 ORDER BY Ma_Muc_Tieu DESC LIMIT 1'
    )->fetch();
    $bio = $pdo->query(
        'SELECT Nuoc_Muc_Tieu_Ml AS water FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = ' . $uid . ' ORDER BY Ngay_Cap_Nhat DESC LIMIT 1'
    )->fetch();

    $goalType = $goal['goalType'] ?? 'DuyTri';
    $targetKcal = $goal ? (float)$goal['targetCalories'] : $summary['tdeeBase'];
    $targetWater = $bio ? (int)$bio['water'] : 2000;
    $in = $summary['totalCaloriesIn'];
    $out = $summary['totalCaloriesOut'];
    $net = $summary['netBalance'];
    $diffTarget = round($in - $targetKcal);

    $parts = [];
    if ($goalType === 'GiamCan') {
        if ($net < 0 && abs($diffTarget) <= 200) {
            $parts[] = "Xuất sắc! Bạn đạt thâm hụt " . abs(round($net)) . " kcal, rất sát mục tiêu giảm mỡ (" . round($targetKcal) . " kcal).";
        } elseif ($net < -850) {
            $parts[] = "Cảnh báo: Thâm hụt hôm nay khá sâu (" . abs(round($net)) . " kcal), nhớ nạp đủ đạm và không nhịn ăn quá mức.";
        } elseif ($net >= 0) {
            $parts[] = "Vượt mức mục tiêu giảm mỡ: Hôm nay dư +" . round($net) . " kcal (vượt hạn mức " . max(0, $diffTarget) . " kcal).";
        } else {
            $parts[] = "Tốt! Bạn giữ được mức thâm hụt " . abs(round($net)) . " kcal so với tổng tiêu hao ({$out} kcal).";
        }
    } elseif ($goalType === 'TangCo') {
        if ($net >= 150 && $net <= 550) {
            $parts[] = "Đạt chuẩn Tăng cơ nạc! Thặng dư +" . round($net) . " kcal giúp xây cơ tối ưu, hạn chế tích mỡ.";
        } elseif ($net > 550) {
            $parts[] = "Hơi vượt mức tăng cơ: Thặng dư +" . round($net) . " kcal (cao hơn khuyến nghị 300–500 kcal).";
        } else {
            $parts[] = "Chưa đủ năng lượng tăng cơ: Chênh lệch " . round($net) . " kcal (thiếu khoảng " . abs(min(0, $diffTarget)) . " kcal so với mục tiêu).";
        }
    } else {
        if (abs($net) <= 200) {
            $parts[] = "Cân bằng tuyệt vời! Calo nạp ({$in} kcal) gần như khớp hoàn hảo với tổng tiêu hao ({$out} kcal).";
        } elseif ($net > 200) {
            $parts[] = "Vượt nhẹ mức duy trì: Dư +" . round($net) . " kcal hôm nay.";
        } else {
            $parts[] = "Thiếu hụt nhẹ " . abs(round($net)) . " kcal so với mức duy trì cân nặng.";
        }
    }

    $waterPct = $targetWater > 0 ? round(($summary['waterMl'] / $targetWater) * 100) : 100;
    $parts[] = $waterPct >= 90
        ? "Lượng nước đạt {$waterPct}% chỉ tiêu ({$summary['waterMl']}/{$targetWater} ml)."
        : "Cần uống thêm nước: mới đạt {$waterPct}% ({$summary['waterMl']}/{$targetWater} ml).";

    if ($summary['workoutCaloriesBurned'] > 0) {
        $parts[] = "Tập luyện đốt thêm {$summary['workoutCaloriesBurned']} kcal.";
    }

    $feedback = implode(' ', $parts);

    $pdo->prepare(
        'UPDATE Thong_Ke_Tien_Do
         SET Da_Chot_Ngay = 1, Thoi_Diem_Chot = NOW(), Nhan_Xet_Ngay = ?
         WHERE Ma_Nguoi_Dung = ? AND Ngay_Ghi_Nhan = ?'
    )->execute([$feedback, $uid, $date]);

    $dateVN = date('d/m/Y', strtotime($date));
    fg_log_activity($pdo, $user, 'tracking', 'close_day', "Chốt tổng kết ngày {$dateVN} (Nạp " . round($in) . " / Đốt " . round($out) . " kcal)");
    json_ok([
        'feedback' => $feedback,
        'summary' => $summary,
        'message' => "Đã chốt và lưu tổng kết ngày {$dateVN} vào lịch sử!",
    ]);
}

json_error('Hành động Tracking không hợp lệ.', 400);
