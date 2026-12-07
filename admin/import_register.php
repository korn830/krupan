<?php
/**
 * นำเข้าบัญชีครุภัณฑ์คงเหลือ (ทะเบียนจริงของวิทยาลัย)
 *
 * ขั้นตอน (ผู้ดูแลไม่ต้องใช้บรรทัดคำสั่ง เพราะโฮสต์จริงอาจไม่มี shell)
 *   1. อัปโหลดไฟล์ .xlsx
 *   2. ดูตัวอย่างผลก่อน: จะนำเข้ากี่ชิ้น แถวไหนมีปัญหา ยังไม่เขียนอะไรลงฐานข้อมูล
 *   3. กดยืนยัน ระบบเขียนทั้งหมดในทรานแซกชันเดียว
 *
 * รันซ้ำได้ปลอดภัย: เลขที่มีอยู่แล้วถูกข้าม ไม่ทับและไม่ซ้ำ
 * ตรรกะทั้งหมดอยู่ใน assets/register_import.php หน้านี้แค่ต่อเข้ากับเบราว์เซอร์
 */

session_start();
require_once __DIR__ . '/../assets/roles.php';
kp_require_cap('asset.import', '../');

require '../config/db.php';
require_once dirname(__DIR__) . '/assets/register_import.php';

const KP_REG_UPLOAD_MAX = 15 * 1024 * 1024;

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

/** ไฟล์ที่อัปโหลดเก็บในโฟลเดอร์ชั่วคราวของระบบ ไม่ใช่ uploads/ เพราะโฟลเดอร์นั้นเปิดจากเว็บได้ */
function kp_reg_staged_path(): ?string
{
    $p = $_SESSION['register_import']['path'] ?? '';
    if (!is_string($p) || $p === '') {
        return null;
    }
    $tmp = realpath(sys_get_temp_dir());
    $real = realpath($p);
    if ($real === false || $tmp === false || dirname($real) !== $tmp
        || !preg_match('/^kp_register_[0-9a-f]{16}\.xlsx$/', basename($real))) {
        return null;
    }
    return $real;
}

function kp_reg_discard(): void
{
    $p = kp_reg_staged_path();
    if ($p !== null) {
        @unlink($p);
    }
    unset($_SESSION['register_import']);
}

function kp_reg_h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$error = '';
$plan = null;
$result = null;
$staged = kp_reg_staged_path();

// ฐานข้อมูลที่ยังไม่ได้รัน migration จะนำเข้าไม่ได้ บอกให้ชัดแทนที่จะพังกลางทาง
$schemaProblems = kp_register_schema_problems($conn);
if ($schemaProblems) {
    kp_reg_discard();
    $staged = null;
}

