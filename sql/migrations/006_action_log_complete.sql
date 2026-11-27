-- ============================================================
-- 006_action_log_complete.sql
-- ทำให้ประวัติการเพิ่ม/แก้ไขเก็บข้อมูลได้ครบ
--
-- วิธีใช้:
--   mysql -u <user> -p <database> < sql/migrations/006_action_log_complete.sql
--
-- ปัญหาเดิมสามข้อ
--
--   1) action_type เป็น ENUM('add','edit','borrow') เท่านั้น
--      แต่โค้ดพยายามบันทึกค่า 'delete' ซึ่งไม่มีใน ENUM
--      ฐานข้อมูลที่เปิด STRICT_TRANS_TABLES จะ error แล้ว rollback
--      ทำให้ "ลบครุภัณฑ์ไม่สำเร็จ" ส่วนฐานข้อมูลที่ไม่เปิด strict
--      จะเก็บเป็นค่าว่าง ทำให้ประวัติแสดงผลผิด
--      หน้าแสดงประวัติมีเงื่อนไขรองรับ 'delete' อยู่แล้ว แต่ไม่เคยเข้าเงื่อนไขนั้นเลย
--
--   2) ยืม อนุมัติ ปฏิเสธ และคืน ถูกบันทึกเป็น 'borrow' เหมือนกันหมด
--      ดูประวัติแล้วแยกไม่ออกว่าเกิดอะไรขึ้น
--
--   3) asset_id กับ user_id เป็น NOT NULL และมี foreign key แบบไม่ยอมให้ลบ
--      โค้ดจึงต้องลบแถวประวัติทิ้งก่อนจะลบครุภัณฑ์หรือผู้ใช้
--      ประวัติทั้งหมดของสิ่งที่ถูกลบจึงหายไป ทั้งที่เป็นช่วงเวลาที่ต้องการ
--      ประวัติมากที่สุด
--
-- ปลอดภัยกับข้อมูลเดิม: ขยาย ENUM และผ่อนเงื่อนไขคอลัมน์เท่านั้น
-- ไม่มีการลบแถวใด ๆ และค่าที่มีอยู่เดิมยังอยู่ครบ
--
-- หมายเหตุ: ไฟล์นี้รันครั้งเดียว ถ้ารันซ้ำจะ error ว่าคอลัมน์ actor_name
-- มีอยู่แล้ว ซึ่งไม่เป็นอันตราย แปลว่าเคยรันไปแล้วเท่านั้น
-- ============================================================

-- ขั้นที่ 1: เพิ่มชนิดการกระทำที่ขาดไป
--   delete  ลบครุภัณฑ์
--   return  คืนครุภัณฑ์   (เดิมปนอยู่กับ borrow)
--   approve อนุมัติคำขอยืม (เดิมปนอยู่กับ borrow)
--   reject  ปฏิเสธคำขอยืม (เดิมปนอยู่กับ borrow)
ALTER TABLE asset_action_log
    MODIFY COLUMN action_type
    ENUM('add', 'edit', 'delete', 'borrow', 'return', 'approve', 'reject')
    NOT NULL;

-- ขั้นที่ 2: เก็บชื่อผู้ทำไว้ในแถวประวัติเลย
--   ถ้าผู้ใช้ถูกลบภายหลัง ประวัติจะยังบอกได้ว่าใครเป็นคนทำ
ALTER TABLE asset_action_log
    ADD COLUMN actor_name VARCHAR(100) NULL
        COMMENT 'ชื่อผู้ทำ ณ ขณะนั้น เผื่อบัญชีถูกลบภายหลัง'
        AFTER user_id;

-- เติมชื่อผู้ทำให้แถวเดิมที่ยังตามหาบัญชีได้
UPDATE asset_action_log l
    JOIN users u ON u.user_id = l.user_id
SET l.actor_name = COALESCE(NULLIF(u.name, ''), u.username)
WHERE l.actor_name IS NULL;

-- ขั้นที่ 3: ให้ประวัติอยู่รอดได้แม้ครุภัณฑ์หรือผู้ใช้ถูกลบ
--   เปลี่ยน foreign key เป็น ON DELETE SET NULL
--   คอลัมน์จึงต้องยอมรับค่า NULL ได้ด้วย
ALTER TABLE asset_action_log DROP FOREIGN KEY asset_action_log_ibfk_1;
ALTER TABLE asset_action_log DROP FOREIGN KEY asset_action_log_ibfk_2;

ALTER TABLE asset_action_log
    MODIFY COLUMN asset_id INT NULL,
    MODIFY COLUMN user_id  INT NULL;

ALTER TABLE asset_action_log
    ADD CONSTRAINT fk_log_asset FOREIGN KEY (asset_id)
        REFERENCES assets(asset_id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_log_user  FOREIGN KEY (user_id)
        REFERENCES users(user_id)  ON DELETE SET NULL;

-- ขั้นที่ 4: ดัชนีสำหรับเรียงตามเวลา ซึ่งเป็นการใช้งานหลักของหน้านี้
ALTER TABLE asset_action_log
    ADD INDEX idx_log_time (action_time);

-- ตรวจผลลัพธ์
-- SHOW COLUMNS FROM asset_action_log;
-- SELECT action_type, COUNT(*) FROM asset_action_log GROUP BY action_type;
