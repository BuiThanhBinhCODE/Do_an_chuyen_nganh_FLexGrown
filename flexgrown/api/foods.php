<?php
/**
 * FlexGrown – Foods & Beverages Catalog + CRUD API (FR05, FR06, FR19)
 * Hỗ trợ hình ảnh minh họa (.png trong assets/images/foods/) và tự đồng bộ cột Url_Hinh_Anh vào MySQL
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
fg_verify_csrf_origin();
$pdo = fg_db();
fg_ensure_account_schema($pdo);

const FG_DEFAULT_FOOD_IMAGE = '../assets/images/foods/default_food.png';

function fg_food_image_map(): array {
    return [
        'Phở bò tái nạm'                => '../assets/images/foods/pho_bo_tai_nam.png',
        'Cơm tấm sườn nướng'            => '../assets/images/foods/com_tam_suon_nuong.png',
        'Bún bò Huế'                    => '../assets/images/foods/bun_bo_hue.png',
        'Bún chả Hà Nội'                => '../assets/images/foods/bun_cha_ha_noi.png',
        'Hủ tiếu Nam Vang'              => '../assets/images/foods/hu_tieu_nam_vang.png',
        'Bánh mì thịt nguội pate'       => '../assets/images/foods/banh_mi_thit_nguoi_pate.png',
        'Bánh mì ốp la 2 trứng'         => '../assets/images/foods/banh_mi_op_la_2_trung.png',
        'Cơm gà xối mỡ'                 => '../assets/images/foods/com_ga_xoi_mo.png',
        'Cơm gà luộc xé phay'           => '../assets/images/foods/com_ga_luoc_xe_phay.png',
        'Miến gà ta'                    => '../assets/images/foods/mien_ga_ta.png',
        'Bún đậu mắm tôm'               => '../assets/images/foods/bun_dau_mam_tom.png',
        'Cơm trắng'                     => '../assets/images/foods/com_trang.png',
        'Cơm gạo lứt'                   => '../assets/images/foods/com_gao_lut.png',
        'Khoai lang luộc'               => '../assets/images/foods/khoai_lang_luoc.png',
        'Yến mạch cán dẹt (khô)'        => '../assets/images/foods/yen_mach_can_det.png',
        'Bánh mì nguyên cám'            => '../assets/images/foods/banh_mi_nguyen_cam.png',
        'Ức gà luộc / áp chảo không da' => '../assets/images/foods/uc_ga_luoc_ap_chao.png',
        'Thịt bò thăn nạc áp chảo'      => '../assets/images/foods/thit_bo_than_nac_ap_chao.png',
        'Cá hồi phi lê áp chảo'         => '../assets/images/foods/ca_hoi_phi_le_ap_chao.png',
        'Trứng gà luộc (nguyên quả)'    => '../assets/images/foods/trung_ga_luoc.png',
        'Lòng trắng trứng luộc'         => '../assets/images/foods/long_trang_trung_luoc.png',
        'Tôm sú hấp'                    => '../assets/images/foods/tom_su_hap.png',
        'Thịt heo nạc thăn luộc'        => '../assets/images/foods/thit_heo_nac_than_luoc.png',
        'Đậu hũ trắng (đậu phụ)'        => '../assets/images/foods/dau_hu_trang.png',
        'Bông cải xanh luộc'            => '../assets/images/foods/bong_cai_xanh_luoc.png',
        'Rau muống luộc'                => '../assets/images/foods/rau_muong_luoc.png',
        'Salad rau trộn dầu giấm'       => '../assets/images/foods/salad_rau_tron_dau_giam.png',
        'Chuối tiêu chín'               => '../assets/images/foods/chuoi_tieu_chin.png',
        'Táo tươi'                      => '../assets/images/foods/tao_tuoi.png',
        'Bơ sáp'                        => '../assets/images/foods/bo_sap.png',
        'Sữa chua Hy Lạp không đường'   => '../assets/images/foods/sua_chua_hy_lap.png',
        'Hạt hạnh nhân rang mộc'        => '../assets/images/foods/hat_hanh_nhan_rang_moc.png',
        'Gỏi cuốn tôm thịt (không sốt)' => '../assets/images/foods/goi_cuon_tom_thit.png',
        'Cháo gà xé'                    => '../assets/images/foods/chao_ga_xe.png',
    ];
}

// Tự động bổ sung cột Url_Hinh_Anh vào bảng Thuc_Pham nếu DB đã import bản cũ (không cần re-import!)
function fg_ensure_food_image_column(PDO $pdo): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM `Thuc_Pham` LIKE 'Url_Hinh_Anh'")->fetch();
        if (!$col) {
            $pdo->exec("ALTER TABLE `Thuc_Pham` ADD COLUMN `Url_Hinh_Anh` VARCHAR(255) DEFAULT NULL AFTER `Ghi_Chu_Coach`");
        }
        // Fill missing image URLs for standard dishes automatically
        $missing = (int)$pdo->query("SELECT COUNT(*) FROM `Thuc_Pham` WHERE La_Mon_Tuy_Chinh = 0 AND (Url_Hinh_Anh IS NULL OR Url_Hinh_Anh = '')")->fetchColumn();
        if ($missing > 0) {
            $upd = $pdo->prepare("UPDATE `Thuc_Pham` SET `Url_Hinh_Anh` = ? WHERE `Ten_Thuc_Pham` = ? AND (`Url_Hinh_Anh` IS NULL OR `Url_Hinh_Anh` = '')");
            foreach (fg_food_image_map() as $name => $path) {
                $upd->execute([$path, $name]);
            }
        }
    } catch (Throwable $e) {
        // Ignore if schema check fails; fallback map still applies at read time
    }
}

fg_ensure_food_image_column($pdo);

if ($method === 'GET') {
    $user = fg_require_auth($pdo);
    $uid = $user['id'];
    $q = trim((string)($_GET['q'] ?? ''));
    $groupId = (int)($_GET['groupId'] ?? 0);
    $includeInactive = (($_GET['all'] ?? '') === '1') && $user && in_array($user['role'], ['admin', 'coach'], true);
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) ? (string)$_GET['date'] : date('Y-m-d');

    $where = [];
    $params = [];

    if (!$includeInactive) {
        $where[] = 'tp.Trang_Thai = 1';
    }
    if (!$user || $user['role'] !== 'admin') {
        $where[] = '(tp.La_Mon_Tuy_Chinh = 0 OR tp.Ma_Nguoi_Dung = ?)';
        $params[] = $uid;
    }
    if ($groupId > 0) {
        $where[] = 'tp.Ma_Nhom_TP = ?';
        $params[] = $groupId;
    }
    if ($q !== '') {
        $where[] = '(tp.Ten_Thuc_Pham LIKE ? OR nt.Ten_Nhom_TP LIKE ?)';
        $params[] = '%' . $q . '%';
        $params[] = '%' . $q . '%';
    }

    $sql = 'SELECT tp.Ma_Thuc_Pham AS id, tp.Ma_Nhom_TP AS groupId, nt.Ten_Nhom_TP AS groupName,
                   tp.Ma_Nguoi_Dung AS ownerId, tp.Ten_Thuc_Pham AS name, tp.Don_Vi_Tinh AS unit,
                   tp.Khoi_Luong_Chuan_G AS standardGrams, tp.Calo AS calories,
                   tp.Protein_G AS protein, tp.Carb_G AS carb, tp.Fat_G AS fat,
                   tp.La_Mon_Tuy_Chinh AS isCustom, tp.Nguon_Tao AS createdSource,
                   tp.Trang_Thai_Duyet AS approvalStatus,
                   tp.Ghi_Chu_Coach AS coachNote,
                   tp.Url_Hinh_Anh AS imageUrl, tp.Trang_Thai AS active,
                   own.Ho_Ten AS ownerName
            FROM Thuc_Pham tp
            JOIN Nhom_Thuc_Pham nt ON nt.Ma_Nhom_TP = tp.Ma_Nhom_TP
            LEFT JOIN Nguoi_Dung own ON own.Ma_Nguoi_Dung = tp.Ma_Nguoi_Dung'
          . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
          . ' ORDER BY FIELD(tp.Trang_Thai_Duyet, "pending_review", "approved", "rejected"), tp.La_Mon_Tuy_Chinh DESC, tp.Ma_Nhom_TP ASC, tp.Ten_Thuc_Pham ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $todayCounts = [];
    if ($user) {
        $cStmt = $pdo->prepare(
            'SELECT ct.Ma_Thuc_Pham, COUNT(*) AS cnt
             FROM Nhat_Ky_An_Uong nk
             JOIN Chi_Tiet_Bua_An ct ON ct.Ma_Nhat_Ky_An = nk.Ma_Nhat_Ky_An
             WHERE nk.Ma_Nguoi_Dung = ? AND nk.Ngay_An = ? AND ct.Ma_Thuc_Pham IS NOT NULL
             GROUP BY ct.Ma_Thuc_Pham'
        );
        $cStmt->execute([$uid, $date]);
        foreach ($cStmt->fetchAll() as $c) {
            $todayCounts[(int)$c['Ma_Thuc_Pham']] = (int)$c['cnt'];
        }
    }

    $imgMap = fg_food_image_map();
    $foods = array_map(static function ($r) use ($todayCounts, $imgMap) {
        $id = (int)$r['id'];
        $img = trim((string)($r['imageUrl'] ?? ''));
        if ($img === '') {
            $img = $imgMap[$r['name']] ?? FG_DEFAULT_FOOD_IMAGE;
        }
        return [
            'id' => $id,
            'groupId' => (int)$r['groupId'],
            'groupName' => $r['groupName'],
            'ownerId' => $r['ownerId'] !== null ? (int)$r['ownerId'] : null,
            'name' => $r['name'],
            'unit' => $r['unit'],
            'standardGrams' => (float)$r['standardGrams'],
            'calories' => (float)$r['calories'],
            'protein' => (float)$r['protein'],
            'carb' => (float)$r['carb'],
            'fat' => (float)$r['fat'],
            'isCustom' => (int)$r['isCustom'] === 1,
            'createdSource' => (string)($r['createdSource'] ?? 'admin'),
            'approvalStatus' => (string)($r['approvalStatus'] ?? 'approved'),
            'ownerName' => $r['ownerName'] ?? null,
            'coachNote' => $r['coachNote'] ?? '',
            'imageUrl' => $img,
            'active' => (int)$r['active'] === 1,
            'todayLoggedCount' => $todayCounts[$id] ?? 0,
        ];
    }, $rows);

    // Top 3 món ăn bạn ăn nhiều nhất (SQL GROUP BY / COUNT từ Chi_Tiet_Bua_An)
    $topPersStmt = $pdo->prepare(
        'SELECT ct.Ma_Thuc_Pham AS foodId,
                ct.Ten_Mon_Ghi_Nhan AS name,
                COUNT(*) AS logCount,
                ROUND(AVG(ct.Calo_Quy_Doi), 0) AS avgCalories,
                ROUND(AVG(ct.Protein_G), 1) AS avgProtein,
                ROUND(AVG(ct.Carb_G), 1) AS avgCarb,
                ROUND(AVG(ct.Fat_G), 1) AS avgFat,
                COALESCE(MAX(NULLIF(ct.Url_Anh_Mon, "")), MAX(NULLIF(tp.Url_Hinh_Anh, ""))) AS imageUrl
         FROM Chi_Tiet_Bua_An ct
         JOIN Nhat_Ky_An_Uong nk ON nk.Ma_Nhat_Ky_An = ct.Ma_Nhat_Ky_An
         LEFT JOIN Thuc_Pham tp ON tp.Ma_Thuc_Pham = ct.Ma_Thuc_Pham
         WHERE nk.Ma_Nguoi_Dung = ?
         GROUP BY ct.Ten_Mon_Ghi_Nhan, ct.Ma_Thuc_Pham
         ORDER BY logCount DESC, MAX(ct.Thoi_Gian_Ghi) DESC
         LIMIT 3'
    );
    $topPersStmt->execute([$uid]);
    $mapTopRow = static function (array $r) use ($imgMap): array {
        $img = trim((string)($r['imageUrl'] ?? ''));
        if ($img === '') $img = $imgMap[$r['name']] ?? FG_DEFAULT_FOOD_IMAGE;
        return [
            'foodId' => $r['foodId'] !== null ? (int)$r['foodId'] : null,
            'name' => (string)$r['name'],
            'logCount' => (int)$r['logCount'],
            'avgCalories' => (int)round((float)$r['avgCalories']),
            'avgProtein' => (float)$r['avgProtein'],
            'avgCarb' => (float)$r['avgCarb'],
            'avgFat' => (float)$r['avgFat'],
            'imageUrl' => $img,
        ];
    };
    $topPersonal = array_map($mapTopRow, $topPersStmt->fetchAll());

    // Top 3 món ăn phổ biến nhất cộng đồng
    $topCommRows = $pdo->query(
        'SELECT ct.Ma_Thuc_Pham AS foodId,
                ct.Ten_Mon_Ghi_Nhan AS name,
                COUNT(*) AS logCount,
                ROUND(AVG(ct.Calo_Quy_Doi), 0) AS avgCalories,
                ROUND(AVG(ct.Protein_G), 1) AS avgProtein,
                ROUND(AVG(ct.Carb_G), 1) AS avgCarb,
                ROUND(AVG(ct.Fat_G), 1) AS avgFat,
                COALESCE(MAX(NULLIF(tp.Url_Hinh_Anh, "")), MAX(NULLIF(ct.Url_Anh_Mon, ""))) AS imageUrl
         FROM Chi_Tiet_Bua_An ct
         LEFT JOIN Thuc_Pham tp ON tp.Ma_Thuc_Pham = ct.Ma_Thuc_Pham
         GROUP BY ct.Ten_Mon_Ghi_Nhan, ct.Ma_Thuc_Pham
         ORDER BY logCount DESC, MAX(ct.Thoi_Gian_Ghi) DESC
         LIMIT 3'
    )->fetchAll();
    $topCommunity = array_map($mapTopRow, $topCommRows);

    $groups = $pdo->query('SELECT Ma_Nhom_TP AS id, Ten_Nhom_TP AS name FROM Nhom_Thuc_Pham ORDER BY Ma_Nhom_TP ASC')->fetchAll();
    $beverages = $pdo->query('SELECT Ma_Loai_Nuoc AS id, Ten_Loai_Nuoc AS name, So_Calo_Moi_100ml AS kcalPer100ml, Trang_Thai AS active FROM Loai_Nuoc WHERE Trang_Thai = 1 ORDER BY Ma_Loai_Nuoc ASC')->fetchAll();
    $mealPlansRaw = $pdo->query(
        'SELECT td.Ma_Thuc_Don AS id, td.Ten_Thuc_Don AS name, td.Muc_Tieu AS goalType,
                td.Tong_Calo_Du_Kien AS estimatedCalories, td.Mo_Ta AS description,
                td.Chi_Tiet_Json AS detailsJson, td.So_Luot_Ap_Dung AS enrollCount,
                u.Ho_Ten AS coachName, u.Diem_Uy_Tin AS coachReputation
         FROM Thuc_Don_Goi_Y td
         JOIN Nguoi_Dung u ON u.Ma_Nguoi_Dung = td.Ma_Coach
         WHERE td.Trang_Thai = 1 ORDER BY td.Ma_Thuc_Don DESC LIMIT 12'
    )->fetchAll();
    $mealPlans = array_map(static function ($p) {
        return [
            'id' => (int)$p['id'],
            'name' => $p['name'],
            'goalType' => $p['goalType'],
            'estimatedCalories' => (int)$p['estimatedCalories'],
            'description' => $p['description'] ?? '',
            'enrollCount' => (int)($p['enrollCount'] ?? 0),
            'coachName' => $p['coachName'],
            'coachReputation' => (int)($p['coachReputation'] ?? 90),
            'details' => json_decode((string)$p['detailsJson'], true) ?: [],
        ];
    }, $mealPlansRaw);

    json_ok([
        'foods' => $foods,
        'topPersonal' => $topPersonal,
        'topCommunity' => $topCommunity,
        'groups' => $groups,
        'beverages' => $beverages,
        'mealPlans' => $mealPlans,
        'date' => $date,
    ]);
}

$user = fg_require_auth($pdo);
$body = read_json_body();

if ($method === 'POST') {
    $name = trim((string)($body['name'] ?? ''));
    $groupId = (int)($body['groupId'] ?? 1);
    $unit = trim((string)($body['unit'] ?? '100g'));
    $standardGrams = max(1.0, (float)($body['standardGrams'] ?? 100));
    $calories = (float)($body['calories'] ?? -1);
    $protein = (float)($body['protein'] ?? 0);
    $carb = (float)($body['carb'] ?? 0);
    $fat = (float)($body['fat'] ?? 0);
    $coachNote = trim((string)($body['coachNote'] ?? ''));
    $imageUrl = trim((string)($body['imageUrl'] ?? '')) ?: FG_DEFAULT_FOOD_IMAGE;

    if ($name === '' || $calories < 0 || $calories > 10000 || $protein < 0 || $protein > 1000 || $carb < 0 || $carb > 1000 || $fat < 0 || $fat > 1000 || $standardGrams > 5000) {
        json_error('Tên món ăn hoặc giá trị dinh dưỡng (Calo 0–10.000, Macro 0–1.000g, Khối lượng 1–5.000g) không hợp lệ.', 422);
    }

    // Validate safe relative imageUrl if supplied
    $safeImg = FG_DEFAULT_FOOD_IMAGE;
    if ($imageUrl !== '' && (str_starts_with($imageUrl, '../assets/images/') || str_starts_with($imageUrl, '../assets/uploads/')) && !str_contains($imageUrl, '..' . '/..')) {
        $safeImg = $imageUrl;
    }

    // STRICT ROLE SEPARATION: Only Admin creates shared standard foods directly.
    // User/Coach creating foods (manual or AI-assisted) saves to "Món ăn của tôi" with pending_review so they can use immediately!
    $isStandardRole = ($user['role'] === 'admin') && empty($body['forceCustom']);
    $isCustom = $isStandardRole ? 0 : 1;
    $ownerId = $isCustom ? $user['id'] : null;
    $rawSource = strtolower(trim((string)($body['createdSource'] ?? ($isStandardRole ? 'admin' : 'user'))));
    $createdSource = in_array($rawSource, ['admin', 'user', 'ai'], true) ? $rawSource : ($isStandardRole ? 'admin' : 'user');
    $approvalStatus = $isStandardRole ? 'approved' : 'pending_review';

    $stmt = $pdo->prepare(
        'INSERT INTO Thuc_Pham
         (Ma_Nhom_TP, Ma_Nguoi_Dung, Ten_Thuc_Pham, Don_Vi_Tinh, Khoi_Luong_Chuan_G, Calo, Protein_G, Carb_G, Fat_G,
          La_Mon_Tuy_Chinh, Nguon_Tao, Trang_Thai_Duyet, Ghi_Chu_Coach, Url_Hinh_Anh, Trang_Thai)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
    );
    $stmt->execute([
        $groupId, $ownerId, $name, $unit, $standardGrams, $calories, $protein, $carb, $fat,
        $isCustom, $createdSource, $approvalStatus, $coachNote ?: null, $safeImg,
    ]);

    $newFoodId = (int)$pdo->lastInsertId();
    $srcTag = $createdSource === 'ai' ? ' [AI tạo mới · chờ Admin duyệt]' : '';
    fg_log_activity($pdo, $user, 'tracking', 'create_food', ($isCustom ? 'Tạo món ăn riêng: ' : 'Thêm món ăn chuẩn: ') . "{$name} ({$calories} kcal){$srcTag}");
    json_ok([
        'id' => $newFoodId,
        'isCustom' => $isCustom === 1,
        'createdSource' => $createdSource,
        'approvalStatus' => $approvalStatus,
        'imageUrl' => $safeImg,
        'message' => $createdSource === 'ai'
            ? "Đã lưu \"{$name}\" vào Món ăn của bạn (dùng được ngay & đã gửi Admin duyệt chuẩn hóa)!"
            : ($isCustom ? 'Đã thêm món ăn tùy chỉnh của bạn!' : 'Đã thêm món ăn vào danh mục chuẩn!'),
    ], 201);
}

if ($method === 'PUT') {
    $id = (int)($body['id'] ?? ($_GET['id'] ?? 0));
    if ($id <= 0) json_error('Thiếu mã món ăn cần sửa.', 422);

    $existing = $pdo->prepare('SELECT Ma_Nguoi_Dung, La_Mon_Tuy_Chinh FROM Thuc_Pham WHERE Ma_Thuc_Pham = ?');
    $existing->execute([$id]);
    $row = $existing->fetch();
    if (!$row) json_error('Không tìm thấy món ăn.', 404);

    // STRICT ROLE SEPARATION: Only Admin can edit standard foods or other users' foods
    $isOwnerCustom = ((int)$row['La_Mon_Tuy_Chinh'] === 1 && (int)$row['Ma_Nguoi_Dung'] === $user['id']);
    $canEdit = ($user['role'] === 'admin') || $isOwnerCustom;
    if (!$canEdit) json_error('Chỉ Quản trị viên (Admin) mới có quyền sửa danh mục món ăn chuẩn hoặc món của tài khoản khác.', 403);

    $name = trim((string)($body['name'] ?? ''));
    $groupId = (int)($body['groupId'] ?? 1);
    $unit = trim((string)($body['unit'] ?? '100g'));
    $standardGrams = max(1.0, (float)($body['standardGrams'] ?? 100));
    $calories = (float)($body['calories'] ?? -1);
    $protein = (float)($body['protein'] ?? 0);
    $carb = (float)($body['carb'] ?? 0);
    $fat = (float)($body['fat'] ?? 0);
    $coachNote = trim((string)($body['coachNote'] ?? ''));
    $imageUrl = trim((string)($body['imageUrl'] ?? ''));
    $active = isset($body['active']) ? ($body['active'] ? 1 : 0) : 1;

    if ($name === '' || $calories < 0 || $calories > 10000 || $protein < 0 || $protein > 1000 || $carb < 0 || $carb > 1000 || $fat < 0 || $fat > 1000 || $standardGrams > 5000) {
        json_error('Dữ liệu món ăn nằm ngoài ngưỡng hợp lệ.', 422);
    }

    $pdo->prepare(
        'UPDATE Thuc_Pham
         SET Ma_Nhom_TP = ?, Ten_Thuc_Pham = ?, Don_Vi_Tinh = ?, Khoi_Luong_Chuan_G = ?,
             Calo = ?, Protein_G = ?, Carb_G = ?, Fat_G = ?, Ghi_Chu_Coach = ?,
             Url_Hinh_Anh = COALESCE(NULLIF(?, ""), Url_Hinh_Anh),
             Trang_Thai = ?
         WHERE Ma_Thuc_Pham = ?'
    )->execute([$groupId, $name, $unit, $standardGrams, $calories, $protein, $carb, $fat, $coachNote ?: null, $imageUrl, $active, $id]);

    json_ok(['message' => 'Đã cập nhật món ăn thành công!']);
}

if ($method === 'DELETE') {
    $id = (int)($_GET['id'] ?? ($body['id'] ?? 0));
    $mode = strtolower(trim((string)($_GET['mode'] ?? ($body['mode'] ?? 'hide'))));
    if ($id <= 0) json_error('Thiếu mã món ăn cần xử lý.', 422);

    $existing = $pdo->prepare('SELECT Ma_Nguoi_Dung, La_Mon_Tuy_Chinh FROM Thuc_Pham WHERE Ma_Thuc_Pham = ?');
    $existing->execute([$id]);
    $row = $existing->fetch();
    if (!$row) json_error('Không tìm thấy món ăn.', 404);

    $isOwnerCustom = ((int)$row['La_Mon_Tuy_Chinh'] === 1 && (int)$row['Ma_Nguoi_Dung'] === $user['id']);
    $canDel = ($user['role'] === 'admin') || $isOwnerCustom;
    if (!$canDel) json_error('Chỉ Quản trị viên (Admin) mới có quyền xóa/ẩn món chuẩn hoặc món của tài khoản khác.', 403);

    if ($mode === 'hard') {
        // Safe hard delete: Chi_Tiet_Bua_An keeps snapshot name/kcal/macros & FK uses ON DELETE SET NULL
        $pdo->prepare('DELETE FROM Thuc_Pham WHERE Ma_Thuc_Pham = ?')->execute([$id]);
        json_ok(['message' => 'Đã xóa vĩnh viễn món ăn khỏi cơ sở dữ liệu (nhật ký bữa ăn cũ của người dùng vẫn được giữ nguyên)!']);
    }

    $pdo->prepare('UPDATE Thuc_Pham SET Trang_Thai = 0 WHERE Ma_Thuc_Pham = ?')->execute([$id]);
    json_ok(['message' => 'Đã ẩn món ăn khỏi danh sách tìm kiếm (có thể Khôi phục lại bất cứ lúc nào).']);
}

json_error('Phương thức không được hỗ trợ.', 405);
