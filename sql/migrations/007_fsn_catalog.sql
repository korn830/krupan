-- ============================================================
-- 007_fsn_catalog.sql
-- ตารางอ้างอิงรหัสพัสดุตามระบบ FSN สำหรับให้ผู้ช่วย AI ค้นหา
--
-- วิธีใช้:
--   mysql -u <user> -p <database> < sql/migrations/007_fsn_catalog.sql
--
-- ทำไมต้องมีตารางนี้
--   ผู้ช่วย AI ตอบคำถามเรื่องรหัสครุภัณฑ์ได้ก็ต่อเมื่อมีข้อมูลจริงให้ค้น
--   ถ้าปล่อยให้โมเดลตอบจากความจำ มันจะเดารหัส 4 หลักออกมาแบบมั่ว ๆ
--   ซึ่งอันตรายกว่าตอบว่าไม่รู้ เพราะรหัสพัสดุราชการต้องตรงเป๊ะ
--   ตารางนี้จึงเป็นแหล่งข้อมูลเดียวที่ AI อ้างอิงได้ ผ่านเครื่องมือ search_fsn
--
-- ที่มาของข้อมูล (คอลัมน์ source)
--   'category' = ดึงจากหมวดหมู่ที่วิทยาลัยผูกรหัสไว้เองในตาราง categories
--   'manual'   = คัดจากคู่มือการกำหนดหมายเลขพัสดุ สำนักงบประมาณ
--                (ยังไม่ได้เติม เพราะข้อความในไฟล์ PDF ดึงสระภาษาไทยไม่ได้
--                 ต้องทำ OCR แล้วตรวจความถูกต้องด้วยตาก่อนจึงนำเข้า)
--
-- ปลอดภัยกับข้อมูลเดิม: สร้างตารางใหม่ ไม่แตะตารางที่มีอยู่
-- ใช้ IF NOT EXISTS และ INSERT IGNORE จึงรันซ้ำได้
-- ============================================================

CREATE TABLE IF NOT EXISTS fsn_catalog (
    fsn_id INT AUTO_INCREMENT PRIMARY KEY,
    -- รหัสประเภท 4 หลักตามคู่มือ เช่น 7110 7021
    -- รหัสกลุ่มคือสองหลักแรก คำนวณตอน query ด้วย LEFT(class_code, 2)
    -- ไม่ใช้ generated column เพราะ MariaDB บางรุ่นไม่ยอมรับ LEFT() ในนิยามคอลัมน์
    class_code CHAR(4) NOT NULL,
    name_th VARCHAR(255) NOT NULL,
    -- คำที่ใช้ค้นเพิ่มเติม เช่น ชื่อเรียกอื่น หรือคำที่คนพิมพ์หา
    keywords VARCHAR(255) NULL,
    source ENUM('category', 'manual') NOT NULL DEFAULT 'manual',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fsn_class_name (class_code, name_th),
    INDEX idx_fsn_class (class_code)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- เติมข้อมูลตั้งต้นจากหมวดหมู่ที่วิทยาลัยผูกรหัสไว้แล้ว
-- ข้อมูลชุดนี้เป็นภาษาไทยที่ถูกต้อง เพราะเจ้าหน้าที่พิมพ์เอง ไม่ได้มาจาก PDF
INSERT IGNORE INTO fsn_catalog (class_code, name_th, source)
SELECT c.fsn_class, c.name, 'category'
FROM categories c
WHERE c.fsn_class IS NOT NULL
  AND c.fsn_class REGEXP '^[0-9]{4}$';

-- ตรวจผลลัพธ์
-- SELECT source, COUNT(*) FROM fsn_catalog GROUP BY source;
-- SELECT class_code, LEFT(class_code,2) AS group_code, name_th FROM fsn_catalog ORDER BY class_code;
