<?php
require_once 'auth_check.php';
require_once 'includes/permission_helper.php';
requirePermission('results');
require_once 'includes/session_helper.php';
require_once __DIR__ . '/../includes/results_helper.php';
ensureResultsSchema($conn);
$page_title = "Publish Class Results";

if (empty($_SESSION['publish_token'])) $_SESSION['publish_token'] = bin2hex(random_bytes(16));

$current    = getCurrentSessionTerm($conn);
$session_id = intval($_REQUEST['session_id'] ?? $current['session_id'] ?? 0);
$term_id    = intval($_REQUEST['term_id']    ?? $current['term_id']    ?? 0);
$class_id   = intval($_REQUEST['class_id']   ?? 0);

$sessions = getAllSessions($conn);
$terms    = getAllTerms($conn);
$classes  = $conn->query("SELECT id, class_name, arm FROM classes ORDER BY class_name, arm")->fetch_all(MYSQLI_ASSOC);

$class_label = '';
foreach ($classes as $c) if ((int)$c['id'] === $class_id) $class_label = trim($c['class_name'] . ' ' . $c['arm']);
$term_ok = false;
foreach ($terms as $t) if ((int)$t['id'] === $term_id && (int)$t['session_id'] === $session_id) $term_ok = true;
$ready = $class_label !== '' && $term_ok;
$query = "session_id=$session_id&term_id=$term_id&class_id=$class_id";

// ── Actions ───────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    $action = $_POST['action'] ?? '';
    try {
        if (!hash_equals($_SESSION['publish_token'], (string)($_POST['token'] ?? ''))) {
            throw new RuntimeException('Your session expired. Please try again.');
        }
        if ($action === 'calculate') {
            $d = saveClassResults($conn, $class_id, $session_id, $term_id, false);
            logActivity('calculate_positions', "Calculated positions for $class_label");
            $_SESSION['publish_flash'] = ['ok', "Positions calculated for {$d['ranked']} student(s). Check them below, then publish."];
        } elseif ($action === 'publish') {
            $check = computeClassResults($conn, $class_id, $session_id, $term_id);
            if (!$check['up_to_date']) throw new RuntimeException('Click "Calculate Positions" first.');
            $incomplete = $check['unscored'] || $check['ranked'] < $check['class_size'];
            foreach ($check['students'] as $s) if ($s['missing'] || $s['no_exam']) $incomplete = true;
            if ($incomplete && empty($_POST['confirm_incomplete'])) {
                throw new RuntimeException('Some scores are missing. Tick the confirmation box to publish anyway.');
            }
            $d = saveClassResults($conn, $class_id, $session_id, $term_id, true, $_POST);
            logActivity('publish_class_results', "Published results for $class_label ({$d['ranked']} students)");
            $_SESSION['publish_flash'] = ['ok', "Results published for {$d['ranked']} student(s) in $class_label."];
        } elseif ($action === 'unpublish') {
            $conn->query("UPDATE result_summary SET published=0, published_at=NULL
                          WHERE class_id=$class_id AND session_id=$session_id AND term_id=$term_id");
            logActivity('unpublish_class_results', "Unpublished results for $class_label");
            $_SESSION['publish_flash'] = ['ok', "Results for $class_label are now hidden from the result checker."];
        }
    } catch (RuntimeException $ex) {
        $_SESSION['publish_flash'] = ['error', $ex->getMessage()];
    }
    header("Location: publish_results.php?$query");
    exit;
}

$flash = $_SESSION['publish_flash'] ?? null;
unset($_SESSION['publish_flash']);

