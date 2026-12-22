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
$role_name = $_SESSION["role_name"] ?? "Academic Officer";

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

function assignment_status_class(string $status): string
{
    return $status === "ACTIVE" ? "status-active" : "status-inactive";
}

$message = "";
$error = "";
$editing = null;

if (!isset($_SESSION["assignment_csrf"])) {
    $_SESSION["assignment_csrf"] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION["assignment_csrf"];

/* ------------------------------------------------------------
   Load teachers belonging to this academic officer's school.
------------------------------------------------------------ */
$teacherStmt = $pdo->prepare("
    SELECT DISTINCT
        u.user_id,
        u.username,
        u.first_name,
        u.middle_name,
        u.last_name
    FROM users u
    JOIN user_roles ur
        ON u.user_id = ur.user_id
    JOIN roles r
        ON ur.role_id = r.role_id
    WHERE r.role_code = 'TEACHER'
      AND ur.school_id = ?
    ORDER BY u.first_name, u.last_name, u.username
");
$teacherStmt->execute([$school_id]);
$teachers = $teacherStmt->fetchAll(PDO::FETCH_ASSOC);

/* ------------------------------------------------------------
   Load classes belonging to the academic officer's school.
------------------------------------------------------------ */
$classStmt = $pdo->prepare("
    SELECT
        class_id,
        class_name,
        level_number,
        stream
    FROM classes
    WHERE school_id = ?
    ORDER BY level_number, class_name, stream
");
$classStmt->execute([$school_id]);
$classes = $classStmt->fetchAll(PDO::FETCH_ASSOC);

/* ------------------------------------------------------------
   Load valid class + subject combinations from class_subjects.
   This prevents assigning a subject that is not offered for a class.
------------------------------------------------------------ */
$classSubjectStmt = $pdo->prepare("
    SELECT
        cs.class_subject_id,
        cs.class_id,
        cs.subject_id,
        c.class_name,
        c.level_number,
        c.stream,
        s.subject_code,
        s.subject_name
    FROM class_subjects cs
    JOIN classes c
        ON cs.class_id = c.class_id
    JOIN subjects s
        ON cs.subject_id = s.subject_id
    WHERE c.school_id = ?
    ORDER BY c.level_number, c.class_name, s.subject_name
");
$classSubjectStmt->execute([$school_id]);
$class_subjects = $classSubjectStmt->fetchAll(PDO::FETCH_ASSOC);

/* ------------------------------------------------------------
   POST actions
------------------------------------------------------------ */
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $posted_csrf = $_POST["csrf_token"] ?? "";

    if (!hash_equals($csrf, $posted_csrf)) {
        $error = "Invalid request token. Please refresh the page and try again.";
    } else {
        $action = $_POST["action"] ?? "";

        try {
            /* --------------------------------------------------------
               ADD ASSIGNMENT
            -------------------------------------------------------- */
            if ($action === "add") {
                $teacher_user_id = (int)($_POST["teacher_user_id"] ?? 0);
                $class_id = (int)($_POST["class_id"] ?? 0);
                $subject_id = (int)($_POST["subject_id"] ?? 0);
                $assignment_status = ($_POST["assignment_status"] ?? "ACTIVE") === "INACTIVE"
                    ? "INACTIVE"
                    : "ACTIVE";

                if ($teacher_user_id <= 0 || $class_id <= 0 || $subject_id <= 0) {
                    throw new RuntimeException("Please complete all assignment fields.");
                }

                $validTeacher = $pdo->prepare("
                    SELECT 1
                    FROM users u
                    JOIN user_roles ur ON u.user_id = ur.user_id
                    JOIN roles r ON ur.role_id = r.role_id
                    WHERE u.user_id = ?
                      AND ur.school_id = ?
                      AND r.role_code = 'TEACHER'
                    LIMIT 1
                ");
                $validTeacher->execute([$teacher_user_id, $school_id]);
                if (!$validTeacher->fetchColumn()) {
                    throw new RuntimeException("The selected teacher does not belong to your school.");
                }

                $validClassSubject = $pdo->prepare("
                    SELECT 1
                    FROM class_subjects cs
                    JOIN classes c ON cs.class_id = c.class_id
                    WHERE cs.class_id = ?
                      AND cs.subject_id = ?
                      AND c.school_id = ?
                    LIMIT 1
                ");
                $validClassSubject->execute([$class_id, $subject_id, $school_id]);
                if (!$validClassSubject->fetchColumn()) {
                    throw new RuntimeException("The selected subject is not assigned to the selected class.");
                }

                /*
                   If the exact assignment already exists and is active, do not
                   create a duplicate. If it exists but is inactive, reactivate
                   the historical record instead of creating another row.
                */
                $existing = $pdo->prepare("
                    SELECT ta.assignment_status
                    FROM teacher_assignments ta
                    JOIN classes c ON ta.class_id = c.class_id
                    WHERE ta.teacher_user_id = ?
                      AND ta.class_id = ?
                      AND ta.subject_id = ?
                      AND c.school_id = ?
                    LIMIT 1
                ");
                $existing->execute([
                    $teacher_user_id,
                    $class_id,
                    $subject_id,
                    $school_id
                ]);
                $existingStatus = $existing->fetchColumn();

                if ($existingStatus === 'ACTIVE') {
                    throw new RuntimeException("This teacher already has an active assignment for the selected class and subject.");
                }

                if ($existingStatus === 'INACTIVE') {
                    if ($assignment_status === 'ACTIVE') {
                        $reactivate = $pdo->prepare("
                            UPDATE teacher_assignments ta
                            JOIN classes c ON ta.class_id = c.class_id
                            SET ta.assignment_status = 'ACTIVE',
                                ta.assigned_by_user_id = ?
                            WHERE ta.teacher_user_id = ?
                              AND ta.class_id = ?
                              AND ta.subject_id = ?
                              AND ta.assignment_status = 'INACTIVE'
                              AND c.school_id = ?
                        ");
                        $reactivate->execute([
                            $user_id,
                            $teacher_user_id,
                            $class_id,
                            $subject_id,
                            $school_id
                        ]);

                        if ($reactivate->rowCount() === 0) {
                            throw new RuntimeException("The inactive assignment could not be reactivated.");
                        }

                        $message = "Teacher assignment reactivated successfully.";
                    } else {
                        throw new RuntimeException("This teacher already has an inactive assignment for the selected class and subject.");
                    }
                } else {
                    $insert = $pdo->prepare("
                        INSERT INTO teacher_assignments
                            (teacher_user_id, class_id, subject_id, assignment_status, assigned_by_user_id)
                        VALUES (?, ?, ?, ?, ?)
                    ");
                    $insert->execute([
                        $teacher_user_id,
                        $class_id,
                        $subject_id,
                        $assignment_status,
                        $user_id
                    ]);

                    $message = "Teacher assignment created successfully.";
                }
            }

            /* --------------------------------------------------------
               DEACTIVATE ASSIGNMENT
            -------------------------------------------------------- */
            elseif ($action === "deactivate") {
                $teacher_user_id = (int)($_POST["teacher_user_id"] ?? 0);
                $class_id = (int)($_POST["class_id"] ?? 0);
                $subject_id = (int)($_POST["subject_id"] ?? 0);

                if ($teacher_user_id <= 0 || $class_id <= 0 || $subject_id <= 0) {
                    throw new RuntimeException("Invalid assignment selected.");
                }

                $update = $pdo->prepare("
                    UPDATE teacher_assignments ta
                    JOIN classes c ON ta.class_id = c.class_id
                    SET ta.assignment_status = 'INACTIVE'
                    WHERE ta.teacher_user_id = ?
                      AND ta.class_id = ?
                      AND ta.subject_id = ?
                      AND ta.assignment_status = 'ACTIVE'
                      AND c.school_id = ?
                ");
                $update->execute([
                    $teacher_user_id,
                    $class_id,
                    $subject_id,
                    $school_id
                ]);

                if ($update->rowCount() === 0) {
                    throw new RuntimeException("The active assignment could not be found.");
                }

                $message = "Teacher assignment deactivated successfully.";
            }

            /* --------------------------------------------------------
               CHANGE ASSIGNMENT

               We do not overwrite the old assignment. Instead, the old
               assignment is made INACTIVE and a new assignment is created.
               This preserves the historical meaning of assignments.
            -------------------------------------------------------- */
            elseif ($action === "change") {
                $old_teacher_user_id = (int)($_POST["old_teacher_user_id"] ?? 0);
                $old_class_id = (int)($_POST["old_class_id"] ?? 0);
                $old_subject_id = (int)($_POST["old_subject_id"] ?? 0);

                $new_teacher_user_id = (int)($_POST["new_teacher_user_id"] ?? 0);
                $new_class_id = (int)($_POST["new_class_id"] ?? 0);
                $new_subject_id = (int)($_POST["new_subject_id"] ?? 0);

                if (
                    $old_teacher_user_id <= 0 || $old_class_id <= 0 ||
                    $old_subject_id <= 0 ||
                    $new_teacher_user_id <= 0 || $new_class_id <= 0 ||
                    $new_subject_id <= 0
                ) {
                    throw new RuntimeException("Please provide a complete replacement assignment.");
                }

                $validTeacher = $pdo->prepare("
                    SELECT 1
                    FROM users u
                    JOIN user_roles ur ON u.user_id = ur.user_id
                    JOIN roles r ON ur.role_id = r.role_id
                    WHERE u.user_id = ?
                      AND ur.school_id = ?
                      AND r.role_code = 'TEACHER'
                    LIMIT 1
                ");
                $validTeacher->execute([$new_teacher_user_id, $school_id]);
                if (!$validTeacher->fetchColumn()) {
                    throw new RuntimeException("The selected teacher does not belong to your school.");
                }

                $validClassSubject = $pdo->prepare("
                    SELECT 1
                    FROM class_subjects cs
                    JOIN classes c ON cs.class_id = c.class_id
                    WHERE cs.class_id = ?
                      AND cs.subject_id = ?
                      AND c.school_id = ?
                    LIMIT 1
                ");
                $validClassSubject->execute([$new_class_id, $new_subject_id, $school_id]);
                if (!$validClassSubject->fetchColumn()) {
                    throw new RuntimeException("The selected subject is not assigned to the selected class.");
                }

                $duplicate = $pdo->prepare("
                    SELECT 1
                    FROM teacher_assignments ta
                    JOIN classes c ON ta.class_id = c.class_id
                    WHERE ta.teacher_user_id = ?
                      AND ta.class_id = ?
                      AND ta.subject_id = ?
                      AND ta.assignment_status = 'ACTIVE'
                      AND c.school_id = ?
                    LIMIT 1
                ");
                $duplicate->execute([
                    $new_teacher_user_id,
                    $new_class_id,
                    $new_subject_id,
                    $school_id
                ]);

                if ($duplicate->fetchColumn()) {
                    throw new RuntimeException("The replacement assignment already exists as an active assignment.");
                }

                $pdo->beginTransaction();

                $deactivate = $pdo->prepare("
                    UPDATE teacher_assignments ta
                    JOIN classes c ON ta.class_id = c.class_id
                    SET ta.assignment_status = 'INACTIVE'
                    WHERE ta.teacher_user_id = ?
                      AND ta.class_id = ?
                      AND ta.subject_id = ?
                      AND ta.assignment_status = 'ACTIVE'
                      AND c.school_id = ?
                ");
                $deactivate->execute([
                    $old_teacher_user_id,
                    $old_class_id,
                    $old_subject_id,
                    $school_id
                ]);

                if ($deactivate->rowCount() === 0) {
                    $pdo->rollBack();
                    throw new RuntimeException("The original active assignment could not be found.");
                }

                $insert = $pdo->prepare("
                    INSERT INTO teacher_assignments
                        (teacher_user_id, class_id, subject_id, assignment_status, assigned_by_user_id)
                    VALUES (?, ?, ?, 'ACTIVE', ?)
                ");
                $insert->execute([
                    $new_teacher_user_id,
                    $new_class_id,
                    $new_subject_id,
                    $user_id
                ]);

                $pdo->commit();
                $message = "Teacher assignment changed successfully.";
            }
            else {
                throw new RuntimeException("Invalid assignment action.");
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

/* ------------------------------------------------------------
   Optional edit target from URL. This is only used to pre-fill the
   change form; the server still validates everything on POST.
------------------------------------------------------------ */
if (isset($_GET["edit"]) && $_GET["edit"] === "1") {
    $edit_teacher = (int)($_GET["teacher_user_id"] ?? 0);
    $edit_class = (int)($_GET["class_id"] ?? 0);
    $edit_subject = (int)($_GET["subject_id"] ?? 0);

    $editStmt = $pdo->prepare("
        SELECT
            ta.teacher_user_id,
            ta.class_id,
            ta.subject_id,
            ta.assignment_status,
            u.first_name,
            u.middle_name,
            u.last_name,
            c.class_name,
            s.subject_code,
            s.subject_name
        FROM teacher_assignments ta
        JOIN users u ON ta.teacher_user_id = u.user_id
        JOIN classes c ON ta.class_id = c.class_id
        JOIN subjects s ON ta.subject_id = s.subject_id
        WHERE ta.teacher_user_id = ?
          AND ta.class_id = ?
          AND ta.subject_id = ?
          AND c.school_id = ?
        LIMIT 1
    ");
    $editStmt->execute([
        $edit_teacher,
        $edit_class,
        $edit_subject,
        $school_id
    ]);
    $editing = $editStmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/* ------------------------------------------------------------
   Load assignment list after any mutation.
------------------------------------------------------------ */
$assignmentStmt = $pdo->prepare("
    SELECT
        ta.teacher_user_id,
        ta.class_id,
        ta.subject_id,
        ta.assignment_status,
        u.username,
        u.first_name,
        u.middle_name,
        u.last_name,
        c.class_name,
        c.level_number,
        c.stream,
        s.subject_code,
        s.subject_name
    FROM teacher_assignments ta
    JOIN users u
        ON ta.teacher_user_id = u.user_id
    JOIN classes c
        ON ta.class_id = c.class_id
    JOIN subjects s
        ON ta.subject_id = s.subject_id
    WHERE c.school_id = ?
    ORDER BY
        ta.assignment_status ASC,
        c.level_number,
        c.class_name,
        s.subject_name,
        u.last_name,
        u.first_name
");
$assignmentStmt->execute([$school_id]);
$assignments = $assignmentStmt->fetchAll(PDO::FETCH_ASSOC);

$active_count = 0;
$inactive_count = 0;
foreach ($assignments as $assignment) {
    if ($assignment["assignment_status"] === "ACTIVE") {
        $active_count++;
    } else {
        $inactive_count++;
    }
}

/*
   Group assignment records by teacher for a cleaner Academic Officer view.
   The database still stores one record per teacher/class/subject assignment;
   this grouping only changes how the records are presented on the page.
*/
$teacherGroups = [];
foreach ($assignments as $assignment) {
    $teacherId = (int)$assignment["teacher_user_id"];

    if (!isset($teacherGroups[$teacherId])) {
        $teacherGroups[$teacherId] = [
            "teacher_user_id" => $teacherId,
            "username" => $assignment["username"],
            "first_name" => $assignment["first_name"],
            "middle_name" => $assignment["middle_name"],
            "last_name" => $assignment["last_name"],
            "assignments" => [],
            "active_count" => 0,
            "inactive_count" => 0,
            "class_ids" => [],
            "subject_ids" => []
        ];
    }

    $teacherGroups[$teacherId]["assignments"][] = $assignment;
    $teacherGroups[$teacherId]["class_ids"][(int)$assignment["class_id"]] = true;
    $teacherGroups[$teacherId]["subject_ids"][(int)$assignment["subject_id"]] = true;

    if ($assignment["assignment_status"] === "ACTIVE") {
        $teacherGroups[$teacherId]["active_count"]++;
    } else {
        $teacherGroups[$teacherId]["inactive_count"]++;
    }
}

/* Sort the grouped teacher list alphabetically. */
usort($teacherGroups, function ($a, $b) {
    return strcasecmp(
        trim($a["last_name"] . " " . $a["first_name"]),
        trim($b["last_name"] . " " . $b["first_name"])
    );
});

/* Map subjects to classes for the change/add form. */
$classSubjectJson = [];
foreach ($class_subjects as $cs) {
    $classId = (string)$cs["class_id"];
    if (!isset($classSubjectJson[$classId])) {
        $classSubjectJson[$classId] = [];
    }
    $classSubjectJson[$classId][] = [
        "subject_id" => (int)$cs["subject_id"],
        "label" => $cs["subject_code"] . " - " . $cs["subject_name"]
    ];
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Teacher Assignments | Student Results Management System</title>
    <style>
        :root {
            --navy: #102a43;
            --navy-dark: #0d2740;
            --blue: #0876d1;
            --blue-dark: #0667b7;
            --blue-soft: #edf6ff;
            --heading: #4d5868;
            --text: #68778b;
            --muted: #9aa8b8;
            --page: #f7f9fc;
            --white: #ffffff;
            --border: #e1e7ee;
            --success: #16794c;
            --success-bg: #ecf9f2;
            --danger: #b42318;
            --danger-bg: #fff1f0;
            --shadow: 0 8px 25px rgba(24, 55, 82, 0.07);
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        html, body { min-height: 100%; }

        body {
            font-family: "Poppins", "Segoe UI", Arial, Helvetica, sans-serif;
            background: var(--page);
            color: var(--text);
        }

        a { color: inherit; text-decoration: none; }
        button, input, select { font: inherit; }

        .app {
            min-height: 100vh;
            display: flex;
        }

        /* =========================================================
           SIDEBAR — matched to Academic Officer dashboard
        ========================================================== */
        .sidebar {
            width: 272px;
            min-height: 100vh;
            position: fixed;
            left: 0;
            top: 0;
            bottom: 0;
            background: var(--navy);
            z-index: 20;
            display: flex;
            flex-direction: column;
        }

        .sidebar-brand {
            min-height: 98px;
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 16px 24px;
            border-bottom: 1px solid rgba(255,255,255,.08);
        }

        .brand-mark {
            width: 48px;
            height: 48px;
            border-radius: 50%;
            display: grid;
            place-items: center;
            background: #fff;
            color: var(--blue);
            font-weight: 800;
            font-size: 17px;
            overflow: hidden;
            flex: 0 0 auto;
        }

        .brand-mark img {
            width: 100%;
            height: 100%;
            object-fit: contain;
        }

        .brand-text strong {
            display: block;
            color: #fff;
            font-size: 16px;
            font-weight: 800;
        }

        .brand-text span {
            display: block;
            color: #91a6bb;
            font-size: 11px;
            margin-top: 3px;
        }

        .nav {
            padding: 26px 14px;
        }

        .nav::before {
            content: "MAIN MENU";
            display: block;
            color: #7890a6;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .1em;
            margin: 0 14px 10px;
        }

        .nav-link {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 13px 15px;
            border-radius: 9px;
            color: #c7d3df;
            font-size: 13px;
            margin-bottom: 5px;
            transition: background .15s ease, color .15s ease;
        }

        .nav-link:hover {
            background: rgba(20,125,204,.16);
            color: #fff;
        }

        .nav-link.active {
            background: var(--blue);
            color: #fff;
        }

        .nav-icon {
            width: 20px;
            text-align: center;
            font-size: 16px;
            opacity: .95;
        }

        .sidebar-bottom {
            margin-top: auto;
            padding: 14px 15px 16px;
            border-top: 1px solid rgba(255,255,255,.06);
        }

        .sidebar-user {
            background: #fff;
            border-radius: 9px;
            padding: 13px 15px;
        }

        .sidebar-user strong {
            display: block;
            color: var(--heading);
            font-size: 12px;
        }

        .sidebar-user span {
            display: block;
            color: var(--muted);
            font-size: 10px;
            margin-top: 4px;
        }

        .logout-link {
            display: block;
            margin-top: 9px;
            background: #fff;
            border-radius: 9px;
            padding: 11px 15px;
            color: var(--danger);
            font-size: 11px;
            font-weight: 700;
            text-align: center;
        }

        /* =========================================================
           MAIN / TOPBAR — matched to dashboard
        ========================================================== */
        .main {
            margin-left: 272px;
            width: calc(100% - 272px);
            min-height: 100vh;
        }

        .topbar {
            min-height: 98px;
            position: relative;
            background: var(--navy);
            border-bottom: 2px solid var(--blue);
            padding: 0 34px;
            display: flex;
            justify-content: flex-end;
            align-items: center;
            gap: 20px;
        }

        .topbar-left {
            position: absolute;
            left: 50%;
            top: 50%;
            transform: translate(-50%, -50%);
            width: max-content;
            text-align: center;
        }

        .topbar h1 {
            color: #fff;
            font-size: 24px;
            font-weight: 800;
            white-space: nowrap;
        }

        .topbar-right {
            margin-left: auto;
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .topbar-user {
            text-align: right;
        }

        .topbar-user strong {
            display: block;
            color: #fff;
            font-size: 12px;
            font-weight: 800;
        }

        .topbar-user span {
            display: block;
            color: #91a6bb;
            font-size: 10px;
            margin-top: 3px;
        }


        .content {
            padding: 36px 34px 44px;
            max-width: none;
            margin: 0 auto;
        }

        .welcome {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 15px;
            padding: 25px 28px;
            box-shadow: var(--shadow);
            margin-bottom: 22px;
        }

        .eyebrow {
            display: inline-block;
            color: #fff;
            background: var(--blue);
            border-radius: 999px;
            padding: 7px 12px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .03em;
        }

        .welcome h2 {
            margin-top: 10px;
            color: var(--heading);
            font-size: 23px;
        }

        .welcome p {
            margin-top: 8px;
            max-width: 820px;
            line-height: 1.65;
            font-size: 13px;
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 16px;
            margin-bottom: 22px;
        }

        .summary-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 13px;
            padding: 18px 20px;
            display: flex;
            gap: 13px;
            align-items: center;
            box-shadow: var(--shadow);
        }

        .summary-icon {
            width: 42px;
            height: 42px;
            border-radius: 10px;
            background: var(--blue-soft);
            color: var(--blue);
            display: grid;
            place-items: center;
            font-size: 18px;
            font-weight: 700;
        }

        .summary-card h3 {
            color: var(--heading);
            font-size: 12px;
        }

        .summary-card .number {
            color: var(--blue);
            font-size: 24px;
            font-weight: 800;
            margin-top: 2px;
        }

        .summary-card p {
            color: var(--muted);
            font-size: 10px;
            margin-top: 2px;
        }

        .card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 14px;
            box-shadow: var(--shadow);
            margin-bottom: 22px;
            overflow: hidden;
        }

        .card-header {
            padding: 20px 23px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            gap: 20px;
            align-items: center;
        }

        .card-header h2 {
            color: var(--heading);
            font-size: 16px;
        }

        .card-header p {
            margin-top: 4px;
            color: var(--muted);
            font-size: 11px;
        }

        .card-body { padding: 23px; }

        .alert {
            padding: 12px 15px;
            border-radius: 9px;
            margin-bottom: 18px;
            font-size: 12px;
        }

        .alert-success {
            background: var(--success-bg);
            color: var(--success);
            border: 1px solid #ccebdd;
        }

        .alert-error {
            background: var(--danger-bg);
            color: var(--danger);
            border: 1px solid #f2c7c4;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
        }

        .form-group label {
            display: block;
            color: var(--heading);
            font-size: 11px;
            font-weight: 700;
            margin-bottom: 7px;
        }

        .form-group select,
        .form-group input {
            width: 100%;
            border: 1px solid #d7dee7;
            border-radius: 8px;
            padding: 10px 11px;
            background: #fff;
            color: var(--text);
            outline: none;
            font-size: 12px;
        }

        .form-group select:focus,
        .form-group input:focus {
            border-color: var(--blue);
            box-shadow: 0 0 0 3px rgba(20,125,204,.08);
        }

        .subject-search {
            margin-bottom: 7px;
        }

        .subject-search:disabled {
            background: #f4f6f8;
            color: #9aa8b8;
            cursor: not-allowed;
        }

        .field-help {
            display: block;
            margin-top: 5px;
            color: var(--muted);
            font-size: 9px;
            line-height: 1.4;
        }

        .form-group select option[hidden] {
            display: none;
        }

        .form-actions {
            margin-top: 18px;
            display: flex;
            gap: 9px;
            flex-wrap: wrap;
        }

        .btn {
            border: 0;
            border-radius: 8px;
            padding: 9px 13px;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        .btn-primary {
            background: var(--blue);
            color: #fff;
        }

        .btn-primary:hover { background: var(--blue-dark); }

        .btn-secondary {
            background: #f1f4f8;
            color: #5d6979;
        }

        .btn-danger {
            background: var(--danger-bg);
            color: var(--danger);
        }

        .btn-small {
            padding: 7px 9px;
            font-size: 10px;
        }

        .edit-banner {
            background: var(--blue-soft);
            border: 1px solid #cfe4f7;
            border-radius: 10px;
            padding: 13px 15px;
            margin-bottom: 17px;
        }

        .edit-banner strong {
            color: var(--heading);
            font-size: 12px;
        }

        .edit-banner p {
            margin-top: 4px;
            font-size: 11px;
        }

        .table-wrap { overflow-x: auto; }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 900px;
        }

        th {
            text-align: left;
            background: #f8fafc;
            color: #697587;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: .04em;
            padding: 12px 13px;
            border-bottom: 1px solid var(--border);
        }

        td {
            padding: 13px;
            border-bottom: 1px solid #edf0f4;
            color: #667284;
            font-size: 11px;
            vertical-align: middle;
        }

        tbody tr:hover { background: #fbfdff; }

        .primary-cell {
            display: block;
            color: var(--heading);
            font-weight: 700;
        }

        .secondary-cell {
            display: block;
            color: var(--muted);
            font-size: 10px;
            margin-top: 3px;
        }

        .status {
            display: inline-flex;
            padding: 5px 8px;
            border-radius: 999px;
            font-size: 9px;
            font-weight: 800;
        }

        .status-active {
            color: var(--success);
            background: var(--success-bg);
        }

        .status-inactive {
            color: #667085;
            background: #f1f3f6;
        }

        .action-group {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
        }

        .inline-form { display: inline; }

        .teacher-row {
            cursor: pointer;
            transition: background .15s ease;
        }

        .teacher-row:hover { background: #f8fbff; }

        .teacher-name-button {
            border: 0;
            background: transparent;
            padding: 0;
            color: var(--blue);
            font: inherit;
            font-weight: 700;
            cursor: pointer;
            text-align: left;
        }

        .teacher-name-button:hover { text-decoration: underline; }

        .expand-icon {
            display: inline-grid;
            place-items: center;
            width: 22px;
            height: 22px;
            margin-right: 8px;
            border-radius: 6px;
            background: var(--blue-soft);
            color: var(--blue);
            font-size: 11px;
            font-weight: 800;
            vertical-align: middle;
            transition: transform .15s ease;
        }

        .teacher-row.is-open .expand-icon {
            transform: rotate(90deg);
        }

        .teacher-details-row { display: none; }
        .teacher-details-row.is-open { display: table-row; }

        .teacher-details-cell {
            padding: 0 !important;
            background: #fbfdff;
            border-bottom: 1px solid var(--border);
        }

        .teacher-details {
            margin: 0 13px 14px 13px;
            border: 1px solid #dce7f1;
            border-radius: 10px;
            overflow: hidden;
            background: #fff;
        }

        .teacher-details-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            padding: 12px 14px;
            background: var(--blue-soft);
            border-bottom: 1px solid #dce7f1;
        }

        .teacher-details-header strong {
            color: var(--heading);
            font-size: 11px;
        }

        .teacher-details-header span {
            color: var(--muted);
            font-size: 10px;
        }

        .teacher-details table { min-width: 760px; }

        .teacher-details th {
            background: #f8fafc;
            font-size: 9px;
            padding: 9px 11px;
        }

        .teacher-details td {
            padding: 10px 11px;
            font-size: 10px;
        }

        .teacher-summary {
            display: flex;
            gap: 7px;
            flex-wrap: wrap;
        }

        .teacher-summary-badge {
            display: inline-flex;
            align-items: center;
            padding: 5px 8px;
            border-radius: 999px;
            background: #fff;
            border: 1px solid #d6e5f2;
            color: #637184;
            font-size: 9px;
            font-weight: 700;
        }

        .empty {
            text-align: center;
            padding: 35px 20px;
            color: var(--muted);
            font-size: 12px;
        }

        .footer {
            padding: 4px 0 20px;
            text-align: center;
            color: var(--muted);
            font-size: 10px;
        }

        .mobile-menu {
            display: none;
            border: 0;
            background: transparent;
            font-size: 22px;
            color: #fff;
            cursor: pointer;
        }

        @media (max-width: 950px) {
            .sidebar {
                width: 272px;
                transform: translateX(-100%);
                transition: transform .2s ease;
            }

            .sidebar.open { transform: translateX(0); }

            .main {
                margin-left: 0;
                width: 100%;
            }

            .mobile-menu { display: inline-block; }

            .topbar { padding: 16px 20px; }

            .content { padding: 20px; }

            .summary-grid { grid-template-columns: 1fr; }
        }

        @media (max-width: 650px) {
            .form-grid { grid-template-columns: 1fr; }

            .topbar-user { display: none; }

            .welcome h2 { font-size: 20px; }

            .card-header,
            .card-body { padding: 18px; }
        }
    
        /* ============================================================
           SRMS STANDARD ACADEMIC OFFICER SHELL
           Navy: #143754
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
            border-bottom: 1px solid rgba(255,255,255,.08);
        }

        .sidebar-brand-text strong {
            color: #ffffff;
        }

        .sidebar-brand-text span {
            color: #a9bdcf;
        }

        .sidebar-nav {
            padding: 28px 16px;
        }

        .nav-label {
            color: #7892a8;
        }

        .nav-link {
            color: #d6e2ec;
        }

        .nav-link:hover {
            background: #174568;
            color: #ffffff;
        }

        .nav-link.active {
            background: #1769a5;
            color: #ffffff;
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
            color: #ffffff;
        }

        .topbar-user strong {
            color: #ffffff;
        }

        .topbar-user span {
            color: #a9bdcf;
        }

        .content {
            padding: 28px;
        }

        @media (max-width: 850px) {
            .sidebar {
                width: 250px;
            }

            .main {
                width: 100%;
                margin-left: 0;
            }

            .topbar {
                padding: 0 20px;
            }

            .content {
                padding: 20px;
            }
        }

</style>
</head>
<body>
<div class="app">
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <div class="brand-mark">
                <img src="../assets/images/srms-logo.png" alt="SRMS">
            </div>
            <div class="brand-text">
                <strong>SRMS</strong>
                <span>Academic Officer Portal</span>
            </div>
        </div>

        <nav class="nav">
            <a href="dashboard.php" class="nav-link">
                <span class="nav-icon">⌂</span><span>Dashboard</span>
            </a>
            <a href="classes.php" class="nav-link">
                <span class="nav-icon">▦</span><span>Classes</span>
            </a>
            <a href="teacher_assignments.php" class="nav-link active">
                <span class="nav-icon">♟</span><span>Teacher Assignments</span>
            </a>
            <a href="create_examination.php" class="nav-link">
                <span class="nav-icon">✎</span><span>Examinations</span>
            </a>
            <a href="published_results.php" class="nav-link">
                <span class="nav-icon">▤</span><span>Published Results</span>
            </a>
            <a href="dashboard.php#statistics" class="nav-link">
                <span class="nav-icon">▥</span><span>Statistics</span>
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
            <div class="topbar-left">
                <button type="button" class="mobile-menu" id="mobileMenu" aria-label="Open navigation">☰</button>
                <div>
                    <h1>Student Results Management System</h1>
                </div>
            </div>
            <div class="topbar-right">
                <div class="topbar-user">
                    <strong><?php echo e($full_name); ?></strong>
                    <span><?php echo e($role_name); ?></span>
                </div>
 
            </div>
        </header>

        <main class="content">
            <section class="welcome">
                <div class="eyebrow">ACADEMIC OFFICER WORKSPACE</div>
                <h2>Teacher Assignments</h2>
                <p>
                    Assign teachers to the classes and subjects they are responsible for.
                    Active assignments determine which class and subject combinations a teacher
                    is authorized to manage in the results workflow.
                </p>
            </section>

            <?php if ($message !== ""): ?>
                <div class="alert alert-success"><?php echo e($message); ?></div>
            <?php endif; ?>

            <?php if ($error !== ""): ?>
                <div class="alert alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>

            <section class="summary-grid">
                <div class="summary-card">
                    <div class="summary-icon">◈</div>
                    <div>
                        <h3>Active Assignments</h3>
                        <div class="number"><?php echo $active_count; ?></div>
                        <p>Teachers currently authorized</p>
                    </div>
                </div>
                <div class="summary-card">
                    <div class="summary-icon">▦</div>
                    <div>
                        <h3>Inactive Assignments</h3>
                        <div class="number"><?php echo $inactive_count; ?></div>
                        <p>Historical or inactive records</p>
                    </div>
                </div>
                <div class="summary-card">
                    <div class="summary-icon">✓</div>
                    <div>
                        <h3>Teachers</h3>
                        <div class="number"><?php echo count($teachers); ?></div>
                        <p>Teachers in your school</p>
                    </div>
                </div>
            </section>

            <section class="card" id="assignment-form">
                <div class="card-header">
                    <div>
                        <h2><?php echo $editing ? "Change Teacher Assignment" : "Create Teacher Assignment"; ?></h2>
                        <p><?php echo $editing ? "Replace the selected assignment without deleting its history." : "Create an active or inactive teacher class-subject assignment."; ?></p>
                    </div>
                </div>
                <div class="card-body">
                    <?php if ($editing): ?>
                        <div class="edit-banner">
                            <strong>Changing assignment for <?php echo e(trim(($editing["first_name"] ?? "") . " " . ($editing["last_name"] ?? ""))); ?></strong>
                            <p>
                                Current: <?php echo e($editing["class_name"]); ?> ·
                                <?php echo e($editing["subject_code"] . " - " . $editing["subject_name"]); ?> ·
                            </p>
                        </div>

                        <form method="POST" action="teacher_assignments.php">
                            <input type="hidden" name="csrf_token" value="<?php echo e($csrf); ?>">
                            <input type="hidden" name="action" value="change">
                            <input type="hidden" name="old_teacher_user_id" value="<?php echo (int)$editing["teacher_user_id"]; ?>">
                            <input type="hidden" name="old_class_id" value="<?php echo (int)$editing["class_id"]; ?>">
                            <input type="hidden" name="old_subject_id" value="<?php echo (int)$editing["subject_id"]; ?>">

                            <div class="form-grid">
                                <div class="form-group">
                                    <label for="new_teacher_user_id">Teacher</label>
                                    <select name="new_teacher_user_id" id="new_teacher_user_id" required>
                                        <option value="">Select teacher</option>
                                        <?php foreach ($teachers as $teacher): ?>
                                            <?php $teacherName = trim($teacher["first_name"] . " " . ($teacher["middle_name"] ? $teacher["middle_name"] . " " : "") . $teacher["last_name"]); ?>
                                            <option value="<?php echo (int)$teacher["user_id"]; ?>" <?php echo ((int)$editing["teacher_user_id"] === (int)$teacher["user_id"]) ? "selected" : ""; ?>>
                                                <?php echo e($teacherName . " (" . $teacher["username"] . ")"); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="form-group">
                                    <label for="new_class_id">Class</label>
                                    <select name="new_class_id" id="new_class_id" required>
                                        <option value="">Select class</option>
                                        <?php foreach ($classes as $class): ?>
                                            <option value="<?php echo (int)$class["class_id"]; ?>" <?php echo ((int)$editing["class_id"] === (int)$class["class_id"]) ? "selected" : ""; ?>>
                                                <?php echo e($class["class_name"] . (!empty($class["stream"]) ? " · Stream " . $class["stream"] : "")); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="form-group subject-picker">
                                    <label for="new_subject_search">Subject</label>
                                    <input
                                        type="search"
                                        id="new_subject_search"
                                        class="subject-search"
                                        placeholder="Search subject..."
                                        autocomplete="off"
                                        disabled
                                    >
                                    <select name="new_subject_id" id="new_subject_id" data-selected="<?php echo (int)$editing["subject_id"]; ?>" required>
                                        <option value="">Select subject</option>
                                    </select>
                                    <small class="field-help">Search by subject name or code.</small>
                                </div>
                            </div>

                            <div class="form-actions">
                                <button type="submit" class="btn btn-primary">Save Change</button>
                                <a href="teacher_assignments.php" class="btn btn-secondary">Cancel</a>
                            </div>
                        </form>
                    <?php else: ?>
                        <form method="POST" action="teacher_assignments.php">
                            <input type="hidden" name="csrf_token" value="<?php echo e($csrf); ?>">
                            <input type="hidden" name="action" value="add">

                            <div class="form-grid">
                                <div class="form-group">
                                    <label for="teacher_user_id">Teacher</label>
                                    <select name="teacher_user_id" id="teacher_user_id" required>
                                        <option value="">Select teacher</option>
                                        <?php foreach ($teachers as $teacher): ?>
                                            <?php $teacherName = trim($teacher["first_name"] . " " . ($teacher["middle_name"] ? $teacher["middle_name"] . " " : "") . $teacher["last_name"]); ?>
                                            <option value="<?php echo (int)$teacher["user_id"]; ?>">
                                                <?php echo e($teacherName . " (" . $teacher["username"] . ")"); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="form-group">
                                    <label for="class_id">Class</label>
                                    <select name="class_id" id="class_id" required>
                                        <option value="">Select class</option>
                                        <?php foreach ($classes as $class): ?>
                                            <option value="<?php echo (int)$class["class_id"]; ?>">
                                                <?php echo e($class["class_name"] . (!empty($class["stream"]) ? " · Stream " . $class["stream"] : "")); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="form-group subject-picker">
                                    <label for="subject_search">Subject</label>
                                    <input
                                        type="search"
                                        id="subject_search"
                                        class="subject-search"
                                        placeholder="Search subject..."
                                        autocomplete="off"
                                        disabled
                                    >
                                    <select name="subject_id" id="subject_id" required>
                                        <option value="">Select class first</option>
                                    </select>
                                    <small class="field-help">Select a class, then search by subject name or code.</small>
                                </div>

                                <div class="form-group">
                                    <label for="assignment_status">Status</label>
                                    <select name="assignment_status" id="assignment_status">
                                        <option value="ACTIVE" selected>Active</option>
                                        <option value="INACTIVE">Inactive</option>
                                    </select>
                                </div>
                            </div>

                            <div class="form-actions">
                                <button type="submit" class="btn btn-primary">Create Assignment</button>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </section>

            <section class="card">
                <div class="card-header">
                    <div>
                        <h2>Teacher Assignments</h2>
                        <p>Each teacher appears once. Select a teacher to view all class and subject assignments.</p>
                    </div>
                </div>
                <div class="card-body" style="padding:0;">
                    <?php if (!empty($teacherGroups)): ?>
                        <div class="table-wrap">
                            <table>
                                <thead>
                                <tr>
                                    <th>Teacher</th>
                                    <th>Classes</th>
                                    <th>Subjects</th>
                                    <th>Assignments</th>
                                    <th>Status</th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($teacherGroups as $teacherGroup): ?>
                                    <?php
                                    $teacherId = (int)$teacherGroup["teacher_user_id"];
                                    $teacherName = trim(
                                        $teacherGroup["first_name"] . " " .
                                        ($teacherGroup["middle_name"] ? $teacherGroup["middle_name"] . " " : "") .
                                        $teacherGroup["last_name"]
                                    );
                                    if ($teacherName === "") {
                                        $teacherName = $teacherGroup["username"];
                                    }
                                    $detailId = "teacher-details-" . $teacherId;
                                    ?>
                                    <tr class="teacher-row" data-details-id="<?php echo e($detailId); ?>" aria-expanded="false">
                                        <td>
                                            <button type="button" class="teacher-name-button" aria-controls="<?php echo e($detailId); ?>">
                                                <span class="expand-icon">▶</span><?php echo e($teacherName); ?>
                                            </button>
                                            <span class="secondary-cell"><?php echo e($teacherGroup["username"]); ?></span>
                                        </td>
                                        <td>
                                            <span class="primary-cell"><?php echo count($teacherGroup["class_ids"]); ?></span>
                                            <span class="secondary-cell">Unique classes</span>
                                        </td>
                                        <td>
                                            <span class="primary-cell"><?php echo count($teacherGroup["subject_ids"]); ?></span>
                                            <span class="secondary-cell">Unique subjects</span>
                                        </td>
                                        <td>
                                            <span class="primary-cell"><?php echo count($teacherGroup["assignments"]); ?></span>
                                            <span class="secondary-cell">Total records</span>
                                        </td>
                                        <td>
                                            <div class="teacher-summary">
                                                <?php if ($teacherGroup["active_count"] > 0): ?>
                                                    <span class="status status-active"><?php echo $teacherGroup["active_count"]; ?> Active</span>
                                                <?php endif; ?>
                                                <?php if ($teacherGroup["inactive_count"] > 0): ?>
                                                    <span class="status status-inactive"><?php echo $teacherGroup["inactive_count"]; ?> Inactive</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>

                                    <tr class="teacher-details-row" id="<?php echo e($detailId); ?>">
                                        <td colspan="5" class="teacher-details-cell">
                                            <div class="teacher-details">
                                                <div class="teacher-details-header">
                                                    <div>
                                                        <strong><?php echo e($teacherName); ?> — Assignment Details</strong>
                                                        <span>Manage individual assignments below.</span>
                                                    </div>
                                                    <div class="teacher-summary">
                                                        <span class="teacher-summary-badge"><?php echo count($teacherGroup["class_ids"]); ?> Classes</span>
                                                        <span class="teacher-summary-badge"><?php echo count($teacherGroup["subject_ids"]); ?> Subjects</span>
                                                    </div>
                                                </div>

                                                <div class="table-wrap">
                                                    <table>
                                                        <thead>
                                                        <tr>
                                                            <th>Class</th>
                                                            <th>Subject</th>
                                                            <th>Status</th>
                                                            <th>Action</th>
                                                        </tr>
                                                        </thead>
                                                        <tbody>
                                                        <?php foreach ($teacherGroup["assignments"] as $assignment): ?>
                                                            <tr>
                                                                <td>
                                                                    <span class="primary-cell"><?php echo e($assignment["class_name"]); ?></span>
                                                                    <?php if (!empty($assignment["stream"])): ?>
                                                                        <span class="secondary-cell">Stream <?php echo e($assignment["stream"]); ?></span>
                                                                    <?php endif; ?>
                                                                </td>
                                                                <td>
                                                                    <span class="primary-cell"><?php echo e($assignment["subject_name"]); ?></span>
                                                                    <span class="secondary-cell"><?php echo e($assignment["subject_code"]); ?></span>
                                                                </td>
                                                                <td>
                                                                    <span class="status <?php echo e(assignment_status_class($assignment["assignment_status"])); ?>">
                                                                        <?php echo e($assignment["assignment_status"]); ?>
                                                                    </span>
                                                                </td>
                                                                <td>
                                                                    <div class="action-group">
                                                                        <?php if ($assignment["assignment_status"] === "ACTIVE"): ?>
                                                                            <a
                                                                                class="btn btn-secondary btn-small"
                                                                                href="teacher_assignments.php?edit=1&amp;teacher_user_id=<?php echo (int)$assignment["teacher_user_id"]; ?>&amp;class_id=<?php echo (int)$assignment["class_id"]; ?>&amp;subject_id=<?php echo (int)$assignment["subject_id"]; ?>#assignment-form"
                                                                            >Change</a>

                                                                            <form method="POST" action="teacher_assignments.php" class="inline-form" onsubmit="return confirm('Deactivate this teacher assignment?');">
                                                                                <input type="hidden" name="csrf_token" value="<?php echo e($csrf); ?>">
                                                                                <input type="hidden" name="action" value="deactivate">
                                                                                <input type="hidden" name="teacher_user_id" value="<?php echo (int)$assignment["teacher_user_id"]; ?>">
                                                                                <input type="hidden" name="class_id" value="<?php echo (int)$assignment["class_id"]; ?>">
                                                                                <input type="hidden" name="subject_id" value="<?php echo (int)$assignment["subject_id"]; ?>">
                                                                                <button type="submit" class="btn btn-danger btn-small">Deactivate</button>
                                                                            </form>
                                                                        <?php else: ?>
                                                                            <span class="secondary-cell">Historical record</span>
                                                                        <?php endif; ?>
                                                                    </div>
                                                                </td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="empty">No teacher assignments have been created for this school yet.</div>
                    <?php endif; ?>
                </div>
            </section>

            <div class="footer">&copy; <?php echo date("Y"); ?> Student Results Management System</div>
        </main>
    </div>
</div>

<script>
    const mobileMenu = document.getElementById("mobileMenu");
    const sidebar = document.getElementById("sidebar");
    if (mobileMenu) {
        mobileMenu.addEventListener("click", function () {
            sidebar.classList.toggle("open");
        });
    }

    document.querySelectorAll(".teacher-row").forEach(function (row) {
        row.addEventListener("click", function (event) {
            if (event.target.closest("a, button, form")) {
                // The teacher name button is handled below; action controls inside
                // the detail table should never toggle the parent row.
                if (!event.target.closest(".teacher-name-button")) {
                    return;
                }
            }

            const detailsId = row.dataset.detailsId;
            const detailsRow = document.getElementById(detailsId);
            if (!detailsRow) return;

            const open = detailsRow.classList.toggle("is-open");
            row.classList.toggle("is-open", open);
            row.setAttribute("aria-expanded", open ? "true" : "false");
        });
    });

    document.querySelectorAll(".teacher-name-button").forEach(function (button) {
        button.addEventListener("click", function (event) {
            event.stopPropagation();
            const row = button.closest(".teacher-row");
            if (row) row.click();
        });
    });

    const classSubjects = <?php echo json_encode($classSubjectJson, JSON_UNESCAPED_SLASHES); ?>;

    function populateSubjects(classSelectId, subjectSelectId, searchInputId) {
        const classSelect = document.getElementById(classSelectId);
        const subjectSelect = document.getElementById(subjectSelectId);
        const searchInput = document.getElementById(searchInputId);
        if (!classSelect || !subjectSelect || !searchInput) return;

        const selected = subjectSelect.dataset.selected || "";
        const classId = String(classSelect.value || "");
        const subjects = classSubjects[classId] || [];

        subjectSelect.innerHTML = "";

        const placeholder = document.createElement("option");
        placeholder.value = "";
        placeholder.textContent = subjects.length ? "Select subject" : "No subjects available for this class";
        subjectSelect.appendChild(placeholder);

        subjects.forEach(function (item) {
            const option = document.createElement("option");
            option.value = item.subject_id;
            option.textContent = item.label;
            option.dataset.search = item.label.toLowerCase();

            if (String(item.subject_id) === String(selected)) {
                option.selected = true;
            }

            subjectSelect.appendChild(option);
        });

        searchInput.value = "";
        searchInput.disabled = subjects.length === 0;
        searchInput.placeholder = subjects.length
            ? "Search subject by name or code..."
            : "Select a class first";
    }

    function filterSubjects(subjectSelectId, searchInputId) {
        const subjectSelect = document.getElementById(subjectSelectId);
        const searchInput = document.getElementById(searchInputId);
        if (!subjectSelect || !searchInput) return;

        const query = searchInput.value.trim().toLowerCase();
        const currentValue = subjectSelect.value;

        Array.from(subjectSelect.options).forEach(function (option, index) {
            if (index === 0) {
                option.hidden = false;
                return;
            }

            const matches = !query || (option.dataset.search || option.textContent.toLowerCase()).includes(query);
            option.hidden = !matches;
        });

        if (currentValue && subjectSelect.selectedOptions.length) {
            subjectSelect.value = currentValue;
        }
    }

    const addSearch = document.getElementById("subject_search");
    const addClass = document.getElementById("class_id");

    if (addClass) {
        addClass.addEventListener("change", function () {
            const subject = document.getElementById("subject_id");
            if (subject) subject.dataset.selected = "";
            populateSubjects("class_id", "subject_id", "subject_search");
        });
    }

    if (addSearch) {
        addSearch.addEventListener("input", function () {
            filterSubjects("subject_id", "subject_search");
        });
    }

    const changeClass = document.getElementById("new_class_id");
    const changeSearch = document.getElementById("new_subject_search");

    if (changeClass) {
        populateSubjects("new_class_id", "new_subject_id", "new_subject_search");

        changeClass.addEventListener("change", function () {
            const subject = document.getElementById("new_subject_id");
            if (subject) subject.dataset.selected = "";
            populateSubjects("new_class_id", "new_subject_id", "new_subject_search");
        });
    }

    if (changeSearch) {
        changeSearch.addEventListener("input", function () {
            filterSubjects("new_subject_id", "new_subject_search");
        });
    }

</script>
</body>
</html>
