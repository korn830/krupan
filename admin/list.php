<?php
session_start();
require_once __DIR__ . '/../assets/roles.php';
kp_require_cap('asset.view.all', '../');
require dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/assets/fsn.php'; // กฎการกำหนดหมายเลขพัสดุตามคู่มือสำนักงบประมาณ

$uploadDir = '../uploads/';

/**
 * ปีงบประมาณปัจจุบันเป็น พ.ศ. ใช้เป็นค่าเริ่มต้นของช่องปีงบประมาณ
 * ปีงบประมาณไทยเริ่ม 1 ตุลาคม ของเดือน 10 ขึ้นไปจึงนับเป็นปีถัดไป
 */
$kpBudgetYear = (int)date('Y') + 543 + ((int)date('n') >= 10 ? 1 : 0);

/**
 * ลำดับคุณลักษณะที่ใช้ไปแล้วของแต่ละ ประเภท-ชนิด พร้อมชื่อของและจำนวนชิ้น
 *
 * หน้าเพิ่มครุภัณฑ์เอาไปทำตัวเลือกให้ผู้ดูแลเลือกว่า
 * ของที่กำลังเพิ่มเป็นแบบเดียวกับที่มีอยู่แล้ว หรือเป็นแบบใหม่
 * ถ้าเป็นแบบเดิมต้องใช้เลขชุดที่ 3 เดิม แล้วไปเพิ่มที่ลำดับชิ้นแทน
 *
 * ดึงมาทีเดียวตอนโหลดหน้า จะได้ไม่ต้องเรียก ajax ตอนเลือกประเภท
 */
$kpSerials = [];
foreach ($conn->query(
    "SELECT SUBSTRING_INDEX(asset_code, '-', 2) AS prefix,
            SUBSTRING_INDEX(SUBSTRING_INDEX(asset_code, '-', 3), '-', -1) AS serial,
            MIN(name) AS sample_name,
            COUNT(*)  AS pieces
       FROM assets
      WHERE asset_code REGEXP '^[0-9]{4}-[0-9]{3}-[0-9]{4}'
      GROUP BY prefix, serial
      ORDER BY prefix, serial"
) as $r) {
    $kpSerials[$r['prefix']][] = [
        'serial' => $r['serial'],
        'name'   => $r['sample_name'],
        'pieces' => (int)$r['pieces'],
    ];
}

