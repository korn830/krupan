-- ============================================================
-- 008_locations_department.sql
-- เพิ่มคอลัมน์ department_id ให้ตาราง locations
--
-- วิธีใช้:
--   mysql -u <user> -p --default-character-set=utf8mb4 <database> < sql/migrations/008_locations_department.sql
--
-- ปัญหา
--   หน้า admin/list.php อ่าน locations.department_id เพื่อกรองรายการสถานที่
--   ตามแผนกที่เลือก แต่ sql/schema.sql ไม่เคยสร้างคอลัมน์นี้
--   ฐานข้อมูลที่สร้างจาก schema.sql ตรง ๆ จึงเปิดหน้าจัดการครุภัณฑ์ไม่ได้เลย
--   ขึ้น Fatal error: Unknown column 'department_id'
--
-- ถ้าฐานข้อมูลที่ใช้อยู่มีคอลัมน์นี้แล้ว (เคยเพิ่มด้วยมือ) การรันไฟล์นี้จะ error
--   Duplicate column name 'department_id'
-- ซึ่งไม่เป็นอันตราย แปลว่ามีอยู่แล้วเท่านั้น ข้ามไปได้
--
-- ปลอดภัยกับข้อมูลเดิม: เพิ่มคอลัมน์ที่ยอมให้เป็น NULL ไม่แตะข้อมูลที่มีอยู่
-- ============================================================

ALTER TABLE locations
    ADD COLUMN department_id INT NULL
        COMMENT 'แผนกที่ดูแลสถานที่นี้'
        AFTER name;

ALTER TABLE locations
    ADD CONSTRAINT fk_location_department
        FOREIGN KEY (department_id) REFERENCES departments(department_id)
        ON DELETE SET NULL;

-- ตรวจผลลัพธ์
-- SHOW COLUMNS FROM locations;
