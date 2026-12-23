<?php
/**
 * register_import.php — นำเข้า "บัญชีครุภัณฑ์คงเหลือ" ของวิทยาลัยเข้าระบบ
 *
 * ทะเบียนจริงเป็นไฟล์ Excel หนึ่งชีทต่อหนึ่งแผนก/งาน คอลัมน์
 *   A วัน เดือน ปี ที่ได้รับ | B ที่เบิก | C หมายเลขประจำวัสดุ-ครุภัณฑ์
 *   D รายการขนาดลักษณะ | E จำนวน | F หน่วย | G ราคาหน่วยละ
 *
 * ไฟล์นี้แยกเป็น 3 ขั้นที่ไม่ปนกัน เพื่อให้ทดสอบได้โดยไม่ต้องต่อฐานข้อมูล
 *
 *   1. kp_xlsx_read()       อ่านไฟล์ .xlsx เป็นค่าดิบ ไม่ใช้ PhpSpreadsheet
 *   2. kp_register_plan()   วางแผนว่าจะนำเข้าอะไร ไม่เขียนอะไรเลย
 *   3. kp_register_apply()  เขียนลงฐานข้อมูลตามแผน ในทรานแซกชันเดียว
 *
 * ทำไมอ่านค่าดิบ ไม่ใช้ค่าที่ Excel จัดรูปแบบแล้ว
 *   ช่องวันที่ทั้งเล่มเก็บผิดประเภท เซลล์ตั้งรูปแบบเป็นวันที่ไทย แต่ค่าข้างในคือ
 *   "ปี พ.ศ. ที่ถูกอ่านเป็นปี ค.ศ." จึงต้องเห็นเลขดิบ (เช่น 233003) ถึงจะถอดกลับได้
 *   ถ้าใช้ค่าที่จัดรูปแบบแล้ว จะได้วันที่ที่ผิดไป 543 หรือ 600 ปี
 *
 * ทำไมไม่ใช้ PhpSpreadsheet
 *   ใช้ ZipArchive + SimpleXML ของ PHP เอง เพราะเครื่องที่ใช้งานจริงอาจยังไม่ได้
 *   ติดตั้ง vendor/ และไฟล์นี้ต้องการอ่านแค่ค่าดิบของเซลล์
 */

require_once __DIR__ . '/fsn.php';

if (!defined('KP_REG_MAX_UNZIPPED')) {
    /** กัน zip bomb: ขนาดรวมหลังคลายไฟล์ที่ยอมรับ */
    define('KP_REG_MAX_UNZIPPED', 80 * 1024 * 1024);
    /** ปี พ.ศ. ที่ยอมรับว่าสมเหตุสมผลสำหรับวันที่ได้รับครุภัณฑ์ */
    define('KP_REG_YEAR_MIN', 2490);
    define('KP_REG_YEAR_MAX', 2575);
    /** ราคาสูงสุดที่คอลัมน์ assets.price (DECIMAL(10,2)) เก็บได้ */
    define('KP_REG_PRICE_MAX', 99999999.99);
}

/** ยุบช่องว่างซ้อนและตัดหัวท้าย ใช้เทียบชื่อแผนก ชื่อรายการ */
function kp_reg_norm(string $s): string
{
    return trim((string)preg_replace('/\s+/u', ' ', $s));
}

// =====================================================================
//  1. อ่านไฟล์ .xlsx
// =====================================================================

/** แปลงตัวอักษรคอลัมน์ (A, B, ..., AA) เป็นเลขเริ่มที่ 0 */
function kp_xlsx_col(string $ref): int
{
    if (!preg_match('/^([A-Z]+)/', $ref, $m)) {
        return 0;
    }
    $n = 0;
    foreach (str_split($m[1]) as $ch) {
        $n = $n * 26 + (ord($ch) - 64);
    }
    return $n - 1;
}

/** ข้อความของ <si>/<is> ซึ่งอาจแบ่งเป็นหลายช่วง (rich text) */
function kp_xlsx_text(?SimpleXMLElement $node): string
{
    if ($node === null) {
        return '';
    }
    $out = isset($node->t) ? (string)$node->t : '';
    foreach ($node->r ?? [] as $run) {
        $out .= (string)$run->t;
    }
    return $out;
}

/**
 * อ่านไฟล์ .xlsx เป็นค่าดิบของทุกชีท
 *
 * @return array<int,array{name:string,rows:array<int,array<int,string>>}>
 *         rows[เลขแถว][เลขคอลัมน์เริ่ม 0] = ค่าดิบ เซลล์ว่างไม่ถูกเก็บ
 * @throws RuntimeException ถ้าเปิดไฟล์ไม่ได้หรือไฟล์ผิดรูปแบบ
 */
