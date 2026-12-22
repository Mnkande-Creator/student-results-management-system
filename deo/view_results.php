<?php
require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (
    $_SESSION["role_code"] !== "DEO_PRIMARY" &&
    $_SESSION["role_code"] !== "DEO_SECONDARY"
) {
    http_response_code(403);
    die("Access denied.");
}

$first_name = $_SESSION["first_name"] ?? "";
$last_name = $_SESSION["last_name"] ?? "";
$full_name = trim($first_name . " " . $last_name);
$role_name = $_SESSION["role_name"] ?? "District Education Officer";
$department_id = (int)($_SESSION["department_id"] ?? 0);
$examination_id = (int)($_GET["examination_id"] ?? 0);

if ($examination_id <= 0) {
    http_response_code(400);
    die("Invalid examination ID.");
}

// Only published examinations belonging to this DEO's education department.
$stmt = $pdo->prepare("
    SELECT
        e.examination_id,
        e.status,
        e.examination_type,
        ep.period_name,
        t.term_name,
        ay.year AS academic_year,
        c.class_name,
        s.subject_code,
        s.subject_name,
        sch.school_name,
        gs.maximum_marks
    FROM examinations e
    JOIN examination_periods ep
        ON e.examination_period_id = ep.examination_period_id
    JOIN terms t
        ON e.term_id = t.term_id
    JOIN academic_years ay
        ON e.academic_year_id = ay.academic_year_id
    JOIN class_subjects cs
        ON e.class_subject_id = cs.class_subject_id
    JOIN classes c
        ON cs.class_id = c.class_id
    JOIN subjects s
        ON cs.subject_id = s.subject_id
    JOIN schools sch
        ON c.school_id = sch.school_id
    JOIN grading_scales gs
        ON e.grading_scale_id = gs.grading_scale_id
    WHERE e.examination_id = ?
      AND e.status = 'PUBLISHED'
      AND sch.department_id = ?
");
$stmt->execute([$examination_id, $department_id]);
$exam = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$exam) {
    http_response_code(404);
    die("Examination not found, not published, or you are not authorized to view it.");
}

