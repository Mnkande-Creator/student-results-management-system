<?php

require_once "../config/database.php";
require_once "../includes/auth.php";

/*
|--------------------------------------------------------------------------
| Authentication and role protection
|--------------------------------------------------------------------------
*/
if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role_code"] ?? "") !== "ACADEMIC_OFFICER") {
    http_response_code(403);
    die("Access denied.");
}

$school_id = (int)($_SESSION["school_id"] ?? 0);

$first_name  = $_SESSION["first_name"] ?? "";
$middle_name = $_SESSION["middle_name"] ?? "";
$last_name   = $_SESSION["last_name"] ?? "";
$role_name   = $_SESSION["role_name"] ?? "Academic Officer";

$full_name = trim(
    $first_name . " " .
    ($middle_name !== "" ? $middle_name . " " : "") .
    $last_name
);

if ($full_name === "") {
    $full_name = $_SESSION["username"] ?? "Academic Officer";
}

/*
|--------------------------------------------------------------------------
| Helper
|--------------------------------------------------------------------------
*/
function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

/*
|--------------------------------------------------------------------------
| Verify school scope and get department information
|--------------------------------------------------------------------------
*/
$schoolStmt = $pdo->prepare("
    SELECT
        s.school_id,
        s.school_name,
        s.department_id,
        ed.department_type,
        ed.department_name
    FROM schools s
    INNER JOIN education_departments ed
        ON ed.department_id = s.department_id
    WHERE s.school_id = ?
    LIMIT 1
");
$schoolStmt->execute([$school_id]);
$school = $schoolStmt->fetch(PDO::FETCH_ASSOC);

if (!$school) {
    http_response_code(403);
    die("Academic Officer school scope could not be verified.");
}

$school_name = $school["school_name"];
$department_type = strtoupper(trim((string)$school["department_type"]));

/*
|--------------------------------------------------------------------------
| Active academic year
|--------------------------------------------------------------------------
*/
$academicYearStmt = $pdo->query("
    SELECT academic_year_id, year
    FROM academic_years
    WHERE status = 'ACTIVE'
    ORDER BY academic_year_id DESC
    LIMIT 1
");
$academic_year = $academicYearStmt->fetch(PDO::FETCH_ASSOC);

if (!$academic_year) {
    http_response_code(500);
    die("No active academic year is configured.");
}

$academic_year_id = (int)$academic_year["academic_year_id"];

/*
|--------------------------------------------------------------------------
| Classes for this school and active academic year
|--------------------------------------------------------------------------
|
| Classes are provisioned automatically from the school's department type.
| This page is intentionally view-only: Academic Officers do not manually
| create the classes here.
|--------------------------------------------------------------------------
*/
$classStmt = $pdo->prepare("
    SELECT
        c.class_id,
        c.class_name,
        c.level_number,
        c.stream,
        COUNT(DISTINCT cs.class_subject_id) AS subject_count,
        COUNT(DISTINCT CASE
            WHEN se.enrollment_status = 'ACTIVE'
            THEN se.student_id
        END) AS student_count
    FROM classes c
    LEFT JOIN class_subjects cs
        ON cs.class_id = c.class_id
    LEFT JOIN student_enrollments se
        ON se.class_id = c.class_id
       AND se.school_id = c.school_id
       AND se.academic_year_id = c.academic_year_id
    WHERE c.school_id = ?
      AND c.academic_year_id = ?
    GROUP BY
        c.class_id,
        c.class_name,
        c.level_number,
        c.stream
    ORDER BY
        c.level_number,
        c.class_name,
        c.stream
");
$classStmt->execute([$school_id, $academic_year_id]);
$classes = $classStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Expected structure summary
|--------------------------------------------------------------------------
*/
$class_count = count($classes);

if ($department_type === "PRIMARY") {
    $department_label = "Primary Education";
} elseif ($department_type === "SECONDARY") {
    $department_label = "Secondary Education";
} else {
    $department_label = $school["department_name"];
}

$total_subject_links = 0;
$total_students = 0;

foreach ($classes as $class) {
    $total_subject_links += (int)$class["subject_count"];
    $total_students += (int)$class["student_count"];
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Classes | Student Results Management System</title>

    <style>
        :root {
            --navy: #143754;
            --navy-dark: #102d45;
            --blue: #1769a5;
            --blue-light: #eaf4fb;
            --page: #f4f7fa;
            --card: #ffffff;
            --heading: #17324a;
            --text: #334e62;
            --muted: #718496;
            --border: #dbe5ee;
            --success: #18794e;
            --success-bg: #eaf7f0;
            --shadow: 0 8px 24px rgba(20, 55, 84, .08);
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        html {
            scroll-behavior: smooth;
        }

        body {
            min-height: 100vh;
            font-family:
                "Poppins",
                "Segoe UI",
                Arial,
                Helvetica,
                sans-serif;
            background: var(--page);
            color: var(--text);
        }

        a {
            text-decoration: none;
            color: inherit;
        }

        .app {
            min-height: 100vh;
        }

        /* ============================================================
           SIDEBAR
        ============================================================ */

        .sidebar {
            width: 294px;
            min-height: 100vh;
            position: fixed;
            left: 0;
            top: 0;
            bottom: 0;
            display: flex;
            flex-direction: column;
            background: var(--navy);
            border-right: 1px solid #163b59;
            z-index: 30;
        }

        .sidebar-brand {
            min-height: 103px;
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 18px 25px;
            border-bottom: 1px solid rgba(255,255,255,.08);
        }

        .sidebar-brand img {
            width: 62px;
            height: 62px;
            object-fit: contain;
            flex-shrink: 0;
        }

        .sidebar-brand-text {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }

        .sidebar-brand-text strong {
            color: #ffffff;
            font-size: 18px;
            line-height: 1.1;
        }

        .sidebar-brand-text span {
            max-width: 130px;
            color: #a9bdcf;
            font-size: 11px;
            line-height: 1.35;
        }

        .sidebar-nav {
            padding: 28px 16px;
        }

        .nav-label {
            padding: 0 14px;
            margin-bottom: 10px;
            color: #7892a8;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 1.1px;
            text-transform: uppercase;
        }

        .nav-link {
            min-height: 48px;
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 0 18px;
            margin-bottom: 5px;
            border-radius: 10px;
            color: #d6e2ec;
            font-size: 14px;
            font-weight: 600;
            transition: background .2s ease, color .2s ease;
        }

        .nav-link:hover {
            background: #174568;
            color: #ffffff;
        }

        .nav-link.active {
            background: var(--blue);
            color: #ffffff;
        }

        .nav-icon {
            width: 20px;
            display: inline-flex;
            justify-content: center;
            font-size: 18px;
        }

        .sidebar-bottom {
            margin-top: auto;
            padding: 16px;
        }

        .sidebar-user {
            padding: 15px;
            margin-bottom: 10px;
            background: #f7fafc;
            border: 1px solid #dbe5ee;
            border-radius: 10px;
        }

        .sidebar-user strong {
            display: block;
            color: var(--heading);
            font-size: 13px;
        }

        .sidebar-user span {
            display: block;
            margin-top: 5px;
            color: var(--muted);
            font-size: 11px;
        }

        .logout-link {
            min-height: 46px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 9px;
            background: #fff4f4;
            color: #c52b2b;
            font-size: 13px;
            font-weight: 600;
        }

        .logout-link:hover {
            background: #ffe8e8;
        }

        /* ============================================================
           MAIN / TOPBAR
        ============================================================ */

        .main {
            width: calc(100% - 294px);
            margin-left: 294px;
            min-height: 100vh;
        }

        .topbar {
            min-height: 101px;
            padding: 0 38px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            position: relative;
            background: #102a43;
            border-bottom: 2px solid #0876d1;
            position: sticky;
            top: 0;
            z-index: 20;
        }

        .topbar-title {
            position: absolute;
            left: 50%;
            transform: translateX(-50%);
            text-align: center;
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .topbar-title h1 {
            color: #ffffff;
            font-size: 25px;
            line-height: 1.25;
            font-weight: 700;
        }

        .topbar-right {
            display: flex;
            align-items: center;
            gap: 17px;
            margin-left: auto;
        }

        .topbar-user {
            display: flex;
            flex-direction: column;
            align-items: flex-end;
        }

        .topbar-user strong {
            color: #ffffff;
            font-size: 13px;
        }

        .topbar-user span {
            margin-top: 3px;
            color: #a9bdcf;
            font-size: 11px;
        }

        .mobile-menu {
            display: none;
            width: 38px;
            height: 38px;
            border: 1px solid var(--border);
            border-radius: 8px;
            background: #fff;
            color: var(--blue);
            cursor: pointer;
        }

        .topbar-title {
            position: absolute;
            left: 50%;
            transform: translateX(-50%);
            text-align: center;
            white-space: nowrap;
        }

        .topbar-title h1 {
            color: #ffffff;
            font-size: 25px;
            line-height: 1.25;
            font-weight: 700;
        }

        .topbar-user {
            margin-left: auto;
            text-align: right;
        }

        .topbar-user strong {
            display: block;
            color: #ffffff;
            font-size: 13px;
        }

        .topbar-user span {
            display: block;
            margin-top: 3px;
            color: #a9bdcf;
            font-size: 11px;
        }

        /* ============================================================
           CONTENT
        ============================================================ */

        .content {
            padding: 39px 38px 45px;
        }

        .page-heading {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 22px;
        }

        .page-heading h2 {
            color: var(--heading);
            font-size: 25px;
            line-height: 1.2;
        }

        .page-heading p {
            margin-top: 7px;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.6;
        }

        .school-badge {
            padding: 9px 13px;
            border: 1px solid #cfe0ec;
            border-radius: 9px;
            background: #ffffff;
            color: var(--blue);
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 22px;
        }

        .summary-card {
            display: flex;
            align-items: center;
            gap: 14px;
            min-height: 105px;
            padding: 18px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 12px;
            box-shadow: var(--shadow);
        }

        .summary-icon {
            width: 46px;
            height: 46px;
            flex: 0 0 46px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 11px;
            background: var(--blue-light);
            color: var(--blue);
            font-size: 22px;
            font-weight: 700;
        }

        .summary-card h3 {
            color: var(--heading);
            font-size: 13px;
        }

        .summary-card .number {
            margin-top: 3px;
            color: var(--heading);
            font-size: 25px;
            font-weight: 700;
        }

        .summary-card p {
            margin-top: 2px;
            color: var(--muted);
            font-size: 11px;
        }

        .section-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 12px;
            box-shadow: var(--shadow);
            overflow: hidden;
        }

        .section-header {
            padding: 22px;
            border-bottom: 1px solid var(--border);
        }

        .section-header h3 {
            color: var(--heading);
            font-size: 18px;
        }

        .section-header p {
            margin-top: 5px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.5;
        }

        .table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 15px 18px;
            text-align: left;
            border-bottom: 1px solid #edf1f4;
            font-size: 13px;
        }

        th {
            background: #f8fafc;
            color: #62788a;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .3px;
            text-transform: uppercase;
        }

        td {
            color: var(--text);
        }

        tbody tr:hover {
            background: #fbfdff;
        }

        tbody tr:last-child td {
            border-bottom: 0;
        }

        .class-name {
            display: block;
            color: var(--heading);
            font-weight: 700;
        }

        .class-meta {
            display: block;
            margin-top: 3px;
            color: var(--muted);
            font-size: 11px;
        }

        .count-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 42px;
            padding: 5px 9px;
            border-radius: 7px;
            background: #eef5fa;
            color: var(--blue);
            font-size: 12px;
            font-weight: 700;
        }

        .status-ready {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 9px;
            border-radius: 7px;
            background: var(--success-bg);
            color: var(--success);
            font-size: 11px;
            font-weight: 700;
        }

        .status-ready::before {
            content: "";
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: currentColor;
        }

        .empty-state {
            padding: 50px 25px;
            text-align: center;
        }

        .empty-state .icon {
            font-size: 34px;
            color: #91a7b8;
        }

        .empty-state h3 {
            margin-top: 10px;
            color: var(--heading);
            font-size: 17px;
        }

        .empty-state p {
            max-width: 560px;
            margin: 7px auto 0;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        .info-box {
            margin-top: 18px;
            padding: 15px 17px;
            border: 1px solid #cfe0ec;
            border-radius: 10px;
            background: #f3f9fd;
            color: #4d687b;
            font-size: 12px;
            line-height: 1.6;
        }

        .info-box strong {
            color: var(--heading);
        }

        .footer {
            padding: 24px 0 5px;
            color: var(--muted);
            text-align: center;
            font-size: 11px;
        }

        @media (max-width: 950px) {
            .summary-grid {
                grid-template-columns: 1fr;
            }

            .page-heading {
                flex-direction: column;
            }
        }

        @media (max-width: 850px) {
            .sidebar {
                width: 294px;
                transform: translateX(-100%);
                transition: transform .2s ease;
            }

            .sidebar.open {
                transform: translateX(0);
            }

            .main {
                width: 100%;
                margin-left: 0;
            }

            .mobile-menu {
                display: block;
            }

            .topbar-title {
                display: none;
            }

            .content {
                padding: 20px;
            }
        }

        @media (max-width: 600px) {
            th,
            td {
                padding: 12px 10px;
            }

            .page-heading h2 {
                font-size: 21px;
            }

            .school-badge {
                white-space: normal;
            }
        }
    </style>
</head>

<body>

<div class="app">

    <aside class="sidebar" id="sidebar">

        <div class="sidebar-brand">
            <img
                src="../assets/images/srms-logo.png"
                alt="SRMS Logo"
            >

            <div class="sidebar-brand-text">
                <strong>SRMS</strong>
                <span>Academic Officer portal</span>
            </div>
        </div>

        <nav class="sidebar-nav">

            <div class="nav-label">
                Main Menu
            </div>

            <a
                href="dashboard.php"
                class="nav-link"
            >
                <span class="nav-icon">⌂</span>
                <span>Dashboard</span>
            </a>

            <a
                href="classes.php"
                class="nav-link active"
            >
                <span class="nav-icon">▦</span>
                <span>Classes</span>
            </a>

            <a
                href="teacher_assignments.php"
                class="nav-link"
            >
                <span class="nav-icon">♙</span>
                <span>Teacher Assignments</span>
            </a>

            <a
                href="create_examination.php"
                class="nav-link"
            >
                <span class="nav-icon">✎</span>
                <span>Examinations</span>
            </a>

            <a
                href="published_results.php"
                class="nav-link"
            >
                <span class="nav-icon">▤</span>
                <span>Published Results</span>
            </a>

            <a
                href="dashboard.php#statistics"
                class="nav-link"
            >
                <span class="nav-icon">▥</span>
                <span>Statistics</span>
            </a>

        </nav>

        <div class="sidebar-bottom">

            <div class="sidebar-user">
                <strong><?php echo e($full_name); ?></strong>
                <span><?php echo e($role_name); ?></span>
            </div>

            <a
                href="../auth/logout.php"
                class="logout-link"
            >
                Logout
            </a>

        </div>

    </aside>


    <main class="main">

        <header class="topbar">

            <div class="topbar-title">

                <button
                    type="button"
                    class="mobile-menu"
                    id="mobileMenu"
                    aria-label="Open navigation"
                >
                    ☰
                </button>

                <div>

                    <h1>
                        Student Results Management System
                    </h1>

                </div>

            </div>

            <div class="topbar-right">

                <div class="topbar-user">

                    <strong>
                        <?php echo e($full_name); ?>
                    </strong>

                    <span>
                        <?php echo e($role_name); ?>
                    </span>

                </div>

            </div>

        </header>


        <div class="content">

            <div class="page-heading">

                <div>
                    <h2>Classes</h2>

                    <p>
                        View the academic classes automatically provisioned
                        for your school for the active academic year.
                    </p>
                </div>

                <div class="school-badge">
                    <?php echo e($school_name); ?>
                    &nbsp;•&nbsp;
                    <?php echo e($department_label); ?>
                    &nbsp;•&nbsp;
                    <?php echo e($academic_year["year"]); ?>
                </div>

            </div>


            <section class="summary-grid">

                <div class="summary-card">

                    <div class="summary-icon">▦</div>

                    <div>
                        <h3>Total Classes</h3>

                        <div class="number">
                            <?php echo $class_count; ?>
                        </div>

                        <p>
                            Classes in the active academic year
                        </p>
                    </div>

                </div>


                <div class="summary-card">

                    <div class="summary-icon">◎</div>

                    <div>
                        <h3>Subject Links</h3>

                        <div class="number">
                            <?php echo $total_subject_links; ?>
                        </div>

                        <p>
                            Class-subject relationships
                        </p>
                    </div>

                </div>


                <div class="summary-card">

                    <div class="summary-icon">♙</div>

                    <div>
                        <h3>Students</h3>

                        <div class="number">
                            <?php echo $total_students; ?>
                        </div>

                        <p>
                            Active enrollments
                        </p>
                    </div>

                </div>

            </section>


            <section class="section-card">

                <div class="section-header">

                    <h3>
                        <?php echo e($department_label); ?> Classes
                    </h3>

                    <p>
                        These classes come from the curriculum structure
                        assigned to the school's department. No manual
                        class creation is required here.
                    </p>

                </div>


                <?php if (!empty($classes)): ?>

                    <div class="table-wrap">

                        <table>

                            <thead>
                                <tr>
                                    <th>Class</th>
                                    <th>Level</th>
                                    <th>Stream</th>
                                    <th>Subjects</th>
                                    <th>Students</th>
                                    <th>Status</th>
                                </tr>
                            </thead>

                            <tbody>

                            <?php foreach ($classes as $class): ?>

                                <tr>

                                    <td>
                                        <span class="class-name">
                                            <?php echo e($class["class_name"]); ?>
                                        </span>

                                        <span class="class-meta">
                                            Class ID:
                                            <?php echo (int)$class["class_id"]; ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?php echo (int)$class["level_number"]; ?>
                                    </td>

                                    <td>
                                        <?php
                                        echo !empty($class["stream"])
                                            ? e($class["stream"])
                                            : "—";
                                        ?>
                                    </td>

                                    <td>
                                        <span class="count-badge">
                                            <?php echo (int)$class["subject_count"]; ?>
                                        </span>
                                    </td>

                                    <td>
                                        <span class="count-badge">
                                            <?php echo (int)$class["student_count"]; ?>
                                        </span>
                                    </td>

                                    <td>
                                        <span class="status-ready">
                                            Ready
                                        </span>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php else: ?>

                    <div class="empty-state">

                        <div class="icon">▦</div>

                        <h3>No Classes Found</h3>

                        <p>
                            No classes have been provisioned for this school
                            in the active academic year. Check the school's
                            department and academic provisioning configuration.
                        </p>

                    </div>

                <?php endif; ?>

            </section>


            <div class="info-box">
                <strong>Academic structure:</strong>
                The classes shown here are generated from the department
                curriculum configuration. Primary schools use Standard I–VII,
                while Secondary schools use Form I–VI. Subjects are linked
                through the department subject catalogue.
            </div>


            <footer class="footer">
                &copy;
                <?php echo date("Y"); ?>
                Student Results Management System
            </footer>

        </div>

    </main>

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
            if (window.innerWidth <= 850) {
                sidebar.classList.remove("open");
            }
        });
    });
</script>

</body>
</html>
