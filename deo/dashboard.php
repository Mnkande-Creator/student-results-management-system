<?php
require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (!in_array($_SESSION["role_code"] ?? "", ["DEO_PRIMARY", "DEO_SECONDARY"], true)) {
    http_response_code(403);
    die("Access denied.");
}

$department_id = (int)($_SESSION["department_id"] ?? 0);
$first_name = $_SESSION["first_name"] ?? "";
$middle_name = $_SESSION["middle_name"] ?? "";
$last_name = $_SESSION["last_name"] ?? "";
$role_name = $_SESSION["role_name"] ?? "District Education Officer";
$username = $_SESSION["username"] ?? "";

$full_name = trim($first_name . " " . ($middle_name !== "" ? $middle_name . " " : "") . $last_name);
if ($full_name === "") {
    $full_name = $username !== "" ? $username : "DEO";
}

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

/* Department */
$departmentStmt = $pdo->prepare("\n    SELECT department_id, department_name\n    FROM education_departments\n    WHERE department_id = ?\n");
$departmentStmt->execute([$department_id]);
$department = $departmentStmt->fetch(PDO::FETCH_ASSOC);

if (!$department) {
    http_response_code(404);
    die("Education department not found.");
}

/* Academic years: the actual schema is academic_year_id, year, status, created_at. */
$yearStmt = $pdo->query("\n    SELECT academic_year_id, year, status\n    FROM academic_years\n    ORDER BY year DESC, academic_year_id DESC\n");
$academic_years = $yearStmt->fetchAll(PDO::FETCH_ASSOC);

$selected_year_id = isset($_GET["academic_year_id"]) ? (int)$_GET["academic_year_id"] : 0;
$valid_year_ids = array_map(static fn($row) => (int)$row["academic_year_id"], $academic_years);

if (!in_array($selected_year_id, $valid_year_ids, true)) {
    $selected_year_id = 0;
    foreach ($academic_years as $academic_year) {
        if (($academic_year["status"] ?? "") === "ACTIVE") {
            $selected_year_id = (int)$academic_year["academic_year_id"];
            break;
        }
    }
    if ($selected_year_id === 0 && !empty($academic_years)) {
        $selected_year_id = (int)$academic_years[0]["academic_year_id"];
    }
}

$selected_year = null;
foreach ($academic_years as $academic_year) {
    if ((int)$academic_year["academic_year_id"] === $selected_year_id) {
        $selected_year = $academic_year;
        break;
    }
}

/* Published examinations in the DEO's department. */
$examStmt = $pdo->prepare("\n    SELECT\n        e.examination_id,\n        e.academic_year_id,\n        e.status,\n        e.examination_type,\n        ep.period_name,\n        c.class_id,\n        c.class_name,\n        c.level_number,\n        c.stream,\n        s.subject_id,\n        s.subject_code,\n        s.subject_name,\n        sch.school_id,\n        sch.school_name,\n        COUNT(DISTINCT ec.candidate_id) AS total_candidates,\n        COUNT(DISTINCT r.result_id) AS total_results\n    FROM examinations e\n    JOIN examination_periods ep\n        ON e.examination_period_id = ep.examination_period_id\n    JOIN class_subjects cs\n        ON e.class_subject_id = cs.class_subject_id\n    JOIN classes c\n        ON cs.class_id = c.class_id\n    JOIN subjects s\n        ON cs.subject_id = s.subject_id\n    JOIN schools sch\n        ON c.school_id = sch.school_id\n    JOIN education_departments ed\n        ON sch.department_id = ed.department_id\n    LEFT JOIN examination_candidates ec\n        ON e.examination_id = ec.examination_id\n    LEFT JOIN results r\n        ON r.examination_id = e.examination_id\n       AND r.student_id = ec.student_id\n    WHERE e.status = 'PUBLISHED'\n      AND ed.department_id = ?\n    GROUP BY\n        e.examination_id, e.academic_year_id, e.status, e.examination_type,\n        ep.period_name, c.class_id, c.class_name, c.level_number, c.stream,\n        s.subject_id, s.subject_code, s.subject_name, sch.school_id, sch.school_name\n    ORDER BY e.academic_year_id DESC, sch.school_name, c.level_number,\n             c.class_name, s.subject_name, e.examination_id DESC\n");
$examStmt->execute([$department_id]);
$all_published_examinations = $examStmt->fetchAll(PDO::FETCH_ASSOC);

$year_examinations = array_values(array_filter(
    $all_published_examinations,
    static fn($exam) => (int)$exam["academic_year_id"] === $selected_year_id
));

/* Summary for selected academic year. */
$total_examinations = count($year_examinations);
$total_schools = count(array_unique(array_map(static fn($row) => (int)$row["school_id"], $year_examinations)));
$total_candidates = 0;
$total_results = 0;
foreach ($year_examinations as $exam) {
    $total_candidates += (int)$exam["total_candidates"];
    $total_results += (int)$exam["total_results"];
}