function kp_xlsx_read(string $path): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('เซิร์ฟเวอร์ไม่มีส่วนขยาย zip ของ PHP จึงอ่านไฟล์ .xlsx ไม่ได้');
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('เปิดไฟล์ไม่ได้ ไฟล์อาจไม่ใช่ .xlsx ที่ถูกต้องหรือเสียหาย');
    }

    $total = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $total += (int)($zip->statIndex($i)['size'] ?? 0);
    }
    if ($zip->numFiles > 5000 || $total > KP_REG_MAX_UNZIPPED) {
        $zip->close();
        throw new RuntimeException('ไฟล์ใหญ่ผิดปกติ ไม่รับไฟล์นี้');
    }

    $load = function (string $name) use ($zip): ?SimpleXMLElement {
        $data = $zip->getFromName($name);
        if ($data === false) {
            return null;
        }
        $xml = simplexml_load_string($data, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR);
        return $xml === false ? null : $xml;
    };

    $workbook = $load('xl/workbook.xml');
    if ($workbook === null || !isset($workbook->sheets)) {
        $zip->close();
        throw new RuntimeException('ไม่ใช่ไฟล์ .xlsx ที่ถูกต้อง (ไม่พบ workbook.xml)');
    }

    $shared = [];
    $sst = $load('xl/sharedStrings.xml');
    if ($sst !== null) {
        foreach ($sst->si as $si) {
            $shared[] = kp_xlsx_text($si);
        }
    }

    // ชื่อชีทกับไฟล์ของมันเชื่อมกันด้วย relationship id ไม่ใช่ลำดับ
    $targets = [];
    $rels = $load('xl/_rels/workbook.xml.rels');
    if ($rels !== null) {
        foreach ($rels->Relationship as $rel) {
            $targets[(string)$rel['Id']] = (string)$rel['Target'];
        }
    }

    $sheets = [];
    foreach ($workbook->sheets->sheet as $sheet) {
        $rid = (string)$sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $target = $targets[$rid] ?? '';
        if ($target === '') {
            continue;
        }
        $file = $target[0] === '/' ? ltrim($target, '/') : 'xl/' . $target;
        $file = str_replace('xl/xl/', 'xl/', $file);
        $ws = $load($file);
        if ($ws === null) {
            continue;
        }

        $rows = [];
        $autoRow = 0;
        foreach ($ws->sheetData->row as $row) {
            $autoRow = isset($row['r']) ? (int)$row['r'] : $autoRow + 1;
            $autoCol = -1;
            foreach ($row->c as $c) {
                $autoCol = isset($c['r']) ? kp_xlsx_col((string)$c['r']) : $autoCol + 1;
                $type = (string)$c['t'];
                if ($type === 's') {
                    $val = $shared[(int)$c->v] ?? '';
                } elseif ($type === 'inlineStr') {
                    $val = kp_xlsx_text($c->is);
                } else {
                    $val = isset($c->v) ? (string)$c->v : '';
                }
                $val = trim($val);
                if ($val !== '') {
                    $rows[$autoRow][$autoCol] = $val;
                }
            }
        }
        $sheets[] = ['name' => (string)$sheet['name'], 'rows' => $rows];
    }
    $zip->close();
    return $sheets;
}

// =====================================================================
//  2. ถอดรหัสวันที่
// =====================================================================

/**
 * ถอดวันที่ในช่อง "วัน เดือน ปี ที่ได้รับ" เป็นวันที่ ค.ศ. สำหรับคอลัมน์ DATE
 *
 * เซลล์ตั้งรูปแบบวันที่ไทย แต่คนพิมพ์ปี พ.ศ. ลงไป Excel จึงเก็บเป็น "ปี ค.ศ." ที่เลขปีเท่ากัน
 *
 *   6 หลัก  233003  พิมพ์ 8/12/2537  Excel เก็บเป็น 8 ธ.ค. ค.ศ. 2537
 *                   ปีที่คำนวณได้คือ พ.ศ. จริงอยู่แล้ว  -> ค.ศ. = ปีนั้น - 543
 *   5 หลัก  21617   พิมพ์ 8/3/59     Excel อ่านปี 2 หลักเป็น ค.ศ. 1959
 *                   -> พ.ศ. = 2500 + 59 -> ค.ศ. 2016
 *   4 หลัก  2536    พิมพ์แต่ปี พ.ศ.  -> ไม่รู้วัน ใช้ 1 ม.ค. และรายงานว่าเดาวัน
 *   ข้อความ "19 มิ.ย. 69"            -> แยกเอง
 *
 * ปี ค.ศ. 2000-2029 จากเลข 5 หลักกำกวม (อาจเป็นวันที่จริงหรือปี 2 หลักที่ Excel ตีความ)
 * จึงไม่เดา คืนค่าว่างพร้อมรายงาน
 *
 * @return array{date:?string,kind:string,be_year:?int}
 *   kind: ok | year_only | text | empty | ambiguous | unreadable | implausible
 */
