<?php
/**
 * ทดสอบตัวนำเข้าบัญชีครุภัณฑ์ (assets/register_import.php)
 *
 *   php tests/register_import_test.php
 *
 * ส่วนที่ไม่ต้องใช้อะไรเพิ่ม (รันได้เสมอ)
 *   - ถอดรหัสวันที่ทุกแบบที่พบในทะเบียนจริง
 *   - อ่านไฟล์ .xlsx (สร้างไฟล์จำลองขึ้นเองในเครื่อง)
 *   - วางแผนนำเข้า: ช่วงเลข ชุด+ชิ้นส่วน เลขซ้ำ เลขทับ ไม่มีเลข 0000 ชื่อยาว ราคา
 *   - CSV กันสูตร
 *
 * ส่วนที่เปิดด้วยตัวแปรสภาพแวดล้อม (ข้ามถ้าไม่ตั้ง)
 *   KP_REGISTER_XLSX=/path/บัญชีครุภัณฑ์คงเหลือ.xlsx   ทดสอบกับไฟล์จริงเทียบตัวเลขที่ตรวจไว้
 *   KP_TEST_DB=ชื่อฐานข้อมูลทดสอบ                      ทดสอบเขียนลงฐานข้อมูลจริง (ต้องโหลด sql/schema.sql ไว้แล้ว
 *                                                      ใช้ root ไม่มีรหัสผ่านที่ localhost และ "ห้ามชี้ไปฐานข้อมูลจริง")
 *
 * ไม่เก็บไฟล์ทะเบียนจริงไว้ใน repo เพราะเป็นข้อมูลของวิทยาลัย และ repo นี้เปิดสาธารณะ
 */

require_once dirname(__DIR__) . '/assets/register_import.php';

$failures = 0;
$total = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $failures, $total;
    $total++;
    if (!$ok) {
        $failures++;
    }
    printf("%s %s%s\n", $ok ? 'ผ่าน  ' : 'ไม่ผ่าน', $label, ($ok || $detail === '') ? '' : "  → $detail");
}

// ---------------------------------------------------------------
echo "== ถอดรหัสวันที่ ==\n";
$serial = fn(string $ymd): string => (string)(int)((new DateTimeImmutable($ymd))->getTimestamp() / 86400 + 25569);
$days = fn(string $ymd): int => (int)(((new DateTimeImmutable($ymd . ' UTC'))->getTimestamp() - (new DateTimeImmutable('1899-12-30 UTC'))->getTimestamp()) / 86400);

$cases = [
    // [ค่าดิบ, วันที่ ค.ศ. ที่ควรได้, kind]
    ['233003', '1994-12-08', 'ok'],          // พิมพ์ 8/12/2537 Excel เก็บเป็น 8 ธ.ค. ค.ศ. 2537
    ['233823', '1997-03-07', 'ok'],          // 7/3/2540
    ['21617',  '2016-03-08', 'ok'],          // พิมพ์ 8/3/59 Excel อ่านเป็น 1959
    ['2536',   '1993-01-01', 'year_only'],   // มีแต่ปี พ.ศ.
    ['19 มิ.ย. 69',  '2026-06-19', 'text'],
    ['29 กย.60',     '2017-09-29', 'text'],
    ['21 มี..ค.65',  '2022-03-21', 'text'],
    ['', null, 'empty'],
    ['abc', null, 'unreadable'],
    ['9999999', null, 'unreadable'],
    ['1500', null, 'implausible'],           // ปี 1500 ไม่ใช่ปี พ.ศ. ที่สมเหตุสมผล
];
foreach ($cases as [$raw, $want, $kind]) {
    $r = kp_register_date($raw);
    check("วันที่ '{$raw}' → " . ($want ?? 'ว่าง') . " ({$kind})",
        $r['date'] === $want && $r['kind'] === $kind, json_encode($r));
}
// ปี 2 หลักที่ Excel ตีความเป็น ค.ศ. 2000-2029 กำกวม ต้องไม่เดา
$r = kp_register_date((string)$days('2005-03-08'));
check('ปี 2000-2029 จากเลข 5 หลักกำกวม → ไม่เดา', $r['date'] === null && $r['kind'] === 'ambiguous', json_encode($r));
// 29 ก.พ. ที่ปีธรรมดา ค.ศ. ไม่มีอยู่จริง: พ.ศ. 2540 เป็นปีอธิกสุรทิน แต่ ค.ศ. 1997 ไม่ใช่
$r = kp_register_date((string)$days('2540-02-29'));
check('29 ก.พ. 2540 → ค.ศ. 1997-02-29 ไม่มีจริง ต้องไม่ออกวันที่ผิด', $r['date'] === null, json_encode($r));

