<?php
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../includes/auth.php";

if (!is_logged_in() || ($_SESSION["role_code"] ?? "") !== "PARENT") {
    http_response_code(403); die("Access denied.");
}

$parent_user_id = (int)$_SESSION["user_id"];
$first_name = $_SESSION["first_name"] ?? "";
$full_name = trim((($_SESSION["first_name"] ?? "") . " " . ($_SESSION["middle_name"] ?? "") . " " . ($_SESSION["last_name"] ?? "")));
$role_name = $_SESSION["role_name"] ?? "Parent";

function e(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

$studentsStmt = $pdo->prepare("
    SELECT
        st.student_id,
        st.admission_number,
        CONCAT(st.first_name, ' ', COALESCE(CONCAT(st.middle_name, ' '), ''), st.last_name) AS student_name,
        c.class_name,
        c.level_number,
        c.stream,
        sch.school_name,
        ay.year AS academic_year
    FROM parent_students ps
    JOIN students st ON ps.student_id = st.student_id
    LEFT JOIN student_enrollments se
        ON se.student_id = st.student_id
       AND se.academic_year_id = (
            SELECT MAX(se2.academic_year_id)
            FROM student_enrollments se2
            WHERE se2.student_id = st.student_id
       )
    LEFT JOIN classes c ON se.class_id = c.class_id
    LEFT JOIN schools sch ON c.school_id = sch.school_id
    LEFT JOIN academic_years ay ON se.academic_year_id = ay.academic_year_id
    WHERE ps.parent_user_id = ?
    ORDER BY st.first_name, st.last_name
");
$studentsStmt->execute([$parent_user_id]);
$students = $studentsStmt->fetchAll(PDO::FETCH_ASSOC);

$statsStmt = $pdo->prepare("
    SELECT
        COUNT(DISTINCT e.examination_id) AS published_examinations,
        COUNT(DISTINCT r.result_id) AS published_results,
        MAX(ay.year) AS latest_year
    FROM parent_students ps
    JOIN examination_candidates ec ON ps.student_id = ec.student_id
    JOIN examinations e ON ec.examination_id = e.examination_id AND e.status = 'PUBLISHED'
    JOIN academic_years ay ON e.academic_year_id = ay.academic_year_id
    LEFT JOIN results r ON r.examination_id = e.examination_id AND r.student_id = ps.student_id
    WHERE ps.parent_user_id = ?
");
$statsStmt->execute([$parent_user_id]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$childrenCount = count($students);
$publishedExaminations = (int)($stats['published_examinations'] ?? 0);
$publishedResults = (int)($stats['published_results'] ?? 0);
$latestYear = $stats['latest_year'] ?? '-';
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Student Results Management System</title><style>
:root{--blue:#0876d1;--blue-dark:#0667b7;--blue-soft:#edf6ff;--gold:#efa900;--gold-soft:#fff7df;--purple:#7356b5;--purple-soft:#f3effb;--green:#17824b;--green-soft:#eaf8f0;--warning:#b46b00;--warning-soft:#fff4df;--navy:#25344a;--heading:#4d5868;--text:#687385;--muted:#98a2b1;--page:#f7f9fc;--border:#e1e7ee;--line:#dbe5ee;--shadow:0 8px 25px rgba(28,61,88,.07)}
*{box-sizing:border-box;margin:0;padding:0}html{scroll-behavior:smooth}body{min-height:100vh;font-family:"Poppins","Segoe UI",Arial,Helvetica,sans-serif;background:var(--page);color:var(--text)}a{text-decoration:none;color:inherit}.app{min-height:100vh;display:flex}
.sidebar{width:294px;min-height:100vh;position:fixed;left:0;top:0;bottom:0;display:flex;flex-direction:column;background:#fff;border-right:1px solid var(--border);z-index:30}.sidebar-brand{min-height:103px;display:flex;align-items:center;gap:13px;padding:18px 25px;border-bottom:1px solid var(--border)}.sidebar-brand img{width:62px;height:62px;object-fit:contain;flex-shrink:0}.sidebar-brand-text{display:flex;flex-direction:column;gap:2px}.sidebar-brand-text strong{color:var(--blue);font-size:18px;line-height:1.1}.sidebar-brand-text span{max-width:140px;color:var(--muted);font-size:11px;line-height:1.35}.sidebar-nav{padding:28px 16px}.nav-label{padding:0 14px;margin-bottom:10px;color:#a0a8b4;font-size:11px;font-weight:700;letter-spacing:1.1px;text-transform:uppercase}.nav-link{min-height:48px;display:flex;align-items:center;gap:14px;padding:0 18px;margin-bottom:5px;border-radius:10px;color:#59677a;font-size:14px;font-weight:600;transition:background .2s ease,color .2s ease}.nav-link:hover,.nav-link.active{background:var(--blue-soft);color:var(--blue)}.nav-icon{width:18px;text-align:center;font-size:17px}.sidebar-bottom{margin-top:auto;padding:18px 14px 14px;border-top:1px solid var(--border)}.sidebar-user{padding:14px 16px;margin-bottom:12px;border:1px solid #dbe5ee;border-radius:14px;background:#f8fafc;display:flex;flex-direction:column;gap:4px}.sidebar-user strong{color:var(--navy);font-size:13px}.sidebar-user span{color:var(--muted);font-size:11px}.logout-link{min-height:44px;display:flex;align-items:center;justify-content:center;border-radius:11px;background:#fff0f0;color:#d92d20;font-size:13px;font-weight:700}.logout-link:hover{background:#ffe3e3}
.main{width:calc(100% - 294px);margin-left:294px;min-height:100vh}.topbar{height:91px;display:flex;align-items:center;justify-content:space-between;padding:0 38px;background:#eef6fd;border-bottom:2px solid var(--blue);position:sticky;top:0;z-index:20}.topbar-title{display:flex;align-items:center;gap:15px}.topbar-title h1{color:var(--navy);font-size:25px;line-height:1.25;font-weight:700}.topbar-title p{margin-top:4px;color:#8995a7;font-size:13px}.topbar-right{display:flex;align-items:center;gap:17px}.topbar-user{display:flex;flex-direction:column;align-items:flex-end;gap:3px}.topbar-user strong{color:var(--navy);font-size:14px}.topbar-user span{color:var(--muted);font-size:11px}.topbar-logo{width:48px;height:48px;object-fit:contain}.mobile-menu{display:none;border:0;background:transparent;color:var(--blue);font-size:23px;cursor:pointer}
.content{max-width:1320px;margin:0 auto;padding:34px 35px 45px}.welcome-card{display:grid;grid-template-columns:minmax(0,1.45fr) minmax(360px,.85fr);min-height:350px;overflow:hidden;border:1px solid var(--border);border-radius:19px;background:#fff;box-shadow:var(--shadow)}.welcome-content{display:flex;flex-direction:column;justify-content:center;padding:34px 38px;background:linear-gradient(110deg,#fff 0%,#fff 62%,#f3f8fc 100%)}.welcome-label{width:fit-content;margin-bottom:12px;padding:6px 11px;border-radius:20px;color:var(--blue);background:var(--blue-soft);font-size:11px;font-weight:700;letter-spacing:.4px}.welcome-content h2{color:var(--navy);font-size:30px;line-height:1.25;font-weight:700}.welcome-content h2 span{color:var(--blue)}.welcome-content p{max-width:650px;margin-top:11px;color:var(--text);font-size:14px;line-height:1.7}.parent-meta{display:flex;flex-wrap:wrap;gap:10px;margin-top:20px}.meta-item{padding:8px 12px;border:1px solid var(--border);border-radius:7px;background:#fff;color:#667286;font-size:11px;font-weight:600}.meta-item strong{color:var(--heading)}.welcome-image{position:relative;min-height:350px;overflow:hidden;background:#eaf1f7}.welcome-image::before{content:"";position:absolute;inset:0;background:linear-gradient(90deg,rgba(255,255,255,.78) 0%,rgba(255,255,255,.08) 38%,rgba(255,255,255,0) 100%);z-index:2;pointer-events:none}.welcome-slide{position:absolute;inset:0;opacity:0;transition:opacity 1s ease}.welcome-slide.active{opacity:1}.welcome-slide img{width:100%;height:100%;display:block;object-fit:cover;object-position:center}.slide-dots{position:absolute;right:18px;bottom:15px;display:flex;gap:6px;z-index:3}.slide-dot{width:7px;height:7px;border-radius:50%;background:rgba(255,255,255,.65);border:1px solid rgba(70,90,110,.18)}.slide-dot.active{background:var(--blue)}
.summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:18px;margin-top:28px}.summary-card{min-height:126px;display:flex;align-items:center;gap:15px;padding:20px;background:#fff;border:1px solid var(--border);border-radius:13px;box-shadow:0 5px 17px rgba(28,61,88,.04)}.summary-icon{width:49px;height:49px;flex-shrink:0;display:flex;align-items:center;justify-content:center;border-radius:11px;background:var(--blue-soft);color:var(--blue);font-size:20px}.summary-card:nth-child(2) .summary-icon{background:var(--gold-soft);color:var(--gold)}.summary-card:nth-child(3) .summary-icon{background:var(--purple-soft);color:var(--purple)}.summary-card:nth-child(4) .summary-icon{background:var(--green-soft);color:var(--green)}.summary-card h3{color:#929cab;font-size:9.5px;font-weight:700;letter-spacing:.65px;text-transform:uppercase}.summary-card .number{margin-top:3px;color:var(--navy);font-size:25px;line-height:1.1;font-weight:700}.summary-card p{margin-top:4px;color:var(--muted);font-size:10px;line-height:1.45}
.section-card{margin-top:25px;background:#fff;border:1px solid var(--border);border-radius:14px;box-shadow:0 5px 18px rgba(28,61,88,.04);overflow:hidden}.section-header{display:flex;align-items:center;justify-content:space-between;gap:20px;padding:20px 24px;border-bottom:1px solid var(--border)}.section-header h2{color:var(--navy);font-size:18px}.section-header p{margin-top:5px;color:var(--muted);font-size:11px}.section-body{padding:20px 24px}.children-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.child-card{padding:20px;border:1px solid var(--border);border-radius:12px;background:#fbfcfe;display:flex;flex-direction:column;gap:13px}.child-top{display:flex;align-items:flex-start;justify-content:space-between;gap:15px}.child-avatar{width:46px;height:46px;display:flex;align-items:center;justify-content:center;border-radius:12px;background:var(--blue-soft);color:var(--blue);font-size:20px}.child-name{color:var(--navy);font-size:15px;font-weight:700}.child-admission{margin-top:4px;color:var(--muted);font-size:10.5px}.child-details{display:grid;grid-template-columns:1fr 1fr;gap:9px}.detail-box{padding:10px;border:1px solid #e5ebf1;border-radius:8px;background:#fff}.detail-box span{display:block;color:var(--muted);font-size:9px;text-transform:uppercase;letter-spacing:.4px;font-weight:700}.detail-box strong{display:block;margin-top:4px;color:var(--heading);font-size:11px}.child-action{display:flex;justify-content:flex-end;margin-top:2px}.btn{display:inline-flex;align-items:center;justify-content:center;min-height:39px;padding:0 15px;border-radius:8px;border:1px solid transparent;font-family:inherit;font-size:11px;font-weight:700;cursor:pointer;text-decoration:none}.btn-primary{background:var(--blue);color:#fff}.btn-primary:hover{background:var(--blue-dark)}.btn-secondary{background:#f1f5f9;color:#52677e;border-color:#e1e7ed}.btn-secondary:hover{background:#e8eef4}.btn-print{background:var(--green-soft);color:var(--green);border-color:#dcefe3}.btn-row{display:flex;gap:10px;flex-wrap:wrap}.empty-state{padding:45px 20px;text-align:center}.empty-state h3{color:var(--heading);font-size:15px}.empty-state p{max-width:560px;margin:7px auto 0;color:var(--muted);font-size:11px;line-height:1.6}.quick-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.quick-card{padding:18px;border:1px solid var(--border);border-radius:11px;background:#fbfcfe}.quick-card h3{color:var(--heading);font-size:13px}.quick-card p{margin:5px 0 13px;color:var(--muted);font-size:10.5px;line-height:1.55}.footer{display:flex;align-items:center;justify-content:center;gap:18px;margin-top:39px;color:#7c8797;font-size:10px;text-align:center}.footer::before,.footer::after{content:"";height:1px;max-width:95px;flex:1;background:var(--line)}
.selector-panel{display:grid;grid-template-columns:1fr 1fr auto;gap:12px;padding:20px 24px;background:#fbfcfe;border-bottom:1px solid var(--border)}.selector-group label{display:block;margin-bottom:6px;color:#687385;font-size:10.5px;font-weight:700}.selector-group select{width:100%;height:40px;padding:0 12px;border:1px solid var(--border);border-radius:8px;background:#fff;color:#536074;font-family:inherit;font-size:12px;outline:none}.selector-group select:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(8,118,209,.08)}.selector-action{align-self:end}.result-banner{padding:20px 24px;background:linear-gradient(110deg,#fff,#f4f9fd);border-bottom:1px solid var(--border)}.result-banner .eyebrow{color:var(--blue);font-size:10px;font-weight:800;letter-spacing:1px}.result-banner h2{margin-top:6px;color:var(--navy);font-size:22px}.result-banner p{margin-top:5px;color:var(--muted);font-size:11px}.result-summary{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;padding:18px 24px}.mini-card{padding:14px;border:1px solid var(--border);border-radius:9px;background:#fff}.mini-card span{display:block;color:var(--muted);font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.5px}.mini-card strong{display:block;margin-top:5px;color:var(--navy);font-size:19px}.table-wrap{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse}th{padding:12px 15px;background:#f8fafc;color:#8c96a5;border-bottom:1px solid var(--border);font-size:9.5px;font-weight:700;letter-spacing:.4px;text-align:left;text-transform:uppercase}td{padding:13px 15px;color:#5e6a7b;border-bottom:1px solid #edf0f4;font-size:11px;vertical-align:middle}tbody tr:hover{background:#fbfdff}.grade-badge{display:inline-flex;min-width:34px;justify-content:center;padding:5px 8px;border-radius:6px;background:var(--blue-soft);color:var(--blue);font-weight:700;font-size:10px}.mark-value{color:var(--navy);font-weight:700}.result-actions{display:flex;align-items:center;justify-content:space-between;gap:15px;padding:18px 24px;border-top:1px solid var(--border)}
@media(max-width:1050px){.summary-grid{grid-template-columns:repeat(2,1fr)}.children-grid{grid-template-columns:1fr}.welcome-card{grid-template-columns:1fr}.welcome-image{min-height:280px}.result-summary{grid-template-columns:repeat(2,1fr)}}
@media(max-width:850px){.sidebar{width:270px;transform:translateX(-100%);transition:transform .25s ease}.sidebar.open{transform:translateX(0)}.main{width:100%;margin-left:0}.mobile-menu{display:block}.topbar{padding:0 22px}.content{padding:25px 20px 35px}.selector-panel{grid-template-columns:1fr}.selector-action .btn{width:100%}}
@media(max-width:650px){.topbar-title h1{font-size:18px}.topbar-title p{font-size:10px}.topbar-user{display:none}.topbar-logo{width:42px;height:42px}.welcome-content{padding:30px 24px}.welcome-content h2{font-size:25px}.summary-grid{grid-template-columns:1fr}.child-details{grid-template-columns:1fr}.quick-grid{grid-template-columns:1fr}.result-summary{grid-template-columns:1fr}.section-header{padding:17px;align-items:flex-start;flex-direction:column}.section-body{padding:17px}.selector-panel{padding:17px}.result-banner{padding:18px}.result-actions{padding:17px;flex-direction:column;align-items:stretch}.btn-row{width:100%}.btn-row .btn{flex:1}}
@media print{body{background:#fff}.sidebar,.topbar,.mobile-menu,.no-print{display:none!important}.main{width:100%;margin:0}.content{max-width:none;padding:0}.section-card,.result-banner{box-shadow:none;border:1px solid #ddd}.footer{margin-top:15px}.result-actions{display:none!important}}

/* Parent welcome slider */
.welcome-image .slide-one{animation:parentSlide 10s infinite}.welcome-image .slide-two{animation:parentSlideTwo 10s infinite}
@keyframes parentSlide{0%,42%{opacity:1}48%,94%{opacity:0}100%{opacity:1}}
@keyframes parentSlideTwo{0%,42%{opacity:0}48%,94%{opacity:1}100%{opacity:0}}

        /* Shared SRMS navy application shell */
        .sidebar {
            width: 250px;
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
            width: calc(100% - 250px);
            margin-left: 250px;
        }

        .topbar {
            min-height: 80px;
            height: 80px;
            padding: 0 20px;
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

        .topbar-right {
            margin-left: auto;
        }

        .topbar-user strong { color: #ffffff; }
        .topbar-user span { color: #a9bdcf; }

        .content {
            max-width: 1500px;
            padding: 36px 34px 44px;
        }

        .welcome-card {
            min-height: 350px;
            border-radius: 18px;
            border-top: 3px solid #0876d1;
            box-shadow: 0 8px 25px rgba(28,61,88,.07);
        }

        .welcome-content h2 { color: #25344a; }
        .welcome-content h2 span { color: #0876d1; }

        .summary-card {
            border-radius: 11px;
            box-shadow: 0 4px 14px rgba(28,61,88,.035);
        }

        .section-card {
            border-radius: 14px;
            box-shadow: 0 8px 25px rgba(28,61,88,.055);
        }

        .section-header {
            padding: 20px 25px;
        }

        .section-header h2 { font-size: 18px; }

        .child-card,
        .quick-card {
            border-radius: 10px;
        }

        .child-card {
            box-shadow: 0 3px 12px rgba(28,61,88,.025);
        }

        .detail-box {
            background: #f8fafc;
        }

        .topbar-logo {
            display: none;
        }

        .footer {
            color: #7c8797;
        }

        @media(max-width:850px) {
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

            .topbar-title {
                position: static;
                transform: none;
                text-align: left;
            }

            .content {
                padding: 25px 20px 35px;
            }
        }

</style></head><body>
<div class="app">
<aside class="sidebar" id="sidebar"><div class="sidebar-brand"><img src="../assets/images/srms-logo.png" alt="SRMS Logo"><div class="sidebar-brand-text"><strong>SRMS</strong><span>Parent Portal</span></div></div>
<nav class="sidebar-nav"><div class="nav-label">Main Menu</div><a href="#dashboard" class="nav-link active"><span class="nav-icon">⌂</span><span>Dashboard</span></a><a href="#children" class="nav-link"><span class="nav-icon">♙</span><span>My Children</span></a><a href="#results" class="nav-link"><span class="nav-icon">▤</span><span>Results</span></a></nav>
<div class="sidebar-bottom"><div class="sidebar-user"><strong><?php echo e($full_name); ?></strong><span><?php echo e($role_name); ?></span></div><a href="../auth/logout.php" class="logout-link">Logout</a></div></aside>
<div class="main"><header class="topbar"><div class="topbar-title"><button type="button" class="mobile-menu" id="mobileMenu">☰</button><div><h1>Student Results Management System</h1></div></div><div class="topbar-right"><div class="topbar-user"><strong><?php echo e($full_name); ?></strong><span><?php echo e($role_name); ?></span></div></div></header>
<main class="content" id="dashboard">
<section class="welcome-card"><div class="welcome-content"><span class="welcome-label">PARENT WORKSPACE</span><h2>Welcome back, <span><?php echo e($first_name !== "" ? $first_name : $full_name); ?>!</span></h2><p>View and monitor your child's published examination results, academic progress and performance from one convenient workspace.</p><div class="parent-meta"><span class="meta-item">Role: <strong><?php echo e($role_name); ?></strong></span><span class="meta-item">Children: <strong><?php echo $childrenCount; ?></strong></span></div></div>
<div class="welcome-image" aria-label="Family education images"><div class="welcome-slide slide-one active"><img src="../assets/images/parent-family.jpg" alt="Parent and child reviewing school information"></div><div class="welcome-slide slide-two"><img src="../assets/images/parent-family-2.png" alt="Family supporting a child's education"></div><div class="slide-dots"><span class="slide-dot active"></span><span class="slide-dot"></span></div></div></section>
<section class="summary-grid"><div class="summary-card"><div class="summary-icon">♙</div><div><h3>My Children</h3><div class="number"><?php echo $childrenCount; ?></div><p>Students linked to your account</p></div></div><div class="summary-card"><div class="summary-icon">▤</div><div><h3>Published Exams</h3><div class="number"><?php echo $publishedExaminations; ?></div><p>Available published examinations</p></div></div><div class="summary-card"><div class="summary-icon">◈</div><div><h3>Published Results</h3><div class="number"><?php echo $publishedResults; ?></div><p>Published result entries</p></div></div><div class="summary-card"><div class="summary-icon">▥</div><div><h3>Latest Academic Year</h3><div class="number"><?php echo e($latestYear); ?></div><p>Most recent available results</p></div></div></section>
<section class="section-card" id="children"><div class="section-header"><div><h2>My Children</h2><p>Select a student to view their published examination results.</p></div></div><div class="section-body">
<?php if (!empty($students)): ?><div class="children-grid"><?php foreach ($students as $student): ?><article class="child-card"><div class="child-top"><div style="display:flex;gap:12px;align-items:center"><div class="child-avatar">♙</div><div><div class="child-name"><?php echo e($student['student_name']); ?></div><div class="child-admission">Admission No: <?php echo e($student['admission_number']); ?></div></div></div></div><div class="child-details"><div class="detail-box"><span>School</span><strong><?php echo e($student['school_name'] ?: '-'); ?></strong></div><div class="detail-box"><span>Class</span><strong><?php echo e($student['class_name'] ?: '-'); ?><?php echo !empty($student['stream']) ? ' · ' . e($student['stream']) : ''; ?></strong></div><div class="detail-box"><span>Academic Year</span><strong><?php echo e($student['academic_year'] ?: '-'); ?></strong></div><div class="detail-box"><span>Level</span><strong><?php echo e($student['level_number'] ?: '-'); ?></strong></div></div><div class="child-action"><a class="btn btn-primary" href="student_results.php?student_id=<?php echo (int)$student['student_id']; ?>">View Results</a></div></article><?php endforeach; ?></div><?php else: ?><div class="empty-state"><h3>No Students Linked</h3><p>No student is currently associated with your parent account. Please contact the school or system administrator if this is unexpected.</p></div><?php endif; ?></div></section>
<section class="section-card" id="results"><div class="section-header"><div><h2>Published Results</h2><p>Choose a child above to view results by academic year and examination type.</p></div></div><div class="section-body"><div class="quick-grid"><div class="quick-card"><h3>View Academic Results</h3><p>Select a student, academic year and examination type to review published marks, grades and remarks.</p><a href="#children" class="btn btn-primary">Choose Student</a></div><div class="quick-card"><h3>Printable Results</h3><p>Use the Print Results button on the results page to produce a clean printable copy of the selected student's published results.</p><a href="#children" class="btn btn-secondary">View My Children</a></div></div></div></section>
<footer class="footer"><span>&copy; <?php echo date("Y"); ?> Student Results Management System</span></footer></main></div></div>
<script>const mobileMenu=document.getElementById('mobileMenu'),sidebar=document.getElementById('sidebar');if(mobileMenu&&sidebar)mobileMenu.addEventListener('click',()=>sidebar.classList.toggle('open'));document.querySelectorAll('.nav-link').forEach(link=>link.addEventListener('click',()=>{if(window.innerWidth<=850)sidebar.classList.remove('open')}));</script>
</body></html>