function kp_register_date(string $raw): array
{
    $raw = trim($raw);
    $none = fn(string $kind): array => ['date' => null, 'kind' => $kind, 'be_year' => null];

    if ($raw === '') {
        return $none('empty');
    }

    if (ctype_digit($raw)) {
        $n = (int)$raw;

        if ($n < 3000) {                       // พิมพ์แต่ปี พ.ศ.
            if ($n < KP_REG_YEAR_MIN || $n > KP_REG_YEAR_MAX) {
                return $none('implausible');
            }
            return ['date' => sprintf('%04d-01-01', $n - 543), 'kind' => 'year_only', 'be_year' => $n];
        }
        if ($n >= 1000000) {
            return $none('unreadable');
        }

        $dt = (new DateTimeImmutable('1899-12-30'))->modify("+{$n} days");
        $y = (int)$dt->format('Y');
        $m = (int)$dt->format('n');
        $d = (int)$dt->format('j');

        if ($n >= 100000) {
            $be = $y;                          // ปี พ.ศ. 4 หลักที่ถูกอ่านเป็น ค.ศ.
        } elseif ($y < 2000) {
            $be = 2500 + ($y % 100);           // ปี 2 หลัก
        } else {
            return $none('ambiguous');
        }
        return kp_register_finish_date($be, $m, $d, 'ok');
    }

    $t = kp_register_parse_text_date($raw);
    return $t ?? $none('unreadable');
}

/** ตรวจความสมเหตุสมผลแล้วแปลง พ.ศ. เป็น ค.ศ. */
function kp_register_finish_date(int $be, int $m, int $d, string $kind): array
{
    if ($be < KP_REG_YEAR_MIN || $be > KP_REG_YEAR_MAX) {
        return ['date' => null, 'kind' => 'implausible', 'be_year' => null];
    }
    $ce = $be - 543;
    // ปี พ.ศ. กับ ค.ศ. เป็นปีอธิกสุรทินไม่ตรงกัน 29 ก.พ. บางวันจึงไม่มีอยู่จริง
    if (!checkdate($m, $d, $ce)) {
        return ['date' => null, 'kind' => 'unreadable', 'be_year' => null];
    }
    return ['date' => sprintf('%04d-%02d-%02d', $ce, $m, $d), 'kind' => $kind, 'be_year' => $be];
}

/** วันที่ที่พิมพ์เป็นข้อความ เช่น "29 กย.60" "21 มี..ค.65" "19 มิ.ย. 69" */
function kp_register_parse_text_date(string $raw): ?array
{
    static $months = [
        'มค' => 1, 'มกราคม' => 1, 'กพ' => 2, 'กุมภาพันธ์' => 2, 'มีค' => 3, 'มีนาคม' => 3,
        'เมย' => 4, 'เมษายน' => 4, 'พค' => 5, 'พฤษภาคม' => 5, 'มิย' => 6, 'มิถุนายน' => 6,
        'กค' => 7, 'กรกฎาคม' => 7, 'สค' => 8, 'สิงหาคม' => 8, 'กย' => 9, 'กันยายน' => 9,
        'ตค' => 10, 'ตุลาคม' => 10, 'พย' => 11, 'พฤศจิกายน' => 11, 'ธค' => 12, 'ธันวาคม' => 12,
    ];
    if (!preg_match('/^(\d{1,2})\s*([^\d]+?)\s*(\d{2,4})$/u', kp_reg_norm($raw), $m)) {
        return null;
    }
    $mon = str_replace(['.', ' '], '', $m[2]);
    if (!isset($months[$mon])) {
        return null;
    }
    $yr = (int)$m[3];
    $be = $yr < 100 ? 2500 + $yr : $yr;
    $res = kp_register_finish_date($be, $months[$mon], (int)$m[1], 'text');
    return $res['date'] === null ? null : $res;
}

// =====================================================================
//  3. วางแผนการนำเข้า (ไม่เขียนอะไรเลย)
// =====================================================================

/** ตัวเลขจากช่องจำนวน/ราคา คืน null ถ้าว่างหรืออ่านไม่ได้ */
function kp_register_number(string $raw): ?float
{
    $raw = str_replace(',', '', trim($raw));
    return ($raw !== '' && is_numeric($raw)) ? (float)$raw : null;
}

/**
 * วางแผนนำเข้าจากข้อมูลดิบของทุกชีท
 *
 * หลักการสำคัญ: ไม่เดา ไม่ข้ามเงียบ ๆ แถวที่นำเข้าไม่ได้ต้องถูกรายงานพร้อมเหตุผล
 *
 *   - ชิ้นส่วนของครุภัณฑ์ชุด ("ประกอบ...") ใช้เลขเดียวกับชุดแม่ ถ้าเอามา INSERT ตามลำดับ
 *     แล้วข้ามตัวซ้ำ จะเหลือแค่ชิ้นส่วนแรกและอีก 59 ชิ้นหายไปเงียบ ๆ
 *     จึงรวมเป็นครุภัณฑ์ชุดละหนึ่งรายการ แล้วเก็บรายการชิ้นส่วนไว้ในรายละเอียด
 *   - เลขใดที่หลายแถวอ้างถึงต่างกันและไม่ใช่ชิ้นส่วนของชุด จะไม่นำเข้าทั้งหมด
 *   - แถวที่มีชื่อ จำนวนหรือราคา แต่ไม่มีเลข ก็ต้องรายงาน (มี 27 แถวในทะเบียนจริง)
 *     ส่วนแถวลายเซ็นและหัวกระดาษที่มีแต่ชื่อถูกข้ามโดยไม่ถือเป็นข้อผิดพลาด
 *
 * @param array $sheets ผลจาก kp_xlsx_read()
 * @param array $ctx    ['departments'=>[ชื่อ=>id], 'categories'=>[fsn_class=>id],
 *                       'existing_codes'=>[เลข=>true]]
 */
