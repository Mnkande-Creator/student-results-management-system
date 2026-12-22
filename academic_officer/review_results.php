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

$user_id = (int)($_SESSION["user_id"] ?? 0);
$first_name = $_SESSION["first_name"] ?? "";
$last_name = $_SESSION["last_name"] ?? "";
$full_name = trim($first_name . " " . $last_name);
$role_name = $_SESSION["role_name"] ?? "Academic Officer";
$school_id = (int)($_SESSION["school_id"] ?? 0);

$examination_id = (int)($_GET["examination_id"] ?? 0);

if ($examination_id <= 0) {
    die("Invalid examination ID.");
}

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

function status_class(string $status): string
{
    switch ($status) {
        case "SUBMITTED":
            return "badge-warning";
        case "APPROVED":
            return "badge-info";
        case "PUBLISHED":
            return "badge-success";
        case "IN_PROGRESS":
            return "badge-primary";
        default:
            return "badge-secondary";
    }
}

function status_label(string $status): string
{
    return ucwords(strtolower(str_replace("_", " ", (string)$status)));
}

$success = "";
$error = "";

/*
|--------------------------------------------------------------------------
| Load examination details
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT
        e.examination_id,
        e.status,
        e.examination_type,
        ep.period_name,
        ep.period_code,
        c.class_id,
        c.class_name,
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
    WHERE e.examination_id = ?
      AND c.school_id = ?
");

$stmt->execute([$examination_id, $school_id]);
$exam = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$exam) {
    http_response_code(404);
    die("Examination not found or you are not authorized to view it.");
}

/*
|--------------------------------------------------------------------------
| Approve or publish examination
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = $_POST["action"] ?? "";

    if ($action === "approve" && $exam["status"] === "SUBMITTED") {
        try {
            $approveStmt = $pdo->prepare(
                "CALL sp_approve_examination(?, ?)"
            );

            $approveStmt->execute([
                $examination_id,
                $user_id
            ]);

            $approveStmt->fetchAll(PDO::FETCH_ASSOC);
            $approveStmt->closeCursor();

            $success = "Examination approved successfully.";
        } catch (PDOException $e) {
            $error = $e->getMessage();
        }
    } elseif ($action === "publish" && $exam["status"] === "APPROVED") {
        try {
            $publishStmt = $pdo->prepare(
                "CALL sp_publish_examination(?, ?)"
            );

            $publishStmt->execute([
                $examination_id,
                $user_id
            ]);

            $publishStmt->fetchAll(PDO::FETCH_ASSOC);
            $publishStmt->closeCursor();

            $success = "Examination published successfully.";
        } catch (PDOException $e) {
            $error = $e->getMessage();
        }
    } else {
        $error = "Invalid action or examination status.";
    }

    /*
    |--------------------------------------------------------------------------
    | Refresh examination status after workflow action
    |--------------------------------------------------------------------------
    */
    $refreshStmt = $pdo->prepare("
        SELECT
            e.examination_id,
            e.status,
            e.examination_type,
            ep.period_name,
            ep.period_code,
            c.class_id,
            c.class_name,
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
        WHERE e.examination_id = ?
          AND c.school_id = ?
    ");

    $refreshStmt->execute([
        $examination_id,
        $school_id
    ]);

    $exam = $refreshStmt->fetch(PDO::FETCH_ASSOC);
}

