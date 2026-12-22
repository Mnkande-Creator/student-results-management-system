<?php

declare(strict_types=1);



require_once "../config/database.php";

require_once "../includes/auth.php";



if (!is_logged_in()) {

    header("Location: ../auth/login.php");

    exit;

}



if (($_SESSION["role_code"] ?? "") !== "SYSTEM_ADMIN") {

    http_response_code(403);

    die("Access denied.");

}

$embedded = (($_GET["embedded"] ?? "") === "1");

if (!$embedded) {
    header("Location: system_administration.php?page=schools");
    exit;
}



function e(mixed $value): string

{

    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");

}



if (empty($_SESSION["csrf_school_management"])) {

    $_SESSION["csrf_school_management"] = bin2hex(random_bytes(32));

}



$csrfToken = $_SESSION["csrf_school_management"];

$errors = [];

$success = null;



$schoolCode = "";

$schoolName = "";

$schoolType = "GOVERNMENT";

$regionId = 0;

$districtId = 0;

$departmentId = 0;



/*

|--------------------------------------------------------------------------

| Register a new school

|--------------------------------------------------------------------------

*/

if ($_SERVER["REQUEST_METHOD"] === "POST") {



    $postedToken = $_POST["csrf_token"] ?? "";



    $schoolCode = strtoupper(trim((string)($_POST["school_code"] ?? "")));

    $schoolName = trim((string)($_POST["school_name"] ?? ""));

    $schoolType = strtoupper(trim((string)($_POST["school_type"] ?? "")));

    $regionId = (int)($_POST["region_id"] ?? 0);

    $districtId = (int)($_POST["district_id"] ?? 0);

    $departmentId = (int)($_POST["department_id"] ?? 0);



    if (!hash_equals($csrfToken, $postedToken)) {

        $errors[] = "Your session security token is invalid. Please refresh the page and try again.";

    }



    if ($schoolCode === "") {

        $errors[] = "School code is required.";

    } elseif (strlen($schoolCode) > 30) {

        $errors[] = "School code must not exceed 30 characters.";

    } elseif (!preg_match('/^[A-Z0-9._-]+$/', $schoolCode)) {

        $errors[] = "School code may contain only letters, numbers, dots, underscores, and hyphens.";

    }



    if ($schoolName === "") {

        $errors[] = "School name is required.";

    } elseif (mb_strlen($schoolName) > 150) {

        $errors[] = "School name must not exceed 150 characters.";

    }



    if (!in_array($schoolType, ["GOVERNMENT", "PRIVATE"], true)) {

        $errors[] = "Please select a valid school type.";

    }



    if ($regionId <= 0) {

        $errors[] = "Please select a region.";

    }



    if ($districtId <= 0) {

        $errors[] = "Please select a district.";

    }



    if ($departmentId <= 0) {

        $errors[] = "Please select an education department.";

    }



        if (!$errors) {

        try {



            /*

            |--------------------------------------------------------------------------

            | Verify the selected region, district and education department

            |--------------------------------------------------------------------------

            */

            $scopeCheck = $pdo->prepare("

                SELECT

                    r.region_id,

                    d.district_id,

                    ed.department_id,

                    ed.department_type,

                    ed.department_name

                FROM education_departments ed

                INNER JOIN districts d

                    ON d.district_id = ed.district_id

                INNER JOIN regions r

                    ON r.region_id = d.region_id

                WHERE r.region_id = ?

                  AND d.district_id = ?

                  AND ed.department_id = ?

                LIMIT 1

            ");



            $scopeCheck->execute([

                $regionId,

                $districtId,

                $departmentId

            ]);



            $scope = $scopeCheck->fetch(PDO::FETCH_ASSOC);



            if (!$scope) {

                $errors[] =

                    "The selected region, district and education department combination is invalid.";

            }



            /*

            |--------------------------------------------------------------------------

            | Check duplicate school code

            |--------------------------------------------------------------------------

            */

            if (!$errors) {



                $duplicateCheck = $pdo->prepare("

                    SELECT school_id

                    FROM schools

                    WHERE school_code = ?

                    LIMIT 1

                ");



                $duplicateCheck->execute([$schoolCode]);



                if ($duplicateCheck->fetch(PDO::FETCH_ASSOC)) {

                    $errors[] =

                        "A school with this school code already exists.";

                }

            }



            /*

            |--------------------------------------------------------------------------

            | Create school and automatically provision academic structure

            |--------------------------------------------------------------------------

            */

            if (!$errors) {



                $pdo->beginTransaction();



                try {



                    /*

                    |--------------------------------------------------------------------------

                    | 1. Create the school

                    |--------------------------------------------------------------------------

                    */

                    $insert = $pdo->prepare("

                        INSERT INTO schools

                            (department_id, school_code, school_name, school_type)

                        VALUES

                            (?, ?, ?, ?)

                    ");



                    $insert->execute([

                        $departmentId,

                        $schoolCode,

                        $schoolName,

                        $schoolType

                    ]);



                    $newSchoolId = (int)$pdo->lastInsertId();



                    /*

                    |--------------------------------------------------------------------------

                    | 2. Find the active academic year

                    |--------------------------------------------------------------------------

                    */

                    $academicYearStmt = $pdo->query("

                        SELECT

                            academic_year_id,

                            year

                        FROM academic_years

                        WHERE status = 'ACTIVE'

                        ORDER BY academic_year_id DESC

                        LIMIT 1

                    ");



                    $academicYear = $academicYearStmt->fetch(PDO::FETCH_ASSOC);



                    if (!$academicYear) {

                        throw new RuntimeException(

                            "No active academic year is configured."

                        );

                    }



                    $academicYearId = (int)$academicYear["academic_year_id"];



                    /*

                    |--------------------------------------------------------------------------

                    | 3. Determine the school's department type

                    |--------------------------------------------------------------------------

                    */

                    $departmentType = strtoupper(

                        trim((string)$scope["department_type"])

                    );



                    if (!in_array(

                        $departmentType,

                        ["PRIMARY", "SECONDARY"],

                        true

                    )) {

                        throw new RuntimeException(

                            "The selected education department has an invalid department type."

                        );

                    }



                    /*

                    |--------------------------------------------------------------------------

                    | 4. Automatically create the school's classes

                    |--------------------------------------------------------------------------

                    |

                    | PRIMARY:

                    |   Standard I - VII

                    |

                    | SECONDARY:

                    |   Form I - VI

                    |

                    */

                    $classInsert = $pdo->prepare("

                        INSERT INTO classes (

                            school_id,

                            academic_year_id,

                            class_name,

                            level_number,

                            stream

                        )

                        SELECT

                            ?,

                            ?,

                            act.class_name,

                            act.level_number,

                            NULL

                        FROM academic_class_templates act

                        WHERE act.department_type = ?

                          AND act.is_active = 1

                        ORDER BY act.level_number

                    ");



                    $classInsert->execute([

                        $newSchoolId,

                        $academicYearId,

                        $departmentType

                    ]);



                    $classCount = $classInsert->rowCount();



                    /*

                    |--------------------------------------------------------------------------

                    | Make sure the expected academic structure exists

                    |--------------------------------------------------------------------------

                    */

                    $expectedClassCount =

                        $departmentType === "PRIMARY" ? 7 : 6;



                    if ($classCount !== $expectedClassCount) {

                        throw new RuntimeException(

                            "The school's academic classes could not be provisioned correctly."

                        );

                    }



                    /*

                    |--------------------------------------------------------------------------

                    | 5. Automatically attach department subjects to classes

                    |--------------------------------------------------------------------------

                    |

                    | Every class initially receives all active subjects belonging

                    | to the school's department catalogue.

                    |

                    */

                    $subjectInsert = $pdo->prepare("

                        INSERT INTO class_subjects (

                            class_id,

                            subject_id

                        )

                        SELECT

                            c.class_id,

                            ds.subject_id

                        FROM classes c

                        INNER JOIN department_subjects ds

                            ON ds.department_type = ?

                           AND ds.is_active = 1

                        WHERE c.school_id = ?

                          AND c.academic_year_id = ?

                        ON DUPLICATE KEY UPDATE

                            class_subject_id = class_subject_id

                    ");



                    $subjectInsert->execute([

                        $departmentType,

                        $newSchoolId,

                        $academicYearId

                    ]);



                    /*

                    |--------------------------------------------------------------------------

                    | 6. Verify that subjects were provisioned

                    |--------------------------------------------------------------------------

                    */

                    $verifySubjects = $pdo->prepare("

                        SELECT COUNT(*)

                        FROM class_subjects cs

                        INNER JOIN classes c

                            ON c.class_id = cs.class_id

                        WHERE c.school_id = ?

                          AND c.academic_year_id = ?

                    ");



                    $verifySubjects->execute([

                        $newSchoolId,

                        $academicYearId

                    ]);



                    $classSubjectCount =

                        (int)$verifySubjects->fetchColumn();



                    if ($classSubjectCount <= 0) {

                        throw new RuntimeException(

                            "No subjects were provisioned for the school's classes."

                        );

                    }



                    /*

                    |--------------------------------------------------------------------------

                    | 7. Commit everything

                    |--------------------------------------------------------------------------

                    */

                    $pdo->commit();



                    $success =

                        "School registered successfully. " .

                        $classCount . " classes and " .

                        $classSubjectCount . " class-subject combinations " .

                        "were automatically provisioned for the " .

                        $academicYear["year"] . " academic year. " .

                        "School ID: " . $newSchoolId . ".";



                    /*

                    |--------------------------------------------------------------------------

                    | Reset form

                    |--------------------------------------------------------------------------

                    */

                    $schoolCode = "";

                    $schoolName = "";

                    $schoolType = "GOVERNMENT";

                    $regionId = 0;

                    $districtId = 0;

                    $departmentId = 0;



                } catch (Throwable $exception) {



                    if ($pdo->inTransaction()) {

                        $pdo->rollBack();

                    }



                    throw $exception;

                }

            }



        } catch (PDOException $exception) {



            if ($pdo->inTransaction()) {

                $pdo->rollBack();

            }



            if ((string)$exception->getCode() === "23000") {

                $errors[] =

                    "The school could not be registered because the school code already exists, " .

                    "the selected department is invalid, or the academic structure conflicts " .

                    "with existing data.";

            } else {

                $errors[] =

                    "The school could not be registered. " .

                    "Please check the database connection and try again.";

            }



        } catch (Throwable $exception) {



            if ($pdo->inTransaction()) {

                $pdo->rollBack();

            }



            $errors[] =

                "The school could not be registered: " .

                $exception->getMessage();

        }

    }

    }



/*

|--------------------------------------------------------------------------

| Regions, districts and education departments

|--------------------------------------------------------------------------

*/

$regions = [];

$districts = [];

$departments = [];



try {

    $regionStmt = $pdo->query("

        SELECT region_id, region_code, region_name

        FROM regions

        ORDER BY region_name

    ");

    $regions = $regionStmt->fetchAll(PDO::FETCH_ASSOC);



    $districtStmt = $pdo->query("

        SELECT district_id, region_id, district_code, district_name

        FROM districts

        ORDER BY district_name

    ");

    $districts = $districtStmt->fetchAll(PDO::FETCH_ASSOC);



    $departmentStmt = $pdo->query("

        SELECT

            ed.department_id,

            ed.district_id,

            ed.department_type,

            ed.department_name

        FROM education_departments ed

        ORDER BY ed.department_type, ed.department_name

    ");

    $departments = $departmentStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    $errors[] = "Regions, districts or education departments could not be loaded.";

}



/*

|--------------------------------------------------------------------------

| Registered schools

|--------------------------------------------------------------------------

*/

$schools = [];



try {

    $schoolStmt = $pdo->query("

        SELECT

            sch.school_id,

            sch.school_code,

            sch.school_name,

            sch.school_type,

            sch.created_at,

            ed.department_name,

            d.district_name,

            r.region_name

        FROM schools sch

        INNER JOIN education_departments ed

            ON ed.department_id = sch.department_id

        INNER JOIN districts d

            ON d.district_id = ed.district_id

        INNER JOIN regions r

            ON r.region_id = d.region_id

        ORDER BY sch.school_id DESC

    ");

    $schools = $schoolStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    $errors[] = "Registered schools could not be loaded.";

}



?>
<?php if ($embedded): ?>
<style data-srms-module-style>


        :root{

            --blue:#0876d1;

            --blue-dark:#0667b7;

            --blue-soft:#edf6ff;

            --green:#17824b;

            --green-soft:#eaf8f0;

            --warning:#b46b00;

            --warning-soft:#fff4df;

            --navy:#102337;

            --heading:#243b53;

            --text:#687385;

            --muted:#98a2b1;

            --white:#ffffff;

            --page:#f5f8fb;

            --border:#e1e8ef;

            --shadow:0 8px 25px rgba(28,61,88,.07);

        }



        *{box-sizing:border-box;margin:0;padding:0;}



        body{

            min-height:100vh;

            font-family:"Poppins","Segoe UI",Arial,Helvetica,sans-serif;

            background:var(--page);

            color:var(--text);

        }



        a{text-decoration:none;color:inherit;}



        .admin-page{

            min-height:100vh;

            display:flex;

        }



        .sidebar{

            width:250px;

            min-height:100vh;

            position:fixed;

            left:0;

            top:0;

            bottom:0;

            background:var(--navy);

            z-index:20;

            display:flex;

            flex-direction:column;

        }



        .brand{

            min-height:80px;

            display:flex;

            align-items:center;

            gap:10px;

            padding:12px 18px;

            border-bottom:1px solid rgba(255,255,255,.08);

        }



        .brand img{

            width:52px;

            height:52px;

            object-fit:contain;

            flex-shrink:0;

        }



        .brand-title{

            color:#fff;

            font-size:20px;

            font-weight:700;

            line-height:1.1;

        }



        .brand-subtitle{

            color:#a9bdd0;

            font-size:11px;

            margin-top:4px;

        }



        .menu-label{

            padding:22px 18px 10px;

            color:#6f8ba3;

            font-size:10px;

            font-weight:700;

            letter-spacing:1px;

        }



        .nav{

            display:flex;

            flex-direction:column;

            gap:5px;

            padding:0 10px;

        }



        .nav a{

            min-height:44px;

            display:flex;

            align-items:center;

            gap:10px;

            padding:0 10px;

            border-radius:7px;

            color:#c5d2df;

            font-size:12px;

            transition:.15s ease;

        }



        .nav a:hover{

            background:rgba(8,118,209,.14);

            color:#fff;

        }



        .nav a.active{

            background:rgba(8,118,209,.25);

            color:#fff;

        }



        .nav-icon{

            width:20px;

            text-align:center;

            font-size:15px;

        }



        .nav .logout{

            margin-top:12px;

            color:#aebdca;

        }



        .main{

            width:calc(100% - 250px);

            margin-left:250px;

            min-height:100vh;

        }



        .topbar{

            min-height:80px;

            background:var(--navy);

            border-bottom:1px solid rgba(255,255,255,.08);

            display:flex;

            align-items:center;

            justify-content:center;

            padding:0 20px;

            position:relative;

        }



        .topbar-title{

            text-align:center;

        }



        .topbar-title h1{

            color:#fff;

            font-size:21px;

            font-weight:600;

            letter-spacing:.1px;

        }



        .topbar-title p{

            color:#a9bdd0;

            font-size:11px;

            margin-top:4px;

        }



        .topbar-user{

            position:absolute;

            right:20px;

            top:50%;

            transform:translateY(-50%);

            display:flex;

            flex-direction:column;

            align-items:flex-end;

            gap:3px;

        }



        .topbar-user strong{

            color:#fff;

            font-size:12px;

            font-weight:600;

        }



        .topbar-user span{

            color:#a9bdd0;

            font-size:10px;

        }



        .content{

            padding:30px 30px 45px;

        }



        .heading{

            margin:0 auto 24px;

            text-align:center;

            max-width:900px;

        }



        .heading h2{

            color:var(--heading);

            font-size:27px;

            font-weight:600;

        }



        .heading p{

            margin-top:6px;

            color:var(--text);

            font-size:12px;

        }



        .alert{

            border-radius:9px;

            padding:13px 15px;

            margin-bottom:18px;

            font-size:12px;

            line-height:1.5;

        }



        .alert-success{

            background:var(--green-soft);

            border:1px solid #cdebd9;

            color:#16663e;

        }



        .alert-error{

            background:#fff0f0;

            border:1px solid #f1d0d0;

            color:#9d3030;

        }



        .grid{

            display:grid;

            grid-template-columns:minmax(330px, 420px) minmax(0, 1fr);

            gap:22px;

            align-items:start;

        }



        .panel{

            background:#fff;

            border:1px solid var(--border);

            border-radius:10px;

            box-shadow:var(--shadow);

            overflow:hidden;

        }



        .panel-header{

            padding:19px 21px;

            border-bottom:1px solid var(--border);

        }



        .panel-header h3{

            color:var(--heading);

            font-size:15px;

            font-weight:600;

        }



        .panel-header p{

            margin-top:4px;

            color:var(--muted);

            font-size:11px;

            line-height:1.5;

        }



        .panel-body{

            padding:21px;

        }



        .field{

            margin-bottom:17px;

        }



        .field:last-child{margin-bottom:0;}



        .field label{

            display:block;

            margin-bottom:7px;

            color:#526273;

            font-size:11px;

            font-weight:600;

        }



        .field input,

        .field select{

            width:100%;

            height:43px;

            border:1px solid #d6e0e8;

            border-radius:7px;

            padding:0 10px;

            background:#fff;

            color:#425466;

            font-size:12px;

            outline:none;

            transition:border-color .15s ease, box-shadow .15s ease;

        }



        .field input:focus,

        .field select:focus{

            border-color:var(--blue);

            box-shadow:0 0 0 3px rgba(8,118,209,.09);

        }



        .field small{

            display:block;

            margin-top:5px;

            color:#9aa6b2;

            font-size:10px;

            line-height:1.45;

        }



        .btn{

            width:100%;

            height:44px;

            border:0;

            border-radius:7px;

            background:var(--blue);

            color:#fff;

            font-size:12px;

            font-weight:600;

            cursor:pointer;

            transition:.15s ease;

        }



        .btn:hover{background:var(--blue-dark);}



        .table-wrap{overflow-x:auto;}



        table{

            width:100%;

            border-collapse:collapse;

            min-width:700px;

        }



        th{

            background:#f7f9fb;

            color:#718096;

            font-size:10px;

            font-weight:700;

            text-transform:uppercase;

            letter-spacing:.3px;

            text-align:left;

            padding:12px 15px;

            border-bottom:1px solid var(--border);

        }



        td{

            color:#536273;

            font-size:11px;

            padding:13px 15px;

            border-bottom:1px solid #edf1f5;

            vertical-align:middle;

        }



        tr:last-child td{border-bottom:0;}



        .school-name{

            color:var(--heading);

            font-weight:600;

        }



        .badge{

            display:inline-flex;

            align-items:center;

            padding:4px 8px;

            border-radius:999px;

            font-size:9px;

            font-weight:700;

            letter-spacing:.2px;

        }



        .badge-government{

            background:var(--blue-soft);

            color:#0868b5;

        }



        .badge-private{

            background:#f2eefc;

            color:#6b4ca1;

        }



        .empty{

            padding:35px 20px;

            text-align:center;

            color:#9aa6b2;

            font-size:11px;

        }



        .security-note{

            margin-top:20px;

            padding:15px 17px;

            background:#edf6ff;

            border:1px solid #d5e8f8;

            border-radius:10px;

            color:#60778d;

            font-size:11px;

            line-height:1.6;

        }



        .security-note strong{color:var(--blue);}



        @media(max-width:1050px){

            .grid{grid-template-columns:1fr;}

        }



        @media(max-width:900px){

            .sidebar{width:250px;}

            .main{width:calc(100% - 250px);margin-left:250px;}

            .topbar,.content{padding-left:22px;padding-right:22px;}

        }



        @media(max-width:650px){

            .admin-page{display:block;}

            .sidebar{position:relative;width:100%;min-height:auto;}

            .main{width:100%;margin-left:0;}

            .topbar{min-height:85px;padding:16px 20px;}

            .topbar-title h1{font-size:18px;}

            .topbar-user{display:none;}

            .grid{grid-template-columns:1fr;}

        }

    
</style>




            <div class="heading">

                <h2>School Management</h2>

                <p>Register and manage schools connected to the Student Results Management System.</p>

            </div>



            <?php if ($success !== null): ?>

                <div class="alert alert-success">

                    <?php echo e($success); ?>

                </div>

            <?php endif; ?>



            <?php if ($errors): ?>

                <div class="alert alert-error">

                    <?php foreach ($errors as $error): ?>

                        <div><?php echo e($error); ?></div>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>



            <div class="grid">



                <section class="panel">

                    <div class="panel-header">

                        <h3>Register New School</h3>

                        <p>Create a school record so it can participate in the SRMS testing and administration workflow.</p>

                    </div>



                    <div class="panel-body">

                        <form method="post" action="system_administration.php" autocomplete="off">



                            <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">

<input type="hidden" name="admin_page" value="schools">

                            <input type="hidden" name="admin_page" value="schools">



                            <div class="field">

                                <label for="region_id">Region</label>

                                <select id="region_id" name="region_id" required>

                                    <option value="">Select region</option>

                                    <?php foreach ($regions as $region): ?>

                                        <option

                                            value="<?php echo (int)$region["region_id"]; ?>"

                                            <?php echo $regionId === (int)$region["region_id"] ? "selected" : ""; ?>

                                        >

                                            <?php echo e($region["region_name"]); ?>

                                        </option>

                                    <?php endforeach; ?>

                                </select>

                            </div>



                            <div class="field">

                                <label for="district_id">District</label>

                                <select id="district_id" name="district_id" required>

                                    <option value="">Select district</option>

                                    <?php foreach ($districts as $district): ?>

                                        <option

                                            value="<?php echo (int)$district["district_id"]; ?>"

                                            data-region-id="<?php echo (int)$district["region_id"]; ?>"

                                            <?php echo $districtId === (int)$district["district_id"] ? "selected" : ""; ?>

                                        >

                                            <?php echo e($district["district_name"]); ?>

                                        </option>

                                    <?php endforeach; ?>

                                </select>

                            </div>



                            <div class="field">

                                <label for="department_id">Education Department</label>

                                <select id="department_id" name="department_id" required>

                                    <option value="">Select education department</option>

                                    <?php foreach ($departments as $department): ?>

                                        <option

                                            value="<?php echo (int)$department["department_id"]; ?>"

                                            data-district-id="<?php echo (int)$department["district_id"]; ?>"

                                            <?php echo $departmentId === (int)$department["department_id"] ? "selected" : ""; ?>

                                        >

                                            <?php echo e($department["department_name"]); ?>

                                        </option>

                                    <?php endforeach; ?>

                                </select>

                            </div>



                            <div class="field">

                                <label for="school_code">School Code</label>

                                <input

                                    type="text"

                                    id="school_code"

                                    name="school_code"

                                    maxlength="30"

                                    value="<?php echo e($schoolCode); ?>"

                                    placeholder="e.g. SCH002"

                                    required

                                >

                                <small>Must be unique. Maximum 30 characters.</small>

                            </div>



                            <div class="field">

                                <label for="school_name">School Name</label>

                                <input

                                    type="text"

                                    id="school_name"

                                    name="school_name"

                                    maxlength="150"

                                    value="<?php echo e($schoolName); ?>"

                                    placeholder="Enter school name"

                                    required

                                >

                            </div>



                            <div class="field">

                                <label for="school_type">School Type</label>

                                <select id="school_type" name="school_type" required>

                                    <option value="GOVERNMENT" <?php echo $schoolType === "GOVERNMENT" ? "selected" : ""; ?>>Government</option>

                                    <option value="PRIVATE" <?php echo $schoolType === "PRIVATE" ? "selected" : ""; ?>>Private</option>

                                </select>

                            </div>



                            <button type="submit" class="btn">Register School</button>

                        </form>

                    </div>

                </section>



                <section class="panel">

                    <div class="panel-header">

                        <h3>Registered Schools</h3>

                        <p><?php echo count($schools); ?> school<?php echo count($schools) === 1 ? "" : "s"; ?> currently registered in the system.</p>

                    </div>



                    <?php if (!$schools): ?>

                        <div class="empty">No schools have been registered yet.</div>

                    <?php else: ?>

                        <div class="table-wrap">

                            <table>

                                <thead>

                                    <tr>

                                        <th>Code</th>

                                        <th>School Name</th>

                                        <th>Type</th>

                                        <th>Region</th>

                                        <th>District</th>

                                        <th>Education Department</th>

                                        <th>Registered</th>

                                    </tr>

                                </thead>

                                <tbody>

                                    <?php foreach ($schools as $school): ?>

                                        <tr>

                                            <td><?php echo e($school["school_code"]); ?></td>

                                            <td class="school-name"><?php echo e($school["school_name"]); ?></td>

                                            <td>

                                                <?php if ($school["school_type"] === "PRIVATE"): ?>

                                                    <span class="badge badge-private">PRIVATE</span>

                                                <?php else: ?>

                                                    <span class="badge badge-government">GOVERNMENT</span>

                                                <?php endif; ?>

                                            </td>

                                            <td><?php echo e($school["region_name"]); ?></td>

                                            <td><?php echo e($school["district_name"]); ?></td>

                                            <td><?php echo e($school["department_name"]); ?></td>

                                            <td><?php echo e(date("d M Y", strtotime((string)$school["created_at"]))); ?></td>

                                        </tr>

                                    <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php endif; ?>

                </section>



            </div>



            <div class="security-note">

    <strong>System Administration:</strong>

    When a school is registered, its academic structure is automatically

    provisioned according to the selected education department and active

    academic year. Primary schools receive Standard I–VII, while Secondary

    schools receive Form I–VI together with the subjects configured for their

    department.

</div>



        
<script data-srms-module-script>


(function () {

    const regionSelect = document.getElementById("region_id");

    const districtSelect = document.getElementById("district_id");

    const departmentSelect = document.getElementById("department_id");



    if (!regionSelect || !districtSelect || !departmentSelect) {

        return;

    }



    const districtOptions = Array.from(districtSelect.options).map(option => ({

        value: option.value,

        text: option.text,

        regionId: option.dataset.regionId || ""

    }));



    const departmentOptions = Array.from(departmentSelect.options).map(option => ({

        value: option.value,

        text: option.text,

        districtId: option.dataset.districtId || ""

    }));



    function filterDistricts(resetSelection) {

        const regionId = regionSelect.value;

        const selectedDistrict = resetSelection ? "" : districtSelect.value;



        districtSelect.innerHTML = "";

        const placeholder = document.createElement("option");

        placeholder.value = "";

        placeholder.textContent = regionId ? "Select district" : "Select region first";

        districtSelect.appendChild(placeholder);



        districtOptions.forEach(option => {

            if (option.value && option.regionId === regionId) {

                const el = document.createElement("option");

                el.value = option.value;

                el.textContent = option.text;

                el.dataset.regionId = option.regionId;

                if (!resetSelection && option.value === selectedDistrict) {

                    el.selected = true;

                }

                districtSelect.appendChild(el);

            }

        });



        filterDepartments(resetSelection);

    }



    function filterDepartments(resetSelection) {

        const districtId = districtSelect.value;

        const selectedDepartment = resetSelection ? "" : departmentSelect.value;



        departmentSelect.innerHTML = "";

        const placeholder = document.createElement("option");

        placeholder.value = "";

        placeholder.textContent = districtId ? "Select education department" : "Select district first";

        departmentSelect.appendChild(placeholder);



        departmentOptions.forEach(option => {

            if (option.value && option.districtId === districtId) {

                const el = document.createElement("option");

                el.value = option.value;

                el.textContent = option.text;

                el.dataset.districtId = option.districtId;

                if (!resetSelection && option.value === selectedDepartment) {

                    el.selected = true;

                }

                departmentSelect.appendChild(el);

            }

        });

    }



    regionSelect.addEventListener("change", function () {

        filterDistricts(true);

    });



    districtSelect.addEventListener("change", function () {

        filterDepartments(true);

    });



    // Preserve selected values after a validation error.

    filterDistricts(false);

})();


</script>
<?php else: ?>


<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>School Management | SRMS</title>



    <style>

        :root{

            --blue:#0876d1;

            --blue-dark:#0667b7;

            --blue-soft:#edf6ff;

            --green:#17824b;

            --green-soft:#eaf8f0;

            --warning:#b46b00;

            --warning-soft:#fff4df;

            --navy:#102337;

            --heading:#243b53;

            --text:#687385;

            --muted:#98a2b1;

            --white:#ffffff;

            --page:#f5f8fb;

            --border:#e1e8ef;

            --shadow:0 8px 25px rgba(28,61,88,.07);

        }



        *{box-sizing:border-box;margin:0;padding:0;}



        body{

            min-height:100vh;

            font-family:"Poppins","Segoe UI",Arial,Helvetica,sans-serif;

            background:var(--page);

            color:var(--text);

        }



        a{text-decoration:none;color:inherit;}



        .admin-page{

            min-height:100vh;

            display:flex;

        }



        .sidebar{

            width:250px;

            min-height:100vh;

            position:fixed;

            left:0;

            top:0;

            bottom:0;

            background:var(--navy);

            z-index:20;

            display:flex;

            flex-direction:column;

        }



        .brand{

            min-height:80px;

            display:flex;

            align-items:center;

            gap:10px;

            padding:12px 18px;

            border-bottom:1px solid rgba(255,255,255,.08);

        }



        .brand img{

            width:52px;

            height:52px;

            object-fit:contain;

            flex-shrink:0;

        }



        .brand-title{

            color:#fff;

            font-size:20px;

            font-weight:700;

            line-height:1.1;

        }



        .brand-subtitle{

            color:#a9bdd0;

            font-size:11px;

            margin-top:4px;

        }



        .menu-label{

            padding:22px 18px 10px;

            color:#6f8ba3;

            font-size:10px;

            font-weight:700;

            letter-spacing:1px;

        }



        .nav{

            display:flex;

            flex-direction:column;

            gap:5px;

            padding:0 10px;

        }



        .nav a{

            min-height:44px;

            display:flex;

            align-items:center;

            gap:10px;

            padding:0 10px;

            border-radius:7px;

            color:#c5d2df;

            font-size:12px;

            transition:.15s ease;

        }



        .nav a:hover{

            background:rgba(8,118,209,.14);

            color:#fff;

        }



        .nav a.active{

            background:rgba(8,118,209,.25);

            color:#fff;

        }



        .nav-icon{

            width:20px;

            text-align:center;

            font-size:15px;

        }



        .nav .logout{

            margin-top:12px;

            color:#aebdca;

        }



        .main{

            width:calc(100% - 250px);

            margin-left:250px;

            min-height:100vh;

        }



        .topbar{

            min-height:80px;

            background:var(--navy);

            border-bottom:1px solid rgba(255,255,255,.08);

            display:flex;

            align-items:center;

            justify-content:center;

            padding:0 20px;

            position:relative;

        }



        .topbar-title{

            text-align:center;

        }



        .topbar-title h1{

            color:#fff;

            font-size:21px;

            font-weight:600;

            letter-spacing:.1px;

        }



        .topbar-title p{

            color:#a9bdd0;

            font-size:11px;

            margin-top:4px;

        }



        .topbar-user{

            position:absolute;

            right:20px;

            top:50%;

            transform:translateY(-50%);

            display:flex;

            flex-direction:column;

            align-items:flex-end;

            gap:3px;

        }



        .topbar-user strong{

            color:#fff;

            font-size:12px;

            font-weight:600;

        }



        .topbar-user span{

            color:#a9bdd0;

            font-size:10px;

        }



        .content{

            padding:30px 30px 45px;

        }



        .heading{

            margin:0 auto 24px;

            text-align:center;

            max-width:900px;

        }



        .heading h2{

            color:var(--heading);

            font-size:27px;

            font-weight:600;

        }



        .heading p{

            margin-top:6px;

            color:var(--text);

            font-size:12px;

        }



        .alert{

            border-radius:9px;

            padding:13px 15px;

            margin-bottom:18px;

            font-size:12px;

            line-height:1.5;

        }



        .alert-success{

            background:var(--green-soft);

            border:1px solid #cdebd9;

            color:#16663e;

        }



        .alert-error{

            background:#fff0f0;

            border:1px solid #f1d0d0;

            color:#9d3030;

        }



        .grid{

            display:grid;

            grid-template-columns:minmax(330px, 420px) minmax(0, 1fr);

            gap:22px;

            align-items:start;

        }



        .panel{

            background:#fff;

            border:1px solid var(--border);

            border-radius:10px;

            box-shadow:var(--shadow);

            overflow:hidden;

        }



        .panel-header{

            padding:19px 21px;

            border-bottom:1px solid var(--border);

        }



        .panel-header h3{

            color:var(--heading);

            font-size:15px;

            font-weight:600;

        }



        .panel-header p{

            margin-top:4px;

            color:var(--muted);

            font-size:11px;

            line-height:1.5;

        }



        .panel-body{

            padding:21px;

        }



        .field{

            margin-bottom:17px;

        }



        .field:last-child{margin-bottom:0;}



        .field label{

            display:block;

            margin-bottom:7px;

            color:#526273;

            font-size:11px;

            font-weight:600;

        }



        .field input,

        .field select{

            width:100%;

            height:43px;

            border:1px solid #d6e0e8;

            border-radius:7px;

            padding:0 10px;

            background:#fff;

            color:#425466;

            font-size:12px;

            outline:none;

            transition:border-color .15s ease, box-shadow .15s ease;

        }



        .field input:focus,

        .field select:focus{

            border-color:var(--blue);

            box-shadow:0 0 0 3px rgba(8,118,209,.09);

        }



        .field small{

            display:block;

            margin-top:5px;

            color:#9aa6b2;

            font-size:10px;

            line-height:1.45;

        }



        .btn{

            width:100%;

            height:44px;

            border:0;

            border-radius:7px;

            background:var(--blue);

            color:#fff;

            font-size:12px;

            font-weight:600;

            cursor:pointer;

            transition:.15s ease;

        }



        .btn:hover{background:var(--blue-dark);}



        .table-wrap{overflow-x:auto;}



        table{

            width:100%;

            border-collapse:collapse;

            min-width:700px;

        }



        th{

            background:#f7f9fb;

            color:#718096;

            font-size:10px;

            font-weight:700;

            text-transform:uppercase;

            letter-spacing:.3px;

            text-align:left;

            padding:12px 15px;

            border-bottom:1px solid var(--border);

        }



        td{

            color:#536273;

            font-size:11px;

            padding:13px 15px;

            border-bottom:1px solid #edf1f5;

            vertical-align:middle;

        }



        tr:last-child td{border-bottom:0;}



        .school-name{

            color:var(--heading);

            font-weight:600;

        }



        .badge{

            display:inline-flex;

            align-items:center;

            padding:4px 8px;

            border-radius:999px;

            font-size:9px;

            font-weight:700;

            letter-spacing:.2px;

        }



        .badge-government{

            background:var(--blue-soft);

            color:#0868b5;

        }



        .badge-private{

            background:#f2eefc;

            color:#6b4ca1;

        }



        .empty{

            padding:35px 20px;

            text-align:center;

            color:#9aa6b2;

            font-size:11px;

        }



        .security-note{

            margin-top:20px;

            padding:15px 17px;

            background:#edf6ff;

            border:1px solid #d5e8f8;

            border-radius:10px;

            color:#60778d;

            font-size:11px;

            line-height:1.6;

        }



        .security-note strong{color:var(--blue);}



        @media(max-width:1050px){

            .grid{grid-template-columns:1fr;}

        }



        @media(max-width:900px){

            .sidebar{width:250px;}

            .main{width:calc(100% - 250px);margin-left:250px;}

            .topbar,.content{padding-left:22px;padding-right:22px;}

        }



        @media(max-width:650px){

            .admin-page{display:block;}

            .sidebar{position:relative;width:100%;min-height:auto;}

            .main{width:100%;margin-left:0;}

            .topbar{min-height:85px;padding:16px 20px;}

            .topbar-title h1{font-size:18px;}

            .topbar-user{display:none;}

            .grid{grid-template-columns:1fr;}

        }

    </style>

</head>

<body>



<div class="admin-page">



    <aside class="sidebar">

        <div class="brand">

            <img src="../assets/images/srms-logo.png" alt="SRMS Logo">

            <div>

                <h1 class="brand-title">SRMS</h1>

                <div class="brand-subtitle">System Administration Portal</div>

            </div>

        </div>



        <div class="menu-label">SYSTEM ADMINISTRATION</div>



        <nav class="nav">

            <a href="payment_verification.php">

                <span class="nav-icon">✓</span>

                <span>Payment Verification</span>

            </a>



            <a href="school_management.php" class="active">

                <span class="nav-icon">▣</span>

                <span>School Management</span>

            </a>

            <a href="create_administrator.php">
                <span class="nav-icon">♟</span>
                <span>Create Administrator</span>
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

                <span><?php echo e($_SESSION["role_name"] ?? "System Administrator"); ?></span>

            </div>

        </header>



        <section class="content">



            <div class="heading">

                <h2>School Management</h2>

                <p>Register and manage schools connected to the Student Results Management System.</p>

            </div>



            <?php if ($success !== null): ?>

                <div class="alert alert-success">

                    <?php echo e($success); ?>

                </div>

            <?php endif; ?>



            <?php if ($errors): ?>

                <div class="alert alert-error">

                    <?php foreach ($errors as $error): ?>

                        <div><?php echo e($error); ?></div>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>



            <div class="grid">



                <section class="panel">

                    <div class="panel-header">

                        <h3>Register New School</h3>

                        <p>Create a school record so it can participate in the SRMS testing and administration workflow.</p>

                    </div>



                    <div class="panel-body">

                        <form method="post" action="system_administration.php" autocomplete="off">



                            <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">

<input type="hidden" name="admin_page" value="schools">

                            <input type="hidden" name="admin_page" value="schools">



                            <div class="field">

                                <label for="region_id">Region</label>

                                <select id="region_id" name="region_id" required>

                                    <option value="">Select region</option>

                                    <?php foreach ($regions as $region): ?>

                                        <option

                                            value="<?php echo (int)$region["region_id"]; ?>"

                                            <?php echo $regionId === (int)$region["region_id"] ? "selected" : ""; ?>

                                        >

                                            <?php echo e($region["region_name"]); ?>

                                        </option>

                                    <?php endforeach; ?>

                                </select>

                            </div>



                            <div class="field">

                                <label for="district_id">District</label>

                                <select id="district_id" name="district_id" required>

                                    <option value="">Select district</option>

                                    <?php foreach ($districts as $district): ?>

                                        <option

                                            value="<?php echo (int)$district["district_id"]; ?>"

                                            data-region-id="<?php echo (int)$district["region_id"]; ?>"

                                            <?php echo $districtId === (int)$district["district_id"] ? "selected" : ""; ?>

                                        >

                                            <?php echo e($district["district_name"]); ?>

                                        </option>

                                    <?php endforeach; ?>

                                </select>

                            </div>



                            <div class="field">

                                <label for="department_id">Education Department</label>

                                <select id="department_id" name="department_id" required>

                                    <option value="">Select education department</option>

                                    <?php foreach ($departments as $department): ?>

                                        <option

                                            value="<?php echo (int)$department["department_id"]; ?>"

                                            data-district-id="<?php echo (int)$department["district_id"]; ?>"

                                            <?php echo $departmentId === (int)$department["department_id"] ? "selected" : ""; ?>

                                        >

                                            <?php echo e($department["department_name"]); ?>

                                        </option>

                                    <?php endforeach; ?>

                                </select>

                            </div>



                            <div class="field">

                                <label for="school_code">School Code</label>

                                <input

                                    type="text"

                                    id="school_code"

                                    name="school_code"

                                    maxlength="30"

                                    value="<?php echo e($schoolCode); ?>"

                                    placeholder="e.g. SCH002"

                                    required

                                >

                                <small>Must be unique. Maximum 30 characters.</small>

                            </div>



                            <div class="field">

                                <label for="school_name">School Name</label>

                                <input

                                    type="text"

                                    id="school_name"

                                    name="school_name"

                                    maxlength="150"

                                    value="<?php echo e($schoolName); ?>"

                                    placeholder="Enter school name"

                                    required

                                >

                            </div>



                            <div class="field">

                                <label for="school_type">School Type</label>

                                <select id="school_type" name="school_type" required>

                                    <option value="GOVERNMENT" <?php echo $schoolType === "GOVERNMENT" ? "selected" : ""; ?>>Government</option>

                                    <option value="PRIVATE" <?php echo $schoolType === "PRIVATE" ? "selected" : ""; ?>>Private</option>

                                </select>

                            </div>



                            <button type="submit" class="btn">Register School</button>

                        </form>

                    </div>

                </section>



                <section class="panel">

                    <div class="panel-header">

                        <h3>Registered Schools</h3>

                        <p><?php echo count($schools); ?> school<?php echo count($schools) === 1 ? "" : "s"; ?> currently registered in the system.</p>

                    </div>



                    <?php if (!$schools): ?>

                        <div class="empty">No schools have been registered yet.</div>

                    <?php else: ?>

                        <div class="table-wrap">

                            <table>

                                <thead>

                                    <tr>

                                        <th>Code</th>

                                        <th>School Name</th>

                                        <th>Type</th>

                                        <th>Region</th>

                                        <th>District</th>

                                        <th>Education Department</th>

                                        <th>Registered</th>

                                    </tr>

                                </thead>

                                <tbody>

                                    <?php foreach ($schools as $school): ?>

                                        <tr>

                                            <td><?php echo e($school["school_code"]); ?></td>

                                            <td class="school-name"><?php echo e($school["school_name"]); ?></td>

                                            <td>

                                                <?php if ($school["school_type"] === "PRIVATE"): ?>

                                                    <span class="badge badge-private">PRIVATE</span>

                                                <?php else: ?>

                                                    <span class="badge badge-government">GOVERNMENT</span>

                                                <?php endif; ?>

                                            </td>

                                            <td><?php echo e($school["region_name"]); ?></td>

                                            <td><?php echo e($school["district_name"]); ?></td>

                                            <td><?php echo e($school["department_name"]); ?></td>

                                            <td><?php echo e(date("d M Y", strtotime((string)$school["created_at"]))); ?></td>

                                        </tr>

                                    <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php endif; ?>

                </section>



            </div>



            <div class="security-note">

    <strong>System Administration:</strong>

    When a school is registered, its academic structure is automatically

    provisioned according to the selected education department and active

    academic year. Primary schools receive Standard I–VII, while Secondary

    schools receive Form I–VI together with the subjects configured for their

    department.

</div>



        </section>

    </main>

</div>



<script>

(function () {

    const regionSelect = document.getElementById("region_id");

    const districtSelect = document.getElementById("district_id");

    const departmentSelect = document.getElementById("department_id");



    if (!regionSelect || !districtSelect || !departmentSelect) {

        return;

    }



    const districtOptions = Array.from(districtSelect.options).map(option => ({

        value: option.value,

        text: option.text,

        regionId: option.dataset.regionId || ""

    }));



    const departmentOptions = Array.from(departmentSelect.options).map(option => ({

        value: option.value,

        text: option.text,

        districtId: option.dataset.districtId || ""

    }));



    function filterDistricts(resetSelection) {

        const regionId = regionSelect.value;

        const selectedDistrict = resetSelection ? "" : districtSelect.value;



        districtSelect.innerHTML = "";

        const placeholder = document.createElement("option");

        placeholder.value = "";

        placeholder.textContent = regionId ? "Select district" : "Select region first";

        districtSelect.appendChild(placeholder);



        districtOptions.forEach(option => {

            if (option.value && option.regionId === regionId) {

                const el = document.createElement("option");

                el.value = option.value;

                el.textContent = option.text;

                el.dataset.regionId = option.regionId;

                if (!resetSelection && option.value === selectedDistrict) {

                    el.selected = true;

                }

                districtSelect.appendChild(el);

            }

        });



        filterDepartments(resetSelection);

    }



    function filterDepartments(resetSelection) {

        const districtId = districtSelect.value;

        const selectedDepartment = resetSelection ? "" : departmentSelect.value;



        departmentSelect.innerHTML = "";

        const placeholder = document.createElement("option");

        placeholder.value = "";

        placeholder.textContent = districtId ? "Select education department" : "Select district first";

        departmentSelect.appendChild(placeholder);



        departmentOptions.forEach(option => {

            if (option.value && option.districtId === districtId) {

                const el = document.createElement("option");

                el.value = option.value;

                el.textContent = option.text;

                el.dataset.districtId = option.districtId;

                if (!resetSelection && option.value === selectedDepartment) {

                    el.selected = true;

                }

                departmentSelect.appendChild(el);

            }

        });

    }



    regionSelect.addEventListener("change", function () {

        filterDistricts(true);

    });



    districtSelect.addEventListener("change", function () {

        filterDepartments(true);

    });



    // Preserve selected values after a validation error.

    filterDistricts(false);

})();

</script>



</body>

</html>
<?php endif; ?>