$averageStmt = $pdo->prepare("\n    SELECT AVG(r.marks) AS average_mark\n    FROM results r\n    JOIN examinations e ON r.examination_id = e.examination_id\n    JOIN class_subjects cs ON e.class_subject_id = cs.class_subject_id\n    JOIN classes c ON cs.class_id = c.class_id\n    JOIN schools sch ON c.school_id = sch.school_id\n    WHERE e.status = 'PUBLISHED'\n      AND e.academic_year_id = ?\n      AND sch.department_id = ?\n      AND r.marks IS NOT NULL\n");
$averageStmt->execute([$selected_year_id, $department_id]);
$average_mark = $averageStmt->fetchColumn();

$gradeStmt = $pdo->prepare("\n    SELECT r.grade, COUNT(*) AS total\n    FROM results r\n    JOIN examinations e ON r.examination_id = e.examination_id\n    JOIN class_subjects cs ON e.class_subject_id = cs.class_subject_id\n    JOIN classes c ON cs.class_id = c.class_id\n    JOIN schools sch ON c.school_id = sch.school_id\n    WHERE e.status = 'PUBLISHED'\n      AND e.academic_year_id = ?\n      AND sch.department_id = ?\n      AND r.grade IS NOT NULL\n      AND r.grade <> ''\n    GROUP BY r.grade\n    ORDER BY FIELD(r.grade, 'A','B','C','D','E','F'), r.grade\n");
$gradeStmt->execute([$selected_year_id, $department_id]);
$grade_distribution = $gradeStmt->fetchAll(PDO::FETCH_ASSOC);

/* Filter option data is derived only from published examinations in the selected year. */
$schools = [];
$classes = [];
$subjects = [];
foreach ($year_examinations as $exam) {
    $schools[(int)$exam["school_id"]] = [
        "school_id" => (int)$exam["school_id"],
        "school_name" => $exam["school_name"]
    ];
    $classes[(int)$exam["class_id"]] = [
        "class_id" => (int)$exam["class_id"],
        "school_id" => (int)$exam["school_id"],
        "class_name" => $exam["class_name"],
        "stream" => $exam["stream"]
    ];
    $subjects[(int)$exam["subject_id"]] = [
        "subject_id" => (int)$exam["subject_id"],
        "class_id" => (int)$exam["class_id"],
        "subject_code" => $exam["subject_code"],
        "subject_name" => $exam["subject_name"]
    ];
}

$selected_school_id = isset($_GET["school_id"]) ? (int)$_GET["school_id"] : 0;
$selected_class_id = isset($_GET["class_id"]) ? (int)$_GET["class_id"] : 0;
$selected_subject_id = isset($_GET["subject_id"]) ? (int)$_GET["subject_id"] : 0;
$selected_examination_id = isset($_GET["examination_id"]) ? (int)$_GET["examination_id"] : 0;

$selected_exam = null;
foreach ($year_examinations as $exam) {
    if ((int)$exam["examination_id"] === $selected_examination_id) {
        $selected_exam = $exam;
        break;
    }
}

if ($selected_exam) {
    $selected_school_id = (int)$selected_exam["school_id"];
    $selected_class_id = (int)$selected_exam["class_id"];
    $selected_subject_id = (int)$selected_exam["subject_id"];
}

