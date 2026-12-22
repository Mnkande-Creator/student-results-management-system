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

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

/*
|--------------------------------------------------------------------------
| School
|--------------------------------------------------------------------------
*/
$schoolStmt = $pdo->prepare("
    SELECT
        school_id,
        school_code,
        school_name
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

/*
|--------------------------------------------------------------------------
| Current subscription
|--------------------------------------------------------------------------
*/
$subscriptionStmt = $pdo->prepare("
    SELECT
        s.subscription_id,
        s.plan_id,
        s.start_date,
        s.end_date,
        s.status,
        p.plan_name,
        p.duration_months,
        p.price,
        p.description
    FROM subscriptions s
    INNER JOIN subscription_plans p
        ON p.plan_id = s.plan_id
    WHERE s.school_id = ?
    ORDER BY
        CASE
            WHEN s.status = 'ACTIVE' THEN 0
            WHEN s.status = 'PENDING' THEN 1
            ELSE 2
        END,
        s.end_date DESC,
        s.subscription_id DESC
    LIMIT 1
");
$subscriptionStmt->execute([$school_id]);
$currentSubscription = $subscriptionStmt->fetch(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Active subscription plans
|--------------------------------------------------------------------------
*/
$plansStmt = $pdo->query("
    SELECT
        plan_id,
        plan_name,
        duration_months,
        price,
        description
    FROM subscription_plans
    WHERE status = 'ACTIVE'
    ORDER BY price ASC, duration_months ASC, plan_id ASC
");
$plans = $plansStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Current status / remaining days
|--------------------------------------------------------------------------
*/
$today = new DateTimeImmutable("today");
$daysRemaining = null;
$currentStatus = $currentSubscription["status"] ?? "NONE";

if ($currentSubscription && !empty($currentSubscription["end_date"])) {
    $endDate = new DateTimeImmutable($currentSubscription["end_date"]);

    if ($endDate >= $today) {
        $daysRemaining = (int)$today->diff($endDate)->days;
    } else {
        $daysRemaining = 0;
    }
}

/*
|--------------------------------------------------------------------------
| Default selected plan
|--------------------------------------------------------------------------
*/
$selectedPlanId = isset($_GET["plan_id"])
    ? (int)$_GET["plan_id"]
    : (int)($currentSubscription["plan_id"] ?? 0);

$selectedPlan = null;

foreach ($plans as $plan) {
    if ((int)$plan["plan_id"] === $selectedPlanId) {
        $selectedPlan = $plan;
        break;
    }
}

/*
|--------------------------------------------------------------------------
| Proposed renewal period
|--------------------------------------------------------------------------
*/
if (
    $currentSubscription &&
    $currentSubscription["status"] === "ACTIVE" &&
    $currentSubscription["end_date"] >= $today->format("Y-m-d")
) {
    $proposedStart = (new DateTimeImmutable($currentSubscription["end_date"]))
        ->modify("+1 day");
} else {
    $proposedStart = $today;
}

if ($selectedPlan) {
    $durationMonths = max(1, (int)$selectedPlan["duration_months"]);

    $proposedEnd = $proposedStart
        ->modify("+" . $durationMonths . " months")
        ->modify("-1 day");
} else {
    $proposedEnd = $proposedStart;
}

$hasPlans = count($plans) > 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Renew Subscription | SRMS</title>

<link rel="stylesheet" href="../assets/css/style.css">

<style>
:root{
    --blue:#0876d1;
    --blue-dark:#0667b7;
    --pale:#eef6fd;
    --bg:#f5f8fc;
    --heading:#20364d;
    --text:#68788a;
    --border:#dfe7ef;
    --green:#1d9a5a;
    --green-bg:#eef9f3;
    --orange:#b97800;
    --orange-bg:#fff8e9;
    --red:#c94343;
    --red-bg:#fff3f3;
}

*{
    box-sizing:border-box;
}

body{
    margin:0;
    font-family:"Poppins","Segoe UI",Arial,sans-serif;
    background:var(--bg);
    color:var(--text);
}

a{
    text-decoration:none;
}

.page{
    min-height:100vh;
    display:flex;
}

.sidebar{
    width:294px;
    min-height:100vh;
    background:#fff;
    border-right:1px solid #e0e7ee;
    position:fixed;
    left:0;
    top:0;
    bottom:0;
    z-index:20;
}

.brand{
    height:144px;
    display:flex;
    align-items:center;
    gap:16px;
    padding:20px 30px;
    border-bottom:1px solid #e4ebf1;
}

.brand img{
    width:72px;
    height:72px;
    object-fit:contain;
}

.brand-title{
    margin:0;
    color:#172d43;
    font-size:25px;
    line-height:1.05;
}

.brand-subtitle{
    margin-top:8px;
    color:#8190a1;
    font-size:14px;
    line-height:1.35;
}

.menu-label{
    padding:42px 38px 16px;
    color:#9aa7b6;
    font-size:13px;
    font-weight:700;
    letter-spacing:1.1px;
}

.nav{
    padding:0 17px;
}

.nav a{
    display:flex;
    align-items:center;
    gap:16px;
    min-height:58px;
    padding:0 20px;
    margin-bottom:7px;
    border-radius:12px;
    color:#526274;
    font-size:16px;
    font-weight:500;
}

.nav a:hover{
    background:#f0f7fd;
    color:var(--blue);
}

.nav a.active{
    background:var(--blue);
    color:#fff;
    box-shadow:0 7px 18px rgba(8,118,209,.18);
}

.nav-icon{
    width:25px;
    text-align:center;
    font-size:18px;
}

.nav .logout{
    margin-top:26px;
    color:#e34b4b;
}

.nav .logout:hover{
    background:#fff2f2;
    color:#d73c3c;
}

.main{
    width:calc(100% - 294px);
    margin-left:294px;
    min-height:100vh;
}

.topbar{
    height:101px;
    background:var(--pale);
    border-bottom:3px solid var(--blue);
    display:flex;
    align-items:center;
    justify-content:space-between;
    padding:0 38px 0 51px;
}

.topbar-title h1{
    margin:0;
    color:#203b55;
    font-size:30px;
    line-height:1.15;
}

.topbar-title p{
    margin:7px 0 0;
    color:#8797aa;
    font-size:16px;
}

.topbar-user{
    display:flex;
    align-items:center;
    gap:15px;
    text-align:right;
}

.user-details strong{
    display:block;
    color:#40536a;
    font-size:16px;
}

.user-details span{
    display:block;
    margin-top:4px;
    color:#91a0b0;
    font-size:14px;
}

.topbar-user img{
    width:58px;
    height:58px;
    object-fit:contain;
}

.content{
    padding:42px 51px 55px;
}

.heading{
    margin-bottom:25px;
}

.heading h2{
    margin:0;
    color:var(--heading);
    font-size:28px;
}

.heading p{
    margin:8px 0 0;
    color:#8291a2;
    font-size:15px;
}

.grid{
    display:grid;
    grid-template-columns:minmax(0,1.35fr) minmax(320px,.65fr);
    gap:24px;
    align-items:start;
}

.panel{
    background:#fff;
    border:1px solid var(--border);
    border-radius:18px;
    box-shadow:0 10px 28px rgba(32,54,77,.05);
}

.panel-inner{
    padding:30px;
}

.panel-header h3{
    margin:0;
    color:var(--heading);
    font-size:21px;
}

.panel-header p{
    margin:7px 0 0;
    color:#8997a7;
    font-size:14px;
    line-height:1.6;
}

.school-box{
    margin-top:21px;
    padding:16px 18px;
    background:#f3f9fe;
    border:1px solid #dceaf6;
    border-radius:12px;
}

.school-label{
    color:#8a99a9;
    font-size:11px;
    text-transform:uppercase;
    letter-spacing:.8px;
    font-weight:700;
}

.school-name{
    margin-top:5px;
    color:#24415d;
    font-size:16px;
    font-weight:700;
}

.school-code{
    margin-top:3px;
    color:#8292a3;
    font-size:13px;
}

.current{
    margin-top:22px;
    padding:19px;
    border:1px solid #e0e8ef;
    border-radius:13px;
    background:#fbfdff;
}

.current-top{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:15px;
}

.current-title{
    color:#334c65;
    font-size:16px;
    font-weight:700;
}

.badge{
    display:inline-flex;
    align-items:center;
    min-height:29px;
    padding:0 12px;
    border-radius:999px;
    font-size:11px;
    font-weight:700;
}

.badge-active{
    background:var(--green-bg);
    color:var(--green);
}

.badge-pending{
    background:#fff8e8;
    color:#a26a00;
}

.badge-expired,
.badge-suspended,
.badge-cancelled{
    background:var(--red-bg);
    color:var(--red);
}

.current-details{
    display:grid;
    grid-template-columns:repeat(3,1fr);
    gap:15px;
    margin-top:17px;
}

.detail-label{
    color:#93a0ae;
    font-size:11px;
    text-transform:uppercase;
    letter-spacing:.5px;
}

.detail-value{
    margin-top:5px;
    color:#40566d;
    font-size:13px;
    font-weight:700;
}

.section-title{
    margin:27px 0 14px;
    color:#40566d;
    font-size:15px;
    font-weight:700;
}

.plans{
    display:grid;
    grid-template-columns:1fr;
    gap:13px;
}

.plan{
    position:relative;
}

.plan input{
    position:absolute;
    opacity:0;
    pointer-events:none;
}

.plan-card{
    display:block;
    padding:18px 19px;
    border:1px solid #dbe4ed;
    border-radius:13px;
    cursor:pointer;
    transition:.18s ease;
}

.plan-card:hover{
    border-color:#9dc9eb;
    background:#fbfdff;
}

.plan input:checked + .plan-card{
    border-color:var(--blue);
    background:#f3f9ff;
    box-shadow:0 0 0 2px rgba(8,118,209,.08);
}

.plan-row{
    display:flex;
    align-items:flex-start;
    justify-content:space-between;
    gap:20px;
}

.plan-name{
    color:#29445d;
    font-size:16px;
    font-weight:700;
}

.plan-description{
    margin-top:5px;
    color:#8997a7;
    font-size:12px;
    line-height:1.5;
}

.plan-duration{
    margin-top:8px;
    color:#65778a;
    font-size:12px;
}

.plan-price{
    white-space:nowrap;
    color:var(--blue);
    font-size:18px;
    font-weight:800;
}

.actions{
    display:flex;
    justify-content:flex-end;
    gap:10px;
    margin-top:25px;
}

.btn{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    min-height:45px;
    padding:0 21px;
    border-radius:9px;
    border:1px solid transparent;
    font-size:14px;
    font-weight:600;
    cursor:pointer;
}

.btn-primary{
    background:var(--blue);
    color:#fff;
}

.btn-primary:hover{
    background:var(--blue-dark);
}

.btn-secondary{
    background:#fff;
    color:#56687b;
    border-color:#d5dee8;
}

.btn-secondary:hover{
    background:#f6f9fc;
}

.btn:disabled{
    opacity:.5;
    cursor:not-allowed;
}

.summary{
    background:#fff;
    border:1px solid var(--border);
    border-radius:18px;
    box-shadow:0 10px 28px rgba(32,54,77,.05);
    padding:28px;
    position:sticky;
    top:25px;
}

.summary h3{
    margin:0;
    color:var(--heading);
    font-size:20px;
}

.summary-subtitle{
    margin:7px 0 21px;
    color:#8b99a8;
    font-size:13px;
    line-height:1.55;
}

.summary-row{
    display:flex;
    justify-content:space-between;
    gap:18px;
    padding:14px 0;
    border-bottom:1px solid #edf1f5;
}

.summary-label{
    color:#8b99a8;
    font-size:12px;
}

.summary-value{
    color:#2b435b;
    font-size:14px;
    font-weight:700;
    text-align:right;
}

.summary-price{
    color:var(--blue);
    font-size:21px;
}

.period{
    margin-top:19px;
    padding:16px;
    border-radius:11px;
    background:#f7fafc;
    border:1px solid #e1e9f0;
}

.period-label{
    color:#8b99a8;
    font-size:11px;
    text-transform:uppercase;
    letter-spacing:.6px;
}

.period-value{
    margin-top:6px;
    color:#30485f;
    font-size:13px;
    font-weight:700;
    line-height:1.6;
}

.note{
    margin-top:19px;
    padding:15px 16px;
    background:#eef8f2;
    border:1px solid #d5eddf;
    border-radius:11px;
    color:#557265;
    font-size:12px;
    line-height:1.6;
}

.note strong{
    color:#28734b;
}

.empty{
    padding:22px;
    background:#fff8f8;
    border:1px solid #f0d9d9;
    border-radius:12px;
    color:#9a5a5a;
    font-size:13px;
    line-height:1.6;
}

@media(max-width:1050px){
    .grid{
        grid-template-columns:1fr;
    }

    .summary{
        position:static;
    }
}

@media(max-width:800px){
    .sidebar{
        width:235px;
    }

    .main{
        width:calc(100% - 235px);
        margin-left:235px;
    }

    .topbar{
        padding:0 22px;
    }

    .content{
        padding:30px 22px;
    }

    .brand{
        padding:18px;
    }

    .brand img{
        width:58px;
        height:58px;
    }

    .brand-title{
        font-size:21px;
    }

    .current-details{
        grid-template-columns:1fr;
    }
}

@media(max-width:650px){
    .page{
        display:block;
    }

    .sidebar{
        position:relative;
        width:100%;
        min-height:auto;
    }

    .main{
        width:100%;
        margin-left:0;
    }

    .brand{
        height:auto;
    }

    .menu-label{
        padding-top:25px;
    }

    .topbar{
        height:auto;
        min-height:92px;
        padding:17px 20px;
    }

    .topbar-title h1{
        font-size:23px;
    }

    .topbar-user{
        display:none;
    }

    .actions{
        justify-content:flex-start;
        flex-wrap:wrap;
    }
}

/* SRMS unified administration visual style */
.sidebar{background:#102337 !important;color:#fff !important;border-right:none !important;}
.sidebar .brand,.sidebar .sidebar-brand{background:#102337 !important;border-color:rgba(255,255,255,.08) !important;}
.sidebar .brand-title,.sidebar .sidebar-brand-text strong{color:#fff !important;}
.sidebar .brand-subtitle,.sidebar .sidebar-brand-text span{color:#9eb0c2 !important;}
.sidebar .menu-label,.sidebar .nav-label{color:#71869a !important;}
.sidebar .nav a,.sidebar .nav-link{color:#c5d1dc !important;}
.sidebar .nav a:hover,.sidebar .nav-link:hover{background:rgba(8,118,209,.25) !important;color:#fff !important;}
.sidebar .nav a.active,.sidebar .nav-link.active{background:rgba(8,118,209,.55) !important;color:#fff !important;box-shadow:none !important;}
.sidebar .logout,.sidebar .logout-link{border-color:rgba(255,255,255,.08) !important;color:#c5d1dc !important;}
.sidebar .logout:hover,.sidebar .logout-link:hover{background:rgba(8,118,209,.18) !important;color:#fff !important;}
.topbar{background:#eef6fd !important;border-bottom:3px solid #0876d1 !important;position:sticky;top:0;z-index:90;}
.topbar-title{position:absolute !important;left:50% !important;transform:translateX(-50%) !important;text-align:center !important;width:max-content !important;}
.topbar-title h1{color:#203b55 !important;margin:0 !important;}
.topbar-title p{display:none !important;}
.topbar-right{display:flex !important;align-items:center !important;}
.topbar-logo{display:none !important;}

/* Final SRMS unified header */
.topbar{background:#102337 !important;border-bottom:3px solid #0876d1 !important;position:sticky !important;top:0 !important;z-index:90 !important;justify-content:center !important;}
.topbar-title{position:absolute !important;left:50% !important;transform:translateX(-50%) !important;text-align:center !important;width:max-content !important;max-width:65% !important;}
.topbar-title h1{color:#fff !important;}
.topbar-title p{display:none !important;}
.topbar-user{position:absolute !important;right:34px !important;display:flex !important;align-items:center !important;text-align:right !important;}
.user-details strong{color:#fff !important;}
.user-details span{color:#9eb0c2 !important;}
.topbar-user img{display:none !important;}
.sidebar{background:#102337 !important;border-right:none !important;}
.brand{background:#102337 !important;border-color:rgba(255,255,255,.08) !important;}
.brand-title{color:#fff !important;}
.brand-subtitle{color:#9eb0c2 !important;}
.menu-label{color:#71869a !important;}
.nav a{color:#c5d1dc !important;}
.nav a:hover{background:rgba(8,118,209,.20) !important;color:#fff !important;}
.nav a.active{background:#155d96 !important;color:#fff !important;box-shadow:none !important;}
.nav .logout{color:#c5d1dc !important;}
.nav .logout:hover{background:rgba(8,118,209,.18) !important;color:#fff !important;}

/* ============================================================
   SRMS MASTER DASHBOARD VISUAL STANDARD
   Keep standalone workflow pages visually identical to dashboard.php
============================================================ */
.sidebar{
    width:250px !important;
    background:#143754 !important;
    border-right:none !important;
}
.brand{
    height:80px !important;
    padding:14px 20px !important;
    border-bottom:1px solid rgba(255,255,255,.08) !important;
}
.brand img{
    width:54px !important;
    height:54px !important;
}
.brand-title{
    color:#fff !important;
    font-size:24px !important;
}
.brand-subtitle{
    color:#9eb0c2 !important;
    margin-top:5px !important;
}
.menu-label{
    padding:42px 20px 14px !important;
    color:#7890a5 !important;
}
.nav{
    padding:0 12px !important;
}
.nav a{
    min-height:56px !important;
    padding:0 16px !important;
    margin-bottom:5px !important;
    border-radius:10px !important;
    color:#c8d4df !important;
    font-size:16px !important;
}
.nav a:hover{
    background:rgba(8,118,209,.18) !important;
    color:#fff !important;
}
.nav a.active{
    background:#1976b9 !important;
    color:#fff !important;
    box-shadow:none !important;
}
.nav-icon{
    color:inherit !important;
}
.nav .logout{
    color:#c8d4df !important;
    margin-top:24px !important;
}
.nav .logout:hover{
    background:rgba(8,118,209,.18) !important;
    color:#fff !important;
}
.main{
    width:calc(100% - 250px) !important;
    margin-left:250px !important;
}
.topbar{
    height:80px !important;
    min-height:80px !important;
    background:#143754 !important;
    border-bottom:3px solid #0876d1 !important;
    padding:0 20px !important;
    position:relative !important;
}
.topbar-title{
    position:absolute !important;
    left:50% !important;
    transform:translateX(-50%) !important;
    text-align:center !important;
    width:max-content !important;
    max-width:70% !important;
}
.topbar-title h1{
    color:#fff !important;
    font-size:30px !important;
    margin:0 !important;
}
.topbar-title p{
    display:none !important;
}
.topbar-user{
    margin-left:auto !important;
}
.user-details strong{
    color:#fff !important;
}
.user-details span{
    color:#9eb0c2 !important;
}
.topbar-user img{
    display:none !important;
}
@media(max-width:800px){
    .sidebar{
        width:250px !important;
    }
    .main{
        width:calc(100% - 250px) !important;
        margin-left:250px !important;
    }
}
@media(max-width:650px){
    .sidebar{
        width:100% !important;
        background:#143754 !important;
    }
    .main{
        width:100% !important;
        margin-left:0 !important;
    }
    .topbar{
        min-height:80px !important;
        height:auto !important;
    }
}

</style>
</head>

<body>

<div class="page">

    <aside class="sidebar">

        <div class="brand">
            <img src="../assets/images/srms-logo.png" alt="SRMS Logo">

            <div>
                <h1 class="brand-title">SRMS</h1>
                <div class="brand-subtitle">School Administration</div>
            </div>
        </div>

        <div class="menu-label">MAIN MENU</div>

        <nav class="nav">

            <a href="dashboard.php?page=dashboard">
                <span class="nav-icon">⌂</span>
                <span>Dashboard</span>
            </a>

            <a href="dashboard.php?page=students">
                <span class="nav-icon">♟</span>
                <span>Students</span>
            </a>

            <a href="dashboard.php?page=parent_registration">
                <span class="nav-icon">♟</span>
                <span>Parent Registration</span>
            </a>

            <a href="dashboard.php?page=subscription" class="active">
                <span class="nav-icon">▣</span>
                <span>Subscription</span>
            </a>

            <a href="dashboard.php?page=payments">
                <span class="nav-icon">◉</span>
                <span>Payments</span>
            </a>

            <a href="dashboard.php?page=school_profile">
                <span class="nav-icon">▤</span>
                <span>School Profile</span>
            </a>

            <a href="dashboard.php?page=users">
                <span class="nav-icon">♟</span>
                <span>Users</span>
            </a>

            <a href="../auth/logout.php" class="logout">
                <span class="nav-icon">⇥</span>
                <span>Logout</span>
            </a>

        </nav>

    </aside>

    <main class="main">

        <header class="topbar">

            <div class="topbar-title">
                <h1>Student Results Management System</h1>
                
            </div>

            <div class="topbar-user">

                <div class="user-details">
                    <strong>
                        <?php
                        echo e(
                            trim(
                                ($_SESSION["first_name"] ?? "") . " " .
                                ($_SESSION["middle_name"] ?? "") . " " .
                                ($_SESSION["last_name"] ?? "")
                            )
                        );
                        ?>
                    </strong>

                    <span>
                        <?php echo e($_SESSION["role_name"] ?? "School Administrator"); ?>
                    </span>
                </div>

                <img src="../assets/images/srms-logo.png" alt="SRMS Logo">

            </div>

        </header>

        <section class="content">

            <div class="heading">
                <h2>Renew Subscription</h2>
                <p>Choose a subscription plan for your school and continue to payment.</p>
            </div>

            <div class="grid">

                <section class="panel">

                    <div class="panel-inner">

                        <div class="panel-header">
                            <h3>Subscription Plans</h3>
                            <p>
                                Select the plan your school wants to purchase.
                                Your existing active subscription will not be changed until payment is confirmed.
                            </p>
                        </div>

                        <div class="school-box">

                            <div class="school-label">School Account</div>

                            <div class="school-name">
                                <?php echo e($school["school_name"]); ?>
                            </div>

                            <div class="school-code">
                                <?php echo e($school["school_code"]); ?>
                            </div>

                        </div>

                        <?php if ($currentSubscription): ?>

                            <div class="current">

                                <div class="current-top">

                                    <div class="current-title">
                                        Current Subscription
                                    </div>

                                    <?php
                                    $badgeClass = match ($currentStatus) {
                                        "ACTIVE" => "badge-active",
                                        "PENDING" => "badge-pending",
                                        default => "badge-expired"
                                    };
                                    ?>

                                    <span class="badge <?php echo e($badgeClass); ?>">
                                        <?php echo e($currentStatus); ?>
                                    </span>

                                </div>

                                <div class="current-details">

                                    <div>
                                        <div class="detail-label">Plan</div>
                                        <div class="detail-value">
                                            <?php echo e($currentSubscription["plan_name"]); ?>
                                        </div>
                                    </div>

                                    <div>
                                        <div class="detail-label">Valid Until</div>
                                        <div class="detail-value">
                                            <?php
                                            echo e(
                                                (new DateTimeImmutable($currentSubscription["end_date"]))
                                                    ->format("d M Y")
                                            );
                                            ?>
                                        </div>
                                    </div>

                                    <div>
                                        <div class="detail-label">Days Remaining</div>
                                        <div class="detail-value">
                                            <?php
                                            if ($daysRemaining !== null) {
                                                echo $daysRemaining . " day" . ($daysRemaining === 1 ? "" : "s");
                                            } else {
                                                echo "—";
                                            }
                                            ?>
                                        </div>
                                    </div>

                                </div>

                            </div>

                        <?php endif; ?>

                        <div class="section-title">
                            Available Plans
                        </div>

                        <?php if (!$hasPlans): ?>

                            <div class="empty">
                                There are currently no active subscription plans available.
                                Please contact the system administrator.
                            </div>

                        <?php else: ?>

                            <form method="get" action="renew_subscription.php">

                                <div class="plans">

                                    <?php foreach ($plans as $plan): ?>

                                        <div class="plan">

                                            <input
                                                type="radio"
                                                id="plan_<?php echo (int)$plan["plan_id"]; ?>"
                                                name="plan_id"
                                                value="<?php echo (int)$plan["plan_id"]; ?>"
                                                <?php echo ((int)$plan["plan_id"] === $selectedPlanId) ? "checked" : ""; ?>
                                                onchange="this.form.submit()"
                                            >

                                            <label
                                                class="plan-card"
                                                for="plan_<?php echo (int)$plan["plan_id"]; ?>"
                                            >

                                                <div class="plan-row">

                                                    <div>
                                                        <div class="plan-name">
                                                            <?php echo e($plan["plan_name"]); ?>
                                                        </div>

                                                        <?php if (!empty($plan["description"])): ?>
                                                            <div class="plan-description">
                                                                <?php echo e($plan["description"]); ?>
                                                            </div>
                                                        <?php endif; ?>

                                                        <div class="plan-duration">
                                                            <?php echo (int)$plan["duration_months"]; ?>
                                                            <?php echo ((int)$plan["duration_months"] === 1) ? "month" : "months"; ?>
                                                        </div>
                                                    </div>

                                                    <div class="plan-price">
                                                        TZS <?php echo number_format((float)$plan["price"], 2); ?>
                                                    </div>

                                                </div>

                                            </label>

                                        </div>

                                    <?php endforeach; ?>

                                </div>

                            </form>

                            <div class="actions">

                                <a href="dashboard.php?page=subscription" class="btn btn-secondary">
                                    Back
                                </a>

                                <?php if ($selectedPlan): ?>

                                    <a
                                        href="payment_checkout.php?plan_id=<?php echo (int)$selectedPlan["plan_id"]; ?>"
                                        class="btn btn-primary"
                                    >
                                        Continue to Payment
                                    </a>

                                <?php else: ?>

                                    <button type="button" class="btn btn-primary" disabled>
                                        Select a Plan
                                    </button>

                                <?php endif; ?>

                            </div>

                        <?php endif; ?>

                    </div>

                </section>

                <aside class="summary">

                    <h3>Selected Plan</h3>

                    <div class="summary-subtitle">
                        Review the plan and proposed renewal period before continuing.
                    </div>

                    <?php if ($selectedPlan): ?>

                        <div class="summary-row">
                            <div class="summary-label">Plan</div>
                            <div class="summary-value">
                                <?php echo e($selectedPlan["plan_name"]); ?>
                            </div>
                        </div>

                        <div class="summary-row">
                            <div class="summary-label">Duration</div>
                            <div class="summary-value">
                                <?php echo (int)$selectedPlan["duration_months"]; ?>
                                <?php echo ((int)$selectedPlan["duration_months"] === 1) ? "month" : "months"; ?>
                            </div>
                        </div>

                        <div class="summary-row">
                            <div class="summary-label">Price</div>
                            <div class="summary-value summary-price">
                                TZS <?php echo number_format((float)$selectedPlan["price"], 2); ?>
                            </div>
                        </div>

                        <div class="period">

                            <div class="period-label">
                                Proposed Renewal Period
                            </div>

                            <div class="period-value">
                                <?php echo e($proposedStart->format("d M Y")); ?>
                                →
                                <?php echo e($proposedEnd->format("d M Y")); ?>
                            </div>

                        </div>

                        <div class="note">
                            <strong>Important:</strong>
                            selecting a plan does not change your subscription.
                            The subscription will only be activated or extended after a successful,
                            verified payment.
                        </div>

                    <?php else: ?>

                        <div class="empty">
                            Select an available plan to see its price and renewal period.
                        </div>

                    <?php endif; ?>

                </aside>

            </div>

        </section>

    </main>

</div>

</body>
</html>
