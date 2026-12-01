<?php
require_once '../config/database.php';
require_once '../includes/result_sheet.php';
ensureResultsSchema($conn);

// ── Validate POST data ────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$student_id_raw = trim($_POST['student_id'] ?? '');
$pin_raw        = strtoupper(trim($_POST['pin_code'] ?? ''));
$session_id     = intval($_POST['session_id'] ?? 0);
$term_id        = intval($_POST['term_id'] ?? 0);

// Missing fields check
if (!$student_id_raw || !$pin_raw || !$session_id || !$term_id) {
    header('Location: index.php?error=missing_fields&'.http_build_query([
        'student_id' => $student_id_raw,
        'session_id' => $session_id,
        'term_id'    => $term_id,
    ]));
    exit;
}

// ── 1. Validate scratch card PIN ──────────────────────────────────────────────
$pin_stmt = $conn->prepare("SELECT * FROM scratch_cards WHERE pin_code = ?");
$pin_stmt->bind_param("s", $pin_raw);
$pin_stmt->execute();
$card = $pin_stmt->get_result()->fetch_assoc();

if (!$card) {
    header('Location: index.php?error=invalid_pin&student_id='.urlencode($student_id_raw).'&session_id='.$session_id.'&term_id='.$term_id);
    exit;
}
if (!$card['is_activated']) {
    header('Location: index.php?error=inactive_card&student_id='.urlencode($student_id_raw).'&session_id='.$session_id.'&term_id='.$term_id);
    exit;
}
if ($card['times_used'] >= $card['max_uses']) {
    header('Location: index.php?error=used_up&student_id='.urlencode($student_id_raw).'&session_id='.$session_id.'&term_id='.$term_id);
    exit;
}

// ── 2. Fetch student ───────────────────────────────────────────────────────────
$stmt = $conn->prepare("SELECT * FROM students WHERE student_id = ? AND status = 'Active'");
$stmt->bind_param("s", $student_id_raw);
$stmt->execute();
$student = $stmt->get_result()->fetch_assoc();

if (!$student) {
    header('Location: index.php?error=no_student&session_id='.$session_id.'&term_id='.$term_id);
    exit;
}

// ── 3. Check summary is PUBLISHED before doing anything else ─────────────────
// Students must not see results until admin has published them.
$stmt = $conn->prepare("SELECT * FROM result_summary WHERE student_id=? AND session_id=? AND term_id=? AND published=1");
$stmt->bind_param("iii", $student['id'], $session_id, $term_id);
$stmt->execute();
$summary = $stmt->get_result()->fetch_assoc();

if (!$summary) {
    // Results not yet published by admin — do NOT deduct a PIN use
    header('Location: index.php?error=not_published&student_id='.urlencode($student_id_raw).'&session_id='.$session_id.'&term_id='.$term_id);
    exit;
}

// ── 4. Load the report sheet ───────────────────────────────────────────────────
$sheet = loadResultSheet($conn, (int)$student['id'], $session_id, $term_id);
if (!$sheet) {
    header('Location: index.php?error=no_results&student_id='.urlencode($student_id_raw).'&session_id='.$session_id.'&term_id='.$term_id);
    exit;
}

// ── 5. Deduct PIN use (only now — published results confirmed) ─────────────────
$stmt = $conn->prepare("UPDATE scratch_cards SET times_used = times_used + 1 WHERE id = ? AND times_used < max_uses");
$stmt->bind_param("i", $card['id']);
$stmt->execute();
if ($stmt->affected_rows !== 1) {
    header('Location: index.php?error=used_up&session_id='.$session_id.'&term_id='.$term_id);
    exit;
}
$uses_left = max(0, $card['max_uses'] - ($card['times_used'] + 1));

// ── Render page ────────────────────────────────────────────────────────────────
$page_title = "Result — " . htmlspecialchars($student['first_name'] . " " . $student['last_name']);
include '../includes/header.php';
?>

<section class="rs-wrap py-8 bg-slate-100">
<div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
    <div class="no-print mb-6 flex flex-wrap items-center justify-between gap-4">
        <a href="index.php" class="inline-flex items-center gap-2 text-primary hover:underline text-sm font-semibold">
            <span class="material-symbols-outlined text-sm">arrow_back</span>Check Another Result
        </a>
        <div class="flex items-center gap-4">
            <span class="text-xs text-slate-500">PIN uses remaining: <?php echo $uses_left; ?></span>
            <button onclick="window.print()"
                class="inline-flex items-center gap-2 bg-primary text-white px-5 py-2.5 rounded-xl font-semibold hover:bg-primary/90 transition-all text-sm shadow">
                <span class="material-symbols-outlined text-sm">print</span>Print Result
            </button>
        </div>
    </div>

    <?php renderResultSheet($sheet, '../'); ?>
</div>
</section>

<?php include '../includes/footer.php'; ?>
