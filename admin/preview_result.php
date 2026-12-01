<?php
require_once 'auth_check.php';
require_once 'includes/permission_helper.php';
requirePermission('results');
require_once __DIR__ . '/../includes/result_sheet.php';
ensureResultsSchema($conn);

$session_id = intval($_GET['session_id'] ?? 0);
$term_id    = intval($_GET['term_id']    ?? 0);
$class_id   = intval($_GET['class_id']   ?? 0);
$student_id = intval($_GET['student_id'] ?? 0);

$sheet = loadResultSheet($conn, $student_id, $session_id, $term_id);
$back = "publish_results.php?session_id=$session_id&term_id=$term_id&class_id=$class_id";
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Result Preview | G.O.L.A Admin</title>
<style>
body{margin:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif}
.rs-wrap{padding:20px 12px}
.bar{max-width:800px;margin:0 auto 14px;display:flex;justify-content:space-between;align-items:center;gap:12px}
.bar a{color:#002C47;font-weight:700;text-decoration:none}
.bar button{background:#002C47;color:#fff;border:0;border-radius:8px;padding:10px 18px;font-weight:700;cursor:pointer}
@media print{.bar{display:none!important}}
</style>
</head>
<body>
<div class="rs-wrap">
    <div class="bar">
        <a href="<?php echo $back; ?>">&larr; Back to class</a>
        <?php if ($sheet): ?><button onclick="window.print()">Print</button><?php endif; ?>
    </div>
    <?php if ($sheet): ?>
        <?php renderResultSheet($sheet, '../', empty($sheet['summary']['published']) ? 'NOT PUBLISHED' : ''); ?>
    <?php else: ?>
        <p style="text-align:center">No scores have been entered for this student in this term.</p>
    <?php endif; ?>
</div>
</body>
</html>
