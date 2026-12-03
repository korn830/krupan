-- สร้างฐานข้อมูล
CREATE DATABASE IF NOT EXISTS asset_system DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE asset_system;

-- ตารางผู้ใช้งาน
CREATE TABLE users (
    user_id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    name VARCHAR(100),
    -- user  ผู้ใช้งาน ยืมครุภัณฑ์ได้อย่างเดียว
    -- admin แอดมิน    จัดการทะเบียน อนุมัติการยืม นำเข้า/ลบข้อมูล
    --                 จัดการผู้ใช้ และดูประวัติ
    -- officer/head/staff เป็นชื่อเดิม เก็บไว้ให้ฐานข้อมูลเก่าใช้งานต่อได้
    -- โค้ดแปลงทั้งสามให้เป็น admin ให้อยู่แล้ว (kp_normalize_role)
    role ENUM('user', 'admin', 'officer', 'head', 'staff') NOT NULL DEFAULT 'user',
    -- สมัครเองจะได้ pending ต้องให้แอดมินอนุมัติก่อนจึงเข้าระบบได้
    -- บัญชีที่แอดมินสร้างเองเป็น approved ทันที
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'approved',
    created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_users_status (status)
);

-- ตารางหมวดหมู่
CREATE TABLE categories (
    category_id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    fsn_class CHAR(4) NULL -- ประเภทพัสดุ 4 หลักตามคู่มือสำนักงบประมาณ
);

-- ตารางแผนก/หน่วยงาน
CREATE TABLE departments (
    department_id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL
);

-- ตารางสถานที่
CREATE TABLE locations (
    location_id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    -- แผนกที่ดูแลสถานที่นี้ ใช้กรองรายการสถานที่ตามแผนกที่เลือกในหน้าเพิ่มครุภัณฑ์
    -- หน้า admin/list.php อ่านคอลัมน์นี้ ถ้าไม่มีจะเปิดหน้าไม่ได้เลย
    department_id INT NULL,
    FOREIGN KEY (department_id) REFERENCES departments(department_id) ON DELETE SET NULL
);

-- ตารางครุภัณฑ์
-- หมายเหตุ: status และ borrowable_status ถูกแก้ให้ตรงกับค่าที่โค้ดจริงใช้งาน (ของเดิมในไฟล์นี้ไม่ตรงกับระบบจริง)
CREATE TABLE assets (
    asset_id INT AUTO_INCREMENT PRIMARY KEY,
    asset_code VARCHAR(50) NOT NULL UNIQUE,
    old_code VARCHAR(50) NULL, -- หมายเลขเดิมก่อนแปลงเป็นระบบ FSN
    name VARCHAR(255) NOT NULL,
    description TEXT,
    category_id INT,
    location_id INT,
    department_id INT,
    status ENUM('ใช้งานปกติ', 'ถูกยืม', 'ชำรุด', 'ส่งซ่อม', 'จำหน่าย', 'รออนุมัติ') DEFAULT 'ใช้งานปกติ',
    borrowable_status ENUM('สามารถยืมได้', 'ไม่สามารถยืมได้') DEFAULT 'สามารถยืมได้',
    purchase_date DATE,
    warranty_expiry DATE,
    price DECIMAL(10,2),
    image_url VARCHAR(255),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (category_id) REFERENCES categories(category_id),
    FOREIGN KEY (location_id) REFERENCES locations(location_id),
    FOREIGN KEY (department_id) REFERENCES departments(department_id)
);

-- ตารางประวัติการเคลื่อนย้าย/ซ่อม
CREATE TABLE asset_history (
    history_id INT AUTO_INCREMENT PRIMARY KEY,
    asset_id INT,
    date DATE,
    type ENUM('ย้าย', 'ซ่อม', 'จำหน่าย'),
    details TEXT,
    user_id INT,
    FOREIGN KEY (asset_id) REFERENCES assets(asset_id),
    FOREIGN KEY (user_id) REFERENCES users(user_id)
);

