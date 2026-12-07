<?php
/**
 * fsn.php — กฎการกำหนดหมายเลขพัสดุตามระบบ FSN (Federal Stock Number)
 *
 * อ้างอิง: คู่มือการกำหนดหมายเลขพัสดุ
 *          สำนักพัฒนาระบบงานและบุคลากร สำนักงบประมาณ (มกราคม 2543)
 *
 * ========================================================================
 *  ส่วนที่ 1 — สามชุดแรก มาจากคู่มือสำนักงบประมาณ
 * ========================================================================
 *
 * คู่มือหน้า 5 ระบุว่า "ระบบดังกล่าวประกอบด้วยตัวเลข 11 ตำแหน่ง แบ่งเป็น 3 ชุด"
 *
 *   GGCC-TTT-DDDD
 *
 *   GG   (2 หลัก)  กลุ่ม (Group)          10-99 คู่มือแบ่งไว้ 76 กลุ่ม
 *   CC   (2 หลัก)  ประเภท (Class)         ประเภทของพัสดุภายในกลุ่มนั้น
 *   TTT  (3 หลัก)  ชนิด (Type)            ชนิดของพัสดุในกลุ่มและประเภทนั้น
 *   DDDD (4 หลัก)  รายละเอียด             ลำดับคุณลักษณะ 0001-9999
 *
 * ตัวอย่างจากคู่มือ: 7110-002-0001 = ตู้เก็บเอกสาร 4 ลิ้นชัก
 *
 * คู่มือกำกับชุดที่ 3 ไว้ว่า "ควรเรียงเป็นหมายเลขลำดับของคุณลักษณะของพัสดุ
 * ซึ่งตัวเลขจะไม่ซ้ำกันเริ่มจาก 0001 ถึง 9999 ... เมื่อคุณลักษณะของพัสดุราชการ
 * นั้นเปลี่ยนไป ตัวเลขในชุดนี้ก็จะเปลี่ยนไปเช่นเดียวกัน" เช่น ตู้เอกสาร 4 ลิ้นชัก
 * เป็น 7110-002-0001 ถ้าเปลี่ยนเป็น 5 ลิ้นชักจะกลายเป็น 7110-002-0002
 *
 * ชุดที่ 3 จึงเป็น "แบบของของ" ไม่ใช่รหัสเงิน และไม่ใช่เลขตัวชิ้น
 *
 * ========================================================================
 *  ส่วนที่ 2 — สองชุดท้าย วิทยาลัยกำหนดเอง
 * ========================================================================
 *
 * ทะเบียนจริงของวิทยาลัย (บัญชีครุภัณฑ์คงเหลือ ณ 1 ต.ค. 2569) ใช้ 5 ชุด
 *
 *   GGCC-TTT-DDDD-YYF-III          เช่น 7410-006-0001-371-001
 *
 *   YY  (2 หลัก)  ปีงบประมาณ พ.ศ. สองหลักท้าย   37 = ปีงบประมาณ 2537
 *   F   (1 หลัก)  ประเภทเงินที่ใช้ซื้อ            1 = ?  (ดู fsn_fund_codes_seen)
 *   III (3 หลัก)  ลำดับชิ้นของของแบบนั้น          001, 002, ...
 *
 * สองชุดนี้ไม่มีในคู่มือสำนักงบประมาณเลยทั้งเล่ม 180 หน้า เป็นส่วนที่
 * วิทยาลัยต่อท้ายเอง จากการตรวจทะเบียนจริง 1,066 รายการพบว่า
 *
 *   - YY ตรงกับปีที่ได้รับของเป๊ะ 72.9% และต่างไม่เกิน 1 ปี 95.5%
 *     (ส่วนที่ต่าง 1 ปี คือของที่รับช่วง ต.ค.-ธ.ค. ซึ่งข้ามปีงบประมาณ)
 *   - F มีแค่ 7 ค่าในทะเบียนทั้งเล่ม และ "ไม่มีเลข 5 เลย" จึงเป็นรหัสตารางค่า
 *     ไม่ใช่ตัวนับครั้งที่ซื้อ
 *   - III เป็นเลขวิ่งต่อเนื่องของของชนิดนั้น ไม่รีเซ็ตทุกปี เช่น
 *     7440-001-0001 (เครื่องคอมพิวเตอร์) วิ่งถึง -493 แล้ว
 *     และ 7110-006-0001 วิ่งถึง -861
 *     ยืนยันด้วยการเรียงตามปี 110 จาก 123 ชนิด (89%) เลขวิ่งขึ้นตามปีจริง
 *
 * ========================================================================
 *
 * ไฟล์นี้รับได้ทั้งสองแบบ
 *   - 5 ชุด (17 หลัก) แบบที่วิทยาลัยใช้จริง — ใช้กับของที่เพิ่มใหม่
 *   - 3 ชุด (11 หลัก) ตามคู่มือล้วน ๆ — รับไว้เพราะทะเบียนจริงก็ยังมีอยู่ 3.4%
 *     และข้อมูลที่ระบบบันทึกไว้ก่อนหน้านี้เป็นแบบนี้ทั้งหมด
 */