// ---------- ดาวน์โหลดรายงานปัญหา ----------
if (!$schemaProblems && isset($_GET['download']) && $_GET['download'] === 'issues') {
    if ($staged === null) {
        http_response_code(404);
        exit('ไม่พบไฟล์ที่อัปโหลดไว้ กรุณาอัปโหลดใหม่');
    }
    try {
        $csv = kp_register_issues_csv(kp_register_plan(kp_xlsx_read($staged), kp_register_context($conn)));
    } catch (Throwable $e) {
        http_response_code(500);
        exit('สร้างรายงานไม่สำเร็จ');
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="register_import_issues.csv"');
    header('X-Content-Type-Options: nosniff');
    echo $csv;
    exit;
}

if (!$schemaProblems && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $posted = $_POST['csrf_token'] ?? '';
    if (!is_string($posted) || !hash_equals($csrf, $posted)) {
        $error = 'เกิดข้อผิดพลาดในการส่งข้อมูล กรุณาลองใหม่อีกครั้ง';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'cancel') {
            kp_reg_discard();
            $staged = null;

        } elseif ($action === 'preview') {
            kp_reg_discard();
            $staged = null;
            $f = $_FILES['register_file'] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                $error = 'อัปโหลดไฟล์ไม่สำเร็จ กรุณาเลือกไฟล์ .xlsx';
            } elseif (strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION)) !== 'xlsx') {
                $error = 'รับเฉพาะไฟล์ .xlsx เท่านั้น (ถ้าเป็น .xls ให้เปิดด้วย Excel แล้วบันทึกเป็น .xlsx ก่อน)';
            } elseif ($f['size'] > KP_REG_UPLOAD_MAX) {
                $error = 'ไฟล์ใหญ่เกิน 15 MB';
            } elseif (file_get_contents($f['tmp_name'], false, null, 0, 4) !== "PK\x03\x04") {
                $error = 'ไฟล์นี้ไม่ใช่ .xlsx ที่ถูกต้อง';
            } else {
                $dest = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR
                      . 'kp_register_' . bin2hex(random_bytes(8)) . '.xlsx';
                if (!move_uploaded_file($f['tmp_name'], $dest)) {
                    $error = 'เก็บไฟล์ชั่วคราวไม่สำเร็จ';
                } else {
                    $_SESSION['register_import'] = ['path' => $dest, 'name' => basename((string)$f['name'])];
                    $staged = kp_reg_staged_path();
                }
            }

        } elseif ($action === 'apply') {
            if ($staged === null) {
                $error = 'ไม่พบไฟล์ที่อัปโหลดไว้ (อาจหมดเวลา) กรุณาอัปโหลดใหม่';
            } else {
                try {
                    // วางแผนใหม่จากไฟล์และฐานข้อมูล ณ ตอนนี้ ไม่เชื่อตัวเลขที่เห็นตอนดูตัวอย่าง
                    set_time_limit(300);
                    $plan = kp_register_plan(kp_xlsx_read($staged), kp_register_context($conn));
                    $result = kp_register_apply(
                        $conn, $plan,
                        ['borrowable' => !empty($_POST['borrowable']), 'create_categories' => !empty($_POST['create_categories'])],
                        isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
                        $_SESSION['name'] ?? null
                    );
                    $result['errors'] = $plan['stats']['errors'];
                    kp_reg_discard();
                    $staged = null;
                    $plan = null;
                } catch (Throwable $e) {
                    $error = $e instanceof RuntimeException ? $e->getMessage() : 'เกิดข้อผิดพลาดระหว่างนำเข้า ไม่มีข้อมูลถูกเขียน';
                    $plan = null;
                }
            }
        }
    }
}

