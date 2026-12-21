<?php
/**
 * FlexGrown – Coach Leaderboard (Rank), Streak & Community Reviews API
 * - Xếp hạng Coach theo: Sao đánh giá (Bayesian) + Số lượt review + Chuỗi tập luyện (Streak) + Học viên
 * - User & Coach khác có thể đăng bài đánh giá Coach: Số sao (1-5), Tiêu đề, Bình luận, Tag nhanh, Ảnh đính kèm
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? 'leaderboard';
$pdo = fg_db();
fg_ensure_account_schema($pdo);
$me = fg_require_auth($pdo);
$myId = $me['id'];

function fg_decode_review_image(array $body): ?string {
    $dataUrl = trim((string)($body['imageBase64'] ?? ''));
    if ($dataUrl === '') return null;
    if (!preg_match('/^data:image\/(?:jpeg|jpg|png|webp);base64,(.+)$/is', $dataUrl, $m)) {
        json_error('Ảnh đính kèm phải có định dạng JPG, PNG hoặc WebP.', 422);
    }
    $raw = base64_decode(preg_replace('/\s+/', '', $m[1]), true);
    if ($raw === false || strlen($raw) === 0 || strlen($raw) > 5 * 1024 * 1024) {
        json_error('Dung lượng ảnh đính kèm tối đa 4MB.', 422);
    }
    $src = @imagecreatefromstring($raw);
    if (!$src) {
        json_error('Không đọc được ảnh đính kèm. Vui lòng thử ảnh khác.', 422);
    }
    $sw = imagesx($src);
    $sh = imagesy($src);
    $maxDim = 1200;
    if ($sw > $maxDim || $sh > $maxDim) {
        $scale = $maxDim / max($sw, $sh);
        $nw = max(1, (int)round($sw * $scale));
        $nh = max(1, (int)round($sh * $scale));
    } else {
        $nw = $sw;
        $nh = $sh;
    }
    $dst = imagecreatetruecolor($nw, $nh);
    $white = imagecolorallocate($dst, 255, 255, 255);
    imagefilledrectangle($dst, 0, 0, $nw, $nh, $white);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $sw, $sh);
    imagedestroy($src);

    $dir = FG_ROOT . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'reviews';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);

    $fname = 'rev_' . time() . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '.jpg';
    $saved = @imagejpeg($dst, $dir . DIRECTORY_SEPARATOR . $fname, 85);
    imagedestroy($dst);
    if (!$saved) {
        json_error('Không lưu được ảnh đánh giá lên máy chủ.', 500);
    }
    return '../assets/images/reviews/' . $fname;
}

function fg_fetch_ranked_coaches(PDO $pdo): array {
    $rows = $pdo->query(
        'SELECT u.Ma_Nguoi_Dung AS id, u.Ho_Ten AS name, u.Email AS email,
                u.Avatar_Url AS avatarUrl, u.Chuyen_Mon AS specialty,
                u.Danh_Hieu AS title, u.Tieu_Su AS bioText,
                DATE_FORMAT(u.Ngay_Tao, "%Y-%m-%d") AS joinedAt,
                (SELECT COUNT(*) FROM Nguoi_Dung s WHERE s.Ma_Coach_Phu_Trach = u.Ma_Nguoi_Dung AND s.Trang_Thai = 1) AS studentCount,
                (SELECT COUNT(*) FROM Thuc_Don_Goi_Y td WHERE td.Ma_Coach = u.Ma_Nguoi_Dung AND td.Trang_Thai = 1) AS mealPlanCount,
                (SELECT COUNT(*) FROM Nhat_Ky_Tap_Luyen nk WHERE nk.Ma_Nguoi_Dung = u.Ma_Nguoi_Dung AND nk.Tong_Calo_Tieu_Hao > 0) AS totalSessions,
                (SELECT COUNT(*) FROM Danh_Gia_Coach dg WHERE dg.Ma_Coach = u.Ma_Nguoi_Dung) AS reviewCount,
                (SELECT COALESCE(AVG(dg.So_Sao), 0) FROM Danh_Gia_Coach dg WHERE dg.Ma_Coach = u.Ma_Nguoi_Dung) AS avgRating,
                (SELECT SUM(CASE WHEN dg.So_Sao = 5 THEN 1 ELSE 0 END) FROM Danh_Gia_Coach dg WHERE dg.Ma_Coach = u.Ma_Nguoi_Dung) AS star5,
                (SELECT SUM(CASE WHEN dg.So_Sao = 4 THEN 1 ELSE 0 END) FROM Danh_Gia_Coach dg WHERE dg.Ma_Coach = u.Ma_Nguoi_Dung) AS star4,
                (SELECT SUM(CASE WHEN dg.So_Sao = 3 THEN 1 ELSE 0 END) FROM Danh_Gia_Coach dg WHERE dg.Ma_Coach = u.Ma_Nguoi_Dung) AS star3,
                (SELECT SUM(CASE WHEN dg.So_Sao = 2 THEN 1 ELSE 0 END) FROM Danh_Gia_Coach dg WHERE dg.Ma_Coach = u.Ma_Nguoi_Dung) AS star2,
                (SELECT SUM(CASE WHEN dg.So_Sao = 1 THEN 1 ELSE 0 END) FROM Danh_Gia_Coach dg WHERE dg.Ma_Coach = u.Ma_Nguoi_Dung) AS star1
         FROM Nguoi_Dung u
         JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
         WHERE r.Ten_Vai_Tro = "coach" AND u.Trang_Thai = 1'
    )->fetchAll();

    $list = [];
    foreach ($rows as $r) {
        $cid = (int)$r['id'];
        $streaks = fg_compute_workout_streaks($pdo, $cid);
        $avg = round((float)$r['avgRating'], 2);
        $cnt = (int)$r['reviewCount'];
        $sessions = (int)$r['totalSessions'];
        $students = (int)$r['studentCount'];
        $rankInfo = fg_compute_coach_rank($avg, $cnt, $streaks['dayStreak'], $sessions, $students);

        $list[] = [
            'id' => $cid,
            'name' => $r['name'],
            'email' => $r['email'],
            'role' => 'coach',
            'avatarUrl' => $r['avatarUrl'],
            'specialty' => $r['specialty'] ?: 'Huấn luyện viên cá nhân (PT)',
            'title' => $r['title'] ?: null,
            'bioText' => $r['bioText'] ?: '',
            'joinedAt' => $r['joinedAt'],
            'studentCount' => $students,
            'mealPlanCount' => (int)$r['mealPlanCount'],
            'totalSessions' => $sessions,
            'dayStreak' => $streaks['dayStreak'],
            'bestDayStreak' => $streaks['bestDayStreak'],
            'weekStreak' => $streaks['weekStreak'],
            'reviewCount' => $cnt,
            'avgRating' => $cnt > 0 ? round($avg, 1) : 0.0,
            'stars' => [
                5 => (int)($r['star5'] ?? 0),
                4 => (int)($r['star4'] ?? 0),
                3 => (int)($r['star3'] ?? 0),
                2 => (int)($r['star2'] ?? 0),
                1 => (int)($r['star1'] ?? 0),
            ],
            'rankScore' => $rankInfo['score'],
            'scoreBreakdown' => [
                'starPts' => $rankInfo['starPts'],
                'volumePts' => $rankInfo['volumePts'],
                'streakPts' => $rankInfo['streakPts'],
            ],
            'tier' => $rankInfo['tier'],
        ];
    }

    usort($list, static function ($a, $b) {
        if ($b['rankScore'] !== $a['rankScore']) return $b['rankScore'] <=> $a['rankScore'];
        if ($b['avgRating'] !== $a['avgRating']) return $b['avgRating'] <=> $a['avgRating'];
        if ($b['reviewCount'] !== $a['reviewCount']) return $b['reviewCount'] <=> $a['reviewCount'];
        if ($b['dayStreak'] !== $a['dayStreak']) return $b['dayStreak'] <=> $a['dayStreak'];
        return $a['id'] <=> $b['id'];
    });

    foreach ($list as $idx => &$item) {
        $item['rank'] = $idx + 1;
    }
    unset($item);

    return $list;
}

function fg_format_review_row(array $r, array $me): array {
    $tags = json_decode((string)($r['tagsJson'] ?? ''), true);
    if (!is_array($tags)) $tags = [];
    return [
        'id' => (int)$r['id'],
        'coachId' => (int)$r['coachId'],
        'coachName' => $r['coachName'],
        'coachAvatar' => $r['coachAvatar'] ?? null,
        'authorId' => (int)$r['authorId'],
        'authorName' => $r['authorName'],
        'authorRole' => $r['authorRole'],
        'authorAvatar' => $r['authorAvatar'] ?? null,
        'authorTitle' => $r['authorTitle'] ?? null,
        'rating' => (int)$r['rating'],
        'reviewTitle' => $r['reviewTitle'] ?? '',
        'content' => $r['content'],
        'tags' => $tags,
        'imageUrl' => $r['imageUrl'] ?: null,
        'createdAt' => $r['createdAt'],
        'canDelete' => ((int)$r['authorId'] === $me['id'] || $me['role'] === 'admin'),
    ];
}

// =========================================================================
// 1. GET LEADERBOARD + RECENT COMMUNITY REVIEWS
// =========================================================================
if ($method === 'GET' && $action === 'leaderboard') {
    $coaches = fg_fetch_ranked_coaches($pdo);

    $revRows = $pdo->query(
        'SELECT dg.Ma_Danh_Gia AS id, dg.Ma_Coach AS coachId,
                c.Ho_Ten AS coachName, c.Avatar_Url AS coachAvatar,
                dg.Ma_Nguoi_Danh_Gia AS authorId,
                a.Ho_Ten AS authorName, ar.Ten_Vai_Tro AS authorRole,
                a.Avatar_Url AS authorAvatar, a.Danh_Hieu AS authorTitle,
                dg.So_Sao AS rating, dg.Tieu_De AS reviewTitle, dg.Noi_Dung AS content,
                dg.Tags_Json AS tagsJson, dg.Url_Anh AS imageUrl,
                DATE_FORMAT(dg.Ngay_Tao, "%Y-%m-%d %H:%i") AS createdAt
         FROM Danh_Gia_Coach dg
         JOIN Nguoi_Dung c ON c.Ma_Nguoi_Dung = dg.Ma_Coach
         JOIN Nguoi_Dung a ON a.Ma_Nguoi_Dung = dg.Ma_Nguoi_Danh_Gia
         JOIN Vai_Tro ar ON ar.Ma_Vai_Tro = a.Ma_Vai_Tro
         ORDER BY dg.Ma_Danh_Gia DESC LIMIT 30'
    )->fetchAll();

    $recentReviews = array_map(static fn($r) => fg_format_review_row($r, $me), $revRows);

    $myRank = null;
    foreach ($coaches as $c) {
        if ($c['id'] === $myId) { $myRank = $c; break; }
    }

    json_ok([
        'me' => $me,
        'myCoachRank' => $myRank,
        'coaches' => $coaches,
        'recentReviews' => $recentReviews,
        'totalReviews' => (int)$pdo->query('SELECT COUNT(*) FROM Danh_Gia_Coach')->fetchColumn(),
        'presetTags' => ['Tận tâm', 'Giáo án hiệu quả', 'Sửa form chuẩn', 'Thực đơn dễ ăn', 'Giữ lửa tốt', 'Phản hồi nhanh'],
    ]);
}

// =========================================================================
// 2. GET SINGLE COACH DETAIL + ALL THEIR REVIEWS
// =========================================================================
if ($method === 'GET' && $action === 'coach_detail') {
    $coachId = (int)($_GET['coachId'] ?? 0);
    if ($coachId <= 0) json_error('Thiếu mã Coach.', 422);

    $coaches = fg_fetch_ranked_coaches($pdo);
    $coach = null;
    foreach ($coaches as $c) {
        if ($c['id'] === $coachId) { $coach = $c; break; }
    }
    if (!$coach) json_error('Không tìm thấy huấn luyện viên này.', 404);

    $st = $pdo->prepare(
        'SELECT dg.Ma_Danh_Gia AS id, dg.Ma_Coach AS coachId,
                c.Ho_Ten AS coachName, c.Avatar_Url AS coachAvatar,
                dg.Ma_Nguoi_Danh_Gia AS authorId,
                a.Ho_Ten AS authorName, ar.Ten_Vai_Tro AS authorRole,
                a.Avatar_Url AS authorAvatar, a.Danh_Hieu AS authorTitle,
                dg.So_Sao AS rating, dg.Tieu_De AS reviewTitle, dg.Noi_Dung AS content,
                dg.Tags_Json AS tagsJson, dg.Url_Anh AS imageUrl,
                DATE_FORMAT(dg.Ngay_Tao, "%Y-%m-%d %H:%i") AS createdAt
         FROM Danh_Gia_Coach dg
         JOIN Nguoi_Dung c ON c.Ma_Nguoi_Dung = dg.Ma_Coach
         JOIN Nguoi_Dung a ON a.Ma_Nguoi_Dung = dg.Ma_Nguoi_Danh_Gia
         JOIN Vai_Tro ar ON ar.Ma_Vai_Tro = a.Ma_Vai_Tro
         WHERE dg.Ma_Coach = ?
         ORDER BY dg.Ma_Danh_Gia DESC LIMIT 60'
    );
    $st->execute([$coachId]);
    $reviews = array_map(static fn($r) => fg_format_review_row($r, $me), $st->fetchAll());

    json_ok([
        'coach' => $coach,
        'reviews' => $reviews,
        'canReview' => ($coachId !== $myId),
    ]);
}

// =========================================================================
// 3. POST A REVIEW FOR A COACH (Stars + Comment + Tags + Photo)
// =========================================================================
if ($method === 'POST' && $action === 'submit_review') {
    $body = read_json_body();
    $coachId = (int)($body['coachId'] ?? 0);
    $rating = (int)($body['rating'] ?? 0);
    $reviewTitle = mb_substr(trim((string)($body['title'] ?? '')), 0, 150);
    $content = mb_substr(trim((string)($body['content'] ?? '')), 0, 1200);
    $rawTags = is_array($body['tags'] ?? null) ? $body['tags'] : [];
    $tags = [];
    foreach (array_slice($rawTags, 0, 5) as $t) {
        $s = mb_substr(trim((string)$t), 0, 40);
        if ($s !== '') $tags[] = $s;
    }

    if ($coachId <= 0) json_error('Vui lòng chọn Coach cần đánh giá.', 422);
    if ($coachId === $myId) json_error('Bạn không thể tự đánh giá chính mình. Hãy để học viên hoặc Coach khác đánh giá nhé!', 422);
    if ($rating < 1 || $rating > 5) json_error('Vui lòng chọn số sao từ 1 đến 5.', 422);
    if (mb_strlen($content) < 5) json_error('Nội dung nhận xét cần ít nhất 5 ký tự.', 422);

    $chk = $pdo->prepare(
        'SELECT u.Ma_Nguoi_Dung, u.Ho_Ten
         FROM Nguoi_Dung u JOIN Vai_Tro r ON r.Ma_Vai_Tro = u.Ma_Vai_Tro
         WHERE u.Ma_Nguoi_Dung = ? AND r.Ten_Vai_Tro = "coach" AND u.Trang_Thai = 1 LIMIT 1'
    );
    $chk->execute([$coachId]);
    $targetCoach = $chk->fetch();
    if (!$targetCoach) json_error('Không tìm thấy tài khoản Coach hợp lệ.', 404);

    $imageUrl = fg_decode_review_image($body);

    $pdo->prepare(
        'INSERT INTO Danh_Gia_Coach (Ma_Coach, Ma_Nguoi_Danh_Gia, So_Sao, Tieu_De, Noi_Dung, Tags_Json, Url_Anh)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $coachId,
        $myId,
        $rating,
        $reviewTitle !== '' ? $reviewTitle : null,
        $content,
        $tags ? json_encode($tags, JSON_UNESCAPED_UNICODE) : null,
        $imageUrl,
    ]);
    $newId = (int)$pdo->lastInsertId();

    $photoTxt = $imageUrl ? ' (kèm ảnh)' : '';
    fg_log_activity($pdo, $me, 'coach', 'review_coach', "Đánh giá {$rating}★ cho {$targetCoach['Ho_Ten']}{$photoTxt}");

    json_ok([
        'id' => $newId,
        'imageUrl' => $imageUrl,
        'message' => "Đã đăng bài đánh giá {$rating}★ cho {$targetCoach['Ho_Ten']}! Bảng xếp hạng đã tự cập nhật.",
    ], 201);
}

// =========================================================================
// 4. DELETE REVIEW (Author or Admin only)
// =========================================================================
if ($method === 'DELETE' && $action === 'delete_review') {
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) json_error('Thiếu mã đánh giá.', 422);

    $st = $pdo->prepare('SELECT Ma_Nguoi_Danh_Gia, Url_Anh FROM Danh_Gia_Coach WHERE Ma_Danh_Gia = ? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) json_error('Không tìm thấy bài đánh giá.', 404);
    if ((int)$row['Ma_Nguoi_Danh_Gia'] !== $myId && $me['role'] !== 'admin') {
        json_error('Bạn chỉ có thể xóa bài đánh giá do chính mình đăng.', 403);
    }

    $url = (string)($row['Url_Anh'] ?? '');
    if ($url !== '' && str_contains($url, 'assets/images/reviews/')) {
        $p = FG_ROOT . DIRECTORY_SEPARATOR . str_replace(['../', '/'], ['', DIRECTORY_SEPARATOR], $url);
        if (is_file($p)) @unlink($p);
    }
    $pdo->prepare('DELETE FROM Danh_Gia_Coach WHERE Ma_Danh_Gia = ?')->execute([$id]);
    fg_log_activity($pdo, $me, 'coach', 'delete_review', 'Xóa bài đánh giá Coach #' . $id);
    json_ok(['message' => 'Đã xóa bài đánh giá và cập nhật lại Bảng xếp hạng.']);
}

json_error('Hành động không hợp lệ.', 400);
