<?php
require_once "../config/database.php";
require_once "../includes/auth.php";
if (!is_logged_in()) { header("Location: ../auth/login.php"); exit; }
if (($_SESSION["role_code"] ?? "") !== "SCHOOL_ADMIN") { http_response_code(403); die("Access denied."); }
$page = strtolower(trim((string)($_GET["page"] ?? "dashboard")));
$allowedPages = ["dashboard","students","parent_registration","subscription","payments","school_profile","users"];
if (!in_array($page, $allowedPages, true)) { $page = "dashboard"; }
require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role_code"] ?? "") !== "SCHOOL_ADMIN") {
    http_response_code(403);
    die("Access denied.");
}

$user_id = (int)($_SESSION["user_id"] ?? 0);
$school_id = (int)($_SESSION["school_id"] ?? 0);

if ($school_id <= 0) {
    http_response_code(403);
    die("School access scope is not configured for this account.");
}

$first_name = $_SESSION["first_name"] ?? "";
$middle_name = $_SESSION["middle_name"] ?? "";
$last_name = $_SESSION["last_name"] ?? "";
$role_name = $_SESSION["role_name"] ?? "School Administrator";

function e(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

$full_name = trim(
    $first_name . " " .
    ($middle_name !== "" ? $middle_name . " " : "") .
    $last_name
);

if ($full_name === "") {
    $full_name = $_SESSION["username"] ?? "School Administrator";
}



/* ============================================================
   SCHOOL INFORMATION
============================================================ */
$schoolStmt = $pdo->prepare("
    SELECT
        school_id,
        school_code,
        school_name,
        school_type,
        department_id
    FROM schools
    WHERE school_id = ?
    LIMIT 1
");
$schoolStmt->execute([$school_id]);
$school = $schoolStmt->fetch(PDO::FETCH_ASSOC);

if (!$school) {
    http_response_code(404);
    die("School not found.");
}

/* ============================================================
   CURRENT ACTIVE SUBSCRIPTION
============================================================ */
$subscriptionStmt = $pdo->prepare("
    SELECT
        s.subscription_id,
        s.start_date,
        s.end_date,
        s.status,
        p.plan_id,
        p.plan_name,
        p.duration_months,
        p.price,
        p.description
    FROM subscriptions s
    INNER JOIN subscription_plans p
        ON p.plan_id = s.plan_id
    WHERE s.school_id = ?
      AND s.status = 'ACTIVE'
      AND CURRENT_DATE BETWEEN s.start_date AND s.end_date
    ORDER BY s.end_date DESC, s.subscription_id DESC
    LIMIT 1
");
$subscriptionStmt->execute([$school_id]);
$subscription = $subscriptionStmt->fetch(PDO::FETCH_ASSOC);

/* ============================================================
   LATEST SUBSCRIPTION RECORD
============================================================ */
$latestSubscription = null;

if (!$subscription) {
    $latestSubscriptionStmt = $pdo->prepare("
        SELECT
            s.subscription_id,
            s.start_date,
            s.end_date,
            s.status,
            p.plan_name,
            p.duration_months,
            p.price
        FROM subscriptions s
        INNER JOIN subscription_plans p
            ON p.plan_id = s.plan_id
        WHERE s.school_id = ?
        ORDER BY s.end_date DESC, s.subscription_id DESC
        LIMIT 1
    ");
    $latestSubscriptionStmt->execute([$school_id]);
    $latestSubscription = $latestSubscriptionStmt->fetch(PDO::FETCH_ASSOC);
}

/* ============================================================
   DASHBOARD STATISTICS
============================================================ */

$studentStmt = $pdo->prepare("
    SELECT COUNT(DISTINCT se.student_id)
    FROM student_enrollments se
    INNER JOIN classes c
        ON c.class_id = se.class_id
    WHERE c.school_id = ?
");
$studentStmt->execute([$school_id]);
$studentCount = (int)$studentStmt->fetchColumn();

$teacherStmt = $pdo->prepare("
    SELECT COUNT(DISTINCT ta.teacher_user_id)
    FROM teacher_assignments ta
    INNER JOIN classes c
        ON c.class_id = ta.class_id
    WHERE c.school_id = ?
      AND ta.assignment_status = 'ACTIVE'
");
$teacherStmt->execute([$school_id]);
$teacherCount = (int)$teacherStmt->fetchColumn();

$examStmt = $pdo->prepare("
    SELECT COUNT(DISTINCT e.examination_id)
    FROM examinations e
    INNER JOIN class_subjects cs
        ON cs.class_subject_id = e.class_subject_id
    INNER JOIN classes c
        ON c.class_id = cs.class_id
    WHERE c.school_id = ?
      AND e.status = 'PUBLISHED'
");
$examStmt->execute([$school_id]);
$publishedExamCount = (int)$examStmt->fetchColumn();

$resultStmt = $pdo->prepare("
    SELECT COUNT(r.result_id)
    FROM results r
    INNER JOIN examinations e
        ON e.examination_id = r.examination_id
    INNER JOIN class_subjects cs
        ON cs.class_subject_id = e.class_subject_id
    INNER JOIN classes c
        ON c.class_id = cs.class_id
    WHERE c.school_id = ?
      AND e.status = 'PUBLISHED'
");
$resultStmt->execute([$school_id]);
$publishedResultCount = (int)$resultStmt->fetchColumn();

/* ============================================================
   SUBSCRIPTION DISPLAY VALUES
============================================================ */
$subscriptionStatus = "NOT SUBSCRIBED";
$subscriptionClass = "badge-danger";
$planName = "No active plan";
$subscriptionStart = null;
$subscriptionEnd = null;
$subscriptionPrice = null;
$daysRemaining = null;

if ($subscription) {
    $subscriptionStatus = "ACTIVE";
    $subscriptionClass = "badge-success";
    $planName = $subscription["plan_name"];
    $subscriptionStart = $subscription["start_date"];
    $subscriptionEnd = $subscription["end_date"];
    $subscriptionPrice = $subscription["price"];

    $today = new DateTime("today");
    $endDate = new DateTime($subscriptionEnd);
    $daysRemaining = (int)$today->diff($endDate)->format("%r%a");
} elseif ($latestSubscription) {
    $subscriptionStatus = $latestSubscription["status"];

    $subscriptionClass = in_array(
        $subscriptionStatus,
        ["EXPIRED", "SUSPENDED"],
        true
    ) ? "badge-danger" : (
        $subscriptionStatus === "PENDING"
            ? "badge-warning"
            : "badge-secondary"
    );

    $planName = $latestSubscription["plan_name"];
    $subscriptionStart = $latestSubscription["start_date"];
    $subscriptionEnd = $latestSubscription["end_date"];
    $subscriptionPrice = $latestSubscription["price"];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>School Administration | SRMS</title>
<style>

:root{--sa-navy:#143754;--sa-blue:#0876d1;--sa-bg:#f5f8fc;--sa-border:#dfe7ef;--sa-heading:#233b53;--sa-text:#68788a;--sa-muted:#93a0ae}
*{box-sizing:border-box}html,body{margin:0;min-height:100%;font-family:"Poppins","Segoe UI",Arial,Helvetica,sans-serif;background:var(--sa-bg);color:var(--sa-text)}a{text-decoration:none}
.sa-sidebar{width:250px;min-height:100vh;position:fixed;left:0;top:0;bottom:0;background:var(--sa-navy);color:#fff;z-index:100}
.sa-brand{min-height:80px;display:flex;align-items:center;gap:11px;padding:13px 18px;border-bottom:1px solid rgba(255,255,255,.08)}
.sa-brand img{width:52px;height:52px;object-fit:contain}.sa-brand-title{margin:0;font-size:21px;color:#fff}.sa-brand-subtitle{margin-top:4px;color:#a9bdd0;font-size:11px}
.sa-menu-label{padding:28px 22px 10px;color:#7f9ab1;font-size:10px;font-weight:700;letter-spacing:1px}
.sa-nav{padding:0 10px}.sa-nav-link{display:flex;align-items:center;gap:12px;min-height:46px;padding:0 13px;margin-bottom:5px;border-radius:8px;color:#c7d4df;font-size:13px;font-weight:600;cursor:pointer;transition:.15s}
.sa-nav-link:hover{background:rgba(8,118,209,.25);color:#fff}.sa-nav-link.active{background:#1979bd;color:#fff}.sa-nav-icon{width:22px;text-align:center}.sa-nav-link.logout{margin-top:22px}
.sa-main{width:calc(100% - 250px);margin-left:250px;min-height:100vh}.sa-topbar{height:80px;background:var(--sa-navy);border-bottom:3px solid var(--sa-blue);display:flex;align-items:center;justify-content:space-between;padding:0 20px;color:#fff;position:sticky;top:0;z-index:90}
.sa-topbar-title{flex:1;text-align:center}.sa-topbar-title h1{margin:0;font-size:28px;color:#fff}.sa-topbar-user{min-width:210px;text-align:right}.sa-topbar-user strong{display:block;color:#fff;font-size:14px}.sa-topbar-user span{display:block;margin-top:3px;color:#b7c8d7;font-size:11px}
.sa-content{padding:30px 36px 50px;min-height:calc(100vh - 80px)}.sa-module{width:100%}
.sa-module .page-heading,.sa-module .heading{margin-bottom:22px}.sa-module .page-heading h1,.sa-module .page-heading h2,.sa-module .heading h2{margin:0;color:var(--sa-heading);font-size:29px}.sa-module .page-heading p,.sa-module .heading p{margin:7px 0 0;color:var(--sa-text);font-size:13px;line-height:1.6}
.sa-module .eyebrow{color:var(--sa-blue);font-size:11px;font-weight:700;letter-spacing:1px;text-transform:uppercase}
.sa-module .summary{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin-bottom:20px}.sa-module .summary-card,.sa-module .panel,.sa-module .profile-card,.sa-module .history-card{background:#fff;border:1px solid var(--sa-border);border-radius:12px}

/* =========================================================
   DASHBOARD MODULE STYLES
   Kept inside the master shell so the dashboard uses the
   same fixed sidebar/topbar without losing its original layout.
   ========================================================= */
.sa-module > .content{
    width:100%;
    max-width:1180px;
    margin:0 auto;
    padding:28px 28px 45px;
}
.sa-module .welcome-card{
    display:grid;
    grid-template-columns:minmax(0,1.55fr) minmax(330px,.85fr);
    min-height:435px;
    overflow:hidden;
    border:1px solid var(--sa-border);
    border-radius:20px;
    background:#fff;
    box-shadow:0 8px 28px rgba(24,55,82,.06);
}
.sa-module .welcome-content{
    display:flex;
    flex-direction:column;
    justify-content:center;
    padding:48px 50px;
}
.sa-module .welcome-label{
    display:inline-flex;
    align-self:flex-start;
    margin-bottom:22px;
    padding:10px 15px;
    border-radius:999px;
    background:#edf6ff;
    color:var(--sa-blue);
    font-size:11px;
    font-weight:800;
    letter-spacing:.3px;
}
.sa-module .welcome-content h2{
    margin:0;
    color:var(--sa-heading);
    font-size:34px;
    line-height:1.2;
    font-weight:800;
}
.sa-module .welcome-content h2 span{color:var(--sa-blue)}
.sa-module .welcome-content p{
    max-width:720px;
    margin:20px 0 18px;
    color:var(--sa-muted);
    font-size:15px;
    line-height:1.7;
}
.sa-module .welcome-school{
    color:var(--sa-blue);
    font-size:14px;
    font-weight:700;
}
.sa-module .welcome-photo{
    min-height:435px;
    background:#eaf1f6;
}
.sa-module .welcome-photo img{
    display:block;
    width:100%;
    height:100%;
    min-height:435px;
    object-fit:cover;
}
.sa-module .stats-grid{
    display:grid;
    grid-template-columns:repeat(4,minmax(0,1fr));
    gap:18px;
    margin-top:22px;
}
.sa-module .stat-card{
    min-height:125px;
    padding:23px 24px;
    border:1px solid var(--sa-border);
    border-radius:16px;
    background:#fff;
    box-shadow:0 6px 22px rgba(24,55,82,.045);
}
.sa-module .stat-card h3{
    margin:0 0 10px;
    color:#7b8c9e;
    font-size:10px;
    font-weight:800;
    letter-spacing:1px;
    text-transform:uppercase;
}
.sa-module .stat-number{
    color:var(--sa-heading);
    font-size:28px;
    line-height:1;
    font-weight:800;
}
.sa-module .stat-description{
    margin-top:9px;
    color:#9aa8b7;
    font-size:11px;
}
.sa-module .status-wrap{min-height:28px;display:flex;align-items:center}
.sa-module .badge{
    display:inline-flex;
    align-items:center;
    min-height:26px;
    padding:0 11px;
    border-radius:999px;
    background:#e8f8ef;
    color:#16804e;
    font-size:10px;
    font-weight:800;
    letter-spacing:.4px;
}
.sa-module .badge.badge-warning{background:#fff5df;color:#a56a00}
.sa-module .badge.badge-danger{background:#fff0f0;color:#c23838}
.sa-module .two-column{
    display:grid;
    grid-template-columns:minmax(0,1.3fr) minmax(330px,.8fr);
    gap:22px;
    margin-top:22px;
    align-items:start;
}
.sa-module .section-card{
    margin:0 0 22px;
    padding:0;
    overflow:hidden;
    border:1px solid var(--sa-border);
    border-radius:17px;
    background:#fff;
    box-shadow:0 6px 22px rgba(24,55,82,.045);
}
.sa-module .section-header{
    display:flex;
    align-items:flex-start;
    justify-content:space-between;
    gap:18px;
    padding:22px 24px 17px;
    border-bottom:1px solid #edf1f5;
}
.sa-module .section-header h2{
    margin:0;
    color:var(--sa-heading);
    font-size:18px;
    line-height:1.3;
}
.sa-module .section-header p{
    margin:6px 0 0;
    color:#98a7b6;
    font-size:11px;
    line-height:1.5;
}
.sa-module .info-table{width:100%;border-collapse:collapse}
.sa-module .info-table td{
    padding:15px 24px;
    border-bottom:1px solid #edf1f5;
    color:#8c9aaa;
    font-size:12px;
}
.sa-module .info-table tr:last-child td{border-bottom:0}
.sa-module .info-table td:last-child{
    color:#40566d;
    font-weight:600;
    text-align:left;
}
.sa-module .subscription-box{padding:20px 24px}
.sa-module .subscription-name{
    margin-bottom:12px;
    color:var(--sa-heading);
    font-size:17px;
    font-weight:800;
}
.sa-module .detail-row{
    display:flex;
    justify-content:space-between;
    gap:20px;
    padding:12px 0;
    border-bottom:1px solid #edf1f5;
    color:#8c9aaa;
    font-size:12px;
}
.sa-module .detail-row:last-child{border-bottom:0}
.sa-module .detail-row strong{color:#40566d}
.sa-module .alert-box{
    margin:0 24px 22px;
    padding:13px 15px;
    border:1px solid #f1d7a3;
    border-radius:9px;
    background:#fff8e9;
    color:#8c6a24;
    font-size:11px;
    line-height:1.5;
}
.sa-module .quick-actions{
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:12px;
    padding:20px 24px 24px;
}
.sa-module .quick-action{
    display:flex;
    min-height:86px;
    flex-direction:column;
    justify-content:center;
    padding:15px;
    border:1px solid #e4ebf2;
    border-radius:11px;
    background:#fff;
    color:inherit;
    text-decoration:none;
    transition:border-color .15s ease,background .15s ease,transform .15s ease;
}
.sa-module .quick-action:hover{
    border-color:#b9d9f2;
    background:#f8fbfe;
    transform:translateY(-1px);
}
.sa-module .quick-action strong{color:var(--sa-heading);font-size:12px}
.sa-module .quick-action span{margin-top:6px;color:#99a7b5;font-size:10px;line-height:1.45}
@media(max-width:1050px){
    .sa-module .welcome-card{grid-template-columns:1fr}
    .sa-module .welcome-photo{min-height:300px}
    .sa-module .welcome-photo img{min-height:300px;max-height:360px}
    .sa-module .stats-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
    .sa-module .two-column{grid-template-columns:1fr}
}
@media(max-width:650px){
    .sa-module > .content{padding:20px 15px 35px}
    .sa-module .welcome-content{padding:30px 25px}
    .sa-module .welcome-content h2{font-size:27px}
    .sa-module .stats-grid,.sa-module .quick-actions{grid-template-columns:1fr}
}

.sa-module .summary-card{padding:16px 18px}.sa-module .summary-card span{display:block;color:var(--sa-muted);font-size:10px;font-weight:700;text-transform:uppercase}.sa-module .summary-card strong{display:block;margin-top:6px;color:var(--sa-heading);font-size:18px}
.sa-module .grid{display:grid;grid-template-columns:minmax(330px,.85fr) minmax(500px,1.35fr);gap:20px;align-items:start}.sa-module .panel{overflow:hidden}.sa-module .panel-header{padding:20px 22px;border-bottom:1px solid var(--sa-border)}.sa-module .panel-header h3{margin:0;color:var(--sa-heading);font-size:17px}.sa-module .panel-header p{margin:6px 0 0;color:var(--sa-muted);font-size:11px;line-height:1.5}.sa-module .panel-body{padding:22px}
.sa-module .field{margin-bottom:17px}.sa-module .field label{display:block;margin-bottom:7px;color:#53687d;font-size:11px;font-weight:700}.sa-module .field input,.sa-module .field select{width:100%;min-height:43px;padding:0 12px;border:1px solid #d5e0e9;border-radius:8px;background:#fff;color:#4c6075;font:inherit;font-size:12px;outline:none}.sa-module .field small{display:block;margin-top:5px;color:var(--sa-muted);font-size:10px}
.sa-module .btn{min-height:44px;border:0;border-radius:8px;background:var(--sa-blue);color:#fff;font:inherit;font-size:12px;font-weight:700;cursor:pointer;padding:0 18px}.sa-module .btn:hover{background:#0667b7}
.sa-module .table-wrap{overflow-x:auto}.sa-module table{width:100%;border-collapse:collapse}.sa-module th{padding:12px 15px;background:#f7fafc;color:#7c8b9a;font-size:9px;text-align:left;text-transform:uppercase;border-bottom:1px solid var(--sa-border)}.sa-module td{padding:13px 15px;color:#596d81;font-size:11px;border-bottom:1px solid #edf1f4}
.sa-module .name{color:var(--sa-heading);font-weight:700}.sa-module .alert{margin-bottom:20px;padding:13px 16px;border-radius:9px;font-size:12px}.sa-module .success{background:#eaf8f0;border:1px solid #cdebd9;color:#187348}.sa-module .error{background:#fff0f0;border:1px solid #f1caca;color:#c23838}.sa-module .note{margin-top:16px;padding:12px 14px;border:1px solid #d8e9f8;border-radius:8px;background:#edf6ff;color:#6a8095;font-size:10px;line-height:1.6}
.sa-module .subscription-hero{padding:30px;border-radius:18px;background:#fff;border:1px solid var(--sa-border)}.sa-module .subscription-hero-header{display:flex;justify-content:space-between;gap:25px}.sa-module .subscription-hero h3{margin:8px 0 7px;color:var(--sa-heading);font-size:27px}.sa-module .subscription-info-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:15px;margin-top:28px}.sa-module .info-box{background:#f8fbfe;border:1px solid #e4edf5;border-radius:13px;padding:18px}.sa-module .info-box-value{margin-top:7px;color:#233b54;font-size:17px;font-weight:700}.sa-module .subscription-actions{display:flex;justify-content:flex-end;gap:11px;margin-top:25px}.sa-module .sa-btn{display:inline-flex;align-items:center;justify-content:center;min-height:43px;padding:0 19px;border-radius:9px;border:1px solid transparent;font-size:14px;font-weight:600;cursor:pointer}.sa-module .sa-btn-primary{background:var(--sa-blue);color:#fff}
.sa-module .summary-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:20px;margin-top:23px}.sa-module .section-card{margin-top:23px;padding:27px 29px;border-radius:18px;background:#fff;border:1px solid var(--sa-border)}.sa-module .payments-page{padding:0}.sa-module .profile-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}.sa-module .profile-card{padding:28px}.sa-module .profile-item{padding:17px;border:1px solid #e5ecf3;border-radius:10px;background:#fbfcfe}.sa-module .profile-label{display:block;color:#8b99a9;font-size:11px;text-transform:uppercase;margin-bottom:7px}.sa-module .profile-item strong{color:var(--sa-heading);font-size:14px}
@media(max-width:1100px){.sa-module .grid{grid-template-columns:1fr}.sa-module .subscription-info-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.sa-module .summary-grid{grid-template-columns:1fr}}
@media(max-width:800px){.sa-content{padding:25px 20px 40px}.sa-topbar-user{display:none}.sa-topbar-title h1{font-size:21px}.sa-module .summary{grid-template-columns:1fr}}
@media(max-width:650px){.sa-module .subscription-info-grid,.sa-module .profile-grid{grid-template-columns:1fr}.sa-module .subscription-actions{justify-content:flex-start;flex-wrap:wrap}}
</style>
</head>
<body>
<aside class="sa-sidebar">
<div class="sa-brand"><img src="../assets/images/srms-logo.png" alt="SRMS Logo"><div><h1 class="sa-brand-title">SRMS</h1><div class="sa-brand-subtitle">School Administrator Portal</div></div></div>
<div class="sa-menu-label">MAIN MENU</div><nav class="sa-nav">
<a href="dashboard.php?page=dashboard" class="sa-nav-link" data-page="dashboard"><span class="sa-nav-icon">⌂</span><span>Dashboard</span></a>
<a href="dashboard.php?page=students" class="sa-nav-link" data-page="students"><span class="sa-nav-icon">♟</span><span>Students</span></a>
<a href="dashboard.php?page=parent_registration" class="sa-nav-link" data-page="parent_registration"><span class="sa-nav-icon">♙</span><span>Parent Registration</span></a>
<a href="dashboard.php?page=subscription" class="sa-nav-link" data-page="subscription"><span class="sa-nav-icon">▣</span><span>Subscription</span></a>
<a href="dashboard.php?page=payments" class="sa-nav-link" data-page="payments"><span class="sa-nav-icon">▤</span><span>Payments</span></a>
<a href="dashboard.php?page=school_profile" class="sa-nav-link" data-page="school_profile"><span class="sa-nav-icon">▥</span><span>School Profile</span></a>
<a href="dashboard.php?page=users" class="sa-nav-link" data-page="users"><span class="sa-nav-icon">♟</span><span>Users</span></a>
<a href="../auth/logout.php" class="sa-nav-link logout"><span class="sa-nav-icon">⇥</span><span>Logout</span></a>
</nav></aside>
<div class="sa-main">
<header class="sa-topbar"><div class="sa-topbar-title"><h1>Student Results Management System</h1></div><div class="sa-topbar-user"><strong><?= e($full_name) ?></strong><span><?= e($role_name) ?></span></div></header>
<main class="sa-content"><div class="sa-module">
<div id="module-content">
<?php if ($page === "dashboard"): ?>
<main class="content" id="dashboard">

            <!-- ====================================================
                 WELCOME
            ===================================================== -->
            <section class="welcome-card">

                <div class="welcome-content">

                    <span class="welcome-label">
                        SCHOOL ADMINISTRATOR WORKSPACE
                    </span>

                    <h2>
                        Welcome back,
                        <span><?= e($first_name !== "" ? $first_name : $full_name) ?>!</span>
                        👋
                    </h2>

                    <p>
                        Manage your school's SRMS account, subscription,
                        payments and administrative information from one place.
                    </p>

                    <div class="welcome-school">
                        <?= e($school["school_name"]) ?>
                        &nbsp;•&nbsp;
                        <?= e($school["school_code"]) ?>
                    </div>

                </div>

                <div class="welcome-photo">
                    <img
                        src="../assets/images/school-admin.png"
                        alt="School System Administrator"
                    >
                </div>

            </section>

            <!-- ====================================================
                 SUMMARY CARDS
            ===================================================== -->
            <section class="stats-grid">

                <div class="stat-card">
                    <h3>Students</h3>
                    <div class="stat-number">
                        <?= number_format($studentCount) ?>
                    </div>
                    <div class="stat-description">
                        Currently enrolled
                    </div>
                </div>

                <div class="stat-card">
                    <h3>Teachers</h3>
                    <div class="stat-number">
                        <?= number_format($teacherCount) ?>
                    </div>
                    <div class="stat-description">
                        Active assignments
                    </div>
                </div>

                <div class="stat-card">
                    <h3>Subscription</h3>
                    <div class="status-wrap">
                        <span class="badge <?= e($subscriptionClass) ?>">
                            <?= e($subscriptionStatus) ?>
                        </span>
                    </div>
                    <div class="stat-description">
                        Current account status
                    </div>
                </div>

                <div class="stat-card">
                    <h3>Published Results</h3>
                    <div class="stat-number">
                        <?= number_format($publishedResultCount) ?>
                    </div>
                    <div class="stat-description">
                        From published examinations
                    </div>
                </div>

            </section>

            <!-- ====================================================
                 LOWER CONTENT
            ===================================================== -->
            <div class="two-column">

                <div>

                    <section
                        class="section-card"
                        id="school-profile"
                    >

                        <div class="section-header">
                            <div>
                                <h2>School Information</h2>
                                <p>Basic information for your subscribed school account.</p>
                            </div>
                        </div>

                        <table class="info-table">
                            <tr>
                                <td>School Name</td>
                                <td><?= e($school["school_name"]) ?></td>
                            </tr>
                            <tr>
                                <td>School Code</td>
                                <td><?= e($school["school_code"]) ?></td>
                            </tr>
                            <tr>
                                <td>School Type</td>
                                <td><?= e($school["school_type"]) ?></td>
                            </tr>
                            <tr>
                                <td>School ID</td>
                                <td><?= e($school["school_id"]) ?></td>
                            </tr>
                        </table>

                    </section>

                    <section
                        class="section-card"
                        id="subscription"
                    >

                        <div class="section-header">
                            <div>
                                <h2>Subscription Details</h2>
                                <p>Current subscription status and validity period.</p>
                            </div>

                            <span class="badge <?= e($subscriptionClass) ?>">
                                <?= e($subscriptionStatus) ?>
                            </span>
                        </div>

                        <div class="subscription-box">

                            <div class="subscription-name">
                                <?= e($planName) ?>
                            </div>

                            <div class="detail-row">
                                <span>Price</span>
                                <strong>
                                    <?php if ($subscriptionPrice !== null): ?>
                                        TZS <?= number_format((float)$subscriptionPrice, 2) ?>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </strong>
                            </div>

                            <div class="detail-row">
                                <span>Start Date</span>
                                <strong>
                                    <?= $subscriptionStart
                                        ? e(date("d M Y", strtotime($subscriptionStart)))
                                        : "—"
                                    ?>
                                </strong>
                            </div>

                            <div class="detail-row">
                                <span>End Date</span>
                                <strong>
                                    <?= $subscriptionEnd
                                        ? e(date("d M Y", strtotime($subscriptionEnd)))
                                        : "—"
                                    ?>
                                </strong>
                            </div>

                            <?php if ($daysRemaining !== null): ?>
                                <div class="detail-row">
                                    <span>Days Remaining</span>
                                    <strong>
                                        <?= number_format($daysRemaining) ?> days
                                    </strong>
                                </div>
                            <?php endif; ?>

                        </div>

                        <?php if (!$subscription): ?>
                            <div class="alert-box">
                                Your school does not currently have an active
                                subscription. Subscription services will be
                                unavailable until an active subscription is restored.
                            </div>
                        <?php endif; ?>

                    </section>

                </div>

                <div>

                    <section class="section-card">

                        <div class="section-header">
                            <div>
                                <h2>Academic Overview</h2>
                                <p>Published academic activity for your school.</p>
                            </div>
                        </div>

                        <table class="info-table">
                            <tr>
                                <td>Published Examinations</td>
                                <td><?= number_format($publishedExamCount) ?></td>
                            </tr>
                            <tr>
                                <td>Published Results</td>
                                <td><?= number_format($publishedResultCount) ?></td>
                            </tr>
                            <tr>
                                <td>Students</td>
                                <td><?= number_format($studentCount) ?></td>
                            </tr>
                            <tr>
                                <td>Teachers</td>
                                <td><?= number_format($teacherCount) ?></td>
                            </tr>
                        </table>

                    </section>

                    <section
                        class="section-card"
                        id="payments"
                    >

                        <div class="section-header">
                            <div>
                                <h2>Quick Actions</h2>
                                <p>Administrative functions coming to this workspace.</p>
                            </div>
                        </div>

                        <div class="quick-actions">

                            <a href="dashboard.php?page=subscription" class="quick-action">
                                <strong>Manage Subscription</strong>
                                <span>View and renew your school plan.</span>
                            </a>

                            <a href="#payments" class="quick-action">
                                <strong>Payment History</strong>
                                <span>View previous subscription payments.</span>
                            </a>

                            <a href="#school-profile" class="quick-action">
                                <strong>School Profile</strong>
                                <span>View your school's information.</span>
                            </a>

                            <a href="dashboard.php?page=users" class="quick-action">
                                <strong>User Management</strong>
                                <span>Manage school-level system users.</span>
                            </a>

                        </div>

                    </section>

                    <section
                        class="section-card"
                        id="users"
                    >
                        <div class="section-header">
                            <div>
                                <h2>School Administration</h2>
                                <p>
                                    This workspace will later provide controlled
                                    management of school-level users and account services.
                                </p>
                            </div>
                        </div>
                    </section>

                </div>

            </div>

        </main>
<?php endif; ?>
<?php if ($page === "students"): ?>
<?php
require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) { header("Location: ../auth/login.php"); exit; }
if (($_SESSION["role_code"] ?? "") !== "SCHOOL_ADMIN") { http_response_code(403); die("Access denied."); }

$schoolId = (int)($_SESSION["school_id"] ?? 0);
if ($schoolId <= 0) { http_response_code(403); die("Your school account could not be identified."); }

if (empty($_SESSION["csrf_student_enrollment"])) {
    $_SESSION["csrf_student_enrollment"] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION["csrf_student_enrollment"];
$success = $_SESSION["student_enrollment_success"] ?? "";
$error = $_SESSION["student_enrollment_error"] ?? "";
unset($_SESSION["student_enrollment_success"], $_SESSION["student_enrollment_error"]);

$schoolStmt = $pdo->prepare("
    SELECT s.school_id, s.school_code, s.school_name, s.school_type,
           s.department_id, ed.department_type
    FROM schools s
    INNER JOIN education_departments ed ON ed.department_id = s.department_id
    WHERE s.school_id = ? LIMIT 1
");
$schoolStmt->execute([$schoolId]);
$school = $schoolStmt->fetch(PDO::FETCH_ASSOC);
if (!$school) { http_response_code(403); die("School account could not be verified."); }

$yearStmt = $pdo->query("
    SELECT academic_year_id, year
    FROM academic_years
    WHERE status = 'ACTIVE'
    ORDER BY academic_year_id DESC
    LIMIT 1
");
$academicYear = $yearStmt->fetch(PDO::FETCH_ASSOC);
if (!$academicYear) die("No active academic year is configured.");
$academicYearId = (int)$academicYear["academic_year_id"];

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $postedCsrf = $_POST["csrf_token"] ?? "";

    if (!hash_equals($csrf, $postedCsrf)) {
        $error = "Your session security token is invalid. Please try again.";
    } else {
        try {
            $admission = trim($_POST["admission_number"] ?? "");
            $first = trim($_POST["first_name"] ?? "");
            $middle = trim($_POST["middle_name"] ?? "");
            $last = trim($_POST["last_name"] ?? "");
            $gender = strtoupper(trim($_POST["gender"] ?? ""));
            $dob = trim($_POST["date_of_birth"] ?? "");
            $classId = (int)($_POST["class_id"] ?? 0);

            $errors = [];
            if ($admission === "") $errors[] = "Admission number is required.";
            if ($first === "") $errors[] = "First name is required.";
            if ($last === "") $errors[] = "Last name is required.";
            if (!in_array($gender, ["MALE", "FEMALE"], true)) $errors[] = "Please select a valid gender.";
            if ($classId <= 0) $errors[] = "Please select a class.";

            if ($dob !== "") {
                $d = DateTime::createFromFormat("Y-m-d", $dob);
                if (!$d || $d->format("Y-m-d") !== $dob) $errors[] = "Please provide a valid date of birth.";
            }

            if (!$errors) {
                $classStmt = $pdo->prepare("
                    SELECT class_id, class_name, stream
                    FROM classes
                    WHERE class_id = ? AND school_id = ? AND academic_year_id = ?
                    LIMIT 1
                ");
                $classStmt->execute([$classId, $schoolId, $academicYearId]);
                $class = $classStmt->fetch(PDO::FETCH_ASSOC);
                if (!$class) throw new RuntimeException("The selected class does not belong to this school or active academic year.");

                $studentStmt = $pdo->prepare("
                    SELECT student_id, first_name, middle_name, last_name
                    FROM students
                    WHERE admission_number = ?
                    LIMIT 1
                ");
                $studentStmt->execute([$admission]);
                $student = $studentStmt->fetch(PDO::FETCH_ASSOC);

                $pdo->beginTransaction();

                if ($student) {
                    $studentId = (int)$student["student_id"];
                } else {
                    $insertStudent = $pdo->prepare("
                        INSERT INTO students
                            (admission_number, first_name, middle_name, last_name, gender, date_of_birth)
                        VALUES (?, ?, ?, ?, ?, ?)
                    ");
                    $insertStudent->execute([
                        $admission, $first, $middle !== "" ? $middle : null,
                        $last, $gender, $dob !== "" ? $dob : null
                    ]);
                    $studentId = (int)$pdo->lastInsertId();
                }

                $activeStmt = $pdo->prepare("
                    SELECT se.enrollment_id, c.class_name
                    FROM student_enrollments se
                    INNER JOIN classes c ON c.class_id = se.class_id
                    WHERE se.student_id = ? AND se.school_id = ?
                      AND se.academic_year_id = ? AND se.enrollment_status = 'ACTIVE'
                    LIMIT 1
                ");
                $activeStmt->execute([$studentId, $schoolId, $academicYearId]);
                $active = $activeStmt->fetch(PDO::FETCH_ASSOC);

                if ($active) {
                    $pdo->rollBack();
                    throw new RuntimeException(
                        "This student is already actively enrolled in " .
                        $active["class_name"] . " for academic year " . $academicYear["year"] . "."
                    );
                }

                $enroll = $pdo->prepare("
                    INSERT INTO student_enrollments
                        (student_id, school_id, class_id, academic_year_id, enrollment_status)
                    VALUES (?, ?, ?, ?, 'ACTIVE')
                ");
                $enroll->execute([$studentId, $schoolId, $classId, $academicYearId]);

                $pdo->commit();

                $_SESSION["student_enrollment_success"] =
                    "Student " . $admission . " has been enrolled successfully in " .
                    $class["class_name"] . " for " . $academicYear["year"] . ".";

                header("Location: dashboard.php?page=students");
                exit;
            }

            $error = implode(" ", $errors);

        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $ex->getMessage() ?: "The student enrollment operation could not be completed.";
        }
    }
}

$classStmt = $pdo->prepare("
    SELECT class_id, class_name, level_number, stream
    FROM classes
    WHERE school_id = ? AND academic_year_id = ?
    ORDER BY level_number, class_name, stream
");
$classStmt->execute([$schoolId, $academicYearId]);
$classes = $classStmt->fetchAll(PDO::FETCH_ASSOC);

$enrollStmt = $pdo->prepare("
    SELECT se.enrollment_id, se.enrollment_status, se.enrolled_at,
           s.admission_number, s.first_name, s.middle_name, s.last_name,
           c.class_name, c.stream, ay.year AS academic_year
    FROM student_enrollments se
    INNER JOIN students s ON s.student_id = se.student_id
    INNER JOIN classes c ON c.class_id = se.class_id
    INNER JOIN academic_years ay ON ay.academic_year_id = se.academic_year_id
    WHERE se.school_id = ?
    ORDER BY
        CASE WHEN se.enrollment_status = 'ACTIVE' THEN 1 ELSE 2 END,
        c.level_number, c.class_name, s.admission_number
");
$enrollStmt->execute([$schoolId]);
$enrollments = $enrollStmt->fetchAll(PDO::FETCH_ASSOC);

$activeCount = 0;
foreach ($enrollments as $row) {
    if ($row["enrollment_status"] === "ACTIVE") $activeCount++;
}
?>
<style>
*{box-sizing:border-box}.eyebrow{color:var(--blue);font-size:11px;font-weight:700;letter-spacing:1px;text-transform:uppercase}.success{background:var(--green-soft);border:1px solid #cdebd9;color:#187348}.error{background:var(--red-soft);border:1px solid #f1caca;color:#c23838}.grid{display:grid;grid-template-columns:minmax(330px,.85fr) minmax(500px,1.35fr);gap:20px;align-items:start}.field{margin-bottom:17px}.field input,.field select{width:100%;min-height:43px;padding:0 12px;border:1px solid #d5e0e9;border-radius:8px;background:#fff;color:#4c6075;font:inherit;font-size:12px;outline:none}.field input:focus,.field select:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(8,118,209,.09)}.btn{width:100%;min-height:44px;border:0;border-radius:8px;background:var(--blue);color:#fff;font:inherit;font-size:12px;font-weight:700;cursor:pointer}.btn:hover{background:var(--blue-dark)}.note{margin-top:16px;padding:12px 14px;border:1px solid #d8e9f8;border-radius:8px;background:#edf6ff;color:#6a8095;font-size:10px;line-height:1.6}.note strong{color:var(--blue)}th{padding:12px 15px;background:#f7fafc;color:#7c8b9a;font-size:9px;text-align:left;text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid var(--border)}td{padding:13px 15px;color:#596d81;font-size:11px;border-bottom:1px solid #edf1f4}.empty{padding:35px 20px;text-align:center;color:var(--muted);font-size:12px}
</style>
<section class="content">
<div class="heading"><div class="eyebrow">School Administration Workspace</div><h2>Student Management</h2><p>Register students and enroll them into a class for the active academic year. Active enrollment is required before an examination can be created for the class.</p></div>
<?php if($success!==""): ?><div class="alert success"><?php echo e($success); ?></div><?php endif; ?>
<?php if($error!==""): ?><div class="alert error"><?php echo e($error); ?></div><?php endif; ?>
<div class="summary">
<div class="summary-card"><span>School</span><strong><?php echo e($school["school_name"]); ?></strong></div>
<div class="summary-card"><span>Active Academic Year</span><strong><?php echo e($academicYear["year"]); ?></strong></div>
<div class="summary-card"><span>Active Enrollments</span><strong><?php echo number_format($activeCount); ?></strong></div>
</div>
<div class="grid">
<section class="panel">
<div class="panel-header"><h3>Register &amp; Enroll Student</h3><p>Create a new student record and immediately enroll the student into one of this school's classes.</p></div>
<div class="panel-body">
<form method="post" action="dashboard.php?page=students">
<input type="hidden" name="csrf_token" value="<?php echo e($csrf); ?>">
<input type="hidden" name="action" value="register_and_enroll">
<div class="field"><label for="admission_number">Admission Number *</label><input type="text" id="admission_number" name="admission_number" maxlength="50" required><small>The admission number is unique in SRMS.</small></div>
<div class="field"><label for="first_name">First Name *</label><input type="text" id="first_name" name="first_name" maxlength="100" required></div>
<div class="field"><label for="middle_name">Middle Name</label><input type="text" id="middle_name" name="middle_name" maxlength="100"></div>
<div class="field"><label for="last_name">Last Name *</label><input type="text" id="last_name" name="last_name" maxlength="100" required></div>
<div class="field"><label for="gender">Gender *</label><select id="gender" name="gender" required><option value="">Select gender</option><option value="MALE">Male</option><option value="FEMALE">Female</option></select></div>
<div class="field"><label for="date_of_birth">Date of Birth</label><input type="date" id="date_of_birth" name="date_of_birth"></div>
<div class="field"><label for="class_id">Class for <?php echo e($academicYear["year"]); ?> *</label><select id="class_id" name="class_id" required><option value="">Select class</option><?php foreach($classes as $c): ?><option value="<?php echo (int)$c["class_id"]; ?>"><?php echo e($c["class_name"]); ?><?php echo ($c["stream"]!==null&&trim((string)$c["stream"])!=="")?" — ".e($c["stream"]):""; ?></option><?php endforeach; ?></select></div>
<button class="btn" type="submit">Register &amp; Enroll Student</button>
<div class="note">The enrollment is recorded as <strong>ACTIVE</strong> for the school's active academic year.</div>
</form>
</div>
</section>
<section class="panel">
<div class="panel-header"><h3>Current Student Enrollments</h3><p>Students currently associated with this school.</p></div>
<?php if(!$enrollments): ?><div class="empty">No student enrollments have been recorded for this school yet.</div><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Student</th><th>Class</th><th>Academic Year</th><th>Status</th></tr></thead><tbody>
<?php foreach($enrollments as $r): ?>
<tr><td><div class="name"><?php echo e(trim($r["first_name"]." ".($r["middle_name"]?$r["middle_name"]." ":"").$r["last_name"])); ?></div><div class="admission"><?php echo e($r["admission_number"]); ?></div></td><td><?php echo e($r["class_name"]); ?><?php echo ($r["stream"]!==null&&trim((string)$r["stream"])!=="")?" — ".e($r["stream"]):""; ?></td><td><?php echo e($r["academic_year"]); ?></td><td><span class="status"><?php echo e($r["enrollment_status"]); ?></span></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
</div>
</section>
<?php endif; ?>
<?php if ($page === "parent_registration"): ?>
<?php
require_once "../config/database.php";
require_once "../includes/auth.php";

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role_code"] ?? "") !== "SCHOOL_ADMIN") {
    http_response_code(403);
    die("Access denied.");
}

$school_id = (int)($_SESSION["school_id"] ?? 0);

if ($school_id <= 0) {
    http_response_code(403);
    die("School access scope is not configured for this account.");
}
/* ============================================================
   CSRF
============================================================ */
if (empty($_SESSION["parent_registration_csrf"])) {
    $_SESSION["parent_registration_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["parent_registration_csrf"];
$successMessage = "";
$errorMessage = "";
$generatedCode = null;
$generatedStudent = null;

/* ============================================================
   GENERATE REGISTRATION CODE
============================================================ */
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $postedToken = $_POST["csrf_token"] ?? "";

    if (!hash_equals($csrfToken, $postedToken)) {
        $errorMessage = "Invalid security token. Please refresh the page and try again.";
    } else {

        $student_id = filter_input(INPUT_POST, "student_id", FILTER_VALIDATE_INT);

        if (!$student_id || $student_id <= 0) {
            $errorMessage = "Please select a valid student.";
        } else {

            /* Verify that the student belongs to this school. */
            $studentStmt = $pdo->prepare("
                SELECT DISTINCT
                    s.student_id,
                    s.admission_number,
                    s.first_name,
                    s.middle_name,
                    s.last_name
                FROM students s
                INNER JOIN student_enrollments se
                    ON se.student_id = s.student_id
                INNER JOIN classes c
                    ON c.class_id = se.class_id
                WHERE s.student_id = ?
                  AND c.school_id = ?
                LIMIT 1
            ");

            $studentStmt->execute([$student_id, $school_id]);
            $student = $studentStmt->fetch(PDO::FETCH_ASSOC);

            if (!$student) {
                $errorMessage = "The selected student does not belong to your school.";
            } else {

                /*
                 * Generate a human-friendly 10-character code.
                 * Ambiguous characters such as 0, O, 1 and I are excluded.
                 */
                $alphabet = "ABCDEFGHJKLMNPQRSTUVWXYZ23456789";
                $alphabetLength = strlen($alphabet);
                $registrationCode = null;

                for ($attempt = 0; $attempt < 10; $attempt++) {
                    $candidate = "";

                    for ($i = 0; $i < 10; $i++) {
                        $candidate .= $alphabet[random_int(0, $alphabetLength - 1)];
                    }

                    $checkStmt = $pdo->prepare("
                        SELECT code_id
                        FROM parent_registration_codes
                        WHERE registration_code = ?
                        LIMIT 1
                    ");
                    $checkStmt->execute([$candidate]);

                    if (!$checkStmt->fetchColumn()) {
                        $registrationCode = $candidate;
                        break;
                    }
                }

                if ($registrationCode === null) {
                    $errorMessage = "Unable to generate a unique registration code. Please try again.";
                } else {

                    /*
                     * Codes remain valid for 30 days unless used earlier.
                     */
                    $expiresAt = (new DateTimeImmutable("+30 days"))->format("Y-m-d H:i:s");

                    $insertStmt = $pdo->prepare("
                        INSERT INTO parent_registration_codes
                            (student_id, registration_code, expires_at)
                        VALUES
                            (?, ?, ?)
                    ");

                    try {
                        $insertStmt->execute([
                            $student["student_id"],
                            $registrationCode,
                            $expiresAt
                        ]);

                        $generatedCode = $registrationCode;
                        $generatedStudent = $student;

                        $successMessage = "Parent registration code generated successfully.";
                    } catch (PDOException $e) {
                        $errorMessage = "The registration code could not be saved. Please try again.";
                    }
                }
            }
        }
    }
}

/* ============================================================
   SCHOOL STUDENTS
============================================================ */
$studentsStmt = $pdo->prepare("
    SELECT DISTINCT
        s.student_id,
        s.admission_number,
        s.first_name,
        s.middle_name,
        s.last_name
    FROM students s
    INNER JOIN student_enrollments se
        ON se.student_id = s.student_id
    INNER JOIN classes c
        ON c.class_id = se.class_id
    WHERE c.school_id = ?
    ORDER BY s.first_name, s.middle_name, s.last_name
");

$studentsStmt->execute([$school_id]);
$students = $studentsStmt->fetchAll(PDO::FETCH_ASSOC);

/* ============================================================
   RECENT REGISTRATION CODES
============================================================ */
$codesStmt = $pdo->prepare("
    SELECT
        prc.code_id,
        prc.registration_code,
        prc.is_used,
        prc.expires_at,
        prc.used_at,
        prc.created_at,
        s.admission_number,
        s.first_name,
        s.middle_name,
        s.last_name,
        CASE
            WHEN prc.is_used = 1 THEN 'USED'
            WHEN prc.expires_at IS NOT NULL
                 AND prc.expires_at < NOW() THEN 'EXPIRED'
            ELSE 'ACTIVE'
        END AS code_status
    FROM parent_registration_codes prc
    INNER JOIN students s
        ON s.student_id = prc.student_id
    INNER JOIN student_enrollments se
        ON se.student_id = s.student_id
    INNER JOIN classes c
        ON c.class_id = se.class_id
    WHERE c.school_id = ?
    GROUP BY
        prc.code_id,
        prc.registration_code,
        prc.is_used,
        prc.expires_at,
        prc.used_at,
        prc.created_at,
        s.admission_number,
        s.first_name,
        s.middle_name,
        s.last_name
    ORDER BY prc.created_at DESC
    LIMIT 50
");

$codesStmt->execute([$school_id]);
$registrationCodes = $codesStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<style>
* {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }.grid {
            display: grid;
            grid-template-columns: .85fr 1.15fr;
            gap: 22px;
            align-items: start;
        }.form-group {
            margin-bottom: 17px;
        }.form-group select {
            width: 100%;
            min-height: 46px;
            padding: 0 13px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: #fff;
            color: var(--heading);
            font-family: inherit;
            font-size: 13px;
            outline: none;
        }.form-group select:focus {
            border-color: var(--blue);
            box-shadow: 0 0 0 3px rgba(8,118,209,.08);
        }.btn {
            min-height: 45px;
            border: 0;
            border-radius: 9px;
            padding: 0 18px;
            background: var(--blue);
            color: #fff;
            font-family: inherit;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
        }.btn:hover {
            background: var(--blue-dark);
        }.code-box {
            margin-top: 18px;
            padding: 17px;
            text-align: center;
            background: #fff;
            border: 2px dashed #b7d8ef;
            border-radius: 10px;
        }.code {
            color: var(--navy);
            font-size: 27px;
            font-weight: 800;
            letter-spacing: 4px;
        }.code-note {
            margin-top: 8px;
            color: var(--muted);
            font-size: 10.5px;
        }.print-row {
            display: flex;
            justify-content: flex-end;
            margin-top: 15px;
        }th {
            padding: 12px 10px;
            background: #f8fafc;
            border-bottom: 1px solid var(--border);
            color: #8995a7;
            font-size: 10px;
            font-weight: 700;
            text-align: left;
            text-transform: uppercase;
            letter-spacing: .4px;
            white-space: nowrap;
        }td {
            padding: 13px 10px;
            border-bottom: 1px solid var(--line);
            color: var(--heading);
            font-size: 11.5px;
        }.empty {
            padding: 30px 15px;
            text-align: center;
            color: var(--muted);
            font-size: 12px;
        }
</style>
<main class="content">

            <div class="page-heading">
                <h2>Parent Registration</h2>
                <p>Generate a secure registration code that a parent can use to associate their account with a student.</p>
            </div>

            <?php if ($successMessage): ?>
                <div class="message success">
                    <?= e($successMessage) ?>
                </div>
            <?php endif; ?>

            <?php if ($errorMessage): ?>
                <div class="message error">
                    <?= e($errorMessage) ?>
                </div>
            <?php endif; ?>

            <?php if ($generatedCode && $generatedStudent): ?>
                <section class="generated-card" id="generated-code">

                    <div class="generated-label">New Parent Registration Code</div>

                    <div class="student-name">
                        <?= e(
                            trim(
                                $generatedStudent["first_name"] . " " .
                                ($generatedStudent["middle_name"] !== null
                                    ? $generatedStudent["middle_name"] . " "
                                    : "") .
                                $generatedStudent["last_name"]
                            )
                        ) ?>
                    </div>

                    <div class="student-admission">
                        Admission Number:
                        <?= e($generatedStudent["admission_number"]) ?>
                    </div>

                    <div class="code-box">
                        <div class="code"><?= e($generatedCode) ?></div>
                        <div class="code-note">
                            Give this code to the student's parent/guardian.
                            It is valid for 30 days and can be used once.
                        </div>
                    </div>

                    <div class="print-row">
                        <button type="button" class="btn-secondary" onclick="window.print()">
                            Print Code
                        </button>
                    </div>

                </section>
            <?php endif; ?>

            <div class="grid">

                <section class="card generate-panel">

                    <div class="card-header">
                        <h3>Generate Registration Code</h3>
                        <p>
                            Select a student from your school. SRMS will generate
                            a unique registration code for the parent.
                        </p>
                    </div>

                    <form method="POST">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e($csrfToken) ?>"
                        >

                        <div class="form-group">
                            <label for="student_id">Student</label>

                            <select id="student_id" name="student_id" required>
                                <option value="">-- Select Student --</option>

                                <?php foreach ($students as $student): ?>
                                    <option value="<?= (int)$student["student_id"] ?>">
                                        <?= e(
                                            $student["admission_number"] . " — " .
                                            trim(
                                                $student["first_name"] . " " .
                                                ($student["middle_name"] !== null
                                                    ? $student["middle_name"] . " "
                                                    : "") .
                                                $student["last_name"]
                                            )
                                        ) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <button type="submit" class="btn">
                            Generate Registration Code
                        </button>

                    </form>

                </section>

                <section class="card recent-panel">

                    <div class="card-header">
                        <h3>Recent Registration Codes</h3>
                        <p>
                            The latest parent registration codes generated
                            for students in your school.
                        </p>
                    </div>

                    <?php if (!$registrationCodes): ?>

                        <div class="empty">
                            No parent registration codes have been generated yet.
                        </div>

                    <?php else: ?>

                        <div class="table-wrap">

                            <table>

                                <thead>
                                    <tr>
                                        <th>Student</th>
                                        <th>Code</th>
                                        <th>Status</th>
                                        <th>Expires</th>
                                    </tr>
                                </thead>

                                <tbody>

                                <?php foreach ($registrationCodes as $row): ?>

                                    <?php
                                    $studentName = trim(
                                        $row["first_name"] . " " .
                                        ($row["middle_name"] !== null
                                            ? $row["middle_name"] . " "
                                            : "") .
                                        $row["last_name"]
                                    );

                                    $statusClass = match ($row["code_status"]) {
                                        "ACTIVE" => "status-active",
                                        "USED" => "status-used",
                                        "EXPIRED" => "status-expired",
                                        default => "status-used"
                                    };
                                    ?>

                                    <tr>
                                        <td>
                                            <strong><?= e($studentName) ?></strong><br>
                                            <?= e($row["admission_number"]) ?>
                                        </td>

                                        <td>
                                            <strong><?= e($row["registration_code"]) ?></strong>
                                        </td>

                                        <td>
                                            <span class="status <?= e($statusClass) ?>">
                                                <?= e($row["code_status"]) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?= e(
                                                date(
                                                    "d M Y",
                                                    strtotime($row["expires_at"])
                                                )
                                            ) ?>
                                        </td>
                                    </tr>

                                <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php endif; ?>

                </section>

            </div>

        </main>
<?php endif; ?>
<?php if ($page === "subscription"): ?>
<?php
require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role_code"] ?? "") !== "SCHOOL_ADMIN") {
    http_response_code(403);
    die("Access denied.");
}

$school_id = (int)($_SESSION["school_id"] ?? 0);
$first_name = $_SESSION["first_name"] ?? "";
$middle_name = $_SESSION["middle_name"] ?? "";
$last_name = $_SESSION["last_name"] ?? "";
$role_name = $_SESSION["role_name"] ?? "School Administrator";
$username = $_SESSION["username"] ?? "school_admin";

$full_name = trim($first_name . " " . ($middle_name !== "" ? $middle_name . " " : "") . $last_name);
if ($full_name === "") {
    $full_name = $username;
}
function subscription_badge_class(string $status): string
{
    return match ($status) {
        "ACTIVE" => "badge-active",
        "PENDING" => "badge-pending",
        "EXPIRED" => "badge-expired",
        "SUSPENDED" => "badge-suspended",
        "CANCELLED" => "badge-cancelled",
        default => "badge-default",
    };
}

function payment_badge_class(string $status): string
{
    return match ($status) {
        "SUCCESS" => "badge-active",
        "PENDING" => "badge-pending",
        "FAILED" => "badge-expired",
        "CANCELLED" => "badge-cancelled",
        "REFUNDED" => "badge-refunded",
        default => "badge-default",
    };
}

if ($school_id <= 0) {
    http_response_code(403);
    die("Your school account could not be identified.");
}

$schoolStmt = $pdo->prepare("
    SELECT school_id, school_code, school_name, school_type
    FROM schools
    WHERE school_id = ?
    LIMIT 1
");
$schoolStmt->execute([$school_id]);
$school = $schoolStmt->fetch(PDO::FETCH_ASSOC);

if (!$school) {
    http_response_code(403);
    die("School account could not be verified.");
}

$currentSubscriptionStmt = $pdo->prepare("
    SELECT
        sub.subscription_id,
        sub.school_id,
        sub.plan_id,
        sub.start_date,
        sub.end_date,
        sub.status,
        p.plan_name,
        p.duration_months,
        p.price,
        p.description AS plan_description
    FROM subscriptions sub
    JOIN subscription_plans p ON sub.plan_id = p.plan_id
    WHERE sub.school_id = ?
      AND sub.status = 'ACTIVE'
      AND CURDATE() BETWEEN sub.start_date AND sub.end_date
    ORDER BY sub.end_date DESC, sub.subscription_id DESC
    LIMIT 1
");
$currentSubscriptionStmt->execute([$school_id]);
$currentSubscription = $currentSubscriptionStmt->fetch(PDO::FETCH_ASSOC);

$latestSubscription = null;
if (!$currentSubscription) {
    $latestSubscriptionStmt = $pdo->prepare("
        SELECT
            sub.subscription_id,
            sub.school_id,
            sub.plan_id,
            sub.start_date,
            sub.end_date,
            sub.status,
            p.plan_name,
            p.duration_months,
            p.price,
            p.description AS plan_description
        FROM subscriptions sub
        JOIN subscription_plans p ON sub.plan_id = p.plan_id
        WHERE sub.school_id = ?
        ORDER BY sub.end_date DESC, sub.subscription_id DESC
        LIMIT 1
    ");
    $latestSubscriptionStmt->execute([$school_id]);
    $latestSubscription = $latestSubscriptionStmt->fetch(PDO::FETCH_ASSOC);
}

$displaySubscription = $currentSubscription ?: $latestSubscription;
$hasActiveSubscription = $currentSubscription !== false && $currentSubscription !== null;
$daysRemaining = null;
$subscriptionProgress = 0;

/*
 * A renewal approved before the current subscription expires is stored as
 * a future ACTIVE subscription. Keep it separate from the current period
 * so the School Admin can clearly see the already-paid renewal.
 */
$upcomingSubscriptionStmt = $pdo->prepare("
    SELECT
        sub.subscription_id,
        sub.plan_id,
        sub.start_date,
        sub.end_date,
        sub.status,
        p.plan_name,
        p.duration_months,
        p.price
    FROM subscriptions sub
    JOIN subscription_plans p
        ON sub.plan_id = p.plan_id
    WHERE sub.school_id = ?
      AND sub.status = 'ACTIVE'
      AND sub.start_date > CURDATE()
    ORDER BY sub.start_date ASC, sub.subscription_id ASC
    LIMIT 1
");
$upcomingSubscriptionStmt->execute([$school_id]);
$upcomingSubscription = $upcomingSubscriptionStmt->fetch(PDO::FETCH_ASSOC);

if ($displaySubscription) {
    $startDate = new DateTime($displaySubscription["start_date"]);
    $endDate = new DateTime($displaySubscription["end_date"]);
    $today = new DateTime("today");

    if ($hasActiveSubscription) {
        $daysRemaining = max(0, (int)$today->diff($endDate)->format("%r%a"));
        $totalDays = max(1, (int)$startDate->diff($endDate)->format("%a") + 1);
        $elapsedDays = max(0, (int)$startDate->diff($today)->format("%r%a") + 1);
        $subscriptionProgress = min(100, max(0, (int)round(($elapsedDays / $totalDays) * 100)));
    }
}

$paymentStmt = $pdo->prepare("
    SELECT
        payment_id,
        subscription_id,
        amount,
        currency,
        provider,
        control_number,
        transaction_reference,
        status,
        paid_at,
        created_at
    FROM payments
    WHERE school_id = ?
    ORDER BY created_at DESC, payment_id DESC
");
$paymentStmt->execute([$school_id]);
$payments = $paymentStmt->fetchAll(PDO::FETCH_ASSOC);

$totalPayments = count($payments);
$successfulPayments = 0;
$totalPaid = 0.00;
foreach ($payments as $payment) {
    if ($payment["status"] === "SUCCESS") {
        $successfulPayments++;
        $totalPaid += (float)$payment["amount"];
    }
}
?>
<style>
*{box-sizing:border-box}.subscription-hero{border-radius:18px;padding:30px}.eyebrow{color:var(--blue);font-size:13px;font-weight:700;letter-spacing:1px;text-transform:uppercase}.subscription-hero h3{margin:8px 0 7px;color:var(--heading);font-size:27px}.subscription-description{margin:0;color:#7d8c9c;font-size:14px}.subscription-info-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:15px;margin-top:28px}.info-box{background:#f8fbfe;border:1px solid #e4edf5;border-radius:13px;padding:18px}.reference{font-family:Consolas,"Courier New",monospace;color:#718095;font-size:12px}.notice{margin-top:23px;padding:17px 19px;border-radius:12px;border:1px solid #d8e9f7;background:#f1f8fe;color:#60778d;font-size:13px;line-height:1.6}
</style>
<section class="sa-content">
    <div class="page-heading">
        <h2>Subscription</h2>
        <p>Manage your school's SRMS subscription and review payment history.</p>
    </div>

    <section class="subscription-hero">
    <?php if ($displaySubscription): ?>
        <div class="subscription-hero-header">
            <div>
                <div class="eyebrow"><?php echo $hasActiveSubscription ? "Current Subscription" : "Latest Subscription"; ?></div>
                <h3><?php echo e($displaySubscription["plan_name"]); ?></h3>
                <p class="subscription-description"><?php echo e($school["school_name"]); ?> &nbsp;•&nbsp; <?php echo e($school["school_code"]); ?></p>
            </div>
            <span class="status-badge <?php echo e(subscription_badge_class($displaySubscription["status"])); ?>"><span class="status-dot"></span><?php echo e($displaySubscription["status"]); ?></span>
        </div>

        <div class="subscription-info-grid">
            <div class="info-box"><div class="info-box-label">Plan</div><div class="info-box-value"><?php echo e($displaySubscription["plan_name"]); ?></div></div>
            <div class="info-box"><div class="info-box-label">Price</div><div class="info-box-value price">TZS <?php echo number_format((float)$displaySubscription["price"], 2); ?></div></div>
            <div class="info-box"><div class="info-box-label">Start Date</div><div class="info-box-value"><?php echo e(date("d M Y", strtotime($displaySubscription["start_date"]))); ?></div></div>
            <div class="info-box"><div class="info-box-label">End Date</div><div class="info-box-value"><?php echo e(date("d M Y", strtotime($displaySubscription["end_date"]))); ?></div></div>
        </div>

        <?php if ($hasActiveSubscription): ?>
        <div class="progress-area">
            <div class="progress-header"><span>Subscription period</span><strong><?php echo $daysRemaining; ?> day(s) remaining</strong></div>
            <div class="progress-track"><div class="progress-bar" style="width: <?php echo $subscriptionProgress; ?>%;"></div></div>
        </div>
        <?php endif; ?>

        <div class="subscription-actions">
            <button type="button" class="sa-btn sa-btn-secondary" onclick="window.print();">Print</button>
            <a href="renew_subscription.php" class="sa-btn sa-btn-primary">Renew Subscription</a>
        </div>
    <?php else: ?>
        <div class="subscription-hero-header">
            <div><div class="eyebrow">Subscription</div><h3>No Subscription Found</h3><p class="subscription-description"><?php echo e($school["school_name"]); ?></p></div>
            <span class="status-badge badge-expired"><span class="status-dot"></span>INACTIVE</span>
        </div>
        <div class="notice">Your school does not currently have a subscription record. You can start a new subscription from the renewal area.</div>
        <div class="subscription-actions"><a href="renew_subscription.php" class="sa-btn sa-btn-primary">Start Subscription</a></div>
    <?php endif; ?>
    </section>

    <?php if ($upcomingSubscription): ?>
    <section class="section-card upcoming-card">
        <div class="section-card-header">
            <div>
                <h3>Upcoming Paid Subscription</h3>
                <p>Your next Annual Plan has already been approved and will start automatically when the current period ends.</p>
            </div>
            <span class="status-badge badge-active"><span class="status-dot"></span>ACTIVE</span>
        </div>

        <div class="subscription-info-grid">
            <div class="info-box">
                <div class="info-box-label">Plan</div>
                <div class="info-box-value"><?php echo e($upcomingSubscription["plan_name"]); ?></div>
            </div>
            <div class="info-box">
                <div class="info-box-label">Price</div>
                <div class="info-box-value price">TZS <?php echo number_format((float)$upcomingSubscription["price"], 2); ?></div>
            </div>
            <div class="info-box">
                <div class="info-box-label">Starts</div>
                <div class="info-box-value"><?php echo e(date("d M Y", strtotime($upcomingSubscription["start_date"]))); ?></div>
            </div>
            <div class="info-box">
                <div class="info-box-label">Ends</div>
                <div class="info-box-value"><?php echo e(date("d M Y", strtotime($upcomingSubscription["end_date"]))); ?></div>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <div class="summary-grid">
        <div class="summary-card"><div class="summary-card-label">Subscription Status</div><div class="summary-card-value"><?php echo $hasActiveSubscription ? "ACTIVE" : "INACTIVE"; ?></div><div class="summary-card-note">Current school account access</div></div>
        <div class="summary-card"><div class="summary-card-label">Successful Payments</div><div class="summary-card-value"><?php echo $successfulPayments; ?></div><div class="summary-card-note">Confirmed payment transactions</div></div>
        <div class="summary-card"><div class="summary-card-label">Total Paid</div><div class="summary-card-value">TZS <?php echo number_format($totalPaid, 2); ?></div><div class="summary-card-note">Across recorded successful payments</div></div>
    </div>

    <section class="section-card">
        <div class="section-card-header">
            <div><h3>Payment History</h3><p>Payments recorded for this school account.</p></div>
            <div class="summary-card-note"><?php echo $totalPayments; ?> transaction(s)</div>
        </div>
        <?php if (count($payments) > 0): ?>
        <div class="table-wrap">
            <table class="payment-table">
                <thead><tr><th>Date</th><th>Control Number</th><th>Amount</th><th>Provider</th><th>Transaction Reference</th><th>Status</th><th>Paid At</th></tr></thead>
                <tbody>
                <?php foreach ($payments as $payment): ?>
                    <tr>
                        <td><?php echo e(date("d M Y", strtotime($payment["created_at"]))); ?></td>
                        <td><span class="reference"><?php echo e($payment["control_number"] ?: "—"); ?></span></td>
                        <td class="payment-amount"><?php echo e($payment["currency"]); ?> <?php echo number_format((float)$payment["amount"], 2); ?></td>
                        <td><?php echo e($payment["provider"] ?: "—"); ?></td>
                        <td><span class="reference"><?php echo e($payment["transaction_reference"] ?: "—"); ?></span></td>
                        <td><span class="status-badge <?php echo e(payment_badge_class($payment["status"])); ?>"><span class="status-dot"></span><?php echo e($payment["status"]); ?></span></td>
                        <td><?php echo $payment["paid_at"] ? e(date("d M Y H:i", strtotime($payment["paid_at"]))) : "—"; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="empty-state"><div class="empty-state-icon">💳</div><h4>No payment transactions yet</h4><p>Payments made by this school will appear here after they are recorded.</p></div>
        <?php endif; ?>
    </section>

    <div class="notice"><strong>Payment security:</strong> SRMS will activate or extend a subscription only after the payment has been confirmed by the payment service. A browser redirect alone will not be treated as proof of payment.</div>
</section>
<?php endif; ?>
<?php if ($page === "payments"): ?>
<?php
require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role_code"] ?? "") !== "SCHOOL_ADMIN") {
    http_response_code(403);
    die("Access denied.");
}

$schoolId = (int)($_SESSION["school_id"] ?? 0);

if ($schoolId <= 0) {
    http_response_code(403);
    die("School account not found.");
}

function payments_escape(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

function payments_badge_class(string $status): string
{
    return match (strtoupper($status)) {
        "SUCCESS" => "success",
        "PENDING" => "pending",
        "FAILED", "CANCELLED", "REFUNDED" => "danger",
        default => "default",
    };
}

$payments = [];
$dbError = null;

try {
    /*
     * database.php creates a PDO connection in $pdo.
     * Only payments belonging to the logged-in school are retrieved.
     */
    $stmt = $pdo->prepare(
        "SELECT payment_id,
                control_number,
                amount,
                currency,
                provider,
                transaction_reference,
                status,
                paid_at,
                created_at
         FROM payments
         WHERE school_id = :school_id
         ORDER BY created_at DESC, payment_id DESC"
    );

    $stmt->execute([
        ":school_id" => $schoolId
    ]);

    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    $dbError = $e->getMessage();
}

$totalTransactions = count($payments);
$successfulPayments = 0;
$pendingPayments = 0;
$totalPaid = 0.0;

foreach ($payments as $payment) {
    $status = strtoupper((string)($payment["status"] ?? ""));
    $amount = (float)($payment["amount"] ?? 0);

    if ($status === "SUCCESS") {
        $successfulPayments++;
        $totalPaid += $amount;
    }

    if ($status === "PENDING") {
        $pendingPayments++;
    }
}
?>
<style>

</style>
<main class="payments-page">

    <div class="page-heading">
        <h2>Payments</h2>
        <p>View and monitor payment transactions for your school's SRMS subscription.</p>
    </div>

    <?php if ($dbError !== null): ?>
        <div class="error">
            <strong>Payment records could not be loaded.</strong>
            Please check the database connection and the payments table.
        </div>
    <?php endif; ?>

    <div class="summary-grid">

        <div class="summary-card">
            <div class="summary-label">Total Transactions</div>
            <div class="summary-value"><?php echo $totalTransactions; ?></div>
            <div class="summary-note">All recorded payment requests</div>
        </div>

        <div class="summary-card">
            <div class="summary-label">Successful Payments</div>
            <div class="summary-value success"><?php echo $successfulPayments; ?></div>
            <div class="summary-note">Confirmed by the payment service</div>
        </div>

        <div class="summary-card">
            <div class="summary-label">Pending Payments</div>
            <div class="summary-value pending"><?php echo $pendingPayments; ?></div>
            <div class="summary-note">Awaiting confirmation</div>
        </div>

        <div class="summary-card">
            <div class="summary-label">Total Paid</div>
            <div class="summary-value money">
                TZS <?php echo number_format($totalPaid, 2); ?>
            </div>
            <div class="summary-note">Confirmed successful payments</div>
        </div>

    </div>

    <section class="history-card">

        <div class="history-header">
            <div>
                <h3>Payment History</h3>
                <p>All payment transactions recorded for this school account.</p>
            </div>

            <div class="transaction-count">
                <?php echo $totalTransactions; ?> transaction(s)
            </div>
        </div>

        <?php if (count($payments) > 0): ?>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Amount</th>
                            <th>Control Number</th>
                            <th>Provider</th>
                            <th>Transaction Reference</th>
                            <th>Status</th>
                            <th>Paid At</th>
                        </tr>
                    </thead>

                    <tbody>
                    <?php foreach ($payments as $payment): ?>

                        <?php
                        $status = strtoupper((string)($payment["status"] ?? ""));
                        $statusClass = payments_badge_class($status);
                        ?>

                        <tr>
                            <td>
                                <?php
                                echo !empty($payment["created_at"])
                                    ? payments_escape(date("d M Y", strtotime($payment["created_at"])))
                                    : "—";
                                ?>
                            </td>

                            <td class="amount">
                                <?php echo payments_escape($payment["currency"] ?? "TZS"); ?>
                                <?php echo number_format((float)($payment["amount"] ?? 0), 2); ?>
                            </td>

                            <td>
                                <span class="reference">
                                    <?php echo payments_escape($payment["control_number"] ?? "—"); ?>
                                </span>
                            </td>

                            <td class="provider">
                                <?php echo payments_escape($payment["provider"] ?? "—"); ?>
                            </td>

                            <td>
                                <span class="reference">
                                    <?php echo payments_escape($payment["transaction_reference"] ?? "—"); ?>
                                </span>
                            </td>

                            <td>
                                <span class="status <?php echo payments_escape($statusClass); ?>">
                                    <span class="status-dot"></span>
                                    <?php echo payments_escape($status ?: "UNKNOWN"); ?>
                                </span>
                            </td>

                            <td>
                                <?php
                                echo !empty($payment["paid_at"])
                                    ? payments_escape(date("d M Y H:i", strtotime($payment["paid_at"])))
                                    : "—";
                                ?>
                            </td>
                        </tr>

                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

        <?php else: ?>

            <div class="empty">
                <div style="font-size:30px;">💳</div>
                <h4>No payment transactions yet</h4>
                <p>
                    Once your school creates a payment request, the transaction
                    will appear here with its current status.
                </p>
                <a href="renew_subscription.php">Go to Subscription Renewal</a>
            </div>

        <?php endif; ?>

    </section>

    <div class="notice">
        <strong>Payment security:</strong>
        A browser redirect alone is not treated as proof of payment.
        SRMS will treat a transaction as confirmed only after the payment
        service verifies it. Confirmed payments can then be used to activate
        or extend the school's subscription.
    </div>

</main>
<?php endif; ?>
<?php if ($page === "school_profile"): ?>
<?php
require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role_code"] ?? "") !== "SCHOOL_ADMIN") {
    http_response_code(403);
    die("Access denied.");
}

$schoolId = (int)($_SESSION["school_id"] ?? 0);

if ($schoolId <= 0) {
    http_response_code(403);
    die("School account not found.");
}


/*
|--------------------------------------------------------------------------
| Load school information
|--------------------------------------------------------------------------
*/

$school = null;
$dbError = null;

try {

    $stmt = $pdo->prepare("
        SELECT
            school_id,
            department_id,
            school_code,
            school_name,
            school_type,
            created_at
        FROM schools
        WHERE school_id = :school_id
        LIMIT 1
    ");

    $stmt->execute([
        ":school_id" => $schoolId
    ]);

    $school = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$school) {
        $dbError = "School information could not be found.";
    }

} catch (PDOException $e) {

    $dbError = "Unable to load school information.";
}


/*
|--------------------------------------------------------------------------
| Escape helper
|--------------------------------------------------------------------------
*/

function school_profile_escape(mixed $value): string
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        "UTF-8"
    );
}


/*
|--------------------------------------------------------------------------
| Load School Admin layout
|--------------------------------------------------------------------------
*/
?>
<style>
.profile-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
    margin-top: 25px;
}.profile-item {
    padding: 20px;
    background: #f7f9fc;
    border: 1px solid #e5ebf2;
    border-radius: 12px;
}.profile-item strong {
    display: block;
    color: #25344a;
    font-size: 16px;
    font-weight: 600;
}.profile-section-title {
    margin-bottom: 20px;
}.profile-note {
    background: #f7fbff;
}.profile-note .profile-section-title {
    margin-bottom: 0;
}
</style>
<main class="content school-profile-page">

    <!-- PAGE HEADER -->
    <section class="page-header">

        <div>

            <h1>School Profile</h1>

            <p>
                View the basic information registered for your school account.
            </p>

        </div>

    </section>


    <?php if ($dbError !== null): ?>

        <div class="profile-alert profile-alert-error">
            <?php echo school_profile_escape($dbError); ?>
        </div>

    <?php elseif ($school): ?>

        <!-- =========================================================
             SCHOOL INFORMATION
             ========================================================= -->

        <section class="profile-card">

            <div class="profile-card-header">

                <div>

                    <span class="section-label">
                        SCHOOL INFORMATION
                    </span>

                    <h2>
                        <?php
                        echo school_profile_escape(
                            $school["school_name"]
                        );
                        ?>
                    </h2>

                    <p>
                        Basic information registered for this SRMS school account.
                    </p>

                </div>

                <div class="school-code-badge">

                    <?php
                    echo school_profile_escape(
                        $school["school_code"]
                    );
                    ?>

                </div>

            </div>


            <!-- INFORMATION GRID -->

            <div class="profile-grid">

                <!-- SCHOOL NAME -->

                <div class="profile-item">

                    <span class="profile-label">
                        School Name
                    </span>

                    <strong>
                        <?php
                        echo school_profile_escape(
                            $school["school_name"]
                        );
                        ?>
                    </strong>

                </div>


                <!-- SCHOOL CODE -->

                <div class="profile-item">

                    <span class="profile-label">
                        School Code
                    </span>

                    <strong>
                        <?php
                        echo school_profile_escape(
                            $school["school_code"]
                        );
                        ?>
                    </strong>

                </div>


                <!-- SCHOOL TYPE -->

                <div class="profile-item">

                    <span class="profile-label">
                        School Type
                    </span>

                    <strong>
                        <?php
                        echo school_profile_escape(
                            $school["school_type"]
                        );
                        ?>
                    </strong>

                </div>


                <!-- DEPARTMENT -->

                <div class="profile-item">

                    <span class="profile-label">
                        Department ID
                    </span>

                    <strong>
                        <?php
                        echo school_profile_escape(
                            $school["department_id"]
                        );
                        ?>
                    </strong>

                </div>


                <!-- SCHOOL ACCOUNT ID -->

                <div class="profile-item">

                    <span class="profile-label">
                        School Account ID
                    </span>

                    <strong>
                        <?php
                        echo school_profile_escape(
                            $school["school_id"]
                        );
                        ?>
                    </strong>

                </div>


                <!-- REGISTERED DATE -->

                <div class="profile-item">

                    <span class="profile-label">
                        Registered Date
                    </span>

                    <strong>

                        <?php

                        echo date(
                            "d M Y",
                            strtotime($school["created_at"])
                        );

                        ?>

                    </strong>

                </div>

            </div>

        </section>


        <!-- =========================================================
             ACCOUNT STATUS
             ========================================================= -->

        <section class="profile-card">

            <div class="profile-section-title">

                <span class="section-label">
                    ACCOUNT STATUS
                </span>

                <h2>
                    School Account
                </h2>

                <p>
                    Your school account is managed through the
                    SRMS School Administration Portal.
                </p>

            </div>


            <div class="account-status-box">

                <span class="status-dot"></span>

                <div>

                    <strong>
                        School account registered
                    </strong>

                    <p>
                        Subscription, payment and administrative
                        information can be managed from the School
                        Administration Portal.
                    </p>

                </div>

            </div>

        </section>


        <!-- =========================================================
             FUTURE PROFILE INFORMATION
             ========================================================= -->

        <section class="profile-card profile-note">

            <div class="profile-section-title">

                <span class="section-label">
                    PROFILE MANAGEMENT
                </span>

                <h2>
                    Additional School Information
                </h2>

                <p>
                    Additional contact and administrative information
                    can be added to the school profile in a future
                    version of SRMS.
                </p>

            </div>

        </section>

    <?php endif; ?>

</main>
<?php endif; ?>
<?php if ($page === "users"): ?>
<?php
require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role_code"] ?? "") !== "SCHOOL_ADMIN") {
    http_response_code(403);
    die("Access denied.");
}

$school_id = (int)($_SESSION["school_id"] ?? 0);

if ($school_id <= 0) {
    http_response_code(403);
    die("Your school account could not be identified.");
}

$first_name = $_SESSION["first_name"] ?? "";
$middle_name = $_SESSION["middle_name"] ?? "";
$last_name = $_SESSION["last_name"] ?? "";
$role_name = $_SESSION["role_name"] ?? "School Administrator";

$full_name = trim(
    $first_name . " " .
    ($middle_name !== "" ? $middle_name . " " : "") .
    $last_name
);

if ($full_name === "") {
    $full_name = $_SESSION["username"] ?? "School Administrator";
}
/* ============================================================
   CSRF PROTECTION
============================================================ */
if (empty($_SESSION["csrf_school_users"])) {
    $_SESSION["csrf_school_users"] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION["csrf_school_users"];

$success = $_SESSION["school_users_success"] ?? "";
$error = $_SESSION["school_users_error"] ?? "";
unset($_SESSION["school_users_success"], $_SESSION["school_users_error"]);

/* ============================================================
   VERIFY SCHOOL
============================================================ */
$schoolStmt = $pdo->prepare("
    SELECT
        school_id,
        school_code,
        school_name,
        school_type,
        department_id
    FROM schools
    WHERE school_id = ?
    LIMIT 1
");
$schoolStmt->execute([$school_id]);
$school = $schoolStmt->fetch(PDO::FETCH_ASSOC);

if (!$school) {
    http_response_code(403);
    die("School account could not be verified.");
}

/* ============================================================
   CREATE SCHOOL USER
============================================================ */
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $postedCsrf = $_POST["csrf_token"] ?? "";

    if (!hash_equals($csrf, $postedCsrf)) {
        $_SESSION["school_users_error"] = "Your session security token is invalid. Please try again.";
        header("Location: dashboard.php?page=users");
        exit;
    }

    $accountType = strtoupper(trim($_POST["account_type"] ?? ""));
    $firstName = trim($_POST["first_name"] ?? "");
    $middleName = trim($_POST["middle_name"] ?? "");
    $lastName = trim($_POST["last_name"] ?? "");
    $username = trim($_POST["username"] ?? "");
    $email = trim($_POST["email"] ?? "");
    $phone = trim($_POST["phone"] ?? "");
    $password = $_POST["password"] ?? "";
    $confirmPassword = $_POST["confirm_password"] ?? "";

    $errors = [];

    if (!in_array($accountType, ["ACADEMIC_OFFICER", "TEACHER"], true)) {
        $errors[] = "Please select a valid account type.";
    }

    if ($firstName === "") {
        $errors[] = "First name is required.";
    }

    if ($lastName === "") {
        $errors[] = "Last name is required.";
    }

    if ($username === "") {
        $errors[] = "Username is required.";
    } elseif (!preg_match('/^[A-Za-z0-9._-]{3,100}$/', $username)) {
        $errors[] = "Username must be 3–100 characters and may contain letters, numbers, dots, underscores and hyphens.";
    }

    if ($email !== "" && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }

    if ($password === "") {
        $errors[] = "Password is required.";
    } elseif (strlen($password) < 8) {
        $errors[] = "Password must be at least 8 characters.";
    }

    if ($password !== $confirmPassword) {
        $errors[] = "Password and confirm password do not match.";
    }

    if (!$errors) {
        try {
            /* --------------------------------------------------------
               Confirm the selected role exists.
            -------------------------------------------------------- */
            $roleStmt = $pdo->prepare("
                SELECT role_id, role_name
                FROM roles
                WHERE role_code = ?
                LIMIT 1
            ");
            $roleStmt->execute([$accountType]);
            $role = $roleStmt->fetch(PDO::FETCH_ASSOC);

            if (!$role) {
                throw new RuntimeException("The selected account role is not configured.");
            }

            /* --------------------------------------------------------
               Username uniqueness.
            -------------------------------------------------------- */
            $usernameStmt = $pdo->prepare("
                SELECT user_id
                FROM users
                WHERE username = ?
                LIMIT 1
            ");
            $usernameStmt->execute([$username]);

            if ($usernameStmt->fetch()) {
                $errors[] = "That username is already in use. Please choose another username.";
            }

            /* --------------------------------------------------------
               Email uniqueness.
               Empty email is stored as NULL.
            -------------------------------------------------------- */
            if ($email !== "") {
                $emailStmt = $pdo->prepare("
                    SELECT user_id
                    FROM users
                    WHERE email = ?
                    LIMIT 1
                ");
                $emailStmt->execute([$email]);

                if ($emailStmt->fetch()) {
                    $errors[] = "That email address is already in use.";
                }
            }

            if (!$errors) {
                $pdo->beginTransaction();

                $passwordHash = password_hash($password, PASSWORD_DEFAULT);

                $userStmt = $pdo->prepare("
                    INSERT INTO users (
                        username,
                        password_hash,
                        first_name,
                        middle_name,
                        last_name,
                        email,
                        phone,
                        is_active
                    )
                    VALUES (?, ?, ?, ?, ?, ?, ?, 1)
                ");

                $userStmt->execute([
                    $username,
                    $passwordHash,
                    $firstName,
                    $middleName !== "" ? $middleName : null,
                    $lastName,
                    $email !== "" ? $email : null,
                    $phone !== "" ? $phone : null
                ]);

                $newUserId = (int)$pdo->lastInsertId();

                $userRoleStmt = $pdo->prepare("
                    INSERT INTO user_roles (
                        user_id,
                        role_id,
                        department_id,
                        school_id
                    )
                    VALUES (?, ?, NULL, ?)
                ");

                $userRoleStmt->execute([
                    $newUserId,
                    (int)$role["role_id"],
                    $school_id
                ]);

                $pdo->commit();

                $_SESSION["school_users_success"] =
                    $role["role_name"] . " account created successfully for " .
                    trim($firstName . " " . $lastName) . ".";

                header("Location: dashboard.php?page=users");
                exit;
            }

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = $e->getMessage();

            if ($error === "") {
                $error = "The account could not be created. Please try again.";
            }
        }
    }

    if ($errors) {
        $_SESSION["school_users_error"] = implode(" ", $errors);
        header("Location: dashboard.php?page=users");
        exit;
    }

    if ($error !== "") {
        $_SESSION["school_users_error"] = $error;
        header("Location: dashboard.php?page=users");
        exit;
    }
}

/* ============================================================
   LOAD SCHOOL USERS
============================================================ */
$usersStmt = $pdo->prepare("
    SELECT
        u.user_id,
        u.username,
        u.first_name,
        u.middle_name,
        u.last_name,
        u.email,
        u.phone,
        u.is_active,
        u.created_at,
        r.role_code,
        r.role_name
    FROM users u
    INNER JOIN user_roles ur
        ON ur.user_id = u.user_id
    INNER JOIN roles r
        ON r.role_id = ur.role_id
    WHERE ur.school_id = ?
      AND r.role_code IN ('ACADEMIC_OFFICER', 'TEACHER')
    ORDER BY
        CASE
            WHEN r.role_code = 'ACADEMIC_OFFICER' THEN 1
            WHEN r.role_code = 'TEACHER' THEN 2
            ELSE 3
        END,
        u.first_name,
        u.last_name,
        u.username
");
$usersStmt->execute([$school_id]);
$schoolUsers = $usersStmt->fetchAll(PDO::FETCH_ASSOC);

$academicOfficerCount = 0;
$teacherCount = 0;

foreach ($schoolUsers as $schoolUser) {
    if ($schoolUser["role_code"] === "ACADEMIC_OFFICER") {
        $academicOfficerCount++;
    } elseif ($schoolUser["role_code"] === "TEACHER") {
        $teacherCount++;
    }
}
?>
<style>
* {
            box-sizing: border-box;
        }.grid {
            display: grid;
            grid-template-columns: minmax(330px, .9fr) minmax(520px, 1.6fr);
            gap: 25px;
            align-items: start;
        }.form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 17px;
        }.field {
            display: flex;
            flex-direction: column;
            gap: 7px;
        }.field.full {
            grid-column: 1 / -1;
        }.field input,
        .field select {
            width: 100%;
            min-height: 45px;
            border: 1px solid #d7e0e8;
            border-radius: 9px;
            padding: 0 13px;
            background: #fff;
            color: #42566b;
            font-family: inherit;
            font-size: 13px;
            outline: none;
        }.field input:focus,
        .field select:focus {
            border-color: var(--blue);
            box-shadow: 0 0 0 3px rgba(8, 118, 209, .08);
        }.role-choice {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
        }.role-option {
            position: relative;
        }.role-option input {
            position: absolute;
            opacity: 0;
            pointer-events: none;
        }th {
            padding: 14px 17px;
            background: #f8fafc;
            border-bottom: 1px solid #e4ebf1;
            color: #788798;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .4px;
            text-align: left;
            text-transform: uppercase;
        }td {
            padding: 16px 17px;
            border-bottom: 1px solid #edf1f5;
            color: #536579;
            font-size: 13px;
            vertical-align: middle;
        }.security-note {
            margin-top: 18px;
            padding: 13px 15px;
            border-radius: 9px;
            background: #f8fafc;
            border: 1px solid #e6edf3;
            color: #8391a0;
            font-size: 11px;
            line-height: 1.5;
        }
</style>
<section class="sa-content">

            <div class="page-heading">
                <h2>User Management</h2>
                <p>Create and manage academic staff accounts belonging to your school.</p>
            </div>

            <div class="school-banner">
                <div class="school-banner-label">School Account</div>
                <div class="school-banner-name"><?php echo e($school["school_name"]); ?></div>
                <div class="school-banner-code">
                    <?php echo e($school["school_code"]); ?> &nbsp;•&nbsp;
                    <?php echo e($school["school_type"]); ?>
                </div>
            </div>

            <?php if ($success !== ""): ?>
                <div class="alert alert-success">
                    <?php echo e($success); ?>
                </div>
            <?php endif; ?>

            <?php if ($error !== ""): ?>
                <div class="alert alert-error">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <div class="grid">

                <!-- =================================================
                     CREATE USER
                ================================================== -->
                <section class="panel">

                    <div class="panel-header">
                        <h3>Create New User</h3>
                        <p>
                            Create an Academic Officer or Teacher account
                            for this school.
                        </p>
                    </div>

                    <div class="panel-body">

                        <form method="post" action="dashboard.php?page=users">

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?php echo e($csrf); ?>"
                            >

                            <div class="form-grid">

                                <div class="field full">
                                    <label>Account Type</label>

                                    <div class="role-choice">

                                        <div class="role-option">
                                            <input
                                                type="radio"
                                                id="academic_officer"
                                                name="account_type"
                                                value="ACADEMIC_OFFICER"
                                                checked
                                            >

                                            <label for="academic_officer">
                                                <strong>Academic Officer</strong>
                                                <span>Manages school academic results and approvals.</span>
                                            </label>
                                        </div>

                                        <div class="role-option">
                                            <input
                                                type="radio"
                                                id="teacher"
                                                name="account_type"
                                                value="TEACHER"
                                            >

                                            <label for="teacher">
                                                <strong>Teacher</strong>
                                                <span>Enters and manages results for assigned classes and subjects.</span>
                                            </label>
                                        </div>

                                    </div>
                                </div>

                                <div class="field">
                                    <label for="first_name">First Name *</label>
                                    <input
                                        type="text"
                                        id="first_name"
                                        name="first_name"
                                        maxlength="100"
                                        required
                                    >
                                </div>

                                <div class="field">
                                    <label for="middle_name">Middle Name</label>
                                    <input
                                        type="text"
                                        id="middle_name"
                                        name="middle_name"
                                        maxlength="100"
                                    >
                                </div>

                                <div class="field">
                                    <label for="last_name">Last Name *</label>
                                    <input
                                        type="text"
                                        id="last_name"
                                        name="last_name"
                                        maxlength="100"
                                        required
                                    >
                                </div>

                                <div class="field">
                                    <label for="username">Username *</label>
                                    <input
                                        type="text"
                                        id="username"
                                        name="username"
                                        maxlength="100"
                                        autocomplete="username"
                                        required
                                    >
                                </div>

                                <div class="field">
                                    <label for="email">Email</label>
                                    <input
                                        type="email"
                                        id="email"
                                        name="email"
                                        maxlength="150"
                                        autocomplete="email"
                                    >
                                </div>

                                <div class="field">
                                    <label for="phone">Phone</label>
                                    <input
                                        type="text"
                                        id="phone"
                                        name="phone"
                                        maxlength="30"
                                        autocomplete="tel"
                                    >
                                </div>

                                <div class="field">
                                    <label for="password">Password *</label>
                                    <input
                                        type="password"
                                        id="password"
                                        name="password"
                                        minlength="8"
                                        autocomplete="new-password"
                                        required
                                    >
                                    <small>Minimum 8 characters.</small>
                                </div>

                                <div class="field">
                                    <label for="confirm_password">Confirm Password *</label>
                                    <input
                                        type="password"
                                        id="confirm_password"
                                        name="confirm_password"
                                        minlength="8"
                                        autocomplete="new-password"
                                        required
                                    >
                                </div>

                            </div>

                            <div class="form-actions">
                                <button type="submit" class="btn-primary">
                                    Create Account
                                </button>
                            </div>

                            <div class="security-note">
                                The account will automatically be assigned to
                                <strong><?php echo e($school["school_name"]); ?></strong>.
                                The School Administrator cannot select or change another school's scope.
                            </div>

                        </form>

                    </div>

                </section>

                <!-- =================================================
                     EXISTING USERS
                ================================================== -->
                <section class="panel">

                    <div class="panel-header">
                        <h3>School Users</h3>
                        <p>
                            Academic Officers and Teachers currently registered
                            under this school.
                        </p>
                    </div>

                    <div class="summary-strip">

                        <div class="summary-box">
                            <span>Academic Officers</span>
                            <strong><?php echo number_format($academicOfficerCount); ?></strong>
                        </div>

                        <div class="summary-box">
                            <span>Teachers</span>
                            <strong><?php echo number_format($teacherCount); ?></strong>
                        </div>

                    </div>

                    <?php if (!$schoolUsers): ?>

                        <div class="empty-state">
                            <strong>No school users yet</strong>
                            <p>
                                Create an Academic Officer or Teacher account
                                using the form on the left.
                            </p>
                        </div>

                    <?php else: ?>

                        <div class="table-wrap">

                            <table>

                                <thead>
                                    <tr>
                                        <th>User</th>
                                        <th>Role</th>
                                        <th>Contact</th>
                                        <th>Status</th>
                                        <th>Created</th>
                                    </tr>
                                </thead>

                                <tbody>

                                <?php foreach ($schoolUsers as $schoolUser): ?>

                                    <?php
                                    $displayUserName = trim(
                                        $schoolUser["first_name"] . " " .
                                        ($schoolUser["middle_name"] !== null && $schoolUser["middle_name"] !== ""
                                            ? $schoolUser["middle_name"] . " "
                                            : "") .
                                        $schoolUser["last_name"]
                                    );

                                    $statusClass = (int)$schoolUser["is_active"] === 1
                                        ? "status-active"
                                        : "status-inactive";

                                    $statusText = (int)$schoolUser["is_active"] === 1
                                        ? "ACTIVE"
                                        : "INACTIVE";
                                    ?>

                                    <tr>

                                        <td>
                                            <div class="user-name">
                                                <?php echo e($displayUserName); ?>
                                            </div>

                                            <div class="user-username">
                                                @<?php echo e($schoolUser["username"]); ?>
                                            </div>
                                        </td>

                                        <td>
                                            <span class="role-badge">
                                                <?php echo e($schoolUser["role_name"]); ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?php if ($schoolUser["phone"] !== null && $schoolUser["phone"] !== ""): ?>
                                                <?php echo e($schoolUser["phone"]); ?>
                                            <?php elseif ($schoolUser["email"] !== null && $schoolUser["email"] !== ""): ?>
                                                <?php echo e($schoolUser["email"]); ?>
                                            <?php else: ?>
                                                <span style="color:#a5afbb;">—</span>
                                            <?php endif; ?>
                                        </td>

                                        <td>
                                            <span class="status-badge <?php echo e($statusClass); ?>">
                                                <?php echo e($statusText); ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?php echo e(date("d M Y", strtotime($schoolUser["created_at"]))); ?>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php endif; ?>

                </section>

            </div>

        </section>
<?php endif; ?>
</div></div></main>
</div>
<script>
(function(){
    const links = document.querySelectorAll('.sa-nav-link[data-page]');
    const url = new URL(window.location.href);
    const current = url.searchParams.get('page') || 'dashboard';
    links.forEach(link => {
        if (link.dataset.page === current) link.classList.add('active');
        link.addEventListener('click', function(){
            links.forEach(x => x.classList.remove('active'));
            this.classList.add('active');
        });
    });
})();
</script>

<style id="srms-master-polish">
/* =========================================================
   SRMS MASTER TYPOGRAPHY & MODULE POLISH
   Visual-only refinement: no database/query/flow changes.
   ========================================================= */
.sa-module,
.sa-module *{
    font-family:"Segoe UI",Arial,sans-serif;
}

.sa-module > .content,
.sa-module > .sa-content,
.sa-module > .payments-page,
.sa-module > .school-profile-page{
    width:100%;
    max-width:1180px;
    margin:0 auto;
}

/* Standard page heading across all seven modules */
.sa-module .page-heading,
.sa-module .heading,
.sa-module .page-header{
    margin:0 0 24px !important;
}
.sa-module .page-heading h1,
.sa-module .page-heading h2,
.sa-module .heading h1,
.sa-module .heading h2,
.sa-module .page-header h1{
    margin:0 !important;
    color:var(--sa-heading) !important;
    font-size:30px !important;
    line-height:1.2 !important;
    font-weight:700 !important;
    letter-spacing:-.25px;
}
.sa-module .page-heading p,
.sa-module .heading p,
.sa-module .page-header p{
    margin:8px 0 0 !important;
    color:var(--sa-text) !important;
    font-size:14px !important;
    line-height:1.55 !important;
    font-weight:400 !important;
}

/* Dashboard remains visually stronger, but uses the same family */
.sa-module .welcome-content h2{
    font-size:34px !important;
    line-height:1.2 !important;
    font-weight:800 !important;
}
.sa-module .welcome-content p{font-size:15px !important;}

/* Shared cards */
.sa-module .summary-card,
.sa-module .panel,
.sa-module .profile-card,
.sa-module .history-card,
.sa-module .section-card{
    background:#fff !important;
    border:1px solid var(--sa-border) !important;
    border-radius:16px !important;
    box-shadow:0 5px 18px rgba(24,55,82,.035);
}
.sa-module .panel-header,
.sa-module .section-card-header,
.sa-module .history-header,
.sa-module .profile-card-header{
    padding:20px 22px !important;
    border-bottom:1px solid #e8eef4 !important;
}
.sa-module .panel-header h3,
.sa-module .section-card-header h3,
.sa-module .history-header h3,
.sa-module .profile-section-title h3,
.sa-module .profile-card-header h3{
    margin:0 !important;
    color:var(--sa-heading) !important;
    font-size:18px !important;
    line-height:1.3 !important;
    font-weight:700 !important;
}
.sa-module .panel-header p,
.sa-module .section-card-header p,
.sa-module .history-header p,
.sa-module .profile-card-header p{
    margin:6px 0 0 !important;
    color:var(--sa-muted) !important;
    font-size:12px !important;
    line-height:1.5 !important;
}

/* Summary cards */
.sa-module .summary,
.sa-module .summary-grid{
    gap:18px !important;
}
.sa-module .summary-card{
    padding:20px 22px !important;
}
.sa-module .summary-card > span,
.sa-module .summary-card-label,
.sa-module .summary-label{
    display:block;
    color:#8797a8 !important;
    font-size:10px !important;
    line-height:1.3 !important;
    font-weight:700 !important;
    letter-spacing:.8px;
    text-transform:uppercase;
}
.sa-module .summary-card strong,
.sa-module .summary-card-value,
.sa-module .summary-value{
    display:block;
    margin-top:8px !important;
    color:var(--sa-heading) !important;
    font-size:22px !important;
    line-height:1.2 !important;
    font-weight:700 !important;
}
.sa-module .summary-card-note,
.sa-module .summary-note{
    margin-top:7px !important;
    color:#9aa8b7 !important;
    font-size:11px !important;
    line-height:1.45 !important;
}
.sa-module .summary-value.success{color:#16804e !important;background:transparent !important;}
.sa-module .summary-value.pending{color:#a56a00 !important;background:transparent !important;}
.sa-module .summary-value.money{color:var(--sa-heading) !important;background:transparent !important;}

/* Forms */
.sa-module label,
.sa-module .field label,
.sa-module .form-group label{
    color:#53687d !important;
    font-size:11.5px !important;
    line-height:1.35 !important;
    font-weight:700 !important;
}
.sa-module input,
.sa-module select,
.sa-module textarea{
    font-family:inherit !important;
    font-size:13px !important;
    color:#42566b !important;
}
.sa-module .field input,
.sa-module .field select,
.sa-module .form-group select{
    min-height:44px !important;
    border-radius:9px !important;
}
.sa-module .field small,
.sa-module .form-group small,
.sa-module .note,
.sa-module .code-note{
    font-size:10.5px !important;
    line-height:1.5 !important;
}
.sa-module .btn,
.sa-module .sa-btn{
    font-family:inherit !important;
    font-size:13px !important;
    font-weight:700 !important;
}

/* Tables */
.sa-module table{font-size:13px !important;}
.sa-module th{
    padding:13px 15px !important;
    color:#7d8d9e !important;
    font-size:9.5px !important;
    font-weight:700 !important;
    letter-spacing:.55px !important;
}
.sa-module td{
    padding:14px 15px !important;
    color:#596d81 !important;
    font-size:12.5px !important;
    line-height:1.45 !important;
}
.sa-module td strong,
.sa-module .name,
.sa-module .user-name{
    color:var(--sa-heading) !important;
    font-weight:700 !important;
}

/* Parent Registration */
.sa-module .form-group{margin-bottom:17px;}
.sa-module .code-box{border-radius:12px !important;}
.sa-module .code{font-size:25px !important;}

/* Subscription */
.sa-module .subscription-hero{
    padding:28px !important;
    border-radius:18px !important;
}
.sa-module .subscription-hero h3{
    font-size:28px !important;
    line-height:1.2 !important;
}
.sa-module .subscription-description{font-size:14px !important;}
.sa-module .subscription-info-grid{gap:15px !important;margin-top:25px !important;}
.sa-module .info-box{padding:18px !important;}
.sa-module .info-box-label{
    color:#8a99aa !important;
    font-size:10px !important;
    font-weight:700 !important;
    letter-spacing:.7px;
    text-transform:uppercase;
}
.sa-module .info-box-value{
    margin-top:7px !important;
    color:var(--sa-heading) !important;
    font-size:17px !important;
    line-height:1.3 !important;
    font-weight:700 !important;
}
.sa-module .progress-area{margin-top:25px !important;}
.sa-module .progress-header{
    display:flex !important;
    justify-content:space-between !important;
    align-items:center !important;
    gap:20px !important;
    margin-bottom:8px !important;
    color:#7b8d9f !important;
    font-size:12px !important;
}
.sa-module .progress-header strong{
    color:#718397 !important;
    font-size:12px !important;
    white-space:nowrap !important;
}
.sa-module .progress-track{height:8px !important;border-radius:999px !important;}
.sa-module .subscription-actions{margin-top:24px !important;}
.sa-module .status-badge{
    display:inline-flex !important;
    align-items:center !important;
    gap:7px !important;
    min-height:28px !important;
    padding:0 12px !important;
    border-radius:999px !important;
    font-size:11px !important;
    font-weight:700 !important;
}
.sa-module .status-dot{width:7px !important;height:7px !important;border-radius:50% !important;}

/* Payments */
.sa-module .payments-page{padding:0 !important;}
.sa-module .history-card{overflow:hidden;}
.sa-module .history-header{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:20px;
}
.sa-module .transaction-count{color:#8d9bab !important;font-size:12px !important;white-space:nowrap;}
.sa-module .payment-amount{font-weight:700 !important;color:var(--sa-heading) !important;}

/* School Profile */
.sa-module .profile-card{padding:0 !important;overflow:hidden;}
.sa-module .profile-section-title{margin:0 0 20px !important;}
.sa-module .profile-section-title h2,
.sa-module .profile-section-title h3{
    color:var(--sa-heading) !important;
    font-size:19px !important;
    font-weight:700 !important;
}
.sa-module .profile-section-title p{font-size:12px !important;color:var(--sa-muted) !important;}
.sa-module .profile-item strong{font-size:15px !important;}
.sa-module .profile-label{font-size:10px !important;letter-spacing:.6px;}

/* User Management */
.sa-module .school-banner{
    margin:0 0 22px !important;
    padding:16px 19px !important;
    background:#fff !important;
    border:1px solid var(--sa-border) !important;
    border-radius:14px !important;
}
.sa-module .school-banner-label{
    color:#8797a8 !important;
    font-size:10px !important;
    font-weight:700 !important;
    letter-spacing:.8px !important;
    text-transform:uppercase !important;
}
.sa-module .school-banner-name{
    margin-top:5px !important;
    color:var(--sa-heading) !important;
    font-size:18px !important;
    font-weight:700 !important;
}
.sa-module .school-banner-code{
    margin-top:4px !important;
    color:#7b8d9f !important;
    font-size:12px !important;
}
.sa-module .role-choice{gap:10px !important;}
.sa-module .role-option label{font-size:11.5px !important;}
.sa-module .role-option small{font-size:10.5px !important;line-height:1.45 !important;}
.sa-module .role-badge{
    display:inline-flex;
    padding:5px 9px;
    border-radius:999px;
    background:#edf6ff;
    color:#0876d1;
    font-size:10px;
    font-weight:700;
}
.sa-module .user-username{margin-top:3px;color:#91a0af;font-size:10.5px;}
.sa-module .status-badge.success,
.sa-module .status-badge.active{background:#e8f8ef;color:#16804e;}
.sa-module .status-badge.inactive{background:#fff0f0;color:#c23838;}

/* Keep the common pale navy throughout the master shell */
.sa-sidebar,.sa-topbar{background:#143754 !important;}
.sa-nav-link{font-size:13px !important;}

@media(max-width:800px){
    .sa-module > .content,
    .sa-module > .sa-content,
    .sa-module > .payments-page,
    .sa-module > .school-profile-page{max-width:none;}
    .sa-module .history-header{align-items:flex-start;flex-direction:column;}
}
</style>

<style id="srms-master-refinement-v5">
/* =========================================================
   SRMS MASTER REFINEMENT V5
   Visual-only cleanup for Parent Registration, Payments,
   School Profile and Users. Logic and database flow unchanged.
   ========================================================= */

/* One visual rhythm for every module */
.sa-module > .content,
.sa-module > .sa-content,
.sa-module > .payments-page,
.sa-module > .school-profile-page{
    max-width:1220px !important;
    padding-left:6px !important;
    padding-right:6px !important;
}

.sa-module .page-heading,
.sa-module .heading,
.sa-module .page-header{
    margin-bottom:26px !important;
}

/* ---------------- Parent Registration ---------------- */
.sa-module .form-group label{
    display:block;
    margin-bottom:7px;
    color:#53687d !important;
    font-size:11.5px !important;
    font-weight:700 !important;
}
.sa-module .form-group select{
    min-height:46px !important;
    padding:0 14px !important;
    border:1px solid #d7e2eb !important;
    border-radius:10px !important;
    font-size:13px !important;
}
.sa-module .btn{
    min-height:45px !important;
    padding:0 20px !important;
    border-radius:9px !important;
}
.sa-module .generate-panel,
.sa-module .recent-panel{
    background:#fff !important;
    border:1px solid var(--sa-border) !important;
    border-radius:16px !important;
    box-shadow:0 5px 18px rgba(24,55,82,.035) !important;
}
.sa-module .card-header{
    padding:20px 22px 17px !important;
    border-bottom:1px solid #e8eef4 !important;
}
.sa-module .card-header h3{
    margin:0 !important;
    color:var(--sa-heading) !important;
    font-size:18px !important;
    line-height:1.3 !important;
}
.sa-module .card-header p{
    margin:6px 0 0 !important;
    color:var(--sa-muted) !important;
    font-size:12px !important;
    line-height:1.5 !important;
}
.sa-module .generate-panel > form,
.sa-module .generate-panel > .form-body{
    padding:22px !important;
}
.sa-module .recent-panel .table-wrap{overflow-x:auto;}
.sa-module .recent-panel table{min-width:650px;}
.sa-module .recent-panel td{font-size:12px !important;}
.sa-module .recent-panel .code{font-size:16px !important;letter-spacing:1.5px !important;}

/* ---------------- Payments ---------------- */
.sa-module .payments-page .summary-grid{
    grid-template-columns:repeat(4,minmax(0,1fr)) !important;
    gap:18px !important;
    margin-top:0 !important;
    margin-bottom:22px !important;
}
.sa-module .payments-page .summary-card{
    min-height:118px !important;
    padding:20px 22px !important;
}
.sa-module .payments-page .summary-value{
    font-size:24px !important;
    margin-top:8px !important;
}
.sa-module .payments-page .history-card{
    margin-top:0 !important;
    border-radius:16px !important;
}
.sa-module .payments-page .history-header{
    padding:21px 22px !important;
}
.sa-module .payments-page .history-header h3{
    font-size:18px !important;
}
.sa-module .payments-page .history-header p{
    font-size:12px !important;
}
.sa-module .payments-page th{
    padding:12px 15px !important;
}
.sa-module .payments-page td{
    padding:14px 15px !important;
    font-size:12px !important;
}
.sa-module .payments-page .notice{
    margin-top:16px !important;
    font-size:11px !important;
    line-height:1.55 !important;
}

/* ---------------- School Profile ---------------- */
.sa-module > .school-profile-page{
    padding-top:0 !important;
}
.sa-module .school-profile-page .profile-card{
    margin:0 0 18px !important;
    padding:0 !important;
    overflow:hidden !important;
    border-radius:16px !important;
}
.sa-module .school-profile-page .profile-card-header{
    display:flex !important;
    justify-content:space-between !important;
    align-items:flex-start !important;
    gap:25px !important;
    padding:24px 25px 20px !important;
}
.sa-module .school-profile-page .profile-card-header .section-label,
.sa-module .school-profile-page .profile-section-title .section-label{
    display:block !important;
    color:#8797a8 !important;
    font-size:10px !important;
    line-height:1.3 !important;
    font-weight:700 !important;
    letter-spacing:.8px !important;
    text-transform:uppercase !important;
}
.sa-module .school-profile-page .profile-card-header h2{
    margin:8px 0 5px !important;
    color:var(--sa-heading) !important;
    font-size:25px !important;
    line-height:1.25 !important;
    font-weight:700 !important;
}
.sa-module .school-profile-page .profile-card-header p{
    margin:0 !important;
    color:var(--sa-muted) !important;
    font-size:12px !important;
    line-height:1.5 !important;
}
.sa-module .school-profile-page .school-code-badge{
    flex:0 0 auto !important;
    padding:8px 12px !important;
    border-radius:999px !important;
    background:#edf6ff !important;
    color:var(--sa-blue) !important;
    font-size:11px !important;
    font-weight:700 !important;
}
.sa-module .school-profile-page .profile-grid{
    margin-top:0 !important;
    padding:0 25px 25px !important;
    gap:14px !important;
}
.sa-module .school-profile-page .profile-item{
    padding:17px 18px !important;
    border:1px solid #e4ebf2 !important;
    border-radius:11px !important;
    background:#fbfcfe !important;
}
.sa-module .school-profile-page .profile-label{
    display:block !important;
    margin-bottom:7px !important;
    color:#8b99a9 !important;
    font-size:10px !important;
    line-height:1.3 !important;
    font-weight:700 !important;
    letter-spacing:.6px !important;
    text-transform:uppercase !important;
}
.sa-module .school-profile-page .profile-item strong{
    color:var(--sa-heading) !important;
    font-size:14px !important;
    line-height:1.35 !important;
    font-weight:600 !important;
}
.sa-module .school-profile-page .profile-section-title{
    padding:22px 25px 0 !important;
    margin:0 0 16px !important;
}
.sa-module .school-profile-page .profile-section-title h2{
    margin:7px 0 5px !important;
    color:var(--sa-heading) !important;
    font-size:19px !important;
    line-height:1.3 !important;
}
.sa-module .school-profile-page .profile-section-title p{
    margin:0 !important;
    color:var(--sa-muted) !important;
    font-size:12px !important;
    line-height:1.5 !important;
}
.sa-module .school-profile-page .account-status-box{
    display:flex !important;
    align-items:flex-start !important;
    gap:12px !important;
    margin:0 25px 24px !important;
    padding:15px 16px !important;
    border:1px solid #e1ebf2 !important;
    border-radius:11px !important;
    background:#f8fbfe !important;
}
.sa-module .school-profile-page .account-status-box .status-dot{
    flex:0 0 8px !important;
    margin-top:5px !important;
    width:8px !important;
    height:8px !important;
    border-radius:50% !important;
    background:#16804e !important;
}
.sa-module .school-profile-page .account-status-box strong{
    display:block !important;
    color:var(--sa-heading) !important;
    font-size:13px !important;
}
.sa-module .school-profile-page .account-status-box p{
    margin:5px 0 0 !important;
    color:#7b8d9f !important;
    font-size:11px !important;
    line-height:1.5 !important;
}
.sa-module .school-profile-page .profile-note .profile-section-title{
    padding-bottom:22px !important;
}

/* ---------------- Users ---------------- */
.sa-module .school-banner{
    min-height:88px !important;
    display:flex !important;
    flex-direction:column !important;
    justify-content:center !important;
    margin-bottom:20px !important;
    padding:17px 20px !important;
}
.sa-module .school-banner-name{
    font-size:19px !important;
}
.sa-module .users-page .grid,
.sa-module .grid:has(.role-choice){
    gap:20px !important;
}
.sa-module .grid:has(.role-choice) .panel{
    overflow:hidden !important;
}
.sa-module .grid:has(.role-choice) .panel-header{
    padding:20px 22px 17px !important;
}
.sa-module .grid:has(.role-choice) .panel-body{
    padding:22px !important;
}
.sa-module .role-choice{
    margin-top:2px !important;
}
.sa-module .role-option label{
    display:flex !important;
    flex-direction:column !important;
    gap:5px !important;
    min-height:72px !important;
    padding:13px !important;
    border:1px solid #e1e9f0 !important;
    border-radius:10px !important;
    background:#fbfcfe !important;
    color:var(--sa-heading) !important;
    cursor:pointer !important;
}
.sa-module .role-option label strong{
    font-size:12px !important;
}
.sa-module .role-option label span{
    color:#8797a8 !important;
    font-size:10.5px !important;
    line-height:1.45 !important;
}
.sa-module .role-option input:checked + label{
    border-color:#9bc9eb !important;
    background:#f1f8fe !important;
    box-shadow:0 0 0 2px rgba(8,118,209,.07) !important;
}
.sa-module .grid:has(.role-choice) .summary-strip{
    display:flex !important;
    gap:10px !important;
    padding:15px 20px !important;
    border-bottom:1px solid #edf1f5 !important;
}
.sa-module .grid:has(.role-choice) .summary-box{
    flex:0 0 auto !important;
    min-width:135px !important;
    padding:10px 12px !important;
    border:1px solid #e4ebf2 !important;
    border-radius:9px !important;
    background:#fbfcfe !important;
}
.sa-module .grid:has(.role-choice) .summary-box span{
    display:block !important;
    color:#8797a8 !important;
    font-size:9px !important;
    font-weight:700 !important;
    text-transform:uppercase !important;
}
.sa-module .grid:has(.role-choice) .summary-box strong{
    display:block !important;
    margin-top:4px !important;
    color:var(--sa-heading) !important;
    font-size:18px !important;
}
.sa-module .grid:has(.role-choice) table th{
    font-size:9px !important;
}
.sa-module .grid:has(.role-choice) table td{
    font-size:12px !important;
    padding:13px 15px !important;
}
.sa-module .grid:has(.role-choice) .security-note{
    margin-top:16px !important;
    font-size:10.5px !important;
}

@media(max-width:1100px){
    .sa-module .payments-page .summary-grid{grid-template-columns:repeat(2,minmax(0,1fr)) !important;}
}
@media(max-width:700px){
    .sa-module .payments-page .summary-grid{grid-template-columns:1fr !important;}
    .sa-module .school-profile-page .profile-grid{grid-template-columns:1fr !important;}
    .sa-module .school-profile-page .profile-card-header{flex-direction:column !important;}
}
</style>

</body>
</html>
