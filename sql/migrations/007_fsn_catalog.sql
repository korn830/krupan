-- ============================================================
-- 007_fsn_catalog.sql
-- ตารางอ้างอิงรหัสพัสดุตามคู่มือสำนักงบประมาณ
--
-- วิธีใช้:
--   mysql -u <user> -p --default-character-set=utf8mb4 <database> < sql/migrations/007_fsn_catalog.sql
--   mysql -u <user> -p --default-character-set=utf8mb4 <database> < sql/fsn_reference.sql
--
--   ต้องใส่ --default-character-set=utf8mb4 ด้วย ไม่งั้นภาษาไทยจะเพี้ยน
--
-- ทำไมต้องมีตารางนี้
--   ผู้ช่วย AI ตอบคำถามเรื่องรหัสครุภัณฑ์ได้ก็ต่อเมื่อมีข้อมูลจริงให้ค้น
--   ถ้าปล่อยให้โมเดลตอบจากความจำ มันจะเดารหัส 4 หลักออกมาแบบมั่ว ๆ
--   ซึ่งอันตรายกว่าตอบว่าไม่รู้ เพราะรหัสพัสดุราชการต้องตรงเป๊ะ
--   ตารางนี้จึงเป็นแหล่งข้อมูลเดียวที่ AI อ้างอิงได้ ผ่านเครื่องมือ search_fsn
--   และหน้าเพิ่มครุภัณฑ์ก็ใช้ตารางนี้แสดงชื่อกลุ่มให้ผู้ดูแลเห็นด้วย
--
-- เก็บ 3 ระดับในตารางเดียว ตามที่คู่มือแบ่งไว้
--
--   level = 'group'  code = 2 หลัก               เช่น 71 = เครื่องตกแต่ง
--   level = 'class'  code = 4 หลัก               เช่น 7110 = เครื่องตกแต่งสำนักงาน
--   level = 'type'   code = 4 หลัก + type_code   เช่น 7110 + 002 = ตู้เก็บเอกสารเป็นลิ้นชัก
--
-- ที่มาของข้อมูล (คอลัมน์ source)
--   'manual'   = คู่มือการกำหนดหมายเลขพัสดุ สำนักงบประมาณ 180 หน้า
--                นำเข้าด้วย sql/fsn_reference.sql (4,987 แถว)
--   'category' = หมวดหมู่ที่วิทยาลัยผูกรหัสไว้เองในตาราง categories
--
-- ปลอดภัยกับข้อมูลเดิม: สร้างตารางใหม่ ไม่แตะตารางที่มีอยู่
-- ใช้ IF NOT EXISTS และ INSERT IGNORE จึงรันซ้ำได้
-- ============================================================

-- ถ้าฐานข้อมูลเคยมีตาราง fsn_catalog แบบเก่า (มีคอลัมน์ class_code)
-- ให้ลบทิ้งก่อนบรรทัดเดียว แล้วรันไฟล์นี้ต่อ
--
--     DROP TABLE fsn_catalog;
--
-- ปลอดภัย เพราะตารางนี้เก็บแต่ข้อมูลอ้างอิงที่สร้างใหม่ได้ทั้งหมด
-- ไม่มีข้อมูลที่เจ้าหน้าที่กรอกเอง (ข้อมูลครุภัณฑ์จริงอยู่ในตาราง assets)
--
-- ตรวจว่าเป็นแบบเก่าหรือไม่ด้วยคำสั่ง
--     SHOW COLUMNS FROM fsn_catalog LIKE 'class_code';
-- ถ้าได้ผลออกมา 1 แถว คือแบบเก่า

CREATE TABLE IF NOT EXISTS fsn_catalog (
    fsn_id INT AUTO_INCREMENT PRIMARY KEY,

    -- ระดับของรหัส ดูคำอธิบายด้านบน
    level ENUM('group', 'class', 'type') NOT NULL,

    -- รหัสหลัก: 2 หลักถ้าเป็นกลุ่ม, 4 หลักถ้าเป็นประเภทหรือชนิด
    code VARCHAR(4) NOT NULL,

    -- รหัสชนิด 3 หลัก ใช้เฉพาะ level='type'
    -- ระดับอื่นเก็บเป็นค่าว่าง ไม่ใช้ NULL เพราะ MySQL ยอมให้ NULL ซ้ำกันได้
    -- ใน UNIQUE KEY ซึ่งจะทำให้กันรหัสซ้ำไม่ได้
    type_code CHAR(3) NOT NULL DEFAULT '',

    name_th VARCHAR(255) NOT NULL,

    -- คำที่ใช้ค้นเพิ่มเติม เช่น ชื่อเรียกอื่น หรือคำที่คนพิมพ์หา
    keywords VARCHAR(255) NULL,

    source ENUM('manual', 'category') NOT NULL DEFAULT 'manual',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uq_fsn (level, code, type_code),
    INDEX idx_fsn_code (code),
    INDEX idx_fsn_name (name_th)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- เติมข้อมูลจากหมวดหมู่ที่วิทยาลัยผูกรหัสไว้แล้ว
-- ข้อมูลชุดนี้เป็นภาษาไทยที่ถูกต้องแน่นอน เพราะเจ้าหน้าที่พิมพ์เอง
-- INSERT IGNORE จึงไม่ทับชื่อจากคู่มือที่นำเข้าไว้ก่อน
INSERT IGNORE INTO fsn_catalog (level, code, type_code, name_th, source)
SELECT 'class', c.fsn_class, '', c.name, 'category'
FROM categories c
WHERE c.fsn_class IS NOT NULL
  AND c.fsn_class REGEXP '^[0-9]{4}$';

-- ตรวจผลลัพธ์
-- SELECT level, source, COUNT(*) FROM fsn_catalog GROUP BY level, source;
-- SELECT code, name_th FROM fsn_catalog WHERE level = 'group' ORDER BY code;
-- SELECT type_code, name_th FROM fsn_catalog WHERE level='type' AND code='7110' ORDER BY type_code;