// ---------------------------------------------------------------
echo "\n== อ่านไฟล์ .xlsx ==\n";
/** สร้าง .xlsx จำลองจากอาร์เรย์ [ชื่อชีท => [เลขแถว => [คอลัมน์ => ค่า]]] ใช้ inlineStr และตัวเลข */
function make_xlsx(array $sheets): string
{
    $path = tempnam(sys_get_temp_dir(), 'kpx');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::OVERWRITE);
    $ct = '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="xml" ContentType="application/xml"/></Types>';
    $zip->addFromString('[Content_Types].xml', $ct);
    $sheetTags = $relTags = '';
    $i = 0;
    foreach ($sheets as $name => $rows) {
        $i++;
        $sheetTags .= '<sheet name="' . htmlspecialchars($name) . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
        $relTags .= '<Relationship Id="rId' . $i . '" Type="x" Target="worksheets/sheet' . $i . '.xml"/>';
        $xml = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $rn => $cells) {
            $xml .= '<row r="' . $rn . '">';
            foreach ($cells as $ci => $v) {
                $ref = chr(65 + $ci) . $rn;
                if (is_int($v) || is_float($v)) {
                    $xml .= '<c r="' . $ref . '"><v>' . $v . '</v></c>';
                } else {
                    $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t>' . htmlspecialchars((string)$v) . '</t></is></c>';
                }
            }
            $xml .= '</row>';
        }
        $zip->addFromString('xl/worksheets/sheet' . $i . '.xml', $xml . '</sheetData></worksheet>');
    }
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $sheetTags . '</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $relTags . '</Relationships>');
    $zip->close();
    return $path;
}

$HEAD = [5 => [0 => 'วัน เดือน ปี ที่ได้รับ', 1 => 'ที่เบิก', 2 => "หมายเลขประจำ\nวัสดุ-ครุภัณฑ์", 3 => 'รายการ', 4 => 'จำนวน', 5 => 'หน่วย', 6 => 'ราคา']];
/** แถวรายการ: [วันที่, ที่เบิก, เลข, ชื่อ, จำนวน, หน่วย, ราคา] */
function row(string $code, string $name, $qty = 1, $price = 1000, $date = 233003, string $unit = 'ชิ้น'): array
{
    return [0 => $date, 1 => $date, 2 => $code, 3 => $name, 4 => $qty, 5 => $unit, 6 => $price];
}

$p = make_xlsx(['งานพัสดุ' => $HEAD + [6 => row('7110-002-0001-371-001', 'ตู้เอกสาร')], 'ชีทไม่มีหัวตาราง' => [1 => [0 => 'x']]]);
$sheets = kp_xlsx_read($p);
unlink($p);
check('อ่านได้ 2 ชีท พร้อมชื่อภาษาไทย', count($sheets) === 2 && $sheets[0]['name'] === 'งานพัสดุ');
check('ค่าดิบของวันที่ไม่ถูกแปลง (233003)', ($sheets[0]['rows'][6][0] ?? '') === '233003');
check('อ่านเลขครุภัณฑ์ได้ครบ', ($sheets[0]['rows'][6][2] ?? '') === '7110-002-0001-371-001');

$bad = tempnam(sys_get_temp_dir(), 'kpx');
file_put_contents($bad, 'not a zip');
try {
    kp_xlsx_read($bad);
    check('ไฟล์ที่ไม่ใช่ zip ต้องโยนข้อผิดพลาด', false);
} catch (RuntimeException $e) {
    check('ไฟล์ที่ไม่ใช่ zip ต้องโยนข้อผิดพลาด', true);
}
unlink($bad);