// Add this PHP block at the top of the file to handle asset data fetching
if (isset($_GET['fetch_asset']) && isset($_GET['id'])) {
    $asset_id = $_GET['id'];
    $stmt = $conn->prepare("SELECT * FROM assets WHERE asset_id = ?");
    $stmt->execute([$asset_id]);
    $asset = $stmt->fetch(PDO::FETCH_ASSOC);
    echo json_encode($asset);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    // กำหนดค่าเริ่มต้นสำหรับข้อความแจ้งเตือน
    $_SESSION['success_message'] = "";
    $_SESSION['error_message'] = "";

    if (isset($_POST['asset_id'])) { // ตรวจจับการแก้ไขครุภัณฑ์
        kp_require_cap('asset.edit', '../');
        $asset_id = $_POST['asset_id'];
        // ดึงข้อมูลเก่าก่อนแก้ไข
        $stmtOld = $conn->prepare("SELECT * FROM assets WHERE asset_id = ?");
        $stmtOld->execute([$asset_id]);
        $oldData = $stmtOld->fetch(PDO::FETCH_ASSOC);

        $name = $_POST['name'];
        $description = $_POST['description'];
        $category_id = $_POST['category_id'];
        $location_id = $_POST['location_id'];
        $department_id = $_POST['department_id'];
        $status = $_POST['status'];
        $purchase_date = !empty($_POST['purchase_date']) ? $_POST['purchase_date'] : null;
        $warranty_expiry = !empty($_POST['warranty_expiry']) ? $_POST['warranty_expiry'] : null;
        $price = $_POST['price'];

        $image_filename = $oldData['image_url']; // ตั้งค่าเริ่มต้นให้เป็นรูปเดิม

        if (isset($_FILES['image_file']) && $_FILES['image_file']['error'] === UPLOAD_ERR_OK) {
            $fileTmpPath = $_FILES['image_file']['tmp_name'];
            $fileName = basename($_FILES['image_file']['name']);
            $fileType = mime_content_type($fileTmpPath);
            $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            $fileExt = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

            if (in_array($fileType, $allowedMimeTypes) && in_array($fileExt, $allowedExtensions)) {
                $newFileName = $asset_id . '_' . time() . '.' . $fileExt;
                $destPath = $uploadDir . $newFileName;
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0755, true);
                }
                if (move_uploaded_file($fileTmpPath, $destPath)) {
                    // ลบรูปเก่าออกหากมี
                    if ($oldData['image_url'] && file_exists($uploadDir . $oldData['image_url'])) {
                        unlink($uploadDir . $oldData['image_url']);
                    }
                    $image_filename = $newFileName;
                } else {
                    $_SESSION['error_message'] = "เกิดข้อผิดพลาดในการอัปโหลดไฟล์ภาพ.";
                    header("Location: list.php");
                    exit;
                }
            } else {
                $_SESSION['error_message'] = "ไฟล์ที่อัปโหลดไม่ใช่ไฟล์รูปที่รองรับ (jpg, png, gif, webp).";
                header("Location: list.php");
                exit;
            }
        }

        try {
            $stmt = $conn->prepare("UPDATE assets 
                SET name = ?, description = ?, category_id = ?, location_id = ?, department_id = ?, status = ?, 
                    purchase_date = ?, warranty_expiry = ?, price = ?, image_url = ?
                WHERE asset_id = ?");
            $stmt->execute([
                $name, 
                $description, 
                $category_id, 
                $location_id, 
                $department_id, 
                $status, 
                $purchase_date, 
                $warranty_expiry, 
                $price, 
                $image_filename, 
                $asset_id
            ]);

            // ดึงข้อมูลใหม่หลังแก้ไข
            $stmtNew = $conn->prepare("SELECT * FROM assets WHERE asset_id = ?");
            $stmtNew->execute([$asset_id]);
            $newData = $stmtNew->fetch(PDO::FETCH_ASSOC);

            // สร้าง diff เพื่อบันทึกการเปลี่ยนแปลง
            $diff = [];
            foreach ($oldData as $key => $oldValue) {
                if ($key === 'asset_id' || $key === 'image_url' || $key === 'created_at' || $key === 'updated_at') {
                    continue; // ข้ามฟิลด์ที่ไม่ต้องการจับผิด
                }
                if (isset($newData[$key]) && $oldValue != $newData[$key]) {
                    $diff[$key] = [
                        'old' => $oldValue,
                        'new' => $newData[$key]
                    ];
                }
            }
            
            if ($oldData['image_url'] !== $image_filename) {
                $diff['image_url'] = [
                    'old' => $oldData['image_url'] ?: 'ไม่มีรูปภาพ',
                    'new' => $image_filename ?: 'ไม่มีรูปภาพ'
                ];
            }

            if (!empty($diff)) {
                // เก็บเลขครุภัณฑ์กับชื่อ ณ ขณะนั้นไว้ด้วย
                // ถ้าครุภัณฑ์ถูกลบภายหลัง asset_id จะกลายเป็น NULL
                // ประวัติการแก้ไขจะได้ยังบอกได้ว่าเป็นของชิ้นไหน ไม่ขึ้น N/A
                // ใช้คีย์ขึ้นต้นด้วยขีดล่าง เพื่อให้หน้าแสดงผลข้ามไป
                // ไม่ไปปนกับรายการฟิลด์ที่เปลี่ยนจริง
                $diff['_asset'] = [
                    'asset_code' => $oldData['asset_code'] ?? null,
                    'name'       => $oldData['name'] ?? null,
                ];
                $logDetails = json_encode($diff, JSON_UNESCAPED_UNICODE);
                $logStmt = $conn->prepare("INSERT INTO asset_action_log (asset_id, action_type, user_id, actor_name, details) VALUES (?, 'edit', ?, ?, ?)");
                $logStmt->execute([$asset_id, $_SESSION['user_id'], $_SESSION['name'] ?? null, $logDetails]);
            }
            
            $_SESSION['success_message'] = "แก้ไขครุภัณฑ์ '{$name}' สำเร็จแล้ว!";
            header("Location: list.php");
            exit;

        } catch (PDOException $e) {
            $_SESSION['error_message'] = "เกิดข้อผิดพลาดในการแก้ไขครุภัณฑ์: " . $e->getMessage();
            header("Location: list.php");
            exit;
        }

    } else { // ตรวจจับการเพิ่มครุภัณฑ์ใหม่
        kp_require_cap('asset.create', '../');
        $asset_code = ''; // ประกอบจาก ประเภท+ชนิด+ลำดับ ด้านล่าง
        $name = $_POST['name'];
        $description = $_POST['description'];
        $category_id = $_POST['category_id'];
        $location_id = $_POST['location_id'];
        $department_id = $_POST['department_id'];
        $status = $_POST['status'];
        $purchase_date = !empty($_POST['purchase_date']) ? $_POST['purchase_date'] : null;
        $warranty_expiry = !empty($_POST['warranty_expiry']) ? $_POST['warranty_expiry'] : null;
        $price = $_POST['price'];

        $image_filename = null;

        // --- หมายเลขพัสดุตามระบบ FSN แบบ 5 ชุดที่วิทยาลัยใช้จริง ---
        //
        //   GGCC-TTT-DDDD-YYF-III
        //
        // ผู้ดูแลกรอก 4 ช่อง: ประเภท (4 หลัก), ชนิด (3 หลัก),
        //                     ปีงบประมาณ, ประเภทเงิน (1 หลัก)
        // อีก 2 ชุดระบบหาให้เอง
        //   DDDD ลำดับคุณลักษณะ — คู่มือให้หน่วยงานกำหนดเองแบบเรียงไม่ซ้ำ
        //   III  ลำดับชิ้น      — เลขวิ่งต่อเนื่องของของชนิดนั้น
        $fsn_class = trim((string)($_POST['fsn_class'] ?? ''));
        $fsn_type  = trim((string)($_POST['fsn_type']  ?? ''));
        $fsn_year  = trim((string)($_POST['fsn_year']  ?? ''));
        $fsn_fund  = trim((string)($_POST['fsn_fund']  ?? ''));

        // ประเภทยึดตามหมวดหมู่ที่เลือกเป็นหลัก ไม่เชื่อค่าที่ส่งมากับฟอร์ม
        // ช่องในหน้าเว็บถูกล็อกไว้ก็จริง แต่ใครก็แก้ค่าที่ส่งมาได้
        // ถ้าไม่ยึดฝั่งนี้ เลขครุภัณฑ์กับหมวดหมู่จะขัดกันเองได้
        $catFsn = null;
        if ($category_id !== '' && $category_id !== null) {
            $catStmt = $conn->prepare("SELECT fsn_class FROM categories WHERE category_id = ?");
            $catStmt->execute([$category_id]);
            $catFsn = $catStmt->fetchColumn();
        }
        if (is_string($catFsn) && preg_match('/^\\d{4}$/', $catFsn)) {
            $fsn_class = $catFsn;
        }

        // ต้องเป็นตัวเลขครบตามจำนวนหลักเท่านั้น ไม่ตัดอักขระอื่นทิ้งเงียบ ๆ
        // เพราะ '71x0' ที่ถูกตัดเหลือ '710' จะกลายเป็นเลขครุภัณฑ์ที่ผิดโดยไม่มีใครรู้
        if (!preg_match('/^\\d{4}$/', $fsn_class) || !preg_match('/^\\d{3}$/', $fsn_type)) {
            $_SESSION['error_message'] = 'กรุณากรอกประเภท 4 หลัก และชนิด 3 หลัก เป็นตัวเลขเท่านั้น — ' . fsn_hint();
            header("Location: list.php");
            exit;
        }

        // ปีงบประมาณรับได้ทั้ง 4 หลัก (2569) และ 2 หลัก (69) แล้วเก็บเป็น 2 หลัก
        if (!preg_match('/^\\d{2}$|^25\\d{2}$|^26\\d{2}$/', $fsn_year)) {
            $_SESSION['error_message'] = 'กรุณากรอกปีงบประมาณเป็น พ.ศ. เช่น 2569 หรือ 69';
            header("Location: list.php");
            exit;
        }
        $fsn_yy = (int)substr($fsn_year, -2);

        // ประเภทเงินเป็นตัวเลขหลักเดียว ความหมายของแต่ละรหัสยังรอยืนยันจากงานพัสดุ
        // จึงไม่จำกัดว่าต้องเป็นค่าใดค่าหนึ่ง แค่ต้องเป็นเลขหลักเดียว
        if (!preg_match('/^\\d$/', $fsn_fund)) {
            $_SESSION['error_message'] = 'กรุณากรอกประเภทเงินเป็นตัวเลขหลักเดียว';
            header("Location: list.php");
            exit;
        }

        $prefix = $fsn_class . '-' . $fsn_type;

        // ลำดับคุณลักษณะ (ชุดที่ 3) มี 2 ทาง
        //   ของแบบเดิมที่มีอยู่แล้ว -> ใช้เลขเดิม แล้วไปเพิ่มที่ลำดับชิ้นแทน
        //                              เช่น คอมพิวเตอร์รุ่นเดิมเครื่องที่ 2 ได้ ...-0001-691-002
        //   ของแบบใหม่             -> ขอเลขถัดไปที่ยังว่าง
        // คู่มือระบุว่าเลขชุดนี้คือ "คุณลักษณะ" ของพัสดุ ของที่เหมือนกันจึงต้องใช้เลขเดียวกัน
        $pickedSerial = trim((string)($_POST['fsn_serial'] ?? ''));
        $next = 0;
        if (preg_match('/^\d{4}$/', $pickedSerial) && $pickedSerial !== '0000') {
            // ต้องเป็นเลขที่มีอยู่จริงกับประเภท+ชนิดนี้ ไม่ให้กรอกเลขใหม่เอง
            // เพราะจะทำให้เลขลำดับคุณลักษณะขาดช่วงโดยไม่มีใครรู้
            $chk = $conn->prepare("SELECT COUNT(*) FROM assets WHERE asset_code LIKE ?");
            $chk->execute([$prefix . '-' . $pickedSerial . '-%']);
            if ((int)$chk->fetchColumn() > 0) {
                $next = (int)$pickedSerial;
            }
        }
        if ($next === 0) {
            $next = fsn_next_serial($conn, $prefix);
        }
        if ($next === 0) {
            $_SESSION['error_message'] = "เลขลำดับของ {$prefix} เต็ม 9999 แล้ว กรุณาใช้ชนิดอื่น";
            header("Location: list.php");
            exit;
        }

        // ลำดับชิ้นนับต่อจากของแบบเดียวกันที่มีอยู่แล้ว ไม่เริ่ม 001 ใหม่ทุกปี
        $itemPrefix = $prefix . '-' . sprintf('%04d', $next);
        $itemNo     = fsn_next_item_no($conn, $itemPrefix);
        if ($itemNo === 0) {
            $_SESSION['error_message'] = "ลำดับชิ้นของ {$itemPrefix} เต็ม 999 แล้ว";
            header("Location: list.php");
            exit;
        }

        $asset_code = fsn_format_full($fsn_class, $fsn_type, $next, $fsn_yy, $fsn_fund, $itemNo);

        // ตรวจซ้ำอีกชั้นเผื่อ prefix ที่ประกอบขึ้นยังไม่ผ่านกฎ เช่น กลุ่มต่ำกว่า 10
        if (!fsn_is_valid($asset_code)) {
            $_SESSION['error_message'] = 'เลขครุภัณฑ์ไม่ถูกรูปแบบตามคู่มือสำนักงบประมาณ — ' . fsn_hint();
            header("Location: list.php");
            exit;
        }
        $stmt = $conn->prepare("SELECT COUNT(*) FROM assets WHERE asset_code = ?");
        $stmt->execute([$asset_code]);
        if ($stmt->fetchColumn() > 0) {
            $_SESSION['error_message'] = "เลขครุภัณฑ์นี้มีอยู่ในระบบแล้ว กรุณาใช้เลขครุภัณฑ์อื่น.";
            header("Location: list.php");
            exit;
        }

        if (isset($_FILES['image_file']) && $_FILES['image_file']['error'] === UPLOAD_ERR_OK) {
            $fileTmpPath = $_FILES['image_file']['tmp_name'];
            $fileName = basename($_FILES['image_file']['name']);
            $fileType = mime_content_type($fileTmpPath);
            $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            $fileExt = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

            if (in_array($fileType, $allowedMimeTypes) && in_array($fileExt, $allowedExtensions)) {
                $newFileName = $asset_code . '_' . time() . '.' . $fileExt;
                $destPath = $uploadDir . $newFileName;
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0755, true);
                }
                if (move_uploaded_file($fileTmpPath, $destPath)) {
                    $image_filename = $newFileName;
                } else {
                    $_SESSION['error_message'] = "เกิดข้อผิดพลาดในการอัปโหลดไฟล์ภาพ.";
                    header("Location: list.php");
                    exit;
                }
            } else {
                $_SESSION['error_message'] = "ไฟล์ที่อัปโหลดไม่ใช่ไฟล์รูปที่รองรับ (jpg, png, gif, webp).";
                header("Location: list.php");
                exit;
            }
        }

        try {
            $stmt = $conn->prepare("INSERT INTO assets 
                (asset_code, name, description, category_id, location_id, department_id, status, purchase_date, warranty_expiry, price, image_url) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $asset_code, 
                $name, 
                $description, 
                $category_id, 
                $location_id, 
                $department_id, 
                $status, 
                $purchase_date, 
                $warranty_expiry, 
                $price, 
                $image_filename
            ]);
            $lastAssetId = $conn->lastInsertId();
            $logDetails = json_encode(['action' => 'add', 'asset_code' => $asset_code, 'name' => $name], JSON_UNESCAPED_UNICODE);
            $logStmt = $conn->prepare("INSERT INTO asset_action_log (asset_id, action_type, user_id, actor_name, details) VALUES (?, 'add', ?, ?, ?)");
            $logStmt->execute([$lastAssetId, $_SESSION['user_id'], $_SESSION['name'] ?? null, $logDetails]);

            $_SESSION['success_message'] = "เพิ่มครุภัณฑ์ '{$name}' สำเร็จแล้ว!";
            header("Location: list.php");
            exit;

        } catch (PDOException $e) {
            $_SESSION['error_message'] = "เกิดข้อผิดพลาดในการเพิ่มครุภัณฑ์: " . $e->getMessage();
            header("Location: list.php");
            exit;
        }
    }
}

