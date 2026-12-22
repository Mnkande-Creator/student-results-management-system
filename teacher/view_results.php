<?php

require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role_code"] ?? "") !== "TEACHER") {
    http_response_code(403);
    die("Access denied.");
}

$user_id = (int)($_SESSION["user_id"] ?? 0);
$first_name = $_SESSION["first_name"] ?? "";
$last_name = $_SESSION["last_name"] ?? "";
$full_name = trim($first_name . " " . $last_name);
$role_name = $_SESSION["role_name"] ?? "Teacher";

$examination_id = filter_input(
    INPUT_GET,
    "examination_id",
    FILTER_VALIDATE_INT
);

if (!$examination_id) {
    http_response_code(400);
    die("Invalid examination ID.");
}

/*
|--------------------------------------------------------------------------
| Load the examination only when it belongs to this teacher.
| Teachers may view examinations in the result workflow after entry:
| SUBMITTED, APPROVED or PUBLISHED.
|--------------------------------------------------------------------------
*/
$examStmt = $pdo->prepare("
    SELECT
        e.examination_id,
        e.status,
        e.examination_type,
        ep.period_name,
        ep.period_code,
        c.class_id,
        c.class_name,
        s.subject_id,
        s.subject_code,
        s.subject_name,
        gs.maximum_marks
    FROM examinations e
    JOIN examination_periods ep
        ON e.examination_period_id = ep.examination_period_id
    JOIN class_subjects cs
        ON e.class_subject_id = cs.class_subject_id
    JOIN classes c
        ON cs.class_id = c.class_id
    JOIN subjects s
        ON cs.subject_id = s.subject_id
    JOIN grading_scales gs
        ON e.grading_scale_id = gs.grading_scale_id
    JOIN teacher_assignments ta
        ON ta.class_id = cs.class_id
       AND ta.subject_id = cs.subject_id
    WHERE e.examination_id = ?
      AND ta.teacher_user_id = ?
      AND ta.assignment_status = 'ACTIVE'
      AND e.status IN ('SUBMITTED', 'APPROVED', 'PUBLISHED')
");

$examStmt->execute([
    $examination_id,
    $user_id
]);

$exam = $examStmt->fetch(PDO::FETCH_ASSOC);

if (!$exam) {
    http_response_code(403);
    die("You are not authorized to view this examination, or its results are not yet available.");
}

/*
|--------------------------------------------------------------------------
| Load candidates and recorded results.
|--------------------------------------------------------------------------
*/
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
$recorded = array_values(array_filter($results, static function ($row) {
    return $row["marks"] !== null && $row["marks"] !== "";
}));

$marks = array_map(static function ($row) {
    return (float)$row["marks"];
}, $recorded);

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

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

function status_label(string $status): string
{
    return ucwords(strtolower(str_replace("_", " ", $status)));
}

function status_class(string $status): string
{
    switch ($status) {
        case "PUBLISHED":
            return "status-published";
        case "APPROVED":
            return "status-approved";
        case "SUBMITTED":
            return "status-submitted";
        default:
            return "status-default";
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($exam["period_name"]); ?> - View Results</title>

    <style>
        :root {
            --navy: #143754;
            --navy-2: #102f49;
            --blue: #0876d1;
            --blue-dark: #0667b7;
            --blue-soft: #edf6ff;
            --page: #f4f7fb;
            --white: #ffffff;
            --text: #263d56;
            --body: #687b8f;
            --muted: #8a9aab;
            --border: #dfe7ef;
            --green: #16834a;
            --green-soft: #eaf8ef;
            --orange: #a86d00;
            --orange-soft: #fff7df;
            --purple: #6941c6;
            --purple-soft: #f3efff;
            --shadow: 0 7px 22px rgba(30,65,95,.06);
        }

        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: var(--page);
            color: var(--body);
        }

        a { color: inherit; }
        button, a { -webkit-tap-highlight-color: transparent; }

        .app { min-height: 100vh; }

        .sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            width: 250px;
            background: var(--navy);
            color: #fff;
            z-index: 1000;
            display: flex;
            flex-direction: column;
        }

        .sidebar-brand {
            min-height: 80px;
            padding: 14px 20px;
            display: flex;
            align-items: center;
            gap: 13px;
            border-bottom: 1px solid rgba(255,255,255,.09);
        }

        .sidebar-brand img {
            width: 55px;
            height: 55px;
            object-fit: contain;
        }

        .sidebar-brand-text strong {
            display: block;
            color: #fff;
            font-size: 17px;
            font-weight: 700;
        }

        .sidebar-brand-text span {
            display: block;
            margin-top: 3px;
            color: #91a5b9;
            font-size: 11px;
        }

        .sidebar-nav { padding: 22px 15px; }
        .nav-label {
            color: #7e96ab;
            padding: 0 13px 12px;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1.2px;
        }

        .nav-link {
            min-height: 45px;
            margin-bottom: 6px;
            padding: 0 13px;
            display: flex;
            align-items: center;
            gap: 12px;
            text-decoration: none;
            color: #d6e0e9;
            border-radius: 9px;
            font-size: 13px;
            font-weight: 600;
            transition: .2s ease;
        }

        .nav-link:hover { background: #153b5d; color: #fff; }
        .nav-link.active { background: #125b91; color: #fff; }
        .nav-icon { width: 18px; text-align: center; font-size: 15px; }

        .sidebar-bottom {
            margin-top: auto;
            padding: 15px 15px 18px;
        }

        .sidebar-user {
            background: #f7f9fc;
            border-radius: 9px;
            padding: 12px 13px;
            margin-bottom: 10px;
        }

        .sidebar-user strong {
            display: block;
            color: #34495e;
            font-size: 12px;
        }

        .sidebar-user span {
            display: block;
            margin-top: 4px;
            color: #9aaabd;
            font-size: 10px;
        }

        .logout-link {
            min-height: 40px;
            display: flex;
            align-items: center;
            justify-content: center;
            text-decoration: none;
            border-radius: 8px;
            background: #fff5f5;
            color: #b42318;
            font-size: 12px;
            font-weight: 700;
        }

        .main {
            width: calc(100% - 250px);
            margin-left: 250px;
            min-height: 100vh;
        }

        .topbar {
            height: 80px;
            position: relative;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0 20px;
            background: var(--navy);
            border-bottom: 2px solid var(--blue);
        }

        .topbar-title h1 {
            margin: 0;
            color: #fff;
            font-size: 23px;
            font-weight: 700;
            text-align: center;
        }

        .topbar-title p { display: none; }

        .topbar-right {
            position: absolute;
            right: 20px;
            top: 0;
            height: 96px;
            display: flex;
            align-items: center;
        }

        .topbar-user { text-align: right; }
        .topbar-user strong {
            display: block;
            color: #fff;
            font-size: 12px;
        }
        .topbar-user span {
            display: block;
            margin-top: 4px;
            color: #9bb0c2;
            font-size: 10px;
        }

        .content {
            padding: 26px 20px 40px;
            max-width: 1500px;
            margin: 0 auto;
        }

        .page-hero,
        .section-card {
            background: var(--white);
            border: 1px solid var(--border);
            box-shadow: var(--shadow);
            border-radius: 12px;
        }

        .page-hero {
            padding: 25px 27px;
            margin-bottom: 20px;
        }

        .eyebrow {
            display: inline-flex;
            padding: 7px 11px;
            border-radius: 999px;
            background: var(--blue-soft);
            color: var(--blue);
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .4px;
        }

        .page-hero h2 {
            margin: 12px 0 7px;
            color: var(--text);
            font-size: 25px;
        }

        .page-hero p {
            margin: 0;
            color: var(--body);
            font-size: 13px;
            line-height: 1.65;
        }

        .section-card { margin-bottom: 20px; overflow: hidden; }

        .section-header {
            padding: 21px 24px;
            border-bottom: 1px solid #edf1f5;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
        }

        .section-header h2 {
            margin: 0;
            color: var(--text);
            font-size: 18px;
        }

        .section-header p {
            margin: 6px 0 0;
            color: var(--muted);
            font-size: 11px;
        }

        .section-body { padding: 24px; }

        .status-badge {
            display: inline-flex;
            align-items: center;
            padding: 7px 11px;
            border-radius: 999px;
            font-size: 10px;
            font-weight: 700;
        }
        .status-published { background: var(--green-soft); color: var(--green); }
        .status-approved { background: var(--purple-soft); color: var(--purple); }
        .status-submitted { background: var(--orange-soft); color: var(--orange); }
        .status-default { background: #f1f4f7; color: #657487; }

        .exam-meta {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
        }

        .meta-box {
            padding: 15px 16px;
            background: #fbfdff;
            border: 1px solid #e4ebf2;
            border-radius: 9px;
        }

        .meta-box span {
            display: block;
            color: var(--muted);
            font-size: 10px;
            margin-bottom: 7px;
            text-transform: uppercase;
            letter-spacing: .4px;
        }

        .meta-box strong {
            display: block;
            color: var(--text);
            font-size: 13px;
            line-height: 1.4;
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 12px;
            margin-top: 16px;
        }

        .summary-card {
            padding: 16px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #fff;
        }

        .summary-card span {
            display: block;
            color: var(--muted);
            font-size: 10px;
            margin-bottom: 7px;
        }

        .summary-card strong {
            color: var(--text);
            font-size: 20px;
        }

        .grade-title {
            margin: 22px 0 12px;
            color: var(--text);
            font-size: 14px;
        }

        .grade-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(100px, 1fr));
            gap: 10px;
        }

        .grade-item {
            padding: 12px;
            background: #fbfdff;
            border: 1px solid #e4ebf2;
            border-radius: 8px;
        }

        .grade-item strong {
            display: block;
            color: var(--blue);
            font-size: 15px;
        }

        .grade-item span {
            display: block;
            margin-top: 4px;
            color: var(--muted);
            font-size: 10px;
        }

        .table-wrap { overflow-x: auto; }
        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 720px;
        }

        th {
            background: #f7f9fc;
            color: #647487;
            font-size: 10px;
            text-align: left;
            text-transform: uppercase;
            letter-spacing: .4px;
            padding: 13px 15px;
            border-bottom: 1px solid var(--border);
        }

        td {
            padding: 14px 15px;
            border-bottom: 1px solid #edf1f5;
            color: #44566a;
            font-size: 12px;
            vertical-align: middle;
        }

        tbody tr:hover { background: #fbfdff; }
        tbody tr:last-child td { border-bottom: 0; }

        .student-name {
            color: var(--text);
            font-weight: 700;
        }

        .student-admission {
            margin-top: 4px;
            color: var(--muted);
            font-size: 10px;
        }

        .mark-value { font-weight: 700; color: var(--text); }
        .grade-badge {
            display: inline-flex;
            min-width: 30px;
            justify-content: center;
            padding: 5px 8px;
            border-radius: 6px;
            background: var(--blue-soft);
            color: var(--blue);
            font-weight: 700;
            font-size: 10px;
        }

        .remarks { color: #687b8f; }

        .empty-state {
            padding: 35px 20px;
            text-align: center;
        }
        .empty-state h3 {
            margin: 0 0 7px;
            color: var(--text);
            font-size: 16px;
        }
        .empty-state p {
            margin: 0;
            color: var(--muted);
            font-size: 12px;
        }

        .page-actions {
            margin-top: 20px;
            padding-top: 18px;
            border-top: 1px solid #edf1f5;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 38px;
            padding: 0 15px;
            border-radius: 7px;
            text-decoration: none;
            border: 1px solid transparent;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
        }

        .btn-primary { background: var(--blue); color: #fff; }
        .btn-primary:hover { background: var(--blue-dark); }
        .btn-secondary { background: #f1f4f7; color: #506276; border-color: #e1e7ed; }
        .btn-secondary:hover { background: #e8edf2; }

        .print-title { display: none; }

        .footer {
            text-align: center;
            color: #9aa9b8;
            font-size: 10px;
            padding: 6px 0 10px;
        }

        .mobile-menu { display: none; }

        @media (max-width: 1100px) {
            .exam-meta { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .summary-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }

        @media (max-width: 900px) {
            .sidebar {
                width: 235px;
                transform: translateX(-100%);
                transition: transform .25s ease;
            }
            .sidebar.open { transform: translateX(0); }
            .main { width: 100%; margin-left: 0; }
            .topbar {
                height: 78px;
                justify-content: flex-start;
                padding: 0 18px;
            }
            .mobile-menu {
                display: inline-flex;
                width: 36px;
                height: 36px;
                margin-right: 11px;
                border: 1px solid #dfe7ef;
                border-radius: 7px;
                background: #fff;
                color: var(--text);
                align-items: center;
                justify-content: center;
                cursor: pointer;
                font-size: 17px;
            }
            .topbar-title { display: flex; align-items: center; }
            .topbar-title h1 { font-size: 19px; text-align: left; }
            .topbar-right { right: 18px; height: 78px; }
            .content { padding: 22px 18px 30px; }
        }

        @media (max-width: 650px) {
            .topbar-user { display: none; }
            .topbar-title h1 { font-size: 16px; }
            .page-hero { padding: 21px 20px; }
            .page-hero h2 { font-size: 21px; }
            .exam-meta { grid-template-columns: 1fr; }
            .summary-grid { grid-template-columns: 1fr 1fr; }
            .section-header { padding: 17px; align-items: flex-start; flex-direction: column; }
            .section-body { padding: 17px; }
            .page-actions { align-items: stretch; flex-direction: column; }
            .page-actions .btn { width: 100%; }
        }

        @media print {
            .sidebar,
            .topbar-right,
            .page-actions,
            .footer { display: none !important; }
            .main { width: 100%; margin-left: 0; }
            .topbar { height: auto; padding: 18px; border-bottom: 1px solid #999; }
            .topbar-title h1 { color: #111; }
            .print-title { display: block; color: #111; font-size: 18px; font-weight: 700; margin-bottom: 10px; }
            .content { padding: 20px; }
            .page-hero,
            .section-card,
            .summary-card { box-shadow: none; break-inside: avoid; }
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
                <span>Teacher Portal</span>
            </div>
        </div>

        <nav class="sidebar-nav">
            <div class="nav-label">Main Menu</div>

            <a href="dashboard.php" class="nav-link">
                <span class="nav-icon">⌂</span>
                <span>Dashboard</span>
            </a>

            <a href="dashboard.php#assigned-classes" class="nav-link">
                <span class="nav-icon">▦</span>
                <span>Assigned Classes</span>
            </a>

            <a href="dashboard.php#enter-results" class="nav-link">
                <span class="nav-icon">✎</span>
                <span>Enter Results</span>
            </a>

            <a href="dashboard.php#view-results" class="nav-link active">
                <span class="nav-icon">▤</span>
                <span>View Results</span>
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
                <div class="print-title">Student Results Management System</div>
                <span class="eyebrow">Teacher Workspace</span>
                <h2><?php echo e($exam["period_name"]); ?> Results</h2>
                <p>
                    View the examination results for your assigned
                    <strong><?php echo e($exam["class_name"]); ?></strong> class and
                    <strong><?php echo e($exam["subject_name"]); ?></strong> subject.
                </p>
            </section>

            <section class="section-card">
                <div class="section-header">
                    <div>
                        <h2>Examination Information</h2>
                        <p>Details of the examination and current result status.</p>
                    </div>
                    <span class="status-badge <?php echo e(status_class($exam["status"])); ?>">
                        <?php echo e(status_label($exam["status"])); ?>
                    </span>
                </div>

                <div class="section-body">
                    <div class="exam-meta">
                        <div class="meta-box">
                            <span>Class</span>
                            <strong><?php echo e($exam["class_name"]); ?></strong>
                        </div>

                        <div class="meta-box">
                            <span>Subject</span>
                            <strong><?php echo e($exam["subject_code"] . " - " . $exam["subject_name"]); ?></strong>
                        </div>

                        <div class="meta-box">
                            <span>Maximum Marks</span>
                            <strong><?php echo e($exam["maximum_marks"]); ?></strong>
                        </div>

                        <div class="meta-box">
                            <span>Examination Type</span>
                            <strong><?php echo e($exam["examination_type"] ?? "-"); ?></strong>
                        </div>
                    </div>

                    <div class="summary-grid">
                        <div class="summary-card">
                            <span>Candidates</span>
                            <strong><?php echo $candidates; ?></strong>
                        </div>
                        <div class="summary-card">
                            <span>Results Recorded</span>
                            <strong><?php echo $results_recorded; ?></strong>
                        </div>
                        <div class="summary-card">
                            <span>Average Mark</span>
                            <strong><?php echo $average_mark !== null ? number_format($average_mark, 2) : "-"; ?></strong>
                        </div>
                        <div class="summary-card">
                            <span>Highest Mark</span>
                            <strong><?php echo $highest_mark !== null ? number_format($highest_mark, 2) : "-"; ?></strong>
                        </div>
                        <div class="summary-card">
                            <span>Lowest Mark</span>
                            <strong><?php echo $lowest_mark !== null ? number_format($lowest_mark, 2) : "-"; ?></strong>
                        </div>
                    </div>

                    <?php if (!empty($grade_distribution)): ?>
                        <h3 class="grade-title">Grade Distribution</h3>
                        <div class="grade-grid">
                            <?php foreach ($grade_distribution as $grade => $total): ?>
                                <div class="grade-item">
                                    <strong><?php echo e($grade); ?></strong>
                                    <span><?php echo (int)$total; ?> student(s)</span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </section>

            <section class="section-card">
                <div class="section-header">
                    <div>
                        <h2>Student Results</h2>
                        <p>Results recorded for students registered for this examination.</p>
                    </div>
                    <span style="color:var(--muted);font-size:11px;"><?php echo $candidates; ?> candidate(s)</span>
                </div>

                <?php if (!empty($results)): ?>
                    <div class="table-wrap">
                        <table>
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
                                    <td>
                                        <span class="mark-value">
                                            <?php echo $result["marks"] !== null ? e(number_format((float)$result["marks"], 2)) : "-"; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if (!empty($result["grade"])): ?>
                                            <span class="grade-badge"><?php echo e($result["grade"]); ?></span>
                                        <?php else: ?>
                                            <span style="color:var(--muted);">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="remarks">
                                        <?php echo !empty($result["remarks"]) ? e($result["remarks"]) : "-"; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty-state">
                        <h3>No Results Available</h3>
                        <p>No student results are recorded for this examination.</p>
                    </div>
                <?php endif; ?>

                <div class="page-actions">
                    <a href="dashboard.php" class="btn btn-secondary">← Back to Dashboard</a>
                    <button type="button" class="btn btn-primary" onclick="window.print()">Print Results</button>
                </div>
            </section>

            <footer class="footer">
                &copy; <?php echo date("Y"); ?> Student Results Management System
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
</script>

</body>
</html>