// ---------- มีไฟล์ค้างอยู่ -> แสดงตัวอย่าง ----------
if (!$schemaProblems && $staged !== null && $result === null) {
    try {
        $plan = kp_register_plan(kp_xlsx_read($staged), kp_register_context($conn));
    } catch (Throwable $e) {
        $error = $e instanceof RuntimeException ? $e->getMessage() : 'อ่านไฟล์ไม่สำเร็จ';
        kp_reg_discard();
        $staged = null;
        $plan = null;
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>นำเข้าบัญชีครุภัณฑ์ - ระบบจัดการครุภัณฑ์</title>
    <link href="../assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/vendor/fontawesome/css/all.min.css">
    <?php require_once __DIR__ . '/../assets/kp_assets.php'; ?>
    <link rel="stylesheet" href="<?= kp_asset('assets/css/shared/assets-list.css', '../') ?>">
    <style>
        .reg-stat { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: .75rem; }
        .reg-stat > div { border: 1px solid var(--kp-border, #ddd); border-radius: 10px; padding: .75rem 1rem; }
        .reg-stat b { display: block; font-size: 1.6rem; line-height: 1.2; }
        .reg-stat span { font-size: .85rem; opacity: .8; }
        /* ไม่ใช้ .table-responsive เพราะ assets-list.css บังคับ overflow:visible !important บนจอแคบ
           ทำให้กรอบเลื่อนไม่ทำงานและตารางล้นออกนอกการ์ด */
        .reg-scroll { max-height: 340px; overflow: auto; border-radius: 6px; }
        .reg-scroll thead th { position: sticky; top: 0; background: var(--kp-surface, var(--bs-body-bg, #fff)); z-index: 1; }
        .reg-scroll td { vertical-align: top; font-size: .9rem; }
        .reg-code { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: .85rem; word-break: break-all; }
    </style>
</head>
<body>
<?php include 'header.php'; ?>

<div class="container fade-in">
    <div class="page-header mb-3">
        <h4><i class="fas fa-file-import header-icon"></i> นำเข้าบัญชีครุภัณฑ์คงเหลือ</h4>
    </div>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger" role="alert"><i class="fas fa-circle-exclamation me-2"></i><?= kp_reg_h($error) ?></div>
    <?php endif; ?>

    <?php if ($result !== null): ?>
        <div class="alert alert-success" role="alert">
            <h5 class="alert-heading"><i class="fas fa-circle-check me-2"></i>นำเข้าเสร็จแล้ว</h5>
            <ul class="mb-2">
                <li>เพิ่มครุภัณฑ์ใหม่ <strong><?= number_format($result['inserted']) ?></strong> รายการ</li>
                <?php if ($result['skipped'] > 0): ?><li>ข้าม <?= number_format($result['skipped']) ?> รายการที่มีเลขนี้อยู่ในระบบแล้ว</li><?php endif; ?>
                <?php if ($result['departments_created'] > 0): ?><li>สร้างแผนก/งานใหม่ <?= number_format($result['departments_created']) ?> รายการ</li><?php endif; ?>
                <?php if ($result['categories_created'] > 0): ?><li>สร้างหมวดหมู่ใหม่ <?= number_format($result['categories_created']) ?> รายการ</li><?php endif; ?>
                <?php if ($result['errors'] > 0): ?><li class="text-danger-emphasis">มี <?= number_format($result['errors']) ?> แถวในทะเบียนที่ไม่ได้นำเข้า เพราะเลขมีปัญหา ให้แก้ในไฟล์แล้วอัปโหลดใหม่ ระบบจะนำเข้าเฉพาะที่ยังไม่มี</li><?php endif; ?>
            </ul>
            <a href="list.php" class="btn btn-primary btn-sm"><i class="fas fa-list me-1"></i> ไปที่รายการครุภัณฑ์</a>
            <a href="import_register.php" class="btn btn-outline-secondary btn-sm">นำเข้าไฟล์อื่น</a>
        </div>
    <?php endif; ?>

    <?php if ($schemaProblems): ?>
        <div class="alert alert-warning" role="alert">
            <h6 class="alert-heading"><i class="fas fa-database me-2"></i>ฐานข้อมูลยังไม่พร้อมสำหรับการนำเข้า</h6>
            <ul class="mb-2">
                <?php foreach ($schemaProblems as $msg): ?><li><?= kp_reg_h($msg) ?></li><?php endforeach; ?>
            </ul>
            <span class="small">รันไฟล์ที่ระบุแล้วโหลดหน้านี้ใหม่ ถ้าไม่แน่ใจว่าเคยรันอะไรไปแล้ว ให้ดูคำอธิบายในไฟล์ sql/migrations/ แต่ละไฟล์</span>
        </div>
    <?php endif; ?>

    <?php if (!$schemaProblems && $plan === null && $result === null): ?>
        <div class="card mb-3"><div class="card-body">
            <p>อัปโหลดไฟล์ <b>บัญชีครุภัณฑ์คงเหลือ (.xlsx)</b> ซึ่งแต่ละชีทคือหนึ่งแผนก/งาน
               ระบบจะแสดงตัวอย่างผลให้ดูก่อน <b>ยังไม่เขียนอะไรลงฐานข้อมูลจนกว่าจะกดยืนยัน</b></p>
            <ul class="small mb-3">
                <li>ช่วงเลขที่เขียนว่า "ถึง" (เช่น <span class="reg-code">…-632-020 ถึง 021</span>) จะแยกเป็นรายชิ้น</li>
                <li>ชิ้นส่วนของครุภัณฑ์ชุด ("ประกอบ…") ไม่ถูกแยกเป็นครุภัณฑ์ใหม่ แต่เก็บเป็นรายการในรายละเอียดของชุด</li>
                <li>แถวที่เลขซ้ำ เลขผิดรูปแบบ หรือไม่มีเลข จะไม่ถูกนำเข้า และมีรายงานบอกว่าแถวไหน ต้องแก้อะไร</li>
                <li>รันซ้ำได้ปลอดภัย เลขที่มีในระบบแล้วจะถูกข้าม ไม่ซ้ำและไม่ทับ</li>
            </ul>
            <form method="POST" enctype="multipart/form-data" class="row g-2 align-items-end">
                <input type="hidden" name="csrf_token" value="<?= kp_reg_h($csrf) ?>">
                <input type="hidden" name="action" value="preview">
                <div class="col-md-8">
                    <label class="form-label fw-bold" for="register_file">เลือกไฟล์ .xlsx</label>
                    <input type="file" name="register_file" id="register_file" class="form-control" accept=".xlsx" required>
                </div>
                <div class="col-md-4">
                    <button type="submit" class="btn btn-primary w-100"><i class="fas fa-magnifying-glass me-1"></i> ตรวจและดูตัวอย่าง</button>
                </div>
            </form>
        </div></div>
    <?php endif; ?>

    <?php if ($plan !== null):
        $s = $plan['stats'];
        $errors = array_values(array_filter($plan['issues'], fn($i) => $i['level'] === 'error'));
        $warns  = array_values(array_filter($plan['issues'], fn($i) => $i['level'] !== 'error'));
        $fileName = $_SESSION['register_import']['name'] ?? '';
        $near = $s['year_check']['same'] + $s['year_check']['near'];
        $yrTotal = $near + $s['year_check']['far'];
    ?>
        <p class="text-muted">ไฟล์: <b><?= kp_reg_h($fileName) ?></b> — นี่คือตัวอย่าง ยังไม่มีการเขียนข้อมูล</p>

        <div class="reg-stat mb-3">
            <div><b><?= number_format($s['pieces_new']) ?></b><span>ครุภัณฑ์ที่จะเพิ่มใหม่</span></div>
            <div><b><?= number_format($s['pieces_existing']) ?></b><span>มีในระบบแล้ว (ข้าม)</span></div>
            <div><b class="<?= $s['errors'] ? 'text-danger' : '' ?>"><?= number_format($s['errors']) ?></b><span>แถวที่ไม่นำเข้า ต้องแก้</span></div>
            <div><b><?= number_format($s['warnings']) ?></b><span>นำเข้าแต่ควรตรวจ</span></div>
            <div><b><?= number_format($s['value_new']) ?></b><span>มูลค่ารวมที่จะเพิ่ม (บาท)</span></div>
        </div>

        <?php if ($yrTotal > 0): ?>
            <p class="small text-muted">ตรวจความถูกต้องของการอ่านวันที่: ปีงบประมาณในเลขครุภัณฑ์ตรงกับปีที่ได้รับ (ต่างไม่เกิน 1 ปี)
                <?= number_format(100 * $near / $yrTotal, 1) ?>% จาก <?= number_format($yrTotal) ?> ชิ้น</p>
        <?php endif; ?>

        <?php if ($s['sheets_skipped']): ?>
            <div class="alert alert-warning">ข้ามชีทที่ไม่พบหัวตาราง "หมายเลขประจำ": <?= kp_reg_h(implode(', ', $s['sheets_skipped'])) ?></div>
        <?php endif; ?>

        <div class="card mb-3"><div class="card-body">
            <h6 class="card-title">แผนก/งานในไฟล์ (<?= count($plan['sheets']) ?> ชีท)</h6>
            <div class="reg-scroll" style="max-height:260px">
                <table class="table table-sm mb-0">
                    <thead><tr><th>ชีท = แผนก/งาน</th><th class="text-end">แถว</th><th class="text-end">ชิ้นที่ได้</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($plan['sheets'] as $name => $info): ?>
                        <tr>
                            <td><?= kp_reg_h($name) ?></td>
                            <td class="text-end"><?= number_format($info['rows']) ?></td>
                            <td class="text-end"><?= number_format($info['pieces']) ?></td>
                            <td><?= in_array($name, $s['departments_new'], true)
                                ? '<span class="badge text-bg-info">สร้างแผนกใหม่</span>'
                                : '<span class="badge text-bg-secondary">ใช้แผนกเดิม</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div></div>

        <?php if ($errors): ?>
            <div class="card border-danger mb-3"><div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="card-title text-danger mb-0"><i class="fas fa-triangle-exclamation me-1"></i> <?= number_format(count($errors)) ?> แถวที่ไม่ถูกนำเข้า (ต้องแก้ในไฟล์)</h6>
                    <a class="btn btn-sm btn-outline-secondary" href="?download=issues"><i class="fas fa-download me-1"></i> ดาวน์โหลดรายงานทั้งหมด (CSV)</a>
                </div>
                <div class="reg-scroll">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>ชีท</th><th>แถว</th><th>เลขในทะเบียน</th><th>เหตุผล</th></tr></thead>
                        <tbody>
                        <?php foreach (array_slice($errors, 0, 60) as $i): ?>
                            <tr>
                                <td><?= kp_reg_h($i['sheet']) ?></td><td><?= (int)$i['row'] ?></td>
                                <td class="reg-code"><?= kp_reg_h($i['code'] !== '' ? $i['code'] : '(ว่าง) ' . mb_substr($i['name'], 0, 30)) ?></td>
                                <td><?= kp_reg_h($i['reason']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (count($errors) > 60): ?><p class="small text-muted mt-2 mb-0">แสดง 60 แถวแรก ที่เหลืออยู่ในไฟล์ CSV</p><?php endif; ?>
            </div></div>
        <?php endif; ?>

        <?php if ($warns): ?>
            <div class="card mb-3"><div class="card-body">
                <h6 class="card-title"><i class="fas fa-circle-info me-1"></i> <?= number_format(count($warns)) ?> รายการนำเข้าได้ แต่ควรตรวจ (อยู่ใน CSV)</h6>
                <p class="small text-muted mb-0">เช่น จำนวนในทะเบียนไม่ตรงกับจำนวนเลข (ยึดตามเลข) วันที่พิมพ์เป็นข้อความหรือมีแต่ปี ราคาอ่านไม่ได้
                    <?php if ($s['price_blank'] > 0): ?>• ไม่มีราคา <?= number_format($s['price_blank']) ?> แถว<?php endif; ?></p>
            </div></div>
        <?php endif; ?>

        <?php if ($s['categories_missing']): ?>
            <div class="alert alert-secondary">
                <?= number_format(array_sum($s['categories_missing'])) ?> ชิ้นอยู่ในประเภท <?= count($s['categories_missing']) ?> รหัส
                ที่ยังไม่มีหมวดหมู่ผูกรหัสไว้ จะนำเข้าโดยไม่มีหมวดหมู่ (ติ๊กตัวเลือกด้านล่างเพื่อสร้างหมวดหมู่ให้อัตโนมัติจากชื่อประเภทในคู่มือ)
            </div>
        <?php endif; ?>

        <form method="POST" class="card mb-4"><div class="card-body">
            <input type="hidden" name="csrf_token" value="<?= kp_reg_h($csrf) ?>">
            <input type="hidden" name="action" value="apply">
            <h6 class="card-title">ตัวเลือก</h6>
            <div class="form-check mb-1">
                <input class="form-check-input" type="checkbox" name="borrowable" value="1" id="opt_borrowable">
                <label class="form-check-label" for="opt_borrowable">ตั้งให้ "ยืมได้" (ปกติปิดไว้ เพราะทะเบียนรวมของที่ไม่ควรให้ยืม เช่น โต๊ะ ตู้ เครื่องปรับอากาศ)</label>
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="create_categories" value="1" id="opt_cats" <?= $s['categories_missing'] ? '' : 'disabled' ?>>
                <label class="form-check-label" for="opt_cats">สร้างหมวดหมู่ให้ตามรหัสประเภทที่ยังไม่มี (<?= count($s['categories_missing']) ?> หมวด)</label>
            </div>
            <div class="small text-muted mb-3">สถานที่เก็บ: ทะเบียนไม่มีข้อมูลสถานที่ จึงเว้นว่างไว้ให้กรอกภายหลัง</div>
            <button type="submit" class="btn btn-success" id="btnApply" <?= $s['pieces_new'] > 0 ? '' : 'disabled' ?>
                onclick="this.disabled=true;this.form.submit();this.innerHTML='<i class=&quot;fas fa-spinner fa-spin me-1&quot;></i> กำลังนำเข้า...';">
                <i class="fas fa-check me-1"></i> ยืนยันนำเข้า <?= number_format($s['pieces_new']) ?> รายการ
            </button>
            <button type="submit" form="cancelForm" class="btn btn-outline-secondary">ยกเลิก</button>
        </div></form>
        <form method="POST" id="cancelForm">
            <input type="hidden" name="csrf_token" value="<?= kp_reg_h($csrf) ?>">
            <input type="hidden" name="action" value="cancel">
        </form>
    <?php endif; ?>
</div>

<?php require 'footer.php'; ?>
