<?php
require_once dirname(__DIR__) . '/assets/fsn.php';
$cases = [
  '7110-027-0001-632-020 ถึง 021'        => ['7110-027-0001-632-020','7110-027-0001-632-021'],
  "7110-002-0003-392 -005\nถึง 392-007"  => ['7110-002-0003-392-005','7110-002-0003-392-006','7110-002-0003-392-007'],
  '7110-007-0010-304-002 ถึง304-003'     => ['7110-007-0010-304-002','7110-007-0010-304-003'],
  '7440-001-0003-692004'                 => ['7440-001-0003-692-004'],
  '7110-006-0006-531-0180'               => ['7110-006-0006-531-180'],
  '7110-002-0001'                        => ['7110-002-0001'],
];
$fail=0;
foreach ($cases as $raw => $want) {
  $r = fsn_expand_register_code($raw);
  $ok = $r['codes'] === $want && $r['problem']==='';
  if(!$ok) $fail++;
  printf("%s %-40s -> %d ชิ้น %s%s\n", $ok?'ผ่าน':'ไม่ผ่าน',
     str_replace("\n",' ',mb_substr($raw,0,38)), count($r['codes']),
     implode(',', array_map(fn($c)=>substr($c,-3), $r['codes'])),
     $r['problem'] ? ' | ปัญหา: '.$r['problem'] : '');
}
$r = fsn_expand_register_code('7125-002-0001-513-001 ถึง 513-005(ประกอบครุภัณฑ์ตู้เก็บเครื่องมือ)');
printf("%s หมายเหตุแยกออกมาได้: %s (%d ชิ้น)\n", $r['note']==='ประกอบครุภัณฑ์ตู้เก็บเครื่องมือ'?'ผ่าน':'ไม่ผ่าน', $r['note'], count($r['codes']));
if($r['note']!=='ประกอบครุภัณฑ์ตู้เก็บเครื่องมือ' || count($r['codes'])!==5) $fail++;

// --- ยิงทะเบียนจริงทั้งเล่ม ---
$raws = array_filter(array_map('rtrim', file(__DIR__ . '/fixtures/register_codes.txt')));
$okRows=0; $badRows=0; $pieces=0; $problems=[];
foreach ($raws as $raw) {
  $r = fsn_expand_register_code($raw);
  if ($r['problem']==='' && $r['codes']) { $okRows++; $pieces += count($r['codes']); }
  else { $badRows++; if(count($problems)<10) $problems[] = mb_substr(str_replace("\n",' ',$raw),0,46).'  => '.$r['problem']; }
}
printf("\nทะเบียนจริง %d แถว\n  แปลงได้ %d แถว (%.1f%%) ออกมาเป็น %d ชิ้น\n  ยังแปลงไม่ได้ %d แถว\n",
  count($raws), $okRows, 100*$okRows/count($raws), $pieces, $badRows);
foreach($problems as $p) echo "    $p\n";
exit($fail?1:0);
