<?php
require_once dirname(__DIR__) . '/assets/fsn.php';

// --- ทดสอบตัวอย่างจากคู่มือและจากทะเบียนจริง ---
$cases = [
    ['7110-002-0001',          true,  'short'],
    ['7410-006-0001-371-001',  true,  'full'],
    ['6710-002-0002-616-003',  true,  'full'],
    ['7440-001-0001-622-493',  true,  'full'],
    ['0910-002-0001',          false, null],      // กลุ่มต่ำกว่า 10
    ['7110-002-0000',          false, null],      // ลำดับคุณลักษณะ 0000
    ['7410-006-0001-371-000',  false, null],      // ลำดับชิ้น 000
    ['7410-006-0001-371',      false, null],      // ขาดชุดท้าย
    ['7440-001-0003-692004',   false, null],      // ชุดท้ายติดกัน
];
$fail = 0;
foreach ($cases as [$code, $ok, $form]) {
    $p = fsn_parse($code);
    $got = $p !== null;
    $gotForm = $p['form'] ?? null;
    $pass = ($got === $ok) && ($p === null || $gotForm === $form);
    if (!$pass) { $fail++; }
    printf("%s %-26s รับ=%s แบบ=%s\n", $pass ? 'ผ่าน' : 'ไม่ผ่าน', $code,
        $got ? 'ใช่' : 'ไม่', $gotForm ?? '-');
}

// --- ตรวจการแยกส่วนของตัวอย่างหลัก ---
$p = fsn_parse('7410-006-0001-371-001');
$want = ['group'=>'74','class'=>'7410','type'=>'006','serial'=>'0001',
         'prefix'=>'7410-006','item_prefix'=>'7410-006-0001',
         'year_yy'=>'37','budget_year'=>2537,'fund'=>'1','item_no'=>1];
foreach ($want as $k => $v) {
    if ($p[$k] !== $v) { $fail++; printf("ไม่ผ่าน %s: ได้ %s ควรได้ %s\n", $k, var_export($p[$k],true), var_export($v,true)); }
}
echo "แยกส่วน 7410-006-0001-371-001: " . ($fail ? 'มีข้อผิดพลาด' : 'ถูกทุกช่อง') . "\n";

// --- ประกอบกลับ ---
$back = fsn_format_full('7410','006',1,2537,'1',1);
echo ($back === '7410-006-0001-371-001' ? 'ผ่าน' : 'ไม่ผ่าน') . " ประกอบกลับได้ $back\n";
$back2 = fsn_format_full('7440','001',1,69,'2',493);
echo ($back2 === '7440-001-0001-692-493' ? 'ผ่าน' : 'ไม่ผ่าน') . " ประกอบจากปี 2 หลัก $back2\n";
if ($back !== '7410-006-0001-371-001' || $back2 !== '7440-001-0001-692-493') { $fail++; }

// --- ปีงบประมาณ ---
foreach ([[37,2537],[69,2569],[99,2599],[19,2619],[0,2600]] as [$yy,$be]) {
    if (fsn_budget_year($yy) !== $be) { $fail++; printf("ไม่ผ่าน ปี %02d -> %d ควรได้ %d\n", $yy, fsn_budget_year($yy), $be); }
}
echo "แปลงปีงบประมาณ: " . (fsn_budget_year(37)===2537 ? 'ถูก' : 'ผิด') . "\n";

// --- ยิงทะเบียนจริงทั้งเล่ม ---
$codes = array_filter(array_map('trim', file(__DIR__ . '/fixtures/register_codes.txt')));
$stat = ['full'=>0,'short'=>0,'reject'=>0];
$rejectSamples = [];
foreach ($codes as $c) {
    $p = fsn_parse($c);
    if ($p === null) {
        $stat['reject']++;
        if (count($rejectSamples) < 8) { $rejectSamples[] = $c; }
    } else { $stat[$p['form']]++; }
}
$tot = count($codes);
printf("\nทะเบียนจริง %d รายการ\n", $tot);
printf("  รับได้แบบ 5 ชุด : %d (%.1f%%)\n", $stat['full'],  100*$stat['full']/$tot);
printf("  รับได้แบบ 3 ชุด : %d (%.1f%%)\n", $stat['short'], 100*$stat['short']/$tot);
printf("  ยังไม่รับ        : %d (%.1f%%)\n", $stat['reject'],100*$stat['reject']/$tot);
echo "  ตัวอย่างที่ยังไม่รับ:\n";
foreach ($rejectSamples as $s) { echo "    " . mb_substr($s,0,48) . "\n"; }
exit($fail ? 1 : 0);
