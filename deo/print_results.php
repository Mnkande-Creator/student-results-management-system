<?php

require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (
    ($_SESSION["role_code"] ?? "") !== "DEO_PRIMARY" &&
    ($_SESSION["role_code"] ?? "") !== "DEO_SECONDARY"
) {
    http_response_code(403);
    die("Access denied.");
}

$department_id = (int)($_SESSION["department_id"] ?? 0);

$examination_id = (int)(filter_input(
    INPUT_GET,
    "examination_id",
    FILTER_VALIDATE_INT
) ?: 0);

if ($examination_id <= 0) {
    http_response_code(400);
    die("Invalid examination ID.");
}

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

/*
|--------------------------------------------------------------------------
| Load only a published examination belonging to this DEO's department.
|--------------------------------------------------------------------------
*/
$examStmt = $pdo->prepare("
    SELECT
        e.examination_id,
        e.examination_type,
        e.status,
        ep.period_name,
        ay.year_name,
        c.class_name,
        c.level_number,
        c.stream,
        s.subject_code,
        s.subject_name,
        sch.school_code,
        sch.school_name,
        ed.department_name,
        gs.maximum_marks
    FROM examinations e
    JOIN examination_periods ep
        ON e.examination_period_id = ep.examination_period_id
    JOIN academic_years ay
        ON e.academic_year_id = ay.academic_year_id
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
    LEFT JOIN grading_scales gs
        ON e.grading_scale_id = gs.grading_scale_id
    WHERE e.examination_id = ?
      AND e.status = 'PUBLISHED'
      AND ed.department_id = ?
    LIMIT 1
");

$examStmt->execute([
    $examination_id,
    $department_id
]);

$exam = $examStmt->fetch(PDO::FETCH_ASSOC);

if (!$exam) {
    http_response_code(404);
    die(
        "Examination not found, not published, or you are not authorized to print it."
    );
}

/*
|--------------------------------------------------------------------------
| Results
|--------------------------------------------------------------------------
*/
$resultStmt = $pdo->prepare("
    SELECT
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
    ORDER BY
        st.first_name,
        st.last_name,
        ec.examination_number
");

$resultStmt->execute([$examination_id]);
$results = $resultStmt->fetchAll(PDO::FETCH_ASSOC);

$total_candidates = count($results);
$total_results = 0;
$total_marks = 0;
$highest = null;
$lowest = null;

foreach ($results as $result) {
    if ($result["marks"] !== null) {
        $mark = (float)$result["marks"];
        $total_results++;
        $total_marks += $mark;

        if ($highest === null || $mark > $highest) {
            $highest = $mark;
        }

        if ($lowest === null || $mark < $lowest) {
            $lowest = $mark;
        }
    }
}

$average = $total_results > 0
    ? $total_marks / $total_results
    : null;

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        Print Results | <?php echo e($exam["period_name"]); ?>
    </title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>
        body {
            background: #ffffff;
        }

        .print-page {
            max-width: 1100px;
            margin: 0 auto;
            padding: 30px;
        }

        .print-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-bottom: 20px;
        }

        .print-header {
            padding-bottom: 18px;
            border-bottom: 2px solid #0876d1;
            text-align: center;
        }

        .print-header img {
            width: 62px;
            height: 62px;
            object-fit: contain;
            margin-bottom: 8px;
        }

        .print-header h1 {
            color: #24364e;
            font-size: 22px;
        }

        .print-header h2 {
            margin-top: 5px;
            color: #536174;
            font-size: 16px;
            font-weight: 600;
        }

        .print-header p {
            margin-top: 5px;
            color: #8793a3;
            font-size: 11px;
        }

        .exam-info {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 10px;
            margin: 20px 0;
        }

        .info-box {
            padding: 12px;
            background: #f7f9fb;
            border: 1px solid #e0e6ec;
            border-radius: 7px;
        }

        .info-box span {
            display: block;
            color: #929dad;
            font-size: 9px;
            font-weight: 800;
            text-transform: uppercase;
        }

        .info-box strong {
            display: block;
            margin-top: 4px;
            color: #46566c;
            font-size: 11px;
        }

        .print-summary {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 10px;
            margin-bottom: 20px;
        }

        .summary-box {
            padding: 13px;
            text-align: center;
            border: 1px solid #e0e6ec;
            border-radius: 7px;
        }

        .summary-box span {
            display: block;
            color: #929dad;
            font-size: 9px;
            font-weight: 800;
            text-transform: uppercase;
        }

        .summary-box strong {
            display: block;
            margin-top: 5px;
            color: #24364e;
            font-size: 17px;
        }

        .results-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
        }

        .results-table th,
        .results-table td {
            padding: 9px 8px;
            border: 1px solid #dfe5eb;
            font-size: 10px;
        }

        .results-table th {
            background: #f2f6f9;
            color: #536174;
            text-align: left;
            font-size: 9px;
            text-transform: uppercase;
        }

        .results-table td {
            color: #46566c;
        }

        .print-footer {
            margin-top: 25px;
            padding-top: 15px;
            border-top: 1px solid #dfe5eb;
            display: flex;
            justify-content: space-between;
            color: #8c97a5;
            font-size: 9px;
        }

        @media print {
            .print-actions {
                display: none;
            }

            .print-page {
                max-width: none;
                padding: 0;
            }

            @page {
                size: A4 landscape;
                margin: 12mm;
            }
        }

        @media (max-width: 700px) {
            .exam-info,
            .print-summary {
                grid-template-columns: repeat(2, 1fr);
            }
        }
    </style>
