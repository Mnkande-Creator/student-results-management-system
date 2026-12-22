<?php



require_once "../config/database.php";

require_once "../includes/auth.php";



if (!is_logged_in()) {

    header("Location: ../auth/login.php");

    exit;

}



if ($_SESSION["role_code"] !== "TEACHER") {

    http_response_code(403);

    die("Access denied.");

}



$user_id = $_SESSION["user_id"];

$first_name = $_SESSION["first_name"];

$last_name = $_SESSION["last_name"];



$examination_id = filter_input(

    INPUT_GET,

    "examination_id",

    FILTER_VALIDATE_INT

);



if (!$examination_id) {

    die("Invalid examination ID.");

}





/*

|--------------------------------------------------------------------------

| Handle result submission

|--------------------------------------------------------------------------

*/



$message = "";

$error = "";



if ($_SERVER["REQUEST_METHOD"] === "POST") {



    $posted_examination_id = filter_input(

        INPUT_POST,

        "examination_id",

        FILTER_VALIDATE_INT

    );



    $action = $_POST["action"] ?? "save";



    if (!$posted_examination_id || $posted_examination_id != $examination_id) {



        $error = "Invalid examination.";



    } else {



        /*

         * ------------------------------------------------------------

         * SAVE RESULTS

         * ------------------------------------------------------------

         */

        if ($action === "save") {



            $marks_data = $_POST["marks"] ?? [];



            if (!is_array($marks_data)) {

                $marks_data = [];

            }



            $saved_count = 0;



            foreach ($marks_data as $student_id => $marks) {



                // Ignore empty marks fields

                if ($marks === "" || $marks === null) {

                    continue;

                }



                if (!is_numeric($marks)) {

                    $error = "Invalid marks entered for one of the students.";

                    break;

                }



                $marks = (float) $marks;



                try {



                    /*

                     * Let the stored procedure perform all business-rule checks:

                     *

                     * - examination exists

                     * - examination is IN_PROGRESS

                     * - teacher is assigned to the class/subject

                     * - student is enrolled

                     * - marks are within the allowed range

                     * - grade is determined from the grading scale

                     */



                    $stmt = $pdo->prepare(

                        "CALL sp_save_result(?, ?, ?, ?)"

                    );



                    $stmt->execute([

                        $examination_id,

                        (int) $student_id,

                        $marks,

                        $user_id

                    ]);



                    // Consume the result set before the next CALL

                    $stmt->fetchAll(PDO::FETCH_ASSOC);

                    $stmt->closeCursor();



                    $saved_count++;



                } catch (PDOException $e) {



                    $error = $e->getMessage();

                    break;

                }

            }



            if ($error === "" && $saved_count > 0) {



                $message = $saved_count . " result(s) saved successfully.";



            } elseif ($error === "" && $saved_count === 0) {



                $message = "No marks were entered.";

            }

        }



        /*

         * ------------------------------------------------------------

         * SUBMIT EXAMINATION

         * ------------------------------------------------------------

         */

        elseif ($action === "submit") {



            try {



                $stmt = $pdo->prepare(

                    "CALL sp_submit_examination(?, ?)"

                );



                $stmt->execute([

                    $examination_id,

                    $user_id

                ]);



                // Consume the procedure result

                $stmt->fetchAll(PDO::FETCH_ASSOC);

                $stmt->closeCursor();



                header("Location: dashboard.php");

exit;



            } catch (PDOException $e) {



                $error = $e->getMessage();

            }

        }



        else {



            $error = "Invalid action.";

        }

    }

}





/*

|--------------------------------------------------------------------------

| Load examination details

|--------------------------------------------------------------------------

*/



