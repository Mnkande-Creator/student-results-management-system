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

$user_id = (int)($_SESSION["user_id"] ?? 0);
$school_id = (int)($_SESSION["school_id"] ?? 0);

$first_name = $_SESSION["first_name"] ?? "";
$middle_name = $_SESSION["middle_name"] ?? "";
$last_name = $_SESSION["last_name"] ?? "";
$role_name = $_SESSION["role_name"] ?? "Academic Officer";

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

function status_class(string $status): string
{
    return match ($status) {
        "SUBMITTED" => "badge-submitted",
        "APPROVED" => "badge-approved",
        "PUBLISHED" => "badge-published",
        default => "badge-default",
    };
}

function status_label(string $status): string
{
    return match ($status) {
        "SUBMITTED" => "Submitted",
        "APPROVED" => "Approved",
        "PUBLISHED" => "Published",
        default => ucwords(strtolower(str_replace("_", " ", $status))),
    };
}

/*
|--------------------------------------------------------------------------
| Verify school scope
|--------------------------------------------------------------------------
*/
$schoolStmt = $pdo->prepare("
    SELECT school_id, school_name
    FROM schools
    WHERE school_id = ?
    LIMIT 1
");
$schoolStmt->execute([$school_id]);
$school = $schoolStmt->fetch(PDO::FETCH_ASSOC);

if (!$school) {
    http_response_code(403);
    die("Academic Officer school scope could not be verified.");
}

$school_name = $school["school_name"];

/*
|--------------------------------------------------------------------------
| Selected filters
|--------------------------------------------------------------------------
*/
$selected_class_id = filter_input(
    INPUT_GET,
    "class_id",
    FILTER_VALIDATE_INT
);

if (!$selected_class_id) {
    $selected_class_id = 0;
}

$allowed_statuses = ["SUBMITTED", "APPROVED", "PUBLISHED"];
$selected_status = $_GET["status"] ?? "ALL";

if ($selected_status !== "ALL" && !in_array($selected_status, $allowed_statuses, true)) {
    $selected_status = "ALL";
}

/*
|--------------------------------------------------------------------------
| Classes in this Academic Officer's school
|--------------------------------------------------------------------------
*/
$classStmt = $pdo->prepare("
    SELECT
        c.class_id,
        c.class_name,
        c.level_number,
        c.stream
    FROM classes c
    WHERE c.school_id = ?
    ORDER BY c.level_number, c.class_name
");
$classStmt->execute([$school_id]);
$classes = $classStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Validate selected class belongs to this school
|--------------------------------------------------------------------------
*/
if ($selected_class_id > 0) {
    $classCheck = $pdo->prepare("
        SELECT class_id
        FROM classes
        WHERE class_id = ?
          AND school_id = ?
        LIMIT 1
    ");
    $classCheck->execute([$selected_class_id, $school_id]);

    if (!$classCheck->fetchColumn()) {
        $selected_class_id = 0;
    }
}

/*
|--------------------------------------------------------------------------
| Teacher assignments within this school
|--------------------------------------------------------------------------
*/
$assignmentStmt = $pdo->prepare("
    SELECT
        ta.teacher_user_id,
        ta.class_id,
        ta.subject_id,
        c.class_name,
        c.level_number,
        c.stream,
        s.subject_code,
        s.subject_name,
        TRIM(
            CONCAT(
                COALESCE(u.first_name, ''),
                ' ',
                CASE
                    WHEN COALESCE(u.middle_name, '') <> ''
                    THEN CONCAT(u.middle_name, ' ')
                    ELSE ''
                END,
                COALESCE(u.last_name, '')
            )
        ) AS teacher_name
    FROM teacher_assignments ta
    JOIN classes c
        ON ta.class_id = c.class_id
    JOIN subjects s
        ON ta.subject_id = s.subject_id
    JOIN users u
        ON ta.teacher_user_id = u.user_id
    WHERE c.school_id = ?
      AND ta.assignment_status = 'ACTIVE'
    ORDER BY
        c.level_number,
        c.class_name,
        s.subject_name,
        teacher_name
");
$assignmentStmt->execute([$school_id]);
$teacher_assignments = $assignmentStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Group teacher assignments for dashboard display
|--------------------------------------------------------------------------
| The underlying teacher_assignments records remain unchanged.
| This grouping only changes how assignments are presented on the
| dashboard: one summary row per teacher, with details expandable.
|--------------------------------------------------------------------------
*/
$teacher_assignment_groups = [];

foreach ($teacher_assignments as $assignment) {
    $teacher_key = (string)$assignment["teacher_user_id"];

    if (!isset($teacher_assignment_groups[$teacher_key])) {
        $teacher_assignment_groups[$teacher_key] = [
            "teacher_user_id" => (int)$assignment["teacher_user_id"],
            "teacher_name" => $assignment["teacher_name"] ?: "Unnamed Teacher",
            "assignments" => [],
            "classes" => [],
            "subjects" => []
        ];
    }

    $teacher_assignment_groups[$teacher_key]["assignments"][] = $assignment;

    $class_key = (string)$assignment["class_id"];
    $subject_key = (string)$assignment["subject_id"];

    $teacher_assignment_groups[$teacher_key]["classes"][$class_key] = $assignment["class_name"];
    $teacher_assignment_groups[$teacher_key]["subjects"][$subject_key] = $assignment["subject_name"];
}

/*
|--------------------------------------------------------------------------
| Examination workflow records
|--------------------------------------------------------------------------
| IN_PROGRESS is intentionally excluded: it belongs to the teacher-entry
| stage. The Academic Officer works with submitted, approved and published
| examinations.
|--------------------------------------------------------------------------
*/
$examSql = "
    SELECT
        e.examination_id,
        e.status,
        e.examination_type,
        e.created_at,
        ep.period_name,
        c.class_id,
        c.class_name,
        c.level_number,
        c.stream,
        s.subject_code,
        s.subject_name,

        COUNT(DISTINCT ec.candidate_id) AS total_candidates,
        COUNT(DISTINCT r.result_id) AS total_results

    FROM examinations e

    JOIN examination_periods ep
        ON e.examination_period_id = ep.examination_period_id

    JOIN class_subjects cs
        ON e.class_subject_id = cs.class_subject_id

    JOIN classes c
        ON cs.class_id = c.class_id

    JOIN subjects s
        ON cs.subject_id = s.subject_id

    LEFT JOIN examination_candidates ec
        ON e.examination_id = ec.examination_id

    LEFT JOIN results r
        ON r.examination_id = e.examination_id
       AND r.student_id = ec.student_id

    WHERE c.school_id = ?
      AND e.status IN ('SUBMITTED', 'APPROVED', 'PUBLISHED')
";

$examParams = [$school_id];

if ($selected_class_id > 0) {
    $examSql .= " AND c.class_id = ?";
    $examParams[] = $selected_class_id;
}

if ($selected_status !== "ALL") {
    $examSql .= " AND e.status = ?";
    $examParams[] = $selected_status;
}

$examSql .= "
    GROUP BY
        e.examination_id,
        e.status,
        e.examination_type,
        e.created_at,
        ep.period_name,
        c.class_id,
        c.class_name,
        c.level_number,
        c.stream,
        s.subject_code,
        s.subject_name

    ORDER BY
        CASE e.status
            WHEN 'SUBMITTED' THEN 1
            WHEN 'APPROVED' THEN 2
            WHEN 'PUBLISHED' THEN 3
            ELSE 4
        END,
        e.examination_id DESC
";

$examStmt = $pdo->prepare($examSql);
$examStmt->execute($examParams);
$examinations = $examStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Dashboard statistics
|--------------------------------------------------------------------------
*/
$submitted_count = 0;
$approved_count = 0;
$published_count = 0;

foreach ($examinations as $exam) {
    if ($exam["status"] === "SUBMITTED") {
        $submitted_count++;
    } elseif ($exam["status"] === "APPROVED") {
        $approved_count++;
    } elseif ($exam["status"] === "PUBLISHED") {
        $published_count++;
    }
}

/*
|--------------------------------------------------------------------------
| School-wide counts for summary cards
|--------------------------------------------------------------------------
*/
$schoolStatsStmt = $pdo->prepare("
    SELECT
        COUNT(DISTINCT c.class_id) AS total_classes,

        COUNT(CASE
            WHEN ta.assignment_status = 'ACTIVE'
            THEN 1
        END) AS total_active_assignments

    FROM classes c

    LEFT JOIN teacher_assignments ta
        ON ta.class_id = c.class_id

    WHERE c.school_id = ?
");
$schoolStatsStmt->execute([$school_id]);
$school_stats = $schoolStatsStmt->fetch(PDO::FETCH_ASSOC);

$total_classes = (int)($school_stats["total_classes"] ?? 0);
$total_active_assignments = (int)($school_stats["total_active_assignments"] ?? 0);

/*
|--------------------------------------------------------------------------
| Count distinct teachers in the school
|--------------------------------------------------------------------------
*/
$teacherCountStmt = $pdo->prepare("
    SELECT COUNT(DISTINCT ta.teacher_user_id)
    FROM teacher_assignments ta
    JOIN classes c
        ON ta.class_id = c.class_id
    WHERE c.school_id = ?
      AND ta.assignment_status = 'ACTIVE'
");
$teacherCountStmt->execute([$school_id]);
$total_teachers = (int)$teacherCountStmt->fetchColumn();

/*
|--------------------------------------------------------------------------
| All-school workflow counts for cards
|--------------------------------------------------------------------------
*/
$workflowStmt = $pdo->prepare("
    SELECT
        SUM(CASE WHEN e.status = 'SUBMITTED' THEN 1 ELSE 0 END) AS submitted_count,
        SUM(CASE WHEN e.status = 'APPROVED' THEN 1 ELSE 0 END) AS approved_count,
        SUM(CASE WHEN e.status = 'PUBLISHED' THEN 1 ELSE 0 END) AS published_count
    FROM examinations e
    JOIN class_subjects cs
        ON e.class_subject_id = cs.class_subject_id
    JOIN classes c
        ON cs.class_id = c.class_id
    WHERE c.school_id = ?
");
$workflowStmt->execute([$school_id]);
$workflow = $workflowStmt->fetch(PDO::FETCH_ASSOC);

$school_submitted = (int)($workflow["submitted_count"] ?? 0);
$school_approved = (int)($workflow["approved_count"] ?? 0);
$school_published = (int)($workflow["published_count"] ?? 0);

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>
        Academic Officer Dashboard | Student Results Management System
    </title>

    <style>
        :root {
            --blue: #0876d1;
            --blue-dark: #0667b7;
            --blue-soft: #edf6ff;

            --gold: #efa900;
            --gold-soft: #fff7df;

            --purple: #7356b5;
            --purple-soft: #f3effb;

            --green: #17824b;
            --green-soft: #eaf8f0;

            --warning: #b46b00;
            --warning-soft: #fff4df;

            --navy: #25344a;
            --heading: #4d5868;
            --text: #687385;
            --muted: #98a2b1;

            --white: #ffffff;
            --page: #f7f9fc;

            --border: #e1e7ee;
            --line: #dbe5ee;

            --shadow:
                0 8px 25px rgba(28, 61, 88, .07);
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
            display: flex;
        }

        /* ============================================================
           SIDEBAR
        ============================================================ */

        .sidebar {
            width: 250px;
            min-height: 100vh;

            position: fixed;
            left: 0;
            top: 0;
            bottom: 0;

            display: flex;
            flex-direction: column;

            background: #143754;
            border-right: 1px solid #163b59;

            z-index: 30;
        }

        .sidebar-brand {
            min-height: 80px;

            display: flex;
            align-items: center;

            gap: 13px;

            padding: 12px 18px;

            border-bottom: 1px solid rgba(255,255,255,.08);
        }

        .sidebar-brand img {
            width: 52px;
            height: 52px;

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

            transition:
                background .2s ease,
                color .2s ease;
        }

        .nav-link:hover {
            background: #173f61;
            color: #ffffff;
        }

        .nav-link.active {
            background: #1769a5;
            color: #ffffff;
        }

        .nav-icon {
            width: 20px;

            display: inline-flex;
            justify-content: center;

            font-size: 18px;
        }

        .nav-group-title {
            min-height: 48px;

            display: flex;
            align-items: center;

            gap: 14px;

            padding: 0 18px;

            color: #d6e2ec;

            font-size: 14px;
            font-weight: 600;
        }

        .nav-submenu {
            margin: 0 0 7px 38px;
            padding-left: 14px;

            border-left: 1px solid #e4eaf1;
        }

        .nav-submenu a {
            display: block;

            padding: 8px 9px;

            color: #8994a3;
            font-size: 12px;
        }

        .create-examination-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;

    min-height: 44px;

    padding: 0 18px;

    border-radius: 9px;

    background: var(--blue);
    color: #ffffff;

    font-size: 13px;
    font-weight: 600;

    white-space: nowrap;

    transition:
        background .2s ease,
        transform .2s ease;
}

.create-examination-button:hover {
    background: var(--blue-dark);
    transform: translateY(-1px);
}

        .nav-submenu a:hover {
            color: var(--blue);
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
            width: calc(100% - 250px);
            margin-left: 250px;

            min-height: 100vh;
        }

        .topbar {
            min-height: 80px;

            display: flex;
            align-items: center;
            justify-content: space-between;

            padding: 0 20px;

            background: #143754;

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

        .topbar-title p {
            margin-top: 4px;

            color: #a9bdcf;

            font-size: 13px;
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

        /* ============================================================
           CONTENT
        ============================================================ */

        .content {
            padding: 39px 38px 45px;
        }

        .welcome-card {
            min-height: 350px;

            display: grid;
            grid-template-columns: 1.5fr .85fr;

            overflow: hidden;

            background: #fff;

            border: 1px solid #dce5ee;
            border-radius: 19px;

            box-shadow: var(--shadow);
        }

        .welcome-content {
            display: flex;
            flex-direction: column;
            justify-content: center;

            padding: 48px;
        }

        .welcome-label {
            width: fit-content;

            padding: 7px 13px;

            margin-bottom: 17px;

            border-radius: 20px;

            background: #1769a5;
            color: #ffffff;

            font-size: 10.5px;
            font-weight: 700;
            letter-spacing: .4px;
        }

        .welcome-content h2 {
            color: var(--navy);

            font-size: 31px;
            line-height: 1.3;
        }

        .welcome-content h2 span {
            color: var(--blue);
        }

        .welcome-content p {
            max-width: 700px;

            margin-top: 12px;

            color: #68778a;

            font-size: 14px;
            line-height: 1.75;
        }

        .officer-meta {
            display: flex;
            flex-wrap: wrap;

            gap: 10px;

            margin-top: 23px;
        }

        .meta-item {
            padding: 9px 13px;

            border: 1px solid var(--border);
            border-radius: 7px;

            background: #fff;

            color: #687385;

            font-size: 11px;
        }

        .meta-item strong {
            color: var(--heading);
        }

        .welcome-image {
            min-height: 350px;

            overflow: hidden;

            position: relative;
        }

        .welcome-image::after {
            content: "";

            position: absolute;
            inset: 0;

            background:
                linear-gradient(
                    90deg,
                    rgba(255,255,255,.65),
                    rgba(255,255,255,0) 35%
                );
        }

        .welcome-image img {
            width: 100%;
            height: 100%;

            display: block;

            object-fit: cover;
            object-position: center;
        }

        /* ============================================================
           SUMMARY
        ============================================================ */

        .summary-grid {
            display: grid;

            grid-template-columns:
                repeat(5, minmax(0, 1fr));

            gap: 18px;

            margin-top: 28px;
        }

        .summary-card {
            min-height: 126px;

            display: flex;
            align-items: center;

            gap: 15px;

            padding: 20px;

            background: #fff;

            border: 1px solid var(--border);
            border-radius: 13px;

            box-shadow: 0 5px 17px rgba(28,61,88,.04);
        }

        .summary-icon {
            width: 49px;
            height: 49px;

            flex-shrink: 0;

            display: flex;
            align-items: center;
            justify-content: center;

            border-radius: 11px;

            background: #1769a5;
            color: #ffffff;

            font-size: 20px;
        }

        .summary-card:nth-child(2) .summary-icon {
            background: var(--gold-soft);
            color: var(--gold);
        }

        .summary-card:nth-child(3) .summary-icon {
            background: var(--warning-soft);
            color: var(--warning);
        }

        .summary-card:nth-child(4) .summary-icon {
            background: var(--purple-soft);
            color: var(--purple);
        }

        .summary-card:nth-child(5) .summary-icon {
            background: var(--green-soft);
            color: var(--green);
        }

        .summary-card h3 {
            color: #929cab;

            font-size: 9.5px;
            font-weight: 700;
            letter-spacing: .65px;
            text-transform: uppercase;
        }

        .summary-card .number {
            margin-top: 3px;

            color: #ffffff;

            font-size: 25px;
            line-height: 1.1;
            font-weight: 700;
        }

        .summary-card p {
            margin-top: 4px;

            color: var(--muted);

            font-size: 9.5px;
            line-height: 1.4;
        }

        /* ============================================================
           SECTIONS
        ============================================================ */

        .section-card {
            margin-top: 28px;

            overflow: hidden;

            background: #fff;

            border: 1px solid var(--border);
            border-radius: 14px;

            box-shadow: 0 5px 17px rgba(28,61,88,.035);
        }

        .section-header {
            min-height: 79px;

            display: flex;
            align-items: center;
            justify-content: space-between;

            gap: 20px;

            padding: 20px 24px;

            border-bottom: 1px solid var(--border);
        }

        .section-header h2 {
            color: var(--navy);

            font-size: 18px;
        }

        .section-header p {
            margin-top: 5px;

            color: var(--muted);

            font-size: 11px;
        }

        .filter-panel {
            display: grid;

            grid-template-columns:
                minmax(220px, 1fr)
                minmax(220px, 1fr)
                auto;

            gap: 12px;

            padding: 18px 24px;

            background: #fbfcfe;

            border-bottom: 1px solid var(--border);
        }

        .filter-group label {
            display: block;

            margin-bottom: 6px;

            color: #687385;

            font-size: 10.5px;
            font-weight: 700;
        }

        .filter-group select {
            width: 100%;
            height: 39px;

            padding: 0 12px;

            border: 1px solid var(--border);
            border-radius: 7px;

            background: #fff;
            color: #536074;

            font-family: inherit;
            font-size: 12px;

            outline: none;
        }

        .filter-group select:focus {
            border-color: var(--blue);

            box-shadow:
                0 0 0 3px
                rgba(8,118,209,.08);
        }

        .filter-button {
            align-self: end;

            height: 39px;

            padding: 0 18px;

            border: 0;
            border-radius: 7px;

            background: var(--blue);
            color: #fff;

            font-family: inherit;
            font-size: 12px;
            font-weight: 600;

            cursor: pointer;
        }

        .filter-button:hover {
            background: var(--blue-dark);
        }

        .table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th {
            padding: 13px 17px;

            background: #f8fafc;

            color: #8c96a5;

            border-bottom: 1px solid var(--border);

            font-size: 9.5px;
            font-weight: 700;
            letter-spacing: .4px;
            text-align: left;
            text-transform: uppercase;
        }

        td {
            padding: 14px 17px;

            color: #5e6a7b;

            border-bottom: 1px solid #edf0f4;

            font-size: 11px;
            vertical-align: middle;
        }

        tr:last-child td {
            border-bottom: 0;
        }

        tbody tr:hover {
            background: #fbfdff;
        }

        .primary-cell {
            display: block;

            color: var(--heading);

            font-size: 11.5px;
            font-weight: 600;
        }

        .secondary-cell {
            display: block;

            margin-top: 3px;

            color: var(--muted);

            font-size: 9.5px;
        }

        /* ============================================================
           BADGES
        ============================================================ */

        .badge {
            min-height: 25px;

            display: inline-flex;
            align-items: center;

            padding: 0 9px;

            border-radius: 20px;

            font-size: 9.5px;
            font-weight: 700;
        }

        .badge-submitted {
            background: var(--warning-soft);
            color: var(--warning);
        }

        .badge-approved {
            background: var(--purple-soft);
            color: var(--purple);
        }

        .badge-published {
            background: var(--green-soft);
            color: var(--green);
        }

        .badge-default {
            background: #f1f3f6;
            color: #6b7280;
        }

        /* ============================================================
           BUTTONS
        ============================================================ */

        .btn {
            min-height: 33px;

            display: inline-flex;
            align-items: center;
            justify-content: center;

            padding: 0 11px;

            border-radius: 6px;

            font-size: 10px;
            font-weight: 600;

            white-space: nowrap;
        }

        .btn-primary {
            background: var(--blue);
            color: #fff;
        }

        .btn-primary:hover {
            background: var(--blue-dark);
        }

        .btn-secondary {
            background: #f2f5f8;
            color: #5d6979;
        }

        .btn-secondary:hover {
            background: #e8edf2;
            color: var(--heading);
        }

        .btn-success {
            background: var(--green);
            color: #fff;
        }

        .btn-success:hover {
            background: #126b3e;
        }

        .action-stack {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
        }

        /* ============================================================
           TEACHER ASSIGNMENT SUMMARY
        ============================================================ */

        .assignment-summary-table td {
            vertical-align: top;
        }

        .teacher-summary-row {
            cursor: pointer;
        }

        .teacher-summary-row:hover {
            background: #f8fbfe;
        }

        .teacher-summary-main {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .assignment-toggle {
            width: 27px;
            height: 27px;
            flex-shrink: 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 1px solid #dbe5ee;
            border-radius: 7px;
            background: #f7faff;
            color: var(--blue);
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            transition: transform .2s ease, background .2s ease;
        }

        .assignment-toggle:hover {
            background: var(--blue-soft);
        }

        .assignment-toggle.open {
            transform: rotate(90deg);
            background: var(--blue-soft);
        }

        .assignment-count {
            color: var(--muted);
            font-size: 10px;
        }

        .assignment-detail-row {
            display: none;
        }

        .assignment-detail-row.open {
            display: table-row;
        }

        .assignment-detail-cell {
            padding: 0 !important;
            background: #fbfcfe;
            border-bottom: 1px solid var(--border);
        }

        .assignment-details {
            margin: 0;
            padding: 17px 24px 19px 61px;
            border-top: 1px solid #eef2f6;
        }

        .assignment-details-table {
            width: 100%;
            border: 1px solid var(--border);
            border-radius: 9px;
            overflow: hidden;
            background: #fff;
        }

        .assignment-details-table th {
            padding: 10px 13px;
            font-size: 9px;
        }

        .assignment-details-table td {
            padding: 11px 13px;
            font-size: 10.5px;
        }

        .assignment-details-heading {
            margin-bottom: 10px;
            color: var(--heading);
            font-size: 11px;
            font-weight: 700;
        }

        .assignment-manage-button {
            white-space: nowrap;
        }

        @media (max-width: 650px) {
            .assignment-details {
                padding-left: 17px;
                padding-right: 17px;
            }

            .teacher-summary-main {
                min-width: 150px;
            }
        }

        /* ============================================================
           EMPTY STATE
        ============================================================ */

        .empty-state {
            padding: 45px 25px;

            text-align: center;
        }

        .empty-state-icon {
            margin-bottom: 10px;

            color: #b0bac7;

            font-size: 29px;
        }

        .empty-state h3 {
            color: var(--heading);
            font-size: 15px;
        }

        .empty-state p {
            max-width: 540px;

            margin: 7px auto 0;

            color: var(--muted);

            font-size: 11px;
            line-height: 1.65;
        }

        /* ============================================================
           FOOTER
        ============================================================ */

        .footer {
            display: flex;
            align-items: center;
            justify-content: center;

            gap: 18px;

            margin-top: 39px;

            color: #7c8797;

            font-size: 11px;
            text-align: center;
        }

        .footer::before,
        .footer::after {
            content: "";

            height: 1px;
            max-width: 95px;
            flex: 1;

            background: var(--line);
        }

        /* ============================================================
           RESPONSIVE
        ============================================================ */

        @media (max-width: 1250px) {
            .summary-grid {
                grid-template-columns:
                    repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 1000px) {
            .sidebar {
                width: 255px;
            }

            .main {
                width: calc(100% - 255px);
                margin-left: 255px;
            }

            .welcome-card {
                grid-template-columns: 1fr;
            }

            .welcome-image {
                min-height: 260px;
            }

            .filter-panel {
                grid-template-columns: 1fr 1fr;
            }

            .filter-button {
                width: fit-content;
            }
        }

        @media (max-width: 850px) {
            .sidebar {
                width: 270px;

                transform: translateX(-100%);

                transition: transform .25s ease;
            }

            .sidebar.open {
                transform: translateX(0);
            }

            .main {
                width: 100%;
                margin-left: 0;
            }

            .topbar {
                padding: 0 22px;
            }

            .mobile-menu {
                display: block;
            }

            .content {
                padding: 25px 20px 35px;
            }
        }

        @media (max-width: 650px) {
            .topbar-title h1 {
                font-size: 18px;
            }

            .topbar-title p {
                font-size: 10px;
            }

            .topbar-user {
                display: none;
            }

            .topbar-logo {
                width: 42px;
                height: 42px;
            }

            .welcome-content {
                padding: 30px 24px;
            }

            .welcome-content h2 {
                font-size: 25px;
            }

            .summary-grid {
                grid-template-columns: 1fr;
            }

            .filter-panel {
                grid-template-columns: 1fr;
            }

            .filter-button {
                width: 100%;
            }

            .section-header {
                padding: 17px;
            }

            th,
            td {
                padding-left: 12px;
                padding-right: 12px;
            }
        }
    

        /* School Administrator blueprint: dark application chrome */
        .sidebar-user strong { color: var(--heading); }
        .sidebar-user span { color: var(--muted); }
        .topbar-user strong { color: #ffffff; }
        .topbar-user span { color: #a9bdcf; }
        .nav-link:hover { background: #173f61; color: #ffffff; }
        .nav-link.active { background: #1769a5; color: #ffffff; }
        .nav-group-title { color: #d6e2ec; }
        .nav-submenu { border-left-color: #31536d; }
        .nav-submenu a { color: #9eb4c7; }
        .nav-submenu a:hover { color: #ffffff; }
        .logout-link { background: #fff4f4; color: #c52b2b; }
        .logout-link:hover { background: #ffe8e8; }


        /* ============================================================
           SCHOOL ADMINISTRATOR BLUEPRINT OVERRIDES
           Academic Officer content remains unchanged.
        ============================================================ */
        .sidebar {
            width: 272px;
            background: #143754;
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

        .sidebar-user {
            background: #f7fafc;
            border-color: #dbe5ee;
        }
        .sidebar-user strong { color: var(--heading); }
        .sidebar-user span { color: var(--muted); }

        .main {
            width: calc(100% - 272px);
            margin-left: 272px;
        }

        .topbar {
            min-height: 98px;
            padding: 0 34px;
            background: #143754;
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

        .topbar-user strong { color: #ffffff; }
        .topbar-user span { color: #a9bdcf; }

        .content {
            padding: 36px 34px 44px;
        }

        .welcome-card {
            min-height: 350px;
            border-radius: 18px;
        }

        /* The school-admin blueprint uses clean metric cards without icons. */
        .summary-grid {
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 18px;
            margin-top: 21px;
        }

        .summary-card {
            min-height: 122px;
            display: block;
            padding: 21px;
            border-radius: 13px;
            box-shadow: 0 6px 20px rgba(28,61,88,.055);
        }

        .summary-icon {
            display: none;
        }

        .summary-card h3 {
            color: #8995a7;
            font-size: 10px;
            letter-spacing: .75px;
        }

        .summary-card .number {
            margin-top: 8px;
            color: var(--navy);
            font-size: 27px;
        }

        .summary-card p {
            margin-top: 5px;
            color: var(--muted);
            font-size: 10px;
        }

        .section-card {
            margin-top: 21px;
            border-radius: 14px;
        }

        @media (max-width: 1200px) {
            .summary-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }

        @media (max-width: 760px) {
            .sidebar { width: 0; border: 0; }
            .main { width: 100%; margin-left: 0; }
            .topbar { padding: 0 18px; }
            .topbar-title { position: static; transform: none; text-align: left; }
            .topbar-title h1 { font-size: 18px; }
            .content { padding: 22px 16px 32px; }
            .summary-grid { grid-template-columns: 1fr; }
        }
</style>
</head>

<body>

<div class="app">

    <!-- ============================================================
         SIDEBAR
    ============================================================= -->

    <aside class="sidebar" id="sidebar">

        <div class="sidebar-brand">

            <img
                src="../assets/images/srms-logo.png"
                alt="SRMS Logo"
            >

            <div class="sidebar-brand-text">

                <strong>SRMS</strong>

                <span>
                    Academic Officer portal
                </span>

            </div>

        </div>


        <nav class="sidebar-nav">

            <div class="nav-label">
                Main Menu
            </div>


            <a
                href="#dashboard"
                class="nav-link active"
            >
                <span class="nav-icon">⌂</span>
                <span>Dashboard</span>
            </a>


            <a
                href="classes.php" class="nav-link">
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
                href="#examinations"
                class="nav-link"
            >
                <span class="nav-icon">✎</span>
                <span>Examinations</span>
            </a>


            <a
                href="#published-results"
                class="nav-link"
            >
                <span class="nav-icon">▤</span>
                <span>Published Results</span>
            </a>


            <a
                href="#statistics"
                class="nav-link"
            >
                <span class="nav-icon">▥</span>
                <span>Statistics</span>
            </a>

        </nav>


        <div class="sidebar-bottom">

            <div class="sidebar-user">

                <strong>
                    <?php echo e($full_name); ?>
                </strong>

                <span>
                    <?php echo e($role_name); ?>
                </span>

            </div>


            <a
                href="../auth/logout.php"
                class="logout-link"
            >
                Logout
            </a>

        </div>

    </aside>


    <!-- ============================================================
         MAIN
    ============================================================= -->

    <div class="main">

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


        <main class="content" id="dashboard">

            <!-- ====================================================
                 WELCOME
            ===================================================== -->

            <section class="welcome-card">

                <div class="welcome-content">

                    <span class="welcome-label">
                        ACADEMIC OFFICER WORKSPACE
                    </span>


                    <h2>
                        Welcome back,
                        <span>
                            <?php echo e($first_name ?: $full_name); ?>!
                        </span>
                    </h2>


                    <p>
                        Manage classes, teacher subject assignments,
                        examination review, approval and publication
                        from one place.
                    </p>


                    <div class="officer-meta">

                        <span class="meta-item">
                            School:
                            <strong>
                                <?php echo e($school_name); ?>
                            </strong>
                        </span>


                        <span class="meta-item">
                            Role:
                            <strong>
                                <?php echo e($role_name); ?>
                            </strong>
                        </span>

                    </div>

                </div>


                <div class="welcome-image">

                    <img
                        src="../assets/images/academic-officer-dashboard.jpg"
                        alt="Academic officer working with students"
                    >

                </div>

            </section>


            <!-- ====================================================
                 SUMMARY
            ===================================================== -->

            <section
                class="summary-grid"
                id="statistics"
            >

                <div class="summary-card">

                    <div class="summary-icon">
                        ▦
                    </div>

                    <div>

                        <h3>
                            Classes
                        </h3>

                        <div class="number">
                            <?php echo $total_classes; ?>
                        </div>

                        <p>
                            Classes in your school
                        </p>

                    </div>

                </div>


                <div class="summary-card">

                    <div class="summary-icon">
                        ♙
                    </div>

                    <div>

                        <h3>
                            Teachers
                        </h3>

                        <div class="number">
                            <?php echo $total_teachers; ?>
                        </div>

                        <p>
                            Active assigned teachers
                        </p>

                    </div>

                </div>


                <div class="summary-card">

                    <div class="summary-icon">
                        !
                    </div>

                    <div>

                        <h3>
                            Pending Review
                        </h3>

                        <div class="number">
                            <?php echo $school_submitted; ?>
                        </div>

                        <p>
                            Submitted examinations
                        </p>

                    </div>

                </div>


                <div class="summary-card">

                    <div class="summary-icon">
                        ✓
                    </div>

                    <div>

                        <h3>
                            Approved
                        </h3>

                        <div class="number">
                            <?php echo $school_approved; ?>
                        </div>

                        <p>
                            Ready for publication
                        </p>

                    </div>

                </div>


                <div class="summary-card">

                    <div class="summary-icon">
                        ●
                    </div>

                    <div>

                        <h3>
                            Published
                        </h3>

                        <div class="number">
                            <?php echo $school_published; ?>
                        </div>

                        <p>
                            Published examinations
                        </p>

                    </div>

                </div>

            </section>


            <!-- ====================================================
                 CLASSES
            ===================================================== -->

            <section
                class="section-card"
                id="classes"
            >

                <div class="section-header">

                    <div>

                        <h2>
                            Classes
                        </h2>

                        <p>
                            Select a class to focus on its examination
                            and result workflow.
                        </p>

                    </div>

                </div>


                <div class="filter-panel">

                    <form
                        method="GET"
                        action=""
                        style="display: contents;"
                    >

                        <div class="filter-group">

                            <label for="class_id">
                                Select Class
                            </label>

                            <select
                                name="class_id"
                                id="class_id"
                            >

                                <option value="0">
                                    All Classes
                                </option>

                                <?php foreach ($classes as $class): ?>

                                    <option
                                        value="<?php echo (int)$class["class_id"]; ?>"
                                        <?php
                                        echo
                                            $selected_class_id ===
                                            (int)$class["class_id"]
                                                ? "selected"
                                                : "";
                                        ?>
                                    >

                                        <?php
                                        echo e(
                                            $class["class_name"]
                                        );

                                        if (!empty($class["stream"])) {
                                            echo " · Stream " .
                                                e($class["stream"]);
                                        }
                                        ?>

                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>


                        <div class="filter-group">

                            <label for="status">
                                Examination Status
                            </label>

                            <select
                                name="status"
                                id="status"
                            >

                                <option
                                    value="ALL"
                                    <?php
                                    echo $selected_status === "ALL"
                                        ? "selected"
                                        : "";
                                    ?>
                                >
                                    All Examinations
                                </option>

                                <option
                                    value="SUBMITTED"
                                    <?php
                                    echo $selected_status === "SUBMITTED"
                                        ? "selected"
                                        : "";
                                    ?>
                                >
                                    Submitted
                                </option>

                                <option
                                    value="APPROVED"
                                    <?php
                                    echo $selected_status === "APPROVED"
                                        ? "selected"
                                        : "";
                                    ?>
                                >
                                    Approved
                                </option>

                                <option
                                    value="PUBLISHED"
                                    <?php
                                    echo $selected_status === "PUBLISHED"
                                        ? "selected"
                                        : "";
                                    ?>
                                >
                                    Published
                                </option>

                            </select>

                        </div>


                        <button
                            type="submit"
                            class="filter-button"
                        >
                            Apply Filter
                        </button>

                    </form>

                </div>

            </section>


            <!-- ====================================================
                 TEACHER ASSIGNMENTS
            ===================================================== -->

            <section
                class="section-card"
                id="teacher-assignments"
            >

                <div class="section-header">

                    <div>

                        <h2>
                            Teacher Subject Assignments
                        </h2>

                        <p>
                            Review active class and subject assignments
                            for teachers within your school.
                        </p>

                    </div>

                    <a
                        href="teacher_assignments.php"
                        class="btn btn-primary assignment-manage-button"
                    >
                        Manage Assignments
                    </a>

                </div>


                <?php if (!empty($teacher_assignment_groups)): ?>

                    <div class="table-wrap">

                        <table class="assignment-summary-table">

                            <thead>

                                <tr>
                                    <th>Teacher</th>
                                    <th>Classes</th>
                                    <th>Subjects</th>
                                    <th>Assignments</th>
                                    <th>Action</th>
                                </tr>

                            </thead>


                            <tbody>

                            <?php foreach ($teacher_assignment_groups as $teacher_key => $teacher_group): ?>

                                <tr
                                    class="teacher-summary-row"
                                    data-assignment-teacher="<?php echo e($teacher_key); ?>"
                                >

                                    <td>

                                        <div class="teacher-summary-main">

                                            <button
                                                type="button"
                                                class="assignment-toggle"
                                                data-assignment-toggle="<?php echo e($teacher_key); ?>"
                                                aria-expanded="false"
                                                aria-label="Show assignments for <?php echo e($teacher_group["teacher_name"]); ?>"
                                            >
                                                ›
                                            </button>

                                            <div>
                                                <span class="primary-cell">
                                                    <?php echo e($teacher_group["teacher_name"]); ?>
                                                </span>

                                                <span class="assignment-count">
                                                    Active teacher assignment profile
                                                </span>
                                            </div>

                                        </div>

                                    </td>


                                    <td>
                                        <span class="primary-cell">
                                            <?php echo count($teacher_group["classes"]); ?>
                                        </span>

                                        <span class="secondary-cell">
                                            Assigned classes
                                        </span>
                                    </td>


                                    <td>
                                        <span class="primary-cell">
                                            <?php echo count($teacher_group["subjects"]); ?>
                                        </span>

                                        <span class="secondary-cell">
                                            Assigned subjects
                                        </span>
                                    </td>


                                    <td>
                                        <span class="primary-cell">
                                            <?php echo count($teacher_group["assignments"]); ?>
                                        </span>

                                        <span class="secondary-cell">
                                            Active assignments
                                        </span>
                                    </td>


                                    <td>
                                        <button
                                            type="button"
                                            class="btn btn-secondary"
                                            data-assignment-toggle="<?php echo e($teacher_key); ?>"
                                        >
                                            View Details
                                        </button>
                                    </td>

                                </tr>


                                <tr
                                    class="assignment-detail-row"
                                    id="assignment-details-<?php echo e($teacher_key); ?>"
                                >

                                    <td
                                        colspan="5"
                                        class="assignment-detail-cell"
                                    >

                                        <div class="assignment-details">

                                            <div class="assignment-details-heading">
                                                Class and subject assignments for
                                                <?php echo e($teacher_group["teacher_name"]); ?>
                                            </div>

                                            <div class="table-wrap">

                                                <table class="assignment-details-table">

                                                    <thead>

                                                        <tr>
                                                            <th>Class</th>
                                                            <th>Subject</th>
                                                            <th>Status</th>
                                                        </tr>

                                                    </thead>


                                                    <tbody>

                                                    <?php foreach ($teacher_group["assignments"] as $assignment): ?>

                                                        <tr>

                                                            <td>

                                                                <span class="primary-cell">
                                                                    <?php echo e($assignment["class_name"]); ?>
                                                                </span>

                                                                <span class="secondary-cell">
                                                                    <?php
                                                                    echo "Level " .
                                                                        e($assignment["level_number"]);

                                                                    if (!empty($assignment["stream"])) {
                                                                        echo " · Stream " .
                                                                            e($assignment["stream"]);
                                                                    }
                                                                    ?>
                                                                </span>

                                                            </td>


                                                            <td>

                                                                <span class="primary-cell">
                                                                    <?php echo e($assignment["subject_name"]); ?>
                                                                </span>

                                                                <span class="secondary-cell">
                                                                    <?php echo e($assignment["subject_code"]); ?>
                                                                </span>

                                                            </td>


                                                            <td>

                                                                <span class="badge badge-published">
                                                                    Active
                                                                </span>

                                                            </td>

                                                        </tr>

                                                    <?php endforeach; ?>

                                                    </tbody>

                                                </table>

                                            </div>

                                        </div>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php else: ?>

                    <div class="empty-state">

                        <div class="empty-state-icon">
                            ♙
                        </div>

                        <h3>
                            No active teacher assignments
                        </h3>

                        <p>
                            No active teacher subject assignments
                            are currently recorded for this school.
                        </p>

                    </div>

                <?php endif; ?>

            </section>


            <!-- ====================================================
                 EXAMINATIONS
            ===================================================== -->

            <section
                class="section-card"
                id="examinations"
            >

                <div class="section-header">

    <div>

        <h2>
            Examination Workflow
        </h2>

        <p>
            Review submitted examinations, publish
            approved examinations and view published
            results.
        </p>

    </div>

    <a
        href="create_examination.php"
        class="create-examination-button"
    >
        + Create Examination
    </a>

</div>


                <?php if (!empty($examinations)): ?>

                    <div class="table-wrap">

                        <table>

                            <thead>

                                <tr>
                                    <th>Examination</th>
                                    <th>Class</th>
                                    <th>Subject</th>
                                    <th>Status</th>
                                    <th>Candidates</th>
                                    <th>Results</th>
                                    <th>Action</th>
                                </tr>

                            </thead>


                            <tbody>

                            <?php foreach ($examinations as $exam): ?>

                                <tr>

                                    <td>

                                        <span class="primary-cell">
                                            <?php
                                            echo e(
                                                $exam["period_name"]
                                            );
                                            ?>
                                        </span>

                                        <span class="secondary-cell">
                                            <?php
                                            echo e(
                                                $exam["examination_type"]
                                            );
                                            ?>
                                        </span>

                                    </td>


                                    <td>

                                        <span class="primary-cell">
                                            <?php
                                            echo e(
                                                $exam["class_name"]
                                            );
                                            ?>
                                        </span>

                                        <span class="secondary-cell">

                                            <?php
                                            echo "Level " .
                                                e(
                                                    $exam["level_number"]
                                                );

                                            if (!empty($exam["stream"])) {
                                                echo " · Stream " .
                                                    e(
                                                        $exam["stream"]
                                                    );
                                            }
                                            ?>

                                        </span>

                                    </td>


                                    <td>

                                        <span class="primary-cell">
                                            <?php
                                            echo e(
                                                $exam["subject_name"]
                                            );
                                            ?>
                                        </span>

                                        <span class="secondary-cell">
                                            <?php
                                            echo e(
                                                $exam["subject_code"]
                                            );
                                            ?>
                                        </span>

                                    </td>


                                    <td>

                                        <span class="badge <?php
                                            echo e(
                                                status_class(
                                                    $exam["status"]
                                                )
                                            );
                                        ?>">

                                            <?php
                                            echo e(
                                                status_label(
                                                    $exam["status"]
                                                )
                                            );
                                            ?>

                                        </span>

                                    </td>


                                    <td>
                                        <?php
                                        echo e(
                                            $exam["total_candidates"]
                                        );
                                        ?>
                                    </td>


                                    <td>
                                        <?php
                                        echo e(
                                            $exam["total_results"]
                                        );
                                        ?>
                                    </td>


                                    <td>

                                        <div class="action-stack">

                                            <?php if (
                                                $exam["status"] === "SUBMITTED"
                                            ): ?>

                                                <a
                                                    href="review_results.php?examination_id=<?php
                                                        echo (int)
                                                            $exam["examination_id"];
                                                    ?>"
                                                    class="btn btn-primary"
                                                >
                                                    Review
                                                </a>

                                            <?php elseif (
                                                $exam["status"] === "APPROVED"
                                            ): ?>

                                                <a
                                                    href="review_results.php?examination_id=<?php
                                                        echo (int)
                                                            $exam["examination_id"];
                                                    ?>"
                                                    class="btn btn-success"
                                                >
                                                    Publish
                                                </a>

                                            <?php else: ?>

                                                <a
                                                    href="review_results.php?examination_id=<?php
                                                        echo (int)
                                                            $exam["examination_id"];
                                                    ?>"
                                                    class="btn btn-secondary"
                                                >
                                                    View
                                                </a>

                                            <?php endif; ?>

                                        </div>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php else: ?>

                    <div class="empty-state">

                        <div class="empty-state-icon">
                            ✎
                        </div>

                        <h3>
                            No examinations match the selected filters
                        </h3>

                        <p>
                            Try another class or examination status.
                            Submitted, approved and published examinations
                            within your school will appear here.
                        </p>

                    </div>

                <?php endif; ?>

            </section>


            <!-- ====================================================
                 PUBLISHED RESULTS
            ===================================================== -->

            <section
                class="section-card"
                id="published-results"
            >

                <div class="section-header">

                    <div>

                        <h2>
                            Published Results
                        </h2>

                        <p>
                            Published examinations available within
                            your school.
                        </p>

                    </div>


                    <a
                        href="?status=PUBLISHED#examinations"
                        class="btn btn-secondary"
                    >
                        View Published
                    </a>

                </div>

            </section>


            <footer class="footer">

                <span>
                    &copy;
                    <?php echo date("Y"); ?>
                    Student Results Management System
                </span>

            </footer>

        </main>

    </div>

</div>


<script>

    const mobileMenu =
        document.getElementById("mobileMenu");

    const sidebar =
        document.getElementById("sidebar");

    if (mobileMenu && sidebar) {

        mobileMenu.addEventListener(
            "click",
            function () {
                sidebar.classList.toggle("open");
            }
        );

    }


    document
        .querySelectorAll(".nav-link")
        .forEach(function (link) {

            link.addEventListener(
                "click",
                function () {

                    if (window.innerWidth <= 850) {

                        sidebar.classList.remove("open");

                    }

                }
            );

        });


    function updateActiveNavigation() {

        const hash =
            window.location.hash;

        document
            .querySelectorAll(".nav-link")
            .forEach(function (link) {

                link.classList.remove("active");

            });


        const activeLink =
            document.querySelector(
                '.nav-link[href="' +
                (hash || "#dashboard") +
                '"]'
            );


        if (activeLink) {

            activeLink.classList.add("active");

        } else {

            const dashboardLink =
                document.querySelector(
                    '.nav-link[href="#dashboard"]'
                );

            if (dashboardLink) {
                dashboardLink.classList.add("active");
            }

        }

    }


    window.addEventListener(
        "hashchange",
        updateActiveNavigation
    );


    updateActiveNavigation();


    /*
     * Teacher assignment details
     * ---------------------------------------
     * Expand/collapse the assignments belonging
     * to a selected teacher.
     */
    const assignmentToggles =
        document.querySelectorAll("[data-assignment-toggle]");

    assignmentToggles.forEach(function (toggle) {

        toggle.addEventListener("click", function (event) {

            event.stopPropagation();

            const teacherKey =
                toggle.getAttribute("data-assignment-toggle");

            const detailRow =
                document.getElementById(
                    "assignment-details-" + teacherKey
                );

            if (!detailRow) {
                return;
            }

            const isOpen =
                detailRow.classList.contains("open");

            document
                .querySelectorAll(".assignment-detail-row.open")
                .forEach(function (row) {
                    row.classList.remove("open");
                });

            document
                .querySelectorAll(".assignment-toggle.open")
                .forEach(function (button) {
                    button.classList.remove("open");
                    button.setAttribute("aria-expanded", "false");
                });

            if (!isOpen) {

                detailRow.classList.add("open");

                document
                    .querySelectorAll(
                        '[data-assignment-toggle="' +
                        teacherKey +
                        '"]'
                    )
                    .forEach(function (button) {
                        button.classList.add("open");
                        button.setAttribute("aria-expanded", "true");
                    });

            }

        });

    });


    document
        .querySelectorAll(".teacher-summary-row")
        .forEach(function (row) {

            row.addEventListener("click", function () {

                const teacherKey =
                    row.getAttribute("data-assignment-teacher");

                const primaryToggle =
                    document.querySelector(
                        '.assignment-toggle[data-assignment-toggle="' +
                        teacherKey +
                        '"]'
                    );

                if (primaryToggle) {
                    primaryToggle.click();
                }

            });

        });

</script>

</body>

</html>