$data = $ready ? computeClassResults($conn, $class_id, $session_id, $term_id) : null;
$published_count = 0;
$first_saved = [];
$warnings = [];
if ($data) {
    foreach ($data['saved'] as $s) {
        if ($s['published']) $published_count++;
        if (!$first_saved && isset($data['students'][(int)$s['student_id']])) $first_saved = $s;
    }
    if ($data['unscored']) $warnings[] = 'No scores yet for: ' . implode(', ', $data['unscored']) . '.';
    foreach ($data['students'] as $s) {
        $who = $s['last_name'] . ', ' . $s['first_name'];
        if ($s['count'] === 0 && !$s['old_format']) { $warnings[] = "$who has no scores and will not get a result."; continue; }
        if ($s['missing']) $warnings[] = "$who is missing: " . implode(', ', $s['missing']) . '.';
        if ($s['no_exam']) $warnings[] = "$who has 0 in the exam for: " . implode(', ', $s['no_exam']) . '.';
    }
}

// List in position order once calculated
$rows = $data ? $data['students'] : [];
if ($data && $data['up_to_date']) {
    uasort($rows, fn($a, $b) => ($a['position'] ?? PHP_INT_MAX) <=> ($b['position'] ?? PHP_INT_MAX));
}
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
<style>.sidebar-link.active{background:linear-gradient(90deg,rgba(197,160,89,.1) 0%,transparent 100%);border-left:3px solid #C5A059;color:#C5A059;}</style>
</head>
<body class="bg-slate-50 font-sans">
<div class="flex h-screen overflow-hidden">
<?php include 'admin_sidebar.php'; ?>
<div class="flex-1 flex flex-col overflow-hidden">
<?php include 'admin_topbar.php'; ?>
<main class="flex-1 overflow-y-auto p-6 lg:p-8">

<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">Publish Class Results</h1>
    <p class="text-slate-500 text-sm mt-1">Choose a class, calculate positions, then publish. Positions are worked out within that class only.</p>
</div>

<?php if ($flash): ?>
<div class="mb-5 p-4 rounded-xl border text-sm <?php echo $flash[0] === 'ok' ? 'bg-green-50 border-green-200 text-green-800' : 'bg-red-50 border-red-200 text-red-800'; ?>">
    <?php echo htmlspecialchars($flash[1]); ?>
</div>
<?php endif; ?>

<!-- Selector -->
<form method="GET" class="bg-white rounded-xl border border-slate-200 p-5 mb-6 grid md:grid-cols-4 gap-4 items-end">
    <div>
        <label class="text-xs font-semibold text-slate-600 mb-1 block">Session</label>
        <select name="session_id" id="session" required class="w-full border-slate-200 rounded-lg text-sm">
            <?php foreach ($sessions as $s): ?>
            <option value="<?php echo $s['id']; ?>" <?php echo (int)$s['id'] === $session_id ? 'selected' : ''; ?>><?php echo htmlspecialchars($s['session_name']); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div>
        <label class="text-xs font-semibold text-slate-600 mb-1 block">Term</label>
        <select name="term_id" id="term" required class="w-full border-slate-200 rounded-lg text-sm"></select>
    </div>
    <div>
        <label class="text-xs font-semibold text-slate-600 mb-1 block">Class</label>
        <select name="class_id" required class="w-full border-slate-200 rounded-lg text-sm">
            <option value="">Select Class</option>
            <?php foreach ($classes as $c): ?>
            <option value="<?php echo $c['id']; ?>" <?php echo (int)$c['id'] === $class_id ? 'selected' : ''; ?>><?php echo htmlspecialchars($c['class_name'] . ' ' . $c['arm']); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <button class="bg-primary text-white px-5 py-2.5 rounded-lg font-bold text-sm">Load Class</button>
</form>

<?php if ($data && $data['class_size'] === 0): ?>
<div class="bg-white rounded-xl border border-slate-200 p-12 text-center text-slate-500">
    No students are registered in <?php echo htmlspecialchars($class_label); ?> for this session. Register them on the class roster first.
</div>

<?php elseif ($data): ?>
<div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-5">
    <?php foreach ([
        'Students in Class' => $data['class_size'],
        'With Scores'       => $data['ranked'],
        'Positions'         => $data['up_to_date'] ? 'Calculated' : 'Not calculated',
        'Published'         => $published_count,
    ] as $label => $value): ?>
    <div class="bg-white rounded-xl border border-slate-200 p-4 text-center">
        <p class="text-xl font-black text-primary"><?php echo $value; ?></p>
        <p class="text-xs text-slate-500 font-semibold uppercase mt-1"><?php echo $label; ?></p>
    </div>
    <?php endforeach; ?>
</div>

<?php if ($data['old_format']): ?>
<div class="mb-5 p-4 bg-red-50 border border-red-200 rounded-xl text-sm text-red-800">
    <strong><?php echo $data['old_format']; ?> score(s)</strong> were saved in the old CA 20 / 20, Exam 60 format.
    Re-enter them with the new format before calculating positions.
</div>
<?php endif; ?>

<?php if ($warnings): ?>
<details class="mb-5 p-4 bg-amber-50 border border-amber-200 rounded-xl text-sm text-amber-900">
    <summary class="cursor-pointer font-bold"><?php echo count($warnings); ?> item(s) to check before publishing</summary>
    <ul class="list-disc pl-5 mt-2 space-y-1">
        <?php foreach ($warnings as $w): ?><li><?php echo htmlspecialchars($w); ?></li><?php endforeach; ?>
    </ul>
</details>
<?php endif; ?>

<form method="POST">
    <input type="hidden" name="token" value="<?php echo $_SESSION['publish_token']; ?>">
    <input type="hidden" name="session_id" value="<?php echo $session_id; ?>">
    <input type="hidden" name="term_id" value="<?php echo $term_id; ?>">
    <input type="hidden" name="class_id" value="<?php echo $class_id; ?>">

    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden mb-5">
        <div class="px-5 py-4 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-bold text-slate-900"><?php echo htmlspecialchars($class_label); ?></h2>
            <button type="submit" name="action" value="calculate" <?php echo (!$data['ranked'] || $data['old_format']) ? 'disabled' : ''; ?>
                class="inline-flex items-center gap-2 bg-gold text-primary px-5 py-2.5 rounded-lg font-bold text-sm disabled:opacity-40 disabled:cursor-not-allowed">
                <span class="material-symbols-outlined text-base">calculate</span>Calculate Positions
            </button>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                    <tr>
                        <th class="px-4 py-3 text-center">Position</th>
                        <th class="px-4 py-3 text-left">Student</th>
                        <th class="px-4 py-3 text-center">Subjects</th>
                        <th class="px-4 py-3 text-center">Total</th>
                        <th class="px-4 py-3 text-center">Average</th>
                        <th class="px-4 py-3 text-center">Grade</th>
                        <th class="px-4 py-3 text-center">Status</th>
                        <th class="px-4 py-3 text-right">Result Sheet</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                <?php foreach ($rows as $id => $s):
                    $has = $s['count'] > 0;
                    $g = $has ? gradeFor($s['average'])['grade'] : '';
                    $pub = !empty($data['saved'][$id]['published']);
                ?>
                    <tr>
                        <td class="px-4 py-2.5 text-center font-black text-primary">
                            <?php echo ($data['up_to_date'] && $s['position']) ? ordinal($s['position']) : '—'; ?>
                        </td>
                        <td class="px-4 py-2.5">
                            <p class="font-semibold text-slate-800"><?php echo htmlspecialchars($s['last_name'] . ', ' . $s['first_name'] . ' ' . $s['middle_name']); ?></p>
                            <p class="text-xs text-slate-400 font-mono"><?php echo htmlspecialchars($s['reg_no']); ?></p>
                        </td>
                        <td class="px-4 py-2.5 text-center"><?php echo $s['count']; ?></td>
                        <td class="px-4 py-2.5 text-center"><?php echo $has ? formatScore($s['total']) : '—'; ?></td>
                        <td class="px-4 py-2.5 text-center font-bold"><?php echo $has ? number_format($s['average'], 2) . '%' : '—'; ?></td>
                        <td class="px-4 py-2.5 text-center <?php echo $g ? gradeCssClass($g) : ''; ?>"><?php echo $g ?: '—'; ?></td>
                        <td class="px-4 py-2.5 text-center">
                            <span class="px-2 py-0.5 rounded-full text-xs font-semibold <?php echo $pub ? 'bg-green-100 text-green-700' : 'bg-slate-100 text-slate-500'; ?>">
                                <?php echo $pub ? 'Published' : 'Not published'; ?>
                            </span>
                        </td>
                        <td class="px-4 py-2.5 text-right whitespace-nowrap text-xs font-semibold">
                            <a class="text-primary hover:underline" href="enter_student_results.php?<?php echo $query; ?>&student_id=<?php echo $id; ?>&tab=summary">Comments &amp; Ratings</a>
                            <?php if ($s['subjects']): ?>
                            <span class="text-slate-300 mx-1">|</span>
                            <a class="text-primary hover:underline" target="_blank" href="preview_result.php?<?php echo $query; ?>&student_id=<?php echo $id; ?>">Preview</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-200 p-5">
        <h3 class="font-bold text-slate-900 mb-1">Publish</h3>
        <p class="text-xs text-slate-500 mb-4">These three fields apply to the whole class. Leave one blank to keep what is already saved.</p>
        <div class="grid md:grid-cols-3 gap-4 mb-4">
            <div>
                <label class="text-xs font-semibold text-slate-600 mb-1 block">Next Term Begins</label>
                <input type="date" name="next_term_begins" value="<?php echo htmlspecialchars($first_saved['next_term_begins'] ?? ''); ?>" class="w-full border-slate-200 rounded-lg text-sm">
            </div>
            <div>
                <label class="text-xs font-semibold text-slate-600 mb-1 block">Form Teacher's Name</label>
                <input type="text" name="class_teacher_name" value="<?php echo htmlspecialchars($first_saved['class_teacher_name'] ?? ''); ?>" class="w-full border-slate-200 rounded-lg text-sm">
            </div>
            <div>
                <label class="text-xs font-semibold text-slate-600 mb-1 block">Principal's Name</label>
                <input type="text" name="principal_name" value="<?php echo htmlspecialchars($first_saved['principal_name'] ?? ''); ?>" class="w-full border-slate-200 rounded-lg text-sm">
            </div>
        </div>
        <?php if ($warnings): ?>
        <label class="flex items-center gap-2 text-sm text-amber-800 mb-4">
            <input type="checkbox" name="confirm_incomplete" value="1" class="rounded">
            I have checked the missing scores listed above. Publish anyway.
        </label>
        <?php endif; ?>
        <div class="flex flex-wrap gap-3 items-center">
            <button type="submit" name="action" value="publish" <?php echo $data['up_to_date'] && !$data['old_format'] ? '' : 'disabled'; ?>
                class="inline-flex items-center gap-2 bg-primary text-white px-6 py-3 rounded-lg font-bold disabled:opacity-40 disabled:cursor-not-allowed">
                <span class="material-symbols-outlined">publish</span>Publish Class Results
            </button>
            <?php if ($published_count): ?>
            <button type="submit" name="action" value="unpublish" onclick="return confirm('Hide the published results for this class?')"
                class="px-5 py-3 rounded-lg font-semibold text-sm border border-red-200 text-red-700 hover:bg-red-50">Unpublish</button>
            <?php endif; ?>
            <?php if (!$data['up_to_date']): ?><span class="text-xs text-slate-500">Calculate positions to enable publishing.</span><?php endif; ?>
        </div>
    </div>
</form>
<?php endif; ?>

</main>
</div>
</div>
<script>
const TERMS = <?php echo json_encode($terms, JSON_HEX_TAG); ?>;
const SELECTED_TERM = <?php echo $term_id; ?>;
const sessionSelect = document.getElementById('session');
const termSelect = document.getElementById('term');
function loadTerms() {
    termSelect.innerHTML = '';
    TERMS.filter(t => t.session_id == sessionSelect.value).forEach(t => {
        termSelect.add(new Option(t.term_name, t.id, false, t.id == SELECTED_TERM));
    });
}
sessionSelect.addEventListener('change', loadTerms);
loadTerms();
</script>
</body>
</html>