$examStmt = $pdo->prepare("

    SELECT

        e.examination_id,

        e.status,

        ep.period_name,

        ep.period_code,

        c.class_id,

        c.class_name,

        s.subject_id,

        s.subject_code,

        s.subject_name,

        e.grading_scale_id,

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



    JOIN teacher_assignments ta

        ON ta.class_id = cs.class_id

       AND ta.subject_id = cs.subject_id



    WHERE e.examination_id = ?

      AND ta.teacher_user_id = ?

      AND ta.assignment_status = 'ACTIVE'

");



$examStmt->execute([

    $examination_id,

    $user_id

]);



$exam = $examStmt->fetch(PDO::FETCH_ASSOC);



if (!$exam) {

    http_response_code(403);

    die("You are not authorized to access this examination.");

}





/*

|--------------------------------------------------------------------------

| Only IN_PROGRESS examinations can receive results

|--------------------------------------------------------------------------

*/



if ($exam["status"] !== "IN_PROGRESS") {

    die(

        "Results cannot be entered because this examination is currently " .

        htmlspecialchars($exam["status"]) . "."

    );

}





/*

|--------------------------------------------------------------------------

| Load examination candidates

|--------------------------------------------------------------------------

*/



$candidateStmt = $pdo->prepare("

    SELECT

        ec.candidate_id,

        ec.student_id,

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



$candidateStmt->execute([$examination_id]);



$candidates = $candidateStmt->fetchAll(PDO::FETCH_ASSOC);



?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Enter Examination Results | SRMS</title>
<style>
:root{--navy:#143754;--blue:#0876d1;--blue-dark:#0667b7;--page:#f5f8fc;--white:#fff;--heading:#233b53;--text:#68788a;--muted:#93a0ae;--border:#dfe7ef;--green:#1d9a5a;--green-soft:#eaf8f0;--red:#d64545;--red-soft:#fff0f0;--gold:#d58b00;--gold-soft:#fff6df}
*{box-sizing:border-box}body{margin:0;font-family:"Poppins","Segoe UI",Arial,sans-serif;background:var(--page);color:var(--text)}a{text-decoration:none}
.sidebar{width:250px;min-height:100vh;position:fixed;left:0;top:0;bottom:0;background:var(--navy);color:#fff;z-index:20}.brand{min-height:80px;display:flex;align-items:center;gap:11px;padding:13px 18px;border-bottom:1px solid rgba(255,255,255,.08)}.brand img{width:52px;height:52px;object-fit:contain}.brand-title{margin:0;color:#fff;font-size:21px;line-height:1.1}.brand-subtitle{margin-top:4px;color:#a9bdd0;font-size:11px}.menu-label{padding:28px 22px 10px;color:#7f9ab1;font-size:10px;font-weight:700;letter-spacing:1px}.nav{padding:0 14px}.nav a{display:flex;align-items:center;gap:12px;min-height:46px;padding:0 13px;margin-bottom:5px;border-radius:8px;color:#c7d4df;font-size:13px;font-weight:600}.nav a:hover,.nav a.active{background:#1979bd;color:#fff}.nav-icon{width:22px;text-align:center;font-size:15px}.nav .logout{margin-top:22px;color:#ffb5b5}
.main{width:calc(100% - 250px);margin-left:250px;min-height:100vh}.topbar{min-height:80px;background:var(--navy);border-bottom:3px solid var(--blue);display:flex;align-items:center;justify-content:space-between;padding:0 20px;color:#fff}.topbar-title{flex:1;text-align:center}.topbar-title h1{margin:0;color:#fff;font-size:28px;line-height:1.15}.topbar-user{min-width:175px;text-align:right}.topbar-user strong{display:block;color:#fff;font-size:14px}.topbar-user span{display:block;margin-top:3px;color:#b7c8d7;font-size:11px}
.content{padding:30px 36px 50px}.page-heading{margin-bottom:22px}.eyebrow{color:var(--blue);font-size:11px;font-weight:700;letter-spacing:1px;text-transform:uppercase}.page-heading h2{margin:6px 0 7px;color:var(--heading);font-size:29px}.page-heading p{margin:0;max-width:900px;color:var(--text);font-size:13px;line-height:1.6}.alert{margin-bottom:20px;padding:13px 16px;border-radius:9px;font-size:12px;line-height:1.5}.alert-success{background:var(--green-soft);border:1px solid #cdebd9;color:#187348}.alert-error{background:var(--red-soft);border:1px solid #f1caca;color:#c23838}.alert-info{background:#edf6ff;border:1px solid #d6e8f8;color:#617991}
.exam-card,.results-card,.info-card{background:var(--white);border:1px solid var(--border);border-radius:12px;overflow:hidden;box-shadow:0 5px 18px rgba(20,55,84,.04)}.exam-card{margin-bottom:20px}.exam-header{padding:20px 22px;border-bottom:1px solid var(--border)}.exam-header h3{margin:0;color:var(--heading);font-size:19px}.exam-header p{margin:6px 0 0;color:var(--muted);font-size:12px;line-height:1.5}.exam-summary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;padding:18px 22px 22px}.summary-item{min-height:78px;padding:14px 15px;background:#f8fafc;border:1px solid #e5ebf1;border-radius:9px}.summary-item .label{display:block;color:var(--muted);font-size:9px;font-weight:700;letter-spacing:.6px;text-transform:uppercase}.summary-item .value{display:block;margin-top:7px;color:var(--heading);font-size:13px;font-weight:700;line-height:1.35}.badge{display:inline-flex;align-items:center;justify-content:center;min-height:25px;padding:4px 9px;border-radius:20px;font-size:10px;font-weight:700}.badge-warning{background:var(--gold-soft);color:var(--gold)}.badge-success{background:var(--green-soft);color:var(--green)}.badge-secondary{background:#eef2f5;color:#7c8996}
.results-card{margin-bottom:20px}.results-header{padding:20px 22px;border-bottom:1px solid var(--border)}.results-header h3{margin:0;color:var(--heading);font-size:18px}.results-header p{margin:5px 0 0;color:var(--muted);font-size:11px}.table-wrap{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse}thead th{padding:13px 15px;background:#f7fafc;color:#7b8998;border-bottom:1px solid var(--border);font-size:9px;font-weight:700;text-align:left;text-transform:uppercase;letter-spacing:.55px;white-space:nowrap}tbody td{padding:13px 15px;color:#586c80;border-bottom:1px solid #edf1f4;font-size:11px;vertical-align:middle}tbody tr:last-child td{border-bottom:0}.exam-number,.student-name{color:var(--heading);font-weight:700}.student-admission{margin-top:3px;color:var(--muted);font-size:9px}.marks-input{width:115px;min-height:38px;padding:0 10px;border:1px solid #d3dee8;border-radius:7px;background:#fff;color:var(--heading);font:inherit;font-size:12px;outline:none}.marks-input:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(8,118,209,.09)}.remarks{color:#596d81}.actions{display:flex;flex-wrap:wrap;gap:9px;padding:18px 22px 20px;border-top:1px solid var(--border);background:#fbfcfd}.btn{min-height:41px;display:inline-flex;align-items:center;justify-content:center;padding:0 16px;border:0;border-radius:8px;font:inherit;font-size:11px;font-weight:700;cursor:pointer}.btn-primary{background:var(--blue);color:#fff}.btn-primary:hover{background:var(--blue-dark)}.btn-success{background:var(--green);color:#fff}.btn-success:hover{background:#17824d}.btn-secondary{background:#e9eef3;color:#526579}.btn-secondary:hover{background:#dde5ec}
.info-card{margin-top:20px}.info-header{padding:19px 22px;border-bottom:1px solid var(--border)}.info-header h3{margin:0;color:var(--heading);font-size:17px}.info-body{padding:18px 22px 20px}.info-list{margin:0;padding-left:19px}.info-list li{margin-bottom:8px;color:#68788a;font-size:11px;line-height:1.55}.info-list li:last-child{margin-bottom:0}.info-list strong{color:var(--heading)}.empty{padding:35px 22px;text-align:center;color:var(--muted);font-size:12px}
@media(max-width:1050px){.exam-summary{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:800px){.sidebar{transform:translateX(-100%)}.main{width:100%;margin-left:0}.topbar-user{display:none}.content{padding:25px 20px 40px}}@media(max-width:600px){.exam-summary{grid-template-columns:1fr}.topbar-title h1{font-size:21px}.page-heading h2{font-size:25px}}

        /* SRMS STANDARD THEME REFINEMENT — presentation only */

        .sidebar { width:250px; background:#143754; border-right:none; }
        .brand { min-height:80px; padding:13px 18px; gap:11px; border-bottom:1px solid rgba(255,255,255,.08); }
        .brand img { width:52px; height:52px; }
        .brand-title { font-size:21px; font-weight:800; }
        .brand-subtitle { color:#a9bdd0; }
        .menu-label { padding:28px 22px 10px; color:#7f9ab1; }
        .nav a { min-height:46px; border-radius:8px; color:#c7d4df; }
        .nav a:hover { background:#153b5d; color:#fff; }
        .nav a.active { background:#1979bd; color:#fff; }
        .sidebar-bottom { margin-top:auto; padding:15px 14px 20px; }
        .sidebar-user { border:0; background:#f7f9fc; }
        .logout-link { display:flex; align-items:center; justify-content:center; min-height:40px; border-radius:8px; background:#fff5f5; color:#b42318; font-size:12px; font-weight:700; }
        .main { width:calc(100% - 250px); margin-left:250px; }
        .topbar { min-height:80px; padding:0 20px; background:#143754; border-bottom:3px solid #0876d1; }
        .topbar-title h1 { font-size:28px; font-weight:700; }
        .topbar-user { min-width:175px; }
        .topbar-user strong { font-size:14px; }
        .topbar-user span { color:#b7c8d7; }
        .content { max-width:1500px; padding:30px 32px 50px; }
        .exam-card,.results-card,.info-card { box-shadow:0 7px 22px rgba(20,55,84,.06); }
        .exam-header h3,.results-header h3,.info-header h3,.summary-item .value,.student-name,.exam-number { color:#233b53; }
        .exam-header p,.results-header p { color:#93a0ae; }
        .summary-item { background:#f8fafc; border-color:#e5ebf1; }
        .results-card table { min-width:850px; }
        .results-card tbody tr:hover { background:#fbfdff; }
        .marks-input { transition:border-color .2s ease, box-shadow .2s ease; }
        .marks-input:hover { border-color:#b9c9d8; }
        .actions { background:#fbfcfd; }
        @media(max-width:800px) {
            .sidebar { transform:translateX(-100%); }
            .main { width:100%; margin-left:0; }
        }

</style>
</head>
<body>
<div class="app">
<aside class="sidebar">
<div class="brand">
    <img src="../assets/images/srms-logo.png" alt="SRMS Logo">
    <div><h1 class="brand-title">SRMS</h1><div class="brand-subtitle">Teacher Portal</div></div>
</div>
<div class="menu-label">MAIN MENU</div>
<nav class="nav">
    <a href="dashboard.php"><span class="nav-icon">⌂</span><span>Dashboard</span></a>
    <a href="dashboard.php#assigned-classes"><span class="nav-icon">▦</span><span>Assigned Classes</span></a>
    <a href="dashboard.php#enter-results" class="active"><span class="nav-icon">✎</span><span>Enter Results</span></a>
    <a href="dashboard.php#view-results"><span class="nav-icon">▤</span><span>View Results</span></a>
</nav>
<div class="sidebar-bottom">
    <div class="sidebar-user">
        <strong><?php echo htmlspecialchars(trim($first_name . " " . $last_name)); ?></strong>
        <span>Teacher</span>
    </div>
    <a href="../auth/logout.php" class="logout-link">Logout</a>
</div>
</aside>
<main class="main">
<header class="topbar">
<div class="topbar-title"><h1>Student Results Management System</h1></div>
<div class="topbar-user"><strong><?php echo htmlspecialchars(trim($first_name . " " . $last_name)); ?></strong><span>Teacher</span></div>
</header>
<section class="content">
<div class="page-heading">
<div class="eyebrow">Teacher Workspace</div>
<h2>Enter Examination Results</h2>
<p>Enter marks for the students registered for this examination. Grades and remarks are assigned automatically according to the examination grading scale.</p>
</div>
<?php if ($message !== ""): ?><div class="alert alert-success"><strong><?php echo htmlspecialchars($message); ?></strong></div><?php endif; ?>
<?php if ($error !== ""): ?><div class="alert alert-error"><strong>Error:</strong> <?php echo htmlspecialchars($error); ?></div><?php endif; ?>

<section class="exam-card">
<div class="exam-header"><h3><?php echo htmlspecialchars($exam["period_name"]); ?></h3><p>Examination details and current status.</p></div>
<div class="exam-summary">
<div class="summary-item"><span class="label">Class</span><span class="value"><?php echo htmlspecialchars($exam["class_name"]); ?></span></div>
<div class="summary-item"><span class="label">Subject</span><span class="value"><?php echo htmlspecialchars($exam["subject_code"] . " - " . $exam["subject_name"]); ?></span></div>
<div class="summary-item"><span class="label">Maximum Marks</span><span class="value"><?php echo htmlspecialchars($exam["maximum_marks"]); ?></span></div>
<div class="summary-item"><span class="label">Status</span><span class="value"><span class="badge badge-warning">In Progress</span></span></div>
</div>
</section>

<section class="results-card">
<div class="results-header"><div><h3>Student Results</h3><p>Enter marks for each candidate. Grades and remarks are assigned automatically by the system.</p></div></div>
<?php if (count($candidates) > 0): ?>
<form method="POST">
<input type="hidden" name="examination_id" value="<?php echo htmlspecialchars($examination_id); ?>">
<div class="table-wrap">
<table>
<thead><tr><th>Exam No.</th><th>Admission No.</th><th>Student Name</th><th>Marks</th><th>Grade</th><th>Remarks</th></tr></thead>
<tbody>
<?php foreach ($candidates as $candidate): ?>
<tr>
<td><span class="exam-number"><?php echo htmlspecialchars($candidate["examination_number"]); ?></span></td>
<td><?php echo htmlspecialchars($candidate["admission_number"]); ?></td>
<td><div class="student-name"><?php echo htmlspecialchars($candidate["student_name"]); ?></div><div class="student-admission"><?php echo htmlspecialchars($candidate["admission_number"]); ?></div></td>
<td><input class="marks-input" type="number" name="marks[<?php echo $candidate["student_id"]; ?>]" value="<?php echo $candidate["marks"] !== null ? htmlspecialchars($candidate["marks"]) : ""; ?>" min="0" max="<?php echo htmlspecialchars($exam["maximum_marks"]); ?>" step="0.01" placeholder="Enter marks" required></td>
<td><?php if ($candidate["grade"] !== null): ?><span class="badge badge-success"><?php echo htmlspecialchars($candidate["grade"]); ?></span><?php else: ?><span class="badge badge-secondary">-</span><?php endif; ?></td>
<td><span class="remarks"><?php echo $candidate["remarks"] !== null ? htmlspecialchars($candidate["remarks"]) : "-"; ?></span></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<div class="actions">
<button type="submit" name="action" value="save" class="btn btn-primary">Save Results</button>
<button type="submit" name="action" value="submit" class="btn btn-success" onclick="return confirm('Are you sure you want to submit this examination? You will not be able to edit the results after submission.');">Submit Examination</button>
<a href="dashboard.php" class="btn btn-secondary">Back to Dashboard</a>
</div>
</form>
<?php else: ?><div class="empty">No candidates have been registered for this examination.</div><?php endif; ?>
</section>

<section class="info-card">
<div class="info-header"><h3>Important Information</h3></div>
<div class="info-body">
<ul class="info-list">
<li>Enter marks between <strong>0</strong> and <strong><?php echo htmlspecialchars($exam["maximum_marks"]); ?></strong>.</li>
<li>Click <strong>Save Results</strong> to save the entered marks.</li>
<li>Grades and remarks are determined automatically according to the examination grading scale.</li>
<li>Review all marks carefully before submitting the examination.</li>
<li>Once submitted, the examination can no longer be edited by the teacher.</li>
</ul>
</div>
</section>
</section>
</main>
</div>
</body>
</html>