function kp_register_plan(array $sheets, array $ctx = []): array
{
    $deptCtx  = $ctx['departments'] ?? [];
    $catCtx   = $ctx['categories'] ?? [];
    $existing = $ctx['existing_codes'] ?? [];

    $issues = [];     // ทุกแถวที่ต้องรายงาน
    $items  = [];     // แถวที่มีเลขและอ่านได้
    $sheetInfo = [];
    $stats = [
        'item_rows' => 0, 'sheets_skipped' => [], 'signature_rows' => 0,
        'price_blank' => 0, 'date_kinds' => [], 'qty_mismatch' => 0,
    ];

    $issue = function (string $level, string $sheet, int $row, string $code, string $name, string $reason) use (&$issues): void {
        $issues[] = [
            'level' => $level, 'sheet' => $sheet, 'row' => $row,
            'code' => kp_reg_norm($code), 'name' => $name, 'reason' => $reason,
        ];
    };

    // ---------- 3.1 อ่านแถวรายการจากทุกชีท ----------
    foreach ($sheets as $sh) {
        $sheetName = kp_reg_norm((string)$sh['name']);
        $rows = $sh['rows'];
        ksort($rows);

        $header = null;
        foreach ($rows as $rn => $cells) {
            if (isset($cells[2]) && mb_strpos($cells[2], 'หมายเลขประจำ') !== false) {
                $header = $rn;
                break;
            }
        }
        if ($header === null) {
            $stats['sheets_skipped'][] = $sheetName;
            continue;
        }
        $sheetInfo[$sheetName] = ['rows' => 0, 'pieces' => 0];

        foreach ($rows as $rn => $cells) {
            if ($rn <= $header) {
                continue;
            }
            $codeRaw  = $cells[2] ?? '';
            $name     = kp_reg_norm($cells[3] ?? '');
            $qtyRaw   = $cells[4] ?? '';
            $priceRaw = $cells[6] ?? '';
            $hasNum   = $qtyRaw !== '' || $priceRaw !== '';

            if (mb_strpos($codeRaw, 'หมายเลขประจำ') !== false) {
                continue;                                   // หัวตารางที่พิมพ์ซ้ำ
            }
            if (kp_reg_norm($codeRaw) === '') {
                if ($name === '' || !$hasNum) {
                    $stats['signature_rows']++;             // ลายเซ็น หัวกระดาษ
                } elseif (!preg_match('/^รวม/u', $name)) {
                    $stats['item_rows']++;
                    $issue('error', $sheetName, $rn, '', $name, 'ไม่มีเลขครุภัณฑ์ในทะเบียน');
                }
                continue;
            }

            $stats['item_rows']++;
            $sheetInfo[$sheetName]['rows']++;

            if ($name === '') {
                $issue('error', $sheetName, $rn, $codeRaw, '', 'ไม่มีชื่อรายการ');
                continue;
            }
            if (preg_match('/^\d{4}-\d{3}-0000(?!\d)/', kp_reg_norm($codeRaw))) {
                $issue('error', $sheetName, $rn, $codeRaw, $name,
                    'ลำดับคุณลักษณะเป็น 0000 (คู่มือสำนักงบประมาณเริ่มที่ 0001) ต้องให้งานพัสดุยืนยันเลขที่ถูกต้อง');
                continue;
            }

            $x = fsn_expand_register_code($codeRaw);
            if ($x['problem'] !== '' || !$x['codes']) {
                $why = $x['problem'] !== '' ? $x['problem'] : 'อ่านเลขครุภัณฑ์ไม่ได้';
                $issue('error', $sheetName, $rn, $codeRaw, $name,
                    $why . ' (รูปแบบที่ถูกคือ GGCC-TTT-DDDD-YYF-III เช่น 7410-006-0001-371-001)');
                continue;
            }

            $price = kp_register_number($priceRaw);
            if ($priceRaw !== '' && ($price === null || $price < 0 || $price > KP_REG_PRICE_MAX)) {
                $issue('warn', $sheetName, $rn, $codeRaw, $name, "อ่านราคาไม่ได้ ('{$priceRaw}') นำเข้าโดยไม่มีราคา");
                $price = null;
            }
            if ($price === null) {
                $stats['price_blank']++;
            }

            $items[] = [
                'sheet' => $sheetName, 'row' => $rn, 'raw' => kp_reg_norm($codeRaw), 'name' => $name,
                'codes' => $x['codes'], 'note' => $x['note'],
                'component' => $x['note'] !== '' && preg_match('/^ประกอบ/u', $x['note']) === 1,
                'qty' => kp_register_number($qtyRaw), 'unit' => kp_reg_norm($cells[5] ?? ''),
                'price' => $price,
                'recv' => $cells[0] ?? '', 'issue' => $cells[1] ?? '',
            ];
        }
    }

    // ---------- 3.2 จัดกลุ่มแถวที่อ้างเลขชุดเดียวกัน ----------
    $groups = [];
    foreach ($items as $it) {
        $groups[implode('|', $it['codes'])][] = $it;
    }

    $planned = [];      // key กลุ่ม => ['rows'=>..., 'kind'=>'item'|'set', 'main'=>แถวหลัก, 'parts'=>[...]]
    foreach ($groups as $key => $rows) {
        if (count($rows) === 1) {
            $planned[$key] = ['kind' => 'item', 'main' => $rows[0], 'parts' => []];
            continue;
        }
        $comps = array_values(array_filter($rows, fn($r) => $r['component']));
        $plain = array_values(array_filter($rows, fn($r) => !$r['component']));

        if (count($plain) === 0) {
            $planned[$key] = ['kind' => 'set', 'main' => $comps[0], 'parts' => $comps];
        } elseif (count($plain) === 1 && $comps) {
            $planned[$key] = ['kind' => 'item', 'main' => $plain[0], 'parts' => $comps];
        } else {
            foreach ($rows as $r) {
                $issue('error', $r['sheet'], $r['row'], $r['raw'], $r['name'],
                    'เลขนี้ถูกใช้ซ้ำกับอีก ' . (count($rows) - 1) . ' แถวในทะเบียนและไม่ใช่ชิ้นส่วนของชุด '
                    . 'ต้องแก้ให้เลขไม่ซ้ำก่อน');
            }
        }
    }

    // ---------- 3.3 เลขที่ซ้อนทับกันข้ามกลุ่ม (ช่วงเลขเหลื่อมกัน หรือเลขซ้ำข้ามชีท) ----------
    $owner = [];
    foreach ($planned as $key => $g) {
        foreach ($g['main']['codes'] as $c) {
            $owner[$c][] = $key;
        }
    }
    $clash = [];
    foreach ($owner as $c => $keys) {
        if (count($keys) > 1) {
            foreach ($keys as $k) {
                $clash[$k][] = $c;
            }
        }
    }
    foreach ($clash as $key => $codes) {
        $r = $planned[$key]['main'];
        $issue('error', $r['sheet'], $r['row'], $r['raw'], $r['name'],
            'เลขทับกับแถวอื่นในทะเบียน เช่น ' . $codes[0] . ' จึงไม่นำเข้า ต้องแก้ให้เลขไม่ซ้ำก่อน');
        unset($planned[$key]);
    }

    // ---------- 3.4 สร้างรายการครุภัณฑ์รายชิ้น ----------
    $assets = [];
    $deptNew = [];
    $catMissing = [];
    $value = 0.0;
    $yearCheck = ['same' => 0, 'near' => 0, 'far' => 0];

    foreach ($planned as $g) {
        $main = $g['main'];
        $codes = $main['codes'];
        $isSet = $g['kind'] === 'set';

        // ชื่อ
        $name = $main['name'];
        if ($isSet) {
            $name = kp_reg_norm(preg_replace('/^ประกอบ\s*/u', '', $main['note']) ?? '');
            if ($name === '') {
                $name = 'ครุภัณฑ์ชุด (ตามทะเบียน)';
            }
        }

        // คอลัมน์ assets.name เก็บได้ 255 ตัวอักษร ชื่อที่ยาวกว่านั้น (มี 2 แถวในทะเบียนจริง)
        // ตัดให้พอดีและเก็บชื่อเต็มไว้ในรายละเอียด ไม่ปล่อยให้ไปพังตอนเขียนแล้วย้อนกลับทั้งหมด
        $fullName = null;
        if (mb_strlen($name) > 255) {
            $fullName = $name;
            $name = mb_substr($name, 0, 252) . '...';
            $issue('warn', $main['sheet'], $main['row'], $main['raw'], $fullName,
                'ชื่อรายการยาวเกิน 255 ตัวอักษร ตัดชื่อให้พอดี เก็บชื่อเต็มไว้ในรายละเอียด');
        }

        // วันที่ ใช้ช่อง "ที่ได้รับ" ก่อน ถ้าอ่านไม่ได้ใช้ช่อง "ที่เบิก"
        $date = null;
        $kind = 'empty';
        foreach (array_merge([$main], $g['parts']) as $r) {
            foreach ([$r['recv'], $r['issue']] as $cand) {
                $d = kp_register_date($cand);
                if ($d['date'] !== null) {
                    $date = $d;
                    break 2;
                }
                if ($kind === 'empty' || $d['kind'] !== 'empty') {
                    $kind = $d['kind'];
                }
            }
        }
        $dateKind = $date['kind'] ?? $kind;
        $stats['date_kinds'][$dateKind] = ($stats['date_kinds'][$dateKind] ?? 0) + 1;
        if ($dateKind !== 'ok' && $dateKind !== 'empty') {
            $why = [
                'year_only'   => 'ในทะเบียนมีแต่ปี พ.ศ. ไม่มีวันที่ ใช้ 1 มกราคมของปีนั้น',
                'text'        => 'วันที่พิมพ์เป็นข้อความ แปลงเป็นวันที่แล้ว ควรตรวจสอบ',
                'ambiguous'   => 'วันที่กำกวม (ปีที่ Excel ตีความได้ 2 แบบ) นำเข้าโดยไม่มีวันที่',
                'unreadable'  => 'อ่านวันที่ไม่ออก นำเข้าโดยไม่มีวันที่',
                'implausible' => 'ปีของวันที่ไม่สมเหตุสมผล นำเข้าโดยไม่มีวันที่',
            ][$dateKind] ?? 'วันที่ผิดปกติ';
            $issue('warn', $main['sheet'], $main['row'], $main['raw'], $main['name'], $why);
        }

        // ราคาต่อชิ้น (ทะเบียนเป็นราคาหน่วยละ จึงไม่หารตามจำนวน)
        $price = $main['price'];
        $priceNote = '';
        if ($isSet) {
            $sum = 0.0;
            $any = false;
            foreach ($g['parts'] as $p) {
                if ($p['price'] !== null) {
                    $sum += $p['price'] * ($p['qty'] ?? 1.0);
                    $any = true;
                }
            }
            if ($any && count($codes) === 1 && $sum <= KP_REG_PRICE_MAX) {
                $price = round($sum, 2);
                $priceNote = 'ราคารวมจากราคาชิ้นส่วนในทะเบียน';
            } else {
                $price = null;
                if ($any) {
                    $issue('warn', $main['sheet'], $main['row'], $main['raw'], $name,
                        'ชุดนี้มีหลายเลขและไม่ทราบว่ารายการชิ้นส่วนเป็นของชุดละเท่าไร จึงไม่ใส่ราคา');
                }
            }
        }

        // จำนวนในทะเบียนไม่ตรงกับจำนวนชิ้นตามเลข: ยึดเลข เพราะเลขคือสิ่งที่ติดอยู่กับของจริง
        if (!$isSet && $main['qty'] !== null && (int)$main['qty'] !== count($codes)) {
            $stats['qty_mismatch']++;
            $issue('warn', $main['sheet'], $main['row'], $main['raw'], $main['name'],
                'จำนวนในทะเบียนคือ ' . (int)$main['qty'] . ' แต่เลขครอบ ' . count($codes)
                . ' ชิ้น นำเข้า ' . count($codes) . ' ชิ้นตามเลข');
        }

        // รายละเอียด
        $desc = ['นำเข้าจากบัญชีครุภัณฑ์คงเหลือ แผนก/งาน: ' . $main['sheet']];
        if (!$isSet && $main['unit'] !== '') {
            $desc[] = 'หน่วย: ' . $main['unit'];
        }
        if (!$isSet && $main['note'] !== '') {
            $desc[] = 'หมายเหตุในทะเบียน: ' . $main['note'];
        }
        if ($priceNote !== '') {
            $desc[] = $priceNote;
        }
        if (count($codes) > 1 || $main['raw'] !== $codes[0]) {
            $desc[] = 'เลขในทะเบียน: ' . $main['raw'];
        }
        if ($fullName !== null) {
            $desc[] = 'ชื่อเต็มในทะเบียน: ' . $fullName;
        }
        $partRows = $g['parts'];
        if ($partRows) {
            $head = 'รายการชิ้นส่วนตามทะเบียน (' . count($partRows) . ' รายการ)';
            if (count($codes) > 1) {
                // ทะเบียนเขียนชิ้นส่วนรวมไว้ใต้ช่วงเลขทั้งช่วง ไม่ได้แยกว่าชิ้นไหนเป็นของใบไหน
                $head .= ' ทะเบียนระบุรวมของเลข ' . count($codes) . ' ชิ้นในช่วงนี้ ไม่ได้แยกว่าเป็นของชิ้นไหน';
            }
            $desc[] = $head . ':';
            foreach ($partRows as $p) {
                $line = '- ' . preg_replace('/^[.\-\s]+/u', '', $p['name']);
                if ($p['qty'] !== null) {
                    $line .= ' x' . rtrim(rtrim(number_format($p['qty'], 2, '.', ''), '0'), '.');
                    if ($p['unit'] !== '') {
                        $line .= ' ' . $p['unit'];
                    }
                }
                if ($p['price'] !== null) {
                    $line .= ' @' . number_format($p['price'], 2);
                }
                $desc[] = $line;
            }
        }
        // คอลัมน์ description เป็น TEXT (64KB) ชุดที่มีชิ้นส่วนหลายร้อยรายการก็ยังพอ แต่กันไว้
        $description = mb_substr(implode("\n", $desc), 0, 20000);

        $sheetName = $main['sheet'];
        if (!isset($deptCtx[$sheetName]) && !in_array($sheetName, $deptNew, true)) {
            $deptNew[] = $sheetName;
        }

        foreach ($codes as $code) {
            $parsed = fsn_parse($code);
            $class = $parsed['class'] ?? substr($code, 0, 4);
            $isExisting = isset($existing[$code]);

            if (!$isExisting) {
                $value += (float)$price;
                if (!isset($catCtx[$class])) {
                    $catMissing[$class] = ($catMissing[$class] ?? 0) + 1;
                }
                if ($date && $parsed && $parsed['year_yy'] !== null) {
                    $diff = abs((int)$parsed['year_yy'] - ($date['be_year'] % 100));
                    $diff = min($diff, 100 - $diff);
                    $yearCheck[$diff === 0 ? 'same' : ($diff === 1 ? 'near' : 'far')]++;
                }
            }
            $assets[] = [
                'code' => $code, 'name' => $name, 'description' => $description,
                'sheet' => $sheetName, 'row' => $main['row'], 'class' => $class,
                'price' => $price, 'purchase_date' => $date['date'] ?? null,
                'existing' => $isExisting, 'kind' => $g['kind'],
            ];
            $sheetInfo[$sheetName]['pieces']++;
        }
    }

    $new = array_filter($assets, fn($a) => !$a['existing']);
    $stats['pieces_total'] = count($assets);
    $stats['pieces_new'] = count($new);
    $stats['pieces_existing'] = count($assets) - count($new);
    $stats['sets'] = count(array_filter($planned, fn($g) => $g['kind'] === 'set'));
    $stats['value_new'] = round($value, 2);
    $stats['departments_new'] = $deptNew;
    $stats['categories_missing'] = $catMissing;
    $stats['year_check'] = $yearCheck;
    $stats['errors'] = count(array_filter($issues, fn($i) => $i['level'] === 'error'));
    $stats['warnings'] = count($issues) - $stats['errors'];

    return ['assets' => $assets, 'issues' => $issues, 'sheets' => $sheetInfo, 'stats' => $stats];
}

