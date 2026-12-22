<?php
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../includes/auth.php";

if (!is_logged_in() || ($_SESSION["role_code"] ?? "") !== "PARENT") { http_response_code(403); die("Access denied."); }
$parent_user_id=(int)$_SESSION["user_id"];$first_name=$_SESSION["first_name"]??"";$full_name=trim((($_SESSION["first_name"]??"")." ".($_SESSION["middle_name"]??"")." ".($_SESSION["last_name"]??"")));$role_name=$_SESSION["role_name"]??"Parent";
function e(mixed $value): string{return htmlspecialchars((string)$value,ENT_QUOTES,"UTF-8");}
$student_id=filter_input(INPUT_GET,"student_id",FILTER_VALIDATE_INT)?:0;$academic_year_id=filter_input(INPUT_GET,"academic_year_id",FILTER_VALIDATE_INT)?:0;$examination_type=strtoupper(trim((string)($_GET["examination_type"]??"REGULAR")));if(!in_array($examination_type,["REGULAR","MOCK","ALL"],true))$examination_type="REGULAR";
$authStmt=$pdo->prepare("SELECT st.student_id,st.admission_number,CONCAT(st.first_name,' ',COALESCE(CONCAT(st.middle_name,' '),''),st.last_name) AS student_name FROM parent_students ps JOIN students st ON ps.student_id=st.student_id WHERE ps.parent_user_id=? AND st.student_id=? LIMIT 1");$authStmt->execute([$parent_user_id,$student_id]);$student=$authStmt->fetch(PDO::FETCH_ASSOC);if(!$student){http_response_code(403);die("You are not authorized to view this student's results.");}
$yearsStmt=$pdo->prepare("SELECT DISTINCT ay.academic_year_id,ay.year,ay.status FROM examinations e JOIN academic_years ay ON e.academic_year_id=ay.academic_year_id JOIN examination_candidates ec ON e.examination_id=ec.examination_id WHERE ec.student_id=? AND e.status='PUBLISHED' ORDER BY ay.year DESC,ay.academic_year_id DESC");$yearsStmt->execute([$student_id]);$years=$yearsStmt->fetchAll(PDO::FETCH_ASSOC);
if($academic_year_id===0&&!empty($years)){$activeFound=false;foreach($years as $y){if($y['status']==='ACTIVE'){$academic_year_id=(int)$y['academic_year_id'];$activeFound=true;break;}}if(!$activeFound)$academic_year_id=(int)$years[0]['academic_year_id'];}
$whereType="";$params=[$student_id,$academic_year_id];if($examination_type!=="ALL"){$whereType=" AND e.examination_type = ?";$params[]=$examination_type;}
$resultsStmt=$pdo->prepare("
SELECT e.examination_id,e.examination_type,ep.period_name,t.term_name,ay.year,c.class_name,c.stream,s.subject_code,s.subject_name,ec.examination_number,r.marks,r.grade,r.remarks
FROM examination_candidates ec JOIN examinations e ON ec.examination_id=e.examination_id AND e.status='PUBLISHED'
JOIN academic_years ay ON e.academic_year_id=ay.academic_year_id JOIN examination_periods ep ON e.examination_period_id=ep.examination_period_id
JOIN terms t ON e.term_id=t.term_id JOIN class_subjects cs ON e.class_subject_id=cs.class_subject_id JOIN classes c ON cs.class_id=c.class_id JOIN subjects s ON cs.subject_id=s.subject_id
LEFT JOIN results r ON r.examination_id=e.examination_id AND r.student_id=ec.student_id
WHERE ec.student_id=? AND e.academic_year_id=? $whereType ORDER BY e.examination_id DESC,s.subject_name
");$resultsStmt->execute($params);$results=$resultsStmt->fetchAll(PDO::FETCH_ASSOC);
$summaryStmt=$pdo->prepare("SELECT COUNT(*) AS exams,COUNT(r.result_id) AS results,AVG(r.marks) AS average,MAX(r.marks) AS highest,MIN(r.marks) AS lowest FROM examination_candidates ec JOIN examinations e ON ec.examination_id=e.examination_id AND e.status='PUBLISHED' LEFT JOIN results r ON r.examination_id=e.examination_id AND r.student_id=ec.student_id WHERE ec.student_id=? AND e.academic_year_id=? $whereType");$summaryStmt->execute($params);$summary=$summaryStmt->fetch(PDO::FETCH_ASSOC)?:[];
$selectedYear='-';foreach($years as $y){if((int)$y['academic_year_id']===$academic_year_id){$selectedYear=$y['year'];break;}}
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title><?php echo e($student['student_name']); ?> - Results</title><style>
:root{
    --blue:#0876d1;
    --blue-dark:#0667b7;
    --blue-soft:#edf6ff;
    --navy:#143754;
    --navy-2:#102f49;
    --heading:#4d5868;
    --text:#687385;
    --muted:#98a2b1;
    --page:#f7f9fc;
    --border:#e1e7ee;
    --line:#dbe5ee;
    --green:#17824b;
    --green-soft:#eaf8f0;
    --shadow:0 8px 25px rgba(28,61,88,.07);
}
*{box-sizing:border-box;margin:0;padding:0}
html{scroll-behavior:smooth}
body{min-height:100vh;font-family:"Poppins","Segoe UI",Arial,Helvetica,sans-serif;background:var(--page);color:var(--text)}
a{text-decoration:none;color:inherit}
.app{min-height:100vh;display:flex}

/* Shared SRMS navy shell */
.sidebar{
    width:250px;min-height:100vh;position:fixed;left:0;top:0;bottom:0;
    display:flex;flex-direction:column;background:var(--navy);
    border-right:1px solid var(--navy-2);z-index:30;
}
.sidebar-brand{
    height:80px;display:flex;align-items:center;gap:13px;padding:12px 20px;
    border-bottom:1px solid var(--navy-2);
}
.sidebar-brand img{width:58px;height:58px;object-fit:contain;flex-shrink:0}
.sidebar-brand-text{display:flex;flex-direction:column;gap:3px}
.sidebar-brand-text strong{color:#fff;font-size:18px;line-height:1.1}
.sidebar-brand-text span{max-width:150px;color:#a9bdcf;font-size:10.5px;line-height:1.35}
.sidebar-nav{padding:28px 14px}
.nav-label{
    padding:0 14px;margin-bottom:10px;color:#8fa8bd;font-size:10px;
    font-weight:700;letter-spacing:1.1px;text-transform:uppercase
}
.nav-link{
    min-height:48px;display:flex;align-items:center;gap:14px;padding:0 18px;
    margin-bottom:5px;border-radius:9px;color:#c4d2de;font-size:13.5px;
    font-weight:600;transition:background .2s ease,color .2s ease
}
.nav-link:hover{background:#174568;color:#fff}
.nav-link.active{background:#1769a5;color:#fff}
.nav-icon{width:18px;text-align:center;font-size:17px}
.sidebar-bottom{margin-top:auto;padding:18px 14px 14px;border-top:1px solid var(--navy-2)}
.sidebar-user{
    padding:14px 16px;margin-bottom:12px;border:1px solid #294961;
    border-radius:12px;background:#173650;display:flex;flex-direction:column;gap:4px
}
.sidebar-user strong{color:#fff;font-size:12.5px}
.sidebar-user span{color:#a9bdcf;font-size:10.5px}
.logout-link{
    min-height:42px;display:flex;align-items:center;justify-content:center;
    border-radius:10px;background:#fff0f0;color:#d92d20;font-size:12.5px;font-weight:700
}
.logout-link:hover{background:#ffe3e3}

.main{width:calc(100% - 250px);margin-left:250px;min-height:100vh}
.topbar{
    height:98px;display:flex;align-items:center;justify-content:center;
    padding:0 20px;background:var(--navy);border-bottom:2px solid var(--blue);
    position:sticky;top:0;z-index:20
}
.topbar-title{display:flex;align-items:center;gap:15px;text-align:center}
.topbar-title h1{color:#fff;font-size:24px;line-height:1.25;font-weight:700}
.topbar-title p{margin-top:5px;color:#a9bdcf;font-size:12px}
.topbar-right{
    position:absolute;right:34px;display:flex;align-items:center;gap:17px
}
.topbar-user{display:flex;flex-direction:column;align-items:flex-end;gap:3px}
.topbar-user strong{color:#fff;font-size:13px}
.topbar-user span{color:#a9bdcf;font-size:10.5px}
.topbar-logo{display:none}
.mobile-menu{
    display:none;border:0;background:transparent;color:#fff;font-size:23px;cursor:pointer
}

.content{max-width:1500px;margin:0 auto;padding:28px 20px 42px}

/* Results header */
.result-banner{
    position:relative;overflow:hidden;min-height:150px;
    display:flex;flex-direction:column;justify-content:center;
    padding:28px 30px;border:1px solid #dce6ef;border-top:4px solid var(--blue);
    border-radius:14px;background:linear-gradient(110deg,#fff 0%,#f7fbfe 100%);
    box-shadow:var(--shadow)
}
.result-banner::after{
    content:"";position:absolute;right:-80px;top:-90px;width:250px;height:250px;
    border-radius:50%;background:rgba(8,118,209,.045);pointer-events:none
}
.result-banner .eyebrow{
    position:relative;z-index:1;color:var(--blue);font-size:10px;font-weight:800;
    letter-spacing:1.1px
}
.result-banner h2{
    position:relative;z-index:1;margin-top:7px;color:var(--navy);
    font-size:25px;line-height:1.25;font-weight:700
}
.result-banner p{
    position:relative;z-index:1;margin-top:6px;color:var(--muted);
    font-size:11.5px;line-height:1.55
}

.section-card{
    margin-top:24px;background:#fff;border:1px solid var(--border);
    border-radius:14px;box-shadow:0 5px 18px rgba(28,61,88,.04);overflow:hidden
}
.section-header{
    display:flex;align-items:center;justify-content:space-between;gap:20px;
    padding:20px 24px;border-bottom:1px solid var(--border)
}
.section-header h2{color:var(--navy);font-size:18px}
.section-header p{margin-top:5px;color:var(--muted);font-size:11px}

/* Result selectors */
.selector-panel{
    display:grid;grid-template-columns:1fr 1fr auto;gap:14px;
    padding:20px 24px;background:#fbfcfe;border-bottom:1px solid var(--border)
}
.selector-group label{
    display:block;margin-bottom:7px;color:#687385;font-size:10.5px;font-weight:700
}
.selector-group select{
    width:100%;height:42px;padding:0 12px;border:1px solid var(--border);
    border-radius:8px;background:#fff;color:#536074;font-family:inherit;
    font-size:12px;outline:none
}
.selector-group select:focus{
    border-color:var(--blue);box-shadow:0 0 0 3px rgba(8,118,209,.08)
}
.selector-action{align-self:end}
.btn{
    display:inline-flex;align-items:center;justify-content:center;min-height:40px;
    padding:0 16px;border-radius:8px;border:1px solid transparent;font-family:inherit;
    font-size:11px;font-weight:700;cursor:pointer;text-decoration:none
}
.btn-primary{background:var(--blue);color:#fff}
.btn-primary:hover{background:var(--blue-dark)}
.btn-secondary{background:#f1f5f9;color:#52677e;border-color:#e1e7ed}
.btn-secondary:hover{background:#e8eef4}
.btn-print{background:var(--green-soft);color:var(--green);border-color:#dcefe3}
.btn-print:hover{background:#ddf3e6}

/* Results summary */
.result-summary{
    display:grid;grid-template-columns:repeat(4,1fr);gap:12px;padding:20px 24px
}
.mini-card{
    min-height:82px;padding:14px 15px;border:1px solid var(--border);
    border-radius:9px;background:#fbfcfe
}
.mini-card span{
    display:block;color:var(--muted);font-size:9px;font-weight:700;
    text-transform:uppercase;letter-spacing:.55px
}
.mini-card strong{
    display:block;margin-top:6px;color:var(--navy);font-size:20px;line-height:1.1
}

/* Results table */
.table-wrap{width:100%;overflow-x:auto}
table{width:100%;border-collapse:collapse;min-width:850px}
th{
    padding:13px 15px;background:#f5f8fb;color:#8793a3;
    border-bottom:1px solid var(--border);font-size:9.5px;font-weight:700;
    letter-spacing:.45px;text-align:left;text-transform:uppercase
}
td{
    padding:13px 15px;color:#5e6a7b;border-bottom:1px solid #edf0f4;
    font-size:11px;vertical-align:middle
}
tbody tr:hover{background:#fbfdff}
td strong{color:#4f5f72}
.grade-badge{
    display:inline-flex;min-width:36px;justify-content:center;padding:5px 8px;
    border-radius:6px;background:var(--blue-soft);color:var(--blue);
    font-weight:700;font-size:10px
}
.mark-value{color:var(--navy);font-weight:700}

.empty-state{padding:48px 20px;text-align:center}
.empty-state h3{color:var(--heading);font-size:15px}
.empty-state p{
    max-width:560px;margin:7px auto 0;color:var(--muted);
    font-size:11px;line-height:1.6
}
.result-actions{
    display:flex;align-items:center;justify-content:space-between;gap:15px;
    padding:18px 24px;border-top:1px solid var(--border)
}
.btn-row{display:flex;gap:10px;flex-wrap:wrap}
.footer{
    display:flex;align-items:center;justify-content:center;gap:18px;margin-top:38px;
    color:#7c8797;font-size:10px;text-align:center
}
.footer::before,.footer::after{
    content:"";height:1px;max-width:95px;flex:1;background:var(--line)
}

@media(max-width:1050px){
    .result-summary{grid-template-columns:repeat(2,1fr)}
}
@media(max-width:850px){
    .sidebar{width:270px;transform:translateX(-100%);transition:transform .25s ease}
    .sidebar.open{transform:translateX(0)}
    .main{width:100%;margin-left:0}
    .mobile-menu{display:block}
    .topbar{padding:0 22px}
    .topbar-title{position:static;transform:none}
    .topbar-right{right:22px}
    .content{padding:26px 20px 36px}
    .selector-panel{grid-template-columns:1fr}
    .selector-action .btn{width:100%}
}
@media(max-width:650px){
    .topbar{height:82px}
    .topbar-title h1{font-size:18px}
    .topbar-title p{font-size:10px}
    .topbar-user{display:none}
    .content{padding:22px 16px 30px}
    .result-banner{min-height:135px;padding:23px}
    .result-banner h2{font-size:21px}
    .result-summary{grid-template-columns:1fr;padding:17px}
    .section-header{padding:17px;align-items:flex-start;flex-direction:column}
    .selector-panel{padding:17px}
    .result-actions{padding:17px;flex-direction:column;align-items:stretch}
    .btn-row{width:100%}
    .btn-row .btn{flex:1}
}
@media print{
    body{background:#fff}
    .sidebar,.topbar,.mobile-menu,.no-print{display:none!important}
    .main{width:100%;margin:0}
    .content{max-width:none;padding:0}
    .section-card,.result-banner{box-shadow:none;border:1px solid #ddd}
    .footer{margin-top:15px}
    .result-actions{display:none!important}
}

</style></head><body>
<div class="app"><aside class="sidebar" id="sidebar"><div class="sidebar-brand"><img src="../assets/images/srms-logo.png" alt="SRMS Logo"><div class="sidebar-brand-text"><strong>SRMS</strong><span>Parent Portal</span></div></div><nav class="sidebar-nav"><div class="nav-label">Main Menu</div><a href="dashboard.php" class="nav-link"><span class="nav-icon">⌂</span><span>Dashboard</span></a><a href="dashboard.php#children" class="nav-link active"><span class="nav-icon">♙</span><span>My Children</span></a><a href="#results" class="nav-link"><span class="nav-icon">▤</span><span>Results</span></a></nav><div class="sidebar-bottom"><div class="sidebar-user"><strong><?php echo e($full_name); ?></strong><span><?php echo e($role_name); ?></span></div><a href="../auth/logout.php" class="logout-link">Logout</a></div></aside>
<div class="main"><header class="topbar"><div class="topbar-title"><button type="button" class="mobile-menu" id="mobileMenu">☰</button><div><h1>Student Results Management System</h1></div></div><div class="topbar-right"><div class="topbar-user"><strong><?php echo e($full_name); ?></strong><span><?php echo e($role_name); ?></span></div></div></header><main class="content" id="results">
<section class="result-banner"><div class="eyebrow">STUDENT RESULTS</div><h2><?php echo e($student['student_name']); ?></h2><p>Admission No: <?php echo e($student['admission_number']); ?> · Published examination results available to your parent account.</p></section>
<section class="section-card"><div class="section-header"><div><h2>Select Results</h2><p>Choose the academic year and examination type you want to view.</p></div></div><form method="GET" action="student_results.php" class="selector-panel"><input type="hidden" name="student_id" value="<?php echo (int)$student_id; ?>"><div class="selector-group"><label for="academic_year_id">Academic Year</label><select name="academic_year_id" id="academic_year_id"><?php foreach($years as $year): ?><option value="<?php echo (int)$year['academic_year_id']; ?>" <?php echo (int)$year['academic_year_id']===$academic_year_id?'selected':''; ?>><?php echo e($year['year']); ?><?php echo $year['status']==='ACTIVE'?' · Active':''; ?></option><?php endforeach; ?></select></div><div class="selector-group"><label for="examination_type">Examination Type</label><select name="examination_type" id="examination_type"><option value="REGULAR" <?php echo $examination_type==='REGULAR'?'selected':''; ?>>Regular</option><option value="MOCK" <?php echo $examination_type==='MOCK'?'selected':''; ?>>Mock</option><option value="ALL" <?php echo $examination_type==='ALL'?'selected':''; ?>>All Types</option></select></div><div class="selector-action"><button class="btn btn-primary" type="submit">View Results</button></div></form></section>
<section class="section-card"><div class="section-header"><div><h2><?php echo e($selectedYear); ?> · <?php echo e(ucfirst(strtolower($examination_type))); ?> Results</h2><p>Only examinations with PUBLISHED status are displayed.</p></div></div><div class="result-summary"><div class="mini-card"><span>Examinations</span><strong><?php echo (int)($summary['exams']??0); ?></strong></div><div class="mini-card"><span>Results</span><strong><?php echo (int)($summary['results']??0); ?></strong></div><div class="mini-card"><span>Average Mark</span><strong><?php echo $summary['average']!==null?number_format((float)$summary['average'],2):'-'; ?></strong></div><div class="mini-card"><span>Highest Mark</span><strong><?php echo $summary['highest']!==null?number_format((float)$summary['highest'],2):'-'; ?></strong></div></div>
<?php if(!empty($results)): ?><div class="table-wrap"><table><thead><tr><th>Examination</th><th>Term</th><th>Subject</th><th>Class</th><th>Exam No.</th><th>Marks</th><th>Grade</th><th>Remarks</th></tr></thead><tbody><?php foreach($results as $r): ?><tr><td><strong><?php echo e($r['period_name']); ?></strong><span style="display:block;color:var(--muted);font-size:9px;margin-top:3px"><?php echo e($r['examination_type']); ?></span></td><td><?php echo e($r['term_name']); ?></td><td><strong><?php echo e($r['subject_name']); ?></strong><span style="display:block;color:var(--muted);font-size:9px;margin-top:3px"><?php echo e($r['subject_code']); ?></span></td><td><?php echo e($r['class_name']); ?><?php echo !empty($r['stream'])?' · '.e($r['stream']):''; ?></td><td><?php echo e($r['examination_number']); ?></td><td><span class="mark-value"><?php echo $r['marks']!==null?e($r['marks']):'-'; ?></span></td><td><?php echo !empty($r['grade'])?'<span class="grade-badge">'.e($r['grade']).'</span>':'-'; ?></td><td><?php echo !empty($r['remarks'])?e($r['remarks']):'-'; ?></td></tr><?php endforeach; ?></tbody></table></div><?php else: ?><div class="empty-state"><h3>No Published Results</h3><p>No published results were found for this student for the selected academic year and examination type.</p></div><?php endif; ?><div class="result-actions"><div class="btn-row"><a href="dashboard.php" class="btn btn-secondary">← Back to Dashboard</a></div><div class="btn-row"><button type="button" class="btn btn-print" onclick="window.print()">Print Results</button></div></div></section>
<footer class="footer"><span>&copy; <?php echo date("Y"); ?> Student Results Management System</span></footer></main></div></div><script>const mobileMenu=document.getElementById('mobileMenu'),sidebar=document.getElementById('sidebar');if(mobileMenu&&sidebar)mobileMenu.addEventListener('click',()=>sidebar.classList.toggle('open'));document.querySelectorAll('.nav-link').forEach(link=>link.addEventListener('click',()=>{if(window.innerWidth<=850)sidebar.classList.remove('open')}));</script></body></html>
