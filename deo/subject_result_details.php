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

$subject_id = (int)($_GET["subject_id"] ?? 0);

if ($subject_id <= 0) {
    die("Invalid subject ID.");
}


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

$departmentStmt->execute([
    $department_id
]);

$department = $departmentStmt->fetch(PDO::FETCH_ASSOC);

if (!$department) {
    http_response_code(404);
    die("Education department not found.");
}


/*
|--------------------------------------------------------------------------
| Get subject information
|--------------------------------------------------------------------------
*/

$subjectStmt = $pdo->prepare("
    SELECT
        s.subject_id,
        s.subject_code,
        s.subject_name
    FROM subjects s
    WHERE s.subject_id = ?
");

$subjectStmt->execute([
    $subject_id
]);

$subject = $subjectStmt->fetch(PDO::FETCH_ASSOC);

if (!$subject) {
    http_response_code(404);
    die("Subject not found.");
}


/*
|--------------------------------------------------------------------------
| Get published results for the selected subject
| within the DEO's education department
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        e.examination_id,
        ep.period_name,

        sch.school_name,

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

    JOIN schools sch
        ON c.school_id = sch.school_id

    JOIN education_departments ed
        ON sch.department_id = ed.department_id

    JOIN examination_candidates ec
        ON e.examination_id = ec.examination_id

    JOIN students st
        ON ec.student_id = st.student_id

    LEFT JOIN results r
        ON r.examination_id = e.examination_id
       AND r.student_id = st.student_id

    WHERE e.status = 'PUBLISHED'
      AND s.subject_id = ?
      AND ed.department_id = ?

    ORDER BY
        e.examination_id DESC,
        c.class_name,
        sch.school_name,
        ec.examination_number
");

$stmt->execute([
    $subject_id,
    $department_id
]);

$results = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Subject Result Details</title>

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

            <h1>Subject Result Details</h1>

            <p class="subtitle">
                District Student Results Management System
            </p>

        </div>

        <div class="header-actions">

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


        <!-- ============================================================
             SUBJECT INFORMATION
             ============================================================ -->

        <section class="card">

            <h2>

                <?php

                echo htmlspecialchars(
                    $subject["subject_code"]
                    . " - "
                    . $subject["subject_name"]
                );

                ?>

            </h2>

            <p>
                Published examination results for this subject
                within your education department.
            </p>

            <div class="dashboard-grid">

                <div class="stat-card">

                    <h3>Subject Code</h3>

                    <p>
                        <?php
                        echo htmlspecialchars(
                            $subject["subject_code"]
                        );
                        ?>
                    </p>

                </div>


                <div class="stat-card">

                    <h3>Subject Name</h3>

                    <p>
                        <?php
                        echo htmlspecialchars(
                            $subject["subject_name"]
                        );
                        ?>
                    </p>

                </div>


                <div class="stat-card">

                    <h3>Published Results</h3>

                    <p>
                        <?php
                        echo count($results);
                        ?>
                    </p>

                </div>


                <div class="stat-card">

                    <h3>Education Department</h3>

                    <p>
                        <?php
                        echo htmlspecialchars(
                            $department["department_name"]
                        );
                        ?>
                    </p>

                </div>

            </div>

        </section>


        <!-- ============================================================
             RESULTS
             ============================================================ -->

        <section class="card">

            <h2>Published Examination Results</h2>

            <p>
                Results for all published examinations conducted
                for this subject within your education department.
            </p>


            <?php if (count($results) > 0): ?>

                <div class="table-container">

                    <table>

                        <thead>

                            <tr>

                                <th>Examination</th>

                                <th>School</th>

                                <th>Class</th>

                                <th>Examination No.</th>

                                <th>Admission No.</th>

                                <th>Student Name</th>

                                <th>Marks</th>

                                <th>Grade</th>

                                <th>Remarks</th>

                            </tr>

                        </thead>

                        <tbody>

                            <?php foreach ($results as $result): ?>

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
                                            $result["school_name"]
                                        );
                                        ?>
                                    </td>

                                    <td>
                                        <?php
                                        echo htmlspecialchars(
                                            $result["class_name"]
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
                                        <?php
                                        echo htmlspecialchars(
                                            $result["student_name"]
                                        );
                                        ?>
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

                    No published results are currently available
                    for this subject within your education department.

                </div>

            <?php endif; ?>

        </section>


        <!-- ============================================================
             NAVIGATION
             ============================================================ -->

        <section class="card">

            <div class="button-group">

                <a
                    href="subject_results.php"
                    class="btn btn-secondary"
                >
                    Back to Subject Results
                </a>

                <a
                    href="dashboard.php"
                    class="btn btn-secondary"
                >
                    Back to DEO Dashboard
                </a>

                <a
                    href="../auth/logout.php"
                    class="btn btn-danger"
                >
                    Logout
                </a>

            </div>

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