// =====================================================================
//  4. อ่านข้อมูลอ้างอิงจากฐานข้อมูล
// =====================================================================

/**
 * ตรวจว่าฐานข้อมูลรันไฟล์ migration ที่ตัวนำเข้าต้องใช้แล้ว
 *
 * ถ้าไม่ตรวจ ผู้ใช้ที่ยังไม่ได้รัน 006 จะเห็นแค่ "เขียนข้อมูลไม่สำเร็จ" เพราะสาเหตุจริงอยู่ใน
 * error_log ซึ่งโฮสต์ราคาถูกมักเปิดดูไม่ได้ จึงบอกตรง ๆ ว่าต้องรันไฟล์ไหน
 *
 * @return string[] ข้อความบอกสิ่งที่ต้องทำ (ว่าง = พร้อมใช้งาน)
 */
function kp_register_schema_problems(PDO $conn): array
{
    $need = [
        ['asset_action_log', 'actor_name', 'sql/migrations/006_action_log_complete.sql'],
        ['categories', 'fsn_class', 'sql/migrations/001_fsn_numbering.sql'],
    ];
    $out = [];
    foreach ($need as [$table, $column, $file]) {
        try {
            $has = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE " . $conn->quote($column))->fetch() !== false;
        } catch (PDOException $e) {
            $has = false;
        }
        if (!$has) {
            $out[] = "ฐานข้อมูลยังไม่มีคอลัมน์ {$table}.{$column} — ให้รันไฟล์ {$file} ก่อน";
        }
    }
    return $out;
}

