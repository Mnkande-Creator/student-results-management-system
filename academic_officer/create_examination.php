<?php

require_once "../config/database.php";
require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role_code"] ?? "") !== "ACADEMIC_OFFICER") {
    http_response_code(403);
    die("Access denied.");
}

$user_id = (int)($_SESSION["user_id"] ?? 0);
$school_id = (int)($_SESSION["school_id"] ?? 0);

$first_name = $_SESSION["first_name"] ?? "";
$middle_name = $_SESSION["middle_name"] ?? "";
$last_name = $_SESSION["last_name"] ?? "";
$role_name = $_SESSION["role_name"] ?? "School Academic Officer";

$full_name = trim(
    $first_name . " " .
    ($middle_name !== "" ? $middle_name . " " : "") .
    $last_name
);

if ($full_name === "") {
    $full_name = $_SESSION["username"] ?? "Academic Officer";
}

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

/*
|--------------------------------------------------------------------------
| CSRF
|--------------------------------------------------------------------------
*/
if (empty($_SESSION["csrf_create_examination"])) {
    $_SESSION["csrf_create_examination"] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION["csrf_create_examination"];

$message = "";
$error = "";

/*
|--------------------------------------------------------------------------
| Verify school and department type
|--------------------------------------------------------------------------
*/
$schoolStmt = $pdo->prepare("
    SELECT
        s.school_id,
        s.school_name,
        s.school_code,
        ed.department_type
    FROM schools s
    INNER JOIN education_departments ed
        ON ed.department_id = s.department_id
    WHERE s.school_id = ?
    LIMIT 1
");
$schoolStmt->execute([$school_id]);
$school = $schoolStmt->fetch(PDO::FETCH_ASSOC);

if (!$school) {
    http_response_code(403);
    die("Academic Officer school scope could not be verified.");
}

$departmentType = strtoupper(trim((string)$school["department_type"]));

if (!in_array($departmentType, ["PRIMARY", "SECONDARY"], true)) {
    http_response_code(500);
    die("The school's education department type could not be determined.");
}

/*
|--------------------------------------------------------------------------
| Active academic year
|--------------------------------------------------------------------------
*/
$yearStmt = $pdo->query("
    SELECT academic_year_id, year
    FROM academic_years
    WHERE status = 'ACTIVE'
    ORDER BY academic_year_id DESC
    LIMIT 1
");
$academicYear = $yearStmt->fetch(PDO::FETCH_ASSOC);

if (!$academicYear) {
    http_response_code(500);
    die("No active academic year is configured.");
}

$academicYearId = (int)$academicYear["academic_year_id"];

/*
|--------------------------------------------------------------------------
| Examination periods for the active academic year
|--------------------------------------------------------------------------
*/
$periodStmt = $pdo->prepare("
    SELECT
        ep.examination_period_id,
        ep.period_code,
        ep.period_name,
        ep.term_number,
        ep.description,
        t.term_id,
        t.term_name
    FROM examination_periods ep
    INNER JOIN terms t
        ON t.academic_year_id = ?
       AND t.term_number = ep.term_number
    WHERE t.academic_year_id = ?
    ORDER BY ep.term_number, ep.examination_period_id
");
$periodStmt->execute([$academicYearId, $academicYearId]);
$periods = $periodStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Classes in this school
|--------------------------------------------------------------------------
*/
$classStmt = $pdo->prepare("
    SELECT
        class_id,
        class_name,
        level_number,
        stream
    FROM classes
    WHERE school_id = ?
      AND academic_year_id = ?
    ORDER BY level_number, class_name, stream
");
$classStmt->execute([$school_id, $academicYearId]);
$classes = $classStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Class-subject catalogue for this school
|--------------------------------------------------------------------------
*/
$classSubjectStmt = $pdo->prepare("
    SELECT
        cs.class_subject_id,
        cs.class_id,
        c.class_name,
        c.level_number,
        c.stream,
        s.subject_id,
        s.subject_code,
        s.subject_name
    FROM class_subjects cs
    INNER JOIN classes c
        ON c.class_id = cs.class_id
       AND c.school_id = ?
       AND c.academic_year_id = ?
    INNER JOIN subjects s
        ON s.subject_id = cs.subject_id
    ORDER BY c.level_number, c.class_name, c.stream, s.subject_name
");
$classSubjectStmt->execute([$school_id, $academicYearId]);
$classSubjects = $classSubjectStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Active grading scales for this education level
|--------------------------------------------------------------------------
*/
$scaleStmt = $pdo->prepare("
    SELECT
        grading_scale_id,
        scale_code,
        scale_name,
        education_level,
        maximum_marks
    FROM grading_scales
    WHERE education_level = ?
      AND is_active = 1
    ORDER BY maximum_marks DESC, scale_name
");
$scaleStmt->execute([$departmentType]);
$gradingScales = $scaleStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Create examination
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $postedCsrf = $_POST["csrf_token"] ?? "";

    if (!hash_equals($csrf, $postedCsrf)) {
        $error = "Your session security token is invalid. Please refresh the page and try again.";
    } else {
        $examinationPeriodId = (int)($_POST["examination_period_id"] ?? 0);
        $classSubjectId = (int)($_POST["class_subject_id"] ?? 0);
        $gradingScaleId = (int)($_POST["grading_scale_id"] ?? 0);
        $examinationType = strtoupper(trim((string)($_POST["examination_type"] ?? "")));

        if (!in_array($examinationType, ["REGULAR", "MOCK"], true)) {
            $error = "Please select a valid examination type.";
        } elseif ($examinationPeriodId <= 0 || $classSubjectId <= 0 || $gradingScaleId <= 0) {
            $error = "Please complete all examination fields.";
        }

        /*
        |------------------------------------------------------------------
        | Validate examination period + active term
        |------------------------------------------------------------------
        */
        $selectedPeriod = null;

        if ($error === "") {
            $selectedPeriodStmt = $pdo->prepare("
                SELECT
                    ep.examination_period_id,
                    ep.period_code,
                    ep.period_name,
                    ep.term_number,
                    t.term_id,
                    t.term_name
                FROM examination_periods ep
                INNER JOIN terms t
                    ON t.academic_year_id = ?
                   AND t.term_number = ep.term_number
                WHERE ep.examination_period_id = ?
                  AND t.academic_year_id = ?
                LIMIT 1
            ");
            $selectedPeriodStmt->execute([
                $academicYearId,
                $examinationPeriodId,
                $academicYearId
            ]);
            $selectedPeriod = $selectedPeriodStmt->fetch(PDO::FETCH_ASSOC);

            if (!$selectedPeriod) {
                $error = "The selected examination period is not valid for the active academic year.";
            }
        }

        /*
        |------------------------------------------------------------------
        | Validate class-subject and school scope
        |------------------------------------------------------------------
        */
        $selectedClassSubject = null;

        if ($error === "") {
            $selectedClassSubjectStmt = $pdo->prepare("
                SELECT
                    cs.class_subject_id,
                    cs.class_id,
                    c.class_name,
                    c.level_number,
                    c.stream,
                    c.school_id,
                    c.academic_year_id,
                    cs.subject_id,
                    s.subject_code,
                    s.subject_name
                FROM class_subjects cs
                INNER JOIN classes c
                    ON c.class_id = cs.class_id
                INNER JOIN subjects s
                    ON s.subject_id = cs.subject_id
                WHERE cs.class_subject_id = ?
                  AND c.school_id = ?
                  AND c.academic_year_id = ?
                LIMIT 1
            ");
            $selectedClassSubjectStmt->execute([
                $classSubjectId,
                $school_id,
                $academicYearId
            ]);
            $selectedClassSubject = $selectedClassSubjectStmt->fetch(PDO::FETCH_ASSOC);

            if (!$selectedClassSubject) {
                $error = "The selected class and subject combination is not valid for this school.";
            }
        }

        /*
        |------------------------------------------------------------------
        | Validate grading scale
        |------------------------------------------------------------------
        */
        $selectedScale = null;

        if ($error === "") {
            $selectedScaleStmt = $pdo->prepare("
                SELECT
                    grading_scale_id,
                    scale_code,
                    scale_name,
                    education_level,
                    maximum_marks
                FROM grading_scales
                WHERE grading_scale_id = ?
                  AND education_level = ?
                  AND is_active = 1
                LIMIT 1
            ");
            $selectedScaleStmt->execute([
                $gradingScaleId,
                $departmentType
            ]);
            $selectedScale = $selectedScaleStmt->fetch(PDO::FETCH_ASSOC);

            if (!$selectedScale) {
                $error = "The selected grading scale is not valid for this school.";
            }
        }

        /*
        |------------------------------------------------------------------
        | Enforce the configured Primary grading rule
        |------------------------------------------------------------------
        | Primary Regular/Internal = 100 marks
        | Primary Mock            = 50 marks
        |
        | Secondary currently uses the configured active grading scale.
        |------------------------------------------------------------------
        */
        if ($error === "" && $departmentType === "PRIMARY") {
            $expectedMaximum = $examinationType === "MOCK" ? 50.0 : 100.0;

            if ((float)$selectedScale["maximum_marks"] !== $expectedMaximum) {
                $error =
                    "For Primary " .
                    ($examinationType === "MOCK" ? "Mock" : "Regular/Internal") .
                    " examinations, the grading scale must use " .
                    number_format($expectedMaximum, 0) .
                    " marks.";
            }
        }

        /*
        |------------------------------------------------------------------
        | Create examination and candidates in one transaction
        |------------------------------------------------------------------
        */
        if ($error === "") {
            try {
                $pdo->beginTransaction();

                $insertExam = $pdo->prepare("
                    INSERT INTO examinations (
                        academic_year_id,
                        term_id,
                        examination_period_id,
                        class_subject_id,
                        grading_scale_id,
                        examination_type,
                        status,
                        created_by_user_id
                    )
                    VALUES (?, ?, ?, ?, ?, ?, 'IN_PROGRESS', ?)
                ");

                $insertExam->execute([
                    $academicYearId,
                    (int)$selectedPeriod["term_id"],
                    $examinationPeriodId,
                    $classSubjectId,
                    $gradingScaleId,
                    $examinationType,
                    $user_id
                ]);

                $examinationId = (int)$pdo->lastInsertId();

                /*
                |----------------------------------------------------------
                | Add all active students enrolled in the selected class.
                | Examination number uses the student's unique admission
                | number so it remains stable and identifiable.
                |----------------------------------------------------------
                */
                $candidateStmt = $pdo->prepare("
                    SELECT
                        se.student_id,
                        st.admission_number
                    FROM student_enrollments se
                    INNER JOIN students st
                        ON st.student_id = se.student_id
                    WHERE se.school_id = ?
                      AND se.class_id = ?
                      AND se.academic_year_id = ?
                      AND se.enrollment_status = 'ACTIVE'
                    ORDER BY st.admission_number, st.student_id
                ");

                $candidateStmt->execute([
                    $school_id,
                    (int)$selectedClassSubject["class_id"],
                    $academicYearId
                ]);

                $students = $candidateStmt->fetchAll(PDO::FETCH_ASSOC);

                if (!$students) {
                    throw new RuntimeException(
                        "The selected class has no active students enrolled for the active academic year. The examination was not created."
                    );
                }

                $insertCandidate = $pdo->prepare("
                    INSERT INTO examination_candidates (
                        examination_id,
                        student_id,
                        examination_number
                    )
                    VALUES (?, ?, ?)
                ");

                foreach ($students as $student) {
                    $examinationNumber = (string)$student["admission_number"];

                    if ($examinationNumber === "") {
                        throw new RuntimeException(
                            "A student in the selected class has no admission number. The examination was not created."
                        );
                    }

                    $insertCandidate->execute([
                        $examinationId,
                        (int)$student["student_id"],
                        $examinationNumber
                    ]);
                }

                $pdo->commit();

                $message =
                    "Examination created successfully for " .
                    $selectedClassSubject["class_name"] . " - " .
                    $selectedClassSubject["subject_name"] .
                    ". " . count($students) .
                    " student candidate(s) were registered.";

                $_POST = [];
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $error = $exception->getMessage();

                if (
                    $exception instanceof PDOException &&
                    str_contains(strtolower($exception->getMessage()), "duplicate")
                ) {
                    $error =
                        "This examination already exists for the selected period, class, subject and examination type.";
                }
            }
        }
    }
}

$classSubjectsJson = [];

foreach ($classSubjects as $row) {
    $classId = (string)$row["class_id"];

    if (!isset($classSubjectsJson[$classId])) {
        $classSubjectsJson[$classId] = [];
    }

    $classSubjectsJson[$classId][] = [
        "class_subject_id" => (int)$row["class_subject_id"],
        "subject_id" => (int)$row["subject_id"],
        "subject_code" => $row["subject_code"],
        "subject_name" => $row["subject_name"]
    ];
}

$defaultScaleId = 0;

foreach ($gradingScales as $scale) {
    $maximum = (float)$scale["maximum_marks"];

    if (
        $departmentType === "PRIMARY" &&
        $maximum === 100.0
    ) {
        $defaultScaleId = (int)$scale["grading_scale_id"];
        break;
    }

    if (
        $departmentType === "SECONDARY" &&
        $maximum === 100.0
    ) {
        $defaultScaleId = (int)$scale["grading_scale_id"];
        break;
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Examination | Student Results Management System</title>

    <style>
        :root {
            --navy: #143754;
            --navy-dark: #143754;
            --blue: #0876d1;
            --blue-soft: #edf6ff;
            --green: #16834b;
            --green-soft: #eaf8f0;
            --danger: #b42318;
            --danger-soft: #fff2f1;
            --heading: #25344a;
            --text: #68778a;
            --muted: #96a2b2;
            --border: #dce5ee;
            --background: #f5f8fc;
            --white: #ffffff;
            --shadow: 0 5px 20px rgba(18, 48, 74, .07);
        }

        * {
            box-sizing: border-box;
        }

        html {
            scroll-behavior: smooth;
        }

        body {
            margin: 0;
            background: var(--background);
            color: var(--text);
            font-family: Arial, Helvetica, sans-serif;
            font-size: 14px;
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        button,
        input,
        select {
            font: inherit;
        }

        /* ============================================================
           FIXED SRMS LAYOUT
        ============================================================ */

        .sidebar {
            position: fixed;
            top: 0;
            left: 0;
            bottom: 0;
            width: 250px;
            background: var(--navy);
            color: #fff;
            display: flex;
            flex-direction: column;
            z-index: 1000;
        }

        .sidebar-brand {
            min-height: 80px;
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 18px;
            border-bottom: 1px solid rgba(255,255,255,.10);
        }

        .sidebar-brand img {
            width: 50px;
            height: 50px;
            object-fit: contain;
            flex-shrink: 0;
        }

        .sidebar-brand strong {
            display: block;
            color: #fff;
            font-size: 18px;
            line-height: 1.1;
        }

        .sidebar-brand span {
            display: block;
            margin-top: 4px;
            color: rgba(255,255,255,.65);
            font-size: 11px;
        }

        .nav-label {
            padding: 25px 20px 9px;
            color: rgba(255,255,255,.52);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1px;
            text-transform: uppercase;
        }

        .nav-link {
            min-height: 48px;
            display: flex;
            align-items: center;
            gap: 13px;
            margin: 3px 12px;
            padding: 0 16px;
            border-radius: 9px;
            color: rgba(255,255,255,.82);
            font-size: 14px;
            font-weight: 600;
        }

        .nav-link:hover,
        .nav-link.active {
            background: #17679e;
            color: #fff;
        }

        .nav-icon {
            width: 20px;
            display: inline-flex;
            justify-content: center;
            font-size: 17px;
        }

        .sidebar-bottom {
            margin-top: auto;
            padding: 14px 12px;
        }

        .sidebar-user {
            padding: 13px 14px;
            margin-bottom: 9px;
            background: rgba(255,255,255,.08);
            border: 1px solid rgba(255,255,255,.10);
            border-radius: 9px;
        }

        .sidebar-user strong {
            display: block;
            color: #fff;
            font-size: 13px;
        }

        .sidebar-user span {
            display: block;
            margin-top: 5px;
            color: rgba(255,255,255,.62);
            font-size: 11px;
        }

        .logout-link {
            min-height: 43px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
            background: #fff4f4;
            color: #b42318;
            font-size: 13px;
            font-weight: 700;
        }

        .main {
            width: calc(100% - 250px);
            margin-left: 250px;
            min-height: 100vh;
        }

        .topbar {
            min-height: 80px;
            display: flex;
            align-items: center;
            justify-content: center;
            position: sticky;
            top: 0;
            z-index: 20;
            padding: 0 20px;
            background: var(--navy);
            border-bottom: 2px solid var(--blue);
        }

        .mobile-menu {
            display: none;
            width: 0;
            height: 0;
            padding: 0;
            margin: 0;
            border: 0;
            background: transparent;
        }

        .topbar-title {
            text-align: center;
        }

        .topbar-title h1 {
            margin: 0;
            color: #fff;
            font-size: 24px;
            line-height: 1.2;
            font-weight: 700;
        }

        .topbar-user {
            position: absolute;
            right: 20px;
            top: 50%;
            transform: translateY(-50%);
            display: flex;
            flex-direction: column;
            align-items: flex-end;
        }

        .topbar-user strong {
            color: #fff;
            font-size: 13px;
        }

        .topbar-user span {
            margin-top: 3px;
            color: rgba(255,255,255,.68);
            font-size: 11px;
        }

        .content {
            max-width: 1250px;
            margin: 0 auto;
            padding: 32px 32px 45px;
        }

        /* ============================================================
           PAGE
        ============================================================ */

        .page-hero {
            margin-bottom: 22px;
        }

        .eyebrow {
            display: inline-block;
            margin-bottom: 8px;
            color: var(--blue);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: .9px;
            text-transform: uppercase;
        }

        .page-hero h2 {
            margin: 0;
            color: var(--heading);
            font-size: 27px;
        }

        .page-hero p {
            max-width: 850px;
            margin: 9px 0 0;
            line-height: 1.7;
            color: var(--text);
        }

        .alert {
            margin-bottom: 20px;
            padding: 14px 17px;
            border-radius: 10px;
            border: 1px solid;
            line-height: 1.55;
        }

        .alert-success {
            color: var(--green);
            background: var(--green-soft);
            border-color: #bde4ce;
        }

        .alert-error {
            color: var(--danger);
            background: var(--danger-soft);
            border-color: #efc1bc;
        }

        .card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 15px;
            box-shadow: var(--shadow);
            overflow: hidden;
        }

        .card-header {
            padding: 23px 25px;
            border-bottom: 1px solid var(--border);
        }

        .card-header h3 {
            margin: 0;
            color: var(--heading);
            font-size: 18px;
        }

        .card-header p {
            margin: 7px 0 0;
            color: var(--muted);
            line-height: 1.6;
        }

        .card-body {
            padding: 25px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
        }

        .field.full {
            grid-column: 1 / -1;
        }

        .field label {
            display: block;
            margin-bottom: 8px;
            color: #4d5e73;
            font-size: 13px;
            font-weight: 700;
        }

        .field select {
            width: 100%;
            min-height: 48px;
            padding: 0 13px;
            border: 1px solid #d5dee8;
            border-radius: 8px;
            background: #fff;
            color: #42536a;
            outline: none;
        }

        .field select:focus {
            border-color: var(--blue);
            box-shadow: 0 0 0 3px rgba(8,118,209,.10);
        }

        .field small {
            display: block;
            margin-top: 7px;
            color: var(--muted);
            font-size: 11px;
            line-height: 1.5;
        }

        .exam-summary {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 12px;
            margin-top: 22px;
        }

        .summary-item {
            padding: 14px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #f9fbfd;
        }

        .summary-item span {
            display: block;
            color: var(--muted);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: .6px;
            text-transform: uppercase;
        }

        .summary-item strong {
            display: block;
            margin-top: 5px;
            color: var(--heading);
            font-size: 14px;
        }

        .actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 25px;
        }

        .btn {
            min-height: 44px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0 20px;
            border: 0;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 700;
            text-decoration: none;
        }

        .btn-primary {
            background: var(--blue);
            color: #fff;
        }

        .btn-primary:hover {
            background: #0668b9;
        }

        .btn-secondary {
            background: #edf2f7;
            color: #526176;
        }

        .info-card {
            margin-top: 20px;
            padding: 18px 20px;
            background: var(--blue-soft);
            border: 1px solid #cfe5f7;
            border-radius: 12px;
        }

        .info-card strong {
            color: var(--heading);
        }

        .info-card p {
            margin: 7px 0 0;
            line-height: 1.6;
        }

        .footer {
            margin-top: 30px;
            text-align: center;
            color: var(--muted);
            font-size: 11px;
        }

        @media (max-width: 900px) {
            .mobile-menu {
                position: absolute;
                left: 20px;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                width: 34px;
                height: 34px;
                padding: 0;
                border: 1px solid rgba(255,255,255,.2);
                border-radius: 7px;
                background: transparent;
                color: #fff;
                cursor: pointer;
            }

            .sidebar {
                width: 250px;
                transform: translateX(-100%);
                transition: transform .2s ease;
            }

            .sidebar.open {
                transform: translateX(0);
            }

            .main {
                width: 100%;
                margin-left: 0;
            }

            .topbar {
                justify-content: flex-start;
                padding-left: 20px;
            }

            .topbar-title {
                margin-left: 42px;
            }

            .topbar-user {
                right: 14px;
            }

            .topbar-user strong,
            .topbar-user span {
                display: none;
            }

            .mobile-menu {
                position: absolute;
                left: 20px;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                width: 34px;
                height: 34px;
                border: 1px solid rgba(255,255,255,.2);
                border-radius: 7px;
                background: transparent;
                color: #fff;
                cursor: pointer;
            }

            .form-grid,
            .exam-summary {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 600px) {
            .content {
                padding: 22px 15px 35px;
            }

            .topbar-title h1 {
                font-size: 18px;
            }

            .card-body,
            .card-header {
                padding: 19px;
            }

            .actions {
                flex-direction: column-reverse;
            }

            .actions .btn {
                width: 100%;
            }
        }
    
        /* ============================================================
           SRMS STANDARD ACADEMIC OFFICER SHELL
           Shared with dashboard.php, classes.php and teacher assignments.
        ============================================================ */

        .sidebar {
            width: 250px;
            background: #143754;
            border-right: 1px solid #1b4667;
        }

        .sidebar-brand {
            min-height: 80px;
            padding: 12px 18px;
            background: #143754;
        }

        .sidebar-nav,
        .nav-label {
            background: transparent;
        }

        .nav-link {
            color: rgba(255,255,255,.82);
        }

        .nav-link:hover,
        .nav-link.active {
            background: #17679e;
            color: #fff;
        }

        .main {
            width: calc(100% - 250px);
            margin-left: 250px;
        }

        .topbar {
            min-height: 80px;
            padding: 0 20px;
            background: #143754;
            border-bottom: 2px solid #0876d1;
        }

        .topbar-title h1 {
            color: #fff;
            font-size: 24px;
        }

        .topbar-user {
            right: 20px;
        }

        .content {
            max-width: none;
            padding: 28px 32px 45px;
        }

        .page-hero h2,
        .card-header h3,
        .summary-item strong,
        .info-card strong {
            color: #25344a;
        }

        .btn-primary {
            background: #0876d1;
        }

        .btn-primary:hover {
            background: #0668b9;
        }

        @media (max-width: 900px) {
            .sidebar {
                width: 250px;
            }

            .main {
                width: 100%;
                margin-left: 0;
            }
        }

</style>
</head>

<body>

<aside class="sidebar" id="sidebar">

    <div class="sidebar-brand">
        <img src="../assets/images/srms-logo.png" alt="SRMS Logo">
        <div>
            <strong>SRMS</strong>
            <span>Academic Officer Portal</span>
        </div>
    </div>

    <div class="nav-label">Main Menu</div>

    <nav>
        <a href="dashboard.php" class="nav-link">
            <span class="nav-icon">⌂</span>
            <span>Dashboard</span>
        </a>

        <a href="classes.php" class="nav-link">
            <span class="nav-icon">▦</span>
            <span>Classes</span>
        </a>

        <a href="teacher_assignments.php" class="nav-link">
            <span class="nav-icon">♙</span>
            <span>Teacher Assignments</span>
        </a>

        <a href="create_examination.php" class="nav-link active">
            <span class="nav-icon">✎</span>
            <span>Examinations</span>
        </a>

        <a href="published_results.php" class="nav-link">
            <span class="nav-icon">▤</span>
            <span>Published Results</span>
        </a>

        <a href="dashboard.php#statistics" class="nav-link">
            <span class="nav-icon">▥</span>
            <span>Statistics</span>
        </a>
    </nav>

    <div class="sidebar-bottom">
        <div class="sidebar-user">
            <strong><?php echo e($full_name); ?></strong>
            <span><?php echo e($role_name); ?></span>
        </div>

        <a href="../auth/logout.php" class="logout-link">Logout</a>
    </div>

</aside>

<div class="main">

    <header class="topbar">

        <button
            type="button"
            class="mobile-menu"
            id="mobileMenu"
            aria-label="Open navigation"
        ></button>

        <div class="topbar-title">
            <h1>Student Results Management System</h1>
        </div>

        <div class="topbar-user">
            <strong><?php echo e($full_name); ?></strong>
            <span><?php echo e($role_name); ?></span>
        </div>

    </header>

    <main class="content">

        <section class="page-hero">
            <span class="eyebrow">ACADEMIC OFFICER WORKSPACE</span>
            <h2>Create Examination</h2>
            <p>
                Open an examination for a class and subject. Active students
                enrolled in the selected class will automatically become
                examination candidates.
            </p>
        </section>

        <?php if ($message !== ""): ?>
            <div class="alert alert-success">
                <?php echo e($message); ?>
            </div>
        <?php endif; ?>

        <?php if ($error !== ""): ?>
            <div class="alert alert-error">
                <?php echo e($error); ?>
            </div>
        <?php endif; ?>

        <section class="card">

            <div class="card-header">
                <h3>Examination Details</h3>
                <p>
                    Academic Year:
                    <strong><?php echo e($academicYear["year"]); ?></strong>
                    · Education Level:
                    <strong><?php echo e($departmentType); ?></strong>
                </p>
            </div>

            <div class="card-body">

                <form method="POST" action="create_examination.php" id="createExamForm">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?php echo e($csrf); ?>"
                    >

                    <div class="form-grid">

                        <div class="field">
                            <label for="examination_period_id">Examination Period *</label>

                            <select
                                name="examination_period_id"
                                id="examination_period_id"
                                required
                            >
                                <option value="">Select examination period</option>

                                <?php foreach ($periods as $period): ?>
                                    <option
                                        value="<?php echo (int)$period["examination_period_id"]; ?>"
                                    >
                                        <?php
                                        echo e(
                                            $period["period_name"] .
                                            " — " .
                                            $period["term_name"]
                                        );
                                        ?>
                                    </option>
                                <?php endforeach; ?>

                            </select>

                            <small>
                                Examination periods are configured by academic term.
                            </small>
                        </div>

                        <div class="field">
                            <label for="examination_type">Examination Type *</label>

                            <select
                                name="examination_type"
                                id="examination_type"
                                required
                            >
                                <option value="REGULAR">Regular / Internal Examination</option>
                                <option value="MOCK">Mock Examination</option>
                            </select>

                            <small id="typeHelp">
                                Select the examination type used by your school.
                            </small>
                        </div>

                        <div class="field">
                            <label for="class_id">Class *</label>

                            <select id="class_id" required>
                                <option value="">Select class</option>

                                <?php foreach ($classes as $class): ?>
                                    <option value="<?php echo (int)$class["class_id"]; ?>">
                                        <?php
                                        echo e(
                                            $class["class_name"] .
                                            (!empty($class["stream"])
                                                ? " — Stream " . $class["stream"]
                                                : "")
                                        );
                                        ?>
                                    </option>
                                <?php endforeach; ?>

                            </select>

                            <small>
                                Only classes belonging to this school are listed.
                            </small>
                        </div>

                        <div class="field">
                            <label for="class_subject_id">Subject *</label>

                            <select
                                name="class_subject_id"
                                id="class_subject_id"
                                required
                                disabled
                            >
                                <option value="">Select class first</option>
                            </select>

                            <small>
                                Only subjects assigned to the selected class are available.
                            </small>
                        </div>

                        <div class="field full">
                            <label for="grading_scale_id">Grading Scale *</label>

                            <select
                                name="grading_scale_id"
                                id="grading_scale_id"
                                required
                            >
                                <?php foreach ($gradingScales as $scale): ?>
                                    <option
                                        value="<?php echo (int)$scale["grading_scale_id"]; ?>"
                                        data-max="<?php echo e($scale["maximum_marks"]); ?>"
                                        <?php echo ((int)$scale["grading_scale_id"] === $defaultScaleId) ? "selected" : ""; ?>
                                    >
                                        <?php
                                        echo e(
                                            $scale["scale_name"] .
                                            " — Maximum " .
                                            rtrim(rtrim(number_format((float)$scale["maximum_marks"], 2, ".", ""), "0"), ".") .
                                            " marks"
                                        );
                                        ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>

                            <small id="scaleHelp">
                                The grading scale determines the maximum marks used during result entry.
                            </small>
                        </div>

                    </div>

                    <div class="exam-summary">

                        <div class="summary-item">
                            <span>Examination</span>
                            <strong id="summaryPeriod">Not selected</strong>
                        </div>

                        <div class="summary-item">
                            <span>Class & Subject</span>
                            <strong id="summaryClassSubject">Not selected</strong>
                        </div>

                        <div class="summary-item">
                            <span>Maximum Marks</span>
                            <strong id="summaryMaximum">Not selected</strong>
                        </div>

                    </div>

                    <div class="actions">

                        <a
                            href="dashboard.php#examinations"
                            class="btn btn-secondary"
                        >
                            Cancel
                        </a>

                        <button
                            type="submit"
                            class="btn btn-primary"
                        >
                            Create Examination
                        </button>

                    </div>

                </form>

            </div>

        </section>

        <div class="info-card">
            <strong>What happens after creation?</strong>
            <p>
                The examination is opened as <strong>IN PROGRESS</strong>.
                All active students enrolled in the selected class for the
                current academic year are automatically registered as
                examination candidates. The assigned teacher can then open
                the examination and enter their results.
            </p>
        </div>

        <footer class="footer">
            &copy; <?php echo date("Y"); ?> Student Results Management System
        </footer>

    </main>

</div>

<script>
    const classSubjects = <?php echo json_encode(
        $classSubjectsJson,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ); ?>;

    const classSelect = document.getElementById("class_id");
    const subjectSelect = document.getElementById("class_subject_id");
    const periodSelect = document.getElementById("examination_period_id");
    const typeSelect = document.getElementById("examination_type");
    const scaleSelect = document.getElementById("grading_scale_id");

    const summaryPeriod = document.getElementById("summaryPeriod");
    const summaryClassSubject = document.getElementById("summaryClassSubject");
    const summaryMaximum = document.getElementById("summaryMaximum");
    const scaleHelp = document.getElementById("scaleHelp");

    function updateSubjects() {
        const classId = classSelect.value;

        subjectSelect.innerHTML = "";

        if (!classId || !classSubjects[classId]) {
            subjectSelect.disabled = true;

            const option = document.createElement("option");
            option.value = "";
            option.textContent = "Select class first";
            subjectSelect.appendChild(option);

            updateSummary();
            return;
        }

        subjectSelect.disabled = false;

        const firstOption = document.createElement("option");
        firstOption.value = "";
        firstOption.textContent = "Select subject";
        subjectSelect.appendChild(firstOption);

        classSubjects[classId].forEach(function (item) {
            const option = document.createElement("option");
            option.value = item.class_subject_id;
            option.textContent =
                item.subject_name + " (" + item.subject_code + ")";
            subjectSelect.appendChild(option);
        });

        updateSummary();
    }

    function updateScaleForExamType() {
        const options = Array.from(scaleSelect.options);

        if (!options.length) {
            return;
        }

        const examType = typeSelect.value;

        /*
         * Primary:
         * REGULAR/Internal = 100
         * MOCK = 50
         *
         * Secondary currently defaults to 100-mark grading.
         */
        let expectedMaximum = null;

        if ("<?php echo e($departmentType); ?>" === "PRIMARY") {
            expectedMaximum = examType === "MOCK" ? "50" : "100";
        } else {
            expectedMaximum = "100";
        }

        let matchingOption = null;

        options.forEach(function (option) {
            const max = String(parseFloat(option.dataset.max || ""));

            if (max === expectedMaximum) {
                option.hidden = false;

                if (!matchingOption) {
                    matchingOption = option;
                }
            } else {
                option.hidden = true;
            }
        });

        if (matchingOption) {
            scaleSelect.value = matchingOption.value;
        }

        const label =
            expectedMaximum === "50"
                ? "Primary Mock examinations use a 50-mark grading scale."
                : "The selected examination uses a " +
                  expectedMaximum +
                  "-mark grading scale.";

        scaleHelp.textContent = label;

        updateSummary();
    }

    function updateSummary() {
        const periodOption =
            periodSelect.options[periodSelect.selectedIndex];

        summaryPeriod.textContent =
            periodOption && periodOption.value
                ? periodOption.textContent
                : "Not selected";

        const classOption =
            classSelect.options[classSelect.selectedIndex];

        const subjectOption =
            subjectSelect.options[subjectSelect.selectedIndex];

        if (
            classOption &&
            classOption.value &&
            subjectOption &&
            subjectOption.value
        ) {
            summaryClassSubject.textContent =
                classOption.textContent +
                " · " +
                subjectOption.textContent;
        } else {
            summaryClassSubject.textContent = "Not selected";
        }

        const scaleOption =
            scaleSelect.options[scaleSelect.selectedIndex];

        summaryMaximum.textContent =
            scaleOption && scaleOption.value
                ? parseFloat(scaleOption.dataset.max) + " marks"
                : "Not selected";
    }

    classSelect.addEventListener("change", updateSubjects);
    subjectSelect.addEventListener("change", updateSummary);
    periodSelect.addEventListener("change", updateSummary);
    typeSelect.addEventListener("change", updateScaleForExamType);
    scaleSelect.addEventListener("change", updateSummary);

    updateSubjects();
    updateScaleForExamType();

    const mobileMenu = document.getElementById("mobileMenu");
    const sidebar = document.getElementById("sidebar");

    if (mobileMenu && sidebar) {
        mobileMenu.addEventListener("click", function () {
            sidebar.classList.toggle("open");
        });
    }
</script>

</body>
</html>