-- ตารางประวัติการเพิ่ม/แก้ไขข้อมูลครุภัณฑ์
CREATE TABLE asset_action_log (
    log_id INT AUTO_INCREMENT PRIMARY KEY,
    -- ยอมให้เป็น NULL ได้ เพราะถ้าครุภัณฑ์หรือผู้ใช้ถูกลบ
    -- เราอยากให้แถวประวัติยังอยู่ ไม่ใช่หายไปพร้อมกัน
    asset_id INT NULL,
    action_type ENUM('add', 'edit', 'delete', 'borrow', 'return', 'approve', 'reject') NOT NULL,
    type ENUM('ย้าย', 'ซ่อม', 'จำหน่าย'),
    action_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    user_id INT NULL,
    actor_name VARCHAR(100) NULL COMMENT 'ชื่อผู้ทำ ณ ขณะนั้น เผื่อบัญชีถูกลบภายหลัง',
    details TEXT,
    INDEX idx_log_time (action_time),
    FOREIGN KEY (asset_id) REFERENCES assets(asset_id) ON DELETE SET NULL,
    FOREIGN KEY (user_id)  REFERENCES users(user_id)  ON DELETE SET NULL
);

-- ตารางคำขอยืม-คืนครุภัณฑ์
-- หมายเหตุ: ตารางนี้ไม่มีอยู่ในไฟล์ schema.sql เดิม (ของจริงมีอยู่แล้วในฐานข้อมูล)
-- โครงสร้างด้านล่างนี้เป็นการสร้างขึ้นใหม่จากการอ่านโค้ดที่ใช้งานจริง
-- กรุณาตรวจสอบกับฐานข้อมูลจริงของคุณก่อนใช้ไฟล์นี้สำหรับการติดตั้งใหม่ตั้งแต่ต้น
CREATE TABLE borrow_history (
    borrow_id INT AUTO_INCREMENT PRIMARY KEY,
    asset_id INT NOT NULL,
    user_id INT NOT NULL,
    borrower_name VARCHAR(100),
    borrow_date DATE NOT NULL,
    return_date DATE NOT NULL,
    actual_return_date DATETIME NULL,
    note TEXT,
    attachment_path VARCHAR(255) NULL, -- เอกสารแนบของคำขอยืม (เพิ่มใหม่)
    status ENUM('รออนุมัติ', 'อนุมัติ', 'ปฏิเสธ', 'ยืมอยู่', 'เกินวันที่กำหนด', 'คืนแล้ว') DEFAULT 'รออนุมัติ',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (asset_id) REFERENCES assets(asset_id),
    FOREIGN KEY (user_id) REFERENCES users(user_id)
);

-- ตารางประวัติแชทของผู้ช่วย AI
-- เก็บแยกตามผู้ใช้ ระบบจะเก็บไว้ 40 ข้อความล่าสุดต่อคน แล้วลบของเก่าทิ้งเอง
CREATE TABLE ai_chat_history (
    history_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    -- 'user' = ข้อความที่ผู้ใช้พิมพ์, 'assistant' = คำตอบของ AI
    role ENUM('user', 'assistant') NOT NULL,
    content MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ai_chat_user_time (user_id, created_at),
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- ตารางอ้างอิงรหัสพัสดุ FSN สำหรับให้ผู้ช่วย AI ค้นหา และให้หน้าเพิ่มครุภัณฑ์
-- แสดงชื่อกลุ่ม/ประเภท/ชนิด มีเพื่อกันไม่ให้โมเดลเดารหัสเอง
-- รหัสพัสดุราชการต้องตรงตามคู่มือสำนักงบประมาณ
--
-- เก็บ 3 ระดับในตารางเดียว ตามที่คู่มือแบ่งไว้
--   level='group' code=2 หลัก             เช่น 71   = เครื่องตกแต่ง
--   level='class' code=4 หลัก             เช่น 7110 = เครื่องตกแต่งสำนักงาน
--   level='type'  code=4 หลัก + type_code เช่น 7110 + 002 = ตู้เก็บเอกสารเป็นลิ้นชัก
--
-- นำเข้าข้อมูลจากคู่มือด้วย sql/fsn_reference.sql (4,987 แถว)
CREATE TABLE fsn_catalog (
    fsn_id INT AUTO_INCREMENT PRIMARY KEY,
    level ENUM('group', 'class', 'type') NOT NULL,
    code VARCHAR(4) NOT NULL,
    -- ใช้ค่าว่างแทน NULL เพราะ MySQL ยอมให้ NULL ซ้ำกันใน UNIQUE KEY
    type_code CHAR(3) NOT NULL DEFAULT '',
    name_th VARCHAR(255) NOT NULL,
    keywords VARCHAR(255) NULL,
    source ENUM('category', 'manual') NOT NULL DEFAULT 'manual',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fsn (level, code, type_code),
    INDEX idx_fsn_code (code),
    INDEX idx_fsn_name (name_th)
);