/** ข้อมูลที่ตัววางแผนต้องรู้จากฐานข้อมูล: แผนก หมวดหมู่ และเลขที่มีอยู่แล้ว */
function kp_register_context(PDO $conn): array
{
    $ctx = ['departments' => [], 'categories' => [], 'existing_codes' => [], 'class_names' => []];

    foreach ($conn->query("SELECT department_id, name FROM departments ORDER BY department_id") as $r) {
        $ctx['departments'][kp_reg_norm((string)$r['name'])] ??= (int)$r['department_id'];
    }
    foreach ($conn->query(
        "SELECT category_id, fsn_class FROM categories
          WHERE fsn_class REGEXP '^[0-9]{4}$' ORDER BY category_id"
    ) as $r) {
        $ctx['categories'][(string)$r['fsn_class']] ??= (int)$r['category_id'];
    }
    foreach ($conn->query("SELECT asset_code FROM assets") as $r) {
        $ctx['existing_codes'][(string)$r['asset_code']] = true;
    }
    try {
        foreach ($conn->query("SELECT code, name_th FROM fsn_catalog WHERE level = 'class'") as $r) {
            $ctx['class_names'][(string)$r['code']] = (string)$r['name_th'];
        }
    } catch (PDOException $e) {
        // ยังไม่ได้รัน migration 007 ก็นำเข้าได้ แค่ไม่มีชื่อประเภทให้ใช้ตั้งชื่อหมวดหมู่
    }
    return $ctx;
}

