<?php
require_once "../config/database.php";
require_once "../includes/auth.php";

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role_code"] ?? "") !== "SCHOOL_ADMIN") {
    http_response_code(403);
    die("Access denied.");
}

$school_id = (int)($_SESSION["school_id"] ?? 0);

if ($school_id <= 0) {
    http_response_code(403);
    die("School access scope is not configured for this account.");
}

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

/* ============================================================
   CSRF
============================================================ */
if (empty($_SESSION["parent_registration_csrf"])) {
    $_SESSION["parent_registration_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["parent_registration_csrf"];
$successMessage = "";
$errorMessage = "";
$generatedCode = null;
$generatedStudent = null;

/* ============================================================
   GENERATE REGISTRATION CODE
============================================================ */
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $postedToken = $_POST["csrf_token"] ?? "";

    if (!hash_equals($csrfToken, $postedToken)) {
        $errorMessage = "Invalid security token. Please refresh the page and try again.";
    } else {

        $student_id = filter_input(INPUT_POST, "student_id", FILTER_VALIDATE_INT);

        if (!$student_id || $student_id <= 0) {
            $errorMessage = "Please select a valid student.";
        } else {

            /* Verify that the student belongs to this school. */
            $studentStmt = $pdo->prepare("
                SELECT DISTINCT
                    s.student_id,
                    s.admission_number,
                    s.first_name,
                    s.middle_name,
                    s.last_name
                FROM students s
                INNER JOIN student_enrollments se
                    ON se.student_id = s.student_id
                INNER JOIN classes c
                    ON c.class_id = se.class_id
                WHERE s.student_id = ?
                  AND c.school_id = ?
                LIMIT 1
            ");

            $studentStmt->execute([$student_id, $school_id]);
            $student = $studentStmt->fetch(PDO::FETCH_ASSOC);

            if (!$student) {
                $errorMessage = "The selected student does not belong to your school.";
            } else {

                /*
                 * Generate a human-friendly 10-character code.
                 * Ambiguous characters such as 0, O, 1 and I are excluded.
                 */
                $alphabet = "ABCDEFGHJKLMNPQRSTUVWXYZ23456789";
                $alphabetLength = strlen($alphabet);
                $registrationCode = null;

                for ($attempt = 0; $attempt < 10; $attempt++) {
                    $candidate = "";

                    for ($i = 0; $i < 10; $i++) {
                        $candidate .= $alphabet[random_int(0, $alphabetLength - 1)];
                    }

                    $checkStmt = $pdo->prepare("
                        SELECT code_id
                        FROM parent_registration_codes
                        WHERE registration_code = ?
                        LIMIT 1
                    ");
                    $checkStmt->execute([$candidate]);

                    if (!$checkStmt->fetchColumn()) {
                        $registrationCode = $candidate;
                        break;
                    }
                }

                if ($registrationCode === null) {
                    $errorMessage = "Unable to generate a unique registration code. Please try again.";
                } else {

                    /*
                     * Codes remain valid for 30 days unless used earlier.
                     */
                    $expiresAt = (new DateTimeImmutable("+30 days"))->format("Y-m-d H:i:s");

                    $insertStmt = $pdo->prepare("
                        INSERT INTO parent_registration_codes
                            (student_id, registration_code, expires_at)
                        VALUES
                            (?, ?, ?)
                    ");

                    try {
                        $insertStmt->execute([
                            $student["student_id"],
                            $registrationCode,
                            $expiresAt
                        ]);

                        $generatedCode = $registrationCode;
                        $generatedStudent = $student;

                        $successMessage = "Parent registration code generated successfully.";
                    } catch (PDOException $e) {
                        $errorMessage = "The registration code could not be saved. Please try again.";
                    }
                }
            }
        }
    }
}

/* ============================================================
   SCHOOL STUDENTS
============================================================ */
$studentsStmt = $pdo->prepare("
    SELECT DISTINCT
        s.student_id,
        s.admission_number,
        s.first_name,
        s.middle_name,
        s.last_name
    FROM students s
    INNER JOIN student_enrollments se
        ON se.student_id = s.student_id
    INNER JOIN classes c
        ON c.class_id = se.class_id
    WHERE c.school_id = ?
    ORDER BY s.first_name, s.middle_name, s.last_name
");

$studentsStmt->execute([$school_id]);
$students = $studentsStmt->fetchAll(PDO::FETCH_ASSOC);

/* ============================================================
   RECENT REGISTRATION CODES
============================================================ */
$codesStmt = $pdo->prepare("
    SELECT
        prc.code_id,
        prc.registration_code,
        prc.is_used,
        prc.expires_at,
        prc.used_at,
        prc.created_at,
        s.admission_number,
        s.first_name,
        s.middle_name,
        s.last_name,
        CASE
            WHEN prc.is_used = 1 THEN 'USED'
            WHEN prc.expires_at IS NOT NULL
                 AND prc.expires_at < NOW() THEN 'EXPIRED'
            ELSE 'ACTIVE'
        END AS code_status
    FROM parent_registration_codes prc
    INNER JOIN students s
        ON s.student_id = prc.student_id
    INNER JOIN student_enrollments se
        ON se.student_id = s.student_id
    INNER JOIN classes c
        ON c.class_id = se.class_id
    WHERE c.school_id = ?
    GROUP BY
        prc.code_id,
        prc.registration_code,
        prc.is_used,
        prc.expires_at,
        prc.used_at,
        prc.created_at,
        s.admission_number,
        s.first_name,
        s.middle_name,
        s.last_name
    ORDER BY prc.created_at DESC
    LIMIT 50
");

$codesStmt->execute([$school_id]);
$registrationCodes = $codesStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Parent Registration | Students Results Management System</title>

    <style>
        :root {
            --blue: #0876d1;
            --blue-dark: #0667b7;
            --blue-soft: #edf6ff;

            --navy: #25344a;
            --text: #687385;
            --muted: #98a2b1;
            --heading: #4d5868;

            --white: #ffffff;
            --page: #f7f9fc;
            --border: #e1e7ee;
            --line: #edf1f5;

            --green: #17824b;
            --green-soft: #eaf8f0;

            --warning: #b46b00;
            --warning-soft: #fff4df;

            --danger: #c52b2b;
            --danger-soft: #fff0f0;

            --shadow: 0 8px 25px rgba(28, 61, 88, .07);
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            min-height: 100vh;
            font-family: "Poppins", "Segoe UI", Arial, Helvetica, sans-serif;
            background: var(--page);
            color: var(--text);
        }

        a {
            text-decoration: none;
            color: inherit;
        }

        .app {
            min-height: 100vh;
            display: flex;
        }

        /* SIDEBAR */
        .sidebar {
            width: 294px;
            min-height: 100vh;
            position: fixed;
            left: 0;
            top: 0;
            bottom: 0;
            display: flex;
            flex-direction: column;
            background: #102337;
            border-right: none;
            z-index: 30;
        }

        .sidebar-brand {
            min-height: 103px;
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 18px 25px;
            border-bottom: 1px solid rgba(255,255,255,.08);
        }

        .sidebar-brand img {
            width: 62px;
            height: 62px;
            object-fit: contain;
            flex-shrink: 0;
        }

        .sidebar-brand-text {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }

        .sidebar-brand-text strong {
            color: #fff;
            font-size: 18px;
            line-height: 1.1;
        }

        .sidebar-brand-text span {
            max-width: 130px;
            color: #9eb0c2;
            font-size: 11px;
            line-height: 1.35;
        }

        .sidebar-nav {
            padding: 28px 16px;
        }

        .nav-label {
            padding: 0 14px;
            margin-bottom: 10px;
            color: #71869a;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 1.1px;
            text-transform: uppercase;
        }

        .nav-link {
            min-height: 48px;
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 0 18px;
            margin-bottom: 5px;
            border-radius: 10px;
            color: #c5d1dc;
            font-size: 14px;
            font-weight: 600;
            transition: background .2s ease, color .2s ease;
        }

        .nav-link:hover {
            background: rgba(8,118,209,.25);
            color: #fff;
        }

        .nav-link.active {
            background: rgba(8,118,209,.55);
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
            padding: 16px;
        }

        .sidebar-user {
            padding: 15px;
            margin-bottom: 10px;
            background: rgba(255,255,255,.04);
            border: 1px solid rgba(255,255,255,.08);
            border-radius: 10px;
        }

        .sidebar-user strong {
            display: block;
            color: #fff;
            font-size: 13px;
        }

        .sidebar-user span {
            display: block;
            margin-top: 5px;
            color: #9eb0c2;
            font-size: 11px;
        }

        .logout-link {
            min-height: 46px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            border-radius: 9px;
            border: 1px solid rgba(255,255,255,.08);
            color: #c5d1dc;
            font-size: 13px;
            font-weight: 600;
        }

        .logout-link:hover {
            background: rgba(8,118,209,.18);
            color: #fff;
        }

        /* MAIN */
        .main {
            width: calc(100% - 294px);
            margin-left: 294px;
            min-height: 100vh;
        }

        .topbar {
            min-height: 101px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 38px;
            background: #102337;
            border-bottom: 3px solid var(--blue);
            position: sticky;
            top: 0;
            z-index: 20;
        }

        .topbar-title {
            position: absolute;
            left: 50%;
            transform: translateX(-50%);
            text-align: center;
            width: max-content;
        }

        .topbar-title h1 {
            color: #fff;
            font-size: 25px;
            line-height: 1.25;
            font-weight: 700;
        }

        .topbar-right {
            display: flex;
            align-items: center;
            margin-left: auto;
        }

        .topbar-user {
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
            color: #9eb0c2;
            font-size: 11px;
        }

        /* CONTENT */
        .content {
            padding: 39px 38px 45px;
        }

        .page-heading {
            margin-bottom: 22px;
        }

        .page-heading h2 {
            color: var(--navy);
            font-size: 27px;
            font-weight: 700;
        }

        .page-heading p {
            margin-top: 6px;
            color: var(--muted);
            font-size: 13px;
        }

        .grid {
            display: grid;
            grid-template-columns: .85fr 1.15fr;
            gap: 22px;
            align-items: start;
        }

        .card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 15px;
            box-shadow: var(--shadow);
            padding: 25px;
        }

        .card-header {
            margin-bottom: 20px;
        }

        .card-header h3 {
            color: var(--navy);
            font-size: 17px;
        }

        .card-header p {
            margin-top: 5px;
            color: var(--muted);
            font-size: 11px;
            line-height: 1.5;
        }

        .form-group {
            margin-bottom: 17px;
        }

        .form-group label {
            display: block;
            margin-bottom: 7px;
            color: var(--heading);
            font-size: 12px;
            font-weight: 600;
        }

        .form-group select {
            width: 100%;
            min-height: 46px;
            padding: 0 13px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: #fff;
            color: var(--heading);
            font-family: inherit;
            font-size: 13px;
            outline: none;
        }

        .form-group select:focus {
            border-color: var(--blue);
            box-shadow: 0 0 0 3px rgba(8,118,209,.08);
        }

        .btn {
            min-height: 45px;
            border: 0;
            border-radius: 9px;
            padding: 0 18px;
            background: var(--blue);
            color: #fff;
            font-family: inherit;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
        }

        .btn:hover {
            background: var(--blue-dark);
        }

        .message {
            margin-bottom: 20px;
            padding: 13px 15px;
            border-radius: 9px;
            font-size: 12px;
            line-height: 1.5;
        }

        .message.success {
            background: var(--green-soft);
            border: 1px solid #bfe6d0;
            color: var(--green);
        }

        .message.error {
            background: var(--danger-soft);
            border: 1px solid #efc5c5;
            color: var(--danger);
        }

        .generated-card {
            margin-bottom: 22px;
            padding: 23px;
            background: #f8fcff;
            border: 1px solid #cfe6f8;
            border-radius: 12px;
        }

        .generated-label {
            color: var(--blue);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: .8px;
            text-transform: uppercase;
        }

        .student-name {
            margin-top: 7px;
            color: var(--navy);
            font-size: 17px;
            font-weight: 700;
        }

        .student-admission {
            margin-top: 4px;
            color: var(--muted);
            font-size: 11px;
        }

        .code-box {
            margin-top: 18px;
            padding: 17px;
            text-align: center;
            background: #fff;
            border: 2px dashed #b7d8ef;
            border-radius: 10px;
        }

        .code {
            color: var(--navy);
            font-size: 27px;
            font-weight: 800;
            letter-spacing: 4px;
        }

        .code-note {
            margin-top: 8px;
            color: var(--muted);
            font-size: 10.5px;
        }

        .print-row {
            display: flex;
            justify-content: flex-end;
            margin-top: 15px;
        }

        .btn-secondary {
            min-height: 39px;
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 0 14px;
            background: #fff;
            color: var(--heading);
            font-family: inherit;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
        }

        .btn-secondary:hover {
            border-color: var(--blue);
            color: var(--blue);
        }

        .table-wrap {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th {
            padding: 12px 10px;
            background: #f8fafc;
            border-bottom: 1px solid var(--border);
            color: #8995a7;
            font-size: 10px;
            font-weight: 700;
            text-align: left;
            text-transform: uppercase;
            letter-spacing: .4px;
            white-space: nowrap;
        }

        td {
            padding: 13px 10px;
            border-bottom: 1px solid var(--line);
            color: var(--heading);
            font-size: 11.5px;
        }

        tbody tr:last-child td {
            border-bottom: 0;
        }

        .status {
            display: inline-flex;
            align-items: center;
            min-height: 23px;
            padding: 4px 9px;
            border-radius: 20px;
            font-size: 9px;
            font-weight: 700;
        }

        .status-active {
            background: var(--green-soft);
            color: var(--green);
        }

        .status-used {
            background: #f0f3f6;
            color: #687385;
        }

        .status-expired {
            background: var(--danger-soft);
            color: var(--danger);
        }

        .empty {
            padding: 30px 15px;
            text-align: center;
            color: var(--muted);
            font-size: 12px;
        }

        @media (max-width: 1050px) {
            .grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 850px) {
            .sidebar {
                width: 270px;
                transform: translateX(-100%);
            }

            .main {
                width: 100%;
                margin-left: 0;
            }

            .content {
                padding: 25px 22px 35px;
            }

            .topbar {
                padding: 0 22px;
            }
        }

        @media print {
            .sidebar,
            .topbar,
            .page-heading,
            .generate-panel,
            .recent-panel,
            .message,
            .print-row {
                display: none !important;
            }

            .main {
                width: 100%;
                margin-left: 0;
            }

            .content {
                padding: 0;
            }

            .generated-card {
                display: block !important;
                border: 0;
                box-shadow: none;
                margin: 0;
            }
        }
    </style>
</head>

<body>

<div class="app">

    <aside class="sidebar">

        <div class="sidebar-brand">
            <img src="../assets/images/srms-logo.png" alt="SRMS">

            <div class="sidebar-brand-text">
                <strong>SRMS</strong>
                <span>School Administration</span>
            </div>
        </div>

        <nav class="sidebar-nav">

            <div class="nav-label">Main Menu</div>

            <a href="dashboard.php" class="nav-link">
                <span class="nav-icon">⌂</span>
                <span>Dashboard</span>
            </a>

            <a href="subscription.php" class="nav-link">
                <span class="nav-icon">▣</span>
                <span>Subscription</span>
            </a>

            <a href="parent_registration.php" class="nav-link active">
                <span class="nav-icon">♙</span>
                <span>Parent Registration</span>
            </a>

            <a href="dashboard.php#payments" class="nav-link">
                <span class="nav-icon">▤</span>
                <span>Payments</span>
            </a>

            <a href="dashboard.php#school-profile" class="nav-link">
                <span class="nav-icon">▥</span>
                <span>School Profile</span>
            </a>

            <a href="dashboard.php#users" class="nav-link">
                <span class="nav-icon">♙</span>
                <span>Users</span>
            </a>

        </nav>

        <div class="sidebar-bottom">

            <div class="sidebar-user">
                <strong><?= e($_SESSION["first_name"] ?? "School Administrator") ?></strong>
                <span><?= e($_SESSION["role_name"] ?? "School Administrator") ?></span>
            </div>

            <a href="../auth/logout.php" class="logout-link">
                <span>↪</span>
                <span>Logout</span>
            </a>

        </div>

    </aside>

    <div class="main">

        <header class="topbar">

            <div class="topbar-title">
                <h1>Students Results Management System</h1>
            </div>

            <div class="topbar-right">
                <div class="topbar-user">
                    <strong>
                        <?= e(
                            trim(
                                ($_SESSION["first_name"] ?? "") . " " .
                                ($_SESSION["middle_name"] ?? "") . " " .
                                ($_SESSION["last_name"] ?? "")
                            )
                        ) ?>
                    </strong>
                    <span><?= e($_SESSION["role_name"] ?? "School Administrator") ?></span>
                </div>
            </div>

        </header>

        <main class="content">

            <div class="page-heading">
                <h2>Parent Registration</h2>
                <p>Generate a secure registration code that a parent can use to associate their account with a student.</p>
            </div>

            <?php if ($successMessage): ?>
                <div class="message success">
                    <?= e($successMessage) ?>
                </div>
            <?php endif; ?>

            <?php if ($errorMessage): ?>
                <div class="message error">
                    <?= e($errorMessage) ?>
                </div>
            <?php endif; ?>

            <?php if ($generatedCode && $generatedStudent): ?>
                <section class="generated-card" id="generated-code">

                    <div class="generated-label">New Parent Registration Code</div>

                    <div class="student-name">
                        <?= e(
                            trim(
                                $generatedStudent["first_name"] . " " .
                                ($generatedStudent["middle_name"] !== null
                                    ? $generatedStudent["middle_name"] . " "
                                    : "") .
                                $generatedStudent["last_name"]
                            )
                        ) ?>
                    </div>

                    <div class="student-admission">
                        Admission Number:
                        <?= e($generatedStudent["admission_number"]) ?>
                    </div>

                    <div class="code-box">
                        <div class="code"><?= e($generatedCode) ?></div>
                        <div class="code-note">
                            Give this code to the student's parent/guardian.
                            It is valid for 30 days and can be used once.
                        </div>
                    </div>

                    <div class="print-row">
                        <button type="button" class="btn-secondary" onclick="window.print()">
                            Print Code
                        </button>
                    </div>

                </section>
            <?php endif; ?>

            <div class="grid">

                <section class="card generate-panel">

                    <div class="card-header">
                        <h3>Generate Registration Code</h3>
                        <p>
                            Select a student from your school. SRMS will generate
                            a unique registration code for the parent.
                        </p>
                    </div>

                    <form method="POST">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e($csrfToken) ?>"
                        >

                        <div class="form-group">
                            <label for="student_id">Student</label>

                            <select id="student_id" name="student_id" required>
                                <option value="">-- Select Student --</option>

                                <?php foreach ($students as $student): ?>
                                    <option value="<?= (int)$student["student_id"] ?>">
                                        <?= e(
                                            $student["admission_number"] . " — " .
                                            trim(
                                                $student["first_name"] . " " .
                                                ($student["middle_name"] !== null
                                                    ? $student["middle_name"] . " "
                                                    : "") .
                                                $student["last_name"]
                                            )
                                        ) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <button type="submit" class="btn">
                            Generate Registration Code
                        </button>

                    </form>

                </section>

                <section class="card recent-panel">

                    <div class="card-header">
                        <h3>Recent Registration Codes</h3>
                        <p>
                            The latest parent registration codes generated
                            for students in your school.
                        </p>
                    </div>

                    <?php if (!$registrationCodes): ?>

                        <div class="empty">
                            No parent registration codes have been generated yet.
                        </div>

                    <?php else: ?>

                        <div class="table-wrap">

                            <table>

                                <thead>
                                    <tr>
                                        <th>Student</th>
                                        <th>Code</th>
                                        <th>Status</th>
                                        <th>Expires</th>
                                    </tr>
                                </thead>

                                <tbody>

                                <?php foreach ($registrationCodes as $row): ?>

                                    <?php
                                    $studentName = trim(
                                        $row["first_name"] . " " .
                                        ($row["middle_name"] !== null
                                            ? $row["middle_name"] . " "
                                            : "") .
                                        $row["last_name"]
                                    );

                                    $statusClass = match ($row["code_status"]) {
                                        "ACTIVE" => "status-active",
                                        "USED" => "status-used",
                                        "EXPIRED" => "status-expired",
                                        default => "status-used"
                                    };
                                    ?>

                                    <tr>
                                        <td>
                                            <strong><?= e($studentName) ?></strong><br>
                                            <?= e($row["admission_number"]) ?>
                                        </td>

                                        <td>
                                            <strong><?= e($row["registration_code"]) ?></strong>
                                        </td>

                                        <td>
                                            <span class="status <?= e($statusClass) ?>">
                                                <?= e($row["code_status"]) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?= e(
                                                date(
                                                    "d M Y",
                                                    strtotime($row["expires_at"])
                                                )
                                            ) ?>
                                        </td>
                                    </tr>

                                <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php endif; ?>

                </section>

            </div>

        </main>

    </div>

</div>

</body>
</html>
