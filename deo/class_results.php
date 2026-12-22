<?php

require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (
    $_SESSION["role_code"] !== "DEO_PRIMARY" &&
    $_SESSION["role_code"] !== "DEO_SECONDARY"
) {
    http_response_code(403);
    die("Access denied.");
}

$first_name = $_SESSION["first_name"];
$last_name = $_SESSION["last_name"];
$role_name = $_SESSION["role_name"];
$department_id = $_SESSION["department_id"];


/*
|--------------------------------------------------------------------------
| Get department information
|--------------------------------------------------------------------------
*/

$departmentStmt = $pdo->prepare("
    SELECT
        department_id,
        department_name
    FROM education_departments
    WHERE department_id = ?
");

$departmentStmt->execute([$department_id]);

$department = $departmentStmt->fetch(PDO::FETCH_ASSOC);

if (!$department) {
    http_response_code(404);
    die("Education department not found.");
}


/*
|--------------------------------------------------------------------------
| Read selected school and class
|--------------------------------------------------------------------------
*/

$school_id = (int)($_GET["school_id"] ?? 0);
$class_id = (int)($_GET["class_id"] ?? 0);


/*
|--------------------------------------------------------------------------
| STEP 1:
| No school selected
| Show schools belonging to the DEO's department
|--------------------------------------------------------------------------
*/

$schools = [];

if ($school_id === 0) {

    $schoolStmt = $pdo->prepare("
        SELECT
            sch.school_id,
            sch.school_code,
            sch.school_name,
            sch.school_type
        FROM schools sch
        WHERE sch.department_id = ?
        ORDER BY sch.school_name
    ");

    $schoolStmt->execute([$department_id]);

    $schools = $schoolStmt->fetchAll(PDO::FETCH_ASSOC);
}


/*
|--------------------------------------------------------------------------
| STEP 2:
| School selected but class not selected
| Show classes belonging to that school
|--------------------------------------------------------------------------
*/

$selectedSchool = null;
$classes = [];

if ($school_id > 0 && $class_id === 0) {

    /*
    |--------------------------------------------------------------------------
    | Verify that the school belongs to this DEO's department
    |--------------------------------------------------------------------------
    */

    $schoolStmt = $pdo->prepare("
        SELECT
            sch.school_id,
            sch.school_code,
            sch.school_name,
            sch.school_type
        FROM schools sch
        WHERE sch.school_id = ?
          AND sch.department_id = ?
    ");

    $schoolStmt->execute([
        $school_id,
        $department_id
    ]);

    $selectedSchool = $schoolStmt->fetch(PDO::FETCH_ASSOC);

    if (!$selectedSchool) {
        http_response_code(403);
        die("School not found or you are not authorized to view it.");
    }


    /*
    |--------------------------------------------------------------------------
    | Get classes for the selected school
    |--------------------------------------------------------------------------
    */

    $classStmt = $pdo->prepare("
        SELECT
            c.class_id,
            c.class_name,
            c.level_number,
            c.stream
        FROM classes c
        WHERE c.school_id = ?
        ORDER BY
            c.level_number,
            c.class_name
    ");

    $classStmt->execute([$school_id]);

    $classes = $classStmt->fetchAll(PDO::FETCH_ASSOC);
}


/*
|--------------------------------------------------------------------------
| STEP 3:
| School and class selected
| Show published results for that class
|--------------------------------------------------------------------------
*/

$selectedClass = null;
$classResults = [];

if ($school_id > 0 && $class_id > 0) {

    /*
    |--------------------------------------------------------------------------
    | Verify selected school belongs to DEO's department
    |--------------------------------------------------------------------------
    */

    $schoolStmt = $pdo->prepare("
        SELECT
            sch.school_id,
            sch.school_code,
            sch.school_name,
            sch.school_type
        FROM schools sch
        WHERE sch.school_id = ?
          AND sch.department_id = ?
    ");

    $schoolStmt->execute([
        $school_id,
        $department_id
    ]);

    $selectedSchool = $schoolStmt->fetch(PDO::FETCH_ASSOC);

    if (!$selectedSchool) {
        http_response_code(403);
        die("School not found or you are not authorized to view it.");
    }


    /*
    |--------------------------------------------------------------------------
    | Verify selected class belongs to selected school
    |--------------------------------------------------------------------------
    */

    $classStmt = $pdo->prepare("
        SELECT
            c.class_id,
            c.school_id,
            c.class_name,
            c.level_number,
            c.stream
        FROM classes c
        WHERE c.class_id = ?
          AND c.school_id = ?
    ");

    $classStmt->execute([
        $class_id,
        $school_id
    ]);

    $selectedClass = $classStmt->fetch(PDO::FETCH_ASSOC);

    if (!$selectedClass) {
        http_response_code(403);
        die("Class not found or you are not authorized to view it.");
    }


    /*
    |--------------------------------------------------------------------------
    | Get published results for the selected class
    |--------------------------------------------------------------------------
    */

    $resultStmt = $pdo->prepare("
        SELECT
            e.examination_id,
            ep.period_name,

            s.subject_code,
            s.subject_name,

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

        FROM examinations e

        JOIN examination_periods ep
            ON e.examination_period_id = ep.examination_period_id

        JOIN class_subjects cs
            ON e.class_subject_id = cs.class_subject_id

        JOIN subjects s
            ON cs.subject_id = s.subject_id

        JOIN examination_candidates ec
            ON e.examination_id = ec.examination_id

        JOIN students st
            ON ec.student_id = st.student_id

        LEFT JOIN results r
            ON e.examination_id = r.examination_id
           AND st.student_id = r.student_id

        WHERE e.status = 'PUBLISHED'
          AND cs.class_id = ?
          AND e.class_subject_id = cs.class_subject_id

        ORDER BY
            e.examination_id DESC,
            s.subject_name,
            ec.examination_number
    ");

    $resultStmt->execute([
        $class_id
    ]);

    $classResults = $resultStmt->fetchAll(PDO::FETCH_ASSOC);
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

    <title>Class Results</title>

    <link
        rel="stylesheet"
        href="../assets/css/style.css"
    >

</head>

<body>

<div class="page">

    <!-- ================================================================
         HEADER
         ================================================================ -->

    <header class="header">

        <div>
            <h1>Class Results</h1>

            <p>
                District Student Results Management System
            </p>
        </div>

        <nav class="navbar">

            <a
                href="dashboard.php"
                class="btn btn-secondary"
            >
                Dashboard
            </a>

            <a
                href="../auth/logout.php"
                class="btn btn-danger"
            >
                Logout
            </a>

        </nav>

    </header>


    <!-- ================================================================
         MAIN CONTENT
         ================================================================ -->

    <main class="main-content">


        <!-- ============================================================
             WELCOME CARD
             ============================================================ -->

        <section class="card">

            <h2>
                Welcome,
                <?php
                echo htmlspecialchars(
                    $first_name . " " . $last_name
                );
                ?>
            </h2>

            <p>
                You are logged in as
                <strong>
                    <?php
                    echo htmlspecialchars($role_name);
                    ?>
                </strong>.
            </p>

            <p>
                <strong>Education Department:</strong>
                <?php
                echo htmlspecialchars(
                    $department["department_name"]
                );
                ?>
            </p>

        </section>


        <?php if ($school_id === 0): ?>

            <!-- ========================================================
                 STEP 1: SELECT SCHOOL
                 ======================================================== -->

            <section class="card">

                <h2>Schools in Your Education Department</h2>

                <p>
                    Select a school to view the classes available
                    in that school.
                </p>


                <?php if (count($schools) > 0): ?>

                    <div class="table-container">

                        <table>

                            <thead>

                                <tr>

                                    <th>School Code</th>

                                    <th>School Name</th>

                                    <th>School Type</th>

                                    <th>Action</th>

                                </tr>

                            </thead>

                            <tbody>

                                <?php foreach ($schools as $school): ?>

                                    <tr>

                                        <td>
                                            <?php
                                            echo htmlspecialchars(
                                                $school["school_code"]
                                            );
                                            ?>
                                        </td>

                                        <td>
                                            <strong>
                                                <?php
                                                echo htmlspecialchars(
                                                    $school["school_name"]
                                                );
                                                ?>
                                            </strong>
                                        </td>

                                        <td>
                                            <?php
                                            echo htmlspecialchars(
                                                $school["school_type"]
                                            );
                                            ?>
                                        </td>

                                        <td>

                                            <a
                                                href="class_results.php?school_id=<?php echo $school["school_id"]; ?>"
                                                class="btn btn-primary"
                                            >
                                                View Classes
                                            </a>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php else: ?>

                    <div class="alert alert-info">

                        No schools are currently available in your
                        education department.

                    </div>

                <?php endif; ?>

            </section>


        <?php elseif ($school_id > 0 && $class_id === 0): ?>

            <!-- ========================================================
                 STEP 2: SELECT CLASS
                 ======================================================== -->

            <section class="card">

                <h2>
                    <?php
                    echo htmlspecialchars(
                        $selectedSchool["school_name"]
                    );
                    ?>
                </h2>

                <p>
                    Select a class to view its published
                    examination results.
                </p>


                <div class="dashboard-grid">

                    <div class="stat-card">

                        <h3>School Code</h3>

                        <p>
                            <?php
                            echo htmlspecialchars(
                                $selectedSchool["school_code"]
                            );
                            ?>
                        </p>

                    </div>


                    <div class="stat-card">

                        <h3>School Type</h3>

                        <p>
                            <?php
                            echo htmlspecialchars(
                                $selectedSchool["school_type"]
                            );
                            ?>
                        </p>

                    </div>

                </div>

            </section>


            <section class="card">

                <h2>Classes</h2>

                <p>
                    Select a class to view its published
                    examination results.
                </p>


                <?php if (count($classes) > 0): ?>

                    <div class="table-container">

                        <table>

                            <thead>

                                <tr>

                                    <th>Class</th>

                                    <th>Level</th>

                                    <th>Stream</th>

                                    <th>Action</th>

                                </tr>

                            </thead>

                            <tbody>

                                <?php foreach ($classes as $class): ?>

                                    <tr>

                                        <td>
                                            <strong>
                                                <?php
                                                echo htmlspecialchars(
                                                    $class["class_name"]
                                                );
                                                ?>
                                            </strong>
                                        </td>

                                        <td>
                                            <?php
                                            echo htmlspecialchars(
                                                $class["level_number"]
                                            );
                                            ?>
                                        </td>

                                        <td>
                                            <?php
                                            echo htmlspecialchars(
                                                $class["stream"] ?? "-"
                                            );
                                            ?>
                                        </td>

                                        <td>

                                            <a
                                                href="class_results.php?school_id=<?php echo $school_id; ?>&class_id=<?php echo $class["class_id"]; ?>"
                                                class="btn btn-primary"
                                            >
                                                View Results
                                            </a>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php else: ?>

                    <div class="alert alert-info">

                        No classes are currently available
                        in this school.

                    </div>

                <?php endif; ?>


                <p>

                    <a
                        href="class_results.php"
                        class="btn btn-secondary"
                    >
                        Back to Schools
                    </a>

                </p>

            </section>


        <?php else: ?>

            <!-- ========================================================
                 STEP 3: DISPLAY CLASS RESULTS
                 ======================================================== -->

            <section class="card">

                <h2>
                    <?php
                    echo htmlspecialchars(
                        $selectedSchool["school_name"]
                    );
                    ?>
                </h2>

                <p>
                    Published examination results for the
                    selected class.
                </p>


                <div class="dashboard-grid">

                    <div class="stat-card">

                        <h3>School</h3>

                        <p>
                            <?php
                            echo htmlspecialchars(
                                $selectedSchool["school_name"]
                            );
                            ?>
                        </p>

                    </div>


                    <div class="stat-card">

                        <h3>Class</h3>

                        <p>
                            <?php
                            echo htmlspecialchars(
                                $selectedClass["class_name"]
                            );
                            ?>
                        </p>

                    </div>


                    <?php if (!empty($selectedClass["stream"])): ?>

                        <div class="stat-card">

                            <h3>Stream</h3>

                            <p>
                                <?php
                                echo htmlspecialchars(
                                    $selectedClass["stream"]
                                );
                                ?>
                            </p>

                        </div>

                    <?php endif; ?>

                </div>

            </section>


            <section class="card">

                <h2>Published Examination Results</h2>

                <p>
                    Published results for students registered
                    in this class.
                </p>


                <?php if (count($classResults) > 0): ?>

                    <div class="table-container">

                        <table>

                            <thead>

                                <tr>

                                    <th>Examination</th>

                                    <th>Subject</th>

                                    <th>Examination No.</th>

                                    <th>Admission No.</th>

                                    <th>Student Name</th>

                                    <th>Marks</th>

                                    <th>Grade</th>

                                    <th>Remarks</th>

                                </tr>

                            </thead>

                            <tbody>

                                <?php foreach ($classResults as $result): ?>

                                    <tr>

                                        <td>
                                            <?php
                                            echo htmlspecialchars(
                                                $result["period_name"]
                                            );
                                            ?>
                                        </td>

                                        <td>
                                            <?php
                                            echo htmlspecialchars(
                                                $result["subject_code"]
                                                . " - "
                                                . $result["subject_name"]
                                            );
                                            ?>
                                        </td>

                                        <td>
                                            <?php
                                            echo htmlspecialchars(
                                                $result["examination_number"]
                                            );
                                            ?>
                                        </td>

                                        <td>
                                            <?php
                                            echo htmlspecialchars(
                                                $result["admission_number"]
                                            );
                                            ?>
                                        </td>

                                        <td>
                                            <strong>
                                                <?php
                                                echo htmlspecialchars(
                                                    $result["student_name"]
                                                );
                                                ?>
                                            </strong>
                                        </td>

                                        <td>
                                            <?php
                                            echo htmlspecialchars(
                                                $result["marks"] ?? "-"
                                            );
                                            ?>
                                        </td>

                                        <td>
                                            <?php
                                            echo htmlspecialchars(
                                                $result["grade"] ?? "-"
                                            );
                                            ?>
                                        </td>

                                        <td>
                                            <?php
                                            echo htmlspecialchars(
                                                $result["remarks"] ?? "-"
                                            );
                                            ?>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php else: ?>

                    <div class="alert alert-info">

                        No published examination results are
                        currently available for this class.

                    </div>

                <?php endif; ?>


                <p>

                    <a
                        href="class_results.php?school_id=<?php echo $school_id; ?>"
                        class="btn btn-secondary"
                    >
                        Back to Classes
                    </a>

                </p>

            </section>

        <?php endif; ?>


        <!-- ============================================================
             PAGE NAVIGATION
             ============================================================ -->

        <section class="card">

            <a
                href="dashboard.php"
                class="btn btn-primary"
            >
                Back to DEO Dashboard
            </a>

            <a
                href="../auth/logout.php"
                class="btn btn-danger"
            >
                Logout
            </a>

        </section>


    </main>


    <!-- ================================================================
         FOOTER
         ================================================================ -->

    <footer class="footer">

        <p>
            &copy;
            <?php echo date("Y"); ?>
            District Student Results Management System
        </p>

    </footer>

</div>

</body>

</html>