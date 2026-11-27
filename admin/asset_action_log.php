<?php
session_start();
require_once __DIR__ . '/../assets/roles.php';
kp_require_cap('log.view', '../');
require '../config/db.php';

// ดึงข้อมูลประวัติทั้งหมด (ไม่ใช้ LIMIT แล้ว เพราะ DataTables จะจัดการให้)
$sql = "SELECT
            l.*,
            u.username,
            u.name AS user_name,
            -- ถ้าครุภัณฑ์ถูกลบไปแล้ว ถอยไปอ่านจาก details ที่บันทึกไว้ตอนนั้น
            -- แต่ต้องเช็กว่าเป็นข้อความจริง ๆ เพราะแถวชนิด edit เก็บ name เป็น
            -- อ็อบเจกต์ {old,new} ถ้าดึงมาตรง ๆ หน้าเว็บจะโชว์ JSON ดิบในช่องชื่อ
            COALESCE(a.asset_code,
                CASE WHEN JSON_TYPE(JSON_EXTRACT(l.details, '$.asset_code')) = 'STRING'
                     THEN JSON_UNQUOTE(JSON_EXTRACT(l.details, '$.asset_code')) END,
                JSON_UNQUOTE(JSON_EXTRACT(l.details, '$._asset.asset_code'))) AS asset_code,
            COALESCE(a.name,
                CASE WHEN JSON_TYPE(JSON_EXTRACT(l.details, '$.name')) = 'STRING'
                     THEN JSON_UNQUOTE(JSON_EXTRACT(l.details, '$.name')) END,
                JSON_UNQUOTE(JSON_EXTRACT(l.details, '$._asset.name'))) AS asset_name
        FROM asset_action_log l
        LEFT JOIN users u ON l.user_id = u.user_id
        LEFT JOIN assets a ON l.asset_id = a.asset_id
        ORDER BY l.action_time DESC";
$logs = $conn->query($sql)->fetchAll();

$departments = $conn->query("SELECT department_id, name FROM departments")->fetchAll(PDO::FETCH_KEY_PAIR);
$categories = $conn->query("SELECT category_id, name FROM categories")->fetchAll(PDO::FETCH_KEY_PAIR);
$locations = $conn->query("SELECT location_id, name FROM locations")->fetchAll(PDO::FETCH_KEY_PAIR);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <title>ประวัติการเคลื่อนไหว - ระบบจัดการครุภัณฑ์</title>
    <link href="../assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/vendor/fontawesome/css/all.min.css">
    <link rel="stylesheet" href="../assets/vendor/datatables/dataTables.bootstrap5.min.css">
    <?php require_once __DIR__ . '/../assets/kp_assets.php'; ?>
