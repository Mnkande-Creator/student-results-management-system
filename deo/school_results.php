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

$user_id = $_SESSION["user_id"];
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
| Check whether a specific school was selected
|--------------------------------------------------------------------------
*/

$school_id = (int)($_GET["school_id"] ?? 0);


/*
|--------------------------------------------------------------------------
| If no school is selected:
| Show schools within the DEO's department
|--------------------------------------------------------------------------
*/

$schools = [];

if ($school_id === 0) {

    $schoolStmt = $pdo->prepare("
        SELECT
            sch.school_id,
            sch.school_code,
            sch.school_name,

            COUNT(DISTINCT e.examination_id)
                AS published_examinations,

            COUNT(DISTINCT ec.candidate_id)
                AS total_candidates,

            COUNT(DISTINCT r.result_id)
                AS total_results

        FROM schools sch

        LEFT JOIN classes c
            ON sch.school_id = c.school_id

        LEFT JOIN class_subjects cs
            ON c.class_id = cs.class_id

        LEFT JOIN examinations e
            ON cs.class_subject_id = e.class_subject_id
           AND e.status = 'PUBLISHED'

        LEFT JOIN examination_candidates ec
            ON e.examination_id = ec.examination_id

        LEFT JOIN results r
            ON e.examination_id = r.examination_id
           AND ec.student_id = r.student_id

        WHERE sch.department_id = ?

        GROUP BY
            sch.school_id,
            sch.school_code,
            sch.school_name

        ORDER BY
            sch.school_name
    ");

    $schoolStmt->execute([$department_id]);

    $schools = $schoolStmt->fetchAll(PDO::FETCH_ASSOC);
}


/*
|--------------------------------------------------------------------------
| If a school is selected:
| Get school information and published results
|--------------------------------------------------------------------------
*/

$selectedSchool = null;
$schoolResults = [];

if ($school_id > 0) {


    /*
    |--------------------------------------------------------------------------
    | Verify that the selected school belongs to the DEO's department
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
        die(
            "School not found or you are not authorized to view it."
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Get published examination results for the selected school
    |--------------------------------------------------------------------------
    */

    $resultStmt = $pdo->prepare("
        SELECT
            e.examination_id,
            ep.period_name,

            c.class_name,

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

        JOIN classes c
            ON cs.class_id = c.class_id

        JOIN subjects s
            ON cs.subject_id = s.subject_id

        JOIN examination_candidates ec
            ON e.examination_id = ec.examination_id

        JOIN students st
            ON ec.student_id = st.student_id

        LEFT JOIN results r
            ON e.examination_id = r.examination_id
           AND st.student_id = r.student_id

        JOIN schools sch
            ON c.school_id = sch.school_id

        WHERE e.status = 'PUBLISHED'
          AND sch.school_id = ?
          AND sch.department_id = ?

        ORDER BY
            e.examination_id DESC,
            c.class_name,
            s.subject_name,
            ec.examination_number
    ");

    $resultStmt->execute([
        $school_id,
        $department_id
    ]);

    $schoolResults = $resultStmt->fetchAll(PDO::FETCH_ASSOC);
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

    <title>School Results</title>

    <link
        rel="stylesheet"
        href="../assets/css/style.css"
    >

</head>

<body>

<div class="page">


    <!-- ================================
         HEADER
    ================================= -->

    <header class="header">

        <div>

            <h1>School Results</h1>

            <p>
                District Student Results Management System
            </p>

        </div>

        <div>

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

        </div>

    </header>


    <!-- ================================
         MAIN CONTENT
    ================================= -->

    <main class="main-content">


        <!-- ================================
             WELCOME CARD
        ================================= -->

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

                    echo htmlspecialchars(
                        $role_name
                    );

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


            <!-- ============================================================
                 SCHOOL SUMMARY
            ============================================================= -->

            <section class="card">

                <h2>Schools in Your Education Department</h2>

                <p>

                    Select a school to view its published
                    examination results.

                </p>


                <?php if (count($schools) > 0): ?>


                    <div class="table-container">

                        <table>

                            <thead>

                                <tr>

                                    <th>School Code</th>

                                    <th>School Name</th>

                                    <th>Published Examinations</th>

                                    <th>Candidates</th>

                                    <th>Results</th>

                                    <th>Action</th>

                                </tr>

                            </thead>


                            <tbody>

                            <?php foreach ($schools as $school): ?>

                                <tr>


                                    <!-- SCHOOL CODE -->

                                    <td>

                                        <strong>

                                            <?php

                                            echo htmlspecialchars(
                                                $school["school_code"]
                                            );

                                            ?>

                                        </strong>

                                    </td>


                                    <!-- SCHOOL NAME -->

                                    <td>

                                        <?php

                                        echo htmlspecialchars(
                                            $school["school_name"]
                                        );

                                        ?>

                                    </td>


                                    <!-- PUBLISHED EXAMINATIONS -->

                                    <td>

                                        <?php

                                        echo htmlspecialchars(
                                            $school[
                                                "published_examinations"
                                            ]
                                        );

                                        ?>

                                    </td>


                                    <!-- CANDIDATES -->

                                    <td>

                                        <?php

                                        echo htmlspecialchars(
                                            $school[
                                                "total_candidates"
                                            ]
                                        );

                                        ?>

                                    </td>


                                    <!-- RESULTS -->

                                    <td>

                                        <?php

                                        echo htmlspecialchars(
                                            $school[
                                                "total_results"
                                            ]
                                        );

                                        ?>

                                    </td>


                                    <!-- ACTION -->

                                    <td>

                                        <a
                                            href="school_results.php?school_id=<?php echo $school["school_id"]; ?>"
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

                        No schools are currently available in
                        your education department.

                    </div>


                <?php endif; ?>

            </section>


        <?php else: ?>


            <!-- ============================================================
                 SELECTED SCHOOL
            ============================================================= -->

            <section class="card">

                <h2>

                    <?php

                    echo htmlspecialchars(
                        $selectedSchool["school_name"]
                    );

                    ?>

                </h2>

                <p>

                    Published examination results for this school.

                </p>


                <div class="dashboard-grid">


                    <!-- SCHOOL CODE -->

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


                    <!-- SCHOOL TYPE -->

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


                    <!-- DEPARTMENT -->

                    <div class="stat-card">

                        <h3>Department</h3>

                        <p>

                            <?php

                            echo htmlspecialchars(
                                $department["department_name"]
                            );

                            ?>

                        </p>

                    </div>


                    <!-- TOTAL RESULTS -->

                    <div class="stat-card">

                        <h3>Published Results</h3>

                        <p>

                            <?php

                            echo count($schoolResults);

                            ?>

                        </p>

                    </div>


                </div>

            </section>


            <!-- ============================================================
                 SCHOOL RESULTS
            ============================================================= -->

            <section class="card">

                <h2>Published Examination Results</h2>

                <p>

                    Results for all published examinations
                    conducted at this school.

                </p>


                <?php if (count($schoolResults) > 0): ?>


                    <div class="table-container">

                        <table>

                            <thead>

                                <tr>

                                    <th>Examination</th>

                                    <th>Class</th>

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

                            <?php foreach ($schoolResults as $result): ?>

                                <tr>


                                    <!-- EXAMINATION -->

                                    <td>

                                        <strong>

                                            <?php

                                            echo htmlspecialchars(
                                                $result["period_name"]
                                            );

                                            ?>

                                        </strong>

                                    </td>


                                    <!-- CLASS -->

                                    <td>

                                        <?php

                                        echo htmlspecialchars(
                                            $result["class_name"]
                                        );

                                        ?>

                                    </td>


                                    <!-- SUBJECT -->

                                    <td>

                                        <div>

                                            <?php

                                            echo htmlspecialchars(
                                                $result["subject_name"]
                                            );

                                            ?>

                                        </div>

                                        <small>

                                            <?php

                                            echo htmlspecialchars(
                                                $result["subject_code"]
                                            );

                                            ?>

                                        </small>

                                    </td>


                                    <!-- EXAMINATION NUMBER -->

                                    <td>

                                        <?php

                                        echo htmlspecialchars(
                                            $result[
                                                "examination_number"
                                            ]
                                        );

                                        ?>

                                    </td>


                                    <!-- ADMISSION NUMBER -->

                                    <td>

                                        <?php

                                        echo htmlspecialchars(
                                            $result[
                                                "admission_number"
                                            ]
                                        );

                                        ?>

                                    </td>


                                    <!-- STUDENT NAME -->

                                    <td>

                                        <?php

                                        echo htmlspecialchars(
                                            $result["student_name"]
                                        );

                                        ?>

                                    </td>


                                    <!-- MARKS -->

                                    <td>

                                        <?php

                                        echo htmlspecialchars(
                                            $result["marks"] ?? "-"
                                        );

                                        ?>

                                    </td>


                                    <!-- GRADE -->

                                    <td>

                                        <?php if (
                                            $result["grade"] !== null
                                        ): ?>

                                            <span
                                                class="badge badge-success"
                                            >

                                                <?php

                                                echo htmlspecialchars(
                                                    $result["grade"]
                                                );

                                                ?>

                                            </span>

                                        <?php else: ?>

                                            <span
                                                class="badge badge-secondary"
                                            >
                                                -
                                            </span>

                                        <?php endif; ?>

                                    </td>


                                    <!-- REMARKS -->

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
                        currently available for this school.

                    </div>


                <?php endif; ?>

            </section>


            <!-- ============================================================
                 NAVIGATION
            ============================================================= -->

            <section class="card">

                <div class="form-actions">

                    <a
                        href="school_results.php"
                        class="btn btn-secondary"
                    >
                        Back to Schools
                    </a>

                    <a
                        href="dashboard.php"
                        class="btn btn-primary"
                    >
                        DEO Dashboard
                    </a>

                </div>

            </section>


        <?php endif; ?>


    </main>


    <!-- ================================
         FOOTER
    ================================= -->

    <footer class="footer">

        <p>

            &copy; <?php echo date("Y"); ?>

            District Student Results Management System

        </p>

    </footer>


</div>

</body>

</html>