</head>

<body>

<div class="print-page">

    <div class="print-actions">

        <a
            href="dashboard.php"
            class="btn btn-secondary"
        >
            Back to Dashboard
        </a>

        <button
            type="button"
            class="btn btn-primary"
            onclick="window.print()"
        >
            Print
        </button>

    </div>

    <header class="print-header">

        <img
            src="../assets/images/srms-logo.png"
            alt="SRMS"
        >

        <h1>
            District Student Results Management System
        </h1>

        <h2>
            <?php echo e($exam["period_name"]); ?> — Results Report
        </h2>

        <p>
            <?php echo e($exam["department_name"]); ?>
        </p>

    </header>

    <section class="exam-info">

        <div class="info-box">
            <span>Academic Year</span>
            <strong><?php echo e($exam["year_name"]); ?></strong>
        </div>

        <div class="info-box">
            <span>School</span>
            <strong><?php echo e($exam["school_name"]); ?></strong>
        </div>

        <div class="info-box">
            <span>Class</span>
            <strong>
                <?php
                echo e($exam["class_name"]);

                if (!empty($exam["stream"])) {
                    echo " · Stream " . e($exam["stream"]);
                }
                ?>
            </strong>
        </div>

        <div class="info-box">
            <span>Subject</span>
            <strong>
                <?php
                echo e(
                    $exam["subject_code"] .
                    " - " .
                    $exam["subject_name"]
                );
                ?>
            </strong>
        </div>

    </section>

    <section class="print-summary">

        <div class="summary-box">
            <span>Candidates</span>
            <strong><?php echo $total_candidates; ?></strong>
        </div>

        <div class="summary-box">
            <span>Results Recorded</span>
            <strong><?php echo $total_results; ?></strong>
        </div>

        <div class="summary-box">
            <span>Average Mark</span>
            <strong>
                <?php
                echo $average !== null
                    ? number_format($average, 2)
                    : "-";
                ?>
            </strong>
        </div>

        <div class="summary-box">
            <span>Highest / Lowest</span>
            <strong>
                <?php
                echo $highest !== null
                    ? number_format($highest, 2)
                    : "-";
                ?>

                /

                <?php
                echo $lowest !== null
                    ? number_format($lowest, 2)
                    : "-";
                ?>
            </strong>
        </div>

    </section>

    <table class="results-table">

        <thead>
            <tr>
                <th>#</th>
                <th>Examination No.</th>
                <th>Admission No.</th>
                <th>Student Name</th>
                <th>Marks</th>
                <th>Grade</th>
                <th>Remarks</th>
            </tr>
        </thead>

        <tbody>

        <?php if (!empty($results)): ?>

            <?php foreach ($results as $index => $result): ?>

                <tr>

                    <td><?php echo $index + 1; ?></td>

                    <td>
                        <?php
                        echo e($result["examination_number"]);
                        ?>
                    </td>

                    <td>
                        <?php
                        echo e($result["admission_number"]);
                        ?>
                    </td>

                    <td>
                        <?php
                        echo e($result["student_name"]);
                        ?>
                    </td>

                    <td>
                        <?php
                        echo $result["marks"] !== null
                            ? e($result["marks"])
                            : "-";
                        ?>
                    </td>

                    <td>
                        <?php
                        echo !empty($result["grade"])
                            ? e($result["grade"])
                            : "-";
                        ?>
                    </td>

                    <td>
                        <?php
                        echo !empty($result["remarks"])
                            ? e($result["remarks"])
                            : "-";
                        ?>
                    </td>

                </tr>

            <?php endforeach; ?>

        <?php else: ?>

            <tr>
                <td colspan="7" style="text-align:center;">
                    No results recorded.
                </td>
            </tr>

        <?php endif; ?>

        </tbody>

    </table>

    <footer class="print-footer">

        <span>
            Printed from Student Results Management System
        </span>

        <span>
            Generated: <?php echo date("d M Y H:i"); ?>
        </span>

    </footer>

</div>

</body>
</html>