// ---------------------------------------------------------------
echo "\n== วางแผนนำเข้า ==\n";
$long = str_repeat('ก', 300);
$rows = $HEAD + [
    6  => row('7110-027-0001-632-020 ถึง 021', 'โต๊ะทำงาน', 2, 3000),           // ช่วง 2 ชิ้น ราคาหน่วยละ
    7  => row('6910-012-0001-410-001', 'ชุดทดลอง', 1, 500000),                  // แถวแม่
    8  => row('6910-012-0001-410-001(ประกอบชุดทดลอง)', 'กระบอกสูบ', 2, null),   // ชิ้นส่วน
    9  => row('6910-012-0001-410-001(ประกอบชุดทดลอง)', 'วาล์ว', 3, null),
    10 => row('3040-007-0001-501-001(ประกอบครุภัณฑ์ซ่อมเครื่องยนต์)', 'ไขควง', 1, 200),   // ชุดที่ไม่มีแถวแม่
    11 => row('3040-007-0001-501-001(ประกอบครุภัณฑ์ซ่อมเครื่องยนต์)', 'คีม', 2, 100),
    12 => row('7125-001-0001-551-001', 'ตู้ก', 1, 100),                          // เลขซ้ำ ไม่ใช่ชิ้นส่วน
    13 => row('7125-001-0001-551-001', 'ตู้ข', 1, 100),
    14 => row('7430-001-0001-552-001 ถึง 003', 'เครื่องพิมพ์ ก', 3, 100),       // ช่วงเหลื่อมกัน
    15 => row('7430-001-0001-552-003 ถึง 004', 'เครื่องพิมพ์ ข', 2, 100),
    16 => [0 => 233003, 3 => 'เครื่องฟอกอากาศ', 4 => 2, 6 => 9000],             // ไม่มีเลข
    17 => [3 => '(ลงชื่อ)......................'],                               // ลายเซ็น ต้องข้ามเงียบ
    18 => [3 => 'รวม', 6 => 99999],                                              // แถวรวม ข้ามเงียบ
    19 => row('7110-002-0000-371-001', 'เลข 0000', 1, 100),
    20 => row('7110-0303-0001-682004', 'เลขผิดรูปแบบ', 1, 100),
    21 => row('5822-001-0001-691-001', 'จำนวนไม่ตรงช่วง', 5, 100),              // เลขเดียวแต่จำนวน 5
    22 => row('5822-001-0002-691-001', $long, 1, 100),                           // ชื่อยาวเกิน 255
    23 => row('5822-001-0003-691-001', 'ไม่มีราคา', 1, null),
    24 => row('5822-001-0004-691-001', 'มีอยู่แล้ว', 1, 100),
    25 => row('5822-001-0005-691-001', 'วันที่เป็นข้อความ', 1, 100, '19 มิ.ย. 69'),
];
$p = make_xlsx(['แผนกวิชาช่างยนต์' => $rows]);
$plan = kp_register_plan(kp_xlsx_read($p), [
    'departments' => ['งานพัสดุ' => 1], 'categories' => ['7110' => 7], 'existing_codes' => ['5822-001-0004-691-001' => true],
]);
unlink($p);

$byCode = [];
foreach ($plan['assets'] as $a) {
    $byCode[$a['code']] = $a;
}
$issuesFor = function (string $needle) use ($plan): array {
    return array_values(array_filter($plan['issues'], fn($i) => mb_strpos($i['name'] . $i['code'], $needle) !== false));
};
$hasIssue = fn(string $needle, string $level): bool => (bool)array_filter($issuesFor($needle), fn($i) => $i['level'] === $level);

check('ช่วง 020 ถึง 021 แตกเป็น 2 ชิ้น',
    isset($byCode['7110-027-0001-632-020'], $byCode['7110-027-0001-632-021']));
check('ราคาหน่วยละ ไม่หารตามจำนวน (ชิ้นละ 3,000)',
    ($byCode['7110-027-0001-632-020']['price'] ?? 0) == 3000 && ($byCode['7110-027-0001-632-021']['price'] ?? 0) == 3000);