// =====================================================================
//  5. เขียนลงฐานข้อมูล
// =====================================================================

/**
 * นำเข้าตามแผน ในทรานแซกชันเดียว: ผิดที่ไหนก็ย้อนกลับทั้งหมด ไม่ค้างครึ่งทาง
 *
 * @param array $opts ['borrowable'=>bool ให้ยืมได้ไหม (ค่าเริ่มต้น false),
 *                     'create_categories'=>bool สร้างหมวดหมู่ตามรหัสประเภทที่ยังไม่มี]
 * @return array{inserted:int,skipped:int,departments_created:int,categories_created:int}
 * @throws RuntimeException เมื่อเขียนไม่สำเร็จ (ย้อนกลับแล้ว)
 */
function kp_register_apply(PDO $conn, array $plan, array $opts, ?int $userId, ?string $actor): array
{
    $borrowable = !empty($opts['borrowable']) ? 'สามารถยืมได้' : 'ไม่สามารถยืมได้';
    $ctx = kp_register_context($conn);

    $res = ['inserted' => 0, 'skipped' => 0, 'departments_created' => 0, 'categories_created' => 0];
    $conn->beginTransaction();
    try {
        $deptIds = $ctx['departments'];
        $insDept = $conn->prepare("INSERT INTO departments (name) VALUES (?)");
        foreach ($plan['stats']['departments_new'] as $dn) {
            if (!isset($deptIds[$dn])) {
                $insDept->execute([mb_substr($dn, 0, 100)]);
                $deptIds[$dn] = (int)$conn->lastInsertId();
                $res['departments_created']++;
            }
        }

        $catIds = $ctx['categories'];
        if (!empty($opts['create_categories'])) {
            $insCat = $conn->prepare("INSERT INTO categories (name, fsn_class) VALUES (?, ?)");
            foreach (array_keys($plan['stats']['categories_missing']) as $class) {
                if (!isset($catIds[$class])) {
                    $insCat->execute([mb_substr($ctx['class_names'][$class] ?? ('ประเภท ' . $class), 0, 100), $class]);
                    $catIds[$class] = (int)$conn->lastInsertId();
                    $res['categories_created']++;
                }
            }
        }

        $ins = $conn->prepare(
            "INSERT INTO assets
                (asset_code, name, description, category_id, location_id, department_id,
                 status, borrowable_status, purchase_date, price)
             VALUES (?, ?, ?, ?, NULL, ?, 'ใช้งานปกติ', ?, ?, ?)"
        );
        $log = $conn->prepare(
            "INSERT INTO asset_action_log (asset_id, action_type, user_id, actor_name, details)
             VALUES (?, 'add', ?, ?, ?)"
        );

        foreach ($plan['assets'] as $a) {
            // เลขที่มีอยู่แล้วถูกข้าม ไม่ทับ จึงรันซ้ำได้ปลอดภัย
            if ($a['existing'] || isset($ctx['existing_codes'][$a['code']])) {
                $res['skipped']++;
                continue;
            }
            $ins->execute([
                $a['code'], $a['name'], $a['description'],
                $catIds[$a['class']] ?? null, $deptIds[$a['sheet']] ?? null,
                $borrowable, $a['purchase_date'], $a['price'],
            ]);
            $assetId = (int)$conn->lastInsertId();
            $log->execute([
                $assetId, $userId, $actor,
                json_encode([
                    'note' => 'นำเข้าจากบัญชีครุภัณฑ์คงเหลือ', 'asset_code' => $a['code'],
                    'name' => $a['name'], 'sheet' => $a['sheet'], 'row' => $a['row'],
                ], JSON_UNESCAPED_UNICODE),
            ]);
            $res['inserted']++;
        }
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        error_log('register_import: ' . $e->getMessage());
        throw new RuntimeException('เขียนข้อมูลไม่สำเร็จ ย้อนกลับทั้งหมดแล้ว ไม่มีข้อมูลค้าง', 0, $e);
    }
    return $res;
}