if (!defined('FSN_PATTERN')) {
    /** 3 ชุดตามคู่มือ: 4 หลัก - 3 หลัก - 4 หลัก */
    define('FSN_PATTERN_SHORT', '/^(\d{2})(\d{2})-(\d{3})-(\d{4})$/');

    /** 5 ชุดแบบวิทยาลัย: เพิ่ม ปีงบประมาณ+ประเภทเงิน และ ลำดับชิ้น */
    define('FSN_PATTERN_FULL', '/^(\d{2})(\d{2})-(\d{3})-(\d{4})-(\d{2})(\d)-(\d{3})$/');

    /** ชื่อเดิม เก็บไว้ให้โค้ดที่อ้างถึงอยู่แล้วไม่พัง = แบบ 3 ชุด */
    define('FSN_PATTERN', FSN_PATTERN_SHORT);

    /** ใช้กับ attribute pattern ของ <input> (ไม่มีเครื่องหมาย / ครอบ) */
    define('FSN_HTML_PATTERN', '[0-9]{4}-[0-9]{3}-[0-9]{4}(-[0-9]{3}-[0-9]{3})?');

    /**
     * เส้นแบ่งการอ่านปีงบประมาณ 2 หลัก
     * 20-99 อ่านเป็น 2520-2599   00-19 อ่านเป็น 2600-2619
     * ทะเบียนจริงเก่าสุดคือ 2530 จึงยังไม่ชนเส้นนี้ไปอีกหลายสิบปี
     */
    define('FSN_YEAR_PIVOT', 20);
}