check('ช่วงนี้ตั้งแผนกตามชื่อชีท', ($byCode['7110-027-0001-632-020']['sheet'] ?? '') === 'แผนกวิชาช่างยนต์');

$parent = $byCode['6910-012-0001-410-001'] ?? null;
check('ชุดที่มีแถวแม่: ได้ครุภัณฑ์ 1 รายการ ชื่อจากแถวแม่', $parent && $parent['name'] === 'ชุดทดลอง');
check('ชิ้นส่วนไปอยู่ในรายละเอียด ไม่หาย', $parent && mb_strpos($parent['description'], 'กระบอกสูบ') !== false
    && mb_strpos($parent['description'], 'วาล์ว') !== false && mb_strpos($parent['description'], '(2 รายการ)') !== false);
check('ราคาชุดใช้ราคาแถวแม่ ไม่เอาไปบวกกับชิ้นส่วน', $parent && $parent['price'] == 500000);

$set = $byCode['3040-007-0001-501-001'] ?? null;
check('ชุดที่ไม่มีแถวแม่: ตั้งชื่อจากหมายเหตุในวงเล็บ', $set && $set['name'] === 'ครุภัณฑ์ซ่อมเครื่องยนต์', json_encode($set['name'] ?? null, JSON_UNESCAPED_UNICODE));
check('ราคาชุดที่ไม่มีแถวแม่ = ผลรวมราคา x จำนวนของชิ้นส่วน (200 + 100 x 2 = 400)', $set && $set['price'] == 400);
check('ชุดแบบนี้นับเป็นชุด 1 ชุด', $plan['stats']['sets'] === 1);

check('เลขซ้ำที่ไม่ใช่ชิ้นส่วน: ไม่นำเข้าทั้งสองแถว',
    !isset($byCode['7125-001-0001-551-001']) && $hasIssue('ตู้ก', 'error') && $hasIssue('ตู้ข', 'error'));
check('ช่วงเลขที่เหลื่อมกัน (…-003 อยู่ทั้งสองช่วง): ไม่นำเข้าทั้งสองช่วง',
    !isset($byCode['7430-001-0001-552-003']) && !isset($byCode['7430-001-0001-552-001']) && !isset($byCode['7430-001-0001-552-004']));
check('แถวมีชื่อและราคาแต่ไม่มีเลข: รายงานเป็นข้อผิดพลาด', $hasIssue('เครื่องฟอกอากาศ', 'error'));
check('แถวลายเซ็นและแถวรวม: ข้ามเงียบ ไม่ใช่ปัญหา', !$issuesFor('ลงชื่อ') && !$issuesFor('รวม'));
check('ลำดับคุณลักษณะ 0000: ไม่นำเข้า ไม่ผ่อนกฎเงียบ ๆ', $hasIssue('เลข 0000', 'error') && !isset($byCode['7110-002-0000-371-001']));
check('เลขผิดรูปแบบ: ไม่นำเข้า', $hasIssue('เลขผิดรูปแบบ', 'error'));

check('เลขเดียวแต่จำนวน 5: นำเข้า 1 ชิ้นพร้อมเตือน',
    isset($byCode['5822-001-0001-691-001']) && $hasIssue('จำนวนไม่ตรงช่วง', 'warn'));
$lg = $byCode['5822-001-0002-691-001'] ?? null;
check('ชื่อยาวเกิน 255: ตัดให้พอดีและเก็บชื่อเต็มในรายละเอียด',
    $lg && mb_strlen($lg['name']) <= 255 && mb_strpos($lg['description'], $long) !== false);
// ต้องใช้ array_key_exists เพราะ ?? ถือว่า null คือ "ไม่มีค่า" จะได้ค่าสำรองเสมอแม้ราคาว่างจริง
check('ไม่มีราคา: นำเข้าด้วยราคาว่าง (null) ไม่ใช่ 0',
    isset($byCode['5822-001-0003-691-001']) && array_key_exists('price', $byCode['5822-001-0003-691-001'])
    && $byCode['5822-001-0003-691-001']['price'] === null);
