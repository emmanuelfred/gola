<?php
/**
 * result_sheet.php
 * The printable report sheet. Used by the result checker and the admin preview.
 */
require_once __DIR__ . '/results_helper.php';

/** Everything needed to draw one student's sheet, or null if there is nothing to show. */
function loadResultSheet(mysqli $conn, int $student_id, int $session_id, int $term_id): ?array {
    $stmt = $conn->prepare("SELECT * FROM students WHERE id=?");
    $stmt->bind_param("i", $student_id);
    $stmt->execute();
    $student = $stmt->get_result()->fetch_assoc();

    $stmt = $conn->prepare("
        SELECT r.*, sub.subject_name FROM results r
        JOIN subjects sub ON sub.id = r.subject_id
        WHERE r.student_id=? AND r.session_id=? AND r.term_id=?
        ORDER BY sub.subject_name
    ");
    $stmt->bind_param("iii", $student_id, $session_id, $term_id);
    $stmt->execute();
    $results = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    if (!$student || !$results) return null;

    $stmt = $conn->prepare("SELECT * FROM result_summary WHERE student_id=? AND session_id=? AND term_id=?");
    $stmt->bind_param("iii", $student_id, $session_id, $term_id);
    $stmt->execute();
    $summary = $stmt->get_result()->fetch_assoc() ?: [];

    $stmt = $conn->prepare("SELECT ratings FROM result_ratings WHERE student_id=? AND session_id=? AND term_id=?");
    $stmt->bind_param("iii", $student_id, $session_id, $term_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $ratings = $row ? (json_decode($row['ratings'], true) ?: []) : [];

    // The class the result belongs to, even if the student has since moved up
    $class_id = (int)($summary['class_id'] ?? $results[0]['class_id']);
    $class    = $conn->query("SELECT class_name, arm FROM classes WHERE id=$class_id")->fetch_assoc();
    $session  = $conn->query("SELECT session_name FROM academic_sessions WHERE id=$session_id")->fetch_assoc();
    $term     = $conn->query("SELECT term_name FROM terms WHERE id=$term_id")->fetch_assoc();

    return compact('student', 'results', 'summary', 'ratings', 'class', 'session', 'term');
}

function renderRatingTable(string $title, array $items, array $ratings): void {
    echo '<table class="rs-table rs-ratings"><thead><tr><th class="rs-left">' . htmlspecialchars($title) . '</th>';
    for ($n = 5; $n >= 1; $n--) echo "<th>$n</th>";
    echo '</tr></thead><tbody>';
    foreach ($items as $item) {
        echo '<tr><td class="rs-left">' . htmlspecialchars($item) . '</td>';
        for ($n = 5; $n >= 1; $n--) {
            echo '<td>' . (((int)($ratings[$item] ?? 0)) === $n ? '&#10003;' : '') . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table>';
}

function renderResultSheet(array $d, string $base_path = '../', string $watermark = ''): void {
    $e = fn($v) => htmlspecialchars((string)$v);
    $st = $d['student'];
    $sm = $d['summary'];

    // Results saved before the upgrade were scored 20 / 20 / 60
    $old = false;
    foreach ($d['results'] as $r) if ($r['ca3'] === null) $old = true;

    $total = array_sum(array_column($d['results'], 'total_score'));
    $count = count($d['results']);
    $average = $count ? round($total / $count, 2) : 0;
    $overall = gradeFor($average);

    $name = trim($st['last_name'] . ', ' . $st['first_name'] . ' ' . ($st['middle_name'] ?? ''));
    $photo = !empty($st['passport_photo']) ? basename($st['passport_photo']) : '';
    $has_photo = $photo && is_file(__DIR__ . '/../uploads/passports/' . $photo);
    $next_term = !empty($sm['next_term_begins']) ? date('j F Y', strtotime($sm['next_term_begins'])) : '';
    $attendance = !empty($sm['attendance_total'])
        ? (int)$sm['attendance_present'] . ' of ' . (int)$sm['attendance_total'] . ' days' : '';

    $info = [
        ['Name' => $name, 'Admission No' => $st['student_id'],
         'Average' => $average . '% (' . $overall['grade'] . ')',
         'Position' => $sm['overall_position'] ?? '', 'Attendance' => $attendance],
        ['Term' => $d['term']['term_name'] ?? '', 'Total Marks' => formatScore($total), 'Sex' => $st['gender']],
        ['No. in Class' => $sm['class_size'] ?? '',
         'Class' => trim(($d['class']['class_name'] ?? '') . ' ' . ($d['class']['arm'] ?? '')),
         'Session' => $d['session']['session_name'] ?? '',
         'Total Obtainable' => $count * 100, 'Next Term Begins' => $next_term],
    ];
    ?>
<style>
.rs-scroll{overflow-x:auto}
.rs-sheet{position:relative;width:100%;min-width:720px;max-width:800px;margin:0 auto;background:#fff;color:#111827;padding:22px;font:12px/1.35 Arial,Helvetica,sans-serif;box-shadow:0 10px 30px rgba(0,0,0,.12);box-sizing:border-box}
.rs-sheet *{box-sizing:border-box;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.rs-head{display:flex;align-items:center;gap:14px;border-bottom:3px solid #002C47;padding-bottom:10px}
.rs-head img.rs-logo{width:68px;height:68px;object-fit:contain}
.rs-head img.rs-photo{width:68px;height:80px;object-fit:cover;border:1px solid #6b7280}
.rs-title{flex:1;text-align:center}
.rs-title h1{margin:0;font-size:20px;font-weight:800;color:#002C47;text-transform:uppercase}
.rs-title p{margin:2px 0 0}
.rs-title .rs-motto{color:#8a6a2f;font-weight:700;letter-spacing:.08em}
.rs-title h2{margin:6px 0 0;font-size:13px;font-weight:800;text-transform:uppercase}
.rs-info{display:grid;grid-template-columns:1.35fr .9fr 1.1fr;margin-top:10px;border:1px solid #374151}
.rs-info>div+div{border-left:1px solid #374151}
.rs-field{display:flex;gap:6px;padding:3px 7px;border-bottom:1px solid #d1d5db}
.rs-field b{white-space:nowrap}
.rs-section{margin:10px 0 4px;font-size:12px;font-weight:800}
.rs-table{width:100%;border-collapse:collapse;font-size:inherit;line-height:inherit;margin:0}
.rs-table th,.rs-table td{border:1px solid #374151;padding:3px 5px;text-align:center}
.rs-table thead th{background:#111827;color:#fff;font-size:11px}
.rs-table .rs-left{text-align:left}
.rs-lower{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:10px;align-items:start}
.rs-ratings th,.rs-ratings td{padding:2px 5px}
.rs-ratings td:not(.rs-left),.rs-ratings th:not(.rs-left){width:24px}
.rs-key{margin-top:10px;border:1px solid #374151;padding:6px 10px}
.rs-key div{padding:1px 0}
.rs-sign{margin-top:14px}
.rs-line{display:flex;align-items:flex-end;gap:8px;margin-top:12px}
.rs-line .rs-fill{flex:1;border-bottom:1px dotted #111827;min-height:17px}
.rs-line .rs-short{width:150px;border-bottom:1px dotted #111827}
.rs-ref{margin-top:12px;text-align:right;font-size:10px;color:#6b7280}
.rs-water{position:absolute;top:42%;left:0;right:0;text-align:center;font-size:54px;font-weight:900;color:rgba(185,28,28,.14);transform:rotate(-24deg);pointer-events:none}
@media print{
    @page{size:A4 portrait;margin:8mm}
    body{background:#fff!important}
    body>nav,body>header,body>footer,footer,nav,.no-print{display:none!important}
    .rs-wrap{padding:0!important;background:#fff!important}
    .rs-scroll{overflow:visible}
    .rs-sheet{min-width:0;max-width:none;box-shadow:none;padding:0 1px;font-size:11px}
    .rs-wrap>div{max-width:none!important;padding:0!important}
    .rs-table th,.rs-table td{padding-top:1px;padding-bottom:1px}
    .rs-section{margin:7px 0 3px}
    .rs-line{margin-top:7px}
    .rs-sign{margin-top:6px}
    .rs-ref{margin-top:4px}
    .rs-table,.rs-lower,.rs-sign{break-inside:avoid}
}
</style>

<div class="rs-scroll">
<div class="rs-sheet" id="resultSheet">
    <?php if ($watermark): ?><div class="rs-water"><?php echo $e($watermark); ?></div><?php endif; ?>

    <div class="rs-head">
        <img class="rs-logo" src="<?php echo $e($base_path); ?>asset/favicon.png" alt="School crest">
        <div class="rs-title">
            <h1>Goodness Omogo Leadership Academy</h1>
            <p>Ntezi, Ishielu Local Government Area, Ebonyi State, Nigeria.</p>
            <p class="rs-motto">To Learn &bull; To Grow &bull; To Lead</p>
            <h2>Student's Report Sheet</h2>
        </div>
        <?php if ($has_photo): ?>
        <img class="rs-photo" src="<?php echo $e($base_path . 'uploads/passports/' . rawurlencode($photo)); ?>" alt="Student photo">
        <?php else: ?><div style="width:68px"></div><?php endif; ?>
    </div>

    <div class="rs-info">
        <?php foreach ($info as $column): ?>
        <div>
            <?php foreach ($column as $label => $value): ?>
            <div class="rs-field"><b><?php echo $e($label); ?>:</b><span><?php echo $e($value); ?></span></div>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="rs-section">1. COGNITIVE DOMAIN</div>
    <table class="rs-table">
        <thead>
            <tr>
                <th class="rs-left">Subject</th>
                <th>1st CA<br><?php echo $old ? '20%' : '10%'; ?></th>
                <th>2nd CA<br><?php echo $old ? '20%' : '10%'; ?></th>
                <?php if (!$old): ?><th>3rd CA<br>10%</th><?php endif; ?>
                <th>Exams<br><?php echo $old ? '60%' : '70%'; ?></th>
                <th>Total<br>100%</th>
                <th>Grade</th>
                <th>Position</th>
                <th>Remark</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($d['results'] as $r): $g = gradeFor((float)$r['total_score']); ?>
            <tr>
                <td class="rs-left"><?php echo $e($r['subject_name']); ?></td>
                <td><?php echo formatScore($r['ca1']); ?></td>
                <td><?php echo formatScore($r['ca2']); ?></td>
                <?php if (!$old): ?><td><?php echo formatScore($r['ca3']); ?></td><?php endif; ?>
                <td><?php echo formatScore($r['exam_score']); ?></td>
                <td><b><?php echo formatScore($r['total_score']); ?></b></td>
                <td><b><?php echo $g['grade']; ?></b></td>
                <td><?php echo $r['subject_position'] ? ordinal((int)$r['subject_position']) : ''; ?></td>
                <td><?php echo $e($old ? $g['remark'] : ($r['remark'] ?: $g['remark'])); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <div class="rs-lower">
        <div>
            <div class="rs-section" style="margin-top:0">2. PSYCHOMOTOR DOMAIN</div>
            <?php renderRatingTable('Skill', RESULT_PSYCHOMOTOR, $d['ratings']); ?>
            <div class="rs-key">
                <?php foreach (RESULT_GRADES as $g): ?>
                <div><b><?php echo $g['grade']; ?></b> &ndash; <?php echo $e($g['remark']); ?> &ndash; <?php echo $e($g['range']); ?></div>
                <?php endforeach; ?>
            </div>
        </div>
        <div>
            <div class="rs-section" style="margin-top:0">3. AFFECTIVE DOMAIN</div>
            <?php renderRatingTable('Trait', RESULT_AFFECTIVE, $d['ratings']); ?>
        </div>
    </div>

    <div class="rs-sign">
        <?php foreach ([
            ["Form Teacher's Comment", $sm['class_teacher_comment'] ?? '', $sm['class_teacher_name'] ?? ''],
            ["Principal's Comment",    $sm['principal_comment'] ?? '',     $sm['principal_name'] ?? ''],
        ] as [$label, $comment, $who]): ?>
        <div class="rs-line"><b><?php echo $e($label); ?>:</b><span class="rs-fill"><?php echo $e($comment); ?></span></div>
        <div class="rs-line"><b>Name:</b><span class="rs-fill"><?php echo $e($who); ?></span><b>Date &amp; Sign:</b><span class="rs-short">&nbsp;</span></div>
        <?php endforeach; ?>
    </div>

    <?php if (!empty($sm['result_unique_id'])): ?>
    <div class="rs-ref">Ref: <?php echo $e($sm['result_unique_id']); ?></div>
    <?php endif; ?>
</div>
</div>
<?php
}
