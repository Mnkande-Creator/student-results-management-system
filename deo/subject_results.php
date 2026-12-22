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
$username = $_SESSION["username"];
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
| Get subjects that have published examination results
| within the DEO's education department
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT DISTINCT
        s.subject_id,
        s.subject_code,
        s.subject_name
    FROM subjects s
    JOIN class_subjects cs
        ON s.subject_id = cs.subject_id
    JOIN classes c
        ON cs.class_id = c.class_id
    JOIN schools sch
        ON c.school_id = sch.school_id
    JOIN education_departments ed
        ON sch.department_id = ed.department_id
    JOIN examinations e
        ON e.class_subject_id = cs.class_subject_id
    WHERE e.status = 'PUBLISHED'
      AND ed.department_id = ?
    ORDER BY
        s.subject_name
");

$stmt->execute([
    $department_id
]);

$subjects = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Subject Results</title>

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

            <h1>Subject Results</h1>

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
             SUBJECTS CARD
             ============================================================ -->

        <section class="card">

            <h2>Subjects with Published Results</h2>

            <p>
                Select a subject to view its published examination
                results within your education department.
            </p>


            <?php if (count($subjects) > 0): ?>

                <div class="table-container">

                    <table>

                        <thead>

                            <tr>

                                <th>Subject Code</th>

                                <th>Subject Name</th>

                                <th>Action</th>

                            </tr>

                        </thead>

                        <tbody>

                            <?php foreach ($subjects as $subject): ?>

                                <tr>

                                    <td>
                                        <?php
                                        echo htmlspecialchars(
                                            $subject["subject_code"]
                                        );
                                        ?>
                                    </td>

                                    <td>
                                        <?php
                                        echo htmlspecialchars(
                                            $subject["subject_name"]
                                        );
                                        ?>
                                    </td>

                                    <td>

                                        <a
                                            href="subject_result_details.php?subject_id=<?php echo $subject["subject_id"]; ?>"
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

                    No published examination results are currently
                    available for subjects in your education department.

                </div>

            <?php endif; ?>

        </section>


        <!-- ============================================================
             NAVIGATION
             ============================================================ -->

        <section class="card">

            <div class="button-group">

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