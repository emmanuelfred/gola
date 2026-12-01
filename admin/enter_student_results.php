<?php
require_once 'auth_check.php';
require_once 'includes/permission_helper.php';
requirePermission('results');
require_once 'includes/enrollment_helper.php';
$page_title = "Enter Student Results";
require_once __DIR__ . '/../includes/results_helper.php';
ensureResultsSchema($conn);

$session_id = intval($_GET['session_id'] ?? $_POST['session_id'] ?? 0);
$term_id    = intval($_GET['term_id']    ?? $_POST['term_id']    ?? 0);
$class_id   = intval($_GET['class_id']   ?? $_POST['class_id']   ?? 0);
$student_db_id = intval($_GET['student_id'] ?? $_POST['student_id'] ?? 0);

if (!$session_id || !$term_id || !$class_id || !$student_db_id) {
    header('Location: manage_results.php');
    exit;
}

// ── Info lookups ──────────────────────────────────────────────────────────────
// Validate against session-scoped ENROLLMENT, not the student's permanent
// home class_id — a student could be enrolled in a different class than
// their default one (repeats, mid-session moves, etc).
$student_info = $conn->query("
    SELECT s.*, c.class_name, c.arm
    FROM students s
    JOIN class_enrollments ce ON ce.student_id = s.id AND ce.class_id=$class_id AND ce.session_id=$session_id
    JOIN classes c ON c.id = ce.class_id
    WHERE s.id=$student_db_id AND s.status='Active'
")->fetch_assoc();

$session_info = $conn->query("SELECT session_name FROM academic_sessions WHERE id=$session_id")->fetch_assoc();
$class_info   = $conn->query("SELECT class_name, arm FROM classes WHERE id=$class_id")->fetch_assoc();
$term_info    = $conn->query("SELECT term_name FROM terms WHERE id=$term_id")->fetch_assoc();

if (!$student_info || !$session_info) { header('Location: manage_results.php'); exit; }

// Subjects for this class
$subjects_q = $conn->query("
    SELECT s.id, s.subject_code, s.subject_name, s.category,
           cs.teacher_id, st.first_name as teacher_first, st.last_name as teacher_last
    FROM class_subjects cs
    JOIN subjects s ON s.id=cs.subject_id
    LEFT JOIN staff st ON st.id = cs.teacher_id
    WHERE cs.class_id=$class_id AND s.is_active=1
    ORDER BY s.subject_name
");
$subjects = $subjects_q->fetch_all(MYSQLI_ASSOC);

$success = '';
$error   = '';
$tab     = $_GET['tab'] ?? $_POST['tab'] ?? 'scores';

// ── SAVE SCORES ───────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_results'])) {
    $subject_ids = $_POST['subject_ids'] ?? [];
    $remarks     = $_POST['remarks']     ?? [];

    $saved   = 0;
    $changed = false;
    $errors  = [];

    foreach ($subject_ids as $i => $subj_id) {
        $subj_id = intval($subj_id);
        $scores  = readScoreRow([
            'ca1'  => $_POST['ca1'][$i]  ?? '', 'ca2'  => $_POST['ca2'][$i]  ?? '',
            'ca3'  => $_POST['ca3'][$i]  ?? '', 'exam' => $_POST['exam'][$i] ?? '',
        ]);
        if ($scores === null) continue;                       // blank row
        if (is_string($scores)) { $errors[] = "Row ".($i+1).": $scores"; continue; }

        if (saveSubjectScore($conn, $student_db_id, $subj_id, $class_id, $session_id, $term_id,
                             $scores, $remarks[$i] ?? '', (int)$admin_id)) $changed = true;
        $saved++;
    }

    if ($saved > 0) {
        logActivity('enter_student_results',
            "Saved $saved subject scores for {$student_info['first_name']} {$student_info['last_name']}");
        $success = "Scores saved for <strong>$saved subject(s)</strong> successfully!";
        if ($changed) {
            $hidden = invalidateClassResults($conn, $class_id, $session_id, $term_id);
            $success .= ' Positions for this class were cleared'.($hidden ? ' and its published results are hidden' : '').' until you calculate and publish again.';
        }
    }
    if ($errors) $error = implode('<br>', $errors);
    $tab = 'scores';
}

// ── SAVE COMMENTS, ATTENDANCE & RATINGS ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_summary'])) {
    $ap = ($_POST['att_present'] ?? '') === '' ? null : intval($_POST['att_present']);
    $at = ($_POST['att_total']   ?? '') === '' ? null : intval($_POST['att_total']);
    $tc = trim($_POST['teacher_comment'] ?? '');
    $tn = trim($_POST['teacher_name'] ?? '');
    $pc = trim($_POST['principal_comment'] ?? '');
    $pn = trim($_POST['principal_name'] ?? '');
    $next_term = trim($_POST['next_term_begins'] ?? '') ?: null;

    $stmt = $conn->prepare("
        INSERT INTO result_summary
            (student_id, class_id, session_id, term_id, attendance_present, attendance_total,
             class_teacher_comment, class_teacher_name, principal_comment, principal_name, next_term_begins)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE
            attendance_present=VALUES(attendance_present), attendance_total=VALUES(attendance_total),
            class_teacher_comment=VALUES(class_teacher_comment), class_teacher_name=VALUES(class_teacher_name),
            principal_comment=VALUES(principal_comment), principal_name=VALUES(principal_name),
            next_term_begins=VALUES(next_term_begins)
    ");
    $stmt->bind_param("iiiiiisssss", $student_db_id, $class_id, $session_id, $term_id,
        $ap, $at, $tc, $tn, $pc, $pn, $next_term);
    $stmt->execute();

    // Ratings: keep only known items scored 1 to 5
    $ratings = [];
    foreach (['psychomotor' => RESULT_PSYCHOMOTOR, 'affective' => RESULT_AFFECTIVE] as $group => $items) {
        foreach ($items as $i => $item) {
            $value = intval($_POST[$group][$i] ?? 0);
            if ($value >= 1 && $value <= 5) $ratings[$item] = $value;
        }
    }
    $json = json_encode($ratings);
    $stmt = $conn->prepare("INSERT INTO result_ratings (student_id, session_id, term_id, ratings) VALUES (?,?,?,?)
                            ON DUPLICATE KEY UPDATE ratings=VALUES(ratings)");
    $stmt->bind_param("iiis", $student_db_id, $session_id, $term_id, $json);
    $stmt->execute();

    logActivity('save_result_comments',
        "Saved comments and ratings for {$student_info['first_name']} {$student_info['last_name']}");
    $success = "Comments, attendance and ratings saved.";
    $tab = 'summary';
}

// ── Existing scores for this student this term ────────────────────────────────
$existing = [];
$ex_q = $conn->query("
    SELECT * FROM results
    WHERE student_id=$student_db_id AND session_id=$session_id AND term_id=$term_id
");
while ($e = $ex_q->fetch_assoc()) $existing[$e['subject_id']] = $e;

// ── Existing summary ──────────────────────────────────────────────────────────
$summary = $conn->query("
    SELECT * FROM result_summary
    WHERE student_id=$student_db_id AND session_id=$session_id AND term_id=$term_id
")->fetch_assoc();

// Saved ratings
$rating_row = $conn->query("SELECT ratings FROM result_ratings
    WHERE student_id=$student_db_id AND session_id=$session_id AND term_id=$term_id")->fetch_assoc();
$saved_ratings = $rating_row ? (json_decode($rating_row['ratings'], true) ?: []) : [];

// Running totals (old-format scores are not counted)
$current_rows  = array_filter($existing, fn($r) => $r['ca3'] !== null);
$entered_count = count($current_rows);
$grand_total   = array_sum(array_column($current_rows, 'total_score'));
$average       = $entered_count > 0 ? round($grand_total / $entered_count, 2) : 0;
$overall_grade = $entered_count > 0 ? gradeFor($average) : null;

// Back URL
$back_url = 'student_results.php?session_id='.$session_id.'&term_id='.$term_id.'&class_id='.$class_id;
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo $page_title; ?> | G.O.L.A Admin</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" rel="stylesheet">
<script src="https://cdn.tailwindcss.com?plugins=forms"></script>
<script>tailwind.config={theme:{extend:{colors:{primary:"#0A2E4D",gold:"#C5A059"},fontFamily:{sans:["Inter","sans-serif"]}}}};</script>
<style>
.sidebar-link.active{background:linear-gradient(90deg,rgba(197,160,89,.1) 0%,transparent 100%);border-left:3px solid #C5A059;color:#C5A059;}
input:focus{outline:none;}
.score-input::-webkit-outer-spin-button,.score-input::-webkit-inner-spin-button{-webkit-appearance:none;}
.score-input[type=number]{-moz-appearance:textfield;}
</style>
</head>
<body class="bg-slate-50 font-sans">
<div class="flex h-screen overflow-hidden">
<?php include 'admin_sidebar.php'; ?>
<div class="flex-1 flex flex-col overflow-hidden">
<?php include 'admin_topbar.php'; ?>
<main class="flex-1 overflow-y-auto p-6 lg:p-8">

<!-- Breadcrumb -->
<div class="flex items-center gap-2 text-xs text-slate-500 mb-4 flex-wrap">
    <a href="manage_results.php" class="hover:text-gold">Results</a>
    <span class="material-symbols-outlined text-xs">chevron_right</span>
    <a href="<?php echo $back_url; ?>" class="hover:text-gold">
        <?php echo htmlspecialchars($class_info['class_name'].' '.$class_info['arm']); ?>
    </a>
    <span class="material-symbols-outlined text-xs">chevron_right</span>
    <span class="text-slate-800 font-semibold">
        <?php echo htmlspecialchars($student_info['first_name'].' '.$student_info['last_name']); ?>
    </span>
</div>

<!-- Student Header Card -->
<div class="bg-primary rounded-2xl p-6 mb-6 flex flex-wrap items-center justify-between gap-4">
    <div class="flex items-center gap-4">
        <div class="w-14 h-14 bg-gold rounded-xl flex items-center justify-center font-black text-primary text-xl flex-shrink-0">
            <?php echo strtoupper(substr($student_info['first_name'],0,1).substr($student_info['last_name'],0,1)); ?>
        </div>
        <div>
            <h1 class="text-xl font-black text-white">
                <?php echo htmlspecialchars($student_info['last_name'].', '.$student_info['first_name'].
                    (!empty($student_info['middle_name'])?' '.$student_info['middle_name']:'')); ?>
            </h1>
            <div class="flex flex-wrap gap-2 mt-1.5">
                <span class="px-2 py-0.5 bg-white/10 text-white text-xs font-semibold rounded-full">
                    <?php echo htmlspecialchars($student_info['student_id']); ?>
                </span>
                <span class="px-2 py-0.5 bg-gold/20 text-gold text-xs font-semibold rounded-full">
                    <?php echo htmlspecialchars($class_info['class_name'].' '.$class_info['arm']); ?>
                </span>
                <span class="px-2 py-0.5 bg-white/10 text-white text-xs font-semibold rounded-full">
                    <?php echo htmlspecialchars($session_info['session_name']); ?>
                    · <?php echo htmlspecialchars($term_info['term_name'] ?? ''); ?>
                </span>
            </div>
        </div>
    </div>
    <!-- Live running totals -->
    <div class="flex gap-4 text-center">
        <div>
            <p class="text-2xl font-black text-white" id="liveEntered"><?php echo $entered_count; ?></p>
            <p class="text-xs text-slate-300">of <?php echo count($subjects); ?> entered</p>
        </div>
        <div class="w-px bg-white/20"></div>
        <div>
            <p class="text-2xl font-black text-gold" id="liveTotal"><?php echo number_format($grand_total,1); ?></p>
            <p class="text-xs text-slate-300">Total Score</p>
        </div>
        <div class="w-px bg-white/20"></div>
        <div>
            <p class="text-2xl font-black text-gold" id="liveAvg"><?php echo number_format($average,1); ?>%</p>
            <p class="text-xs text-slate-300">Average</p>
        </div>
        <div class="w-px bg-white/20"></div>
        <div>
            <p class="text-2xl font-black <?php echo $overall_grade ? 'text-green-400' : 'text-slate-400'; ?>" id="liveGrade">
                <?php echo $overall_grade ? $overall_grade['grade'] : '—'; ?>
            </p>
            <p class="text-xs text-slate-300">Grade</p>
        </div>
    </div>
</div>

<!-- Alerts -->
<?php if ($success): ?>
<div class="mb-5 p-4 bg-green-50 border border-green-200 rounded-xl flex items-start gap-3">
    <span class="material-symbols-outlined text-green-600 flex-shrink-0">check_circle</span>
    <p class="text-green-800 text-sm"><?php echo $success; ?></p>
</div>
<?php endif; ?>
<?php if ($error): ?>
<div class="mb-5 p-4 bg-red-50 border border-red-200 rounded-xl flex items-start gap-3">
    <span class="material-symbols-outlined text-red-600 flex-shrink-0">error</span>
    <p class="text-red-800 text-sm"><?php echo $error; ?></p>
</div>
<?php endif; ?>

<!-- Tabs -->
<div class="flex gap-1 mb-6 bg-slate-100 p-1 rounded-xl w-fit">
    <a href="?session_id=<?php echo $session_id; ?>&term_id=<?php echo $term_id; ?>&class_id=<?php echo $class_id; ?>&student_id=<?php echo $student_db_id; ?>&tab=scores"
       class="px-5 py-2.5 rounded-lg text-sm font-semibold transition-all <?php echo $tab==='scores'?'bg-white text-primary shadow-sm':'text-slate-600 hover:text-primary'; ?>">
        <span class="material-symbols-outlined text-sm align-middle mr-1">edit_note</span>Enter Scores
    </a>
    <a href="?session_id=<?php echo $session_id; ?>&term_id=<?php echo $term_id; ?>&class_id=<?php echo $class_id; ?>&student_id=<?php echo $student_db_id; ?>&tab=summary"
       class="px-5 py-2.5 rounded-lg text-sm font-semibold transition-all <?php echo $tab==='summary'?'bg-white text-primary shadow-sm':'text-slate-600 hover:text-primary'; ?>">
        <span class="material-symbols-outlined text-sm align-middle mr-1">summarize</span>Comments & Ratings
        <?php if ($summary && $summary['published']): ?>
        <span class="ml-1 px-1.5 py-0.5 bg-green-100 text-green-700 text-xs rounded-full">Published</span>
        <?php endif; ?>
    </a>
</div>

<?php if ($tab === 'scores'): ?>
<!-- ── SCORES TAB ─────────────────────────────────────────────── -->
<form method="POST">
    <input type="hidden" name="session_id" value="<?php echo $session_id; ?>">
    <input type="hidden" name="term_id"    value="<?php echo $term_id; ?>">
    <input type="hidden" name="class_id"   value="<?php echo $class_id; ?>">
    <input type="hidden" name="student_id" value="<?php echo $student_db_id; ?>">
    <input type="hidden" name="tab"        value="scores">

    <?php if (empty($subjects)): ?>
    <div class="bg-white rounded-xl border border-slate-200 p-12 text-center">
        <span class="material-symbols-outlined text-5xl text-slate-200 block mb-3">menu_book</span>
        <p class="font-bold text-slate-700">No subjects assigned to this class.</p>
        <a href="manage_class_subjects.php?tab=classes&class_id=<?php echo $class_id; ?>"
           class="inline-flex items-center gap-1 mt-3 text-gold font-semibold text-sm hover:underline">
            <span class="material-symbols-outlined text-sm">settings</span>Go to Class Subjects
        </a>
    </div>
    <?php else: ?>

    <!-- Scoring guide -->
    <div class="mb-4 p-3 bg-blue-50 border border-blue-100 rounded-xl flex flex-wrap gap-4 text-xs text-blue-800">
        <span><strong>1st CA</strong> — max 10 marks</span>
        <span><strong>2nd CA</strong> — max 10 marks</span>
        <span><strong>3rd CA</strong> — max 10 marks</span>
        <span><strong>Exam</strong> — max 70 marks</span>
        <span class="font-bold">Total = 100</span>
        <span class="ml-auto text-blue-600">Leave all four blank to skip a subject</span>
    </div>

    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
            <h2 class="font-bold text-slate-900">
                All Subjects
                <span class="text-sm font-normal text-slate-400 ml-2">(<?php echo count($subjects); ?> subjects)</span>
            </h2>
            <span class="text-xs text-slate-400 flex items-center gap-1">
                <span class="material-symbols-outlined text-xs">keyboard</span>Tab to navigate
            </span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 border-b border-slate-200 text-xs">
                    <tr>
                        <th class="px-4 py-3 text-left font-semibold text-slate-500 uppercase w-8">#</th>
                        <th class="px-4 py-3 text-left font-semibold text-slate-500 uppercase">Subject</th>
                        <th class="px-4 py-3 text-center font-semibold text-slate-500 uppercase w-10">Code</th>
                        <th class="px-4 py-3 text-center font-semibold text-blue-600 uppercase w-20">1st CA<br><span class="text-slate-400 normal-case font-normal">/10</span></th>
                        <th class="px-4 py-3 text-center font-semibold text-blue-700 uppercase w-20">2nd CA<br><span class="text-slate-400 normal-case font-normal">/10</span></th>
                        <th class="px-4 py-3 text-center font-semibold text-blue-800 uppercase w-20">3rd CA<br><span class="text-slate-400 normal-case font-normal">/10</span></th>
                        <th class="px-4 py-3 text-center font-semibold text-primary uppercase w-20">Exam<br><span class="text-slate-400 normal-case font-normal">/70</span></th>
                        <th class="px-4 py-3 text-center font-semibold text-gold uppercase w-20">Total<br><span class="text-slate-400 normal-case font-normal">/100</span></th>
                        <th class="px-4 py-3 text-center font-semibold text-slate-500 uppercase w-16">Grade</th>
                        <th class="px-4 py-3 text-left font-semibold text-slate-500 uppercase">Remark</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100" id="subjectTableBody">
                    <?php foreach ($subjects as $i => $subj):
                        $ex         = $existing[$subj['id']] ?? null;
                        $grade_info = ($ex && $ex['ca3'] !== null) ? gradeFor((float)$ex['total_score']) : null;
                        $gc         = $grade_info ? gradeCssClass($grade_info['grade']) : '';
                        $cat_dot = ['Core'=>'bg-blue-400','Elective'=>'bg-amber-400','Vocational'=>'bg-green-400'];
                        $dot = $cat_dot[$subj['category']] ?? 'bg-slate-400';
                    ?>
                    <tr class="hover:bg-slate-50 transition-colors subject-row" data-has-score="<?php echo $ex ? '1' : '0'; ?>">
                        <td class="px-4 py-2.5 text-slate-400 text-xs"><?php echo $i+1; ?></td>
                        <td class="px-4 py-2.5">
                            <div class="flex items-center gap-2">
                                <span class="w-1.5 h-1.5 rounded-full <?php echo $dot; ?> flex-shrink-0"></span>
                                <div>
                                    <span class="font-semibold text-slate-800"><?php echo htmlspecialchars($subj['subject_name']); ?></span>
                                    <?php if ($ex && $ex['ca3'] === null): ?>
                                <p class="text-xs font-normal text-red-500">Old format (<?php echo formatScore($ex['ca1']).' / '.formatScore($ex['ca2']).' / '.formatScore($ex['exam_score']); ?>). Re-enter.</p>
                            <?php endif; ?>
                                    <p class="text-xs <?php echo $subj['teacher_id'] ? 'text-slate-400' : 'text-amber-500'; ?>">
                                        <?php echo $subj['teacher_id'] ? htmlspecialchars($subj['teacher_first'].' '.$subj['teacher_last']) : 'No teacher assigned'; ?>
                                    </p>
                                </div>
                            </div>
                            <input type="hidden" name="subject_ids[]" value="<?php echo $subj['id']; ?>">
                        </td>
                        <td class="px-4 py-2.5 text-center font-mono text-xs text-primary font-bold"><?php echo htmlspecialchars($subj['subject_code']); ?></td>
                        <td class="px-2 py-2">
                            <input type="number" name="ca1[]" min="0" max="10" step="0.5"
                                value="<?php echo ($ex && $ex['ca3'] !== null) ? formatScore($ex['ca1']) : ''; ?>"
                                class="score-input w-16 text-center border border-slate-200 rounded-lg py-1.5 text-sm focus:border-gold focus:ring-1 focus:ring-gold/30"
                                data-max="10" placeholder="0">
                        </td>
                        <td class="px-2 py-2">
                            <input type="number" name="ca2[]" min="0" max="10" step="0.5"
                                value="<?php echo ($ex && $ex['ca3'] !== null) ? formatScore($ex['ca2']) : ''; ?>"
                                class="score-input w-16 text-center border border-slate-200 rounded-lg py-1.5 text-sm focus:border-gold focus:ring-1 focus:ring-gold/30"
                                data-max="10" placeholder="0">
                        </td>
                        <td class="px-2 py-2">
                            <input type="number" name="ca3[]" min="0" max="10" step="0.5"
                                value="<?php echo ($ex && $ex['ca3'] !== null) ? formatScore($ex['ca3']) : ''; ?>"
                                class="score-input w-16 text-center border border-slate-200 rounded-lg py-1.5 text-sm focus:border-gold focus:ring-1 focus:ring-gold/30"
                                data-max="10" placeholder="0">
                        </td>
                        <td class="px-2 py-2">
                            <input type="number" name="exam[]" min="0" max="70" step="0.5"
                                value="<?php echo ($ex && $ex['ca3'] !== null) ? formatScore($ex['exam_score']) : ''; ?>"
                                class="score-input w-16 text-center border border-slate-200 rounded-lg py-1.5 text-sm focus:border-gold focus:ring-1 focus:ring-gold/30"
                                data-max="70" placeholder="0">
                        </td>
                        <td class="px-4 py-2.5 text-center font-bold text-primary total-cell">
                            <?php echo $grade_info ? formatScore($ex['total_score']) : '—'; ?>
                        </td>
                        <td class="px-4 py-2.5 text-center grade-cell <?php echo $gc; ?>">
                            <?php echo $grade_info['grade'] ?? '—'; ?>
                        </td>
                        <td class="px-2 py-2">
                            <input type="text" name="remarks[]"
                                value="<?php echo $ex ? htmlspecialchars($ex['remark']) : ''; ?>"
                                class="w-full border border-slate-200 rounded-lg px-2 py-1.5 text-xs focus:border-gold focus:ring-1 focus:ring-gold/30"
                                placeholder="Auto if blank">
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="px-5 py-4 bg-slate-50 border-t border-slate-100 flex flex-wrap items-center gap-3">
            <button type="submit" name="save_results" value="1"
                class="inline-flex items-center gap-2 bg-gold text-primary px-6 py-3 rounded-xl font-bold hover:bg-gold/90 transition-all shadow-sm">
                <span class="material-symbols-outlined">save</span>Save All Scores
            </button>
            <a href="<?php echo $back_url; ?>"
               class="inline-flex items-center gap-2 bg-white text-slate-700 border border-slate-200 px-5 py-3 rounded-xl font-semibold hover:bg-slate-50 transition-all text-sm">
                <span class="material-symbols-outlined text-sm">arrow_back</span>Back to Class
            </a>
            <span class="ml-auto text-xs text-slate-400">
                <span class="material-symbols-outlined text-xs align-middle">info</span>
                When the whole class is in, use <a class="font-bold text-primary underline" href="publish_results.php?session_id=<?php echo $session_id; ?>&term_id=<?php echo $term_id; ?>&class_id=<?php echo $class_id; ?>">Publish Class Results</a>.
            </span>
        </div>
    </div>
    <?php endif; ?>
</form>

<?php elseif ($tab === 'summary'): ?>
<!-- ── SUMMARY TAB ────────────────────────────────────────────── -->
<form method="POST">
    <input type="hidden" name="session_id" value="<?php echo $session_id; ?>">
    <input type="hidden" name="term_id"    value="<?php echo $term_id; ?>">
    <input type="hidden" name="class_id"   value="<?php echo $class_id; ?>">
    <input type="hidden" name="student_id" value="<?php echo $student_db_id; ?>">
    <input type="hidden" name="tab"        value="summary">

    <!-- Calculated stats banner -->
    <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-5">
        <div class="bg-white rounded-xl border border-slate-200 p-4 text-center">
            <p class="text-2xl font-black text-primary"><?php echo $entered_count; ?></p>
            <p class="text-xs text-slate-500 font-semibold uppercase mt-1">Subjects</p>
        </div>
        <div class="bg-white rounded-xl border border-slate-200 p-4 text-center">
            <p class="text-2xl font-black text-primary"><?php echo number_format($grand_total,1); ?></p>
            <p class="text-xs text-slate-500 font-semibold uppercase mt-1">Total Score</p>
        </div>
        <div class="bg-white rounded-xl border border-slate-200 p-4 text-center">
            <p class="text-2xl font-black text-primary"><?php echo number_format($average,2); ?>%</p>
            <p class="text-xs text-slate-500 font-semibold uppercase mt-1">Average</p>
        </div>
        <div class="bg-white rounded-xl border border-slate-200 p-4 text-center">
            <p class="text-2xl font-black <?php echo $overall_grade ? 'text-green-600' : 'text-slate-300'; ?>">
                <?php echo $overall_grade ? $overall_grade['grade'] : '—'; ?>
            </p>
            <p class="text-xs text-slate-500 font-semibold uppercase mt-1">Overall Grade</p>
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-200 p-6 space-y-5">
        <h3 class="font-bold text-slate-900 text-base">Report Card Details</h3>

        <div class="grid md:grid-cols-3 gap-4">
            <div>
                <label class="text-xs font-semibold text-slate-600 mb-1 block">Next Term Begins</label>
                <input type="date" name="next_term_begins"
                    value="<?php echo $summary['next_term_begins'] ?? ''; ?>"
                    class="w-full border-slate-200 rounded-xl text-sm focus:ring-gold focus:border-gold">
            </div>
        </div>

        <div class="grid md:grid-cols-2 gap-4">
            <div>
                <label class="text-xs font-semibold text-slate-600 mb-1 block">Times Present</label>
                <input type="number" name="att_present"
                    value="<?php echo $summary['attendance_present'] ?? ''; ?>"
                    class="w-full border-slate-200 rounded-xl text-sm focus:ring-gold focus:border-gold" placeholder="e.g. 60">
            </div>
            <div>
                <label class="text-xs font-semibold text-slate-600 mb-1 block">Total School Days</label>
                <input type="number" name="att_total"
                    value="<?php echo $summary['attendance_total'] ?? ''; ?>"
                    class="w-full border-slate-200 rounded-xl text-sm focus:ring-gold focus:border-gold" placeholder="e.g. 65">
            </div>
        </div>

        <div class="grid md:grid-cols-2 gap-4">
            <div>
                <label class="text-xs font-semibold text-slate-600 mb-1 block">Class Teacher's Name</label>
                <input type="text" name="teacher_name"
                    value="<?php echo htmlspecialchars($summary['class_teacher_name'] ?? ''); ?>"
                    class="w-full border-slate-200 rounded-xl text-sm focus:ring-gold focus:border-gold" placeholder="e.g. Mrs. Sarah Okon">
            </div>
            <div>
                <label class="text-xs font-semibold text-slate-600 mb-1 block">Principal's Name</label>
                <input type="text" name="principal_name"
                    value="<?php echo htmlspecialchars($summary['principal_name'] ?? ''); ?>"
                    class="w-full border-slate-200 rounded-xl text-sm focus:ring-gold focus:border-gold">
            </div>
        </div>

        <div>
            <label class="text-xs font-semibold text-slate-600 mb-1 block">Class Teacher's Comment</label>
            <textarea name="teacher_comment" rows="3"
                class="w-full border-slate-200 rounded-xl text-sm focus:ring-gold focus:border-gold"
                placeholder="e.g. Chukwuemeka is a diligent student who demonstrates great potential..."
                ><?php echo htmlspecialchars($summary['class_teacher_comment'] ?? ''); ?></textarea>
        </div>

        <div>
            <label class="text-xs font-semibold text-slate-600 mb-1 block">Principal's Comment</label>
            <textarea name="principal_comment" rows="3"
                class="w-full border-slate-200 rounded-xl text-sm focus:ring-gold focus:border-gold"
                placeholder="e.g. A very impressive result. Maintain this standard of excellence..."
                ><?php echo htmlspecialchars($summary['principal_comment'] ?? ''); ?></textarea>
        </div>

        <div class="grid lg:grid-cols-2 gap-6">
            <?php foreach ([
                'psychomotor' => ['Psychomotor Domain', RESULT_PSYCHOMOTOR],
                'affective'   => ['Affective Domain',   RESULT_AFFECTIVE],
            ] as $group => [$heading, $items]): ?>
            <div>
                <h4 class="text-sm font-bold text-slate-800 mb-2"><?php echo $heading; ?> <span class="font-normal text-slate-400">(5 = best, 1 = lowest)</span></h4>
                <div class="border border-slate-200 rounded-xl divide-y divide-slate-100">
                    <?php foreach ($items as $i => $item): ?>
                    <label class="flex items-center justify-between gap-3 px-3 py-1.5 text-sm text-slate-700">
                        <?php echo htmlspecialchars($item); ?>
                        <select name="<?php echo $group; ?>[<?php echo $i; ?>]" class="w-20 border-slate-200 rounded-lg text-sm py-1">
                            <option value="">—</option>
                            <?php for ($n = 5; $n >= 1; $n--): ?>
                            <option value="<?php echo $n; ?>" <?php echo ((int)($saved_ratings[$item] ?? 0)) === $n ? 'selected' : ''; ?>><?php echo $n; ?></option>
                            <?php endfor; ?>
                        </select>
                    </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="flex flex-wrap gap-3 pt-2 border-t border-slate-100">
            <button type="submit" name="save_summary" value="1"
                class="inline-flex items-center gap-2 bg-primary text-white px-6 py-3 rounded-xl font-bold hover:bg-primary/90 transition-all shadow-sm">
                <span class="material-symbols-outlined">save</span>Save Comments & Ratings
            </button>
            <a href="?session_id=<?php echo $session_id; ?>&term_id=<?php echo $term_id; ?>&class_id=<?php echo $class_id; ?>&student_id=<?php echo $student_db_id; ?>&tab=scores"
               class="inline-flex items-center gap-2 bg-white border border-slate-200 text-slate-700 px-5 py-3 rounded-xl font-semibold hover:bg-slate-50 transition-all text-sm">
                <span class="material-symbols-outlined text-sm">arrow_back</span>Back to Scores
            </a>
            <a href="<?php echo $back_url; ?>"
               class="inline-flex items-center gap-2 bg-white border border-slate-200 text-slate-700 px-5 py-3 rounded-xl font-semibold hover:bg-slate-50 transition-all text-sm">
                <span class="material-symbols-outlined text-sm">groups</span>Back to Class List
            </a>
        </div>
    </div>
</form>
<?php endif; ?>

</main>
</div>
</div>

<script>
// ── Live score calculation ──────────────────────────────────────────
const GRADES = <?php echo json_encode(array_map(fn($g) => [$g['min'], $g['grade']], RESULT_GRADES)); ?>;
function getGrade(t) {
    for (const [min, g] of GRADES) if (t >= min) return g;
    return 'F';
}
function gradeClass(g) {
    return {A:'text-green-600 font-bold', B:'text-blue-600 font-bold', C:'text-yellow-600 font-bold',
            D:'text-orange-600 font-bold', E:'text-orange-600 font-bold'}[g] || 'text-red-600 font-bold';
}

// Running totals for the header banner
function updateRunningTotals(){
    let entered=0, grandTotal=0;
    document.querySelectorAll('.subject-row').forEach(row=>{
        const inputs=row.querySelectorAll('.score-input');
        let rowTotal=0;
        inputs.forEach(i=>rowTotal+=parseFloat(i.value)||0);
        if(rowTotal>0){entered++;grandTotal+=rowTotal;}
    });
    document.getElementById('liveEntered').textContent=entered;
    document.getElementById('liveTotal').textContent=grandTotal.toFixed(1);
    const avg=entered>0?grandTotal/entered:0;
    document.getElementById('liveAvg').textContent=avg.toFixed(1)+'%';
    const grade=entered>0?getGrade(avg):'—';
    document.getElementById('liveGrade').textContent=grade;
    document.getElementById('liveGrade').className='text-2xl font-black '+(entered>0?'text-green-400':'text-slate-400');
}

document.querySelectorAll('.score-input').forEach(input=>{
    input.addEventListener('input',function(){
        const max=parseFloat(this.dataset.max);
        if(parseFloat(this.value)>max){this.value=max;this.classList.add('border-red-400');}
        else this.classList.remove('border-red-400');
        const row=this.closest('tr');
        const inputs=row.querySelectorAll('.score-input');
        let total=0;inputs.forEach(i=>total+=parseFloat(i.value)||0);
        const grade=getGrade(total);
        row.querySelector('.total-cell').textContent=total.toFixed(1);
        const gc=row.querySelector('.grade-cell');
        gc.textContent=grade;
        gc.className='px-4 py-2.5 text-center grade-cell '+gradeClass(grade);
        row.dataset.hasScore=total>0?'1':'0';
        updateRunningTotals();
    });
});

// Row focus highlight
document.querySelectorAll('.subject-row').forEach(row=>{
    row.querySelectorAll('input').forEach(inp=>{
        inp.addEventListener('focus',()=>row.classList.add('bg-gold/5'));
        inp.addEventListener('blur',()=>row.classList.remove('bg-gold/5'));
    });
});
</script>
</body>
</html>