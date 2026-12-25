<?php
/**
 * FlexGrown – Coach Public Visual Profile & Portfolio Gallery API
 * - GET    /coach_profile.php                         : Danh sách đội ngũ Coach kèm 4 ảnh preview & Thanh Uy Tín
 * - GET    /coach_profile.php?coachId=2               : Hồ sơ năng lực chi tiết của Coach (Physique 1 tuần gần đây, Chứng chỉ, Hành trình tập, Kèm 1-1)
 * - POST   /coach_profile.php?action=save_profile_info: Coach cập nhật Số năm kinh nghiệm, Chuyên môn, Gói Coaching, Link MXH, Giới thiệu
 * - POST   /coach_profile.php?action=upload_media     : Coach tải lên ảnh năng lực thực tế theo 4 danh mục chuẩn
 * - DELETE /coach_profile.php?action=delete_media&id= : Coach/Admin xóa ảnh năng lực khỏi hồ sơ
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = trim((string)($_GET['action'] ?? 'view'));
fg_verify_csrf_origin();
$pdo = fg_db();
fg_ensure_account_schema($pdo);
$me = fg_require_auth($pdo);
$uid = $me['id'];

const FG_COACH_MEDIA_CATEGORIES = [
    'physique_recent'  => 'Physique 1 tuần gần đây',
    'certificate'      => 'Chứng chỉ & Bằng cấp',
    'training_journey' => 'Hành trình tập luyện',
    'coaching_1on1'    => 'Đang kèm tập 1-1 cùng học viên',
];

function fg_save_coach_media_image(string $dataUrl, int $coachId, string $cat): string {
    if (!preg_match('/^data:image\/(?:jpeg|jpg|png|webp);base64,(.+)$/is', $dataUrl, $m)) {
        json_error('Vui lòng chọn tệp ảnh hợp lệ (JPG, PNG hoặc WebP).', 422);
    }
    $raw = base64_decode(preg_replace('/\s+/', '', $m[1]), true);
    if ($raw === false || strlen($raw) === 0 || strlen($raw) > 8 * 1024 * 1024) {
        json_error('Ảnh không hợp lệ hoặc vượt quá 8MB.', 422);
    }
    $dir = FG_ROOT . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'coach_media';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);

    $fname = 'coach_' . $coachId . '_' . $cat . '_' . time() . '_' . substr(bin2hex(random_bytes(2)), 0, 4) . '.jpg';
    $dest = $dir . DIRECTORY_SEPARATOR . $fname;

    if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
        $src = @imagecreatefromstring($raw);
        if (!$src) json_error('Không đọc được nội dung tệp ảnh. Hãy thử ảnh khác.', 422);
        $sw = imagesx($src);
        $sh = imagesy($src);
        $maxDim = 1280;
        if ($sw > $maxDim || $sh > $maxDim) {
            $sc = $maxDim / max($sw, $sh);
            $nw = max(1, (int)round($sw * $sc));
            $nh = max(1, (int)round($sh * $sc));
        } else {
            $nw = $sw;
            $nh = $sh;
        }
        $dst = imagecreatetruecolor($nw, $nh);
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $nw, $nh, $white);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $sw, $sh);
        imagedestroy($src);
        $ok = @imagejpeg($dst, $dest, 86);
        imagedestroy($dst);
        if (!$ok) json_error('Không lưu được tệp ảnh lên máy chủ.', 500);
    } else {
        if (@file_put_contents($dest, $raw) === false) {
            json_error('Không lưu được tệp ảnh lên máy chủ.', 500);
        }
    }
    return '../assets/uploads/coach_media/' . $fname;
}

// ==================== GET: COACH DIRECTORY OR SINGLE COACH FULL VISUAL PROFILE ====================
if ($method === 'GET') {
    $coachId = (int)($_GET['coachId'] ?? 0);

    if ($coachId > 0) {
        $st = $pdo->prepare(
            'SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name, u.Email AS email, u.Gioi_Tinh AS gender,
                    u.Avatar_Url AS avatarUrl, u.Tieu_Su AS bioText, u.Chuyen_Mon AS specialty,
                    u.So_Nam_Kinh_Nghiem AS experienceYears, u.Mo_Ta_Goi_Coach AS coachingPackage,
                    u.Link_MXH AS socialLink, u.Danh_Hieu AS title,
                    u.Diem_Uy_Tin AS reputationScore, u.Khoa_Nhan_Hoc_Vien AS acceptingStudentsLocked,
                    r.Ten_Vai_Tro AS role, DATE_FORMAT(u.Ngay_Tao, "%Y-%m-%d") AS joinedAt
             FROM Nguoi_Dung u
             JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
             WHERE u.Ma_Nguoi_Dung = ? AND u.Trang_Thai = 1 AND r.Ten_Vai_Tro IN ("coach","admin")
             LIMIT 1'
        );
        $st->execute([$coachId]);
        $c = $st->fetch();
        if (!$c) json_error('Không tìm thấy hồ sơ Coach/PT này.', 404);

        $c['id'] = (int)$c['id'];
        $c['experienceYears'] = (int)($c['experienceYears'] ?? 2);
        $c['reputationScore'] = (int)($c['reputationScore'] ?? 90);
        $c['acceptingStudentsLocked'] = ((int)($c['acceptingStudentsLocked'] ?? 0) === 1 || $c['reputationScore'] < 70);
        $c['canEdit'] = ($me['role'] === 'admin' || $uid === $c['id']);

        $mStmt = $pdo->prepare(
            'SELECT id, coach_id AS coachId, category, title, caption, image_url AS imageUrl,
                    captured_date AS capturedDate, DATE_FORMAT(created_at, "%Y-%m-%d %H:%i") AS createdAt
             FROM coach_profile_media
             WHERE coach_id = ?
             ORDER BY FIELD(category, "physique_recent", "certificate", "training_journey", "coaching_1on1"),
                      COALESCE(captured_date, DATE(created_at)) DESC, id DESC'
        );
        $mStmt->execute([$coachId]);
        $media = $mStmt->fetchAll();
        foreach ($media as &$item) {
            $item['id'] = (int)$item['id'];
            $item['coachId'] = (int)$item['coachId'];
            $item['categoryLabel'] = FG_COACH_MEDIA_CATEGORIES[$item['category']] ?? $item['category'];
            $item['isRecentWeek'] = ($item['category'] === 'physique_recent' && !empty($item['capturedDate']) && strtotime((string)$item['capturedDate']) >= strtotime('-7 days'));
        }
        unset($item);

        // Quick counts: active students, meal plans, workout plans
        $studentsCount = (int)$pdo->query('SELECT COUNT(*) FROM Nguoi_Dung WHERE Ma_Coach_Phu_Trach = ' . $coachId . ' AND Trang_Thai = 1')->fetchColumn();
        $mealPlansCount = (int)$pdo->query('SELECT COUNT(*) FROM Thuc_Don_Goi_Y WHERE Ma_Coach = ' . $coachId . ' AND Trang_Thai = 1')->fetchColumn();
        $wkPlansCount = (int)$pdo->query('SELECT COUNT(*) FROM coach_workout_plans WHERE coach_id = ' . $coachId . ' AND is_active = 1')->fetchColumn();

        $catCounts = [
            'physique_recent'  => 0,
            'certificate'      => 0,
            'training_journey' => 0,
            'coaching_1on1'    => 0,
        ];
        foreach ($media as $m) {
            if (isset($catCounts[$m['category']])) $catCounts[$m['category']]++;
        }

        json_ok([
            'coach' => $c,
            'stats' => [
                'students' => $studentsCount,
                'mealPlans' => $mealPlansCount,
                'workoutPlans' => $wkPlansCount,
                'totalPhotos' => count($media),
                'categoryCounts' => $catCounts,
            ],
            'media' => $media,
        ]);
    }

    // List ALL active approved Coaches (hide Reputation < 70 from public User discovery, keep visible for Coach/Admin)
    $onlyPublic = ($me['role'] === 'user');
    $whereLock = $onlyPublic ? ' AND u.Diem_Uy_Tin >= 70 AND u.Khoa_Nhan_Hoc_Vien = 0' : '';
    $coaches = $pdo->query(
        'SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name, u.Gioi_Tinh AS gender,
                u.Avatar_Url AS avatarUrl, u.Tieu_Su AS bioText, u.Chuyen_Mon AS specialty,
                u.So_Nam_Kinh_Nghiem AS experienceYears, u.Mo_Ta_Goi_Coach AS coachingPackage,
                u.Link_MXH AS socialLink, u.Diem_Uy_Tin AS reputationScore,
                u.Khoa_Nhan_Hoc_Vien AS acceptingStudentsLocked,
                (SELECT COUNT(*) FROM Nguoi_Dung st WHERE st.Ma_Coach_Phu_Trach = u.Ma_Nguoi_Dung AND st.Trang_Thai = 1) AS studentsCount
         FROM Nguoi_Dung u
         JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
         WHERE r.Ten_Vai_Tro = "coach" AND u.Trang_Thai = 1' . $whereLock . '
         ORDER BY u.Diem_Uy_Tin DESC, u.Ma_Nguoi_Dung ASC'
    )->fetchAll();

    $allMedia = $pdo->query(
        'SELECT id, coach_id AS coachId, category, title, image_url AS imageUrl, captured_date AS capturedDate
         FROM coach_profile_media
         ORDER BY FIELD(category, "physique_recent", "certificate", "training_journey", "coaching_1on1"),
                  COALESCE(captured_date, DATE(created_at)) DESC, id DESC'
    )->fetchAll();
    $mediaByCoach = [];
    foreach ($allMedia as $m) {
        $mediaByCoach[(int)$m['coachId']][] = $m;
    }

    foreach ($coaches as &$c) {
        $cidRow = (int)$c['id'];
        $c['id'] = $cidRow;
        $c['experienceYears'] = (int)($c['experienceYears'] ?? 2);
        $c['reputationScore'] = (int)($c['reputationScore'] ?? 90);
        $c['studentsCount'] = (int)($c['studentsCount'] ?? 0);
        $c['acceptingStudentsLocked'] = ((int)($c['acceptingStudentsLocked'] ?? 0) === 1 || $c['reputationScore'] < 70);
        $cMedia = $mediaByCoach[$cidRow] ?? [];
        $c['totalPhotos'] = count($cMedia);
        $c['previewPhotos'] = array_slice($cMedia, 0, 4);
    }
    unset($c);

    json_ok(['coaches' => $coaches]);
}

// ==================== COACH / ADMIN WRITE ENDPOINTS ====================
if (!in_array($me['role'], ['coach', 'admin'], true)) {
    json_error('Chỉ tài khoản Coach/PT hoặc Admin mới có quyền cập nhật hồ sơ năng lực Coach.', 403);
}

if ($method === 'POST' && $action === 'save_profile_info') {
    $body = read_json_body();
    $targetCoachId = ($me['role'] === 'admin' && !empty($body['coachId'])) ? (int)$body['coachId'] : $uid;
    $expYears = max(0, min(40, (int)($body['experienceYears'] ?? 2)));
    $specialty = mb_substr(trim((string)($body['specialty'] ?? '')), 0, 180);
    $bioText = mb_substr(trim((string)($body['bioText'] ?? '')), 0, 280);
    $pkgText = mb_substr(trim((string)($body['coachingPackage'] ?? '')), 0, 320);
    $social = mb_substr(trim((string)($body['socialLink'] ?? '')), 0, 255);

    if ($social !== '' && !preg_match('#^https?://#i', $social)) {
        $social = 'https://' . $social;
    }

    $pdo->prepare(
        'UPDATE Nguoi_Dung
         SET So_Nam_Kinh_Nghiem = ?, Chuyen_Mon = ?, Tieu_Su = ?, Mo_Ta_Goi_Coach = ?, Link_MXH = ?
         WHERE Ma_Nguoi_Dung = ?'
    )->execute([
        $expYears,
        $specialty !== '' ? $specialty : null,
        $bioText !== '' ? $bioText : null,
        $pkgText !== '' ? $pkgText : null,
        $social !== '' ? $social : null,
        $targetCoachId,
    ]);

    fg_log_activity($pdo, $me, 'coach', 'update_coach_profile', "Cập nhật hồ sơ Coach ({$expYears} năm kinh nghiệm)");
    json_ok(['message' => 'Đã lưu thông tin Hồ sơ năng lực Coach thành công!']);
}

if ($method === 'POST' && $action === 'upload_media') {
    $body = read_json_body();
    $targetCoachId = ($me['role'] === 'admin' && !empty($body['coachId'])) ? (int)$body['coachId'] : $uid;
    $category = trim((string)($body['category'] ?? 'physique_recent'));
    if (!array_key_exists($category, FG_COACH_MEDIA_CATEGORIES)) {
        json_error('Danh mục ảnh không hợp lệ.', 422);
    }
    $title = mb_substr(trim((string)($body['title'] ?? '')), 0, 180);
    if (mb_strlen($title) < 3) {
        json_error('Vui lòng nhập tiêu đề ngắn gọn cho bức ảnh (tối thiểu 3 ký tự).', 422);
    }
    $caption = mb_substr(trim((string)($body['caption'] ?? '')), 0, 320);
    $capturedDate = (isset($body['capturedDate']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$body['capturedDate']))
        ? (string)$body['capturedDate']
        : date('Y-m-d');
    $imageBase64 = (string)($body['imageBase64'] ?? '');
    if ($imageBase64 === '') {
        json_error('Vui lòng chọn ảnh năng lực để tải lên.', 422);
    }

    $imageUrl = fg_save_coach_media_image($imageBase64, $targetCoachId, $category);
    $pdo->prepare(
        'INSERT INTO coach_profile_media (coach_id, category, title, caption, image_url, captured_date)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$targetCoachId, $category, $title, $caption !== '' ? $caption : null, $imageUrl, $capturedDate]);

    $catName = FG_COACH_MEDIA_CATEGORIES[$category];
    fg_log_activity($pdo, $me, 'coach', 'upload_coach_media', "Đăng ảnh hồ sơ Coach [{$catName}]: {$title}");
    json_ok([
        'id' => (int)$pdo->lastInsertId(),
        'imageUrl' => $imageUrl,
        'message' => "Đã đăng ảnh vào mục \"{$catName}\" trên Hồ sơ Coach!",
    ], 201);
}

if ($method === 'DELETE' && $action === 'delete_media') {
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) json_error('Thiếu mã ảnh cần xóa.', 422);
    $st = $pdo->prepare('SELECT coach_id, image_url, title FROM coach_profile_media WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) json_error('Không tìm thấy ảnh cần xóa.', 404);
    if ($me['role'] !== 'admin' && (int)$row['coach_id'] !== $uid) {
        json_error('Bạn chỉ có thể xóa ảnh trên chính hồ sơ của mình.', 403);
    }

    // Only unlink user-uploaded files inside assets/uploads/coach_media/ (keep seeded assets/images/coaches/ intact for re-import)
    $u = (string)$row['image_url'];
    if (str_contains($u, 'assets/uploads/coach_media/')) {
        $p = FG_ROOT . DIRECTORY_SEPARATOR . str_replace(['../', '/'], ['', DIRECTORY_SEPARATOR], $u);
        if (is_file($p)) @unlink($p);
    }
    $pdo->prepare('DELETE FROM coach_profile_media WHERE id = ?')->execute([$id]);
    fg_log_activity($pdo, $me, 'coach', 'delete_coach_media', "Xóa ảnh hồ sơ Coach: {$row['title']}");
    json_ok(['message' => 'Đã xóa ảnh khỏi Hồ sơ năng lực Coach.']);
}

// =========================================================================
// RATE COACH AFTER PRACTICING MEAL PLAN / WORKOUT PLAN -> RESTORE/ADD REPUTATION
// =========================================================================
if ($method === 'POST' && $action === 'rate_plan') {
    $coachId = (int)($body['coachId'] ?? 0);
    $planType = trim((string)($body['planType'] ?? 'meal'));
    $planId = (int)($body['planId'] ?? 0);
    $planName = mb_substr(trim((string)($body['planName'] ?? '')), 0, 140);
    $rating = (int)($body['rating'] ?? 5);
    $comment = mb_substr(trim((string)($body['comment'] ?? '')), 0, 1000);
    if ($comment === '') {
        $comment = 'Thực hiện theo lộ trình thực tế thấy hiệu quả, dễ áp dụng và đúng mục tiêu!';
    }

    if ($coachId <= 0) json_error('Thiếu thông tin Coach cần đánh giá.', 422);
    if ($coachId === $uid) json_error('Bạn không thể tự đánh giá thực đơn / giáo án của chính mình.', 422);
    if (!in_array($planType, ['meal', 'workout'], true)) json_error('Loại lộ trình đánh giá không hợp lệ.', 422);
    if ($rating < 1 || $rating > 5) json_error('Vui lòng chọn mức đánh giá từ 1 đến 5 sao.', 422);

    $cStmt = $pdo->prepare(
        'SELECT u.Ma_Nguoi_Dung, u.Ho_Ten, u.Diem_Uy_Tin
         FROM Nguoi_Dung u JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
         WHERE u.Ma_Nguoi_Dung = ? AND r.Ten_Vai_Tro = "coach" AND u.Trang_Thai = 1 LIMIT 1'
    );
    $cStmt->execute([$coachId]);
    $coachRow = $cStmt->fetch();
    if (!$coachRow) json_error('Không tìm thấy tài khoản Coach hợp lệ.', 404);

    // Verify user actually practiced / enrolled in this Coach's Meal Plan or completed this Coach's Workout Plan
    $practiced = false;
    if ($planType === 'meal') {
        $chk = $pdo->prepare(
            'SELECT 1 FROM user_meal_plan_enrollments e
             JOIN Thuc_Don_Goi_Y td ON td.Ma_Thuc_Don = e.meal_plan_id
             WHERE e.user_id = ? AND td.Ma_Coach = ? LIMIT 1'
        );
        $chk->execute([$uid, $coachId]);
        $practiced = (bool)$chk->fetchColumn();
        if (!$practiced) {
            $chk2 = $pdo->prepare(
                'SELECT 1 FROM meal_verifications mv
                 JOIN Thuc_Don_Goi_Y td ON td.Ma_Thuc_Don = mv.meal_plan_id
                 WHERE mv.user_id = ? AND td.Ma_Coach = ? LIMIT 1'
            );
            $chk2->execute([$uid, $coachId]);
            $practiced = (bool)$chk2->fetchColumn();
        }
        if (!$practiced) {
            json_error('Bạn cần áp dụng thực đơn của Coach này trước khi gửi đánh giá cộng điểm Uy tín.', 422);
        }
    } else {
        $chk = $pdo->prepare(
            'SELECT 1 FROM Nhat_Ky_Tap_Luyen nk
             JOIN coach_workout_plans wp ON wp.id = nk.Ma_Giao_An_Coach
             WHERE nk.Ma_Nguoi_Dung = ? AND wp.coach_id = ? LIMIT 1'
        );
        $chk->execute([$uid, $coachId]);
        $practiced = (bool)$chk->fetchColumn();
        if (!$practiced) {
            json_error('Bạn cần hoàn thành ít nhất 1 buổi tập theo Giáo án của Coach này trước khi đánh giá cộng điểm Uy tín.', 422);
        }
    }

    $typeLabel = $planType === 'workout' ? 'Giáo án tập' : 'Thực đơn';
    $title = mb_substr("{$typeLabel}: " . ($planName !== '' ? $planName : 'Lộ trình Coach'), 0, 150);
    $tagsJson = json_encode([$planType === 'workout' ? 'Giáo án hiệu quả' : 'Thực đơn dễ ăn', "{$rating} sao thực tế"], JSON_UNESCAPED_UNICODE);

    // Upsert review in Danh_Gia_Coach
    $dup = $pdo->prepare('SELECT Ma_Danh_Gia FROM Danh_Gia_Coach WHERE Ma_Coach = ? AND Ma_Nguoi_Danh_Gia = ? LIMIT 1');
    $dup->execute([$coachId, $uid]);
    $exId = (int)($dup->fetchColumn() ?: 0);
    if ($exId > 0) {
        $pdo->prepare('UPDATE Danh_Gia_Coach SET So_Sao = ?, Tieu_De = ?, Noi_Dung = ?, Tags_Json = ? WHERE Ma_Danh_Gia = ?')
            ->execute([$rating, $title, $comment, $tagsJson, $exId]);
    } else {
        $pdo->prepare('INSERT INTO Danh_Gia_Coach (Ma_Coach, Ma_Nguoi_Danh_Gia, So_Sao, Tieu_De, Noi_Dung, Tags_Json) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$coachId, $uid, $rating, $title, $comment, $tagsJson]);
    }

    // Award Reputation points on good review (5★ => +5đ, 4★ => +2đ, once per user + planType + planId)
    $repDelta = $rating === 5 ? 5 : ($rating === 4 ? 2 : 0);
    $repAdded = 0;
    $newScore = (int)($coachRow['Diem_Uy_Tin'] ?? 90);
    $tagKey = "[plan:{$planType}:{$planId}:u:{$uid}]";

    if ($repDelta > 0) {
        $alreadyStmt = $pdo->prepare('SELECT COUNT(*) FROM coach_reputation_logs WHERE coach_id = ? AND status = "applied" AND evidence_note LIKE ?');
        $alreadyStmt->execute([$coachId, '%' . $tagKey . '%']);
        $alreadyBonus = (int)$alreadyStmt->fetchColumn() > 0;

        if (!$alreadyBonus) {
            $reason = "Học viên {$me['name']} thực hiện {$typeLabel}" . ($planName !== '' ? " \"{$planName}\"" : '') . " & đánh giá {$rating}★ (+{$repDelta}đ)";
            $repRes = fg_adjust_coach_reputation($pdo, $coachId, $repDelta, 'student_review_recovery', $reason, $uid, $comment . ' ' . $tagKey, 'applied');
            $repAdded = $repRes['newScore'] - $repRes['oldScore'];
            $newScore = $repRes['newScore'];
        }
    }

    fg_log_activity($pdo, $me, 'coach', 'rate_coach_plan', "Đánh giá {$rating}★ cho {$coachRow['Ho_Ten']} ({$title})" . ($repAdded > 0 ? " · +{$repAdded}đ Uy tín" : ''));

    $bonusMsg = $repAdded > 0
        ? " Coach {$coachRow['Ho_Ten']} đã được cộng +{$repAdded} điểm Thanh Uy Tín ({$newScore}/100)!"
        : ($repDelta > 0 ? " Đã cập nhật đánh giá {$rating}★ cho Coach {$coachRow['Ho_Ten']}!" : '');

    json_ok([
        'rating' => $rating,
        'reputationAdded' => $repAdded,
        'newReputationScore' => $newScore,
        'message' => "Cảm ơn bạn đã đánh giá {$rating}★ sau khi thực hiện {$typeLabel}!{$bonusMsg}",
    ]);
}

json_error('Hành động hồ sơ Coach không hợp lệ.', 400);