$year_label = $selected_year ? (string)$selected_year["year"] : "-";
$department_name = $department["department_name"];
$welcome_image = "../assets/images/deo-welcome.jpg";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>DEO Dashboard | SRMS</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        /* DEO dashboard presentation layer. Kept self-contained so it cannot inherit a broken layout. */
        :root {
            --deo-blue: #0876d1;
            --deo-dark: #24415f;
            --deo-text: #304761;
            --deo-muted: #8090a4;
            --deo-bg: #f4f7fb;
            --deo-border: #dfe7f0;
            --deo-card: #ffffff;
        }
        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body { margin: 0; background: var(--deo-bg); color: var(--deo-text); font-family: Arial, Helvetica, sans-serif; }
        .deo-shell { min-height: 100vh; display: flex; }
        .deo-sidebar { width: 250px; flex: 0 0 250px; background: #fff; border-right: 1px solid var(--deo-border); display: flex; flex-direction: column; position: fixed; inset: 0 auto 0 0; z-index: 100; }
        .deo-brand { padding: 25px 22px 22px; border-bottom: 1px solid #edf1f5; display: flex; align-items: center; gap: 12px; }
        .deo-brand img { width: 46px; height: 46px; object-fit: contain; }
        .deo-brand strong { display:block; color: var(--deo-blue); font-size: 23px; letter-spacing: .3px; }
        .deo-brand span { display:block; color: #8796a8; font-size: 11px; margin-top: 3px; }
        .deo-nav { padding: 18px 12px; flex: 1; }
        .deo-nav-label { color: #9aa7b7; font-size: 10px; font-weight: 700; letter-spacing: 1.2px; padding: 0 12px 10px; }
        .deo-nav a { display:flex; align-items:center; gap:13px; padding: 13px 13px; margin-bottom: 6px; border-radius: 12px; color: #53677f; text-decoration:none; font-weight:600; font-size:14px; }
        .deo-nav a:hover, .deo-nav a.active { background:#edf6ff; color:var(--deo-blue); }
        .deo-nav-icon { width:24px; text-align:center; font-size:17px; }
        .deo-sidebar-bottom { padding: 16px; border-top:1px solid #edf1f5; }
        .deo-user-box { background:#f7f9fc; border:1px solid var(--deo-border); border-radius:13px; padding:13px 14px; margin-bottom:12px; }
        .deo-user-box strong { display:block; font-size:13px; color:var(--deo-dark); }
        .deo-user-box span { display:block; color:#8b99aa; font-size:11px; margin-top:4px; }
        .deo-logout { display:block; text-align:center; padding:11px; border-radius:10px; background:#fff1f1; color:#d93434; font-weight:700; text-decoration:none; font-size:13px; }
        .deo-main { margin-left:250px; min-width:0; flex:1; }
        .deo-topbar { height:78px; background:#fff; border-bottom:1px solid var(--deo-border); display:flex; align-items:center; justify-content:space-between; padding:0 30px; position:sticky; top:0; z-index:50; }
        .deo-top-title h1 { margin:0; color:var(--deo-dark); font-size:19px; }
        .deo-top-title p { margin:4px 0 0; color:#8a99aa; font-size:12px; }
        .deo-top-right { display:flex; align-items:center; gap:16px; }
        .deo-top-user { text-align:right; }
        .deo-top-user strong { display:block; color:var(--deo-dark); font-size:13px; }
        .deo-top-user span { display:block; color:#8a99aa; font-size:11px; margin-top:3px; }
        .deo-top-logo { width:44px; height:44px; object-fit:contain; }
        .deo-mobile { display:none; border:0; background:#edf6ff; color:var(--deo-blue); width:38px; height:38px; border-radius:9px; font-size:20px; cursor:pointer; }
        .deo-content { padding: 28px 30px 40px; max-width: 1600px; margin:0 auto; }
        .deo-welcome { min-height:270px; background:#f8fbff; border:1px solid #dce7f2; border-radius:20px; overflow:hidden; display:grid; grid-template-columns: 1.25fr .75fr; margin-bottom:24px; }
        .deo-welcome-copy { padding:38px 40px; display:flex; flex-direction:column; justify-content:center; }
        .deo-eyebrow { color:var(--deo-blue); font-size:11px; font-weight:800; letter-spacing:1.5px; margin-bottom:10px; }
        .deo-welcome h2 { margin:0; color:var(--deo-dark); font-size:34px; line-height:1.15; }
        .deo-welcome h2 span { color:var(--deo-blue); }
        .deo-welcome p { max-width:720px; margin:14px 0 18px; color:#61758d; font-size:14px; line-height:1.7; }
        .deo-dept-pill { display:inline-flex; width:max-content; padding:9px 13px; border:1px solid #d8e5f2; background:#fff; border-radius:9px; color:#4e647d; font-size:12px; font-weight:700; }
        .deo-welcome-image { min-height:270px; background:#e9f1f8; }
        .deo-welcome-image img { width:100%; height:100%; display:block; object-fit:cover; object-position:center; }
        .deo-stats { display:grid; grid-template-columns: repeat(5, minmax(0,1fr)); gap:16px; margin-bottom:24px; }
        .deo-stat { background:#fff; border:1px solid var(--deo-border); border-radius:15px; padding:18px 20px; min-height:120px; box-shadow:0 5px 18px rgba(40,65,90,.035); }
        .deo-stat-label { color:#8797a9; font-size:10px; font-weight:800; letter-spacing:1px; text-transform:uppercase; }
        .deo-stat-value { margin-top:9px; font-size:28px; font-weight:800; color:var(--deo-dark); }
        .deo-stat-note { margin-top:5px; color:#9aa8b8; font-size:11px; }
        .deo-card { background:#fff; border:1px solid var(--deo-border); border-radius:17px; margin-bottom:24px; box-shadow:0 6px 22px rgba(40,65,90,.035); }
        .deo-card-head { padding:23px 26px 18px; display:flex; align-items:flex-start; justify-content:space-between; gap:20px; border-bottom:1px solid #edf1f5; }
        .deo-card-head h2 { margin:0; color:var(--deo-dark); font-size:20px; }
        .deo-card-head p { margin:6px 0 0; color:#8797a9; font-size:12px; line-height:1.5; }
        .deo-card-body { padding:22px 26px 26px; }
        .selector-grid { display:grid; grid-template-columns:repeat(5, minmax(0,1fr)); gap:14px; }
        .selector-item label { display:block; color:#52677e; font-size:11px; font-weight:800; margin-bottom:7px; }
        .selector-item select { width:100%; height:45px; border:1px solid #d7e1eb; border-radius:10px; padding:0 12px; background:#fff; color:#40566e; font-size:13px; outline:none; }
        .selector-item select:focus { border-color:var(--deo-blue); box-shadow:0 0 0 3px rgba(8,118,209,.08); }
        .selector-item select:disabled { background:#f5f7fa; color:#a2adba; cursor:not-allowed; }
        .selector-actions { display:flex; gap:10px; flex-wrap:wrap; margin-top:17px; }
        .deo-btn { display:inline-flex; align-items:center; justify-content:center; min-height:40px; padding:0 17px; border-radius:9px; border:1px solid transparent; text-decoration:none; cursor:pointer; font-weight:700; font-size:12px; }
        .deo-btn-primary { background:var(--deo-blue); color:#fff; }
        .deo-btn-primary:hover { background:#0668b9; }
        .deo-btn-secondary { background:#f1f5f9; color:#52677e; border-color:#e1e7ed; }
        .deo-btn-print { background:#eef8f2; color:#23834d; border-color:#dcefe3; }
        .selector-help { margin-top:12px; color:#9aa7b5; font-size:11px; }
        .match-table { width:100%; border-collapse:collapse; }
        .match-table th { text-align:left; background:#f8fafc; color:#8392a4; font-size:10px; letter-spacing:.5px; text-transform:uppercase; padding:12px 14px; border-bottom:1px solid #e8edf2; }
        .match-table td { padding:13px 14px; border-bottom:1px solid #edf1f5; color:#53677d; font-size:12px; }
        .match-table tr:last-child td { border-bottom:0; }
        .match-title { color:var(--deo-dark); font-weight:700; }
        .match-sub { color:#96a3b1; font-size:10px; margin-top:3px; }
        .published-badge { display:inline-flex; padding:5px 9px; border-radius:999px; background:#eaf8f0; color:#25804d; font-size:10px; font-weight:800; }
        .deo-lower-grid { display:grid; grid-template-columns:1.1fr .9fr; gap:24px; }
        .grade-grid { padding:22px 26px 26px; display:grid; grid-template-columns:repeat(6, minmax(0,1fr)); gap:10px; }
        .grade-item { background:#f8fafc; border:1px solid #e7edf3; border-radius:12px; padding:15px 10px; text-align:center; }
        .grade-item strong { display:block; color:var(--deo-blue); font-size:22px; }
        .grade-item span { display:block; margin-top:5px; color:#8a99aa; font-size:10px; }
        .empty-state { padding:35px 20px; text-align:center; color:#8997a8; font-size:12px; }
        .empty-state strong { display:block; color:#53677d; font-size:14px; margin-bottom:5px; }
        .deo-footer { text-align:center; color:#91a0b0; font-size:11px; padding:10px 0 2px; }
        @media (max-width: 1200px) {
            .deo-stats { grid-template-columns:repeat(3, minmax(0,1fr)); }
            .selector-grid { grid-template-columns:repeat(3, minmax(0,1fr)); }
            .deo-lower-grid { grid-template-columns:1fr; }
        }
        @media (max-width: 850px) {
            .deo-sidebar { transform:translateX(-100%); transition:transform .2s ease; box-shadow:10px 0 30px rgba(20,45,70,.12); }
            .deo-sidebar.open { transform:translateX(0); }
            .deo-main { margin-left:0; }
            .deo-mobile { display:inline-block; }
            .deo-topbar { padding:0 16px; }
            .deo-top-title { display:flex; align-items:center; gap:10px; }
            .deo-top-user { display:none; }
            .deo-content { padding:18px 16px 30px; }
            .deo-welcome { grid-template-columns:1fr; }
            .deo-welcome-image { height:210px; min-height:0; }
            .deo-welcome-copy { padding:28px 24px; }
            .deo-welcome h2 { font-size:28px; }
            .deo-stats { grid-template-columns:repeat(2, minmax(0,1fr)); }
            .selector-grid { grid-template-columns:1fr 1fr; }
        }
        @media (max-width: 560px) {
            .deo-stats, .selector-grid { grid-template-columns:1fr; }
            .deo-card-head { padding:20px 18px 16px; }
            .deo-card-body { padding:18px; }
            .grade-grid { grid-template-columns:repeat(3, minmax(0,1fr)); padding:18px; }
            .match-table { min-width:700px; }
            .table-scroll { overflow-x:auto; }
        }

        /* ============================================================
           SCHOOL ADMINISTRATOR BLUEPRINT — DEO APPLICATION CHROME
           This role keeps its existing DEO functionality/content, while
           adopting the shared navy SRMS shell used by the School Admin page.
        ============================================================ */
        .deo-sidebar {
            width: 272px;
            flex: 0 0 272px;
            background: #102a43;
            border-right: 1px solid #173a55;
        }

        .deo-brand {
            min-height: 98px;
            padding: 16px 24px;
            border-bottom: 1px solid rgba(255,255,255,.08);
        }

        .deo-brand strong { color: #ffffff; }
        .deo-brand span { color: #9fb5c8; }

        .deo-nav { padding: 26px 14px; }
        .deo-nav-label { color: #7892a8; }
        .deo-nav a { color: #d6e2ec; }
        .deo-nav a:hover { background: #174568; color: #ffffff; }
        .deo-nav a.active { background: #1769a5; color: #ffffff; }
        .deo-nav-icon { color: inherit; }

        .deo-sidebar-bottom {
            padding: 16px;
            border-top: 1px solid rgba(255,255,255,.08);
        }

        .deo-user-box {
            background: #f7fafc;
            border-color: #dbe5ee;
        }

        .deo-user-box strong { color: #4d5868; }
        .deo-user-box span { color: #98a2b1; }

        .deo-main {
            margin-left: 272px;
            width: calc(100% - 272px);
        }

        .deo-topbar {
            min-height: 98px;
            height: 98px;
            padding: 0 34px;
            background: #102a43;
            border-bottom: 2px solid #0876d1;
        }

        .deo-top-title {
            position: absolute;
            left: 50%;
            transform: translateX(-50%);
            text-align: center;
        }

        .deo-top-title h1 {
            color: #ffffff;
            font-size: 24px;
        }

        .deo-top-title p {
            color: #a9bdcf;
            font-size: 11px;
        }

        .deo-top-right { margin-left: auto; }
        .deo-top-user strong { color: #ffffff; }
        .deo-top-user span { color: #a9bdcf; }
        .deo-top-logo { display: none; }

        .deo-content {
            padding: 36px 34px 44px;
        }

        .deo-welcome {
            min-height: 350px;
            border-radius: 18px;
            margin-bottom: 21px;
        }

        .deo-welcome-image { min-height: 350px; }

        .deo-stats {
            grid-template-columns: repeat(5, minmax(0,1fr));
            gap: 18px;
            margin-bottom: 21px;
        }

        .deo-stat {
            min-height: 122px;
            padding: 21px;
            border-radius: 13px;
            box-shadow: 0 6px 20px rgba(28,61,88,.055);
        }

        .deo-stat-label {
            color: #8995a7;
            font-size: 10px;
            letter-spacing: .75px;
        }

        .deo-stat-value {
            margin-top: 8px;
            color: #25344a;
            font-size: 27px;
        }

        .deo-stat-note {
            margin-top: 5px;
            color: #98a2b1;
            font-size: 10px;
        }

        .deo-card {
            margin-bottom: 21px;
            border-radius: 14px;
        }

        @media (max-width: 1200px) {
            .deo-stats { grid-template-columns: repeat(3, minmax(0,1fr)); }
        }

        @media (max-width: 850px) {
            .deo-sidebar { width: 272px; flex-basis: 272px; }
            .deo-main { width: 100%; margin-left: 0; }
            .deo-topbar { padding: 0 22px; }
            .deo-top-title { position: static; transform: none; text-align: left; }
            .deo-top-title h1 { font-size: 20px; }
            .deo-content { padding: 25px 20px 35px; }
        }

        @media (max-width: 650px) {
            .deo-top-title h1 { font-size: 18px; }
            .deo-top-title p { font-size: 10px; }
            .deo-top-user { display: none; }
            .deo-content { padding: 22px 16px 32px; }
            .deo-stats { grid-template-columns: 1fr; }
        }

        /* Final SRMS dashboard standards: preserve all existing PHP and explorer behavior. */
        .deo-sidebar { width: 250px; flex: 0 0 250px; background: #143754; border-right: 0; }
        .deo-brand { min-height: 80px; padding: 12px 18px; border-bottom: 0; }
        .deo-brand strong { color: #fff; }
        .deo-brand span { color: #a9bdd0; }
        .deo-nav { padding: 22px 12px; }
        .deo-nav-label { color: #7892a8; }
        .deo-nav a { color: #d6e2ec; }
        .deo-nav a:hover { background: #1b4a69; color: #fff; }
        .deo-nav a.active { background: #22618a; color: #fff; }
        .deo-sidebar-bottom { border-top: 0; }
        .deo-main {
            margin-left: 250px;
            width: calc(100% - 250px);
        }
        .deo-topbar { min-height: 80px; height: 80px; padding: 0 20px; background: #143754; border-bottom: 0; }
        .deo-top-title {
            position: absolute;
            left: 50%;
            transform: translateX(-50%);
            text-align: center;
        }
        .deo-top-title h1 { color: #fff; font-size: 21px; }
        .deo-top-title p { color: #a9bdd0; }
        .deo-top-user strong { color: #fff; }
        .deo-top-user span { color: #a9bdd0; }
        .deo-top-logo { display: none; }
        .deo-content { padding: 28px 20px 42px; }
        .deo-welcome { min-height: 320px; border-radius: 16px; }
        .deo-welcome-image { min-height: 320px; }
        .deo-stats { grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 14px; }
        .deo-stat { min-height: 120px; padding: 18px; }
        @media (max-width: 1200px) {
            .deo-stats { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .selector-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }
        @media (max-width: 850px) {
            .deo-sidebar { width: 250px; flex-basis: 250px; }
            .deo-main { width: 100%; margin-left: 0; }
            .deo-topbar { min-height: 80px; height: 80px; padding: 0 16px; }
            .deo-top-title { position: static; transform: none; text-align: left; }
            .deo-top-title h1 { font-size: 20px; }
            .deo-content { padding: 22px 16px 32px; }
            .deo-welcome { grid-template-columns: 1fr; }
            .deo-welcome-image { height: 210px; min-height: 0; }
            .deo-welcome-copy { padding: 28px 24px; }
            .deo-welcome h2 { font-size: 28px; }
            .deo-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .selector-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 560px) {
            .deo-stats, .selector-grid { grid-template-columns: 1fr; }
            .deo-card-head { padding: 20px 18px 16px; }
            .deo-card-body { padding: 18px; }
            .grade-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); padding: 18px; }
            .match-table { min-width: 700px; }
            .table-scroll { overflow-x: auto; }
        }

    </style>
</head>
<body>
<div class="deo-shell">
    <aside class="deo-sidebar" id="deoSidebar">
        <div class="deo-brand">
            <img src="../assets/images/srms-logo.png" alt="SRMS">
            <div><strong>SRMS</strong><span>District Education Officer Portal</span></div>
        </div>
        <nav class="deo-nav">
            <div class="deo-nav-label">MAIN MENU</div>
            <a href="#dashboard" class="active"><span class="deo-nav-icon">⌂</span><span>Dashboard</span></a>
            <a href="#results"><span class="deo-nav-icon">▤</span><span>Results</span></a>
            <a href="#statistics"><span class="deo-nav-icon">▥</span><span>Statistics</span></a>
        </nav>
        <div class="deo-sidebar-bottom">
            <div class="deo-user-box">
                <strong><?php echo e($full_name); ?></strong>
                <span><?php echo e($role_name); ?></span>
            </div>
            <a class="deo-logout" href="../auth/logout.php">Logout</a>
        </div>
    </aside>

    <div class="deo-main">
        <header class="deo-topbar">
            <div class="deo-top-title">
                <button class="deo-mobile" id="deoMobile" type="button" aria-label="Open menu">☰</button>
                <div>
                    <h1>Student Results Management System</h1>
                </div>
            </div>
            <div class="deo-top-right">
                <div class="deo-top-user">
                    <strong><?php echo e($full_name); ?></strong>
                    <span><?php echo e($role_name); ?></span>
                </div>
            </div>
        </header>

        <main class="deo-content" id="dashboard">
            <section class="deo-welcome">
                <div class="deo-welcome-copy">
                    <div class="deo-eyebrow">DISTRICT EDUCATION OFFICE</div>
                    <h2>Welcome back, <span><?php echo e($first_name !== "" ? $first_name : $full_name); ?>!</span></h2>
                    <p>Monitor published academic results across your education department, review performance by school, class and subject, and generate printable result reports from one central workspace.</p>
                    <div class="deo-dept-pill"><?php echo e($department_name); ?></div>
                </div>
                <div class="deo-welcome-image">
                    <img src="<?php echo e($welcome_image); ?>" alt="District Education Officer at work">
                </div>
            </section>

            <section class="deo-stats" aria-label="Academic year summary">
                <div class="deo-stat"><div class="deo-stat-label">Academic Year</div><div class="deo-stat-value"><?php echo e($year_label); ?></div><div class="deo-stat-note">Selected reporting period</div></div>
                <div class="deo-stat"><div class="deo-stat-label">Schools</div><div class="deo-stat-value"><?php echo $total_schools; ?></div><div class="deo-stat-note">With published results</div></div>
                <div class="deo-stat"><div class="deo-stat-label">Examinations</div><div class="deo-stat-value"><?php echo $total_examinations; ?></div><div class="deo-stat-note">Published examinations</div></div>
                <div class="deo-stat"><div class="deo-stat-label">Candidate Entries</div><div class="deo-stat-value"><?php echo $total_candidates; ?></div><div class="deo-stat-note">Across published examinations</div></div>
                <div class="deo-stat"><div class="deo-stat-label">Average Mark</div><div class="deo-stat-value"><?php echo $average_mark !== false && $average_mark !== null ? number_format((float)$average_mark, 2) : "-"; ?></div><div class="deo-stat-note">All published results</div></div>
            </section>

            <section class="deo-card" id="results">
                <div class="deo-card-head">
                    <div>
                        <h2>Results Explorer</h2>
                        <p>Select an academic year and narrow the published results by school, class, subject and examination.</p>
                    </div>
                </div>
                <div class="deo-card-body">
                    <div class="selector-grid">
                        <div class="selector-item">
                            <label for="academicYear">1. Academic Year</label>
                            <select id="academicYear">
                                <?php foreach ($academic_years as $academic_year): ?>
                                    <option value="<?php echo (int)$academic_year["academic_year_id"]; ?>" <?php echo (int)$academic_year["academic_year_id"] === $selected_year_id ? "selected" : ""; ?>>
                                        <?php echo e($academic_year["year"]); ?><?php echo $academic_year["status"] === "ACTIVE" ? " · Active" : ""; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="selector-item">
                            <label for="schoolSelect">2. School</label>
                            <select id="schoolSelect">
                                <option value="0">-- Select School --</option>
                            </select>
                        </div>
                        <div class="selector-item">
                            <label for="classSelect">3. Class</label>
                            <select id="classSelect" disabled>
                                <option value="0">-- Select Class --</option>
                            </select>
                        </div>
                        <div class="selector-item">
                            <label for="subjectSelect">4. Subject</label>
                            <select id="subjectSelect" disabled>
                                <option value="0">-- Select Subject --</option>
                            </select>
                        </div>
                        <div class="selector-item">
                            <label for="examSelect">5. Examination</label>
                            <select id="examSelect" disabled>
                                <option value="0">-- Select Examination --</option>
                            </select>
                        </div>
                    </div>
                    <div class="selector-actions">
                        <button type="button" class="deo-btn deo-btn-primary" id="viewBtn">View Selected Results</button>
                        <button type="button" class="deo-btn deo-btn-print" id="printBtn">Print Results</button>
                        <button type="button" class="deo-btn deo-btn-secondary" id="resetBtn">Reset</button>
                    </div>
                    <div class="selector-help" id="selectorHelp">Choose the academic year, then continue from left to right.</div>
                </div>
            </section>

            <section class="deo-card">
                <div class="deo-card-head">
                    <div>
                        <h2>Matching Published Examinations</h2>
                        <p>Published examinations available for the selected academic year and current explorer filters.</p>
                    </div>
                </div>
                <div class="table-scroll">
                    <?php if (!empty($year_examinations)): ?>
                    <table class="match-table">
                        <thead><tr><th>Examination</th><th>School</th><th>Class</th><th>Subject</th><th>Status</th><th>Candidates</th><th>Results</th><th>Action</th></tr></thead>
                        <tbody>
                        <?php foreach ($year_examinations as $exam): ?>
                            <tr>
                                <td><div class="match-title"><?php echo e($exam["period_name"]); ?></div><div class="match-sub"><?php echo e($exam["examination_type"]); ?></div></td>
                                <td><?php echo e($exam["school_name"]); ?></td>
                                <td><?php echo e($exam["class_name"]); ?><?php echo !empty($exam["stream"]) ? " · " . e($exam["stream"]) : ""; ?></td>
                                <td><div class="match-title"><?php echo e($exam["subject_name"]); ?></div><div class="match-sub"><?php echo e($exam["subject_code"]); ?></div></td>
                                <td><span class="published-badge">Published</span></td>
                                <td><?php echo (int)$exam["total_candidates"]; ?></td>
                                <td><?php echo (int)$exam["total_results"]; ?></td>
                                <td><a class="deo-btn deo-btn-secondary" href="view_results.php?examination_id=<?php echo (int)$exam["examination_id"]; ?>">View</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php else: ?>
                        <div class="empty-state"><strong>No Published Examinations</strong>There are no published examinations for the selected academic year in your department.</div>
                    <?php endif; ?>
                </div>
            </section>

            <div class="deo-lower-grid" id="statistics">
                <section class="deo-card">
                    <div class="deo-card-head">
                        <div><h2>Academic Year Statistics</h2><p>Summary of published results for <?php echo e($year_label); ?>.</p></div>
                    </div>
                    <div class="deo-card-body">
                        <div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;">
                            <div class="deo-stat" style="min-height:100px;padding:15px;"><div class="deo-stat-label">Published Schools</div><div class="deo-stat-value" style="font-size:24px;"><?php echo $total_schools; ?></div></div>
                            <div class="deo-stat" style="min-height:100px;padding:15px;"><div class="deo-stat-label">Published Exams</div><div class="deo-stat-value" style="font-size:24px;"><?php echo $total_examinations; ?></div></div>
                            <div class="deo-stat" style="min-height:100px;padding:15px;"><div class="deo-stat-label">Candidate Entries</div><div class="deo-stat-value" style="font-size:24px;"><?php echo $total_candidates; ?></div></div>
                            <div class="deo-stat" style="min-height:100px;padding:15px;"><div class="deo-stat-label">Results Recorded</div><div class="deo-stat-value" style="font-size:24px;"><?php echo $total_results; ?></div></div>
                        </div>
                    </div>
                </section>

                <section class="deo-card">
                    <div class="deo-card-head">
                        <div><h2>Grade Distribution</h2><p>All published results in <?php echo e($year_label); ?> for <?php echo e($department_name); ?>.</p></div>
                    </div>
                    <?php if (!empty($grade_distribution)): ?>
                        <div class="grade-grid">
                            <?php foreach ($grade_distribution as $grade): ?>
                                <div class="grade-item"><strong><?php echo e($grade["grade"]); ?></strong><span><?php echo (int)$grade["total"]; ?> result(s)</span></div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">No grade information is available for this academic year.</div>
                    <?php endif; ?>
                </section>
            </div>

            <div class="deo-footer">&copy; <?php echo date("Y"); ?> Student Results Management System</div>
        </main>
    </div>
</div>

<script>
const publishedExams = <?php echo json_encode($year_examinations, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;
const initialSelection = {
    school: <?php echo (int)$selected_school_id; ?>,
    classId: <?php echo (int)$selected_class_id; ?>,
    subject: <?php echo (int)$selected_subject_id; ?>,
    exam: <?php echo (int)$selected_examination_id; ?>
};

const academicYear = document.getElementById('academicYear');
const schoolSelect = document.getElementById('schoolSelect');
const classSelect = document.getElementById('classSelect');
const subjectSelect = document.getElementById('subjectSelect');
const examSelect = document.getElementById('examSelect');
const help = document.getElementById('selectorHelp');

function option(select, value, label) {
    const el = document.createElement('option');
    el.value = String(value);
    el.textContent = label;
    select.appendChild(el);
}

function resetSelect(select, placeholder, disabled = true) {
    select.innerHTML = '';
    option(select, 0, placeholder);
    select.value = '0';
    select.disabled = disabled;
}

function currentYearExams() {
    return publishedExams;
}

function populateSchools(preferred = 0) {
    const exams = currentYearExams();
    const map = new Map();
    exams.forEach(exam => map.set(String(exam.school_id), exam.school_name));
    resetSelect(schoolSelect, '-- Select School --', false);
    [...map.entries()].sort((a,b) => a[1].localeCompare(b[1])).forEach(([id,name]) => option(schoolSelect,id,name));
    if ([...map.keys()].includes(String(preferred))) schoolSelect.value = String(preferred);
}

function populateClasses(preferred = 0) {
    const schoolId = Number(schoolSelect.value);
    const map = new Map();
    currentYearExams().filter(exam => Number(exam.school_id) === schoolId).forEach(exam => {
        const label = exam.class_name + (exam.stream ? ' · ' + exam.stream : '');
        map.set(String(exam.class_id), label);
    });
    resetSelect(classSelect, '-- Select Class --', map.size === 0);
    [...map.entries()].sort((a,b) => a[1].localeCompare(b[1])).forEach(([id,label]) => option(classSelect,id,label));
    if ([...map.keys()].includes(String(preferred))) classSelect.value = String(preferred);
}

function populateSubjects(preferred = 0) {
    const schoolId = Number(schoolSelect.value);
    const classId = Number(classSelect.value);
    const map = new Map();
    currentYearExams().filter(exam => Number(exam.school_id) === schoolId && Number(exam.class_id) === classId).forEach(exam => {
        map.set(String(exam.subject_id), exam.subject_code + ' - ' + exam.subject_name);
    });
    resetSelect(subjectSelect, '-- Select Subject --', map.size === 0);
    [...map.entries()].sort((a,b) => a[1].localeCompare(b[1])).forEach(([id,label]) => option(subjectSelect,id,label));
    if ([...map.keys()].includes(String(preferred))) subjectSelect.value = String(preferred);
}

function populateExams(preferred = 0) {
    const schoolId = Number(schoolSelect.value);
    const classId = Number(classSelect.value);
    const subjectId = Number(subjectSelect.value);
    const matches = currentYearExams().filter(exam => Number(exam.school_id) === schoolId && Number(exam.class_id) === classId && Number(exam.subject_id) === subjectId);
    resetSelect(examSelect, '-- Select Examination --', matches.length === 0);
    matches.forEach(exam => {
        let label = exam.period_name + ' - ' + exam.subject_name;
        if (exam.examination_type) label += ' [' + exam.examination_type + ']';
        option(examSelect, exam.examination_id, label);
    });
    if (matches.some(exam => Number(exam.examination_id) === Number(preferred))) examSelect.value = String(preferred);
}

function updateHelp() {
    if (Number(schoolSelect.value) === 0) help.textContent = 'Choose a school to continue.';
    else if (Number(classSelect.value) === 0) help.textContent = 'Choose a class within the selected school.';
    else if (Number(subjectSelect.value) === 0) help.textContent = 'Choose a subject for the selected class.';
    else if (Number(examSelect.value) === 0) help.textContent = 'Choose a published examination to view or print its results.';
    else help.textContent = 'Examination selected. You can now view or print the published results.';
}

function refreshExplorer() {
    populateSchools(initialSelection.school);
    populateClasses(initialSelection.classId);
    populateSubjects(initialSelection.subject);
    populateExams(initialSelection.exam);
    updateHelp();
}

academicYear.addEventListener('change', () => {
    const url = new URL(window.location.href);
    url.search = '?academic_year_id=' + encodeURIComponent(academicYear.value) + '#results';
    window.location.href = url.toString();
});

schoolSelect.addEventListener('change', () => {
    populateClasses(0);
    populateSubjects(0);
    populateExams(0);
    updateHelp();
});
classSelect.addEventListener('change', () => {
    populateSubjects(0);
    populateExams(0);
    updateHelp();
});
subjectSelect.addEventListener('change', () => {
    populateExams(0);
    updateHelp();
});
examSelect.addEventListener('change', updateHelp);

document.getElementById('viewBtn').addEventListener('click', () => {
    const id = Number(examSelect.value);
    if (!id) { alert('Please select a published examination first.'); return; }
    window.location.href = 'view_results.php?examination_id=' + encodeURIComponent(id);
});

document.getElementById('printBtn').addEventListener('click', () => {
    const id = Number(examSelect.value);
    if (!id) { alert('Please select a published examination first.'); return; }
    window.open('print_results.php?examination_id=' + encodeURIComponent(id), '_blank');
});

document.getElementById('resetBtn').addEventListener('click', () => {
    window.location.href = 'dashboard.php#results';
});

const mobile = document.getElementById('deoMobile');
const sidebar = document.getElementById('deoSidebar');
if (mobile) mobile.addEventListener('click', () => sidebar.classList.toggle('open'));
document.querySelectorAll('.deo-nav a').forEach(link => link.addEventListener('click', () => sidebar.classList.remove('open')));

refreshExplorer();
</script>
</body>
</html>