// =====================================================================
//  6. รายงานปัญหาเป็น CSV
// =====================================================================

/** กันสูตร: เซลล์ที่ขึ้นต้นด้วย = + - @ จะถูก Excel รันเป็นสูตรเมื่อเปิดไฟล์ */
function kp_csv_cell(string $v): string
{
    if ($v !== '' && strpos("=+-@\t\r", $v[0]) !== false) {
        $v = "'" . $v;
    }
    return '"' . str_replace('"', '""', $v) . '"';
}

/** CSV ภาษาไทยที่ Excel เปิดได้ (UTF-8 พร้อม BOM) */
function kp_register_issues_csv(array $plan): string
{
    $lines = [implode(',', array_map('kp_csv_cell', ['ระดับ', 'ชีท', 'แถว', 'เลขในทะเบียน', 'ชื่อรายการ', 'เหตุผล']))];
    foreach ($plan['issues'] as $i) {
        $lines[] = implode(',', [
            kp_csv_cell($i['level'] === 'error' ? 'ต้องแก้ (ไม่นำเข้า)' : 'ตรวจสอบ (นำเข้าแล้ว)'),
            kp_csv_cell($i['sheet']), (string)$i['row'],
            kp_csv_cell($i['code']), kp_csv_cell($i['name']), kp_csv_cell($i['reason']),
        ]);
    }
    return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
}
