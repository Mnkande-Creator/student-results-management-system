
<?php
require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) { header("Location: ../auth/login.php"); exit; }
if (($_SESSION["role_code"] ?? "") !== "SCHOOL_ADMIN") { http_response_code(403); die("Access denied."); }

$schoolId = (int)($_SESSION["school_id"] ?? 0);
if ($schoolId <= 0) { http_response_code(403); die("Your school account could not be identified."); }

function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, "UTF-8"); }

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

                header("Location: student_enrollment.php");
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
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Student Management | SRMS</title>
<style>
:root{
    --navy:#143754;
    --navy-dark:#102f49;
    --blue:#0876d1;
    --blue-dark:#0667b7;
    --blue-soft:#edf6ff;
    --page:#f5f8fc;
    --white:#fff;
    --heading:#233b53;
    --text:#68788a;
    --muted:#93a0ae;
    --border:#dfe7ef;
    --line:#edf1f4;
    --green:#1d9a5a;
    --green-soft:#eaf8f0;
    --red:#d64545;
    --red-soft:#fff0f0;
    --shadow:0 8px 24px rgba(24,55,84,.06);
}
*{box-sizing:border-box}
body{
    margin:0;
    font-family:"Poppins","Segoe UI",Arial,sans-serif;
    background:var(--page);
    color:var(--text);
}
a{text-decoration:none}
.sidebar{
    width:250px;
    min-height:100vh;
    position:fixed;
    left:0;
    top:0;
    bottom:0;
    background:var(--navy);
    color:#fff;
    z-index:20;
}
.brand{
    min-height:80px;
    display:flex;
    align-items:center;
    gap:11px;
    padding:13px 18px;
    border-bottom:1px solid rgba(255,255,255,.08);
}
.brand img{width:52px;height:52px;object-fit:contain}
.brand-title{margin:0;font-size:21px;line-height:1.1}
.brand-subtitle{margin-top:4px;color:#a9bdd0;font-size:11px}
.menu-label{
    padding:28px 22px 10px;
    color:#7f9ab1;
    font-size:10px;
    font-weight:700;
    letter-spacing:1px;
}
.nav{padding:0 14px}
.nav a{
    display:flex;
    align-items:center;
    gap:12px;
    min-height:46px;
    padding:0 13px;
    margin-bottom:5px;
    border-radius:8px;
    color:#c7d4df;
    font-size:13px;
    font-weight:600;
    transition:background .15s ease,color .15s ease;
}
.nav a:hover,.nav a.active{background:#1979bd;color:#fff}
.nav-icon{width:22px;text-align:center}
.nav .logout{margin-top:22px;color:#ffb5b5}
.main{width:calc(100% - 250px);margin-left:250px;min-height:100vh}
.topbar{
    min-height:80px;
    background:var(--navy);
    border-bottom:3px solid var(--blue);
    display:flex;
    align-items:center;
    justify-content:space-between;
    padding:0 20px;
    color:#fff;
}
.topbar-title{flex:1;text-align:center}
.topbar-title h1{margin:0;font-size:28px;line-height:1.2}
.topbar-user{min-width:170px;text-align:right}
.topbar-user strong{display:block;font-size:14px}
.topbar-user span{display:block;margin-top:3px;color:#b7c8d7;font-size:11px}
.content{padding:30px 36px 50px}
.heading{margin-bottom:22px}
.eyebrow{
    color:var(--blue);
    font-size:11px;
    font-weight:700;
    letter-spacing:1px;
    text-transform:uppercase;
}
.heading h2{margin:6px 0 7px;color:var(--heading);font-size:29px}
.heading p{margin:0;max-width:980px;font-size:13px;line-height:1.6}
.alert{
    margin-bottom:20px;
    padding:13px 16px;
    border-radius:9px;
    font-size:12px;
}
.success{background:var(--green-soft);border:1px solid #cdebd9;color:#187348}
.error{background:var(--red-soft);border:1px solid #f1caca;color:#c23838}
.summary{
    display:grid;
    grid-template-columns:repeat(3,1fr);
    gap:14px;
    margin-bottom:20px;
}
.summary-card,.panel{
    background:var(--white);
    border:1px solid var(--border);
    border-radius:12px;
    box-shadow:var(--shadow);
}
.summary-card{padding:16px 18px}
.summary-card span{
    display:block;
    color:var(--muted);
    font-size:10px;
    font-weight:700;
    text-transform:uppercase;
    letter-spacing:.3px;
}
.summary-card strong{
    display:block;
    margin-top:6px;
    color:var(--heading);
    font-size:18px;
}
.grid{
    display:grid;
    grid-template-columns:minmax(470px,.9fr) minmax(520px,1.3fr);
    gap:20px;
    align-items:start;
}
.panel{overflow:hidden}
.panel-header{
    padding:20px 22px;
    border-bottom:1px solid var(--border);
}
.panel-header-row{
    display:flex;
    align-items:flex-start;
    justify-content:space-between;
    gap:15px;
}
.panel-header h3{margin:0;color:var(--heading);font-size:17px}
.panel-header p{
    margin:6px 0 0;
    color:var(--muted);
    font-size:11px;
    line-height:1.5;
}
.panel-count{
    flex:0 0 auto;
    padding:5px 9px;
    border-radius:20px;
    background:var(--blue-soft);
    color:var(--blue);
    font-size:10px;
    font-weight:700;
}
.panel-body{padding:22px}
.form-grid{
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:0 14px;
}
.field{margin-bottom:17px}
.field.full{grid-column:1 / -1}
.field label{
    display:block;
    margin-bottom:7px;
    color:#53687d;
    font-size:11px;
    font-weight:700;
}
.field input,.field select{
    width:100%;
    min-height:43px;
    padding:0 12px;
    border:1px solid #d5e0e9;
    border-radius:8px;
    background:#fff;
    color:#4c6075;
    font:inherit;
    font-size:12px;
    outline:none;
    transition:border-color .15s ease,box-shadow .15s ease;
}
.field input:focus,.field select:focus{
    border-color:var(--blue);
    box-shadow:0 0 0 3px rgba(8,118,209,.09);
}
.field small{display:block;margin-top:5px;color:var(--muted);font-size:10px}
.btn{
    width:100%;
    min-height:44px;
    border:0;
    border-radius:8px;
    background:var(--blue);
    color:#fff;
    font:inherit;
    font-size:12px;
    font-weight:700;
    cursor:pointer;
    transition:background .15s ease,transform .05s ease;
}
.btn:hover{background:var(--blue-dark)}
.btn:active{transform:translateY(1px)}
.note{
    margin-top:16px;
    padding:12px 14px;
    border:1px solid #d8e9f8;
    border-radius:8px;
    background:var(--blue-soft);
    color:#6a8095;
    font-size:10px;
    line-height:1.6;
}
.note strong{color:var(--blue)}
.table-toolbar{
    padding:14px 18px;
    border-bottom:1px solid var(--border);
    background:#fbfcfe;
}
.search-box{
    position:relative;
}
.search-box input{
    width:100%;
    min-height:40px;
    padding:0 12px 0 36px;
    border:1px solid #d5e0e9;
    border-radius:8px;
    background:#fff;
    color:#4c6075;
    font:inherit;
    font-size:12px;
    outline:none;
}
.search-box input:focus{
    border-color:var(--blue);
    box-shadow:0 0 0 3px rgba(8,118,209,.08);
}
.search-icon{
    position:absolute;
    left:12px;
    top:50%;
    transform:translateY(-50%);
    color:#8d9baa;
    font-size:13px;
}
.table-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse}
th{
    padding:12px 15px;
    background:#f7fafc;
    color:#7c8b9a;
    font-size:9px;
    text-align:left;
    text-transform:uppercase;
    letter-spacing:.5px;
    border-bottom:1px solid var(--border);
}
td{
    padding:13px 15px;
    color:#596d81;
    font-size:11px;
    border-bottom:1px solid var(--line);
}
tbody tr:last-child td{border-bottom:0}
tbody tr:hover{background:#fbfdff}
.name{color:var(--heading);font-weight:700}
.admission{margin-top:3px;color:var(--muted);font-size:9px}
.status{
    display:inline-flex;
    padding:3px 8px;
    border-radius:20px;
    background:var(--green-soft);
    color:var(--green);
    font-size:9px;
    font-weight:700;
}
.empty{padding:35px 20px;text-align:center;color:var(--muted);font-size:12px}
@media(max-width:1200px){
    .grid{grid-template-columns:1fr}
}
@media(max-width:800px){
    .sidebar{transform:translateX(-100%)}
    .main{width:100%;margin-left:0}
    .topbar-user{display:none}
    .content{padding:25px 20px 40px}
}
@media(max-width:650px){
    .summary{grid-template-columns:1fr}
    .form-grid{grid-template-columns:1fr}
    .field.full{grid-column:auto}
    .topbar-title h1{font-size:21px}
    .heading h2{font-size:25px}
}
</style>
</head>
<body>
<aside class="sidebar">
<div class="brand"><img src="../assets/images/srms-logo.png" alt="SRMS Logo"><div><h1 class="brand-title">SRMS</h1><div class="brand-subtitle">School Administration</div></div></div>
<div class="menu-label">MAIN MENU</div>
<nav class="nav">
<a href="dashboard.php"><span class="nav-icon">⌂</span><span>Dashboard</span></a>
<a href="student_enrollment.php" class="active"><span class="nav-icon">♙</span><span>Students</span></a>
<a href="subscription.php"><span class="nav-icon">▣</span><span>Subscription</span></a>
<a href="payments.php"><span class="nav-icon">◉</span><span>Payments</span></a>
<a href="school_profile.php"><span class="nav-icon">▤</span><span>School Profile</span></a>
<a href="users.php"><span class="nav-icon">♟</span><span>Users</span></a>
<a href="../auth/logout.php" class="logout"><span class="nav-icon">⇥</span><span>Logout</span></a>
</nav>
</aside>
<main class="main">
<header class="topbar">
<div class="topbar-title"><h1>Student Results Management System</h1></div>
<div class="topbar-user"><strong><?php echo e(trim(($_SESSION["first_name"]??"")." ".($_SESSION["middle_name"]??"")." ".($_SESSION["last_name"]??""))); ?></strong><span><?php echo e($_SESSION["role_name"]??"School Administrator"); ?></span></div>
</header>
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
<div class="panel-header">
    <div class="panel-header-row">
        <div>
            <h3>Register &amp; Enroll Student</h3>
            <p>Create a student record and immediately place the student in a class for the active academic year.</p>
        </div>
        <span class="panel-count"><?php echo e($academicYear["year"]); ?></span>
    </div>
</div>
<div class="panel-body">
<form method="post" action="student_enrollment.php">
<input type="hidden" name="csrf_token" value="<?php echo e($csrf); ?>">
<input type="hidden" name="action" value="register_and_enroll">
<div class="form-grid">
    <div class="field">
        <label for="admission_number">Admission Number *</label>
        <input type="text" id="admission_number" name="admission_number" maxlength="50" required>
        <small>The admission number is unique in SRMS.</small>
    </div>
    <div class="field">
        <label for="class_id">Class for <?php echo e($academicYear["year"]); ?> *</label>
        <select id="class_id" name="class_id" required>
            <option value="">Select class</option>
            <?php foreach($classes as $c): ?>
                <option value="<?php echo (int)$c["class_id"]; ?>">
                    <?php echo e($c["class_name"]); ?><?php echo ($c["stream"]!==null&&trim((string)$c["stream"])!=="")?" — ".e($c["stream"]):""; ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="first_name">First Name *</label>
        <input type="text" id="first_name" name="first_name" maxlength="100" required>
    </div>
    <div class="field">
        <label for="middle_name">Middle Name</label>
        <input type="text" id="middle_name" name="middle_name" maxlength="100">
    </div>
    <div class="field">
        <label for="last_name">Last Name *</label>
        <input type="text" id="last_name" name="last_name" maxlength="100" required>
    </div>
    <div class="field">
        <label for="gender">Gender *</label>
        <select id="gender" name="gender" required>
            <option value="">Select gender</option>
            <option value="MALE">Male</option>
            <option value="FEMALE">Female</option>
        </select>
    </div>
    <div class="field">
        <label for="date_of_birth">Date of Birth</label>
        <input type="date" id="date_of_birth" name="date_of_birth">
    </div>
    <div class="field full">
        <button class="btn" type="submit">Register &amp; Enroll Student</button>
    </div>
</div>
<div class="note">The enrollment is recorded as <strong>ACTIVE</strong> for the school's active academic year.</div>
</form>
</div>
</section>
<section class="panel">
<div class="panel-header">
    <div class="panel-header-row">
        <div>
            <h3>Current Student Enrollments</h3>
            <p>Students currently associated with this school.</p>
        </div>
        <span class="panel-count"><?php echo number_format($activeCount); ?> active</span>
    </div>
</div>
<?php if(!$enrollments): ?><div class="empty">No student enrollments have been recorded for this school yet.</div><?php else: ?>
<div class="table-toolbar">
    <div class="search-box">
        <span class="search-icon">⌕</span>
        <input type="search" id="studentSearch" placeholder="Search by student name, admission number or class..." autocomplete="off">
    </div>
</div>
<div class="table-wrap"><table id="enrollmentTable"><thead><tr><th>Student</th><th>Class</th><th>Academic Year</th><th>Status</th></tr></thead><tbody>
<?php foreach($enrollments as $r): ?>
<tr><td><div class="name"><?php echo e(trim($r["first_name"]." ".($r["middle_name"]?$r["middle_name"]." ":"").$r["last_name"])); ?></div><div class="admission"><?php echo e($r["admission_number"]); ?></div></td><td><?php echo e($r["class_name"]); ?><?php echo ($r["stream"]!==null&&trim((string)$r["stream"])!=="")?" — ".e($r["stream"]):""; ?></td><td><?php echo e($r["academic_year"]); ?></td><td><span class="status"><?php echo e($r["enrollment_status"]); ?></span></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
</div>
</section>
</main>
<script>
(function () {
    const search = document.getElementById("studentSearch");
    const table = document.getElementById("enrollmentTable");

    if (!search || !table) return;

    search.addEventListener("input", function () {
        const term = this.value.trim().toLowerCase();

        table.querySelectorAll("tbody tr").forEach(function (row) {
            row.style.display = row.textContent.toLowerCase().includes(term) ? "" : "none";
        });
    });
})();
</script>

</body>
</html>