check('เลขที่มีในระบบแล้ว: ถูกทำเครื่องหมาย ไม่นับเป็นของใหม่',
    ($byCode['5822-001-0004-691-001']['existing'] ?? false) === true && $plan['stats']['pieces_existing'] === 1);
check('วันที่ข้อความ "19 มิ.ย. 69" แปลงได้และเตือนให้ตรวจ',
    ($byCode['5822-001-0005-691-001']['purchase_date'] ?? '') === '2026-06-19' && $hasIssue('วันที่เป็นข้อความ', 'warn'));
check('แผนก "แผนกวิชาช่างยนต์" ยังไม่มีในระบบ: ต้องสร้างใหม่', $plan['stats']['departments_new'] === ['แผนกวิชาช่างยนต์']);
check('ผูกหมวดหมู่ตามรหัสประเภท: 7110 มี 7 ส่วน 5822 ขาด', ($plan['stats']['categories_missing']['5822'] ?? 0) >= 1
    && !isset($plan['stats']['categories_missing']['7110']));
check('ไม่มีเลขซ้ำในรายการที่จะนำเข้า', count(array_column($plan['assets'], 'code')) === count(array_unique(array_column($plan['assets'], 'code'))));
check('แถวรายการนับถูก (ไม่นับลายเซ็น/แถวรวม)', $plan['stats']['item_rows'] === 18, (string)$plan['stats']['item_rows']);

// ---------------------------------------------------------------
echo "\n== ช่วงเลขที่เคยอ่านเกินจริง ==\n";
foreach ([
    '7110-007-0023-531-094ถึง096130',                       // 094-096 กับ 130 ไม่ใช่ 094 ถึง 130
    '7730-003-0007-551-030 ถึง 031,551-034ถึง037,551-039',  // หลายช่วงในช่องเดียว
    '7730-007-0005-011-020 ถึง 511-022',                    // ต้นช่วงกับท้ายช่วงคนละปี/เงิน
] as $raw) {
    check("ไม่เดาช่วง: {$raw}", fsn_expand_register_code($raw)['problem'] !== '');
}
foreach (['7440-001-0001-691042 ถึง 691088' => 47, '7110-002-0003-424-001ถึง -012' => 12, '7110-002-0001-382-002 ถึง 382-006' => 5] as $raw => $n) {
    $r = fsn_expand_register_code($raw);
    check("ยังอ่านได้: {$raw} = {$n} ชิ้น", $r['problem'] === '' && count($r['codes']) === $n);
}

echo "\n== CSV รายงานปัญหา ==\n";
$csv = kp_register_issues_csv($plan);
check('CSV ขึ้นต้นด้วย BOM เพื่อให้ Excel อ่านภาษาไทยถูก', substr($csv, 0, 3) === "\xEF\xBB\xBF");
check('เซลล์ที่ขึ้นต้นด้วย = + - @ ถูกกันสูตร',
    kp_csv_cell('=1+1') === "\"'=1+1\"" && kp_csv_cell('-cmd') === "\"'-cmd\"" && kp_csv_cell('@x') === "\"'@x\"" && kp_csv_cell('+1') === "\"'+1\"");
check('เครื่องหมายคำพูดในข้อความถูก escape', kp_csv_cell('a"b') === '"a""b"');
check('เซลล์ปกติไม่ถูกแก้', kp_csv_cell('7110-002-0001') === '"7110-002-0001"');