/*
|--------------------------------------------------------------------------
| Get examination results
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

$total_candidates = count($results);
$total_results = 0;

foreach ($results as $result) {
    if ($result["marks"] !== null) {
        $total_results++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>View Examination Results</title>

    <style>
        :root {
            --blue: #0879d1;
            --blue-dark: #173a63;
            --blue-soft: #edf6ff;
            --navy: #203653;
            --heading: #243a56;
            --text: #60718a;
            --muted: #93a1b4;
            --border: #dce5ef;
            --background: #f5f8fc;
            --white: #ffffff;
            --success: #16834b;
            --success-soft: #eaf8f0;
            --warning: #a96d00;
            --warning-soft: #fff7df;
            --info: #2166a5;
            --info-soft: #edf6ff;
            --danger: #b42318;
            --danger-soft: #fff2f1;
            --shadow: 0 4px 18px rgba(31, 58, 91, 0.07);
        }

        * {
            box-sizing: border-box;
        }

        html {
            scroll-behavior: smooth;
        }

        body {
            margin: 0;
            background: var(--background);
            color: var(--text);
            font-family: "Poppins", "Segoe UI", Arial, Helvetica, sans-serif;
            font-size: 14px;
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        button,
        input {
            font: inherit;
        }

        .app {
            min-height: 100vh;
        }

        /* ============================================================
           SIDEBAR
        ============================================================ */

        .sidebar {
            position: fixed;
            top: 0;
            left: 0;
            bottom: 0;
            width: 250px;
            background: #102f4a;
            border-right: 1px solid #173c5b;
            display: flex;
            flex-direction: column;
            z-index: 1000;
        }

        .sidebar-brand {
            min-height: 98px;
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 15px 20px;
            border-bottom: 1px solid #173c5b;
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
            color: #ffffff;
            font-size: 15px;
            font-weight: 800;
        }

        .sidebar-brand-text span {
            display: block;
            margin-top: 4px;
            color: #b8c9da;
            font-size: 10px;
            font-weight: 600;
            letter-spacing: 0.5px;
        }

        .sidebar-nav {
            padding: 25px 14px;
        }

        .nav-label {
            padding: 0 12px 11px;
            color: #91a8bd;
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
            color: #e1ebf4;
            font-size: 14px;
            font-weight: 600;
            transition: background 0.2s ease, color 0.2s ease;
        }

        .nav-link:hover {
            background: #17466b;
            color: #ffffff;
        }

        .nav-link.active {
            background: #187fc4;
            color: #ffffff;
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
            background: #ffffff;
            border: 1px solid #d9e3ed;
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
            color: var(--danger);
            background: var(--danger-soft);
            font-size: 13px;
            font-weight: 600;
        }

        .logout-link:hover {
            background: #ffebea;
        }

        /* ============================================================
           MAIN
        ============================================================ */

        .main {
            width: calc(100% - 250px);
            margin-left: 250px;
            min-height: 100vh;
        }

        .topbar {
            position: relative;
            min-height: 96px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0 34px;
            background: #102f4a;
            border-bottom: 2px solid var(--blue);
        }

        .topbar-title {
            display: flex;
            align-items: center;
            justify-content: center;
            text-align: center;
        }

        .topbar-title h1 {
            margin: 0;
            color: #ffffff;
            font-size: 24px;
            font-weight: 800;
            letter-spacing: -0.2px;
        }

        .topbar-title p {
            display: none;
        }

        .topbar-right {
            position: absolute;
            top: 0;
            right: 34px;
            height: 100%;
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .topbar-user {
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
            color: #b8c9da;
            font-size: 11px;
        }

        .topbar-logo {
            display: none;
        }

        .mobile-menu {
            display: none;
            border: 0;
            background: transparent;
            color: var(--blue);
            font-size: 23px;
            cursor: pointer;
        }

        /* ============================================================
           CONTENT
        ============================================================ */

        .content {
            padding: 30px 34px 38px;
        }

        .page-heading {
            margin-bottom: 20px;
        }

        .page-heading h2 {
            margin: 0;
            color: var(--heading);
            font-size: 25px;
            font-weight: 800;
        }

        .page-heading p {
            margin: 7px 0 0;
            color: var(--muted);
            font-size: 13px;
        }

        .card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 14px;
            box-shadow: var(--shadow);
            overflow: hidden;
            margin-bottom: 20px;
        }

        .card-header {
            padding: 20px 22px;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
        }

        .card-header h3 {
            margin: 0;
            color: var(--heading);
            font-size: 18px;
        }

        .card-header p {
            margin: 5px 0 0;
            color: var(--muted);
            font-size: 12px;
        }

        .card-body {
            padding: 22px;
        }

        .exam-summary {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
        }

        .summary-item {
            padding: 16px;
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 10px;
        }

        .summary-item span {
            display: block;
            color: var(--muted);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.8px;
            text-transform: uppercase;
        }

        .summary-item strong {
            display: block;
            margin-top: 7px;
            color: var(--heading);
            font-size: 15px;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 30px;
            padding: 0 11px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
        }

        .badge-warning {
            color: var(--warning);
            background: var(--warning-soft);
        }

        .badge-info {
            color: var(--info);
            background: var(--info-soft);
        }

        .badge-success {
            color: var(--success);
            background: var(--success-soft);
        }

        .badge-primary {
            color: var(--blue);
            background: var(--blue-soft);
        }

        .badge-secondary {
            color: #657184;
            background: #f0f3f7;
        }

        .message {
            padding: 14px 16px;
            margin-bottom: 20px;
            border-radius: 9px;
            border: 1px solid transparent;
            font-size: 13px;
            font-weight: 600;
        }

        .message.success {
            color: var(--success);
            background: var(--success-soft);
            border-color: #ccebd9;
        }

        .message.error {
            color: var(--danger);
            background: var(--danger-soft);
            border-color: #f2cecb;
        }

        .table-wrap {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th {
            padding: 13px 14px;
            background: #f7f9fc;
            color: #738096;
            border-bottom: 1px solid var(--border);
            text-align: left;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 0.7px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        td {
            padding: 14px;
            color: #53657d;
            border-bottom: 1px solid #edf1f5;
            font-size: 13px;
            vertical-align: middle;
        }

        tbody tr:hover {
            background: #fbfdff;
        }

        tbody tr:last-child td {
            border-bottom: 0;
        }

        .primary-cell {
            display: block;
            color: var(--heading);
            font-weight: 700;
        }

        .secondary-cell {
            display: block;
            margin-top: 3px;
            color: var(--muted);
            font-size: 11px;
        }

        .empty-state {
            padding: 45px 20px;
            text-align: center;
        }

        .empty-state-icon {
            margin-bottom: 10px;
            color: var(--blue);
            font-size: 28px;
        }

        .empty-state h3 {
            margin: 0;
            color: var(--heading);
            font-size: 16px;
        }

        .empty-state p {
            max-width: 520px;
            margin: 8px auto 0;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.6;
        }

        .action-panel {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding: 20px 22px;
            background: #f8fbff;
            border: 1px solid #dcecf9;
            border-radius: 12px;
        }

        .action-panel h3 {
            margin: 0;
            color: var(--heading);
            font-size: 16px;
        }

        .action-panel p {
            margin: 6px 0 0;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.5;
        }

        .action-buttons {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-shrink: 0;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 40px;
            padding: 0 16px;
            border: 0;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            transition: 0.2s ease;
        }

        .btn-primary {
            color: #fff;
            background: var(--blue);
        }

        .btn-primary:hover {
            background: #066bb8;
        }

        .btn-success {
            color: #fff;
            background: var(--success);
        }

        .btn-success:hover {
            background: #116f40;
        }

        .btn-secondary {
            color: #53657d;
            background: #eef2f6;
        }

        .btn-secondary:hover {
            background: #e4e9ef;
        }

        .published-panel {
            padding: 20px 22px;
            border: 1px solid #ccebd9;
            background: var(--success-soft);
            border-radius: 12px;
        }

        .published-panel strong {
            display: block;
            color: var(--success);
            font-size: 14px;
        }

        .published-panel span {
            display: block;
            margin-top: 5px;
            color: #5d7d6b;
            font-size: 12px;
        }

        .page-footer {
            padding: 15px 0 5px;
            color: var(--muted);
            text-align: center;
            font-size: 11px;
        }

        @media (max-width: 1100px) {
            .exam-summary {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 900px) {
            .sidebar {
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
                display: inline-block;
            }

            .topbar {
                min-height: 82px;
                padding: 0 20px;
            }

            .topbar-right {
                right: 20px;
            }

            .topbar-user {
                display: none;
            }

            .content {
                padding: 22px 18px 30px;
            }
        }

        @media (max-width: 650px) {
            .exam-summary {
                grid-template-columns: 1fr;
            }

            .card-header {
                align-items: flex-start;
                flex-direction: column;
            }

            .action-panel {
                align-items: flex-start;
                flex-direction: column;
            }

            .action-buttons {
                width: 100%;
            }

            .action-buttons .btn {
                flex: 1;
            }

            .topbar-title h1 {
                font-size: 18px;
            }

        }
    
        /* ============================================================
           SRMS STANDARD ACADEMIC OFFICER SHELL
           Final visual override — workflow/database logic unchanged.
        ============================================================ */

        .sidebar {
            width: 250px !important;
            background: #143754 !important;
            border-right: 1px solid #1b4667 !important;
        }

        .sidebar-brand {
            min-height: 80px !important;
            padding: 12px 18px !important;
            background: #143754 !important;
            border-bottom: 1px solid #1b4667 !important;
        }

        .sidebar-brand-text strong {
            color: #ffffff !important;
        }

        .sidebar-brand-text span {
            color: #b8c9da !important;
        }

        .nav-link {
            color: rgba(255,255,255,.82) !important;
        }

        .nav-link:hover {
            background: #17466b !important;
            color: #ffffff !important;
        }

        .nav-link.active {
            background: #187fc4 !important;
            color: #ffffff !important;
        }

        .main {
            width: calc(100% - 250px) !important;
            margin-left: 250px !important;
        }

        .topbar {
            min-height: 80px !important;
            padding: 0 20px !important;
            background: #143754 !important;
            border-bottom: 2px solid #0876d1 !important;
        }

        .topbar-title {
            text-align: center !important;
        }

        .topbar-title h1 {
            color: #ffffff !important;
        }

        .topbar-right {
            right: 20px !important;
        }

        .topbar-logo {
            display: none !important;
        }

        .content {
            padding: 28px 32px 40px !important;
        }

        .page-heading h2,
        .card-header h3,
        .summary-item strong,
        .action-panel h3 {
            color: #25344a !important;
        }

        .btn-primary {
            background: #0876d1 !important;
        }

        .btn-primary:hover {
            background: #0668b9 !important;
        }

        .mobile-menu {
            display: none !important;
        }

        @media (max-width: 900px) {
            .main {
                width: 100% !important;
                margin-left: 0 !important;
            }

            .topbar {
                min-height: 80px !important;
                padding: 0 20px !important;
            }

            .mobile-menu {
                display: inline-block !important;
            }

            .topbar-right {
                right: 20px !important;
            }

            .content {
                padding: 22px 18px 30px !important;
            }
        }

    
        /* ============================================================
           EXACT ACADEMIC OFFICER DASHBOARD NAVIGATION SHELL
           Review Results content/workflow remains unchanged.
        ============================================================ */

        .sidebar {
            width: 272px !important;
            background: #143754 !important;
            border-right: 1px solid #1b4667 !important;
        }

        .sidebar-brand {
            min-height: 98px !important;
            padding: 16px 24px !important;
            background: #143754 !important;
            border-bottom: 1px solid rgba(255,255,255,.08) !important;
        }

        .sidebar-brand img {
            width: 62px !important;
            height: 62px !important;
        }

        .sidebar-brand-text strong {
            color: #ffffff !important;
            font-size: 18px !important;
        }

        .sidebar-brand-text span {
            max-width: 130px !important;
            color: #a9bdcf !important;
            font-size: 11px !important;
            line-height: 1.35 !important;
        }

        .sidebar-nav {
            padding: 26px 14px !important;
        }

        .nav-label {
            padding: 0 14px !important;
            margin-bottom: 10px !important;
            color: #7892a8 !important;
            font-size: 11px !important;
            font-weight: 700 !important;
            letter-spacing: 1.1px !important;
        }

        .nav-link {
            min-height: 48px !important;
            gap: 14px !important;
            padding: 0 18px !important;
            margin-bottom: 5px !important;
            border-radius: 10px !important;
            color: #d6e2ec !important;
            font-size: 14px !important;
            font-weight: 600 !important;
        }

        .nav-link:hover {
            background: #174568 !important;
            color: #ffffff !important;
        }

        .nav-link.active {
            background: #1769a5 !important;
            color: #ffffff !important;
        }

        .nav-icon {
            width: 20px !important;
            font-size: 18px !important;
        }

        .sidebar-bottom {
            margin-top: auto !important;
            padding: 16px !important;
        }

        .sidebar-user {
            padding: 15px !important;
            margin-bottom: 10px !important;
            border-radius: 10px !important;
        }

        .logout-link {
            min-height: 46px !important;
            border-radius: 9px !important;
        }

        .main {
            width: calc(100% - 272px) !important;
            margin-left: 272px !important;
        }

        .topbar {
            min-height: 98px !important;
            padding: 0 34px !important;
            background: #143754 !important;
            border-bottom: 2px solid #0876d1 !important;
        }

        .topbar-title h1 {
            font-size: 24px !important;
        }

        .topbar-right {
            right: 34px !important;
        }

        .content {
            padding: 36px 34px 44px !important;
        }

        @media (max-width: 760px) {
            .sidebar {
                width: 272px !important;
            }

            .main {
                width: 100% !important;
                margin-left: 0 !important;
            }

            .topbar {
                min-height: 80px !important;
                padding: 0 18px !important;
            }

            .content {
                padding: 22px 16px 32px !important;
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
                <span>Academic Officer Portal</span>
            </div>
        </div>

        <nav class="sidebar-nav">

            <div class="nav-label">Main Menu</div>

            <a
                href="dashboard.php"
                class="nav-link"
            >
                <span class="nav-icon">⌂</span>
                <span>Dashboard</span>
            </a>

            <a
                href="classes.php"
                class="nav-link"
            >
                <span class="nav-icon">▦</span>
                <span>Classes</span>
            </a>

            <a
                href="teacher_assignments.php"
                class="nav-link"
            >
                <span class="nav-icon">♟</span>
                <span>Teacher Assignments</span>
            </a>

            <a
                href="review_results.php"
                class="nav-link active"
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

            <div class="page-heading">
                <h2>View Examination Results</h2>
                <p>
                    Review student results and manage the examination approval
                    and publication workflow.
                </p>
            </div>


            <?php if ($success !== ""): ?>
                <div class="message success">
                    <?php echo e($success); ?>
                </div>
            <?php endif; ?>


            <?php if ($error !== ""): ?>
                <div class="message error">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>


            <!-- ========================================================
                 EXAMINATION INFORMATION
            ========================================================= -->
            <section class="card">

                <div class="card-header">

                    <div>
                        <h3>
                            <?php echo e($exam["period_name"]); ?>
                        </h3>

                        <p>
                            Examination information and current workflow status.
                        </p>
                    </div>

                    <span
                        class="status-badge <?php echo e(status_class($exam["status"])); ?>"
                    >
                        <?php echo e(status_label($exam["status"])); ?>
                    </span>

                </div>

                <div class="card-body">

                    <div class="exam-summary">

                        <div class="summary-item">
                            <span>Class</span>
                            <strong>
                                <?php echo e($exam["class_name"]); ?>
                            </strong>
                        </div>

                        <div class="summary-item">
                            <span>Subject</span>
                            <strong>
                                <?php echo e($exam["subject_name"]); ?>
                            </strong>
                            <span style="margin-top:4px;">
                                <?php echo e($exam["subject_code"]); ?>
                            </span>
                        </div>

                        <div class="summary-item">
                            <span>Examination Type</span>
                            <strong>
                                <?php echo e($exam["examination_type"]); ?>
                            </strong>
                        </div>

                        <div class="summary-item">
                            <span>Maximum Marks</span>
                            <strong>
                                <?php echo e($exam["maximum_marks"]); ?>
                            </strong>
                        </div>

                    </div>

                </div>

            </section>


            <!-- ========================================================
                 RESULTS
            ========================================================= -->
            <section class="card">

                <div class="card-header">

                    <div>
                        <h3>Student Results</h3>

                        <p>
                            <?php echo $total_results; ?>
                            of
                            <?php echo $total_candidates; ?>
                            candidates have recorded marks.
                        </p>
                    </div>

                </div>

                <?php if (!empty($results)): ?>

                    <div class="table-wrap">

                        <table>

                            <thead>
                                <tr>
                                    <th>Examination No.</th>
                                    <th>Admission No.</th>
                                    <th>Student Name</th>
                                    <th>Marks</th>
                                    <th>Grade</th>
                                    <th>Remarks</th>
                                </tr>
                            </thead>

                            <tbody>

                            <?php foreach ($results as $result): ?>

                                <tr>

                                    <td>
                                        <?php echo e($result["examination_number"]); ?>
                                    </td>

                                    <td>
                                        <?php echo e($result["admission_number"]); ?>
                                    </td>

                                    <td>
                                        <span class="primary-cell">
                                            <?php echo e($result["student_name"]); ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?php echo e(
                                            $result["marks"] !== null
                                                ? $result["marks"]
                                                : "-"
                                        ); ?>
                                    </td>

                                    <td>
                                        <?php echo e(
                                            $result["grade"] !== null
                                                ? $result["grade"]
                                                : "-"
                                        ); ?>
                                    </td>

                                    <td>
                                        <?php echo e(
                                            $result["remarks"] !== null
                                                ? $result["remarks"]
                                                : "-"
                                        ); ?>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php else: ?>

                    <div class="empty-state">

                        <div class="empty-state-icon">▤</div>

                        <h3>No student results available</h3>

                        <p>
                            No candidates or results have been recorded for
                            this examination.
                        </p>

                    </div>

                <?php endif; ?>

            </section>


            <!-- ========================================================
                 WORKFLOW ACTION
            ========================================================= -->
            <section class="card">

                <div class="card-header">

                    <div>
                        <h3>Examination Workflow</h3>

                        <p>
                            The available action depends on the current
                            examination status.
                        </p>
                    </div>

                </div>

                <div class="card-body">

                    <?php if ($exam["status"] === "SUBMITTED"): ?>

                        <div class="action-panel">

                            <div>
                                <h3>Ready for Approval</h3>

                                <p>
                                    Review the student results above. If the
                                    results are correct and complete, approve
                                    this examination for publication.
                                </p>
                            </div>

                            <div class="action-buttons">

                                <a
                                    href="dashboard.php"
                                    class="btn btn-secondary"
                                >
                                    Back
                                </a>

                                <form method="POST" action="">
                                    <input
                                        type="hidden"
                                        name="action"
                                        value="approve"
                                    >

                                    <button
                                        type="submit"
                                        class="btn btn-primary"
                                    >
                                        Approve Examination
                                    </button>
                                </form>

                            </div>

                        </div>


                    <?php elseif ($exam["status"] === "APPROVED"): ?>

                        <div class="action-panel">

                            <div>
                                <h3>Ready for Publication</h3>

                                <p>
                                    This examination has been approved and can
                                    now be published to make the results
                                    available to authorized result viewers.
                                </p>
                            </div>

                            <div class="action-buttons">

                                <a
                                    href="dashboard.php"
                                    class="btn btn-secondary"
                                >
                                    Back
                                </a>

                                <form method="POST" action="">
                                    <input
                                        type="hidden"
                                        name="action"
                                        value="publish"
                                    >

                                    <button
                                        type="submit"
                                        class="btn btn-success"
                                    >
                                        Publish Examination
                                    </button>
                                </form>

                            </div>

                        </div>


                    <?php elseif ($exam["status"] === "PUBLISHED"): ?>

                        <div class="published-panel">

                            <strong>
                                ✓ Examination Published
                            </strong>

                            <span>
                                This examination has already been published.
                                No further approval or publication action is
                                required.
                            </span>

                        </div>

                        <div style="margin-top:14px;">
                            <a
                                href="dashboard.php"
                                class="btn btn-secondary"
                            >
                                Back to Dashboard
                            </a>
                        </div>


                    <?php else: ?>

                        <div class="published-panel" style="background:#f7f9fc;border-color:var(--border);">
                            <strong style="color:var(--heading);">
                                Current Status: <?php echo e(status_label($exam["status"])); ?>
                            </strong>

                            <span>
                                No approval or publication action is available
                                for this examination at its current stage.
                            </span>
                        </div>

                        <div style="margin-top:14px;">
                            <a
                                href="dashboard.php"
                                class="btn btn-secondary"
                            >
                                Back to Dashboard
                            </a>
                        </div>

                    <?php endif; ?>

                </div>

            </section>


            <footer class="page-footer">
                &copy; <?php echo date("Y"); ?>
                Student Results Management System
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
