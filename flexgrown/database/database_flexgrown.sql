-- =============================================================================
-- FLEXGROWN – CƠ SỞ DỮ LIỆU CHÍNH THỨC (MySQL 8.0+ / MariaDB 10.6+)
-- Đồng bộ với: Nghiệp vụ đặc tả FlexGrown.docx (17 thực thể 3NF) & ERD.drawio
-- Môi trường: WampServer (phpMyAdmin Import)
-- =============================================================================

CREATE DATABASE IF NOT EXISTS `flexgrown_db`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `flexgrown_db`;

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Xóa bảng cũ theo thứ tự phụ thuộc (an toàn khi re-import)
DROP TABLE IF EXISTS `Lich_Su_Email_He_Thong`;
DROP TABLE IF EXISTS `Xac_Thuc_Email`;
DROP TABLE IF EXISTS `Anh_Tien_Do`;
DROP TABLE IF EXISTS `So_Do_Co_The`;
DROP TABLE IF EXISTS `Thuc_Don_Goi_Y`;
DROP TABLE IF EXISTS `Tham_So_He_Thong`;
DROP TABLE IF EXISTS `Thong_Ke_Tien_Do`;
DROP TABLE IF EXISTS `Chi_Tiet_Tap_Luyen`;
DROP TABLE IF EXISTS `Nhat_Ky_Tap_Luyen`;
DROP TABLE IF EXISTS `Bai_Tap`;
DROP TABLE IF EXISTS `Nhom_Co`;
DROP TABLE IF EXISTS `Cau_Hinh_Nhac_Nuoc`;
DROP TABLE IF EXISTS `Nhat_Ky_Nuoc_Uong`;
DROP TABLE IF EXISTS `Loai_Nuoc`;
DROP TABLE IF EXISTS `Chi_Tiet_Bua_An`;
DROP TABLE IF EXISTS `Nhat_Ky_An_Uong`;
DROP TABLE IF EXISTS `Thuc_Pham`;
DROP TABLE IF EXISTS `Nhom_Thuc_Pham`;
DROP TABLE IF EXISTS `Muc_Tieu_The_Hinh`;
DROP TABLE IF EXISTS `Ho_So_Sinh_Trac_Hoc`;
DROP TABLE IF EXISTS `Ma_Thanh_Vien_Coach`;
DROP TABLE IF EXISTS `Nguoi_Dung`;
DROP TABLE IF EXISTS `Vai_Tro`;

SET FOREIGN_KEY_CHECKS = 1;