// ---------------------------------------------------------------
echo "\n== ตรวจความพร้อมของฐานข้อมูล ==\n";
$mp = make_xlsx(['งานพัสดุ' => $HEAD + [
    6 => row('7125-002-0001-513-001 ถึง 003', 'ตู้เครื่องมือ', 3, 1000),
    7 => row('7125-002-0001-513-001 ถึง 003(ประกอบตู้เครื่องมือ)', 'ประแจ', 1, 50),
]]);
$mpl = kp_register_plan(kp_xlsx_read($mp), []);
unlink($mp);
$d = $mpl['assets'][0]['description'] ?? '';
check('ตู้ 3 ใบใช้รายการชิ้นส่วนเดียวกัน และบอกว่าทะเบียนไม่ได้แยกว่าเป็นของใบไหน',
    count($mpl['assets']) === 3 && mb_strpos($d, 'ไม่ได้แยกว่าเป็นของชิ้นไหน') !== false && mb_strpos($d, 'ประแจ') !== false, $d);
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    // SQLite ไม่มี SHOW COLUMNS จึงเหมือนฐานข้อมูลที่ยังไม่มีคอลัมน์ ต้องบอกชื่อไฟล์ migration ที่ต้องรัน
    $lite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $sp = kp_register_schema_problems($lite);
    check('ฐานข้อมูลที่ยังไม่รัน migration: บอกให้รัน 006 และ 001',
        count($sp) === 2 && mb_strpos(implode(' ', $sp), '006_action_log_complete.sql') !== false
        && mb_strpos(implode(' ', $sp), '001_fsn_numbering.sql') !== false, json_encode($sp, JSON_UNESCAPED_UNICODE));
}

// ---------------------------------------------------------------
$real = getenv('KP_REGISTER_XLSX');
if ($real && is_file($real)) {
    echo "\n== ไฟล์ทะเบียนจริง (เทียบตัวเลขที่ตรวจไว้) ==\n";
    $rp = kp_register_plan(kp_xlsx_read($real), []);
    $s = $rp['stats'];
    check('อ่านได้ 34 ชีท', count($rp['sheets']) === 32 && !$s['sheets_skipped'] || count($rp['sheets']) + count($s['sheets_skipped']) === 34,
        'มีรายการ ' . count($rp['sheets']) . ' ชีท');
    check('แถวรายการ 1,113 แถว (1,066 เลขปกติ + 20 เลขผิดรูปแบบ + 27 ไม่มีเลข)', $s['item_rows'] === 1113, (string)$s['item_rows']);
    check('นำเข้าได้ 2,519 ชิ้น', $s['pieces_total'] === 2519, (string)$s['pieces_total']);
    check('ต้องแก้ 165 แถว', $s['errors'] === 165, (string)$s['errors']);
    $codes = array_column($rp['assets'], 'code');
    check('ไม่มีเลขซ้ำในแผน', count($codes) === count(array_unique($codes)));
    $yc = $s['year_check'];
    $tot = array_sum($yc);
    check('ปีในเลข (YY) ตรงกับปีที่ได้รับ ต่างไม่เกิน 1 ปี ≥ 95%', $tot > 0 && ($yc['same'] + $yc['near']) / $tot >= 0.95,
        sprintf('%.1f%%', 100 * ($yc['same'] + $yc['near']) / max($tot, 1)));
}

