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

if (($_SESSION["role_code"] ?? "") !== "TEACHER") {
    http_response_code(403);
    die("Access denied.");
}

$user_id = (int)($_SESSION["user_id"] ?? 0);

$first_name = $_SESSION["first_name"] ?? "";
$middle_name = $_SESSION["middle_name"] ?? "";
$last_name = $_SESSION["last_name"] ?? "";
$role_name = $_SESSION["role_name"] ?? "Teacher";

$full_name = trim(
    $first_name . " " .
    ($middle_name !== "" ? $middle_name . " " : "") .
    $last_name
);

if ($full_name === "") {
    $full_name = $_SESSION["username"] ?? "Teacher";
}


/*
|--------------------------------------------------------------------------
| Get teacher's assigned classes and subjects
|--------------------------------------------------------------------------
|
| A teacher only sees ACTIVE assignments belonging to their own account.
| The assignment is the source of truth for the teacher's authorized
| class + subject combinations.
|--------------------------------------------------------------------------
*/
$assignmentStmt = $pdo->prepare("
    SELECT
        ta.class_id,
        ta.subject_id,
        c.class_name,
        c.level_number,
        c.stream,
        s.subject_code,
        s.subject_name,
        sch.school_name
    FROM teacher_assignments ta

    JOIN classes c
        ON ta.class_id = c.class_id

    JOIN subjects s
        ON ta.subject_id = s.subject_id

    JOIN schools sch
        ON c.school_id = sch.school_id

    WHERE ta.teacher_user_id = ?
      AND ta.assignment_status = 'ACTIVE'

    ORDER BY
        c.level_number,
        c.class_name,
        s.subject_name
");

$assignmentStmt->execute([$user_id]);
$assignments = $assignmentStmt->fetchAll(PDO::FETCH_ASSOC);


/*
|--------------------------------------------------------------------------
| Dashboard summary values
|--------------------------------------------------------------------------
*/
$assigned_class_ids = [];
$assigned_subject_ids = [];

foreach ($assignments as $assignment) {
    $assigned_class_ids[(int)$assignment["class_id"]] = true;
    $assigned_subject_ids[(int)$assignment["subject_id"]] = true;
}

$total_classes = count($assigned_class_ids);
$total_subjects = count($assigned_subject_ids);


/*
|--------------------------------------------------------------------------
| Get examinations relevant to this teacher
|--------------------------------------------------------------------------
|
| Only examinations whose class + subject match an ACTIVE teacher
| assignment are returned.
|
| DRAFT examinations are not displayed to the teacher because they are
| not yet available for the teacher's results workflow.
|--------------------------------------------------------------------------
*/
$examStmt = $pdo->prepare("
    SELECT DISTINCT
        e.examination_id,
        e.status,
        e.examination_type,
        e.created_at,

        ep.period_name,

        c.class_id,
        c.class_name,

        s.subject_id,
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

    JOIN teacher_assignments ta
        ON ta.class_id = cs.class_id
       AND ta.subject_id = cs.subject_id

    LEFT JOIN examination_candidates ec
        ON e.examination_id = ec.examination_id

    LEFT JOIN results r
        ON r.examination_id = e.examination_id
       AND r.student_id = ec.student_id

    WHERE ta.teacher_user_id = ?
      AND ta.assignment_status = 'ACTIVE'
      AND e.status IN (
          'IN_PROGRESS',
          'SUBMITTED',
          'APPROVED',
          'PUBLISHED'
      )

    GROUP BY
        e.examination_id,
        e.status,
        e.examination_type,
        e.created_at,
        ep.period_name,
        c.class_id,
        c.class_name,
        s.subject_id,
        s.subject_code,
        s.subject_name

    ORDER BY
        CASE e.status
            WHEN 'IN_PROGRESS' THEN 1
            WHEN 'SUBMITTED' THEN 2
            WHEN 'APPROVED' THEN 3
            WHEN 'PUBLISHED' THEN 4
            ELSE 5
        END,
        e.examination_id DESC
");

$examStmt->execute([$user_id]);
$examinations = $examStmt->fetchAll(PDO::FETCH_ASSOC);


/*
|--------------------------------------------------------------------------
| Calculate dashboard examination statistics
|--------------------------------------------------------------------------
*/
$active_exams = 0;
$submitted_exams = 0;
$published_exams = 0;

foreach ($examinations as $exam) {

    if ($exam["status"] === "IN_PROGRESS") {
        $active_exams++;
    }

    if ($exam["status"] === "SUBMITTED") {
        $submitted_exams++;
    }

    if ($exam["status"] === "PUBLISHED") {
        $published_exams++;
    }
}


/*
|--------------------------------------------------------------------------
| Get school name from the teacher's active assignments
|--------------------------------------------------------------------------
*/
$school_name = "";

if (!empty($assignments)) {
    $school_name = $assignments[0]["school_name"];
}


/*
|--------------------------------------------------------------------------
| Helper functions
|--------------------------------------------------------------------------
*/
function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

function status_class(string $status): string
{
    switch ($status) {
        case "IN_PROGRESS":
            return "badge-progress";

        case "SUBMITTED":
            return "badge-submitted";

        case "APPROVED":
            return "badge-approved";

        case "PUBLISHED":
            return "badge-published";

        default:
            return "badge-default";
    }
}

function status_label(string $status): string
{
    switch ($status) {
        case "IN_PROGRESS":
            return "In Progress";

        case "SUBMITTED":
            return "Submitted";

        case "APPROVED":
            return "Approved";

        case "PUBLISHED":
            return "Published";

        default:
            return ucwords(strtolower(str_replace("_", " ", $status)));
    }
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

    <title>Teacher Dashboard | Student Results Management System</title>

    <style>

        :root {
            --blue: #0876d1;
            --blue-dark: #0667b7;
            --blue-soft: #edf6ff;

            --gold: #efa900;
            --gold-soft: #fff7df;

            --navy: #25344a;
            --heading: #4d5868;
            --text: #687385;
            --muted: #98a2b1;

            --white: #ffffff;
            --page: #f7f9fc;

            --border: #e1e7ee;

            --success: #16794c;
            --success-bg: #ecf9f2;

            --warning: #9a6700;
            --warning-bg: #fff8df;

            --purple: #6851a8;
            --purple-bg: #f3f0fb;

            --shadow: 0 8px 25px rgba(32, 70, 105, 0.08);
        }


        /* ============================================================
           RESET
        ============================================================ */

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        html,
        body {
            min-height: 100%;
        }

        body {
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
        }


        /* ============================================================
           APP LAYOUT
        ============================================================ */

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

            background: #ffffff;

            border-right: 1px solid var(--border);

            z-index: 20;
        }

        .sidebar-brand {
            min-height: 92px;

            display: flex;
            align-items: center;

            gap: 12px;

            padding: 18px 20px;

            border-bottom: 2px solid var(--blue);
        }

        .sidebar-brand img {
            width: 51px;
            height: 51px;

            object-fit: contain;
        }

        .sidebar-brand-text {
            line-height: 1.15;
        }

        .sidebar-brand-text strong {
            display: block;

            color: var(--navy);

            font-size: 15px;
            font-weight: 800;
        }

        .sidebar-brand-text span {
            display: block;

            margin-top: 4px;

            color: var(--muted);

            font-size: 10px;
            font-weight: 600;

            letter-spacing: 0.5px;
        }

        .sidebar-nav {
            padding: 25px 14px;
        }

        .nav-label {
            padding: 0 12px 11px;

            color: #a1a9b6;

            font-size: 10px;
            font-weight: 700;

            letter-spacing: 1.1px;
            text-transform: uppercase;
        }

        .nav-link {
            display: flex;
            align-items: center;

            gap: 12px;

            min-height: 46px;

            margin-bottom: 7px;

            padding: 0 13px;

            border-radius: 8px;

            color: #657184;

            font-size: 14px;
            font-weight: 600;

            transition:
                background 0.2s ease,
                color 0.2s ease;
        }

        .nav-link:hover {
            background: #f2f7fc;
            color: var(--blue);
        }

        .nav-link.active {
            background: var(--blue-soft);
            color: var(--blue);
        }

        .nav-icon {
            width: 22px;

            text-align: center;

            font-size: 17px;
        }

        .sidebar-bottom {
            margin-top: auto;

            padding: 15px 14px 20px;
        }

        .sidebar-user {
            padding: 13px;

            margin-bottom: 10px;

            border-radius: 9px;

            background: #f7f9fc;

            border: 1px solid var(--border);
        }

        .sidebar-user strong {
            display: block;

            color: var(--heading);

            font-size: 13px;

            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .sidebar-user span {
            display: block;

            margin-top: 4px;

            color: var(--muted);

            font-size: 11px;
        }

        .logout-link {
            display: flex;
            align-items: center;
            justify-content: center;

            min-height: 42px;

            border-radius: 8px;

            color: #b42318;
            background: #fff5f5;

            font-size: 13px;
            font-weight: 600;
        }

        .logout-link:hover {
            background: #ffeded;
        }


        /* ============================================================
           MAIN AREA
        ============================================================ */

        .main {
            width: calc(100% - 250px);

            margin-left: 250px;

            min-height: 100vh;
        }


        /* ============================================================
           TOP HEADER
        ============================================================ */

        .topbar {
            min-height: 78px;

            display: flex;
            align-items: center;
            justify-content: space-between;

            padding: 0 34px;

            background: #eef6fd;

            border-bottom: 2px solid #0876d1;

            position: sticky;
            top: 0;

            z-index: 10;
        }

        .topbar-title h1 {
            color: var(--navy);

            font-size: 20px;
            font-weight: 700;

            line-height: 1.3;
        }

        .topbar-title p {
            margin-top: 3px;

            color: var(--muted);

            font-size: 12px;
        }

        .topbar-right {
            display: flex;
            align-items: center;

            gap: 12px;
        }

        .topbar-user {
            text-align: right;
        }

        .topbar-user strong {
            display: block;

            color: var(--heading);

            font-size: 13px;
        }

        .topbar-user span {
            display: block;

            margin-top: 2px;

            color: var(--muted);

            font-size: 11px;
        }

        .topbar-logo {
            width: 45px;
            height: 45px;

            object-fit: contain;
        }


        /* ============================================================
           CONTENT
        ============================================================ */

        .content {
            max-width: 1450px;

            margin: 0 auto;

            padding: 32px 34px 40px;
        }


        /* ============================================================
           WELCOME BANNER
        ============================================================ */

        .welcome-card {
            min-height: 255px;

            display: grid;
            grid-template-columns: minmax(0, 1fr) 410px;

            overflow: hidden;

            margin-bottom: 25px;

            border: 1px solid #dce7f0;
            border-radius: 15px;

            background:
                linear-gradient(
                    110deg,
                    #ffffff 0%,
                    #ffffff 62%,
                    #f3f8fc 100%
                );

            box-shadow: var(--shadow);
        }

        .welcome-content {
            display: flex;
            flex-direction: column;
            justify-content: center;

            padding: 32px 38px;
        }

        .welcome-label {
            display: inline-flex;
            align-items: center;

            width: fit-content;

            margin-bottom: 12px;
            padding: 6px 11px;

            border-radius: 20px;

            color: var(--blue);

            background: var(--blue-soft);

            font-size: 11px;
            font-weight: 700;

            letter-spacing: 0.4px;
        }

        .welcome-content h2 {
            color: var(--navy);

            font-size: 30px;
            line-height: 1.25;

            font-weight: 700;
        }

        .welcome-content h2 span {
            color: var(--blue);
        }

        .welcome-content p {
            max-width: 620px;

            margin-top: 11px;

            color: var(--text);

            font-size: 14px;
            line-height: 1.7;
        }

        .teacher-meta {
            display: flex;
            flex-wrap: wrap;

            gap: 10px;

            margin-top: 20px;
        }

        .meta-item {
            padding: 7px 11px;

            border: 1px solid var(--border);

            border-radius: 6px;

            background: #ffffff;

            color: #667286;

            font-size: 11px;
            font-weight: 600;
        }

        .meta-item strong {
            color: var(--heading);
        }

        .welcome-image {
            min-height: 255px;

            overflow: hidden;

            position: relative;
        }

        .welcome-image::before {
            content: "";

            position: absolute;
            inset: 0;

            background:
                linear-gradient(
                    90deg,
                    rgba(255,255,255,0.78) 0%,
                    rgba(255,255,255,0.08) 38%,
                    rgba(255,255,255,0) 100%
                );

            z-index: 1;
        }

        .welcome-image img {
            width: 100%;
            height: 100%;

            display: block;

            object-fit: cover;
            object-position: center 35%;
        }


        /* ============================================================
           SUMMARY CARDS
        ============================================================ */

        .summary-grid {
            display: grid;

            grid-template-columns:
                repeat(3, minmax(0, 1fr));

            gap: 18px;

            margin-bottom: 25px;
        }

        .summary-card {
            min-height: 112px;

            display: flex;
            align-items: center;

            gap: 16px;

            padding: 20px;

            border: 1px solid var(--border);
            border-radius: 11px;

            background: #ffffff;

            box-shadow: 0 5px 18px rgba(32, 70, 105, 0.05);
        }

        .summary-icon {
            width: 50px;
            height: 50px;

            flex: 0 0 50px;

            display: flex;
            align-items: center;
            justify-content: center;

            border-radius: 10px;

            background: var(--blue-soft);

            color: var(--blue);

            font-size: 22px;
        }

        .summary-card:nth-child(2) .summary-icon {
            background: var(--gold-soft);
            color: #bd7d00;
        }

        .summary-card:nth-child(3) .summary-icon {
            background: var(--purple-bg);
            color: var(--purple);
        }

        .summary-card h3 {
            color: var(--muted);

            font-size: 11px;
            font-weight: 700;

            text-transform: uppercase;
            letter-spacing: 0.7px;
        }

        .summary-card .number {
            margin-top: 4px;

            color: var(--navy);

            font-size: 26px;
            line-height: 1.1;

            font-weight: 700;
        }

        .summary-card p {
            margin-top: 3px;

            color: #8d97a6;

            font-size: 11px;
        }


        /* ============================================================
           SECTION CARD
        ============================================================ */

        .section-card {
            margin-bottom: 25px;

            border: 1px solid var(--border);
            border-radius: 11px;

            background: #ffffff;

            box-shadow: 0 5px 18px rgba(32, 70, 105, 0.05);

            overflow: hidden;
        }

        .section-header {
            min-height: 74px;

            display: flex;
            align-items: center;
            justify-content: space-between;

            padding: 18px 22px;

            border-bottom: 1px solid var(--border);
        }

        .section-header h2 {
            color: var(--navy);

            font-size: 18px;
            font-weight: 700;
        }

        .section-header p {
            margin-top: 4px;

            color: var(--muted);

            font-size: 12px;
        }

        .section-body {
            padding: 0;
        }


        /* ============================================================
           TABLE
        ============================================================ */

        .table-wrap {
            width: 100%;

            overflow-x: auto;
        }

        table {
            width: 100%;

            border-collapse: collapse;
        }

        th {
            padding: 13px 18px;

            background: #f8fafc;

            border-bottom: 1px solid var(--border);

            color: #7a8595;

            font-size: 10px;
            font-weight: 700;

            text-align: left;
            text-transform: uppercase;
            letter-spacing: 0.65px;

            white-space: nowrap;
        }

        td {
            padding: 14px 18px;

            border-bottom: 1px solid #edf1f5;

            color: #657184;

            font-size: 13px;

            vertical-align: middle;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        tbody tr:hover {
            background: #fbfdff;
        }

        .primary-cell {
            color: var(--heading);
            font-weight: 600;
        }

        .secondary-cell {
            display: block;

            margin-top: 3px;

            color: var(--muted);

            font-size: 10.5px;
        }


        /* ============================================================
           BADGES
        ============================================================ */

        .badge {
            display: inline-flex;
            align-items: center;

            min-height: 25px;

            padding: 0 9px;

            border-radius: 20px;

            font-size: 10px;
            font-weight: 700;
        }

        .badge-progress {
            background: var(--blue-soft);
            color: var(--blue);
        }

        .badge-submitted {
            background: var(--warning-bg);
            color: var(--warning);
        }

        .badge-approved {
            background: var(--purple-bg);
            color: var(--purple);
        }

        .badge-published {
            background: var(--success-bg);
            color: var(--success);
        }

        .badge-default {
            background: #f1f3f6;
            color: #6b7280;
        }


        /* ============================================================
           ACTION BUTTONS
        ============================================================ */

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;

            min-height: 34px;

            padding: 0 12px;

            border-radius: 6px;

            font-size: 11px;
            font-weight: 600;

            white-space: nowrap;

            transition:
                background 0.2s ease,
                color 0.2s ease;
        }

        .btn-primary {
            background: var(--blue);
            color: #ffffff;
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


        .exam-filter-status {
            padding: 6px 11px;
            border-radius: 20px;
            background: var(--blue-soft);
            color: var(--blue);
            font-size: 10.5px;
            font-weight: 600;
            white-space: nowrap;
        }


        .exam-filter-status {
            padding: 6px 11px;
            border-radius: 20px;
            background: var(--blue-soft);
            color: var(--blue);
            font-size: 10.5px;
            font-weight: 600;
            white-space: nowrap;
        }

        .exam-row[hidden] {
            display: none;
        }


        /* ============================================================
           EMPTY STATE
        ============================================================ */

        .empty-state {
            padding: 38px 25px;

            text-align: center;
        }

        .empty-state-icon {
            font-size: 30px;

            margin-bottom: 10px;

            color: #b0bac7;
        }

        .empty-state h3 {
            color: var(--heading);

            font-size: 15px;
        }

        .empty-state p {
            max-width: 500px;

            margin: 7px auto 0;

            color: var(--muted);

            font-size: 12px;
            line-height: 1.6;
        }


        /* ============================================================
           QUICK ACTIONS
        ============================================================ */

        .quick-grid {
            display: grid;

            grid-template-columns:
                repeat(2, minmax(0, 1fr));

            gap: 15px;

            padding: 20px;
        }

        .quick-action {
            display: flex;
            align-items: center;

            gap: 13px;

            padding: 15px;

            border: 1px solid var(--border);

            border-radius: 8px;

            background: #ffffff;

            transition:
                border-color 0.2s ease,
                box-shadow 0.2s ease,
                transform 0.15s ease;
        }

        .quick-action:hover {
            border-color: #bcd8ef;

            box-shadow: 0 5px 16px rgba(32, 70, 105, 0.07);

            transform: translateY(-1px);
        }

        .quick-icon {
            width: 40px;
            height: 40px;

            display: flex;
            align-items: center;
            justify-content: center;

            border-radius: 8px;

            background: var(--blue-soft);
            color: var(--blue);

            font-size: 18px;
        }

        .quick-action h3 {
            color: var(--heading);

            font-size: 13px;
        }

        .quick-action p {
            margin-top: 3px;

            color: var(--muted);

            font-size: 10.5px;
        }


        /* ============================================================
           FOOTER
        ============================================================ */

        .footer {
            padding: 8px 0 25px;

            color: #9aa4b1;

            font-size: 11px;

            text-align: center;
        }


        /* ============================================================
           MOBILE
        ============================================================ */

        .mobile-menu {
            display: none;
        }

        @media (max-width: 1100px) {

            .sidebar {
                width: 220px;
            }

            .main {
                width: calc(100% - 220px);
                margin-left: 220px;
            }

            .content {
                padding-left: 24px;
                padding-right: 24px;
            }

            .welcome-card {
                grid-template-columns: minmax(0, 1fr) 330px;
            }
        }

        @media (max-width: 900px) {

            .sidebar {
                width: 235px;

                transform: translateX(-100%);

                transition: transform 0.25s ease;
            }

            .sidebar.open {
                transform: translateX(0);
            }

            .main {
                width: 100%;
                margin-left: 0;
            }

            .mobile-menu {
                display: inline-flex;
                align-items: center;
                justify-content: center;

                width: 38px;
                height: 38px;

                margin-right: 12px;

                border: 1px solid var(--border);
                border-radius: 7px;

                background: #ffffff;
                color: var(--heading);

                cursor: pointer;

                font-size: 18px;
            }

            .topbar-title {
                display: flex;
                align-items: center;
            }

            .welcome-card {
                grid-template-columns: 1fr;
            }

            .welcome-image {
                min-height: 210px;
            }

            .summary-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 600px) {

            .topbar {
                padding: 0 16px;
            }

            .topbar-title h1 {
                font-size: 16px;
            }

            .topbar-title p {
                display: none;
            }

            .topbar-user {
                display: none;
            }

            .topbar-logo {
                width: 39px;
                height: 39px;
            }

            .content {
                padding: 20px 15px 30px;
            }

            .welcome-content {
                padding: 25px 22px;
            }

            .welcome-content h2 {
                font-size: 25px;
            }

            .welcome-content p {
                font-size: 13px;
            }

            .welcome-image {
                min-height: 190px;
            }

            .teacher-meta {
                flex-direction: column;
                align-items: flex-start;
            }

            .section-header {
                padding: 16px;
            }

            .section-header h2 {
                font-size: 16px;
            }

            .exam-filter-status {
                display: none;
            }

            th,
            td {
                padding-left: 13px;
                padding-right: 13px;
            }

            .quick-grid {
                grid-template-columns: 1fr;
            }

            .footer {
                font-size: 10px;
            }
        }


        /* ============================================================
           SRMS UNIFIED ROLE THEME
           Teacher role follows the refined School Administration look.
        ============================================================ */
        :root {
            --teacher-navy: #10283f;
            --teacher-navy-2: #0d2236;
            --teacher-blue: #0876d1;
            --teacher-blue-dark: #0667b7;
            --teacher-page: #f4f7fb;
            --teacher-border: #dfe7ef;
            --teacher-text: #263d56;
            --teacher-muted: #8a9aab;
        }

        .sidebar {
            width: 272px;
            background: var(--teacher-navy);
            border-right: 0;
            color: #fff;
        }

        .sidebar-brand {
            min-height: 98px;
            padding: 18px 28px;
            gap: 13px;
            border-bottom: 1px solid rgba(255,255,255,.09);
        }

        .sidebar-brand img {
            width: 55px;
            height: 55px;
        }

        .sidebar-brand-text strong {
            color: #fff;
            font-size: 17px;
        }

        .sidebar-brand-text span {
            color: #91a5b9;
            font-size: 11px;
            letter-spacing: .2px;
        }

        .sidebar-nav {
            padding: 25px 15px;
        }

        .nav-label {
            color: #7e96ab;
            padding: 0 13px 12px;
        }

        .nav-link {
            min-height: 45px;
            margin-bottom: 6px;
            color: #d6e0e9;
            border-radius: 9px;
        }

        .nav-link:hover {
            background: #153b5d;
            color: #fff;
        }

        .nav-link.active {
            background: #125b91;
            color: #fff;
        }

        .sidebar-bottom {
            padding: 15px 15px 18px;
        }

        .sidebar-user {
            background: #f7f9fc;
            border: 0;
            border-radius: 9px;
            padding: 12px 13px;
        }

        .sidebar-user strong {
            color: #34495e;
        }

        .sidebar-user span {
            color: #9aaabd;
        }

        .logout-link {
            background: #fff5f5;
            color: #b42318;
        }

        .main {
            width: calc(100% - 272px);
            margin-left: 272px;
        }

        .topbar {
            min-height: 96px;
            padding: 0 34px;
            justify-content: center;
            background: var(--teacher-navy);
            border-bottom: 2px solid var(--teacher-blue);
            position: sticky;
            top: 0;
        }

        .topbar-title {
            width: 100%;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .topbar-centered-title h1,
        .topbar-title h1 {
            color: #fff;
            font-size: 23px;
            font-weight: 700;
            text-align: center;
            letter-spacing: -.2px;
        }

        .topbar-right {
            position: absolute;
            right: 34px;
            top: 0;
            height: 96px;
        }

        .topbar-user strong {
            color: #fff;
        }

        .topbar-user span {
            color: #9bb0c2;
        }

        .content {
            background: var(--teacher-page);
        }

        .welcome-card,
        .section-card,
        .summary-card {
            border-color: var(--teacher-border);
            box-shadow: 0 7px 22px rgba(30,65,95,.06);
        }

        .welcome-card {
            border-radius: 14px;
        }

        .section-card {
            border-radius: 12px;
        }

        .summary-card {
            border-radius: 12px;
        }

        .section-header h2,
        .welcome-content h2,
        .quick-action h3 {
            color: var(--teacher-text);
        }

        .section-header p,
        .welcome-content p,
        .quick-action p {
            color: #8798aa;
        }

        .btn-primary {
            background: var(--teacher-blue);
        }

        .btn-primary:hover {
            background: var(--teacher-blue-dark);
        }

        @media (max-width: 900px) {
            .sidebar {
                width: 250px;
            }

            .main {
                width: 100%;
                margin-left: 0;
            }

            .topbar {
                min-height: 78px;
                justify-content: flex-start;
                padding-left: 55px;
            }

            .topbar-title {
                justify-content: flex-start;
            }

            .topbar-centered-title h1,
            .topbar-title h1 {
                font-size: 19px;
            }

            .topbar-right {
                right: 18px;
                height: 78px;
            }
        }


        /* SRMS STANDARD THEME OVERRIDES */
        :root {
            --navy: #143754;
            --blue: #0876d1;
            --blue-dark: #0667b7;
            --blue-soft: #edf6ff;
            --page: #f5f8fc;
            --heading: #233b53;
            --text: #68788a;
            --muted: #93a0ae;
            --border: #dfe7ef;
        }

        .sidebar {
            width: 250px;
            background: var(--navy);
            border-right: none;
        }

        .sidebar-brand {
            min-height: 80px;
            padding: 13px 18px;
            gap: 11px;
            border-bottom: 1px solid rgba(255,255,255,.08);
        }

        .sidebar-brand img {
            width: 52px;
            height: 52px;
        }

        .sidebar-brand-text strong {
            color: #ffffff;
            font-size: 21px;
            font-weight: 800;
        }

        .sidebar-brand-text span {
            color: #a9bdd0;
            font-size: 11px;
            letter-spacing: 0;
        }

        .sidebar-nav {
            padding: 28px 14px;
        }

        .nav-label {
            padding: 0 12px 10px;
            color: #7f9ab1;
            font-size: 10px;
            letter-spacing: 1px;
        }

        .nav-link {
            min-height: 46px;
            margin-bottom: 5px;
            padding: 0 13px;
            border-radius: 8px;
            color: #c7d4df;
            font-size: 13px;
            font-weight: 600;
        }

        .nav-link:hover {
            background: #153b5d;
            color: #ffffff;
        }

        .nav-link.active {
            background: #1979bd;
            color: #ffffff;
        }

        .nav-icon {
            width: 22px;
            font-size: 15px;
        }

        .sidebar-bottom {
            padding: 15px 14px 20px;
        }

        .sidebar-user {
            padding: 12px 13px;
            margin-bottom: 10px;
            border-radius: 9px;
            background: #f7f9fc;
            border: none;
        }

        .sidebar-user strong {
            color: #34495e;
            font-size: 12px;
        }

        .sidebar-user span {
            color: #9aaabd;
            font-size: 10px;
        }

        .logout-link {
            min-height: 40px;
            border-radius: 8px;
            background: #fff5f5;
            color: #b42318;
            font-size: 12px;
            font-weight: 700;
        }

        .main {
            width: calc(100% - 250px);
            margin-left: 250px;
        }

        .topbar {
            min-height: 80px;
            padding: 0 20px;
            background: var(--navy);
            border-bottom: 3px solid var(--blue);
            position: sticky;
            top: 0;
        }

        .topbar-title {
            flex: 1;
            text-align: center;
        }

        .topbar-centered-title h1 {
            color: #ffffff;
            font-size: 28px;
            font-weight: 700;
            line-height: 1.15;
        }

        .topbar-user {
            min-width: 175px;
            text-align: right;
        }

        .topbar-user strong {
            color: #ffffff;
            font-size: 14px;
        }

        .topbar-user span {
            color: #b7c8d7;
            font-size: 11px;
        }

        .content {
            max-width: 1500px;
            padding: 30px 32px 45px;
        }

        .welcome-card {
            min-height: 255px;
            border: 1px solid #dce7f0;
            border-radius: 14px;
            box-shadow: 0 7px 22px rgba(20,55,84,.06);
        }

        .welcome-label {
            color: var(--blue);
            background: var(--blue-soft);
        }

        .welcome-content h2,
        .summary-card .number,
        .section-header h2,
        .primary-cell {
            color: var(--heading);
        }

        .welcome-content h2 span {
            color: var(--blue);
        }

        .summary-card,
        .section-card {
            border-color: var(--border);
            box-shadow: 0 5px 18px rgba(20,55,84,.04);
        }

        th {
            background: #f7fafc;
            color: #7b8998;
        }

        td {
            color: #586c80;
        }

        .section-header p,
        .summary-card p,
        .secondary-cell,
        .footer {
            color: var(--muted);
        }

        @media (max-width: 900px) {
            .sidebar {
                transform: translateX(-100%);
            }

            .sidebar.open {
                transform: translateX(0);
            }

            .main {
                width: 100%;
                margin-left: 0;
            }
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
                    Teacher Portal
                </span>

            </div>

        </div>


        <nav class="sidebar-nav">

            <div class="nav-label">
                Main Menu
            </div>

            <a
                href="dashboard.php"
                class="nav-link active"
            >
                <span class="nav-icon">⌂</span>
                <span>Dashboard</span>
            </a>

            <a
                href="#assigned-classes"
                class="nav-link"
            >
                <span class="nav-icon">▦</span>
                <span>Assigned Classes</span>
            </a>

            <a
                href="#enter-results"
                class="nav-link"
                data-exam-filter="enter"
            >
                <span class="nav-icon">✎</span>
                <span>Enter Results</span>
            </a>

            <a
                href="#view-results"
                class="nav-link"
                data-exam-filter="view"
            >
                <span class="nav-icon">▤</span>
                <span>View Results</span>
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

                <div class="topbar-centered-title">
                    <h1>Student Results Management System</h1>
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


        <main class="content">

            <!-- ====================================================
                 WELCOME
            ===================================================== -->

            <section class="welcome-card">

                <div class="welcome-content">

                    <span class="welcome-label">
                        TEACHER WORKSPACE
                    </span>

                    <h2>
                        Welcome back,
                        <span><?php echo e($first_name ?: $full_name); ?>!</span>
                    </h2>

                    <p>
                        Manage your assigned classes, enter student
                        examination results, and monitor the status of
                        your submitted results from one place.
                    </p>

                    <div class="teacher-meta">

                        <?php if ($school_name !== ""): ?>

                            <span class="meta-item">
                                School:
                                <strong>
                                    <?php echo e($school_name); ?>
                                </strong>
                            </span>

                        <?php endif; ?>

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
                        src="../assets/images/teacher-dashboard.png"
                        alt="Teacher engaging with students in a classroom"
                    >

                </div>

            </section>


            <!-- ====================================================
                 SUMMARY
            ===================================================== -->

            <section class="summary-grid">

                <div class="summary-card">

                    <div class="summary-icon">
                        ▦
                    </div>

                    <div>

                        <h3>
                            Assigned Classes
                        </h3>

                        <div class="number">
                            <?php echo $total_classes; ?>
                        </div>

                        <p>
                            Classes assigned to you
                        </p>

                    </div>

                </div>


                <div class="summary-card">

                    <div class="summary-icon">
                        ◈
                    </div>

                    <div>

                        <h3>
                            Assigned Subjects
                        </h3>

                        <div class="number">
                            <?php echo $total_subjects; ?>
                        </div>

                        <p>
                            Subjects assigned to you
                        </p>

                    </div>

                </div>


                <div class="summary-card">

                    <div class="summary-icon">
                        ✎
                    </div>

                    <div>

                        <h3>
                            Active Examinations
                        </h3>

                        <div class="number">
                            <?php echo $active_exams; ?>
                        </div>

                        <p>
                            Examinations currently in progress
                        </p>

                    </div>

                </div>

            </section>


            <!-- ====================================================
                 ASSIGNED CLASSES
            ===================================================== -->

            <section
                class="section-card"
                id="assigned-classes"
            >

                <div class="section-header">

                    <div>

                        <h2>
                            My Assigned Classes
                        </h2>

                        <p>
                            Classes and subjects currently assigned
                            to your account.
                        </p>

                    </div>

                </div>


                <div class="section-body">

                    <?php if (!empty($assignments)): ?>

                        <div class="table-wrap">

                            <table>

                                <thead>

                                    <tr>
                                        <th>Class</th>
                                        <th>Subject</th>
                                        <th>School</th>
                                        <th>Action</th>
                                    </tr>

                                </thead>

                                <tbody>

                                <?php foreach ($assignments as $assignment): ?>

                                    <tr>

                                        <td>

                                            <span class="primary-cell">
                                                <?php
                                                echo e(
                                                    $assignment["class_name"]
                                                );
                                                ?>
                                            </span>

                                            <span class="secondary-cell">

                                                Level
                                                <?php
                                                echo e(
                                                    $assignment["level_number"]
                                                );
                                                ?>

                                                <?php
                                                if (
                                                    !empty(
                                                        $assignment["stream"]
                                                    )
                                                ):
                                                ?>

                                                    · Stream
                                                    <?php
                                                    echo e(
                                                        $assignment["stream"]
                                                    );
                                                    ?>

                                                <?php endif; ?>

                                            </span>

                                        </td>


                                        <td>

                                            <span class="primary-cell">
                                                <?php
                                                echo e(
                                                    $assignment["subject_name"]
                                                );
                                                ?>
                                            </span>

                                            <span class="secondary-cell">
                                                <?php
                                                echo e(
                                                    $assignment["subject_code"]
                                                );
                                                ?>
                                            </span>

                                        </td>


                                        <td>

                                            <?php
                                            echo e(
                                                $assignment["school_name"]
                                            );
                                            ?>

                                        </td>


                                        <td>

                                            <a
                                                href="#examinations"
                                                class="btn btn-secondary"
                                            >
                                                View Exams
                                            </a>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php else: ?>

                        <div class="empty-state">

                            <div class="empty-state-icon">
                                ▦
                            </div>

                            <h3>
                                No active class assignments
                            </h3>

                            <p>
                                You currently have no active class and
                                subject assignments. Please contact the
                                academic officer if an assignment is
                                expected.
                            </p>

                        </div>

                    <?php endif; ?>

                </div>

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
                            My Examinations
                        </h2>

                        <p id="examination-section-description">
                            Examinations available for your assigned
                            classes and subjects.
                        </p>

                    </div>

                    <div class="exam-filter-status" id="exam-filter-status" hidden>
                        Showing: <strong id="exam-filter-label"></strong>
                    </div>

                </div>


                <div class="section-body">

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

                                    <tr
                                        class="exam-row"
                                        data-exam-status="<?php echo e($exam["status"]); ?>"
                                    >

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
                                            <?php
                                            echo e(
                                                $exam["class_name"]
                                            );
                                            ?>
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

                                            <span
                                                class="badge <?php
                                                    echo e(
                                                        status_class(
                                                            $exam["status"]
                                                        )
                                                    );
                                                ?>"
                                            >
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

                                            <?php if (
                                                $exam["status"]
                                                === "IN_PROGRESS"
                                            ): ?>

                                                <a
                                                    href="enter_results.php?examination_id=<?php
                                                        echo (int)
                                                            $exam[
                                                                "examination_id"
                                                            ];
                                                    ?>"
                                                    class="btn btn-primary"
                                                >
                                                    Enter Results
                                                </a>

                                            <?php else: ?>

                                                <a
                                                    href="view_results.php?examination_id=<?php
                                                        echo (int)
                                                            $exam[
                                                                "examination_id"
                                                            ];
                                                    ?>"
                                                    class="btn btn-secondary"
                                                >
                                                    View Results
                                                </a>

                                            <?php endif; ?>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                        <div class="empty-state" id="exam-filter-empty" hidden>

                            <div class="empty-state-icon">
                                ✎
                            </div>

                            <h3 id="exam-filter-empty-title">
                                No examinations match this view
                            </h3>

                            <p id="exam-filter-empty-text">
                                There are currently no examinations in the selected category.
                            </p>

                        </div>

                    <?php else: ?>

                        <div class="empty-state">

                            <div class="empty-state-icon">
                                ✎
                            </div>

                            <h3>
                                No examinations are currently available
                            </h3>

                            <p>
                                When an examination is opened for one of
                                your assigned classes and subjects, it
                                will appear here.
                            </p>

                        </div>

                    <?php endif; ?>

                </div>

            </section>


            <!-- ====================================================
                 QUICK ACTIONS
            ===================================================== -->

            <section class="section-card">

                <div class="section-header">

                    <div>

                        <h2>
                            Quick Actions
                        </h2>

                        <p>
                            Access the main teacher functions quickly.
                        </p>

                    </div>

                </div>


                <div class="quick-grid">

                    <a
                        href="#assigned-classes"
                        class="quick-action"
                    >

                        <div class="quick-icon">
                            ▦
                        </div>

                        <div>

                            <h3>
                                Assigned Classes
                            </h3>

                            <p>
                                View your active class and subject
                                assignments.
                            </p>

                        </div>

                    </a>


                    <a
                        href="#examinations"
                        class="quick-action"
                    >

                        <div class="quick-icon">
                            ✎
                        </div>

                        <div>

                            <h3>
                                Examination Results
                            </h3>

                            <p>
                                Enter available results or view
                                submitted and published results.
                            </p>

                        </div>

                    </a>

                </div>

            </section>


            <footer class="footer">

                &copy; <?php echo date("Y"); ?>
                Student Results Management System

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
        mobileMenu.addEventListener("click", function () {
            sidebar.classList.toggle("open");
        });
    }


    const examRows =
        document.querySelectorAll(".exam-row");

    const examFilterStatus =
        document.getElementById("exam-filter-status");

    const examFilterLabel =
        document.getElementById("exam-filter-label");

    const examFilterEmpty =
        document.getElementById("exam-filter-empty");

    const examFilterEmptyTitle =
        document.getElementById("exam-filter-empty-title");

    const examFilterEmptyText =
        document.getElementById("exam-filter-empty-text");


    function applyExamFilter(filter) {

        let visibleCount = 0;
        let label = "All examinations";

        examRows.forEach(function (row) {

            const status = row.dataset.examStatus;
            let show = true;

            if (filter === "enter") {
                show = status === "IN_PROGRESS";
                label = "Examinations ready for result entry";
            } else if (filter === "view") {
                show = [
                    "SUBMITTED",
                    "APPROVED",
                    "PUBLISHED"
                ].includes(status);
                label = "Submitted, approved and published results";
            }

            row.hidden = !show;

            if (show) {
                visibleCount++;
            }
        });


        if (examFilterStatus && examFilterLabel) {
            if (filter === "enter" || filter === "view") {
                examFilterStatus.hidden = false;
                examFilterLabel.textContent = label;
            } else {
                examFilterStatus.hidden = true;
            }
        }


        if (examFilterEmpty) {

            examFilterEmpty.hidden =
                visibleCount !== 0 || examRows.length === 0;

            if (filter === "enter") {
                examFilterEmptyTitle.textContent =
                    "No examinations are ready for result entry";

                examFilterEmptyText.textContent =
                    "When an examination is opened for one of your assigned classes and subjects, it will appear here.";

            } else if (filter === "view") {
                examFilterEmptyTitle.textContent =
                    "No submitted results are available";

                examFilterEmptyText.textContent =
                    "Submitted, approved or published examinations will appear here after the result workflow progresses.";
            }
        }
    }


    function updateActiveNavigation() {

        const hash = window.location.hash;

        document.querySelectorAll(".nav-link").forEach(function (link) {
            link.classList.remove("active");
        });

        let selector = null;

        if (hash === "#assigned-classes") {
            selector = '.nav-link[href="#assigned-classes"]';

        } else if (hash === "#enter-results") {
            selector = '.nav-link[href="#enter-results"]';

        } else if (hash === "#view-results") {
            selector = '.nav-link[href="#view-results"]';
        }

        if (selector) {
            const activeLink = document.querySelector(selector);

            if (activeLink) {
                activeLink.classList.add("active");
            }
        } else {
            const dashboardLink =
                document.querySelector('.nav-link[href="dashboard.php"]');

            if (dashboardLink) {
                dashboardLink.classList.add("active");
            }
        }
    }


    function handleDashboardHash() {

        const hash = window.location.hash;

        if (hash === "#enter-results") {
            applyExamFilter("enter");

            const examinationSection =
                document.getElementById("examinations");

            if (examinationSection) {
                examinationSection.scrollIntoView({
                    behavior: "smooth",
                    block: "start"
                });
            }

        } else if (hash === "#view-results") {
            applyExamFilter("view");

            const examinationSection =
                document.getElementById("examinations");

            if (examinationSection) {
                examinationSection.scrollIntoView({
                    behavior: "smooth",
                    block: "start"
                });
            }

        } else {
            applyExamFilter("all");
        }

        updateActiveNavigation();
    }


    document.querySelectorAll(".nav-link").forEach(function (link) {

        link.addEventListener("click", function () {

            if (window.innerWidth <= 900 && sidebar) {
                sidebar.classList.remove("open");
            }

        });

    });


    window.addEventListener("hashchange", handleDashboardHash);

    handleDashboardHash();

</script>

</body>

</html>
