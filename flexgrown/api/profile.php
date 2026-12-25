<?php
/**
 * FlexGrown – Profile, Biometrics & Fitness Goal API (FR02, FR03, FR04, BR01–BR03)
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';
fg_verify_csrf_origin();
$pdo = fg_db();
$user = fg_require_auth($pdo);
$uid = $user['id'];

if ($method === 'GET') {
    $bStmt = $pdo->prepare(
        'SELECT Ma_Ho_So AS id, Tuoi AS age, Chieu_Cao_Cm AS height, Can_Nang_Kg AS weight,
                Muc_Do_Van_Dong AS activityLevel, He_So_Van_Dong AS palFactor,
                BMI AS bmi, Phan_Loai_BMI AS bmiLabel, BMR AS bmr, TDEE AS tdee,
                Nuoc_Muc_Tieu_Ml AS water, Ngay_Cap_Nhat AS updatedAt
         FROM Ho_So_Sinh_Trac_Hoc
         WHERE Ma_Nguoi_Dung = ?
         ORDER BY Ngay_Cap_Nhat DESC, Ma_Ho_So DESC LIMIT 1'
    );
    $bStmt->execute([$uid]);
    $bio = $bStmt->fetch() ?: null;
    if ($bio) {
        $bio['gender'] = $user['gender'] === 'Nữ' ? 'female' : 'male';
    }

    // Return the 60 MOST RECENT records sorted chronologically (fixes ASC LIMIT 60 dropping newer weights!)
    $hStmt = $pdo->prepare(
        'SELECT date, weight, bmi, tdee FROM (
             SELECT Ma_Ho_So, Ngay_Cap_Nhat, DATE(Ngay_Cap_Nhat) AS date, Can_Nang_Kg AS weight, BMI AS bmi, TDEE AS tdee
             FROM Ho_So_Sinh_Trac_Hoc
             WHERE Ma_Nguoi_Dung = ?
             ORDER BY Ngay_Cap_Nhat DESC, Ma_Ho_So DESC
             LIMIT 60
         ) latest
         ORDER BY latest.Ngay_Cap_Nhat ASC, latest.Ma_Ho_So ASC'
    );
    $hStmt->execute([$uid]);
    $history = $hStmt->fetchAll();

    $gStmt = $pdo->prepare(
        'SELECT Ma_Muc_Tieu AS id, Loai_Muc_Tieu AS goalType, Can_Nang_Muc_Tieu AS targetWeight,
                Toc_Do_Kg_Tuan AS rateKgPerWeek, Calo_Muc_Tieu AS targetCalories,
                Ty_Le_Protein AS proteinPct, Ty_Le_Carb AS carbPct, Ty_Le_Fat AS fatPct,
                Ngay_Bat_Dau AS startDate
         FROM Muc_Tieu_The_Hinh
         WHERE Ma_Nguoi_Dung = ? AND Trang_Thai = 1
         ORDER BY Ma_Muc_Tieu DESC LIMIT 1'
    );
    $gStmt->execute([$uid]);
    $goal = $gStmt->fetch() ?: null;

    json_ok([
        'user' => $user,
        'bio' => $bio,
        'goal' => $goal,
        'weightHistory' => $history,
    ]);
}

if ($method === 'POST' && $action === 'save_bio') {
    $body = read_json_body();
    $gender = (string)($body['gender'] ?? 'male');
    $age = (int)($body['age'] ?? 0);
    $height = (float)($body['height'] ?? 0);
    $weight = (float)($body['weight'] ?? 0);
    $activityLevel = (string)($body['activityLevel'] ?? 'moderate');

    $errors = [];
    if (!in_array($gender, ['male', 'female', 'Nam', 'Nữ'], true)) $errors[] = 'Giới tính không hợp lệ.';
    if ($age < 10 || $age > 120) $errors[] = 'Tuổi phải từ 10 đến 120.';
    if ($height <= 0 || $height > 250) $errors[] = 'Chiều cao phải từ 1 đến 250 cm.';
    if ($weight <= 0 || $weight > 350) $errors[] = 'Cân nặng phải từ 0.1 đến 350 kg.';
    if (!in_array($activityLevel, ['sedentary', 'light', 'moderate', 'active', 'very_active'], true)) {
        $errors[] = 'Mức độ vận động không hợp lệ.';
    }
    if ($errors) json_error($errors[0], 422, ['errors' => $errors]);

    $dbGender = ($gender === 'female' || $gender === 'Nữ') ? 'Nữ' : 'Nam';
    $bmrFormula = in_array((string)($body['bmrFormula'] ?? 'mifflin'), ['mifflin', 'harris', 'katch'], true)
        ? (string)$body['bmrFormula'] : 'mifflin';
    $bodyFatPct = isset($body['bodyFatPct']) && $body['bodyFatPct'] !== '' ? (float)$body['bodyFatPct'] : null;

    $calc = fg_calc_biometrics($dbGender, $age, $height, $weight, $activityLevel);
    if ($bmrFormula === 'harris') {
        $isMale = ($dbGender === 'Nam');
        $calc['bmr'] = round($isMale
            ? (88.362 + 13.397 * $weight + 4.799 * $height - 5.677 * $age)
            : (447.593 + 9.247 * $weight + 3.098 * $height - 4.330 * $age));
        $calc['tdee'] = round($calc['bmr'] * $calc['palFactor']);
    } elseif ($bmrFormula === 'katch' && $bodyFatPct !== null && $bodyFatPct >= 3 && $bodyFatPct <= 60) {
        $calc['bmr'] = round(370 + 21.6 * ($weight * (1 - $bodyFatPct / 100.0)));
        $calc['tdee'] = round($calc['bmr'] * $calc['palFactor']);
    }

    $pdo->prepare('UPDATE Nguoi_Dung SET Gioi_Tinh = ? WHERE Ma_Nguoi_Dung = ?')->execute([$dbGender, $uid]);

    // Avoid polluting weightHistory with duplicate identical rows saved on the exact same day
    $todayExisting = $pdo->prepare(
        'SELECT Ma_Ho_So FROM Ho_So_Sinh_Trac_Hoc
         WHERE Ma_Nguoi_Dung = ? AND DATE(Ngay_Cap_Nhat) = CURDATE()
         ORDER BY Ma_Ho_So DESC LIMIT 1'
    );
    $todayExisting->execute([$uid]);
    $existingId = (int)($todayExisting->fetchColumn() ?: 0);

    if ($existingId > 0) {
        $pdo->prepare(
            'UPDATE Ho_So_Sinh_Trac_Hoc
             SET Ngay_Cap_Nhat = NOW(), Tuoi = ?, Chieu_Cao_Cm = ?, Can_Nang_Kg = ?,
                 Muc_Do_Van_Dong = ?, He_So_Van_Dong = ?, BMI = ?, Phan_Loai_BMI = ?,
                 BMR = ?, TDEE = ?, Nuoc_Muc_Tieu_Ml = ?
             WHERE Ma_Ho_So = ?'
        )->execute([
            $age, $height, $weight, $activityLevel,
            $calc['palFactor'], $calc['bmi'], $calc['bmiLabel'],
            $calc['bmr'], $calc['tdee'], $calc['waterMl'], $existingId,
        ]);
    } else {
        $ins = $pdo->prepare(
            'INSERT INTO Ho_So_Sinh_Trac_Hoc
             (Ma_Nguoi_Dung, Tuoi, Chieu_Cao_Cm, Can_Nang_Kg, Muc_Do_Van_Dong, He_So_Van_Dong, BMI, Phan_Loai_BMI, BMR, TDEE, Nuoc_Muc_Tieu_Ml)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $uid, $age, $height, $weight, $activityLevel,
            $calc['palFactor'], $calc['bmi'], $calc['bmiLabel'],
            $calc['bmr'], $calc['tdee'], $calc['waterMl'],
        ]);
    }

    // Keep today's daily tracking summary synced
    fg_recalc_daily_summary($pdo, $uid, date('Y-m-d'));
    fg_log_activity($pdo, $user, 'profile', 'save_bio', "Cập nhật sinh trắc học ({$weight} kg · {$height} cm · BMI {$calc['bmi']} · TDEE " . round($calc['tdee']) . " kcal)");

    json_ok([
        'bio' => [
            'gender' => $dbGender === 'Nữ' ? 'female' : 'male',
            'age' => $age,
            'height' => $height,
            'weight' => $weight,
            'activityLevel' => $activityLevel,
            'palFactor' => $calc['palFactor'],
            'bmi' => $calc['bmi'],
            'bmiLabel' => $calc['bmiLabel'],
            'bmr' => $calc['bmr'],
            'tdee' => $calc['tdee'],
            'water' => $calc['waterMl'],
            'updatedAt' => date('Y-m-d H:i:s'),
        ],
        'message' => 'Đã lưu hồ sơ sinh trắc học và cập nhật chỉ số BMI/BMR/TDEE thành công!',
    ]);
}

if ($method === 'POST' && $action === 'save_goal') {
    $body = read_json_body();
    $goalType = (string)($body['goalType'] ?? 'DuyTri');
    $targetWeight = (float)($body['targetWeight'] ?? 0);
    $rate = (float)($body['rateKgPerWeek'] ?? 0.5);
    $proteinPct = round((float)($body['proteinPct'] ?? 30), 1);
    $carbPct = round((float)($body['carbPct'] ?? 45), 1);
    $fatPct = round((float)($body['fatPct'] ?? 25), 1);

    if (!in_array($goalType, ['GiamCan', 'DuyTri', 'TangCo'], true)) {
        json_error('Loại mục tiêu không hợp lệ.', 422);
    }
    if ($targetWeight <= 0 || $targetWeight > 350) {
        json_error('Cân nặng mục tiêu phải lớn hơn 0 kg.', 422);
    }
    if (abs(($proteinPct + $carbPct + $fatPct) - 100.0) > 0.2) {
        json_error('Tổng tỷ lệ Protein + Carb + Fat phải đúng bằng 100%.', 422);
    }

    $bStmt = $pdo->prepare('SELECT BMR, TDEE, Can_Nang_Kg FROM Ho_So_Sinh_Trac_Hoc WHERE Ma_Nguoi_Dung = ? ORDER BY Ngay_Cap_Nhat DESC, Ma_Ho_So DESC LIMIT 1');
    $bStmt->execute([$uid]);
    $bio = $bStmt->fetch();
    if (!$bio) {
        json_error('Vui lòng lưu thông tin sinh trắc học trước khi thiết lập mục tiêu.', 422);
    }

    $bmr = (float)$bio['BMR'];
    $tdee = (float)$bio['TDEE'];
    $curWeight = (float)$bio['Can_Nang_Kg'];

    // Cross-field goal sanity validation
    if ($goalType === 'GiamCan' && $targetWeight >= $curWeight) {
        json_error("Bạn đang chọn mục tiêu Giảm mỡ nên cân nặng mong muốn phải nhỏ hơn cân nặng hiện tại ({$curWeight} kg).", 422);
    }
    if ($goalType === 'TangCo' && $targetWeight < $curWeight) {
        json_error("Bạn đang chọn mục tiêu Tăng cơ nên cân nặng mong muốn phải lớn hơn hoặc bằng cân nặng hiện tại ({$curWeight} kg).", 422);
    }

    $rate = max(0.0, min(1.0, $rate));
    $deltaDaily = round(($rate * 7700.0) / 7.0); // 1 kg ~ 7700 kcal

    $warning = null;
    if ($goalType === 'GiamCan') {
        $targetCalories = max(1100, round($tdee - min(750, max(200, $deltaDaily))));
        if ($targetCalories < $bmr) {
            $warning = 'Mức Calo giảm cân thấp hơn BMR tối thiểu (' . round($bmr) . ' kcal). Hệ thống đã tự điều chỉnh về ngưỡng an toàn tối thiểu bằng BMR.';
            $targetCalories = round($bmr);
        }
    } elseif ($goalType === 'TangCo') {
        $targetCalories = round($tdee + min(550, max(150, $deltaDaily)));
    } else {
        $targetCalories = round($tdee);
        $rate = 0.0;
    }

    $pdo->prepare('UPDATE Muc_Tieu_The_Hinh SET Trang_Thai = 0 WHERE Ma_Nguoi_Dung = ?')->execute([$uid]);
    $ins = $pdo->prepare(
        'INSERT INTO Muc_Tieu_The_Hinh
         (Ma_Nguoi_Dung, Loai_Muc_Tieu, Can_Nang_Muc_Tieu, Toc_Do_Kg_Tuan, Calo_Muc_Tieu, Ty_Le_Protein, Ty_Le_Carb, Ty_Le_Fat, Ngay_Bat_Dau, Trang_Thai)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), 1)'
    );
    $ins->execute([$uid, $goalType, $targetWeight, $rate, $targetCalories, $proteinPct, $carbPct, $fatPct]);
    $gLbl = $goalType === 'GiamCan' ? 'Giảm mỡ' : ($goalType === 'TangCo' ? 'Tăng cơ' : 'Duy trì');
    fg_log_activity($pdo, $user, 'profile', 'save_goal', "Thiết lập mục tiêu {$gLbl}: đích {$targetWeight} kg ({$targetCalories} kcal/ngày)");

    json_ok([
        'goal' => [
            'id' => (int)$pdo->lastInsertId(),
            'goalType' => $goalType,
            'targetWeight' => $targetWeight,
            'rateKgPerWeek' => $rate,
            'targetCalories' => $targetCalories,
            'proteinPct' => $proteinPct,
            'carbPct' => $carbPct,
            'fatPct' => $fatPct,
            'proteinGram' => round(($targetCalories * ($proteinPct / 100)) / 4),
            'carbGram' => round(($targetCalories * ($carbPct / 100)) / 4),
            'fatGram' => round(($targetCalories * ($fatPct / 100)) / 9),
        ],
        'warning' => $warning,
        'message' => 'Đã lưu mục tiêu thể hình & phân bổ Macro thành công!',
    ]);
}

json_error('Yêu cầu không hợp lệ.', 400);
