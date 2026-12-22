<?php
require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role_code"] ?? "") !== "ACADEMIC_OFFICER") {
    http_response_code(403);
    die("Access denied.");
}

$school_id = (int)($_SESSION["school_id"] ?? 0);
$first_name = $_SESSION["first_name"] ?? "";
$middle_name = $_SESSION["middle_name"] ?? "";
$last_name = $_SESSION["last_name"] ?? "";
$role_name = $_SESSION["role_name"] ?? "Academic Officer";

$full_name = trim($first_name . " " . ($middle_name !== "" ? $middle_name . " " : "") . $last_name);
if ($full_name === "") {
    $full_name = $_SESSION["username"] ?? "Academic Officer";
}

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

$schoolStmt = $pdo->prepare("SELECT school_id, school_name FROM schools WHERE school_id = ? LIMIT 1");
$schoolStmt->execute([$school_id]);
$school = $schoolStmt->fetch(PDO::FETCH_ASSOC);

if (!$school) {
    http_response_code(403);
    die("Academic Officer school scope could not be verified.");
}

$school_name = $school["school_name"];

$selected_examination_id = filter_input(INPUT_GET, "examination_id", FILTER_VALIDATE_INT);
$selected_examination_id = $selected_examination_id ?: 0;

$examListStmt = $pdo->prepare("
    SELECT
        e.examination_id,
        e.examination_type,
        ep.period_name,
        ep.period_code,
        c.class_name,
        c.level_number,
        c.stream,
        s.subject_code,
        s.subject_name
    FROM examinations e
    JOIN examination_periods ep ON e.examination_period_id = ep.examination_period_id
    JOIN class_subjects cs ON e.class_subject_id = cs.class_subject_id
    JOIN classes c ON cs.class_id = c.class_id
    JOIN subjects s ON cs.subject_id = s.subject_id
    WHERE e.status = 'PUBLISHED'
      AND c.school_id = ?
    ORDER BY e.examination_id DESC
");
$examListStmt->execute([$school_id]);
$published_examinations = $examListStmt->fetchAll(PDO::FETCH_ASSOC);

$exam = null;
$results = [];
$summary = ["candidates" => 0, "results" => 0, "average" => null, "highest" => null, "lowest" => null];
$grade_distribution = [];

if ($selected_examination_id > 0) {
    $examStmt = $pdo->prepare("
        SELECT
            e.examination_id,
            e.examination_type,
            e.status,
            ep.period_name,
            ep.period_code,
            c.class_id,
            c.class_name,
            c.level_number,
            c.stream,
            s.subject_id,
            s.subject_code,
            s.subject_name,
            gs.maximum_marks
        FROM examinations e
        JOIN examination_periods ep ON e.examination_period_id = ep.examination_period_id
        JOIN class_subjects cs ON e.class_subject_id = cs.class_subject_id
        JOIN classes c ON cs.class_id = c.class_id
        JOIN subjects s ON cs.subject_id = s.subject_id
        LEFT JOIN grading_scales gs ON e.grading_scale_id = gs.grading_scale_id
        WHERE e.examination_id = ?
          AND e.status = 'PUBLISHED'
          AND c.school_id = ?
        LIMIT 1
    ");
    $examStmt->execute([$selected_examination_id, $school_id]);
    $exam = $examStmt->fetch(PDO::FETCH_ASSOC);

    if (!$exam) {
        $selected_examination_id = 0;
    }
}

if ($exam) {
    $resultStmt = $pdo->prepare("
        SELECT
            ec.examination_number,
            st.admission_number,
            CONCAT(st.first_name, ' ', COALESCE(CONCAT(st.middle_name, ' '), ''), st.last_name) AS student_name,
            r.marks,
            r.grade,
            r.remarks
        FROM examination_candidates ec
        JOIN students st ON ec.student_id = st.student_id
        LEFT JOIN results r
            ON r.examination_id = ec.examination_id
           AND r.student_id = ec.student_id
        WHERE ec.examination_id = ?
        ORDER BY st.first_name, st.last_name, ec.examination_number
    ");
    $resultStmt->execute([$selected_examination_id]);
    $results = $resultStmt->fetchAll(PDO::FETCH_ASSOC);

    $summaryStmt = $pdo->prepare("
        SELECT
            COUNT(DISTINCT ec.candidate_id) AS candidates,
            COUNT(r.result_id) AS results,
            AVG(r.marks) AS average_mark,
            MAX(r.marks) AS highest_mark,
            MIN(r.marks) AS lowest_mark
        FROM examination_candidates ec
        LEFT JOIN results r
            ON r.examination_id = ec.examination_id
           AND r.student_id = ec.student_id
        WHERE ec.examination_id = ?
    ");
    $summaryStmt->execute([$selected_examination_id]);
    $summaryRow = $summaryStmt->fetch(PDO::FETCH_ASSOC);

    $summary = [
        "candidates" => (int)($summaryRow["candidates"] ?? 0),
        "results" => (int)($summaryRow["results"] ?? 0),
        "average" => $summaryRow["average_mark"],
        "highest" => $summaryRow["highest_mark"],
        "lowest" => $summaryRow["lowest_mark"]
    ];

    $gradeStmt = $pdo->prepare("
        SELECT COALESCE(r.grade, 'Not Graded') AS grade, COUNT(*) AS total
        FROM examination_candidates ec
        LEFT JOIN results r
            ON r.examination_id = ec.examination_id
           AND r.student_id = ec.student_id
        WHERE ec.examination_id = ?
        GROUP BY COALESCE(r.grade, 'Not Graded')
        ORDER BY CASE MAX(CASE COALESCE(r.grade, 'Not Graded')
            WHEN 'A' THEN 1 WHEN 'B' THEN 2 WHEN 'C' THEN 3 WHEN 'D' THEN 4
            WHEN 'E' THEN 5 WHEN 'F' THEN 6 ELSE 7 END)
            WHEN 1 THEN 1 WHEN 2 THEN 2 WHEN 3 THEN 3 WHEN 4 THEN 4
            WHEN 5 THEN 5 WHEN 6 THEN 6 ELSE 7 END
    ");
    $gradeStmt->execute([$selected_examination_id]);
    $grade_distribution = $gradeStmt->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Published Results | Student Results Management System</title>

    <style>
        :root {
            --blue:#0876d1; --blue-dark:#0667b7; --blue-soft:#edf6ff;
            --green:#17824b; --green-soft:#eaf8f0; --navy:#143754;
            --heading:#4d5868; --text:#687385; --muted:#98a2b1;
            --white:#fff; --page:#f7f9fc; --border:#e1e7ee;
            --shadow:0 8px 25px rgba(28,61,88,.07);
        }
        *{box-sizing:border-box;margin:0;padding:0}
        html{scroll-behavior:smooth}
        body{min-height:100vh;font-family:"Poppins","Segoe UI",Arial,Helvetica,sans-serif;background:var(--page);color:var(--text)}
        a{text-decoration:none;color:inherit}
        .app{min-height:100vh;display:flex}
        .sidebar{width:250px;min-height:100vh;position:fixed;left:0;top:0;bottom:0;display:flex;flex-direction:column;background:#143754;border-right:1px solid #143754;z-index:30}
        .sidebar-brand{min-height:80px;display:flex;align-items:center;gap:13px;padding:12px 18px;border-bottom:1px solid rgba(255,255,255,.12)}
        .sidebar-brand img{width:62px;height:62px;object-fit:contain;flex-shrink:0}
        .sidebar-brand-text{display:flex;flex-direction:column;gap:2px}
        .sidebar-brand-text strong{color:#fff;font-size:18px;line-height:1.1}
        .sidebar-brand-text span{max-width:130px;color:#b8c9da;font-size:11px;line-height:1.35}
        .sidebar-nav{padding:28px 16px}
        .nav-label{padding:0 14px;margin-bottom:10px;color:#91a8bd;font-size:11px;font-weight:700;letter-spacing:1.1px;text-transform:uppercase}
        .nav-link{min-height:48px;display:flex;align-items:center;gap:14px;padding:0 18px;margin-bottom:5px;border-radius:10px;color:rgba(255,255,255,.82);font-size:14px;font-weight:600;transition:.2s}
        .nav-link:hover{background:#17466b;color:#fff}
        .nav-link.active{background:#1769a5;color:#fff}
        .nav-icon{width:20px;display:inline-flex;justify-content:center;font-size:18px}
        .sidebar-bottom{margin-top:auto;padding:16px}
        .sidebar-user{padding:15px;margin-bottom:10px;background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.12);border-radius:10px}
        .sidebar-user strong{display:block;color:#fff;font-size:13px}
        .sidebar-user span{display:block;margin-top:5px;color:#b8c9da;font-size:11px}
        .logout-link{min-height:46px;display:flex;align-items:center;justify-content:center;border-radius:9px;background:#fff4f4;color:#c52b2b;font-size:13px;font-weight:600}
        .logout-link:hover{background:#ffe8e8}
        .main{width:calc(100% - 250px);margin-left:250px;min-height:100vh}
        .topbar{min-height:80px;display:flex;align-items:center;justify-content:center;padding:0 20px;background:#143754;border-bottom:2px solid #0876d1;position:sticky;top:0;z-index:20}
        .topbar-title{display:flex;align-items:center;justify-content:center;gap:15px;text-align:center}
        .topbar-title h1{color:#fff;font-size:24px;line-height:1.25;font-weight:700}
        .topbar-title p{margin-top:4px;color:#b8c9da;font-size:12px}
        .topbar-right{position:absolute;right:20px;top:50%;transform:translateY(-50%);display:flex;align-items:center;gap:17px}
        .topbar-user{display:flex;flex-direction:column;align-items:flex-end}
        .topbar-user strong{color:#fff;font-size:13px}.topbar-user span{margin-top:3px;color:#b8c9da;font-size:11px}
        .topbar-logo{display:none}
        .mobile-menu{display:none;width:38px;height:38px;border:1px solid rgba(255,255,255,.25);border-radius:8px;background:transparent;color:#fff;cursor:pointer}
        .content{padding:39px 38px 45px}
        .page-hero{padding:32px 35px;margin-bottom:25px;background:linear-gradient(135deg,#eef6fd,#fff);border:1px solid #dce5ee;border-radius:19px;box-shadow:var(--shadow)}
        .page-hero .eyebrow{display:inline-block;padding:7px 13px;margin-bottom:13px;border-radius:20px;background:var(--blue-soft);color:var(--blue);font-size:10px;font-weight:700;letter-spacing:.5px;text-transform:uppercase}
        .page-hero h2{color:var(--navy);font-size:29px;line-height:1.3}.page-hero p{max-width:850px;margin-top:9px;color:#68778a;font-size:13px;line-height:1.7}
        .section-card{background:#fff;border:1px solid var(--border);border-radius:15px;box-shadow:0 5px 17px rgba(28,61,88,.04);padding:25px;margin-bottom:25px}
        .section-heading{display:flex;align-items:center;justify-content:space-between;gap:15px;margin-bottom:20px}.section-heading h2{color:var(--navy);font-size:20px}.section-heading p{margin-top:4px;color:var(--muted);font-size:12px}
        .selector-form{display:grid;grid-template-columns:1fr auto;gap:15px;align-items:end}.selector-form label{display:block;margin-bottom:7px;color:#59677a;font-size:12px;font-weight:700}.selector-form select{width:100%;min-height:46px;padding:0 13px;border:1px solid #d6dfe8;border-radius:8px;background:#fff;color:#4d5868;font-size:13px}
        .btn{min-height:44px;display:inline-flex;align-items:center;justify-content:center;padding:0 17px;border:0;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer}.btn-primary{background:var(--blue);color:#fff}.btn-primary:hover{background:var(--blue-dark)}.btn-secondary{background:#f1f4f8;color:#59677a}.btn-danger{background:#fff0f0;color:#c52b2b}
        .exam-meta{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin-bottom:22px}.meta-box{padding:15px 17px;background:#f8fafc;border:1px solid #e5ebf1;border-radius:9px}.meta-box span{display:block;color:var(--muted);font-size:10px;font-weight:700;text-transform:uppercase}.meta-box strong{display:block;margin-top:5px;color:var(--heading);font-size:13px}
        .status-badge{display:inline-flex;padding:7px 11px;border-radius:20px;background:var(--green-soft);color:var(--green);font-size:11px;font-weight:700}
        .summary-grid{display:grid;grid-template-columns:repeat(5,1fr);gap:14px;margin-bottom:24px}.summary-card{padding:18px;background:#fff;border:1px solid var(--border);border-radius:11px}.summary-card span{display:block;color:var(--muted);font-size:9px;font-weight:700;letter-spacing:.6px;text-transform:uppercase}.summary-card strong{display:block;margin-top:6px;color:var(--navy);font-size:23px}
        .grade-title{color:var(--heading);font-size:15px}.grade-grid{display:flex;flex-wrap:wrap;gap:10px;margin-top:14px}.grade-item{min-width:100px;padding:12px 14px;text-align:center;background:#f8fafc;border:1px solid var(--border);border-radius:8px}.grade-item strong{display:block;color:var(--navy);font-size:17px}.grade-item span{display:block;margin-top:3px;color:var(--muted);font-size:10px}
        .table-container{overflow-x:auto}.table-container table{width:100%;border-collapse:collapse}.table-container th{padding:13px 12px;background:#f6f9fc;color:#687385;border-bottom:1px solid var(--border);font-size:10px;font-weight:700;letter-spacing:.4px;text-align:left;text-transform:uppercase}.table-container td{padding:14px 12px;border-bottom:1px solid #edf1f5;color:#687385;font-size:12px}.table-container tr:last-child td{border-bottom:0}.table-container tr:hover td{background:#fbfdff}.grade-badge{display:inline-flex;min-width:34px;justify-content:center;padding:5px 8px;border-radius:6px;background:var(--blue-soft);color:var(--blue);font-weight:700;font-size:11px}
        .empty-state{padding:48px 20px;text-align:center;background:#fbfcfe;border:1px dashed #dbe4ec;border-radius:10px}.empty-state h3{color:var(--heading);font-size:16px}.empty-state p{max-width:600px;margin:8px auto 0;color:var(--muted);font-size:12px;line-height:1.6}.footer{padding:0 38px 28px;color:#98a2b1;text-align:center;font-size:12px}
        @media(max-width:1050px){.summary-grid{grid-template-columns:repeat(3,1fr)}}
        @media(max-width:850px){.sidebar{transform:translateX(-100%);transition:.25s}.sidebar.open{transform:translateX(0)}.main{width:100%;margin-left:0}.mobile-menu{display:block}.topbar{min-height:80px;padding:0 20px}.topbar-user{display:none}.content{padding:25px 20px}.selector-form,.exam-meta{grid-template-columns:1fr}.summary-grid{grid-template-columns:repeat(2,1fr)}}
        @media(max-width:520px){.summary-grid{grid-template-columns:1fr}.page-hero{padding:25px}.page-hero h2{font-size:23px}}

        .print-button {
            min-height: 38px;
            padding: 0 14px;
            font-size: 11px;
        }

        @media print {
            @page {
                size: A4 landscape;
                margin: 12mm;
            }

            body {
                background: #ffffff !important;
            }

            .sidebar,
            .topbar,
            .print-button,
            .status-badge,
            .mobile-menu {
                display: none !important;
            }

            .main {
                width: 100% !important;
                margin-left: 0 !important;
            }

            .content {
                padding: 0 !important;
            }

            .page-hero {
                margin-bottom: 15px !important;
                box-shadow: none !important;
            }

            .section-card {
                box-shadow: none !important;
                break-inside: avoid;
            }

            .footer {
                padding-top: 10px !important;
            }

            .table-container {
                overflow: visible !important;
            }

            .table-container table {
                font-size: 10px !important;
            }

            .table-container th,
            .table-container td {
                padding: 7px 8px !important;
            }
        }
    </style>
</head>
<body>
<div class="app">
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <img src="../assets/images/srms-logo.png" alt="SRMS Logo">
            <div class="sidebar-brand-text"><strong>SRMS</strong><span>Student Results Management</span></div>
        </div>

        <nav class="sidebar-nav">
            <div class="nav-label">Main Menu</div>
            <a href="dashboard.php" class="nav-link"><span class="nav-icon">⌂</span><span>Dashboard</span></a>
            <a href="dashboard.php#classes" class="nav-link"><span class="nav-icon">▦</span><span>Classes</span></a>
            <a href="teacher_assignments.php" class="nav-link"><span class="nav-icon">♙</span><span>Teacher Assignments</span></a>
            <a href="dashboard.php#examinations" class="nav-link"><span class="nav-icon">✎</span><span>Examinations</span></a>
            <a href="published_results.php" class="nav-link active"><span class="nav-icon">▤</span><span>Published Results</span></a>
            <a href="dashboard.php#statistics" class="nav-link"><span class="nav-icon">▥</span><span>Statistics</span></a>
        </nav>

        <div class="sidebar-bottom">
            <div class="sidebar-user"><strong><?php echo e($full_name); ?></strong><span><?php echo e($role_name); ?></span></div>
            <a href="../auth/logout.php" class="logout-link">Logout</a>
        </div>
    </aside>

    <div class="main">
        <header class="topbar">
            <div class="topbar-title">
                <button type="button" class="mobile-menu" id="mobileMenu" aria-label="Open navigation">☰</button>
                <div><h1>Student Results Management System</h1></div>
            </div>
            <div class="topbar-right">
                <div class="topbar-user"><strong><?php echo e($full_name); ?></strong><span><?php echo e($role_name); ?></span></div>
                <img src="../assets/images/srms-logo.png" alt="SRMS" class="topbar-logo">
            </div>
        </header>

        <main class="content">
            <section class="page-hero">
                <span class="eyebrow">Published Results</span>
                <h2>Published Examination Results</h2>
                <p>Review approved and published examination results for <strong><?php echo e($school_name); ?></strong>. Only examinations belonging to your school and having PUBLISHED status are available here.</p>
            </section>

            <section class="section-card">
                <div class="section-heading">
                    <div><h2>Select Examination</h2><p>Choose a published examination to view its complete results.</p></div>
                </div>
                <form method="GET" action="published_results.php" class="selector-form">
                    <div>
                        <label for="examination_id">Published Examination</label>
                        <select name="examination_id" id="examination_id" required>
                            <option value="">-- Select an examination --</option>
                            <?php foreach ($published_examinations as $published_exam): ?>
                                <?php
                                $label = $published_exam["period_name"] . " - " . $published_exam["class_name"] . " - " . $published_exam["subject_name"];
                                if (!empty($published_exam["stream"])) $label .= " (Stream " . $published_exam["stream"] . ")";
                                $label .= " [" . $published_exam["examination_type"] . "]";
                                ?>
                                <option value="<?php echo (int)$published_exam["examination_id"]; ?>" <?php echo $selected_examination_id === (int)$published_exam["examination_id"] ? "selected" : ""; ?>><?php echo e($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary">View Results</button>
                </form>
            </section>

            <?php if (!$exam): ?>
                <section class="section-card empty-state">
                    <?php if (empty($published_examinations)): ?>
                        <h3>No Published Examinations</h3>
                        <p>There are currently no published examinations available for your school.</p>
                    <?php else: ?>
                        <h3>Select an Examination</h3>
                        <p>Choose a published examination from the list above to view its result summary and student results.</p>
                    <?php endif; ?>
                </section>
            <?php else: ?>
                <section class="section-card">
                    <div class="section-heading">
                        <div>
                            <h2><?php echo e($exam["period_name"]); ?></h2>
                            <p>Published examination overview</p>
                        </div>
                        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                            <span class="status-badge">Published</span>
                            <button
                                type="button"
                                class="btn btn-primary print-button"
                                onclick="window.print()"
                            >
                                Print Results
                            </button>
                        </div>
                    </div>

                    <div class="exam-meta">
                        <div class="meta-box"><span>Class</span><strong><?php echo e($exam["class_name"]); ?><?php echo !empty($exam["stream"]) ? " · Stream " . e($exam["stream"]) : ""; ?></strong></div>
                        <div class="meta-box"><span>Subject</span><strong><?php echo e($exam["subject_code"] . " - " . $exam["subject_name"]); ?></strong></div>
                        <div class="meta-box"><span>Examination Type</span><strong><?php echo e($exam["examination_type"]); ?></strong></div>
                    </div>

                    <div class="summary-grid">
                        <div class="summary-card"><span>Candidates</span><strong><?php echo $summary["candidates"]; ?></strong></div>
                        <div class="summary-card"><span>Results Recorded</span><strong><?php echo $summary["results"]; ?></strong></div>
                        <div class="summary-card"><span>Average Mark</span><strong><?php echo $summary["average"] !== null ? number_format((float)$summary["average"],2) : "-"; ?></strong></div>
                        <div class="summary-card"><span>Highest Mark</span><strong><?php echo $summary["highest"] !== null ? number_format((float)$summary["highest"],2) : "-"; ?></strong></div>
                        <div class="summary-card"><span>Lowest Mark</span><strong><?php echo $summary["lowest"] !== null ? number_format((float)$summary["lowest"],2) : "-"; ?></strong></div>
                    </div>

                    <h3 class="grade-title">Grade Distribution</h3>
                    <?php if (!empty($grade_distribution)): ?>
                        <div class="grade-grid">
                            <?php foreach ($grade_distribution as $grade): ?>
                                <div class="grade-item"><strong><?php echo e($grade["grade"]); ?></strong><span><?php echo (int)$grade["total"]; ?> student(s)</span></div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p style="margin-top:12px;color:#98a2b1;font-size:12px;">No grade information is available.</p>
                    <?php endif; ?>
                </section>

                <section class="section-card">
                    <div class="section-heading">
                        <div><h2>Student Results</h2><p>Published results for students registered for this examination.</p></div>
                    </div>

                    <?php if (!empty($results)): ?>
                        <div class="table-container">
                            <table>
                                <thead><tr><th>Examination No.</th><th>Admission No.</th><th>Student Name</th><th>Marks</th><th>Grade</th><th>Remarks</th></tr></thead>
                                <tbody>
                                <?php foreach ($results as $result): ?>
                                    <tr>
                                        <td><strong><?php echo e($result["examination_number"]); ?></strong></td>
                                        <td><?php echo e($result["admission_number"]); ?></td>
                                        <td><?php echo e($result["student_name"]); ?></td>
                                        <td><?php echo $result["marks"] !== null ? e($result["marks"]) : "-"; ?></td>
                                        <td><?php if (!empty($result["grade"])): ?><span class="grade-badge"><?php echo e($result["grade"]); ?></span><?php else: ?>-<?php endif; ?></td>
                                        <td><?php echo !empty($result["remarks"]) ? e($result["remarks"]) : "-"; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="empty-state"><h3>No Student Results</h3><p>No student results are recorded for this examination.</p></div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </main>

        <footer class="footer">&copy; <?php echo date("Y"); ?> Student Results Management System</footer>
    </div>
</div>

<script>
const mobileMenu = document.getElementById("mobileMenu");
const sidebar = document.getElementById("sidebar");
if (mobileMenu && sidebar) {
    mobileMenu.addEventListener("click", function () { sidebar.classList.toggle("open"); });
}
</script>
</body>
</html>