-- -----------------------------------------------------------------------------
-- 1. Vai_Tro (FR01, FR21, NFR03)
-- -----------------------------------------------------------------------------
CREATE TABLE `Vai_Tro` (
  `Ma_Vai_Tro` INT NOT NULL AUTO_INCREMENT,
  `Ten_Vai_Tro` VARCHAR(30) NOT NULL,
  `Mo_Ta` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`Ma_Vai_Tro`),
  UNIQUE KEY `uk_vai_tro_ten` (`Ten_Vai_Tro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 2. Nguoi_Dung (FR01, FR21, NFR02)
-- -----------------------------------------------------------------------------
CREATE TABLE `Nguoi_Dung` (
  `Ma_Nguoi_Dung` INT NOT NULL AUTO_INCREMENT,
  `Ma_Vai_Tro` INT NOT NULL DEFAULT 1,
  `Ho_Ten` VARCHAR(120) NOT NULL,
  `Email` VARCHAR(150) NOT NULL,
  `Mat_Khau_Hash` VARCHAR(255) NOT NULL,
  `Gioi_Tinh` ENUM('Nam','Nữ') DEFAULT 'Nam',
  `Ngay_Sinh` DATE DEFAULT NULL,
  `Avatar_Url` VARCHAR(255) DEFAULT NULL,
  `Tieu_Su` VARCHAR(300) DEFAULT NULL,
  `Ma_Coach_Phu_Trach` INT DEFAULT NULL,
  `Chuyen_Mon` VARCHAR(180) DEFAULT NULL,
  `Danh_Hieu` VARCHAR(120) DEFAULT NULL,
  `Ma_Coach_Thuong` VARCHAR(40) DEFAULT NULL,
  `Gio_Chot_Ngay` TIME NOT NULL DEFAULT '22:00:00',
  `Don_Vi_Do` ENUM('metric','imperial') NOT NULL DEFAULT 'metric',
  `Ngay_Dau_Tuan` ENUM('mon','sun') NOT NULL DEFAULT 'mon',
  `Trang_Thai` TINYINT(1) NOT NULL DEFAULT 1,
  `Ngay_Tao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `Lan_Dang_Nhap_Cuoi` DATETIME DEFAULT NULL,
  PRIMARY KEY (`Ma_Nguoi_Dung`),
  UNIQUE KEY `uk_nguoi_dung_email` (`Email`),
  KEY `idx_nd_vai_tro` (`Ma_Vai_Tro`),
  KEY `idx_nd_coach` (`Ma_Coach_Phu_Trach`),
  CONSTRAINT `fk_nd_vai_tro` FOREIGN KEY (`Ma_Vai_Tro`) REFERENCES `Vai_Tro` (`Ma_Vai_Tro`),
  CONSTRAINT `fk_nd_coach` FOREIGN KEY (`Ma_Coach_Phu_Trach`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 3. Ma_Thanh_Vien_Coach (Đồng bộ với config/coach_codes.json)
-- -----------------------------------------------------------------------------
CREATE TABLE `Ma_Thanh_Vien_Coach` (
  `Ma_Code_Id` INT NOT NULL AUTO_INCREMENT,
  `Ma_Coach` VARCHAR(50) NOT NULL,
  `Mo_Ta` VARCHAR(255) DEFAULT NULL,
  `So_Lan_Toi_Da` INT NOT NULL DEFAULT 1,
  `So_Lan_Da_Dung` INT NOT NULL DEFAULT 0,
  `Trang_Thai` TINYINT(1) NOT NULL DEFAULT 1,
  `Ma_Nguoi_Dung_Su_Dung` INT DEFAULT NULL,
  `Ngay_Kich_Hoat` DATETIME DEFAULT NULL,
  `Ngay_Tao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`Ma_Code_Id`),
  UNIQUE KEY `uk_ma_coach` (`Ma_Coach`),
  KEY `idx_coach_code_user` (`Ma_Nguoi_Dung_Su_Dung`),
  CONSTRAINT `fk_coach_code_user` FOREIGN KEY (`Ma_Nguoi_Dung_Su_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 4. Ho_So_Sinh_Trac_Hoc (FR02, FR03, BR01, BR02)
-- -----------------------------------------------------------------------------
CREATE TABLE `Ho_So_Sinh_Trac_Hoc` (
  `Ma_Ho_So` INT NOT NULL AUTO_INCREMENT,
  `Ma_Nguoi_Dung` INT NOT NULL,
  `Ngay_Cap_Nhat` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `Tuoi` INT NOT NULL DEFAULT 22,
  `Chieu_Cao_Cm` DECIMAL(5,2) NOT NULL,
  `Can_Nang_Kg` DECIMAL(5,2) NOT NULL,
  `Muc_Do_Van_Dong` VARCHAR(30) NOT NULL DEFAULT 'moderate',
  `He_So_Van_Dong` DECIMAL(4,3) NOT NULL DEFAULT 1.550,
  `BMI` DECIMAL(5,2) NOT NULL,
  `Phan_Loai_BMI` VARCHAR(50) NOT NULL,
  `BMR` DECIMAL(7,2) NOT NULL,
  `TDEE` DECIMAL(7,2) NOT NULL,
  `Nuoc_Muc_Tieu_Ml` INT NOT NULL DEFAULT 2000,
  PRIMARY KEY (`Ma_Ho_So`),
  KEY `idx_ho_so_user_date` (`Ma_Nguoi_Dung`, `Ngay_Cap_Nhat`),
  CONSTRAINT `fk_ho_so_nd` FOREIGN KEY (`Ma_Nguoi_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 5. Muc_Tieu_The_Hinh (FR04, FR18, BR03)
-- -----------------------------------------------------------------------------
CREATE TABLE `Muc_Tieu_The_Hinh` (
  `Ma_Muc_Tieu` INT NOT NULL AUTO_INCREMENT,
  `Ma_Nguoi_Dung` INT NOT NULL,
  `Loai_Muc_Tieu` ENUM('GiamCan','DuyTri','TangCo') NOT NULL DEFAULT 'DuyTri',
  `Can_Nang_Muc_Tieu` DECIMAL(5,2) NOT NULL,
  `Toc_Do_Kg_Tuan` DECIMAL(3,2) NOT NULL DEFAULT 0.50,
  `Calo_Muc_Tieu` DECIMAL(7,2) NOT NULL,
  `Ty_Le_Protein` DECIMAL(4,1) NOT NULL DEFAULT 30.0,
  `Ty_Le_Carb` DECIMAL(4,1) NOT NULL DEFAULT 45.0,
  `Ty_Le_Fat` DECIMAL(4,1) NOT NULL DEFAULT 25.0,
  `Ngay_Bat_Dau` DATE NOT NULL,
  `Trang_Thai` TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`Ma_Muc_Tieu`),
  KEY `idx_muc_tieu_nd` (`Ma_Nguoi_Dung`, `Trang_Thai`),
  CONSTRAINT `fk_muc_tieu_nd` FOREIGN KEY (`Ma_Nguoi_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 6. Nhom_Thuc_Pham & 7. Thuc_Pham (FR05, FR06, FR19, BR04)
-- -----------------------------------------------------------------------------
CREATE TABLE `Nhom_Thuc_Pham` (
  `Ma_Nhom_TP` INT NOT NULL AUTO_INCREMENT,
  `Ten_Nhom_TP` VARCHAR(80) NOT NULL,
  `Mo_Ta` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`Ma_Nhom_TP`),
  UNIQUE KEY `uk_nhom_tp` (`Ten_Nhom_TP`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `Thuc_Pham` (
  `Ma_Thuc_Pham` INT NOT NULL AUTO_INCREMENT,
  `Ma_Nhom_TP` INT NOT NULL,
  `Ma_Nguoi_Dung` INT DEFAULT NULL,
  `Ten_Thuc_Pham` VARCHAR(160) NOT NULL,
  `Don_Vi_Tinh` VARCHAR(60) NOT NULL DEFAULT '100g',
  `Khoi_Luong_Chuan_G` DECIMAL(6,1) NOT NULL DEFAULT 100.0,
  `Calo` DECIMAL(7,2) NOT NULL DEFAULT 0.00,
  `Protein_G` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `Carb_G` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `Fat_G` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `La_Mon_Tuy_Chinh` TINYINT(1) NOT NULL DEFAULT 0,
  `Ghi_Chu_Coach` VARCHAR(255) DEFAULT NULL,
  `Url_Hinh_Anh` VARCHAR(255) DEFAULT NULL,
  `Trang_Thai` TINYINT(1) NOT NULL DEFAULT 1,
  `Ngay_Tao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`Ma_Thuc_Pham`),
  KEY `idx_tp_nhom` (`Ma_Nhom_TP`),
  KEY `idx_tp_nd` (`Ma_Nguoi_Dung`),
  KEY `idx_tp_ten` (`Ten_Thuc_Pham`),
  CONSTRAINT `fk_tp_nhom` FOREIGN KEY (`Ma_Nhom_TP`) REFERENCES `Nhom_Thuc_Pham` (`Ma_Nhom_TP`),
  CONSTRAINT `fk_tp_nd` FOREIGN KEY (`Ma_Nguoi_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 8. Nhat_Ky_An_Uong & 9. Chi_Tiet_Bua_An (FR07, FR08)
-- -----------------------------------------------------------------------------
CREATE TABLE `Nhat_Ky_An_Uong` (
  `Ma_Nhat_Ky_An` INT NOT NULL AUTO_INCREMENT,
  `Ma_Nguoi_Dung` INT NOT NULL,
  `Ngay_An` DATE NOT NULL,
  `Loai_Bua` ENUM('Sang','Trua','Toi','Phu') NOT NULL,
  `Tong_Calo_Bua` DECIMAL(7,2) NOT NULL DEFAULT 0.00,
  `Ghi_Chu` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`Ma_Nhat_Ky_An`),
  UNIQUE KEY `uk_nka_user_date_meal` (`Ma_Nguoi_Dung`, `Ngay_An`, `Loai_Bua`),
  CONSTRAINT `fk_nka_nd` FOREIGN KEY (`Ma_Nguoi_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `Chi_Tiet_Bua_An` (
  `Ma_CT_Bua_An` INT NOT NULL AUTO_INCREMENT,
  `Ma_Nhat_Ky_An` INT NOT NULL,
  `Ma_Thuc_Pham` INT DEFAULT NULL,
  `Ten_Mon_Ghi_Nhan` VARCHAR(180) NOT NULL,
  `Don_Vi_Hien_Thi` VARCHAR(60) NOT NULL DEFAULT '1 khẩu phần',
  `So_Luong` DECIMAL(6,2) NOT NULL DEFAULT 1.00,
  `Khoi_Luong_Gram` DECIMAL(7,1) DEFAULT NULL,
  `Calo_Quy_Doi` DECIMAL(7,2) NOT NULL DEFAULT 0.00,
  `Protein_G` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `Carb_G` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `Fat_G` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `Nguon_Ghi` ENUM('search','ai_image','ai_camera','custom') NOT NULL DEFAULT 'search',
  `Thoi_Gian_Ghi` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`Ma_CT_Bua_An`),
  KEY `idx_ctba_nka` (`Ma_Nhat_Ky_An`),
  KEY `idx_ctba_tp` (`Ma_Thuc_Pham`),
  CONSTRAINT `fk_ctba_nka` FOREIGN KEY (`Ma_Nhat_Ky_An`) REFERENCES `Nhat_Ky_An_Uong` (`Ma_Nhat_Ky_An`) ON DELETE CASCADE,
  CONSTRAINT `fk_ctba_tp` FOREIGN KEY (`Ma_Thuc_Pham`) REFERENCES `Thuc_Pham` (`Ma_Thuc_Pham`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 10. Loai_Nuoc, 11. Nhat_Ky_Nuoc_Uong & 12. Cau_Hinh_Nhac_Nuoc (FR09–FR11)
-- -----------------------------------------------------------------------------
CREATE TABLE `Loai_Nuoc` (
  `Ma_Loai_Nuoc` INT NOT NULL AUTO_INCREMENT,
  `Ten_Loai_Nuoc` VARCHAR(100) NOT NULL,
  `So_Calo_Moi_100ml` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `Trang_Thai` TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`Ma_Loai_Nuoc`),
  UNIQUE KEY `uk_loai_nuoc_ten` (`Ten_Loai_Nuoc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `Nhat_Ky_Nuoc_Uong` (
  `Ma_Nhat_Ky_Nuoc` INT NOT NULL AUTO_INCREMENT,
  `Ma_Nguoi_Dung` INT NOT NULL,
  `Ma_Loai_Nuoc` INT NOT NULL,
  `Ngay_Uong` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `Luong_Nuoc_Ml` INT NOT NULL,
  `Calo_Nuoc` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`Ma_Nhat_Ky_Nuoc`),
  KEY `idx_nkn_nd_date` (`Ma_Nguoi_Dung`, `Ngay_Uong`),
  KEY `idx_nkn_loai` (`Ma_Loai_Nuoc`),
  CONSTRAINT `fk_nkn_nd` FOREIGN KEY (`Ma_Nguoi_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE,
  CONSTRAINT `fk_nkn_loai` FOREIGN KEY (`Ma_Loai_Nuoc`) REFERENCES `Loai_Nuoc` (`Ma_Loai_Nuoc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `Cau_Hinh_Nhac_Nuoc` (
  `Ma_Cau_Hinh` INT NOT NULL AUTO_INCREMENT,
  `Ma_Nguoi_Dung` INT NOT NULL,
  `Gio_Bat_Dau` TIME NOT NULL DEFAULT '07:00:00',
  `Gio_Ket_Thuc` TIME NOT NULL DEFAULT '21:30:00',
  `Chu_Ky_Phut` INT NOT NULL DEFAULT 90,
  `Trang_Thai_Bat` TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`Ma_Cau_Hinh`),
  UNIQUE KEY `uk_nhac_nuoc_nd` (`Ma_Nguoi_Dung`),
  CONSTRAINT `fk_nhac_nuoc_nd` FOREIGN KEY (`Ma_Nguoi_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 13. Nhom_Co & 14. Bai_Tap (FR12, FR20)
-- -----------------------------------------------------------------------------
CREATE TABLE `Nhom_Co` (
  `Ma_Nhom_Co` INT NOT NULL AUTO_INCREMENT,
  `Ten_Nhom_Co` VARCHAR(80) NOT NULL,
  `Mo_Ta` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`Ma_Nhom_Co`),
  UNIQUE KEY `uk_nhom_co` (`Ten_Nhom_Co`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `Bai_Tap` (
  `Ma_Bai_Tap` INT NOT NULL AUTO_INCREMENT,
  `Ma_Code_BT` VARCHAR(30) DEFAULT NULL,
  `Ma_Nhom_Co` INT NOT NULL,
  `Ten_Bai_Tap` VARCHAR(160) NOT NULL,
  `Muc_Tieu_Phu_Hop` VARCHAR(255) NOT NULL DEFAULT 'Tăng cơ, Duy trì sức khỏe',
  `Nhom_Do_Tuoi` VARCHAR(100) NOT NULL DEFAULT '16-25,26-35,36-50',
  `Do_Tuoi_Min` INT NOT NULL DEFAULT 16,
  `Do_Tuoi_Max` INT NOT NULL DEFAULT 50,
  `Do_Kho` ENUM('Dễ','Trung bình','Khó') NOT NULL DEFAULT 'Trung bình',
  `Dung_Cu` VARCHAR(180) NOT NULL DEFAULT 'Không cần',
  `Chi_So_METs` DECIMAL(4,2) NOT NULL DEFAULT 5.00,
  `La_Bodyweight` TINYINT(1) NOT NULL DEFAULT 0,
  `Mo_Ta` TEXT DEFAULT NULL,
  `Huong_Dan_Json` TEXT DEFAULT NULL,
  `Luu_Y` TEXT DEFAULT NULL,
  `Url_Hinh_Anh` VARCHAR(255) DEFAULT NULL,
  `Motion_Key` VARCHAR(60) DEFAULT NULL,
  `Baki_Review_Json` TEXT DEFAULT NULL,
  `Nguoi_Tao_Id` INT DEFAULT NULL,
  `Trang_Thai` TINYINT(1) NOT NULL DEFAULT 1,
  `Ngay_Tao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`Ma_Bai_Tap`),
  UNIQUE KEY `uk_bt_code` (`Ma_Code_BT`),
  KEY `idx_bt_nhom_co` (`Ma_Nhom_Co`),
  CONSTRAINT `fk_bt_nhom_co` FOREIGN KEY (`Ma_Nhom_Co`) REFERENCES `Nhom_Co` (`Ma_Nhom_Co`),
  CONSTRAINT `fk_bt_nguoi_tao` FOREIGN KEY (`Nguoi_Tao_Id`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 15. Nhat_Ky_Tap_Luyen & 16. Chi_Tiet_Tap_Luyen (FR13, FR14, BR07)
-- -----------------------------------------------------------------------------
CREATE TABLE `Nhat_Ky_Tap_Luyen` (
  `Ma_Buoi_Tap` INT NOT NULL AUTO_INCREMENT,
  `Ma_Nguoi_Dung` INT NOT NULL,
  `Ngay_Tap` DATE NOT NULL,
  `Tong_Thoi_Luong_Phut` INT NOT NULL DEFAULT 0,
  `Tong_Calo_Tieu_Hao` DECIMAL(7,2) NOT NULL DEFAULT 0.00,
  `Ghi_Chu` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`Ma_Buoi_Tap`),
  UNIQUE KEY `uk_nktl_user_date` (`Ma_Nguoi_Dung`, `Ngay_Tap`),
  CONSTRAINT `fk_nktl_nd` FOREIGN KEY (`Ma_Nguoi_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `Chi_Tiet_Tap_Luyen` (
  `Ma_CT_Tap` INT NOT NULL AUTO_INCREMENT,
  `Ma_Buoi_Tap` INT NOT NULL,
  `Ma_Bai_Tap` INT NOT NULL,
  `So_Set` INT NOT NULL DEFAULT 3,
  `So_Rep` INT NOT NULL DEFAULT 10,
  `Muc_Ta_Kg` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `Thoi_Luong_Phut` DECIMAL(6,2) NOT NULL DEFAULT 20.00,
  `Total_Volume_Kg` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `He_So_Cuong_Do` DECIMAL(5,3) NOT NULL DEFAULT 1.000,
  `Calo_Tieu_Hao` DECIMAL(7,2) NOT NULL DEFAULT 0.00,
  `Ghi_Chu` VARCHAR(255) DEFAULT NULL,
  `Thoi_Gian_Ghi` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`Ma_CT_Tap`),
  KEY `idx_cttl_buoi` (`Ma_Buoi_Tap`),
  KEY `idx_cttl_bt` (`Ma_Bai_Tap`),
  CONSTRAINT `fk_cttl_buoi` FOREIGN KEY (`Ma_Buoi_Tap`) REFERENCES `Nhat_Ky_Tap_Luyen` (`Ma_Buoi_Tap`) ON DELETE CASCADE,
  CONSTRAINT `fk_cttl_bt` FOREIGN KEY (`Ma_Bai_Tap`) REFERENCES `Bai_Tap` (`Ma_Bai_Tap`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 17. Thong_Ke_Tien_Do (FR15–FR18 + Chốt ngày In/Out)
-- -----------------------------------------------------------------------------
CREATE TABLE `Thong_Ke_Tien_Do` (
  `Ma_Thong_Ke` INT NOT NULL AUTO_INCREMENT,
  `Ma_Nguoi_Dung` INT NOT NULL,
  `Ngay_Ghi_Nhan` DATE NOT NULL,
  `Can_Nang_Ghi_Nhan` DECIMAL(5,2) DEFAULT NULL,
  `Tong_Calo_Nap` DECIMAL(7,2) NOT NULL DEFAULT 0.00,
  `Tong_Calo_Nuoc` DECIMAL(7,2) NOT NULL DEFAULT 0.00,
  `TDEE_Nen` DECIMAL(7,2) NOT NULL DEFAULT 0.00,
  `Tong_Calo_Tap_Luyen` DECIMAL(7,2) NOT NULL DEFAULT 0.00,
  `Tong_Calo_Tieu_Hao` DECIMAL(7,2) NOT NULL DEFAULT 0.00,
  `Chenh_Lech_Calo` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  `Tong_Protein_G` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `Tong_Carb_G` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `Tong_Fat_G` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `Tong_Nuoc_Ml` INT NOT NULL DEFAULT 0,
  `Gio_Chot_Ngay` TIME NOT NULL DEFAULT '22:00:00',
  `Da_Chot_Ngay` TINYINT(1) NOT NULL DEFAULT 0,
  `Thoi_Diem_Chot` DATETIME DEFAULT NULL,
  `Nhan_Xet_Ngay` TEXT DEFAULT NULL,
  PRIMARY KEY (`Ma_Thong_Ke`),
  UNIQUE KEY `uk_tktd_user_date` (`Ma_Nguoi_Dung`, `Ngay_Ghi_Nhan`),
  CONSTRAINT `fk_tktd_nd` FOREIGN KEY (`Ma_Nguoi_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 18. Tham_So_He_Thong (FR21)
-- -----------------------------------------------------------------------------
CREATE TABLE `Tham_So_He_Thong` (
  `Ma_Tham_So` INT NOT NULL AUTO_INCREMENT,
  `Ten_Tham_So` VARCHAR(80) NOT NULL,
  `Gia_Tri` VARCHAR(255) NOT NULL,
  `Mo_Ta` VARCHAR(255) DEFAULT NULL,
  `Ngay_Cap_Nhat` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`Ma_Tham_So`),
  UNIQUE KEY `uk_tham_so_ten` (`Ten_Tham_So`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 19. Thuc_Don_Goi_Y (Cho Coach/PT biên soạn thực đơn gợi ý trong phạm vi ĐACN)
-- -----------------------------------------------------------------------------
CREATE TABLE `Thuc_Don_Goi_Y` (
  `Ma_Thuc_Don` INT NOT NULL AUTO_INCREMENT,
  `Ma_Coach` INT NOT NULL,
  `Ten_Thuc_Don` VARCHAR(160) NOT NULL,
  `Muc_Tieu` ENUM('GiamCan','DuyTri','TangCo') NOT NULL DEFAULT 'DuyTri',
  `Tong_Calo_Du_Kien` INT NOT NULL DEFAULT 2000,
  `Mo_Ta` TEXT DEFAULT NULL,
  `Chi_Tiet_Json` TEXT DEFAULT NULL,
  `Trang_Thai` TINYINT(1) NOT NULL DEFAULT 1,
  `Ngay_Tao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`Ma_Thuc_Don`),
  KEY `idx_td_coach` (`Ma_Coach`),
  CONSTRAINT `fk_td_coach` FOREIGN KEY (`Ma_Coach`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 20. So_Do_Co_The (Theo dõi số đo cơ thể chi tiết trong mục Bạn & Cài đặt)
-- -----------------------------------------------------------------------------
CREATE TABLE `So_Do_Co_The` (
  `Ma_So_Do` INT NOT NULL AUTO_INCREMENT,
  `Ma_Nguoi_Dung` INT NOT NULL,
  `Ngay_Do` DATE NOT NULL,
  `Phan_Tram_Mo` DECIMAL(4,1) DEFAULT NULL,
  `Vong_Co_Cm` DECIMAL(5,1) DEFAULT NULL,
  `Vai_Cm` DECIMAL(5,1) DEFAULT NULL,
  `Nguc_Cm` DECIMAL(5,1) DEFAULT NULL,
  `Vong_Eo_Cm` DECIMAL(5,1) DEFAULT NULL,
  `Hong_Cm` DECIMAL(5,1) DEFAULT NULL,
  `Bap_Tay_Trai_Cm` DECIMAL(5,1) DEFAULT NULL,
  `Bap_Tay_Phai_Cm` DECIMAL(5,1) DEFAULT NULL,
  `Dui_Trai_Cm` DECIMAL(5,1) DEFAULT NULL,
  `Dui_Phai_Cm` DECIMAL(5,1) DEFAULT NULL,
  `Bap_Chan_Cm` DECIMAL(5,1) DEFAULT NULL,
  `Ghi_Chu` VARCHAR(255) DEFAULT NULL,
  `Ngay_Tao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`Ma_So_Do`),
  KEY `idx_sdct_user_date` (`Ma_Nguoi_Dung`, `Ngay_Do`),
  CONSTRAINT `fk_sdct_nd` FOREIGN KEY (`Ma_Nguoi_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 21. Anh_Tien_Do (Ảnh thay đổi vóc dáng theo thời gian)
-- -----------------------------------------------------------------------------
CREATE TABLE `Anh_Tien_Do` (
  `Ma_Anh` INT NOT NULL AUTO_INCREMENT,
  `Ma_Nguoi_Dung` INT NOT NULL,
  `Url_Anh` VARCHAR(255) NOT NULL,
  `Ngay_Chup` DATE NOT NULL,
  `Can_Nang_Kg` DECIMAL(5,2) DEFAULT NULL,
  `Ghi_Chu` VARCHAR(255) DEFAULT NULL,
  `Ngay_Tao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`Ma_Anh`),
  KEY `idx_atd_user_date` (`Ma_Nguoi_Dung`, `Ngay_Chup`),
  CONSTRAINT `fk_atd_nd` FOREIGN KEY (`Ma_Nguoi_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 22. Xac_Thuc_Email (Xác thực OTP / Link qua Email khi Xóa tài khoản hoặc Quên mật khẩu)
-- -----------------------------------------------------------------------------
CREATE TABLE `Xac_Thuc_Email` (
  `Ma_Xac_Thuc` INT NOT NULL AUTO_INCREMENT,
  `Ma_Nguoi_Dung` INT NOT NULL,
  `Email` VARCHAR(150) NOT NULL,
  `Loai_Yeu_Cau` ENUM('delete_account','reset_password') NOT NULL DEFAULT 'delete_account',
  `Ma_OTP` VARCHAR(10) NOT NULL,
  `Token_Hash` VARCHAR(128) NOT NULL,
  `Het_Han_Luc` DATETIME NOT NULL,
  `Da_Su_Dung` TINYINT(1) NOT NULL DEFAULT 0,
  `Ngay_Tao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`Ma_Xac_Thuc`),
  KEY `idx_xte_user` (`Ma_Nguoi_Dung`, `Loai_Yeu_Cau`),
  KEY `idx_xte_token` (`Token_Hash`),
  CONSTRAINT `fk_xte_nd` FOREIGN KEY (`Ma_Nguoi_Dung`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 23. Lich_Su_Email_He_Thong (Lưu nhật ký email xác thực & thông báo xóa tài khoản từ Admin)
-- -----------------------------------------------------------------------------
CREATE TABLE `Lich_Su_Email_He_Thong` (
  `Ma_Email` INT NOT NULL AUTO_INCREMENT,
  `Email_Nhan` VARCHAR(150) NOT NULL,
  `Ten_Nguoi_Nhan` VARCHAR(120) DEFAULT NULL,
  `Loai_Email` VARCHAR(40) NOT NULL,
  `Tieu_De` VARCHAR(220) NOT NULL,
  `Noi_Dung_Html` MEDIUMTEXT NOT NULL,
  `Ly_Do` TEXT DEFAULT NULL,
  `Trang_Thai_Gui` VARCHAR(30) NOT NULL DEFAULT 'local_outbox',
  `Chi_Tiet_Loi` VARCHAR(255) DEFAULT NULL,
  `Nguoi_Thuc_Hien_Id` INT DEFAULT NULL,
  `Ngay_Gui` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`Ma_Email`),
  KEY `idx_lse_email` (`Email_Nhan`, `Ngay_Gui`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 24. Lich_Su_Hoat_Dong (Ghi nhật ký hoạt động trên web của Coach và User cho Admin theo dõi)
-- -----------------------------------------------------------------------------
CREATE TABLE `Lich_Su_Hoat_Dong` (
  `Ma_Hoat_Dong` INT NOT NULL AUTO_INCREMENT,
  `Ma_Nguoi_Dung` INT DEFAULT NULL,
  `Ho_Ten` VARCHAR(120) NOT NULL,
  `Email` VARCHAR(150) NOT NULL,
  `Vai_Tro` VARCHAR(20) NOT NULL DEFAULT 'user',
  `Nhom_Hoat_Dong` VARCHAR(40) NOT NULL,
  `Hanh_Dong` VARCHAR(80) NOT NULL,
  `Mo_Ta` VARCHAR(255) NOT NULL,
  `Dia_Chi_IP` VARCHAR(45) DEFAULT NULL,
  `Thoi_Gian` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`Ma_Hoat_Dong`),
  KEY `idx_lshd_time` (`Thoi_Gian`),
  KEY `idx_lshd_role_time` (`Vai_Tro`, `Thoi_Gian`),
  KEY `idx_lshd_user_time` (`Ma_Nguoi_Dung`, `Thoi_Gian`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 25. Danh_Gia_Coach (Đánh giá sao, bình luận, ảnh review Coach từ User & Coach khác -> BXH Coach)
-- -----------------------------------------------------------------------------
CREATE TABLE `Danh_Gia_Coach` (
  `Ma_Danh_Gia` INT NOT NULL AUTO_INCREMENT,
  `Ma_Coach` INT NOT NULL,
  `Ma_Nguoi_Danh_Gia` INT NOT NULL,
  `So_Sao` TINYINT NOT NULL,
  `Tieu_De` VARCHAR(160) DEFAULT NULL,
  `Noi_Dung` TEXT NOT NULL,
  `Tags_Json` VARCHAR(255) DEFAULT NULL,
  `Url_Anh` VARCHAR(255) DEFAULT NULL,
  `Ngay_Tao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `Ngay_Cap_Nhat` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`Ma_Danh_Gia`),
  KEY `idx_dgc_coach` (`Ma_Coach`, `Ngay_Tao`),
  KEY `idx_dgc_author` (`Ma_Nguoi_Danh_Gia`),
  CONSTRAINT `fk_dgc_coach` FOREIGN KEY (`Ma_Coach`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE,
  CONSTRAINT `fk_dgc_author` FOREIGN KEY (`Ma_Nguoi_Danh_Gia`) REFERENCES `Nguoi_Dung` (`Ma_Nguoi_Dung`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
-- SEED DATA MẪU CHUẨN CHO ĐỒ ÁN CHUYÊN NGÀNH FLEXGROWN
-- =============================================================================

-- 1. Vai trò (3 thực thể)
INSERT INTO `Vai_Tro` (`Ma_Vai_Tro`, `Ten_Vai_Tro`, `Mo_Ta`) VALUES
(1, 'user',  'Người dùng / Gymer theo dõi chỉ số, dinh dưỡng, nước và tập luyện'),
(2, 'coach', 'Huấn luyện viên / PT biên soạn bài tập, thực đơn mẫu và xem tiến độ học viên'),
(3, 'admin', 'Ban Quản trị hệ thống, quản lý tài khoản, mã Coach và danh mục chuẩn');

-- 2. Bộ 4 Tài khoản Test (Mật khẩu đã băm bằng PHP PASSWORD_BCRYPT)
--    Admin : admin@flexgrown.vn      / Admin@123
--    Coach1: coach.minh@flexgrown.vn / Coach@123
--    Coach2: coach.lan@flexgrown.vn  / Coach@123
--    User  : user@flexgrown.vn       / User@123
INSERT INTO `Nguoi_Dung` (`Ma_Nguoi_Dung`, `Ma_Vai_Tro`, `Ho_Ten`, `Email`, `Mat_Khau_Hash`, `Gioi_Tinh`, `Ngay_Sinh`, `Ma_Coach_Phu_Trach`, `Chuyen_Mon`, `Gio_Chot_Ngay`, `Trang_Thai`) VALUES
(1, 3, 'Admin FlexGrown',        'admin@flexgrown.vn',      '$2y$10$FrIb3gWQvMiX29f12/I7GucefeJuG51k.HYdbFMy4f6W4L1LAVJNW', 'Nam', '1998-01-01', NULL, 'Quản trị hệ thống', '22:00:00', 1),
(2, 2, 'HLV Trần Quang Minh',    'coach.minh@flexgrown.vn', '$2y$10$aRw0qn7BAQYmZLg2u.ujoeNV/W5QPm.XF29hFBlUfB14R/AmoPPNO', 'Nam', '1995-05-14', NULL, 'Sức mạnh & Tăng cơ (Hypertrophy)', '22:00:00', 1),
(3, 2, 'HLV Lê Thu Lan',         'coach.lan@flexgrown.vn',  '$2y$10$aRw0qn7BAQYmZLg2u.ujoeNV/W5QPm.XF29hFBlUfB14R/AmoPPNO', 'Nữ',  '1997-08-22', NULL, 'Giảm mỡ & Dinh dưỡng Việt Nam', '22:00:00', 1),
(4, 1, 'Nguyễn Nhật Hoàng',      'user@flexgrown.vn',       '$2y$10$75UeltN0KhSfyPpFEokk7u3vxZhZY456HNCWEvUO6jx3m9A9xdCQi', 'Nam', '2004-06-15', 2,    NULL, '22:00:00', 1);

-- 3. Mã thành viên Coach (đồng bộ với config/coach_codes.json)
INSERT INTO `Ma_Thanh_Vien_Coach` (`Ma_Coach`, `Mo_Ta`, `So_Lan_Toi_Da`, `So_Lan_Da_Dung`, `Trang_Thai`, `Ma_Nguoi_Dung_Su_Dung`, `Ngay_Kich_Hoat`) VALUES
('FG-COACH-2026-01', 'Mã HLV chính thức #1 – Trần Quang Minh', 1, 1, 1, 2, NOW()),
('FG-COACH-2026-02', 'Mã HLV chính thức #2 – Lê Thu Lan', 1, 1, 1, 3, NOW()),
('FG-COACH-2026-03', 'Mã Coach mới (chưa sử dụng) – Test đăng ký Coach #1', 1, 0, 1, NULL, NULL),
('FG-COACH-2026-04', 'Mã Coach mới (chưa sử dụng) – Test đăng ký Coach #2', 1, 0, 1, NULL, NULL),
('FG-COACH-2026-05', 'Mã Coach mới (chưa sử dụng) – Test đăng ký / nâng cấp Coach #3', 1, 0, 1, NULL, NULL),
('FG-PT-STU-2026',   'Mã Coach dùng nhiều lần cho buổi chấm / demo Đồ án Chuyên ngành STU', 50, 0, 1, NULL, NULL),
('FG-COACH-DEMO',    'Mã Coach Demo nhanh (dùng nhiều lần)', 50, 0, 1, NULL, NULL);

-- 4. Tham số hệ thống
INSERT INTO `Tham_So_He_Thong` (`Ten_Tham_So`, `Gia_Tri`, `Mo_Ta`) VALUES
('DEFAULT_WATER_ML', '2000', 'Định mức nước khuyến nghị mặc định khi chưa có cân nặng (BR01)'),
('DEFAULT_DAY_CUTOFF', '22:00', 'Khung giờ chốt tổng kết ngày mặc định'),
('SAFE_DEFICIT_MAX', '700', 'Ngưỡng thâm hụt calo tối đa an toàn mỗi ngày (BR03)'),
('SAFE_SURPLUS_MAX', '500', 'Ngưỡng thặng dư calo tối đa khuyến nghị mỗi ngày (BR03)');

-- 5. Nhóm cơ (11 nhóm khớp với data.js)
INSERT INTO `Nhom_Co` (`Ma_Nhom_Co`, `Ten_Nhom_Co`, `Mo_Ta`) VALUES
(1,  'Ngực', 'Cơ ngực lớn, ngực trên, ngực dưới'),
(2,  'Lưng', 'Cơ xô (lats), lưng giữa, lưng dưới'),
(3,  'Vai', 'Cơ vai trước, vai giữa, vai sau'),
(4,  'Tay trước (Biceps)', 'Cơ nhị đầu cánh tay'),
(5,  'Tay sau (Triceps)', 'Cơ tam đầu cánh tay'),
(6,  'Bụng (Core)', 'Cơ bụng thẳng, liên sườn và lõi core'),
(7,  'Chân trước (Quads)', 'Cơ tứ đầu đùi'),
(8,  'Chân sau (Hamstrings)', 'Cơ gân kheo sau đùi'),
(9,  'Mông (Glutes)', 'Cơ mông lớn và mông nhỡ'),
(10, 'Bắp chân (Calves)', 'Cơ bụng chân và cơ dép'),
(11, 'Toàn thân', 'Bài tập phối hợp toàn thân, Cardio & Yoga');

-- 6. Toàn bộ 18 bài tập chuẩn (giữ nguyên hình ảnh, hướng dẫn, motion_key & Baki Review từ data.js)
INSERT INTO `Bai_Tap`
(`Ma_Code_BT`, `Ma_Nhom_Co`, `Ten_Bai_Tap`, `Muc_Tieu_Phu_Hop`, `Nhom_Do_Tuoi`, `Do_Tuoi_Min`, `Do_Tuoi_Max`, `Do_Kho`, `Dung_Cu`, `Chi_So_METs`, `La_Bodyweight`, `Mo_Ta`, `Huong_Dan_Json`, `Luu_Y`, `Url_Hinh_Anh`, `Motion_Key`, `Baki_Review_Json`, `Nguoi_Tao_Id`, `Trang_Thai`) VALUES
('bt001', 1, 'Bench Press (Đẩy ngực tạ đòn)', 'Tăng cơ, Tăng sức bền', '16-25,26-35,36-50', 16, 50, 'Trung bình', 'Ghế tạ, Thanh đòn, Đĩa tạ', 6.00, 0,
 'Bài tập cơ bản phát triển cơ ngực, cơ vai trước và cơ tam đầu.',
 '["Nằm ngửa trên ghế tạ, chân đặt vững trên sàn.","Nắm thanh đòn rộng hơn vai, hạ từ từ xuống ngực.","Đẩy thanh đòn lên cho đến khi tay duỗi thẳng.","Giữ hơi thở: hít vào khi hạ, thở ra khi đẩy.","Thực hiện 3–4 set × 8–12 reps."]',
 'Luôn có người hỗ trợ (spotter) khi tập nặng. Giữ lưng dưới áp sát ghế.',
 '../assets/images/exercises/bench-press.jpg', 'benchpress',
 '{"modelName":"Baki Hanma (Combat & Power Stance)","focusNote":"Baki minh họa trục đẩy ổn định, khóa bả vai và kiểm soát nhịp hạ thanh đòn không nảy ngực.","tempo":"Hạ 2s – Chạm nhẹ 0.5s – Đẩy 1s","commonMistake":"Bật hông hoặc nảy thanh đòn trên xương ức khi đẩy nặng."}', 2, 1),

('bt002', 7, 'Squat (Gánh tạ)', 'Tăng cơ, Tăng sức bền, Giảm mỡ', '16-25,26-35,36-50', 16, 50, 'Khó', 'Rack Squat, Thanh đòn, Đĩa tạ', 6.50, 0,
 'Bài tập compound chính cho chân, phát triển quads, glutes và core.',
 '["Đặt thanh đòn lên trapezius (cơ vai-gáy), nắm thanh đòn rộng hơn vai.","Bước ra khỏi rack, hai chân rộng bằng vai, mũi chân hơi mở.","Hít vào, hạ hông xuống sâu (ít nhất song song mặt đất).","Thở ra, đẩy gót chân đứng lên, giữ lưng thẳng.","Thực hiện 4 set × 6–10 reps."]',
 'Đầu gối hướng ra ngoài theo mũi chân. Không nghiêng người về phía trước quá nhiều.',
 '../assets/images/exercises/squat.jpg', 'squat',
 '{"modelName":"Baki Hanma (Low-Center Stance)","focusNote":"Baki mô phỏng trọng tâm hạ thấp vững vàng, mũi chân mở tự nhiên và giữ lưng thẳng suốt biên độ.","tempo":"Hít vào hạ 2s – Đứng lên dứt khoát 1s","commonMistake":"Gối chụm vào trong (valgus) hoặc nhấc gót chân khi xuống sâu."}', 2, 1),

('bt003', 2, 'Deadlift (Nâng tạ đòn từ sàn)', 'Tăng cơ, Tăng sức bền', '16-25,26-35', 16, 35, 'Khó', 'Thanh đòn, Đĩa tạ', 6.00, 0,
 'Bài tập toàn thân phát triển lưng dưới, mông, gân kheo và grip.',
 '["Đứng trước thanh đòn, chân rộng bằng hông, mu bàn chân sát thanh.","Hạ hông, nắm thanh đòn rộng hơn đầu gối.","Giữ lưng thẳng, ngực ưỡn, kéo thanh đòn lên bằng cách đẩy hông về phía trước.","Đứng thẳng hoàn toàn, siết glutes ở đỉnh.","Hạ thanh đòn từ từ. Thực hiện 3–5 set × 5–8 reps."]',
 'KHÔNG bao giờ gù lưng. Coi thanh đòn là phần mở rộng của cơ thể.',
 '../assets/images/exercises/deadlift.jpg', 'deadlift',
 '{"modelName":"Baki Hanma (Hinge & Lockout Form)","focusNote":"Baki làm nổi bật tư thế siết core, giữ thanh tạ sát thân và khóa hông gọn gàng ở đỉnh.","tempo":"Gồng core – Kéo thẳng trục – Hạ có kiểm soát","commonMistake":"Cong lưng dưới hoặc giật mạnh khi thanh tạ chưa tạo lực căng."}', 2, 1),

('bt004', 3, 'Overhead Press (Đẩy vai)', 'Tăng cơ, Duy trì sức khỏe', '16-25,26-35,36-50', 16, 50, 'Trung bình', 'Thanh đòn hoặc Tạ đôi', 5.00, 0,
 'Phát triển cơ vai (deltoid) và tay sau. Tăng sức mạnh ép trên đầu.',
 '["Đứng thẳng, nắm thanh đòn ngang vai.","Đẩy thanh đòn thẳng lên trên đầu.","Duỗi tay hoàn toàn, giữ core siết chặt.","Hạ thanh đòn từ từ về vị trí ban đầu.","Thực hiện 3–4 set × 8–12 reps."]',
 'Không nghiêng lưng quá mức. Nếu mới tập, bắt đầu với tạ đôi nhẹ.',
 '../assets/images/exercises/overhead-press.jpg', 'ohpress',
 '{"modelName":"Baki Hanma (Vertical Press Stance)","focusNote":"Baki thể hiện đường đẩy thẳng đứng, siết mông-bụng để khóa thân trên không ngả sau.","tempo":"Đẩy lên 1s – Giữ đỉnh 0.5s – Hạ 2s","commonMistake":"Ưỡn lưng quá mức để đẩy tạ thay vì dùng lực vai."}', 2, 1),

('bt005', 2, 'Pull-Up (Kéo xà)', 'Tăng cơ, Tăng sức bền', '16-25,26-35', 16, 35, 'Khó', 'Xà đơn', 8.00, 1,
 'Bài tập bodyweight tuyệt vời phát triển cơ lưng rộng (lats) và biceps.',
 '["Nắm xà rộng hơn vai, lòng bàn tay úp ra ngoài.","Treo người, siết core, kéo cơ thể lên cho đến khi cằm vượt qua xà.","Giữ 1 giây ở đỉnh, hạ từ từ xuống.","Không đu đưa hay dùng lực quán tính.","Thực hiện 3–4 set × max reps."]',
 'Nếu chưa kéo được, dùng dây cao su (resistance band) hỗ trợ.',
 '../assets/images/exercises/pull-up.jpg', 'pullup',
 '{"modelName":"Baki Hanma (Upper-Back Pull Review)","focusNote":"Baki mô phỏng động tác kéo bằng nhóm cơ lưng rộng, hạn chế đung đưa thân dưới.","tempo":"Kéo lên 1.5s – Giữ đỉnh 1s – Hạ 2s","commonMistake":"Vung chân lấy đà hoặc rướn cằm quá mức."}', 2, 1),

('bt006', 4, 'Bicep Curl (Cuốn tay trước)', 'Tăng cơ, Duy trì sức khỏe', '16-25,26-35,36-50', 16, 50, 'Dễ', 'Tạ đôi hoặc Thanh EZ', 3.50, 0,
 'Bài tập cô lập cho cơ bắp tay trước, dễ thực hiện phù hợp mọi cấp độ.',
 '["Đứng thẳng, hai tay cầm tạ buông tự nhiên.","Giữ khuỷu tay sát hông, cuốn tạ lên.","Siết cơ biceps ở đỉnh, giữ 1 giây.","Hạ tạ từ từ về vị trí ban đầu.","Thực hiện 3 set × 10–15 reps."]',
 'Không đu đưa thân người. Tập trung cảm nhận cơ biceps co thắt.',
 '../assets/images/exercises/bicep-curl.jpg', 'bicepcurl',
 '{"modelName":"Baki Hanma (Arm Isolation Stance)","focusNote":"Baki giữ trục thân cố định, tập trung gập cẳng tay trọn biên độ và siết đỉnh rõ ràng.","tempo":"Cuốn lên 1s – Siết đỉnh 1s – Hạ 2s","commonMistake":"Đẩy khuỷu tay ra trước quá cao hoặc lắc người."}', 2, 1),

('bt007', 5, 'Tricep Dip (Chống đẩy song song)', 'Tăng cơ, Tăng sức bền', '16-25,26-35', 16, 35, 'Trung bình', 'Ghế / Xà kép', 5.00, 1,
 'Phát triển cơ tay sau (triceps) và phần dưới ngực.',
 '["Nắm hai thanh xà kép, nâng người lên, tay duỗi thẳng.","Hạ từ từ cho đến khi khuỷu tay tạo góc 90°.","Đẩy người lên trở lại vị trí ban đầu.","Nghiêng người về phía trước nhẹ nhàng để tăng kích thích ngực.","Thực hiện 3 set × 8–12 reps."]',
 'Nếu quá khó, thực hiện bench dip trên ghế.',
 '../assets/images/exercises/tricep-dip.jpg', 'tricepdip',
 '{"modelName":"Baki Hanma (Parallel Dip Review)","focusNote":"Baki minh họa điểm hạ khuỷu tay ~90° và đẩy lên dứt khoát không nhún vai.","tempo":"Hạ 2s – Đẩy thẳng 1s","commonMistake":"Hạ vai quá sâu gây căng khớp vai trước."}', 2, 1),

('bt008', 6, 'Plank (Chống đẩy giữ)', 'Duy trì sức khỏe, Giảm mỡ, Linh hoạt & Dẻo dai', '16-25,26-35,36-50', 16, 50, 'Dễ', 'Thảm tập', 3.80, 1,
 'Bài tập isometric tăng sức mạnh core, cải thiện tư thế.',
 '["Nằm sấp, chống hai cẳng tay xuống sàn, khuỷu tay dưới vai.","Nâng người lên, giữ cơ thể thẳng từ đầu đến gót chân.","Siết bụng, glutes, giữ hơi thở đều.","Giữ 30–60 giây, nghỉ 30 giây.","Thực hiện 3–4 set."]',
 'Không để hông rơi hoặc nâng quá cao. Nhìn xuống sàn.',
 '../assets/images/exercises/plank.jpg', 'plank',
 '{"modelName":"Baki Hanma (Core Lock Stance)","focusNote":"Baki giữ đường thẳng từ đầu – vai – hông – gót chân, siết core ổn định trong suốt thời gian giữ.","tempo":"Giữ tĩnh & thở nhịp nhàng liên tục","commonMistake":"Võng lưng dưới hoặc đẩy mông lên cao làm giảm lực vào bụng."}', 3, 1),

('bt009', 9, 'Lunge (Chùng chân)', 'Tăng cơ, Giảm mỡ, Duy trì sức khỏe', '16-25,26-35,36-50', 16, 50, 'Trung bình', 'Tạ đôi (không bắt buộc)', 5.00, 1,
 'Bài tập đơn chân phát triển mông, đùi trước và cải thiện thăng bằng.',
 '["Đứng thẳng, bước một chân về phía trước.","Hạ hông xuống cho đến khi cả hai đầu gối tạo góc 90°.","Đầu gối trước không vượt quá mũi chân.","Đẩy gót chân trước đứng lên, trở về vị trí ban đầu.","Đổi chân. Thực hiện 3 set × 10–12 reps/chân."]',
 'Giữ thân trên thẳng. Có thể cầm tạ đôi để tăng cường độ.',
 '../assets/images/exercises/lunge.jpg', 'lunge',
 '{"modelName":"Baki Hanma (Split Stance Balance)","focusNote":"Baki thể hiện bước chân giữ thăng bằng tốt, hạ trọng tâm thẳng đứng và dồn lực gót chân trước.","tempo":"Bước & hạ 1.5s – Đẩy về 1s","commonMistake":"Bước quá ngắn làm gối trước đổ vượt mũi chân nhiều."}', 3, 1),

('bt010', 11, 'Burpee (Nhảy sao)', 'Giảm mỡ, Tăng sức bền', '16-25,26-35', 16, 35, 'Khó', 'Không cần', 8.00, 1,
 'Bài tập HIIT hiệu quả nhất để đốt cháy mỡ thừa và tăng thể lực.',
 '["Đứng thẳng, hạ người xuống tư thế squat, hai tay chạm sàn.","Nhảy hai chân ra phía sau vào tư thế plank.","Thực hiện 1 cái chống đẩy (push-up).","Nhảy hai chân về phía tay, bật nhảy cao lên trời.","Thực hiện 3 set × 10–15 reps hoặc 30 giây liên tục."]',
 'Duy trì nhịp thở. Nếu mới bắt đầu, bỏ qua bước push-up.',
 '../assets/images/exercises/burpee.jpg', 'burpee',
 '{"modelName":"Baki Hanma (Explosive Conditioning)","focusNote":"Baki chuyển tiếp mượt giữa hạ người – plank – bật nhảy, giữ nhịp thở đều để tránh hụt hơi nhanh.","tempo":"Chuyển pha liên tục – Bật nhảy dứt khoát","commonMistake":"Tiếp đất cứng gối hoặc nín thở suốt chuỗi động tác."}', 3, 1),

('bt011', 10, 'Calf Raise (Nâng bắp chân)', 'Tăng cơ, Duy trì sức khỏe', '16-25,26-35,36-50', 16, 50, 'Dễ', 'Bậc thang hoặc Máy calf raise', 3.50, 1,
 'Bài tập cô lập cho cơ bắp chân (gastrocnemius & soleus).',
 '["Đứng trên mép bậc thang, gót chân thòng xuống.","Nâng gót chân lên cao nhất có thể, siết cơ bắp chân.","Giữ 1-2 giây ở đỉnh.","Hạ gót chân từ từ xuống sâu hơn mép bậc.","Thực hiện 3–4 set × 15–20 reps."]',
 'Thực hiện chậm rãi, cảm nhận cơ co giãn hoàn toàn.',
 '../assets/images/exercises/calf-raise.jpg', 'calfraise',
 '{"modelName":"Baki Hanma (Footwork & Calf Drive)","focusNote":"Baki minh họa độ nảy cổ chân linh hoạt, kiễng cao hết biên độ và giữ đỉnh rõ nét.","tempo":"Nâng 1s – Giữ đỉnh 1–2s – Hạ chậm 2s","commonMistake":"Nhún gối thay vì dùng lực cổ chân và bắp chân."}', 2, 1),

('bt012', 8, 'Hamstring Curl (Co chân sau)', 'Tăng cơ, Linh hoạt & Dẻo dai', '16-25,26-35,36-50', 16, 50, 'Dễ', 'Máy Leg Curl', 4.00, 0,
 'Phát triển cơ gân kheo, cải thiện sự cân bằng chân trước-sau.',
 '["Nằm sấp trên máy leg curl, mắt cá chân dưới đệm.","Siết cơ gân kheo, kéo đệm về phía mông.","Giữ 1 giây ở đỉnh, hạ từ từ.","Không dùng lực quán tính, giữ hông dán sát máy.","Thực hiện 3 set × 10–15 reps."]',
 'Điều chỉnh đệm sao cho mắt cá chân nằm ngay dưới.',
 '../assets/images/exercises/hamstring-curl.jpg', 'hamstringcurl',
 '{"modelName":"Baki Hanma (Hamstring Control)","focusNote":"Baki giữ hông ép sát đệm, co chân trọn biên độ và kiểm soát nhịp hạ không thả rơi tạ.","tempo":"Co lên 1s – Giữ 1s – Hạ chậm 2s","commonMistake":"Nhấc hông lên khỏi đệm khi kéo nặng."}', 2, 1),

('bt013', 11, 'Yoga – Sun Salutation (Chào mặt trời)', 'Linh hoạt & Dẻo dai, Duy trì sức khỏe', '16-25,26-35,36-50', 16, 50, 'Dễ', 'Thảm Yoga', 3.00, 1,
 'Chuỗi 12 tư thế Yoga cơ bản giúp kéo giãn, tăng linh hoạt toàn thân.',
 '["Bắt đầu ở tư thế Mountain Pose (đứng thẳng, hai tay chắp trước ngực).","Hít vào, đưa hai tay lên trời (Upward Salute).","Thở ra, gập người về phía trước (Forward Fold).","Hít vào, đưa chân phải ra sau (Low Lunge).","Tiếp tục chuỗi theo hướng dẫn Yoga. Lặp lại 5–10 vòng."]',
 'Tập trung vào hơi thở. Không ép cơ thể quá mức giới hạn.',
 '../assets/images/exercises/yoga-sun-salutation.jpg', 'sunsalutation',
 '{"modelName":"Baki Hanma (Flexibility & Flow)","focusNote":"Baki chuyển tư thế mềm mại theo nhịp thở, mở rộng biên độ khớp an toàn mà không giật cục.","tempo":"Chuyển động chậm rãi đồng bộ hơi thở","commonMistake":"Gồng cứng cơ thể hoặc nín thở khi gập/duỗi."}', 3, 1),

('bt014', 2, 'Lat Pulldown (Kéo cáp xổ xuống)', 'Tăng cơ, Duy trì sức khỏe', '16-25,26-35,36-50', 16, 50, 'Trung bình', 'Máy kéo cáp', 5.00, 0,
 'Phát triển cơ lưng rộng. Phù hợp cho người chưa kéo xà được.',
 '["Ngồi trên máy, đùi kẹp dưới đệm, nắm thanh kéo rộng hơn vai.","Kéo thanh xuống phía trên ngực, siết lưng.","Giữ 1 giây, từ từ thả thanh lên.","Giữ thân trên hơi ngả về sau 15–20°.","Thực hiện 3–4 set × 10–12 reps."]',
 'Không kéo thanh ra sau gáy – gây chấn thương vai.',
 '../assets/images/exercises/lat-pulldown.jpg', 'latpulldown',
 '{"modelName":"Baki Hanma (Lat Pulldown Precision)","focusNote":"Baki giữ thân hơi ngả ổn định, kéo thanh về phía ngực trên và kiểm soát lúc nhả cáp.","tempo":"Kéo xuống 1.5s – Siết 1s – Nhả cáp 2s","commonMistake":"Ngả người quá sâu hoặc kéo thanh ra sau gáy."}', 2, 1),

('bt015', 11, 'Chạy bộ trên máy (Treadmill)', 'Giảm mỡ, Tăng sức bền, Duy trì sức khỏe', '16-25,26-35,36-50', 16, 50, 'Trung bình', 'Máy chạy bộ', 7.00, 1,
 'Bài tập cardio phổ biến giúp đốt cháy mỡ và tăng sức bền tim mạch.',
 '["Khởi động với tốc độ chậm 3-5 km/h trong 3–5 phút.","Tăng tốc lên 7-10 km/h tùy thể lực.","Giữ tư thế thẳng, không bám tay vịn.","Duy trì 20–40 phút.","Hạ tốc dần và cool-down 3–5 phút."]',
 'Mang giày chạy phù hợp. Có thể xen kẽ HIIT (tăng tốc 30s, nghỉ 30s).',
 '../assets/images/exercises/treadmill.jpg', 'treadmill',
 '{"modelName":"Baki Hanma (Cadence & Stride)","focusNote":"Baki giữ dáng chạy thẳng, đánh tay vuông góc nhịp nhàng và bước chân gọn ngay dưới trọng tâm.","tempo":"Nhịp bước đều – Giữ dáng không tì tay vịn","commonMistake":"Sải bước quá dài ra trước mặt hoặc khom lưng bám tay vịn."}', 3, 1),

('bt016', 11, 'Bước cao (High Knees)', 'Giảm mỡ, Tăng sức bền', '16-25,26-35,36-50', 16, 50, 'Trung bình', 'Không cần dụng cụ', 8.00, 1,
 'Dậm chân tại chỗ, nâng cao gối lần lượt – bài cardio cường độ cao làm nóng cơ thể và đốt calo.',
 '["Đứng thẳng, hai chân rộng bằng hông, siết nhẹ core.","Nâng gối phải lên ngang hông, đồng thời đánh tay trái lên phía trước.","Hạ chân phải xuống mũi chân, ngay lập tức nâng gối trái.","Giữ thân thẳng, nhún nhẹ trên mũi chân, thở đều.","Thực hiện 3 set × 30–45 giây."]',
 'Giữ lưng thẳng, không ngả người ra sau; tiếp đất nhẹ bằng nửa bàn chân trước.',
 '../assets/images/exercises/high-knees.jpg', 'highknees',
 '{"modelName":"Baki Hanma (Sprint Rhythm)","focusNote":"Baki dậm chân nhịp nhàng, gối lên ngang hông, tay đánh đối bên và thân nhún nhẹ theo mỗi bước.","tempo":"2 bước / 1,2 giây – nhịp đều, không dồn dập","commonMistake":"Nâng gối thấp, ngả người ra sau hoặc dậm cả gót chân nặng nề."}', 3, 1),

('bt017', 6, 'Gập người ngược với chân giơ lên (Reverse Crunch)', 'Tăng cơ, Giảm mỡ, Duy trì sức khỏe', '16-25,26-35,36-50', 16, 50, 'Trung bình', 'Thảm tập', 3.80, 1,
 'Cuộn hông và đưa chân lên cao để tập trung vào cơ bụng dưới.',
 '["Nằm ngửa, hai tay ép sàn cạnh người, gối gập 90°, đùi vuông góc sàn.","Thở ra, siết bụng dưới, cuộn hông kéo gối về phía ngực.","Đạp chân lên trần, nâng hông khỏi sàn một nhịp ngắn.","Hít vào, hạ hông thật chậm về tư thế ban đầu.","Thực hiện 3 set × 12–15 reps."]',
 'Dùng cơ bụng để cuộn hông, không vung chân lấy đà.',
 '../assets/images/exercises/reverse-crunch.jpg', 'reversecrunch',
 '{"modelName":"Baki Hanma (Floor Control)","focusNote":"Baki giữ lưng trên áp sàn, cuộn hông tuần tự và hạ chậm để bụng dưới luôn căng.","tempo":"Cuộn 2s – Giữ đỉnh 1s – Hạ 1s","commonMistake":"Vung chân lấy đà, kéo cổ bằng tay hoặc thả hông rơi xuống sàn."}', 3, 1),

('bt018', 6, 'Đá rung (Flutter Kicks)', 'Tăng sức bền, Giảm mỡ, Duy trì sức khỏe', '16-25,26-35,36-50', 16, 50, 'Trung bình', 'Thảm tập', 3.80, 1,
 'Nằm ngửa, giữ chân trên không và đá luân phiên biên độ nhỏ để siết cơ bụng dưới.',
 '["Nằm ngửa, tay đặt dưới mông hoặc dọc thân, ép lưng dưới xuống sàn.","Duỗi thẳng hai chân và nâng cách sàn khoảng 30°.","Đá luân phiên hai chân lên xuống với biên độ nhỏ, nhịp đều.","Giữ cổ thả lỏng, thở đều, không để lưng dưới cong khỏi sàn.","Thực hiện 3 set × 20–30 giây."]',
 'Nếu lưng dưới bị cong, nâng chân cao hơn hoặc thu hẹp biên độ.',
 '../assets/images/exercises/flutter-kicks.jpg', 'flutter',
 '{"modelName":"Baki Hanma (Core Lock)","focusNote":"Baki giữ chân thẳng lơ lửng, biên độ đá nhỏ và lưng dưới khóa chặt xuống sàn.","tempo":"1 nhịp đá / 0,4 giây","commonMistake":"Đá biên độ quá lớn, cong lưng dưới hoặc nín thở."}', 3, 1);

-- 7. Nhóm thực phẩm (7 nhóm)
INSERT INTO `Nhom_Thuc_Pham` (`Ma_Nhom_TP`, `Ten_Nhom_TP`, `Mo_Ta`) VALUES
(1, 'Món chính Việt Nam', 'Phở, bún, cơm tấm, bánh mì và món ăn truyền thống'),
(2, 'Tinh bột & Ngũ cốc', 'Cơm trắng, gạo lứt, khoai lang, yến mạch'),
(3, 'Đạm (Thịt / Cá / Trứng)', 'Ức gà, thịt bò, cá hồi, trứng, tôm, đậu hũ'),
(4, 'Rau củ & Salad', 'Rau xanh giàu chất xơ, vitamin'),
(5, 'Trái cây', 'Trái cây tươi bổ sung năng lượng và vi chất'),
(6, 'Sữa & Hạt dinh dưỡng', 'Sữa tươi, sữa chua, các loại hạt béo tốt'),
(7, 'Ăn nhẹ & Bữa phụ', 'Gỏi cuốn, bánh cuốn, cháo nhẹ');

-- 8. Danh mục 34 Món ăn Việt Nam & Thực phẩm Gym chuẩn (kèm ảnh .png đặt tên khớp tên món)
INSERT INTO `Thuc_Pham` (`Ma_Nhom_TP`, `Ma_Nguoi_Dung`, `Ten_Thuc_Pham`, `Don_Vi_Tinh`, `Khoi_Luong_Chuan_G`, `Calo`, `Protein_G`, `Carb_G`, `Fat_G`, `La_Mon_Tuy_Chinh`, `Ghi_Chu_Coach`, `Url_Hinh_Anh`, `Trang_Thai`) VALUES
(1, NULL, 'Phở bò tái nạm',               '1 tô vừa',     450, 430, 26.0, 56.0, 11.0, 0, 'Nên hớt bớt váng mỡ nước dùng nếu đang giảm mỡ', '../assets/images/foods/pho_bo_tai_nam.png', 1),
(1, NULL, 'Cơm tấm sườn nướng',           '1 đĩa',        420, 620, 32.0, 74.0, 21.0, 0, 'Món phổ biến, nhiều carb và đạm, hạn chế mỡ hành/bì nếu siết cân', '../assets/images/foods/com_tam_suon_nuong.png', 1),
(1, NULL, 'Bún bò Huế',                   '1 tô vừa',     500, 480, 28.0, 58.0, 14.0, 0, 'Giàu đạm từ thịt bò, lưu ý lượng sa tế dầu', '../assets/images/foods/bun_bo_hue.png', 1),
(1, NULL, 'Bún chả Hà Nội',               '1 phần',       430, 540, 29.0, 62.0, 19.0, 0, 'Ăn kèm nhiều rau sống giúp chậm hấp thu đường', '../assets/images/foods/bun_cha_ha_noi.png', 1),
(1, NULL, 'Hủ tiếu Nam Vang',             '1 tô',         450, 410, 24.0, 54.0, 10.5, 0, 'Cân bằng macro tốt cho bữa sáng hoặc bữa trưa', '../assets/images/foods/hu_tieu_nam_vang.png', 1),
(1, NULL, 'Bánh mì thịt nguội pate',      '1 ổ',          220, 460, 19.0, 54.0, 18.0, 0, 'Giảm pate/bơ nếu muốn cắt bớt chất béo bão hòa', '../assets/images/foods/banh_mi_thit_nguoi_pate.png', 1),
(1, NULL, 'Bánh mì ốp la 2 trứng',        '1 ổ',          210, 420, 20.0, 48.0, 16.0, 0, 'Bữa sáng gọn nhanh, giàu protein cho người tập', '../assets/images/foods/banh_mi_op_la_2_trung.png', 1),
(1, NULL, 'Cơm gà xối mỡ',                '1 đĩa',        450, 680, 34.0, 76.0, 26.0, 0, 'Năng lượng cao, hợp giai đoạn tăng cân hoặc ăn bỏ da gà', '../assets/images/foods/com_ga_xoi_mo.png', 1),
(1, NULL, 'Cơm gà luộc xé phay',          '1 đĩa',        380, 470, 35.0, 58.0, 9.5,  0, 'Lựa chọn rất sạch cho gymer ăn ngoài', '../assets/images/foods/com_ga_luoc_xe_phay.png', 1),
(1, NULL, 'Miến gà ta',                   '1 tô',         400, 340, 25.0, 44.0, 6.5,  0, 'Nhẹ bụng, ít béo, hợp bữa tối giảm mỡ', '../assets/images/foods/mien_ga_ta.png', 1),
(1, NULL, 'Bún đậu mắm tôm',              '1 mẹt vừa',    450, 590, 28.0, 56.0, 27.0, 0, 'Hạn chế chả cốm/dồi rán nếu đang thâm hụt calo', '../assets/images/foods/bun_dau_mam_tom.png', 1),

(2, NULL, 'Cơm trắng',                    '1 chén (150g)',150, 195, 4.0,  43.0, 0.4,  0, 'Nguồn tinh bột nhanh dễ tiêu trước/sau tập', '../assets/images/foods/com_trang.png', 1),
(2, NULL, 'Cơm gạo lứt',                  '1 chén (150g)',150, 170, 4.2,  35.5, 1.4,  0, 'GI thấp, giàu chất xơ, no lâu hơn cơm trắng', '../assets/images/foods/com_gao_lut.png', 1),
(2, NULL, 'Khoai lang luộc',              '100g',         100, 86,  1.6,  20.1, 0.1,  0, 'Tinh bột tốt số 1 cho người tập gym & giảm mỡ', '../assets/images/foods/khoai_lang_luoc.png', 1),
(2, NULL, 'Yến mạch cán dẹt (khô)',       '50g',          50,  190, 6.8,  33.0, 3.5,  0, 'Nấu cháo hoặc ngâm sữa chua ăn sáng cực tốt', '../assets/images/foods/yen_mach_can_det.png', 1),
(2, NULL, 'Bánh mì nguyên cám',           '2 lát (60g)',  60,  155, 7.5,  26.0, 2.4,  0, 'Bổ sung carb phức hợp nhanh gọn', '../assets/images/foods/banh_mi_nguyen_cam.png', 1),

(3, NULL, 'Ức gà luộc / áp chảo không da','100g',         100, 165, 31.0, 0.0,  3.6,  0, 'Vua protein nạc, gần như 0 carb, rất ít béo', '../assets/images/foods/uc_ga_luoc_ap_chao.png', 1),
(3, NULL, 'Thịt bò thăn nạc áp chảo',     '100g',         100, 195, 27.5, 0.0,  8.8,  0, 'Giàu creatine tự nhiên, sắt và B12', '../assets/images/foods/thit_bo_than_nac_ap_chao.png', 1),
(3, NULL, 'Cá hồi phi lê áp chảo',        '100g',         100, 208, 20.4, 0.0,  13.4, 0, 'Giàu Omega-3 tốt cho tim mạch và phục hồi cơ', '../assets/images/foods/ca_hoi_phi_le_ap_chao.png', 1),
(3, NULL, 'Trứng gà luộc (nguyên quả)',   '1 quả (50g)',  50,  78,  6.3,  0.6,  5.3,  0, 'Protein sinh học cao, tiện lợi mọi lúc', '../assets/images/foods/trung_ga_luoc.png', 1),
(3, NULL, 'Lòng trắng trứng luộc',        '3 cái (100g)', 100, 52,  11.0, 0.7,  0.2,  0, 'Đạm tinh khiết không chất béo', '../assets/images/foods/long_trang_trung_luoc.png', 1),
(3, NULL, 'Tôm sú hấp',                   '100g',         100, 99,  24.0, 0.2,  0.3,  0, 'Đạm siêu cao, calo cực thấp', '../assets/images/foods/tom_su_hap.png', 1),
(3, NULL, 'Thịt heo nạc thăn luộc',       '100g',         100, 143, 26.0, 0.0,  3.5,  0, 'Dễ mua, giá hợp lý, giàu đạm', '../assets/images/foods/thit_heo_nac_than_luoc.png', 1),
(3, NULL, 'Đậu hũ trắng (đậu phụ)',       '100g',         100, 76,  8.1,  1.9,  4.8,  0, 'Nguồn đạm thực vật lành mạnh', '../assets/images/foods/dau_hu_trang.png', 1),

(4, NULL, 'Bông cải xanh luộc',           '100g',         100, 35,  2.4,  7.2,  0.4,  0, 'Giàu chất xơ và vitamin C', '../assets/images/foods/bong_cai_xanh_luoc.png', 1),
(4, NULL, 'Rau muống luộc',               '1 đĩa (150g)', 150, 32,  3.2,  5.4,  0.3,  0, 'Món rau quen thuộc giúp no bụng ít calo', '../assets/images/foods/rau_muong_luoc.png', 1),
(4, NULL, 'Salad rau trộn dầu giấm',      '1 tô (180g)',  180, 95,  2.5,  10.0, 5.2,  0, 'Ăn trước bữa chính để kiểm soát đường huyết', '../assets/images/foods/salad_rau_tron_dau_giam.png', 1),

(5, NULL, 'Chuối tiêu chín',              '1 quả (100g)', 100, 89,  1.1,  22.8, 0.3,  0, 'Bổ sung kali và năng lượng nhanh trước tập 30 phút', '../assets/images/foods/chuoi_tieu_chin.png', 1),
(5, NULL, 'Táo tươi',                     '1 quả (150g)', 150, 78,  0.4,  20.7, 0.3,  0, 'Ít calo, giàu pectin tạo cảm giác no', '../assets/images/foods/tao_tuoi.png', 1),
(5, NULL, 'Bơ sáp',                       '100g',         100, 160, 2.0,  8.5,  14.7, 0, 'Chất béo không bão hòa đơn rất tốt cho hormone', '../assets/images/foods/bo_sap.png', 1),

(6, NULL, 'Sữa chua Hy Lạp không đường',  '1 hũ (100g)',  100, 62,  10.0, 3.6,  0.7,  0, 'Bữa phụ giàu đạm và lợi khuẩn đường ruột', '../assets/images/foods/sua_chua_hy_lap.png', 1),
(6, NULL, 'Hạt hạnh nhân rang mộc',       '25g',          25,  145, 5.3,  5.4,  12.5, 0, 'Chất béo tốt và vitamin E, lưu ý kiểm soát khẩu phần', '../assets/images/foods/hat_hanh_nhan_rang_moc.png', 1),

(7, NULL, 'Gỏi cuốn tôm thịt (không sốt)', '2 cuốn (140g)',140, 165, 11.5, 22.0, 3.2,  0, 'Bữa phụ chuẩn Việt ít calo, nhớ tính riêng nước chấm', '../assets/images/foods/goi_cuon_tom_thit.png', 1),
(7, NULL, 'Cháo gà xé',                   '1 tô (350g)',  350, 260, 18.0, 34.0, 5.2,  0, 'Dễ tiêu hóa, hợp ngày tập nhẹ hoặc hồi phục', '../assets/images/foods/chao_ga_xe.png', 1);

-- 9. Danh mục Loại nước (8 loại – tách rõ nước không đường và nước có đường theo BR05)
INSERT INTO `Loai_Nuoc` (`Ma_Loai_Nuoc`, `Ten_Loai_Nuoc`, `So_Calo_Moi_100ml`, `Trang_Thai`) VALUES
(1, 'Nước lọc tinh khiết',          0.00, 1),
(2, 'Trà xanh không đường',         0.00, 1),
(3, 'Cà phê đen không đường',       2.00, 1),
(4, 'Nước dừa tươi',               19.00, 1),
(5, 'Sữa đậu nành không đường',    33.00, 1),
(6, 'Nước cam ép tươi',            45.00, 1),
(7, 'Nước ngọt có gas',            42.00, 1),
(8, 'Trà sữa trân châu đường đen', 95.00, 1),
(9, 'Sữa tươi không đường',        60.00, 1);

-- 10. Thực đơn gợi ý mẫu của Coach/PT
INSERT INTO `Thuc_Don_Goi_Y` (`Ma_Coach`, `Ten_Thuc_Don`, `Muc_Tieu`, `Tong_Calo_Du_Kien`, `Mo_Ta`, `Chi_Tiet_Json`, `Trang_Thai`) VALUES
(3, 'Thực đơn Giảm mỡ chuẩn Việt 1.650 kcal', 'GiamCan', 1650,
 'Ưu tiên món Việt dễ nấu/dễ mua, giàu đạm giữ cơ và đủ chất xơ giúp no lâu.',
 '{"Sang":"1 ổ bánh mì nguyên cám + 2 trứng luộc + 1 ly cà phê đen không đường (~340 kcal)","Trua":"1 chén cơm gạo lứt + 150g ức gà áp chảo + 1 đĩa bông cải xanh (~460 kcal)","Phu":"1 hũ sữa chua Hy Lạp + 1 quả táo (~140 kcal)","Toi":"1 tô miến gà ta ít da + 1 đĩa rau muống luộc (~390 kcal)","GhiChu":"Uống đủ 2.300ml nước lọc, hạn chế nước ngọt & trà sữa."}', 1),
(2, 'Thực đơn Tăng cơ nạc (Lean Bulk) 2.650 kcal', 'TangCo', 2650,
 'Thặng dư ~350 kcal/ngày với 150g+ Protein giúp tối ưu phục hồi sau tập tạ nặng.',
 '{"Sang":"1 tô phở bò tái nạm + 1 quả trứng chần (~510 kcal)","Trua":"2 chén cơm trắng + 180g thịt bò thăn áp chảo + rau luộc (~760 kcal)","Phu":"50g yến mạch + 1 quả chuối + 25g hạnh nhân + 250ml sữa tươi (~575 kcal)","Toi":"1.5 chén cơm gạo lứt + 180g cá hồi áp chảo + salad dầu giấm (~725 kcal)","GhiChu":"Bổ sung chuối trước tập 30 phút để đủ glycogen."}', 1),
(3, 'Thực đơn Duy trì vóc dáng cân bằng 2.050 kcal', 'DuyTri', 2050,
 'Cân đối Carb 45% – Protein 30% – Fat 25% cho sinh viên và người đi làm.',
 '{"Sang":"1 ổ bánh mì ốp la 2 trứng + 1 ly sữa đậu nành không đường (~500 kcal)","Trua":"1 đĩa cơm gà luộc xé phay + canh rau (~510 kcal)","Phu":"2 cuốn gỏi cuốn tôm thịt + 1 quả táo (~245 kcal)","Toi":"1 chén cơm trắng + 150g tôm sú hấp + 100g đậu hũ + rau xanh (~520 kcal)","GhiChu":"Có thể linh hoạt đổi bữa trưa sang hủ tiếu Nam Vang hoặc bún bò ít béo."}', 1);

-- 11. Dữ liệu mẫu đầy đủ cho User Test #4 (Nguyễn Nhật Hoàng – user@flexgrown.vn)
INSERT INTO `Ho_So_Sinh_Trac_Hoc` (`Ma_Nguoi_Dung`, `Ngay_Cap_Nhat`, `Tuoi`, `Chieu_Cao_Cm`, `Can_Nang_Kg`, `Muc_Do_Van_Dong`, `He_So_Van_Dong`, `BMI`, `Phan_Loai_BMI`, `BMR`, `TDEE`, `Nuoc_Muc_Tieu_Ml`) VALUES
(4, DATE_SUB(NOW(), INTERVAL 14 DAY), 22, 172.00, 67.20, 'moderate', 1.550, 22.71, 'Bình thường', 1642.00, 2545.00, 2352),
(4, DATE_SUB(NOW(), INTERVAL 7 DAY),  22, 172.00, 67.60, 'moderate', 1.550, 22.85, 'Bình thường', 1646.00, 2551.00, 2366),
(4, NOW(),                            22, 172.00, 68.00, 'moderate', 1.550, 22.99, 'Bình thường', 1650.00, 2558.00, 2380);

INSERT INTO `Muc_Tieu_The_Hinh` (`Ma_Nguoi_Dung`, `Loai_Muc_Tieu`, `Can_Nang_Muc_Tieu`, `Toc_Do_Kg_Tuan`, `Calo_Muc_Tieu`, `Ty_Le_Protein`, `Ty_Le_Carb`, `Ty_Le_Fat`, `Ngay_Bat_Dau`, `Trang_Thai`) VALUES
(4, 'TangCo', 72.00, 0.35, 2900.00, 30.0, 45.0, 25.0, CURDATE(), 1);

INSERT INTO `Cau_Hinh_Nhac_Nuoc` (`Ma_Nguoi_Dung`, `Gio_Bat_Dau`, `Gio_Ket_Thuc`, `Chu_Ky_Phut`, `Trang_Thai_Bat`) VALUES
(4, '07:30:00', '21:30:00', 90, 1);

-- Nhật ký ăn uống hôm nay của User #4
INSERT INTO `Nhat_Ky_An_Uong` (`Ma_Nhat_Ky_An`, `Ma_Nguoi_Dung`, `Ngay_An`, `Loai_Bua`, `Tong_Calo_Bua`) VALUES
(1, 4, CURDATE(), 'Sang', 430.00),
(2, 4, CURDATE(), 'Trua', 555.00);

INSERT INTO `Chi_Tiet_Bua_An` (`Ma_Nhat_Ky_An`, `Ma_Thuc_Pham`, `Ten_Mon_Ghi_Nhan`, `Don_Vi_Hien_Thi`, `So_Luong`, `Khoi_Luong_Gram`, `Calo_Quy_Doi`, `Protein_G`, `Carb_G`, `Fat_G`, `Nguon_Ghi`) VALUES
(1, 1,  'Phở bò tái nạm',               '1 tô vừa',      1.00, 450.0, 430.00, 26.00, 56.00, 11.00, 'search'),
(2, 12, 'Cơm trắng',                    '1.5 chén',      1.50, 225.0, 292.50, 6.00,  64.50, 0.60,  'search'),
(2, 17, 'Ức gà luộc / áp chảo không da','150g',          1.50, 150.0, 247.50, 46.50, 0.00,  5.40,  'search'),
(2, 25, 'Bông cải xanh luộc',           '100g',          1.00, 100.0, 35.00,  2.40,  7.20,  0.40,  'search');

UPDATE `Nhat_Ky_An_Uong` SET `Tong_Calo_Bua` = 575.00 WHERE `Ma_Nhat_Ky_An` = 2;

-- Nhật ký nước hôm nay của User #4
INSERT INTO `Nhat_Ky_Nuoc_Uong` (`Ma_Nguoi_Dung`, `Ma_Loai_Nuoc`, `Ngay_Uong`, `Luong_Nuoc_Ml`, `Calo_Nuoc`) VALUES
(4, 1, NOW(), 500, 0.00),
(4, 1, NOW(), 500, 0.00),
(4, 6, NOW(), 250, 112.50);

-- Nhật ký tập luyện hôm nay của User #4 (Bench Press 4 set x 10 rep x 60kg, 25 phút)
INSERT INTO `Nhat_Ky_Tap_Luyen` (`Ma_Buoi_Tap`, `Ma_Nguoi_Dung`, `Ngay_Tap`, `Tong_Thoi_Luong_Phut`, `Tong_Calo_Tieu_Hao`, `Ghi_Chu`) VALUES
(1, 4, CURDATE(), 25, 209.00, 'Buổi tập ngực – sức mạnh');

INSERT INTO `Chi_Tiet_Tap_Luyen` (`Ma_Buoi_Tap`, `Ma_Bai_Tap`, `So_Set`, `So_Rep`, `Muc_Ta_Kg`, `Thoi_Luong_Phut`, `Total_Volume_Kg`, `He_So_Cuong_Do`, `Calo_Tieu_Hao`, `Ghi_Chu`) VALUES
(1, 1, 4, 10, 60.00, 25.00, 2400.00, 1.230, 209.00, 'Đẩy kiểm soát tốt, giữ bả vai ổn định');

-- Lịch sử thống kê 5 ngày gần nhất cho User #4 để có dữ liệu biểu đồ ngay lập tức
INSERT INTO `Thong_Ke_Tien_Do`
(`Ma_Nguoi_Dung`, `Ngay_Ghi_Nhan`, `Can_Nang_Ghi_Nhan`, `Tong_Calo_Nap`, `Tong_Calo_Nuoc`, `TDEE_Nen`, `Tong_Calo_Tap_Luyen`, `Tong_Calo_Tieu_Hao`, `Chenh_Lech_Calo`, `Tong_Protein_G`, `Tong_Carb_G`, `Tong_Fat_G`, `Tong_Nuoc_Ml`, `Gio_Chot_Ngay`, `Da_Chot_Ngay`, `Thoi_Diem_Chot`, `Nhan_Xet_Ngay`) VALUES
(4, DATE_SUB(CURDATE(), INTERVAL 4 DAY), 67.70, 2780.00, 90.00,  2555.00, 310.00, 2865.00,  -85.00, 152.00, 315.00, 74.00, 2400, '22:00:00', 1, DATE_SUB(NOW(), INTERVAL 4 DAY), 'Hoàn thành tốt lượng đạm và nước; hơi thiếu nhẹ so với mục tiêu tăng cơ.'),
(4, DATE_SUB(CURDATE(), INTERVAL 3 DAY), 67.80, 2920.00, 110.00, 2555.00, 240.00, 2795.00,  125.00, 165.00, 330.00, 82.00, 2550, '22:00:00', 1, DATE_SUB(NOW(), INTERVAL 3 DAY), 'Đạt chuẩn mục tiêu tăng cơ sạch! Macro cân bằng rất tốt.'),
(4, DATE_SUB(CURDATE(), INTERVAL 2 DAY), 67.90, 2860.00, 0.00,   2558.00, 360.00, 2918.00,  -58.00, 160.00, 320.00, 78.00, 2600, '22:00:00', 1, DATE_SUB(NOW(), INTERVAL 2 DAY), 'Buổi tập đốt calo cao, cân nhắc bổ sung thêm 1 bữa phụ carb sau tập.'),
(4, DATE_SUB(CURDATE(), INTERVAL 1 DAY), 68.00, 2960.00, 120.00, 2558.00, 210.00, 2768.00,  192.00, 170.00, 335.00, 80.00, 2380, '22:00:00', 1, DATE_SUB(NOW(), INTERVAL 1 DAY), 'Đạt mục tiêu! Đủ nước 100%, thặng dư năng lượng an toàn.'),
(4, CURDATE(),                           68.00, 1117.50, 112.50, 2558.00, 209.00, 2767.00, -1649.50, 80.90, 127.70, 17.40, 1250, '22:00:00', 0, NULL, NULL);