// Get total count
$totalAssets = $conn->query("SELECT COUNT(*) FROM assets")->fetchColumn();

// Fetch ALL assets 
$sql = "SELECT a.*, 
                c.name AS category_name,
                l.name AS location_name,
                d.name AS department_name
        FROM assets a
        LEFT JOIN categories c ON a.category_id = c.category_id
        LEFT JOIN locations l ON a.location_id = l.location_id
        LEFT JOIN departments d ON a.department_id = d.department_id
        ORDER BY a.asset_id DESC";
$stmt = $conn->query($sql);
$assets = $stmt->fetchAll();

$categories = $conn->query("SELECT * FROM categories")->fetchAll();
$locations = $conn->query("SELECT * FROM locations")->fetchAll();
$departments = $conn->query("SELECT * FROM departments")->fetchAll();

if (isset($_GET['delete_department'])) {
    $id = (int)$_GET['delete_department'];
    $conn->prepare("UPDATE assets SET department_id = NULL WHERE department_id = ?")->execute([$id]);
    $stmt = $conn->prepare("DELETE FROM departments WHERE department_id = ?");
    $stmt->execute([$id]);
    header("Location: ../departments.php");
    exit;
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>จัดการครุภัณฑ์ - ระบบจัดการครุภัณฑ์</title>
    <link href="../assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/vendor/fontawesome/css/all.min.css">
    <link rel="stylesheet" href="../assets/vendor/datatables/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="../assets/vendor/sweetalert2/sweetalert2.min.css">
    <?php require_once __DIR__ . '/../assets/kp_assets.php'; ?>
<link rel="stylesheet" href="<?= kp_asset('assets/css/shared/assets-list.css', '../') ?>">
    
    <style>
        .dataTables_wrapper .pagination .page-item.active .page-link {
            background-color: var(--kp-crest);
            border-color: var(--kp-crest);
            /* สีหลักพลิกเป็นสีอ่อนในโหมดมืด ตัวอักษรจึงต้องพลิกตามคู่ของมัน */
            color: var(--kp-on-crest);
        }
        .dataTables_filter input {
            border-radius: 8px;
            padding: 5px 10px;
            border: 1px solid #ced4da;
        }
    </style>
</head>
<body>
<?php include(__DIR__ . '/header.php'); ?>

<div class="container fade-in mt-4">
    <div class="page-header mb-3"> 
        <h4>
            <i class="fas fa-boxes-stacked header-icon"></i>
            จัดการครุภัณฑ์
        </h4>
    </div>
    
    <div class="action-section text-start mb-3">
        <?php if (kp_can('asset.create')): ?>
        <button class="btn-add-asset" data-bs-toggle="modal" data-bs-target="#addModal">
            <i class="fas fa-plus icon"></i> เพิ่มครุภัณฑ์
        </button>
        <?php endif; ?>
        <?php if (kp_can('asset.export')): ?>
        <a href="export_excel.php" class="btn-add-asset ms-2" style="background: linear-gradient(135deg, #10b981 0%, #059669 100%);">
            <i class="fas fa-file-excel me-1"></i> Export เป็น Excel
        </a>
        <?php endif; ?>
        <?php if (kp_can('asset.import')): ?>
        <button class="btn btn-primary ms-2" data-bs-toggle="modal" data-bs-target="#importModal">
            <i class="fas fa-file-import me-1"></i> นำเข้าข้อมูล (Import)
        </button>
        <a href="export_template.php" class="btn btn-outline-secondary ms-2 bg-white">
            <i class="fas fa-download me-1"></i> ดาวน์โหลด Template
        </a>
        <?php endif; ?>
    </div>

    <div class="table-container">
        <div class="table-header">
            <h5 class="table-title">
                <span class="icon">📦</span>
                รายการครุภัณฑ์ทั้งหมด
                <span class="badge bg-primary ms-2"><?= $totalAssets ?> รายการ</span>
            </h5>
        </div>
        
        <?php if (count($assets) > 0): ?>
            <div class="table-responsive p-3">
                <table id="assetsTable" class="table table-hover align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>เลขครุภัณฑ์</th>
                            <th>ชื่อรายการ</th>
                            <th>หมวดหมู่</th>
                            <th>สถานที่</th>
                            <th>แผนก</th>
                            <th>สถานะ</th>
                            <th>วันที่ซื้อ</th>
                            <th>รูปภาพ</th>
                            <th class="text-center" width="220">จัดการ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($assets as $row): ?>
                            <tr>
                                <td><?= htmlspecialchars($row['asset_code']) ?></td>
                                <td class="fw-bold text-primary"><?= htmlspecialchars($row['name']) ?></td>
                                <td><?= htmlspecialchars($row['category_name']) ?></td>
                                <td><?= htmlspecialchars($row['location_name']) ?></td>
                                <td><?= htmlspecialchars($row['department_name']) ?></td>
                                <td>
                                    <span class="status-badge" data-status="<?= htmlspecialchars($row['status']) ?>">
                                        <?= htmlspecialchars($row['status']) ?>
                                    </span>
                                </td>
                                <td><?= htmlspecialchars($row['purchase_date']) ?></td>
                                <td>
                                    <?php if ($row['image_url']): ?>
                                        <a href="#" class="asset-image-link" data-img="../uploads/<?= htmlspecialchars($row['image_url']) ?>">
                                            <img src="../uploads/<?= htmlspecialchars($row['image_url']) ?>" alt="รูปครุภัณฑ์" class="asset-image" style="width: 40px; height: 40px; object-fit: cover; border-radius: 5px;">
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <span class="action-buttons">
                                        <?php if (kp_can('asset.edit')): ?>
                                        <button class="btn btn-sm btn-outline-primary edit-btn"
                                                data-id="<?= $row['asset_id'] ?>"
                                                data-bs-toggle="modal"
                                                data-bs-target="#editAssetModal">
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        <?php endif; ?>
                                        <button type="button" class="btn btn-sm btn-outline-dark" 
                                                onclick="showQRModal(<?= $row['asset_id'] ?>, '<?= htmlspecialchars($row['asset_code'], ENT_QUOTES) ?>', '<?= htmlspecialchars($row['name'], ENT_QUOTES) ?>')">
                                            <i class="fas fa-qrcode"></i>
                                        </button>
                                        <?php if (kp_can('asset.delete')): ?>
                                        <button type="button" class="btn btn-sm btn-outline-danger"
                                                onclick="confirmDelete(<?= $row['asset_id'] ?>, '<?= htmlspecialchars($row['name'], ENT_QUOTES) ?>')">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                        <?php endif; ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="empty-state">
                <i class="fas fa-box-open icon"></i>
                <h5>ยังไม่มีข้อมูลครุภัณฑ์</h5>
                <p>คลิกปุ่ม "เพิ่มครุภัณฑ์" เพื่อเริ่มต้นจัดการครุภัณฑ์</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="modal fade" id="addModal" tabindex="-1" aria-labelledby="addModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <form method="POST" class="modal-content" enctype="multipart/form-data">
      <div class="modal-header bg-primary text-white">
        <h5 class="modal-title" id="addModalLabel"><i class="fas fa-plus-circle me-2"></i>เพิ่มครุภัณฑ์ใหม่</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="ปิด"></button>
      </div>
      <div class="modal-body row g-3">
        <div class="col-md-6">
          <label class="form-label">เลขครุภัณฑ์</label>
          <div class="row g-2">
            <div class="col-4">
              <input type="text" name="fsn_class" id="fsn_class" class="form-control"
                     inputmode="numeric" pattern="[0-9]{4}" maxlength="4" placeholder="7110" required
                     title="ประเภท 4 หลัก (2 หลักแรกคือกลุ่ม)">
              <div class="form-text">ประเภท</div>
            </div>
            <div class="col-3">
              <input type="text" name="fsn_type" id="fsn_type" class="form-control"
                     inputmode="numeric" pattern="[0-9]{3}" maxlength="3" placeholder="002" required
                     title="ชนิด 3 หลัก">
              <div class="form-text">ชนิด</div>
            </div>
            <div class="col-3">
              <input type="text" name="fsn_year" id="fsn_year" class="form-control"
                     inputmode="numeric" pattern="[0-9]{2}|25[0-9]{2}|26[0-9]{2}" maxlength="4"
                     value="<?= htmlspecialchars((string)$kpBudgetYear) ?>" required
                     title="ปีงบประมาณ พ.ศ. กรอก 4 หลักหรือ 2 หลักก็ได้">
              <div class="form-text">ปีงบประมาณ</div>
            </div>
            <div class="col-2">
              <input type="text" name="fsn_fund" id="fsn_fund" class="form-control"
                     inputmode="numeric" pattern="[0-9]" maxlength="1" placeholder="1" required
                     list="fsn_fund_list" title="ประเภทเงินที่ใช้ซื้อ 1 หลัก">
              <datalist id="fsn_fund_list">
                <?php foreach (array_keys(fsn_fund_codes_seen()) as $fcode): ?>
                  <option value="<?= htmlspecialchars($fcode) ?>"></option>
                <?php endforeach; ?>
              </datalist>
              <div class="form-text">ประเภทเงิน</div>
            </div>
          </div>
          <div class="row g-2 mt-1">
            <div class="col-8">
              <select name="fsn_serial" id="fsn_serial" class="form-select"
                      title="ถ้าเป็นของแบบเดียวกับที่มีอยู่แล้ว ให้เลือกเลขเดิม ระบบจะเพิ่มลำดับชิ้นให้">
                <option value="">ของแบบใหม่</option>
              </select>
              <div class="form-text">ลำดับคุณลักษณะ</div>
            </div>
            <div class="col-4">
              <input type="text" class="form-control" id="fsn_item_preview" value="auto" readonly
                     title="ลำดับชิ้น ระบบนับต่อจากของแบบเดียวกันที่มีอยู่แล้ว">
              <div class="form-text">ลำดับชิ้น (อัตโนมัติ)</div>
            </div>
          </div>
          <div class="form-text mt-1" id="fsn_help"><?= htmlspecialchars(fsn_hint()) ?></div>
        </div>
        <div class="col-md-6">
          <label class="form-label">ชื่อรายการ</label>
          <input type="text" name="name" class="form-control" required>
        </div>
        <div class="col-md-12">
          <label class="form-label">รายละเอียด</label>
          <textarea name="description" class="form-control"></textarea>
        </div>
        <div class="col-md-4">
          <label class="form-label">หมวดหมู่</label>
          <select name="category_id" class="form-select" required>
            <option value="">-- เลือก --</option>
            <?php foreach ($categories as $c): ?>
              <option value="<?= $c['category_id'] ?>" data-fsn-class="<?= htmlspecialchars($c['fsn_class'] ?? '') ?>"><?= htmlspecialchars($c['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-4">
          <label class="form-label">สถานที่</label>
          <select name="location_id" class="form-select" required>
            <option value="">-- เลือก --</option>
            <?php foreach ($locations as $l): ?>
              <option value="<?= $l['location_id'] ?>"><?= htmlspecialchars($l['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-4">
          <label class="form-label">แผนก</label>
          <select name="department_id" class="form-select" required>
            <option value="">-- เลือก --</option>
            <?php foreach ($departments as $d): ?>
              <option value="<?= $d['department_id'] ?>"><?= htmlspecialchars($d['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-4">
          <label class="form-label">สถานะ</label>
          <select name="status" class="form-select">
            <option value="ใช้งานปกติ">ใช้งานปกติ</option>
            <option value="ชำรุด">ชำรุด</option>
            <option value="ส่งซ่อม">ส่งซ่อม</option>
            <option value="จำหน่าย">จำหน่าย</option>
          </select>
        </div>
        <div class="col-md-4">
          <label class="form-label">วันที่ซื้อ</label>
          <input type="date" name="purchase_date" class="form-control">
        </div>
        <div class="col-md-4">
          <label class="form-label">วันหมดประกัน</label>
          <input type="date" name="warranty_expiry" class="form-control">
        </div>
        <div class="col-md-6">
          <label class="form-label">ราคาซื้อ (บาท)</label>
          <input type="number" step="0.01" name="price" class="form-control">
        </div>
        <div class="col-md-6">
          <label class="form-label">อัปโหลดรูปภาพ</label>
          <input type="file" name="image_file" accept="image/*" class="form-control">
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-primary"><i class="fas fa-save me-1"></i> บันทึก</button>
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">ยกเลิก</button>
      </div>
    </form>
  </div>
</div>

<div class="modal fade" id="editAssetModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <form id="editAssetForm" method="POST" enctype="multipart/form-data">
      <div class="modal-content">
        <div class="modal-header bg-warning text-dark">
          <h5 class="modal-title" id="editAssetModalLabel"><i class="fas fa-edit me-2"></i>แก้ไขข้อมูลครุภัณฑ์</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button>
        </div>
        <div class="modal-body row g-3">
          <input type="hidden" name="asset_id" id="edit_asset_id">
          <div class="col-md-6">
            <label class="form-label">เลขครุภัณฑ์</label>
            <input type="text" name="asset_code" id="edit_asset_code" class="form-control" required readonly>
          </div>
          <div class="col-md-6">
            <label class="form-label">ชื่อรายการ</label>
            <input type="text" name="name" id="edit_name" class="form-control" required>
          </div>
          <div class="col-md-12">
            <label class="form-label">รายละเอียด</label>
            <textarea name="description" id="edit_description" class="form-control"></textarea>
          </div>
          <div class="col-md-4">
            <label class="form-label">หมวดหมู่</label>
            <select name="category_id" id="edit_category_id" class="form-select" required>
              <option value="">-- เลือก --</option>
              <?php foreach ($categories as $c): ?>
                <option value="<?= $c['category_id'] ?>" data-fsn-class="<?= htmlspecialchars($c['fsn_class'] ?? '') ?>"><?= htmlspecialchars($c['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label">สถานที่</label>
            <select name="location_id" id="edit_location_id" class="form-select" required>
              <option value="">-- เลือก --</option>
              <?php foreach ($locations as $l): ?>
                <option value="<?= $l['location_id'] ?>"><?= htmlspecialchars($l['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label">แผนก</label>
            <select name="department_id" id="edit_department_id" class="form-select" required>
              <option value="">-- เลือก --</option>
              <?php foreach ($departments as $d): ?>
                <option value="<?= $d['department_id'] ?>"><?= htmlspecialchars($d['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label">สถานะ</label>
            <select name="status" id="edit_status" class="form-select">
              <option value="ใช้งานปกติ">ใช้งานปกติ</option>
              <option value="ถูกยืม">ถูกยืม (นำไปใช้งาน)</option>
              <option value="ชำรุด">ชำรุด</option>
              <option value="ส่งซ่อม">ส่งซ่อม</option>
              <option value="จำหน่าย">จำหน่าย</option>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label">วันที่ซื้อ</label>
            <input type="date" name="purchase_date" id="edit_purchase_date" class="form-control">
          </div>
          <div class="col-md-4">
            <label class="form-label">วันหมดประกัน</label>
            <input type="date" name="warranty_expiry" id="edit_warranty_expiry" class="form-control">
          </div>
          <div class="col-md-6">
            <label class="form-label">ราคาซื้อ (บาท)</label>
            <input type="number" step="0.01" name="price" id="edit_price" class="form-control">
          </div>
          <div class="col-md-6">
            <label class="form-label">อัปโหลดรูปภาพใหม่ (ถ้ามี)</label>
            <input type="file" name="image_file" id="edit_image_file" accept="image/*" class="form-control">
            <small class="text-muted">รูปภาพปัจจุบัน: <span id="current_image_name">ไม่มี</span></small>
            <div id="current_image_preview" class="mt-2"></div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-warning text-dark"><i class="fas fa-save me-1"></i> บันทึกการแก้ไข</button>
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">ยกเลิก</button>
        </div>
      </div>
    </form>
  </div>
</div>

<div class="modal fade" id="imagePreviewModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">ดูรูปภาพครุภัณฑ์</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button>
      </div>
      <div class="modal-body text-center">
        <img id="previewImage" src="" alt="รูปครุภัณฑ์ขนาดใหญ่" style="max-width:100%; max-height:70vh; border-radius:12px;">
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="qrModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content qr-modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="qrModalLabel"><span class="qr-icon">📱</span> QR Code ครุภัณฑ์</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body qr-modal-body">
                <div class="qr-asset-info">
                    <p><strong>รหัสครุภัณฑ์:</strong> <span id="qrAssetCode">-</span></p>
                    <p><strong>ชื่อครุภัณฑ์:</strong> <span id="qrAssetName">-</span></p>
                </div>
                <div class="qr-code-display">
                    <img id="qrCodeImage" src="" alt="QR Code">
                </div>
                <div class="qr-scan-info">
                    <span class="scan-icon">ℹ️</span>
                    <span>แอดมินสแกน QR Code เพื่อจัดการสถานะครุภัณฑ์</span>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-print-qr" onclick="printQR()">🖨️ พิมพ์</button>
                <a id="qrDownloadLink" href="" download="" class="btn-download-qr">💾 ดาวน์โหลด</a>
                <button type="button" class="btn-close-modal" data-bs-dismiss="modal">ปิด</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="importModal" tabindex="-1" aria-labelledby="importModalLabel" aria-hidden="true">
  <div class="modal-dialog">
    <form action="import_process.php" method="POST" enctype="multipart/form-data" class="modal-content">
      <div class="modal-header bg-primary text-white">
        <h5 class="modal-title" id="importModalLabel"><i class="fas fa-file-excel me-2"></i>นำเข้าข้อมูลครุภัณฑ์</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="ปิด"></button>
      </div>
      <div class="modal-body">
        <div class="alert alert-info">
          <strong><i class="fas fa-info-circle"></i> คำแนะนำ:</strong><br>
          1. กรุณา <a href="export_template.php" class="alert-link">ดาวน์โหลด Template</a> เพื่อดูรูปแบบคอลัมน์<br>
          2. คอลัมน์ "หมวดหมู่", "สถานที่", "แผนก" ให้ใส่เป็น <b>ตัวเลข ID</b> เท่านั้น<br>
          3. หากรหัสครุภัณฑ์ซ้ำกับที่มีอยู่แล้ว ระบบจะข้ามแถวนั้นไปอัตโนมัติ<br>
          4. ถ้าเป็นไฟล์ <b>บัญชีครุภัณฑ์คงเหลือ</b> ของวิทยาลัย ให้ใช้ <a href="import_register.php" class="alert-link">หน้านำเข้าทะเบียนครุภัณฑ์</a> แทน
        </div>
        <div class="mb-3">
          <label class="form-label fw-bold">เลือกไฟล์ Excel (.xlsx, .xls)</label>
          <input type="file" name="excel_file" class="form-control" accept=".xlsx, .xls" required>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-success"><i class="fas fa-upload me-1"></i> เริ่มการนำเข้า</button>
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">ยกเลิก</button>
      </div>
    </form>
  </div>
</div>

<script src="../assets/vendor/jquery/jquery.min.js"></script>
<script src="../assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
<script src="../assets/vendor/datatables/jquery.dataTables.min.js"></script>
<script src="../assets/vendor/datatables/dataTables.bootstrap5.min.js"></script>
<script src="../assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>

<script>
<?php
$deptLocMap = [];
$deptLocRows = $conn->query("SELECT department_id, location_id FROM locations WHERE department_id IS NOT NULL")->fetchAll();
foreach ($deptLocRows as $row) {
    $deptLocMap[$row['department_id']][] = $row['location_id'];
}
?>
window.departmentLocationMap = <?php echo json_encode($deptLocMap, JSON_UNESCAPED_UNICODE); ?>;

$(document).ready(function() {
    // 1. เรียกใช้งาน DataTables
    $('#assetsTable').DataTable({
        "language": {
            "sProcessing": "กำลังดำเนินการ...",
            "sLengthMenu": "แสดง_MENU_ แถว",
            "sZeroRecords": "ไม่พบข้อมูล",
            "sInfo": "แสดง _START_ ถึง _END_ จาก _TOTAL_ แถว",
            "sInfoEmpty": "แสดง 0 ถึง 0 จาก 0 แถว",
            "sInfoFiltered": "(กรองข้อมูล _MAX_ ทุกแถว)",
            "sSearch": "🔍 ค้นหา:",
            "oPaginate": {
                "sFirst": "เริ่มต้น",
                "sPrevious": "ก่อนหน้า",
                "sNext": "ถัดไป",
                "sLast": "สุดท้าย"
            }
        },
        "order": [[0, 'desc']], 
        "pageLength": 10 
    });

    // 2. แจ้งเตือน SweetAlert2 จาก PHP Session
    <?php if (isset($_SESSION['success_message']) && $_SESSION['success_message'] !== ""): ?>
        Swal.fire({
            icon: 'success',
            title: 'สำเร็จ!',
            text: '<?= htmlspecialchars($_SESSION['success_message']) ?>',
            timer: 3000,
            showConfirmButton: true
        });
        <?php unset($_SESSION['success_message']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['error_message']) && $_SESSION['error_message'] !== ""): ?>
        Swal.fire({
            icon: 'error',
            title: 'แจ้งเตือน!',
            text: '<?= htmlspecialchars($_SESSION['error_message']) ?>'
        });
        <?php unset($_SESSION['error_message']); ?>
    <?php endif; ?>
});

// 3. ฟังก์ชันลบข้อมูลด้วย SweetAlert2
function confirmDelete(id, name) {
    Swal.fire({
        title: 'ยืนยันการลบ?',
        html: `คุณแน่ใจหรือไม่ที่จะลบ <b>${name}</b>?<br><small class="text-danger">* ข้อมูลนี้จะไม่สามารถกู้คืนได้</small>`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#6c757d',
        confirmButtonText: '<i class="fas fa-trash"></i> ใช่, ลบข้อมูล!',
        cancelButtonText: 'ยกเลิก'
    }).then((result) => {
        if (result.isConfirmed) {
            window.location.href = `../delete.php?type=asset&id=${id}`;
        }
    });
}

// 4. ฟังก์ชันจัดการ QR Code
function showQRModal(assetId, assetCode, assetName) {
    document.getElementById('qrAssetCode').textContent = assetCode;
    document.getElementById('qrAssetName').textContent = assetName;
    const qrUrl = 'generate_qr.php?id=' + assetId;
    document.getElementById('qrCodeImage').src = qrUrl;
    const downloadLink = document.getElementById('qrDownloadLink');
    downloadLink.href = qrUrl;
    downloadLink.download = 'qr_' + assetCode + '.png';
    const modal = new bootstrap.Modal(document.getElementById('qrModal'));
    modal.show();
}

// แก้ไขฟังก์ชัน printQR ให้สะอาดและทำงานได้ถูกต้อง
function printQR() {
    const qrImage = document.getElementById('qrCodeImage').src;
    const assetCode = document.getElementById('qrAssetCode').textContent;
    const assetName = document.getElementById('qrAssetName').textContent;
    
    // สร้างหน้าต่างใหม่
    const printWindow = window.open('', '_blank', 'width=500,height=600');
    
    // เขียน HTML ลงในหน้าต่างใหม่
    printWindow.document.write(`
        <!DOCTYPE html>
        <html lang="th">
        <head>
            <title>พิมพ์ QR Code - ${assetCode}</title>
            <style>
                body { text-align: center; font-family: sans-serif; margin-top: 50px; }
                img { max-width: 300px; margin: 20px 0; }
                .info { font-size: 18px; margin-bottom: 10px; }
            </style>
        </head>
        <body>
            <h2>🏢 QR Code ครุภัณฑ์</h2>
            <div class="info"><strong>รหัส:</strong> ${assetCode}</div>
            <div class="info"><strong>ชื่อ:</strong> ${assetName}</div>
            <img src="${qrImage}" alt="QR Code">
            <p><small>ระบบจัดการครุภัณฑ์ วิทยาลัยการอาชีพวังไกลกังวล</small></p>
</body>
        </html>
    `);
    
    printWindow.document.close();
    
    // สั่งพิมพ์หลังจากโหลดเสร็จ 500ms
    setTimeout(() => { 
        printWindow.print(); 
        printWindow.close(); 
    }, 500);
}
</script>


<script>
// ผูกหมวดหมู่เข้ากับ "ประเภท" 4 หลักของเลขครุภัณฑ์
// เลือกหมวดหมู่แล้วช่องประเภทเปลี่ยนตามทันที และล็อกไว้ไม่ให้พิมพ์ทับ
// เพื่อให้เลขครุภัณฑ์ตรงกับหมวดหมู่เสมอ ฝั่งเซิร์ฟเวอร์ก็ยึดหมวดหมู่เป็นหลักเช่นกัน
(function () {
  var GROUPS  = <?= json_encode(fsn_groups($conn), JSON_UNESCAPED_UNICODE) ?>;
  var SERIALS = <?= json_encode($kpSerials, JSON_UNESCAPED_UNICODE) ?>;
  var cls  = document.getElementById("fsn_class");
  var help = document.getElementById("fsn_help");
  if (!cls || !help) return;

  var baseHelp = help.textContent;

  // เติมตัวเลือกลำดับคุณลักษณะจากของที่มีอยู่แล้วใน ประเภท-ชนิด นั้น
  // เลือกของแบบเดิม = ใช้เลขชุดที่ 3 เดิม ระบบจะไปเพิ่มเลขลำดับชิ้นให้แทน
  var typ = document.getElementById("fsn_type");
  var ser = document.getElementById("fsn_serial");
  function fillSerials() {
    if (!ser) return;
    var c = (cls.value || "").replace(/\D/g, "");
    var t = (typ && typ.value || "").replace(/\D/g, "");
    var list = (c.length === 4 && t.length === 3) ? (SERIALS[c + "-" + t] || []) : [];
    ser.innerHTML = "";
    var blank = document.createElement("option");
    blank.value = "";
    blank.textContent = "ของแบบใหม่";
    ser.appendChild(blank);
    list.forEach(function (s) {
      var o = document.createElement("option");
      o.value = s.serial;
      o.textContent = s.serial + " — " + s.name + " (" + s.pieces + " ชิ้น)";
      ser.appendChild(o);
    });
  }
  if (typ) typ.addEventListener("input", fillSerials);
  cls.addEventListener("input", fillSerials);

  function describe() {
    var v = (cls.value || "").replace(/\D/g, "");
    if (v.length >= 2 && GROUPS[v.slice(0, 2)]) {
      help.textContent = "กลุ่ม " + v.slice(0, 2) + " — " + GROUPS[v.slice(0, 2)];
    } else {
      help.textContent = baseHelp;
    }
  }

  // หมวดหมู่ที่ยังไม่ได้ผูกประเภทไว้ ต้องกรอกเอง และบอกให้รู้ว่าควรไปผูกไว้
  function applyCategory(sel) {
    var opt = sel.options[sel.selectedIndex];
    var fsn = opt ? (opt.getAttribute("data-fsn-class") || "") : "";

    if (/^\d{4}$/.test(fsn)) {
      cls.value = fsn;
      cls.readOnly = true;
      cls.classList.add("fsn-locked");
      describe();
      fillSerials();
    } else {
      // ล้างค่าเดิมทิ้งเสมอ ไม่งั้นเลขของหมวดหมู่ก่อนหน้าจะค้างอยู่
      // แล้วถูกบันทึกไปกับหมวดหมู่ใหม่โดยไม่มีใครสังเกต
      cls.value = "";
      cls.readOnly = false;
      cls.classList.remove("fsn-locked");
      help.textContent = sel.value === ""
        ? baseHelp
        : "หมวดหมู่นี้ยังไม่ได้ผูกประเภท กรุณากรอกเอง หรือไปตั้งค่าที่หน้าหมวดหมู่";
      fillSerials();
    }
  }

  cls.addEventListener("input", describe);

  var addSelect = document.querySelector('#addModal select[name="category_id"]');
  if (addSelect) {
    addSelect.addEventListener("change", function () { applyCategory(this); });
    applyCategory(addSelect);
  }
})();
</script>
<script src="js/assets-list.js"></script>

<?php require 'footer.php'; ?>