$resultStmt = $pdo->prepare("
    SELECT
        ec.examination_number,
        st.admission_number,
        CONCAT(
            st.first_name,
            ' ',
            COALESCE(CONCAT(st.middle_name, ' '), ''),
            st.last_name
        ) AS student_name,
        r.marks,
        r.grade,
        r.remarks
    FROM examination_candidates ec
    JOIN students st
        ON ec.student_id = st.student_id
    LEFT JOIN results r
        ON r.examination_id = ec.examination_id
       AND r.student_id = ec.student_id
    WHERE ec.examination_id = ?
    ORDER BY ec.examination_number
");
$resultStmt->execute([$examination_id]);
$results = $resultStmt->fetchAll(PDO::FETCH_ASSOC);

$candidates = count($results);
$recorded_marks = array_values(array_filter($results, static function ($row) {
    return $row["marks"] !== null && $row["marks"] !== "";
}));
$marks = array_map(static function ($row) {
    return (float)$row["marks"];
}, $recorded_marks);
$results_recorded = count($marks);
$average_mark = $results_recorded > 0 ? array_sum($marks) / $results_recorded : null;
$highest_mark = $results_recorded > 0 ? max($marks) : null;
$lowest_mark = $results_recorded > 0 ? min($marks) : null;

$grade_distribution = [];
foreach ($results as $row) {
    $grade = trim((string)($row["grade"] ?? ""));
    if ($grade === "") {
        continue;
    }
    if (!isset($grade_distribution[$grade])) {
        $grade_distribution[$grade] = 0;
    }
    $grade_distribution[$grade]++;
}
ksort($grade_distribution);

function e(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($exam["period_name"]); ?> - Examination Results</title>
    <style>

        :root {
            --blue: #0876d1;
            --blue-dark: #075fa8;
            --blue-soft: #edf6ff;
            --navy: #25344a;
            --heading: #4d5868;
            --text: #687385;
            --muted: #98a2b1;
            --white: #ffffff;
            --page: #f7f9fc;
            --border: #e1e7ee;
            --line: #dbe5ee;
            --green: #16834f;
            --green-soft: #eaf7f0;
            --shadow: 0 8px 25px rgba(28,61,88,.07);
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        html { scroll-behavior: smooth; }
        body {
            min-height: 100vh;
            font-family: "Poppins", "Segoe UI", Arial, Helvetica, sans-serif;
            background: var(--page);
            color: var(--text);
        }
        a { text-decoration: none; color: inherit; }
        .app { min-height: 100vh; display: flex; }

        .sidebar {
            width: 294px; min-height: 100vh; position: fixed; left: 0; top: 0; bottom: 0;
            display: flex; flex-direction: column; background: #fff;
            border-right: 1px solid var(--border); z-index: 30;
        }
        .sidebar-brand {
            min-height: 103px; display: flex; align-items: center; gap: 13px;
            padding: 18px 25px; border-bottom: 1px solid var(--border);
        }
        .sidebar-brand img { width: 62px; height: 62px; object-fit: contain; flex-shrink: 0; }
        .sidebar-brand-text { display: flex; flex-direction: column; gap: 2px; }
        .sidebar-brand-text strong { color: var(--blue); font-size: 18px; line-height: 1.1; }
        .sidebar-brand-text span { max-width: 140px; color: var(--muted); font-size: 11px; line-height: 1.35; }
        .sidebar-nav { padding: 28px 16px; }
        .nav-label { padding: 0 14px; margin-bottom: 10px; color: #a0a8b4; font-size: 11px; font-weight: 700; letter-spacing: 1.1px; text-transform: uppercase; }
        .nav-link {
            min-height: 48px; display: flex; align-items: center; gap: 14px; padding: 0 18px;
            margin-bottom: 5px; border-radius: 10px; color: #59677a; font-size: 14px; font-weight: 600;
            transition: background .2s ease, color .2s ease;
        }
        .nav-link:hover, .nav-link.active { background: #eaf4ff; color: var(--blue); }
        .nav-icon { width: 18px; text-align: center; font-size: 17px; color: currentColor; }
        .sidebar-bottom { margin-top: auto; padding: 18px 14px 14px; border-top: 1px solid var(--border); }
        .sidebar-user { padding: 14px 16px; margin-bottom: 12px; border: 1px solid #dbe5ee; border-radius: 14px; background: #f8fafc; display: flex; flex-direction: column; gap: 4px; }
        .sidebar-user strong { color: var(--navy); font-size: 13px; }
        .sidebar-user span { color: var(--muted); font-size: 11px; }
        .logout-link { min-height: 44px; display: flex; align-items: center; justify-content: center; border-radius: 11px; background: #fff0f0; color: #d92d20; font-size: 13px; font-weight: 700; }
        .logout-link:hover { background: #ffe3e3; }

        .main { width: calc(100% - 294px); margin-left: 294px; min-height: 100vh; }
        .topbar {
            height: 91px; display: flex; align-items: center; justify-content: space-between;
            padding: 0 30px 0 35px; background: #fff; border-bottom: 1px solid var(--border);
        }
        .topbar-title { display: flex; align-items: center; gap: 14px; }
        .topbar-title h1 { color: var(--navy); font-size: 21px; line-height: 1.2; }
        .topbar-title p { margin-top: 4px; color: var(--muted); font-size: 12px; }
        .topbar-right { display: flex; align-items: center; gap: 16px; }
        .topbar-user { display: flex; flex-direction: column; align-items: flex-end; gap: 3px; }
        .topbar-user strong { color: var(--navy); font-size: 14px; }
        .topbar-user span { color: var(--muted); font-size: 11px; }
        .topbar-logo { width: 48px; height: 48px; object-fit: contain; }
        .mobile-menu { display: none; border: 0; background: transparent; color: var(--blue); font-size: 23px; cursor: pointer; }

        .content { max-width: 1320px; margin: 0 auto; padding: 34px 35px 45px; }
        .page-hero {
            padding: 28px 30px; margin-bottom: 20px; background: #fff;
            border: 1px solid var(--border); border-radius: 18px; box-shadow: var(--shadow);
            border-top: 3px solid var(--blue);
        }
        .eyebrow { display: inline-block; margin-bottom: 8px; color: var(--blue); font-size: 10px; font-weight: 800; letter-spacing: 1.5px; text-transform: uppercase; }
        .page-hero h2 { color: var(--navy); font-size: 26px; line-height: 1.25; }
        .page-hero p { max-width: 820px; margin-top: 9px; color: var(--text); font-size: 12px; line-height: 1.7; }
        .section-card { margin-bottom: 20px; background: #fff; border: 1px solid var(--border); border-radius: 17px; box-shadow: var(--shadow); overflow: hidden; }
        .section-header { display: flex; align-items: center; justify-content: space-between; gap: 20px; padding: 21px 25px; border-bottom: 1px solid #edf1f5; }
        .section-header h2 { color: var(--navy); font-size: 17px; }
        .section-header p { margin-top: 5px; color: var(--muted); font-size: 11px; line-height: 1.5; }
        .section-body { padding: 22px 25px; }
        .exam-meta { display: grid; grid-template-columns: repeat(4, minmax(0,1fr)); gap: 12px; padding: 22px 25px; }
        .meta-box { padding: 15px 16px; border: 1px solid var(--border); border-radius: 12px; background: #fbfcfe; }
        .meta-box span { display: block; margin-bottom: 6px; color: var(--muted); font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .7px; }
        .meta-box strong { display: block; color: var(--heading); font-size: 13px; line-height: 1.45; }
        .summary-grid-results { display: grid; grid-template-columns: repeat(5, minmax(0,1fr)); gap: 12px; padding: 0 25px 22px; }
        .result-summary-card { padding: 17px 16px; border: 1px solid var(--border); border-radius: 13px; background: #fff; }
        .result-summary-card span { display: block; color: var(--muted); font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .7px; }
        .result-summary-card strong { display: block; margin-top: 7px; color: var(--navy); font-size: 23px; line-height: 1.1; }
        .result-summary-card.primary { background: var(--blue-soft); border-color: #d5e9fb; }
        .result-summary-card.primary strong { color: var(--blue); }
        .grade-row { padding: 0 25px 22px; }
        .grade-row h3 { margin-bottom: 10px; color: var(--heading); font-size: 13px; }
        .grade-list { display: flex; flex-wrap: wrap; gap: 9px; }
        .grade-item { min-width: 105px; padding: 10px 13px; border: 1px solid var(--border); border-radius: 10px; background: #fbfcfe; display: flex; align-items: center; justify-content: space-between; gap: 10px; }
        .grade-item strong { color: var(--navy); font-size: 14px; }
        .grade-item span { color: var(--muted); font-size: 10px; }
        .status-badge { display: inline-flex; align-items: center; min-height: 28px; padding: 0 11px; border-radius: 999px; background: var(--green-soft); color: var(--green); font-size: 10px; font-weight: 800; }

        .table-wrap { overflow-x: auto; }
        .results-table { width: 100%; border-collapse: collapse; min-width: 760px; }
        .results-table th { padding: 13px 18px; background: #f8fafc; border-bottom: 1px solid var(--border); color: #7b8797; font-size: 10px; font-weight: 800; letter-spacing: .7px; text-transform: uppercase; text-align: left; white-space: nowrap; }
        .results-table td { padding: 14px 18px; border-bottom: 1px solid #edf1f5; color: var(--text); font-size: 12px; vertical-align: middle; }
        .results-table tbody tr:hover { background: #fbfdff; }
        .results-table tbody tr:last-child td { border-bottom: 0; }
        .student-name { display: block; color: var(--navy); font-weight: 700; }
        .student-admission { display: block; margin-top: 3px; color: var(--muted); font-size: 10px; }
        .mark-value { color: var(--navy); font-weight: 800; }
        .grade-badge { display: inline-flex; min-width: 31px; height: 27px; align-items: center; justify-content: center; padding: 0 8px; border-radius: 8px; background: var(--green-soft); color: var(--green); font-size: 11px; font-weight: 800; }
        .remarks { color: var(--text); font-size: 11px; }
        .empty-state { padding: 45px 25px; text-align: center; }
        .empty-state h3 { color: var(--navy); font-size: 15px; }
        .empty-state p { max-width: 560px; margin: 8px auto 0; color: var(--muted); font-size: 11px; line-height: 1.65; }
        .page-actions { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 20px 25px; border-top: 1px solid #edf1f5; }
        .action-left, .action-right { display: flex; gap: 9px; flex-wrap: wrap; }
        .btn { display: inline-flex; align-items: center; justify-content: center; min-height: 37px; padding: 0 15px; border: 0; border-radius: 9px; font-size: 11px; font-weight: 700; cursor: pointer; transition: .2s ease; white-space: nowrap; }
        .btn-primary { background: var(--blue); color: #fff; }
        .btn-primary:hover { background: var(--blue-dark); }
        .btn-secondary { background: #f2f5f8; color: #5d6979; }
        .btn-secondary:hover { background: #e8edf2; color: var(--navy); }
        .footer { display: flex; align-items: center; justify-content: center; gap: 18px; margin-top: 34px; color: #7c8797; font-size: 10px; text-align: center; }
        .footer::before, .footer::after { content: ""; height: 1px; max-width: 95px; flex: 1; background: var(--line); }

        @media (max-width: 1100px) {
            .exam-meta { grid-template-columns: repeat(2, minmax(0,1fr)); }
            .summary-grid-results { grid-template-columns: repeat(3, minmax(0,1fr)); }
        }
        @media (max-width: 850px) {
            .sidebar { width: 270px; transform: translateX(-100%); transition: transform .25s ease; }
            .sidebar.open { transform: translateX(0); }
            .main { width: 100%; margin-left: 0; }
            .topbar { padding: 0 22px; }
            .mobile-menu { display: block; }
            .content { padding: 25px 20px 35px; }
        }
        @media (max-width: 650px) {
            .topbar-title h1 { font-size: 18px; }
            .topbar-title p { font-size: 10px; }
            .topbar-user { display: none; }
            .topbar-logo { width: 42px; height: 42px; }
            .page-hero { padding: 23px 20px; }
            .page-hero h2 { font-size: 22px; }
            .section-header { padding: 17px; align-items: flex-start; flex-direction: column; }
            .section-body { padding: 17px; }
            .exam-meta { grid-template-columns: 1fr; padding: 17px; }
            .summary-grid-results { grid-template-columns: 1fr 1fr; padding: 0 17px 17px; }
            .grade-row { padding: 0 17px 17px; }
            .page-actions { padding: 17px; flex-direction: column; align-items: stretch; }
            .action-left, .action-right { width: 100%; }
            .action-left .btn, .action-right .btn { flex: 1; }
        }
        /* ============================================================
           SHARED SRMS NAVY BLUEPRINT — VIEW RESULTS
           Matches the refined DEO Dashboard / School Administrator shell.
           All result queries and result-display logic remain unchanged.
        ============================================================ */
        .sidebar {
            width: 272px;
            background: #102a43;
            border-right: 1px solid #173a55;
        }

        .sidebar-brand {
            min-height: 98px;
            padding: 16px 24px;
            border-bottom: 1px solid rgba(255,255,255,.08);
        }

        .sidebar-brand-text strong { color: #ffffff; }
        .sidebar-brand-text span { color: #9fb5c8; }

        .sidebar-nav { padding: 26px 14px; }
        .nav-label { color: #7892a8; }
        .nav-link { color: #d6e2ec; }
        .nav-link:hover { background: #174568; color: #ffffff; }
        .nav-link.active { background: #1769a5; color: #ffffff; }
        .nav-icon { color: inherit; }

        .sidebar-bottom {
            padding: 16px;
            border-top: 1px solid rgba(255,255,255,.08);
        }

        .sidebar-user {
            background: #f7fafc;
            border-color: #dbe5ee;
        }

        .sidebar-user strong { color: #4d5868; }
        .sidebar-user span { color: #98a2b1; }

        .main {
            width: calc(100% - 272px);
            margin-left: 272px;
        }

        .topbar {
            min-height: 98px;
            height: 98px;
            padding: 0 34px;
            background: #102a43;
            border-bottom: 2px solid #0876d1;
        }

        .topbar-title {
            position: absolute;
            left: 50%;
            transform: translateX(-50%);
            text-align: center;
        }

        .topbar-title h1 {
            color: #ffffff;
            font-size: 24px;
        }

        .topbar-title p {
            color: #a9bdcf;
            font-size: 11px;
        }

        .topbar-right { margin-left: auto; }
        .topbar-user strong { color: #ffffff; }
        .topbar-user span { color: #a9bdcf; }

        .content {
            max-width: 1500px;
            padding: 36px 34px 44px;
        }

        .page-hero {
            min-height: 150px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            border-radius: 18px;
            border-top: 3px solid #0876d1;
        }

        .page-hero h2 { font-size: 28px; }

        .section-card {
            border-radius: 14px;
        }

        .section-header {
            padding: 20px 25px;
        }

        .section-header h2 { font-size: 18px; }

        .meta-box {
            background: #f8fafc;
            border-radius: 10px;
        }

        .result-summary-card {
            border-radius: 11px;
            box-shadow: 0 4px 14px rgba(28,61,88,.035);
        }

        .results-table th {
            background: #f5f8fb;
        }

        .results-table td {
            padding-top: 13px;
            padding-bottom: 13px;
        }

        .results-table tbody tr:hover {
            background: #f8fbfe;
        }

        .badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 28px;
            padding: 0 11px;
            border-radius: 999px;
            font-size: 10px;
            font-weight: 800;
        }

        .badge-success {
            background: #eaf8f0;
            color: #17824b;
        }

        .page-actions {
            padding: 18px 25px;
        }

        .btn {
            min-height: 40px;
            border-radius: 9px;
        }

        @media (max-width: 850px) {
            .sidebar {
                width: 270px;
            }

            .main {
                width: 100%;
                margin-left: 0;
            }

            .topbar {
                padding: 0 22px;
            }

            .topbar-title {
                position: static;
                transform: none;
                text-align: left;
            }

            .content {
                padding: 25px 20px 35px;
            }
        }

        @media print {
            body { background: #fff; }
            .sidebar, .topbar, .page-actions, .footer, .mobile-menu { display: none !important; }
            .main { width: 100%; margin: 0; }
            .content { max-width: none; padding: 0; }
            .page-hero, .section-card { box-shadow: none; border: 1px solid #ddd; }
            .page-hero { border-top: 0; }
        }

        /* Final SRMS shared dashboard standards — visual-only refinements. */
        :root {
            --navy: #143754;
            --heading: #4d5868;
            --blue: #0876d1;
            --blue-dark: #075fa8;
            --blue-soft: #edf6ff;
        }
        .sidebar {
            width: 250px;
            background: #143754;
            border-right: 0;
        }
        .sidebar-brand {
            min-height: 80px;
            padding: 12px 18px;
            border-bottom: 0;
        }
        .sidebar-brand img {
            width: 52px;
            height: 52px;
        }
        .sidebar-brand-text strong { color: #ffffff; }
        .sidebar-brand-text span { color: #a9bdd0; }
        .sidebar-nav { padding: 22px 12px; }
        .nav-label { color: #7892a8; }
        .nav-link { color: #d6e2ec; }
        .nav-link:hover { background: #1b4a69; color: #ffffff; }
        .nav-link.active { background: #22618a; color: #ffffff; }
        .sidebar-bottom {
            padding: 16px;
            border-top: 0;
        }
        .sidebar-user {
            background: #f7fafc;
            border-color: #dbe5ee;
        }
        .sidebar-user strong { color: #4d5868; }
        .sidebar-user span { color: #98a2b1; }
        .main {
            width: calc(100% - 250px);
            margin-left: 250px;
        }
        .topbar {
            min-height: 80px;
            height: 80px;
            padding: 0 20px;
            background: #143754;
            border-bottom: 0;
        }
        .topbar-title {
            position: absolute;
            left: 50%;
            transform: translateX(-50%);
            text-align: center;
        }
        .topbar-title h1 {
            color: #ffffff;
            font-size: 21px;
        }
        .topbar-title p { color: #a9bdd0; }
        .topbar-user strong { color: #ffffff; }
        .topbar-user span { color: #a9bdd0; }
        .topbar-logo { display: none; }
        .content {
            max-width: 1500px;
            padding: 28px 20px 42px;
        }
        .page-hero {
            border-radius: 14px;
            border-top: 3px solid #0876d1;
        }
        .page-hero h2 { color: #143754; }
        .section-card { border-radius: 14px; }
        .section-header h2 { color: #143754; }
        .meta-box { border-radius: 10px; }
        .result-summary-card { border-radius: 11px; }
        .results-table th { background: #f5f8fb; }
        .results-table tbody tr:hover { background: #f8fbfe; }
        .student-name, .mark-value { color: #143754; }
        .grade-badge { border-radius: 8px; }
        .page-actions { padding: 18px 25px; }
        .btn { min-height: 40px; border-radius: 9px; }
        @media (max-width: 850px) {
            .sidebar {
                width: 250px;
                transform: translateX(-100%);
                transition: transform .25s ease;
            }
            .sidebar.open { transform: translateX(0); }
            .main { width: 100%; margin-left: 0; }
            .topbar {
                min-height: 80px;
                height: 80px;
                padding: 0 16px;
            }
            .topbar-title {
                position: static;
                transform: none;
                text-align: left;
            }
            .topbar-title h1 { font-size: 20px; }
            .content { padding: 22px 16px 32px; }
        }
        @media (max-width: 650px) {
            .topbar-title h1 { font-size: 17px; }
            .topbar-title p { font-size: 10px; }
            .content { padding: 18px 12px 28px; }
            .page-hero { padding: 22px 18px; }
            .page-hero h2 { font-size: 22px; }
            .section-header { padding: 17px; }
            .section-body { padding: 17px; }
            .exam-meta { grid-template-columns: 1fr; padding: 17px; }
            .summary-grid-results { grid-template-columns: repeat(2, minmax(0, 1fr)); padding: 0 17px 17px; }
            .grade-row { padding: 0 17px 17px; }
            .page-actions { padding: 17px; flex-direction: column; align-items: stretch; }
            .action-left, .action-right { width: 100%; }
            .action-left .btn, .action-right .btn { flex: 1; }
        }
        @media print {
            .sidebar, .topbar, .page-actions, .footer, .mobile-menu { display: none !important; }
            .main { width: 100%; margin: 0; }
            .content { max-width: none; padding: 0; }
        }

    </style>
</head>
<body>
<div class="app">
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <img src="../assets/images/srms-logo.png" alt="SRMS Logo">
            <div class="sidebar-brand-text">
                <strong>SRMS</strong>
                <span>District Education Officer Portal</span>
            </div>
        </div>

        <nav class="sidebar-nav">
            <div class="nav-label">Main Menu</div>
            <a href="dashboard.php" class="nav-link">
                <span class="nav-icon">⌂</span><span>Dashboard</span>
            </a>
            <a href="dashboard.php#published-results" class="nav-link active">
                <span class="nav-icon">▤</span><span>Results</span>
            </a>
            <a href="dashboard.php#statistics" class="nav-link">
                <span class="nav-icon">▥</span><span>Statistics</span>
            </a>
        </nav>

        <div class="sidebar-bottom">
            <div class="sidebar-user">
                <strong><?php echo e($full_name); ?></strong>
                <span><?php echo e($role_name); ?></span>
            </div>
            <a href="../auth/logout.php" class="logout-link">Logout</a>
        </div>
    </aside>

    <div class="main">
        <header class="topbar">
            <div class="topbar-title">
                <button type="button" class="mobile-menu" id="mobileMenu" aria-label="Open navigation">☰</button>
                <div>
                    <h1>Student Results Management System</h1>
                </div>
            </div>
            <div class="topbar-right">
                <div class="topbar-user">
                    <strong><?php echo e($full_name); ?></strong>
                    <span><?php echo e($role_name); ?></span>
                </div>
            </div>
        </header>

        <main class="content">
            <section class="page-hero">
                <span class="eyebrow">Published Examination</span>
                <h2><?php echo e($exam["period_name"]); ?> Results</h2>
                <p>
                    View the published student results for
                    <strong><?php echo e($exam["school_name"]); ?></strong>.
                    This examination is available because it belongs to your education department.
                </p>
            </section>

            <section class="section-card">
                <div class="section-header">
                    <div>
                        <h2>Examination Information</h2>
                        <p>Details of the published examination and its reporting period.</p>
                    </div>
                    <span class="badge badge-success">Published</span>
                </div>

                <div class="exam-meta">
                    <div class="meta-box">
                        <span>Academic Year</span>
                        <strong><?php echo e($exam["academic_year"]); ?></strong>
                    </div>
                    <div class="meta-box">
                        <span>Term</span>
                        <strong><?php echo e($exam["term_name"]); ?></strong>
                    </div>
                    <div class="meta-box">
                        <span>School</span>
                        <strong><?php echo e($exam["school_name"]); ?></strong>
                    </div>
                    <div class="meta-box">
                        <span>Class</span>
                        <strong><?php echo e($exam["class_name"]); ?></strong>
                    </div>
                    <div class="meta-box">
                        <span>Subject</span>
                        <strong><?php echo e($exam["subject_code"] . " - " . $exam["subject_name"]); ?></strong>
                    </div>
                    <div class="meta-box">
                        <span>Examination Type</span>
                        <strong><?php echo e($exam["examination_type"]); ?></strong>
                    </div>
                    <div class="meta-box">
                        <span>Maximum Marks</span>
                        <strong><?php echo e($exam["maximum_marks"]); ?></strong>
                    </div>
                    <div class="meta-box">
                        <span>Status</span>
                        <strong>Published</strong>
                    </div>
                </div>

                <div class="summary-grid-results">
                    <div class="result-summary-card">
                        <span>Candidates</span>
                        <strong><?php echo $candidates; ?></strong>
                    </div>
                    <div class="result-summary-card">
                        <span>Results Recorded</span>
                        <strong><?php echo $results_recorded; ?></strong>
                    </div>
                    <div class="result-summary-card">
                        <span>Average Mark</span>
                        <strong><?php echo $average_mark !== null ? number_format($average_mark, 2) : "-"; ?></strong>
                    </div>
                    <div class="result-summary-card">
                        <span>Highest Mark</span>
                        <strong><?php echo $highest_mark !== null ? number_format($highest_mark, 2) : "-"; ?></strong>
                    </div>
                    <div class="result-summary-card">
                        <span>Lowest Mark</span>
                        <strong><?php echo $lowest_mark !== null ? number_format($lowest_mark, 2) : "-"; ?></strong>
                    </div>
                </div>
            </section>

            <?php if (!empty($grade_distribution)): ?>
            <section class="section-card">
                <div class="section-header">
                    <div>
                        <h2>Grade Distribution</h2>
                        <p>Distribution of grades among recorded student results.</p>
                    </div>
                </div>
                <div class="section-body">
                    <div class="summary-grid-results" style="padding:0;">
                        <?php foreach ($grade_distribution as $grade => $total): ?>
                            <div class="result-summary-card">
                                <span>Grade <?php echo e($grade); ?></span>
                                <strong><?php echo (int)$total; ?></strong>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </section>
            <?php endif; ?>

            <section class="section-card">
                <div class="section-header">
                    <div>
                        <h2>Student Results</h2>
                        <p>Published results for students registered for this examination.</p>
                    </div>
                    <span style="color:var(--muted);font-size:11px;"><?php echo $candidates; ?> candidate(s)</span>
                </div>

                <?php if (!empty($results)): ?>
                    <div class="table-wrap">
                        <table class="results-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Examination No.</th>
                                    <th>Student</th>
                                    <th>Marks</th>
                                    <th>Grade</th>
                                    <th>Remarks</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($results as $index => $result): ?>
                                <tr>
                                    <td><?php echo $index + 1; ?></td>
                                    <td><strong><?php echo e($result["examination_number"]); ?></strong></td>
                                    <td>
                                        <div class="student-name"><?php echo e($result["student_name"]); ?></div>
                                        <div class="student-admission">Admission: <?php echo e($result["admission_number"]); ?></div>
                                    </td>
                                    <td><span class="mark-value"><?php echo $result["marks"] !== null ? e($result["marks"]) : "-"; ?></span></td>
                                    <td>
                                        <?php if (!empty($result["grade"])): ?>
                                            <span class="grade-badge"><?php echo e($result["grade"]); ?></span>
                                        <?php else: ?>
                                            <span style="color:var(--muted);">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="remarks"><?php echo !empty($result["remarks"]) ? e($result["remarks"]) : "-"; ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty-state">
                        <h3>No Results Available</h3>
                        <p>No student results are recorded for this published examination.</p>
                    </div>
                <?php endif; ?>

                <div class="page-actions">
                    <div class="action-left">
                        <a href="dashboard.php" class="btn btn-secondary">← Back to Dashboard</a>
                    </div>
                    <div class="action-right">
                        <button type="button" class="btn btn-primary" onclick="window.print()">Print Results</button>
                    </div>
                </div>
            </section>

            <footer class="footer">
                <span>&copy; <?php echo date("Y"); ?> Student Results Management System</span>
            </footer>
        </main>
    </div>
</div>

<script>
const mobileMenu = document.getElementById("mobileMenu");
const sidebar = document.getElementById("sidebar");
if (mobileMenu && sidebar) {
    mobileMenu.addEventListener("click", function () {
        sidebar.classList.toggle("open");
    });
}
document.querySelectorAll(".nav-link").forEach(function (link) {
    link.addEventListener("click", function () {
        if (window.innerWidth <= 850 && sidebar) {
            sidebar.classList.remove("open");
        }
    });
});
</script>
</body>
</html>