<link rel="stylesheet" href="<?= kp_asset('admin/css/asset_action_log.css', '../') ?>">
    <style>
        .dataTables_wrapper .pagination .page-item.active .page-link { background-color: var(--kp-crest); border-color: var(--kp-crest); color: var(--kp-on-crest); }
        .dataTables_filter input { border-radius: 8px; padding: 5px 10px; border: 1px solid #ced4da; }
    </style>
</head>
<body>
<?php include 'header.php'; ?>
<div class="container fade-in mt-4">
    <div class="page-header mb-3" style="background: var(--kp-gradient); color: white; padding: 2rem; border-radius: 20px; box-shadow: 0 10px 30px rgba(var(--kp-crest-rgb), 0.2);">
        <h4 class="m-0"><i class="fas fa-history me-2"></i> ประวัติการเคลื่อนไหว (Activity Log)</h4>
    </div>
    
    <div class="table-container bg-white p-4" style="border-radius: 16px; box-shadow: 0 10px 25px rgba(0,0,0,0.05);">
        <div class="table-responsive">
            <table id="logTable" class="table table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>วัน-เวลา</th>
                        <th>ประเภท</th>
                        <th>ครุภัณฑ์</th>
                        <th>ผู้ดำเนินการ</th>
                        <th>รายละเอียด</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($logs as $log): ?>
                        <tr>
                            <td><?= htmlspecialchars($log['action_time']) ?></td>
                            <td>
                                <?php
                                // ชนิดการกระทำทั้งหมดที่ระบบบันทึก (ดู migration 006)
                                $actionLabels = [
                                    'add'     => ['bg-success',            'fa-plus',         'เพิ่มครุภัณฑ์'],
                                    'edit'    => ['bg-warning text-dark',  'fa-edit',         'อัปเดต/แก้ไข'],
                                    'delete'  => ['bg-danger',             'fa-trash',        'ลบครุภัณฑ์'],
                                    'borrow'  => ['bg-info',               'fa-hand-holding', 'ขอยืม'],
                                    'approve' => ['bg-primary',            'fa-check',        'อนุมัติการยืม'],
                                    'reject'  => ['bg-secondary',          'fa-xmark',        'ปฏิเสธการยืม'],
                                    'return'  => ['bg-success',            'fa-rotate-left',  'คืนครุภัณฑ์'],
                                ];
                                [$cls, $icon, $label] = $actionLabels[$log['action_type']]
                                    ?? ['bg-secondary', 'fa-sync', $log['action_type']];
                                printf('<span class="badge %s"><i class="fas %s"></i> %s</span>',
                                    $cls, $icon, htmlspecialchars($label));
                                ?>
                            </td>
                            <td>
                                <strong class="text-primary"><?= htmlspecialchars($log['asset_code'] ?? 'N/A') ?></strong><br>
                                <small class="text-muted"><?= htmlspecialchars($log['asset_name'] ?? 'N/A') ?></small>
                            </td>
                            <td>
                                <i class="fas fa-user-circle text-muted me-1"></i>
                                <?php
                                // บัญชีที่ถูกลบไปแล้ว user_id จะเป็น NULL (ON DELETE SET NULL)
                                // จึงถอยไปใช้ชื่อที่บันทึกไว้ในแถวประวัติตอนนั้น
                                $actor = $log['user_name'] ?: ($log['username'] ?: $log['actor_name']);
                                echo htmlspecialchars($actor ?: 'ไม่ทราบ');
                                if (!$log['user_id'] && $actor) {
                                    echo ' <span class="badge bg-secondary">บัญชีถูกลบแล้ว</span>';
                                }
                                ?>
                            </td>
                            <td>
                                <?php if ($log['action_type'] === 'add'): ?>
                                    <button class="btn btn-sm btn-outline-success view-add-details-btn" data-details='<?= htmlspecialchars($log['details'], ENT_QUOTES) ?>'><i class="fas fa-search"></i> ดูข้อมูล</button>
                                <?php elseif ($log['action_type'] === 'edit' && $log['details'] && $log['details'] !== 'null'): ?>
                                    <button class="btn btn-sm btn-outline-warning text-dark view-diff-btn" data-details='<?= htmlspecialchars($log['details'], ENT_QUOTES) ?>'><i class="fas fa-search"></i> ดูข้อมูล</button>
                                <?php elseif ($log['action_type'] === 'delete'): ?>
                                    <button class="btn btn-sm btn-outline-danger view-delete-details-btn" data-details='<?= htmlspecialchars($log['details'], ENT_QUOTES) ?>'><i class="fas fa-search"></i> ดูข้อมูล</button>
                                <?php elseif (!empty($log['details']) && $log['details'] !== 'null'): ?>
                                    <button class="btn btn-sm btn-outline-info view-add-details-btn" data-details='<?= htmlspecialchars($log['details'], ENT_QUOTES) ?>'><i class="fas fa-search"></i> ดูข้อมูล</button>
                                <?php else: ?>
                                    <span class="text-muted small">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="modal fade" id="detailsModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content" style="border-radius: 15px; overflow: hidden;">
      <div class="modal-header bg-dark text-white">
        <h5 class="modal-title" id="detailsModalLabel"><i class="fas fa-file-alt me-2"></i> รายละเอียดการบันทึก</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body p-4" id="detailsContent"></div>
    </div>
  </div>
</div>

<script src="../assets/vendor/jquery/jquery.min.js"></script>
<script src="../assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
<script src="../assets/vendor/datatables/jquery.dataTables.min.js"></script>
<script src="../assets/vendor/datatables/dataTables.bootstrap5.min.js"></script>

<script>
window.departmentMap = <?= json_encode($departments, JSON_UNESCAPED_UNICODE) ?>;
window.categoryMap = <?= json_encode($categories, JSON_UNESCAPED_UNICODE) ?>;
window.locationMap = <?= json_encode($locations, JSON_UNESCAPED_UNICODE) ?>;

// ฟังก์ชัน format ข้อมูลเดิมของคุณ
function formatFieldName(key) {
    const map = { 'department_id': 'แผนก', 'category_id': 'หมวดหมู่', 'location_id': 'สถานที่', 'status': 'สถานะ', 'name': 'ชื่อ', 'note': 'หมายเหตุ' };
    return map[key] || key;
}
function formatFieldValue(key, value) {
    if(!value) return '-';
    if(key === 'department_id') return window.departmentMap[value] || value;
    if(key === 'category_id') return window.categoryMap[value] || value;
    if(key === 'location_id') return window.locationMap[value] || value;
    return value;
}

$(document).ready(function() {
    // ใช้งาน DataTables
    $('#logTable').DataTable({
        "language": {
            "sLengthMenu": "แสดง _MENU_ รายการ",
            "sZeroRecords": "ไม่พบข้อมูลการบันทึก",
            "sInfo": "แสดง _START_ ถึง _END_ จากทั้งหมด _TOTAL_ รายการ",
            "sSearch": "🔍 ค้นหา (ชื่อ, รหัส, คนทำ):",
            "oPaginate": { "sPrevious": "ย้อนกลับ", "sNext": "ถัดไป" }
        },
        "order": [[0, 'desc']], // เรียงวันที่ล่าสุดขึ้นก่อน
        "pageLength": 15
    });

    // Script ปุ่มดูรายละเอียด (ใช้ Logic เดิมของคุณเพื่อความปลอดภัย)
    $('.table-responsive').on('click', '.view-diff-btn', function() {
        let diff = JSON.parse($(this).attr('data-details') || '{}');
        let html = '<table class="table table-bordered"><thead><tr class="table-light"><th>หัวข้อ</th><th>ข้อมูลเดิม</th><th>ข้อมูลใหม่ (ที่ถูกเปลี่ยน)</th></tr></thead><tbody>';
        for (const key in diff) {
            if(key === 'action' || key === 'note' || key === 'ip') continue; // ข้ามข้อมูลเชิงระบบ
            if(key.charAt(0) === '_') continue; // คีย์ภายใน เช่น _asset ที่เก็บไว้อ้างอิงเฉย ๆ
            let fName = formatFieldName(key);
            let oVal = formatFieldValue(key, diff[key]?.old);
            let nVal = formatFieldValue(key, diff[key]?.new || diff[key]); // รองรับรูปแบบที่บันทึกมาจาก QR Update
            html += `<tr><td class="fw-bold">${fName}</td><td class="text-muted text-decoration-line-through">${oVal}</td><td class="text-success fw-bold">${nVal}</td></tr>`;
        }
        
        // ถ้ามี Note แนบมาจากการสแกน QR
        if(diff.note) {
            html += `<tr><td class="fw-bold bg-light">หมายเหตุ</td><td colspan="2" class="text-primary">${diff.note}</td></tr>`;
        }
        html += '</tbody></table>';
        $('#detailsContent').html(html);
        new bootstrap.Modal(document.getElementById('detailsModal')).show();
    });

    $('.table-responsive').on('click', '.view-add-details-btn, .view-delete-details-btn', function() {
        let details = JSON.parse($(this).attr('data-details') || '{}');
        let html = '<table class="table table-bordered"><tbody>';
        for (const key in details) {
            if (key === 'action' || key === 'asset_id') continue;
            html += `<tr><td class="fw-bold bg-light w-25">${formatFieldName(key)}</td><td>${formatFieldValue(key, details[key])}</td></tr>`;
        }
        html += '</tbody></table>';
        $('#detailsContent').html(html);
        new bootstrap.Modal(document.getElementById('detailsModal')).show();
    });
});
</script>
</body>
</html>