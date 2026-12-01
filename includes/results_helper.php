<?php
/**
 * results_helper.php
 * Single source of truth for result scoring, grading, class positions and
 * publishing. Used by the admin result pages and the public result checker.
 */

/* ── Score limits ─────────────────────────────────────────────────────────── */
const RESULT_SCORE_LIMITS = ['ca1' => 10, 'ca2' => 10, 'ca3' => 10, 'exam' => 70];

/* ── Grading scheme (from the school's report sheet) ──────────────────────── */
const RESULT_GRADES = [
    // minimum score, grade, remark, range shown in the grade key
    ['min' => 70, 'grade' => 'A', 'remark' => 'Distinction', 'range' => '70% & Above'],
    ['min' => 60, 'grade' => 'B', 'remark' => 'Credit',      'range' => '60% - 69%'],
    ['min' => 50, 'grade' => 'C', 'remark' => 'Credit',      'range' => '50% - 59%'],
    ['min' => 45, 'grade' => 'D', 'remark' => 'Pass',        'range' => '45% - 49%'],
    ['min' => 40, 'grade' => 'E', 'remark' => 'Weak Pass',   'range' => '40% - 44%'],
    ['min' => 0,  'grade' => 'F', 'remark' => 'Failure',     'range' => '0% - 39%'],
];

/* ── Skill ratings (5 = best, 1 = lowest). Edit these lists if needed. ────── */
const RESULT_PSYCHOMOTOR = [
    'Handwriting', 'Verbal Fluency', 'Games', 'Sports',
    'Handling Tools', 'Drawing and Painting', 'Musical Skills',
];
const RESULT_AFFECTIVE = [
    'Punctuality', 'Neatness', 'Politeness', 'Initiative', 'Cooperation With Others',
    'Leadership', 'Helping Others', 'Emotional Stability', 'Health',
    'Attitude to School Work', 'Attentiveness', 'Perseverance', 'Relationship With Teachers',
];

function gradeFor(float $score): array {
    foreach (RESULT_GRADES as $g) {
        if ($score >= $g['min']) return $g;
    }
    return RESULT_GRADES[count(RESULT_GRADES) - 1];
}

function gradeCssClass(string $grade): string {
    return [
        'A' => 'text-green-600 font-bold',  'B' => 'text-blue-600 font-bold',
        'C' => 'text-yellow-600 font-bold', 'D' => 'text-orange-600 font-bold',
        'E' => 'text-orange-600 font-bold',
    ][$grade] ?? 'text-red-600 font-bold';
}

/** A typed remark is kept; a blank or automatic one follows the new grade. */
function resultRemark(string $typed, float $total): string {
    $typed = trim($typed);
    $automatic = array_merge(
        array_column(RESULT_GRADES, 'remark'),
        ['Excellent', 'Very Good', 'Good', 'Fail']   // remarks from the old grading scheme
    );
    return ($typed === '' || in_array($typed, $automatic, true)) ? gradeFor($total)['remark'] : $typed;
}

function ordinal(int $n): string {
    if (in_array($n % 100, [11, 12, 13], true)) return $n . 'th';
    return $n . ([1 => 'st', 2 => 'nd', 3 => 'rd'][$n % 10] ?? 'th');
}

/** Show 8 as "8" and 8.5 as "8.5". */
function formatScore($score): string {
    return rtrim(rtrim(number_format((float)$score, 2, '.', ''), '0'), '.');
}