if (!function_exists('fsn_parse')) {

    /**
     * แยกหมายเลขพัสดุออกเป็นส่วน ๆ คืนค่า null ถ้ารูปแบบไม่ถูกต้อง
     *
     * @return array{
     *     form:string, group:string, class:string, type:string, serial:string,
     *     prefix:string, item_prefix:string,
     *     year_yy:?string, budget_year:?int, fund:?string, item_no:?int
     * }|null
     */
    function fsn_parse(string $code): ?array {
        $code = trim($code);

        $form = 'full';
        if (!preg_match(FSN_PATTERN_FULL, $code, $m)) {
            $form = 'short';
            if (!preg_match(FSN_PATTERN_SHORT, $code, $m)) {
                return null;
            }
        }

        // กลุ่มต้องอยู่ในช่วง 10-99 ตามคู่มือ (แบ่งพัสดุเป็น 76 กลุ่ม เริ่มจากกลุ่มที่ 10)
        if ((int)$m[1] < 10) {
            return null;
        }
        // ชุดที่ 3 เริ่มจาก 0001 — 0000 ไม่ใช่เลขลำดับที่ถูกต้อง
        if ($m[4] === '0000') {
            return null;
        }

        $out = [
            'form'        => $form,
            'group'       => $m[1],
            'class'       => $m[1] . $m[2],   // ประเภท = 4 หลักแรกทั้งชุด
            'type'        => $m[3],
            'serial'      => $m[4],
            'prefix'      => $m[1] . $m[2] . '-' . $m[3],
            'item_prefix' => $m[1] . $m[2] . '-' . $m[3] . '-' . $m[4],
            'year_yy'     => null,
            'budget_year' => null,
            'fund'        => null,
            'item_no'     => null,
        ];

        if ($form === 'full') {
            // ลำดับชิ้นเริ่มจาก 001 เหมือนกัน 000 ไม่ใช่เลขที่ถูกต้อง
            if ($m[7] === '000') {
                return null;
            }
            $out['year_yy']     = $m[5];
            $out['budget_year'] = fsn_budget_year((int)$m[5]);
            $out['fund']        = $m[6];
            $out['item_no']     = (int)$m[7];
        }

        return $out;
    }

    /** แปลงปีงบประมาณ 2 หลักเป็นปี พ.ศ. เต็ม */
    function fsn_budget_year(int $yy): int {
        return $yy >= FSN_YEAR_PIVOT ? 2500 + $yy : 2600 + $yy;
    }

    /** ตรวจว่าหมายเลขถูกต้องตามระบบ FSN หรือไม่ (รับทั้ง 3 ชุดและ 5 ชุด) */
    function fsn_is_valid(string $code): bool {
        return fsn_parse($code) !== null;
    }

    /** ตรวจว่าเป็นแบบ 5 ชุดที่วิทยาลัยใช้จริงหรือไม่ */
    function fsn_is_full(string $code): bool {
        $p = fsn_parse($code);
        return $p !== null && $p['form'] === 'full';
    }

    /**
     * ประกอบหมายเลขแบบ 3 ชุดตามคู่มือ
     *
     * @param string $class  ประเภท 4 หลัก เช่น '7110'
     * @param string $type   ชนิด 3 หลัก เช่น '002'
     * @param int    $serial ลำดับคุณลักษณะ 1-9999
     */
    function fsn_format(string $class, string $type, int $serial): string {
        return sprintf('%04d-%03d-%04d', (int)$class, (int)$type, $serial);
    }

    /**
     * ประกอบหมายเลขแบบ 5 ชุดที่วิทยาลัยใช้จริง
     *
     * @param int $budgetYear ปีงบประมาณ พ.ศ. เต็ม เช่น 2569 (รับ 2 หลักก็ได้)
     * @param string $fund    ประเภทเงิน 1 หลัก
     * @param int $itemNo     ลำดับชิ้น 1-999
     */
    function fsn_format_full(
        string $class, string $type, int $serial,
        int $budgetYear, string $fund, int $itemNo
    ): string {
        $yy = $budgetYear >= 100 ? $budgetYear % 100 : $budgetYear;
        return sprintf(
            '%04d-%03d-%04d-%02d%01d-%03d',
            (int)$class, (int)$type, $serial, $yy, (int)$fund, $itemNo
        );
    }

    /**
     * หาเลขลำดับคุณลักษณะ (ชุดที่ 3) ตัวถัดไปที่ยังว่างของ prefix หนึ่ง ๆ
     *
     * คู่มือระบุว่าเลขชุดนี้ "เรียงเป็นหมายเลขลำดับของคุณลักษณะของพัสดุ
     * ซึ่งตัวเลขจะไม่ซ้ำกัน เริ่มจาก 0001 ถึง 9999"
     *
     * @param string $prefix เช่น '7110-002'
     * @return int เลขลำดับถัดไป หรือ 0 ถ้าเต็ม 9999 แล้ว
     */
    function fsn_next_serial(PDO $conn, string $prefix): int {
        if (!preg_match('/^\d{4}-\d{3}$/', $prefix)) {
            return 0;
        }
        $stmt = $conn->prepare(
            "SELECT asset_code FROM assets
             WHERE asset_code LIKE ?
             ORDER BY asset_code DESC"
        );
        $stmt->execute([$prefix . '-%']);

        $max = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $code) {
            $p = fsn_parse((string)$code);
            // นับเฉพาะรหัสที่ถูกรูปแบบและอยู่ใน prefix เดียวกันจริง ๆ
            if ($p && $p['prefix'] === $prefix) {
                $max = max($max, (int)$p['serial']);
            }
        }
        return $max >= 9999 ? 0 : $max + 1;
    }

    /**
     * หาเลขลำดับชิ้น (ชุดที่ 5) ตัวถัดไปของของชนิดหนึ่ง ๆ
     *
     * นับทั้งวิทยาลัย ไม่แยกตามปีและไม่แยกตามแผนก ด้วยเหตุผล 2 ข้อ
     *
     *   1. ทะเบียนจริงก็นับแบบวิ่งต่อเนื่องข้ามปี เช่น 7440-001-0001
     *      ปี 2543 ได้ -084 แล้วปี 2551 ได้ -208 ไม่ได้เริ่ม 001 ใหม่
     *   2. คอลัมน์ asset_code เป็น UNIQUE ถ้าแยกนับตามแผนกจะได้เลขซ้ำ
     *      แล้วบันทึกไม่ลง (ทะเบียนกระดาษซ้ำได้เพราะแยกเป็นเล่มละแผนก)
     *
     * @param string $itemPrefix เช่น '7440-001-0001'
     * @return int ลำดับถัดไป หรือ 0 ถ้าเต็ม 999 แล้ว
     */
    function fsn_next_item_no(PDO $conn, string $itemPrefix): int {
        if (!preg_match('/^\d{4}-\d{3}-\d{4}$/', $itemPrefix)) {
            return 0;
        }
        $stmt = $conn->prepare(
            "SELECT asset_code FROM assets WHERE asset_code LIKE ?"
        );
        $stmt->execute([$itemPrefix . '-%']);

        $max = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $code) {
            $p = fsn_parse((string)$code);
            if ($p && $p['form'] === 'full' && $p['item_prefix'] === $itemPrefix) {
                $max = max($max, (int)$p['item_no']);
            }
        }
        return $max >= 999 ? 0 : $max + 1;
    }

    /**
     * รหัสประเภทเงิน (ชุดที่ 4 หลักสุดท้าย) ที่พบในทะเบียนจริงของวิทยาลัย
     *
     * ตัวเลขในวงเล็บคือจำนวนรายการที่ใช้รหัสนั้นในทะเบียน 1,025 รายการ
     * ที่แยกชุดได้ครบ
     *
     * ยังไม่ใส่ชื่อกำกับว่ารหัสไหนคือเงินประเภทไหน เพราะ
     *   - คู่มือสำนักงบประมาณไม่มีเรื่องนี้เลย
     *   - ยังไม่ได้ยืนยันกับงานพัสดุของวิทยาลัย
     * เดาแล้วใส่ลงไปจะอันตรายกว่าปล่อยว่าง เพราะเลขครุภัณฑ์ราชการต้องตรงเป๊ะ
     * เมื่อได้คำตอบจากงานพัสดุแล้วให้เติมชื่อในอาร์เรย์นี้ที่เดียว
     */
    function fsn_fund_codes_seen(): array {
        return [
            '1' => '',   // 424 รายการ
            '2' => '',   // 213 รายการ
            '3' => '',   // 147 รายการ
            '6' => '',   // 138 รายการ เริ่มใช้ปี 2541 และใช้มากตั้งแต่ 2556
            '4' => '',   //  34 รายการ
            '0' => '',   //  24 รายการ ทั้งหมดอยู่ในปี 2541
            '7' => '',   //   2 รายการ
        ];
    }

    /**
     * กลุ่มพัสดุ 2 หลักตามคู่มือ
     *
     * อ่านจากตาราง fsn_catalog ซึ่งนำเข้ามาจากคู่มือฉบับ PDF โดยตรง
     * (sql/migrations/007_fsn_catalog.sql + sql/fsn_reference.sql)
     *
     * ถ้ายังไม่ได้รัน migration หรือยังไม่ได้นำเข้า จะคืนอาร์เรย์ว่าง
     * ผู้ใช้ยังกรอกเลขได้ตามปกติ เพียงแต่ระบบจะไม่แสดงชื่อกลุ่มให้
     *
     * @param PDO|null $conn ส่งมาเพื่ออ่านจากฐานข้อมูล ไม่ส่งจะคืนค่าที่อ่านไว้แล้ว
     */
    function fsn_groups(?PDO $conn = null): array {
        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }
        if ($conn === null) {
            return [];
        }

        try {
            $rows = $conn->query(
                "SELECT code, name_th FROM fsn_catalog
                  WHERE level = 'group'
                  ORDER BY code"
            )->fetchAll(PDO::FETCH_KEY_PAIR);
            $cache = $rows ?: [];
        } catch (PDOException $e) {
            // ยังไม่ได้รัน migration — ไม่ใช่เรื่องร้ายแรง แค่ไม่มีชื่อกลุ่มให้แสดง
            $cache = [];
        }
        return $cache;
    }

    /** ชื่อกลุ่มของหมายเลขหนึ่ง ๆ คืน '' ถ้าไม่รู้จัก */
    function fsn_group_name(string $code, ?PDO $conn = null): string {
        $p = fsn_parse($code);
        if (!$p) return '';
        return fsn_groups($conn)[$p['group']] ?? '';
    }

    /**
     * ชื่อประเภท 4 หลัก และชื่อชนิด 3 หลัก จากคู่มือ
     * คืน '' ถ้าไม่มีในตารางอ้างอิง
     */
    function fsn_class_name(PDO $conn, string $class): string {
        try {
            $st = $conn->prepare(
                "SELECT name_th FROM fsn_catalog WHERE level = 'class' AND code = ? LIMIT 1"
            );
            $st->execute([$class]);
            return (string)($st->fetchColumn() ?: '');
        } catch (PDOException $e) {
            return '';
        }
    }

    function fsn_type_name(PDO $conn, string $class, string $type): string {
        try {
            $st = $conn->prepare(
                "SELECT name_th FROM fsn_catalog
                  WHERE level = 'type' AND code = ? AND type_code = ? LIMIT 1"
            );
            $st->execute([$class, $type]);
            return (string)($st->fetchColumn() ?: '');
        } catch (PDOException $e) {
            return '';
        }
    }

    /**
     * แปลงข้อความในช่อง "หมายเลขประจำวัสดุ-ครุภัณฑ์" ของทะเบียนกระดาษ
     * ให้เป็นรายการเลขครุภัณฑ์รายชิ้น
     *
     * ทะเบียนจริงเขียนหลายชิ้นรวมในช่องเดียว และมีหมายเหตุปนมาด้วย เช่น
     *
     *   7110-027-0001-632-020 ถึง 021          -> 2 ชิ้น  (-020, -021)
     *   7110-002-0003-392 -005 ถึง 392-007     -> 3 ชิ้น  (-005, -006, -007)
     *   7125-002-0001-513-001 ถึง 513-005(ประกอบครุภัณฑ์ตู้...)  -> 5 ชิ้น
     *   7440-001-0003-692004                   -> 1 ชิ้น  (ขาดขีดคั่น)
     *   7110-006-0006-531-0180                 -> 1 ชิ้น  (ลำดับชิ้นพิมพ์เกินมาหลัก)
     *
     * ระบบติดตามครุภัณฑ์ต้องเก็บชิ้นละแถว เพราะแต่ละชิ้นยืม ซ่อม
     * และจำหน่ายแยกกัน ฟังก์ชันนี้จึงกระจายช่วงออกเป็นชิ้น ๆ
     *
     * @return array{codes:array<string>, note:string, problem:string}
     *         codes   รายการเลขครุภัณฑ์ที่ถูกรูปแบบ (ว่างถ้าอ่านไม่ออก)
     *         note    ข้อความในวงเล็บที่ตัดออกมา ควรเก็บลงช่องหมายเหตุ
     *         problem คำอธิบายถ้าอ่านไม่ออก (ว่างถ้าอ่านได้)
     */
    function fsn_expand_register_code(string $raw): array {
        $note = '';
        $text = str_replace(["\r", "\n", "\xc2\xa0"], ' ', $raw);

        // ตัดหมายเหตุในวงเล็บออกก่อน เช่น (ประกอบครุภัณฑ์ชุดทดลอง...)
        // ตัดตั้งแต่วงเล็บเปิดตัวแรก เพราะหมายเหตุบางอันมีวงเล็บซ้อนข้างในและปิดไม่ครบ
        $paren = mb_strpos($text, '(');
        if ($paren !== false) {
            $note = trim(mb_substr($text, $paren + 1), " )\t");
            $text = trim(mb_substr($text, 0, $paren));
        }
        // เหลือแต่ตัวเลข ขีด และคำว่า "ถึง"
        $text = preg_replace('/\s+/u', ' ', trim($text));

        $parts = preg_split('/\s*ถึง\s*/u', $text);
        $head  = trim((string)array_shift($parts));
        $head  = preg_replace('/\s*-\s*/', '-', $head);  // "392 -005" -> "392-005"

        // ขาดขีดคั่นระหว่างปี-เงิน กับ ลำดับชิ้น: 692004 -> 692-004
        $head = preg_replace('/^(\d{4}-\d{3}-\d{4})-(\d{3})(\d{3})$/', '$1-$2-$3', $head);
        // ลำดับชิ้นพิมพ์เกินมาหลักแต่ขึ้นต้นด้วยศูนย์: -0180 -> -180
        $head = preg_replace('/^(\d{4}-\d{3}-\d{4}-\d{3})-0(\d{3})$/', '$1-$2', $head);

        $p = fsn_parse($head);
        if ($p === null) {
            return ['codes' => [], 'note' => $note, 'problem' => 'อ่านเลขตัวตั้งต้นไม่ออก'];
        }
        if ($p['form'] === 'short') {
            // แบบ 3 ชุดไม่มีลำดับชิ้น จึงกระจายช่วงไม่ได้
            // ถ้ามีคำว่า "ถึง" ต่อท้าย ห้ามตัดทิ้งเงียบ ๆ เพราะจะทำให้ของหายไปหลายชิ้น
            if ($parts) {
                return ['codes' => [], 'note' => $note, 'problem' => 'เลข 3 ชุดกระจายเป็นช่วงไม่ได้'];
            }
            return ['codes' => [$head], 'note' => $note, 'problem' => ''];
        }

        $codes = [$head];
        $last  = (int)$p['item_no'];

        foreach ($parts as $tail) {
            $tail = preg_replace('/\s*-\s*/', '-', trim((string)$tail));
            $tail = preg_replace('#/.*$#', '', $tail);   // "003/58" -> "003" (ปี พ.ศ. ท้ายเลข)
            // ท้ายช่วงเขียนได้หลายแบบ: "021" หรือ "392-007" หรือ "691003" (ขาดขีดคั่น)
            if (preg_match('/^(\d{3})(\d{3})$/', $tail, $m)) {
                $end = (int)$m[2];
            } elseif (preg_match('/(?:^|-)(\d{1,4})$/', $tail, $m)) {
                $end = (int)$m[1];
            } else {
                return ['codes' => $codes, 'note' => $note, 'problem' => 'อ่านท้ายช่วงไม่ออก: ' . $tail];
            }
            if ($end <= $last) {
                return ['codes' => $codes, 'note' => $note, 'problem' => 'ท้ายช่วงน้อยกว่าหรือเท่าตัวตั้งต้น'];
            }
            if ($end - $last > 500) {
                return ['codes' => $codes, 'note' => $note, 'problem' => 'ช่วงกว้างเกิน 500 ชิ้น น่าจะพิมพ์ผิด'];
            }
            for ($i = $last + 1; $i <= $end; $i++) {
                $codes[] = fsn_format_full(
                    $p['class'], $p['type'], (int)$p['serial'],
                    (int)$p['year_yy'], (string)$p['fund'], $i
                );
            }
            $last = $end;
        }

        return ['codes' => $codes, 'note' => $note, 'problem' => ''];
    }

    /** คำอธิบายสั้น ๆ ใช้แสดงใต้ช่องกรอก */
    function fsn_hint(): string {
        return 'รูปแบบที่วิทยาลัยใช้ 5 ชุด เช่น 7410-006-0001-371-001 '
             . '(7410 ประเภท, 006 ชนิด, 0001 ลำดับคุณลักษณะ, 37 ปีงบประมาณ, '
             . '1 ประเภทเงิน, 001 ลำดับชิ้น) '
             . 'สามชุดแรกมาจากคู่มือสำนักงบประมาณ สองชุดท้ายวิทยาลัยกำหนดเอง';
    }
}