$db = getenv('KP_TEST_DB');
if ($db) {
    echo "\n== เขียนลงฐานข้อมูลจริง ($db) ==\n";
    $conn = new PDO("mysql:host=localhost;dbname={$db};charset=utf8mb4", 'root', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    // ใช้ประเภท 9999 ซึ่งไม่มีในทะเบียนจริง จะได้ไม่ชนกับข้อมูลที่นำเข้าไว้แล้ว
    // และลบเฉพาะแถวของตัวทดสอบเอง (รหัส 9999-9xx) ไม่แตะข้อมูลอื่น
    $cleanup = function () use ($conn): void {
        $conn->exec("DELETE FROM asset_action_log WHERE details LIKE '%\"sheet\":\"ทดสอบนำเข้า\"%'");
        $conn->exec("DELETE FROM assets WHERE asset_code LIKE '9999-9%'");
        $conn->exec("DELETE FROM departments WHERE name = 'ทดสอบนำเข้า'");
    };
    $cleanup();
    $clash = (int)$conn->query("SELECT COUNT(*) FROM assets WHERE asset_code LIKE '9999-%'")->fetchColumn();
    check('ฐานข้อมูลทดสอบไม่มีเลขประเภท 9999 อยู่ก่อน (ไม่ชนข้อมูลจริง)', $clash === 0, "พบ {$clash} แถว");

    $p = make_xlsx(['ทดสอบนำเข้า' => $HEAD + [
        6 => row('9999-901-0001-691-020 ถึง 022', 'โต๊ะทดสอบ', 3, 1500),
        7 => row('9999-902-0001-691-001', 'คอมทดสอบ', 1, 25000),
    ]]);
    $pl = kp_register_plan(kp_xlsx_read($p), kp_register_context($conn));
    unlink($p);
    $r1 = kp_register_apply($conn, $pl, ['borrowable' => false], null, 'ทดสอบ');
    check('ฐานข้อมูลที่รัน migration ครบแล้ว: ตรวจความพร้อมผ่าน', kp_register_schema_problems($conn) === [],
        json_encode(kp_register_schema_problems($conn), JSON_UNESCAPED_UNICODE));
    check('นำเข้ารอบแรกได้ 4 ชิ้น สร้างแผนก 1', $r1['inserted'] === 4 && $r1['departments_created'] === 1, json_encode($r1));
    $row = $conn->query("SELECT borrowable_status, location_id, purchase_date FROM assets WHERE asset_code = '9999-901-0001-691-021'")->fetch();
    check('ปิดการยืมไว้เป็นค่าเริ่มต้น สถานที่ว่าง วันที่ถอดรหัสถูก',
        $row && $row['borrowable_status'] === 'ไม่สามารถยืมได้' && $row['location_id'] === null && $row['purchase_date'] === '1994-12-08', json_encode($row));
    $logs = (int)$conn->query("SELECT COUNT(*) FROM asset_action_log WHERE details LIKE '%\"sheet\":\"ทดสอบนำเข้า\"%'")->fetchColumn();
    check('บันทึกประวัติการเพิ่มครบทุกชิ้น', $logs === 4, (string)$logs);

    $pl2 = kp_register_plan([['name' => 'ทดสอบนำเข้า', 'rows' => $HEAD + [6 => row('9999-901-0001-691-020 ถึง 022', 'โต๊ะทดสอบ', 3, 1500)]]], kp_register_context($conn));
    $r2 = kp_register_apply($conn, $pl2, [], null, 'ทดสอบ');
    check('รันซ้ำ: เพิ่ม 0 ข้ามทั้งหมด', $r2['inserted'] === 0 && $r2['skipped'] === 3, json_encode($r2));

    // ชื่อยาวเกิน 255 ที่ผ่านแผนมาได้ แต่บังคับให้เขียนพัง ต้องย้อนกลับทั้งหมด ไม่ค้างครึ่งทาง
    $before = (int)$conn->query("SELECT COUNT(*) FROM assets")->fetchColumn();
    $broken = $pl2;
    $broken['assets'] = [
        ['code' => '9999-903-0001-691-001', 'name' => 'ok', 'description' => 'แผนก/งาน: ทดสอบนำเข้า', 'sheet' => 'ทดสอบนำเข้า', 'row' => 1,
         'class' => '9999', 'price' => 1, 'purchase_date' => null, 'existing' => false, 'kind' => 'item'],
        ['code' => '9999-903-0001-691-002', 'name' => str_repeat('ก', 400), 'description' => 'x', 'sheet' => 'ทดสอบนำเข้า', 'row' => 2,
         'class' => '9999', 'price' => 1, 'purchase_date' => null, 'existing' => false, 'kind' => 'item'],
    ];
    $threw = false;
    try {
        kp_register_apply($conn, $broken, [], null, 'ทดสอบ');
    } catch (RuntimeException $e) {
        $threw = true;
    }
    $after = (int)$conn->query("SELECT COUNT(*) FROM assets")->fetchColumn();
    check('เขียนพังกลางทาง: ย้อนกลับทั้งหมด ไม่มีชิ้นแรกค้าง', $threw && $before === $after, "ก่อน {$before} หลัง {$after}");

    $cleanup();
}

echo "\n" . ($failures ? "ไม่ผ่าน {$failures} จาก {$total} ข้อ" : "ผ่านทั้งหมด {$total} ข้อ") . "\n";
exit($failures ? 1 : 0);