/* ── Database upgrade (runs automatically, only adds what is missing) ─────── */
function ensureResultsSchema(mysqli $conn): void {
    static $done = false;
    if ($done) return;

    $has = function (string $column) use ($conn): bool {
        return $conn->query("SHOW COLUMNS FROM results LIKE '$column'")->num_rows > 0;
    };
    // ca3 stays NULL on results saved before this upgrade (old 20/20/60 format).
    if (!$has('ca3'))              $conn->query("ALTER TABLE results ADD COLUMN ca3 DECIMAL(5,2) NULL DEFAULT NULL AFTER ca2");
    if (!$has('subject_position')) $conn->query("ALTER TABLE results ADD COLUMN subject_position INT NULL DEFAULT NULL");
    $conn->query("
        CREATE TABLE IF NOT EXISTS result_ratings (
            id INT AUTO_INCREMENT PRIMARY KEY,
            student_id INT NOT NULL,
            session_id INT NOT NULL,
            term_id INT NOT NULL,
            ratings TEXT NOT NULL,
            UNIQUE KEY unique_rating (student_id, session_id, term_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    // If this database auto-generates the total, make it a normal column
    $col = $conn->query("SHOW COLUMNS FROM results LIKE 'total_score'")->fetch_assoc();
    if ($col && preg_match('/(VIRTUAL|STORED) GENERATED/i', $col['Extra'])) {
        if (stripos($col['Extra'], 'VIRTUAL') !== false) {
            $conn->query("ALTER TABLE results DROP COLUMN total_score");
            $conn->query("ALTER TABLE results ADD COLUMN total_score DECIMAL(5,2) DEFAULT 0.00 AFTER exam_score");
            $conn->query("UPDATE results SET total_score = ca1 + ca2 + COALESCE(ca3,0) + exam_score");
        } else {
            $conn->query("ALTER TABLE results MODIFY total_score DECIMAL(5,2) DEFAULT 0.00");
        }
    }
    // Older databases have triggers that overwrite the total with CA1 + CA2 + Exam,
    // which would leave out the 3rd CA. The total is now calculated by the code.
    $triggers = $conn->query("SHOW TRIGGERS WHERE `Table` = 'results'")->fetch_all(MYSQLI_ASSOC);
    foreach ($triggers as $t) {
        if (stripos($t['Statement'], 'total_score') !== false && stripos($t['Statement'], 'ca3') === false) {
            $conn->query('DROP TRIGGER IF EXISTS `' . str_replace('`', '``', $t['Trigger']) . '`');
        }
    }
    $done = true;
}

/**
 * Validate one row of score inputs.
 * Returns null when every box is blank, an error string when invalid,
 * or ['ca1'=>, 'ca2'=>, 'ca3'=>, 'exam'=>, 'total'=>].
 */
function readScoreRow(array $raw) {
    $labels = ['ca1' => '1st CA', 'ca2' => '2nd CA', 'ca3' => '3rd CA', 'exam' => 'Exam'];
    $blank = true;
    $scores = [];
    foreach (RESULT_SCORE_LIMITS as $key => $max) {
        $value = trim((string)($raw[$key] ?? ''));
        if ($value !== '') $blank = false;
        if ($value !== '' && !is_numeric($value)) return $labels[$key] . ' must be a number';
        $number = round((float)$value, 2);
        if ($number < 0 || $number > $max) return $labels[$key] . " must be between 0 and $max";
        $scores[$key] = $number;
    }
    if ($blank) return null;
    $scores['total'] = array_sum($scores);
    return $scores;
}

/**
 * Insert or update one subject score.
 * Returns true if the marks actually changed (positions must then be redone).
 */
function saveSubjectScore(mysqli $conn, int $student_id, int $subject_id, int $class_id,
                          int $session_id, int $term_id, array $s, string $remark, int $entered_by): bool {
    $stmt = $conn->prepare("SELECT class_id, ca1, ca2, ca3, exam_score FROM results
                            WHERE student_id=? AND subject_id=? AND session_id=? AND term_id=?");
    $stmt->bind_param("iiii", $student_id, $subject_id, $session_id, $term_id);
    $stmt->execute();
    $old = $stmt->get_result()->fetch_assoc();

    $changed = !$old || $old['ca3'] === null || (int)$old['class_id'] !== $class_id
        || (float)$old['ca1'] != $s['ca1'] || (float)$old['ca2'] != $s['ca2']
        || (float)$old['ca3'] != $s['ca3'] || (float)$old['exam_score'] != $s['exam'];

    $grade  = gradeFor($s['total'])['grade'];
    $remark = resultRemark($remark, $s['total']);

    $stmt = $conn->prepare("
        INSERT INTO results
            (student_id, subject_id, class_id, session_id, term_id,
             ca1, ca2, ca3, exam_score, total_score, grade, remark, entered_by)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE
            class_id=VALUES(class_id), ca1=VALUES(ca1), ca2=VALUES(ca2), ca3=VALUES(ca3),
            exam_score=VALUES(exam_score), total_score=VALUES(total_score),
            grade=VALUES(grade), remark=VALUES(remark), entered_by=VALUES(entered_by)
    ");
    $stmt->bind_param("iiiiidddddssi",
        $student_id, $subject_id, $class_id, $session_id, $term_id,
        $s['ca1'], $s['ca2'], $s['ca3'], $s['exam'], $s['total'], $grade, $remark, $entered_by);
    $stmt->execute();

    // Never accept a total that the database has altered
    $stmt = $conn->prepare("SELECT total_score FROM results
                            WHERE student_id=? AND subject_id=? AND session_id=? AND term_id=?");
    $stmt->bind_param("iiii", $student_id, $subject_id, $session_id, $term_id);
    $stmt->execute();
    if (abs((float)$stmt->get_result()->fetch_assoc()['total_score'] - $s['total']) > 0.001) {
        die('The database is changing result totals. In phpMyAdmin, run: '
          . 'DROP TRIGGER IF EXISTS trg_results_before_insert; DROP TRIGGER IF EXISTS trg_results_before_update; '
          . 'then save the scores again.');
    }
    return $changed;
}

/**
 * Marks changed, so every position in that class is out of date: clear the
 * positions and hide the class results until they are published again.
 * Returns the number of students whose published result was hidden.
 */
function invalidateClassResults(mysqli $conn, int $class_id, int $session_id, int $term_id): int {
    $where = "class_id=$class_id AND session_id=$session_id AND term_id=$term_id";
    $published = (int)$conn->query("SELECT COUNT(*) c FROM result_summary WHERE $where AND published=1")->fetch_assoc()['c'];
    $conn->query("UPDATE result_summary SET published=0, published_at=NULL, overall_position=NULL WHERE $where");
    $conn->query("UPDATE results SET subject_position=NULL WHERE $where");
    return $published;
}

/** Highest score is 1st. Equal scores share a position (1st, 1st, 3rd). */
function rankScores(array $scores): array {
    $positions = [];
    foreach ($scores as $id => $score) {
        $higher = 0;
        foreach ($scores as $other) {
            if (round($other, 2) > round($score, 2)) $higher++;
        }
        $positions[$id] = $higher + 1;
    }
    return $positions;
}

/**
 * Work out totals, averages, class positions and subject positions for one
 * class in one term. Reads only; saves nothing.
 */
function computeClassResults(mysqli $conn, int $class_id, int $session_id, int $term_id): array {
    $students = [];
    $q = $conn->query("
        SELECT s.id, s.student_id AS reg_no, s.first_name, COALESCE(s.middle_name,'') AS middle_name, s.last_name
        FROM class_enrollments ce
        JOIN students s ON s.id = ce.student_id
        WHERE ce.class_id=$class_id AND ce.session_id=$session_id AND s.status='Active'
        ORDER BY s.last_name, s.first_name
    ");
    while ($row = $q->fetch_assoc()) {
        $students[(int)$row['id']] = $row + [
            'count' => 0, 'total' => 0.0, 'average' => 0.0, 'position' => null,
            'subjects' => [], 'old_format' => 0, 'no_exam' => [], 'missing' => [],
        ];
    }

    $by_subject = [];     // subject_id => [result_id => total]
    $subject_names = [];
    $rows = [];
    $q = $conn->query("
        SELECT r.id, r.student_id, r.subject_id, r.ca1, r.ca2, r.ca3, r.exam_score,
               r.total_score, r.subject_position, sub.subject_name
        FROM results r
        JOIN subjects sub ON sub.id = r.subject_id
        WHERE r.class_id=$class_id AND r.session_id=$session_id AND r.term_id=$term_id
    ");
    while ($r = $q->fetch_assoc()) {
        $sid = (int)$r['student_id'];
        if (!isset($students[$sid])) continue;       // no longer in this class
        $subject_names[$r['subject_id']] = $r['subject_name'];
        $students[$sid]['subjects'][$r['subject_id']] = true;
        if ($r['ca3'] === null) { $students[$sid]['old_format']++; continue; }
        $students[$sid]['count']++;
        $students[$sid]['total'] += (float)$r['total_score'];
        if ((float)$r['exam_score'] == 0) $students[$sid]['no_exam'][] = $r['subject_name'];
        $by_subject[$r['subject_id']][(int)$r['id']] = (float)$r['total_score'];
        $rows[(int)$r['id']] = $r;
    }

    $averages = [];
    foreach ($students as $id => &$st) {
        if ($st['count'] === 0) continue;
        $st['average'] = round($st['total'] / $st['count'], 2);
        $averages[$id] = $st['average'];
        foreach (array_diff_key($subject_names, $st['subjects']) as $name) $st['missing'][] = $name;
    }
    unset($st);
    foreach (rankScores($averages) as $id => $pos) $students[$id]['position'] = $pos;

    $subject_positions = [];
    foreach ($by_subject as $scores) $subject_positions += rankScores($scores);

    // Subjects on the class list that nobody has a score for yet
    $unscored = [];
    $q = $conn->query("SELECT s.id, s.subject_name FROM class_subjects cs JOIN subjects s ON s.id=cs.subject_id
                       WHERE cs.class_id=$class_id AND s.is_active=1 ORDER BY s.subject_name");
    while ($s = $q->fetch_assoc()) {
        if (!isset($subject_names[$s['id']])) $unscored[] = $s['subject_name'];
    }

    // Saved values, to tell whether "Calculate" is up to date
    $saved = [];
    $q = $conn->query("SELECT * FROM result_summary WHERE class_id=$class_id AND session_id=$session_id AND term_id=$term_id");
    while ($s = $q->fetch_assoc()) $saved[(int)$s['student_id']] = $s;

    $up_to_date = count($averages) > 0;
    foreach ($students as $id => $st) {
        if ($st['position'] === null) continue;
        $s = $saved[$id] ?? null;
        if (!$s || $s['overall_position'] !== ordinal($st['position'])
            || (float)$s['average_score'] != $st['average']
            || (float)$s['total_score'] != round($st['total'], 2)
            || (int)$s['class_size'] !== count($students)) $up_to_date = false;
    }
    foreach ($subject_positions as $rid => $pos) {
        if ((int)$rows[$rid]['subject_position'] !== $pos) $up_to_date = false;
    }

    return [
        'students'          => $students,
        'class_size'        => count($students),
        'ranked'            => count($averages),
        'subject_positions' => $subject_positions,
        'unscored'          => $unscored,
        'old_format'        => array_sum(array_column($students, 'old_format')),
        'saved'             => $saved,
        'up_to_date'        => $up_to_date,
    ];
}

/**
 * Save positions for a class and, if $publish is true, make the results
 * visible in the result checker. Teacher/principal comments are not touched.
 * $meta: next_term_begins, class_teacher_name, principal_name (blank = keep).
 */
function saveClassResults(mysqli $conn, int $class_id, int $session_id, int $term_id,
                          bool $publish, array $meta = []): array {
    $conn->begin_transaction();
    try {
        $data = computeClassResults($conn, $class_id, $session_id, $term_id);
        if ($data['ranked'] === 0) throw new RuntimeException('No scores have been entered for this class and term.');
        if ($data['old_format'] > 0) throw new RuntimeException('Some scores are still in the old format. Re-enter them first.');

        $conn->query("UPDATE results SET subject_position=NULL
                      WHERE class_id=$class_id AND session_id=$session_id AND term_id=$term_id");
        $stmt = $conn->prepare("UPDATE results SET subject_position=? WHERE id=?");
        foreach ($data['subject_positions'] as $result_id => $pos) {
            $stmt->bind_param("ii", $pos, $result_id);
            $stmt->execute();
        }

        $upsert = $conn->prepare("
            INSERT INTO result_summary
                (student_id, class_id, session_id, term_id, total_subjects, total_score,
                 average_score, overall_grade, overall_position, class_size,
                 class_teacher_name, principal_name, next_term_begins, result_unique_id, date_issued)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,CURDATE())
            ON DUPLICATE KEY UPDATE
                class_id=VALUES(class_id), total_subjects=VALUES(total_subjects),
                total_score=VALUES(total_score), average_score=VALUES(average_score),
                overall_grade=VALUES(overall_grade), overall_position=VALUES(overall_position),
                class_size=VALUES(class_size),
                class_teacher_name=IF(VALUES(class_teacher_name)='', class_teacher_name, VALUES(class_teacher_name)),
                principal_name=IF(VALUES(principal_name)='', principal_name, VALUES(principal_name)),
                next_term_begins=COALESCE(VALUES(next_term_begins), next_term_begins),
                result_unique_id=COALESCE(result_unique_id, VALUES(result_unique_id))
        ");

        $teacher   = trim($meta['class_teacher_name'] ?? '');
        $principal = trim($meta['principal_name'] ?? '');
        $next_term = trim($meta['next_term_begins'] ?? '') ?: null;
        $ranked_ids = [];

        foreach ($data['students'] as $student_id => $st) {
            if ($st['position'] === null) continue;
            $grade    = gradeFor($st['average'])['grade'];
            $position = ordinal($st['position']);
            $total    = round($st['total'], 2);
            $uid      = sprintf('GOLA-%d%02d-%05d', $session_id, $term_id, $student_id);
            $upsert->bind_param("iiiiiddssissss",
                $student_id, $class_id, $session_id, $term_id, $st['count'], $total,
                $st['average'], $grade, $position, $data['class_size'],
                $teacher, $principal, $next_term, $uid);
            $upsert->execute();
            $ranked_ids[] = $student_id;
        }

        $ids = implode(',', $ranked_ids);
        // Anyone with no scores (or who left the class) must not keep an old result
        $conn->query("UPDATE result_summary SET published=0, published_at=NULL, overall_position=NULL
                      WHERE class_id=$class_id AND session_id=$session_id AND term_id=$term_id
                      AND student_id NOT IN ($ids)");
        if ($publish) {
            $conn->query("UPDATE result_summary SET published=1, published_at=NOW(), date_issued=CURDATE()
                          WHERE class_id=$class_id AND session_id=$session_id AND term_id=$term_id
                          AND student_id IN ($ids)");
        }
        $conn->commit();
        return $data;
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}
