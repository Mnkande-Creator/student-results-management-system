<?php

require_once "../config/database.php";
require_once "../includes/auth.php";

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
    die("Your school account could not be identified.");
}

$first_name = $_SESSION["first_name"] ?? "";
$middle_name = $_SESSION["middle_name"] ?? "";
$last_name = $_SESSION["last_name"] ?? "";
$role_name = $_SESSION["role_name"] ?? "School Administrator";

$full_name = trim(
    $first_name . " " .
    ($middle_name !== "" ? $middle_name . " " : "") .
    $last_name
);

if ($full_name === "") {
    $full_name = $_SESSION["username"] ?? "School Administrator";
}

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

/* ============================================================
   CSRF PROTECTION
============================================================ */
if (empty($_SESSION["csrf_school_users"])) {
    $_SESSION["csrf_school_users"] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION["csrf_school_users"];

$success = $_SESSION["school_users_success"] ?? "";
$error = $_SESSION["school_users_error"] ?? "";
unset($_SESSION["school_users_success"], $_SESSION["school_users_error"]);

/* ============================================================
   VERIFY SCHOOL
============================================================ */
$schoolStmt = $pdo->prepare("
    SELECT
        school_id,
        school_code,
        school_name,
        school_type,
        department_id
    FROM schools
    WHERE school_id = ?
    LIMIT 1
");
$schoolStmt->execute([$school_id]);
$school = $schoolStmt->fetch(PDO::FETCH_ASSOC);

if (!$school) {
    http_response_code(403);
    die("School account could not be verified.");
}

/* ============================================================
   CREATE SCHOOL USER
============================================================ */
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $postedCsrf = $_POST["csrf_token"] ?? "";

    if (!hash_equals($csrf, $postedCsrf)) {
        $_SESSION["school_users_error"] = "Your session security token is invalid. Please try again.";
        header("Location: users.php");
        exit;
    }

    $action = $_POST["action"] ?? "create";

    /* ------------------------------------------------------------
       REMOVE SCHOOL USER
       Deactivate instead of physically deleting so historical
       results, assignments and audit data remain intact.
    ------------------------------------------------------------ */
    if ($action === "remove_user") {
        $removeUserId = (int)($_POST["user_id"] ?? 0);

        if ($removeUserId <= 0) {
            $_SESSION["school_users_error"] = "Invalid user selected.";
            header("Location: users.php");
            exit;
        }

        try {
            $removeStmt = $pdo->prepare("
                SELECT
                    u.user_id,
                    u.first_name,
                    u.last_name,
                    u.is_active,
                    r.role_code,
                    r.role_name
                FROM users u
                INNER JOIN user_roles ur
                    ON ur.user_id = u.user_id
                INNER JOIN roles r
                    ON r.role_id = ur.role_id
                WHERE u.user_id = ?
                  AND ur.school_id = ?
                  AND r.role_code IN ('ACADEMIC_OFFICER', 'TEACHER')
                LIMIT 1
            ");
            $removeStmt->execute([$removeUserId, $school_id]);
            $userToRemove = $removeStmt->fetch(PDO::FETCH_ASSOC);

            if (!$userToRemove) {
                throw new RuntimeException("The selected school user could not be found.");
            }

            if ((int)$userToRemove["is_active"] !== 1) {
                throw new RuntimeException("This user has already been removed.");
            }

            $deactivateStmt = $pdo->prepare("
                UPDATE users
                SET is_active = 0
                WHERE user_id = ?
                LIMIT 1
            ");
            $deactivateStmt->execute([$removeUserId]);

            $_SESSION["school_users_success"] =
                $userToRemove["role_name"] . " account for " .
                trim($userToRemove["first_name"] . " " . $userToRemove["last_name"]) .
                " has been removed from active users.";

        } catch (Throwable $e) {
            $_SESSION["school_users_error"] =
                $e->getMessage() !== ""
                    ? $e->getMessage()
                    : "The user could not be removed. Please try again.";
        }

        header("Location: users.php");
        exit;
    }

    /* ------------------------------------------------------------
       CREATE SCHOOL USER
    ------------------------------------------------------------ */
    $accountType = strtoupper(trim($_POST["account_type"] ?? ""));
    $firstName = trim($_POST["first_name"] ?? "");
    $middleName = trim($_POST["middle_name"] ?? "");
    $lastName = trim($_POST["last_name"] ?? "");
    $username = trim($_POST["username"] ?? "");
    $email = trim($_POST["email"] ?? "");
    $phone = trim($_POST["phone"] ?? "");
    $password = $_POST["password"] ?? "";
    $confirmPassword = $_POST["confirm_password"] ?? "";

    $errors = [];

    if (!in_array($accountType, ["ACADEMIC_OFFICER", "TEACHER"], true)) {
        $errors[] = "Please select a valid account type.";
    }

    if ($firstName === "") {
        $errors[] = "First name is required.";
    }

    if ($lastName === "") {
        $errors[] = "Last name is required.";
    }

    if ($username === "") {
        $errors[] = "Username is required.";
    } elseif (!preg_match('/^[A-Za-z0-9._-]{3,100}$/', $username)) {
        $errors[] = "Username must be 3–100 characters and may contain letters, numbers, dots, underscores and hyphens.";
    }

    if ($email !== "" && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }

    if ($password === "") {
        $errors[] = "Password is required.";
    } elseif (strlen($password) < 8) {
        $errors[] = "Password must be at least 8 characters.";
    }

    if ($password !== $confirmPassword) {
        $errors[] = "Password and confirm password do not match.";
    }

    if (!$errors) {
        try {
            /* --------------------------------------------------------
               Confirm the selected role exists.
            -------------------------------------------------------- */
            $roleStmt = $pdo->prepare("
                SELECT role_id, role_name
                FROM roles
                WHERE role_code = ?
                LIMIT 1
            ");
            $roleStmt->execute([$accountType]);
            $role = $roleStmt->fetch(PDO::FETCH_ASSOC);

            if (!$role) {
                throw new RuntimeException("The selected account role is not configured.");
            }

            /* --------------------------------------------------------
               Username uniqueness.
            -------------------------------------------------------- */
            $usernameStmt = $pdo->prepare("
                SELECT user_id
                FROM users
                WHERE username = ?
                LIMIT 1
            ");
            $usernameStmt->execute([$username]);

            if ($usernameStmt->fetch()) {
                $errors[] = "That username is already in use. Please choose another username.";
            }

            /* --------------------------------------------------------
               Email uniqueness.
               Empty email is stored as NULL.
            -------------------------------------------------------- */
            if ($email !== "") {
                $emailStmt = $pdo->prepare("
                    SELECT user_id
                    FROM users
                    WHERE email = ?
                    LIMIT 1
                ");
                $emailStmt->execute([$email]);

                if ($emailStmt->fetch()) {
                    $errors[] = "That email address is already in use.";
                }
            }

            if (!$errors) {
                $pdo->beginTransaction();

                $passwordHash = password_hash($password, PASSWORD_DEFAULT);

                $userStmt = $pdo->prepare("
                    INSERT INTO users (
                        username,
                        password_hash,
                        first_name,
                        middle_name,
                        last_name,
                        email,
                        phone,
                        is_active
                    )
                    VALUES (?, ?, ?, ?, ?, ?, ?, 1)
                ");

                $userStmt->execute([
                    $username,
                    $passwordHash,
                    $firstName,
                    $middleName !== "" ? $middleName : null,
                    $lastName,
                    $email !== "" ? $email : null,
                    $phone !== "" ? $phone : null
                ]);

                $newUserId = (int)$pdo->lastInsertId();

                $userRoleStmt = $pdo->prepare("
                    INSERT INTO user_roles (
                        user_id,
                        role_id,
                        department_id,
                        school_id
                    )
                    VALUES (?, ?, NULL, ?)
                ");

                $userRoleStmt->execute([
                    $newUserId,
                    (int)$role["role_id"],
                    $school_id
                ]);

                $pdo->commit();

                $_SESSION["school_users_success"] =
                    $role["role_name"] . " account created successfully for " .
                    trim($firstName . " " . $lastName) . ".";

                header("Location: users.php");
                exit;
            }

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = $e->getMessage();

            if ($error === "") {
                $error = "The account could not be created. Please try again.";
            }
        }
    }

    if ($errors) {
        $_SESSION["school_users_error"] = implode(" ", $errors);
        header("Location: users.php");
        exit;
    }

    if ($error !== "") {
        $_SESSION["school_users_error"] = $error;
        header("Location: users.php");
        exit;
    }
}

/* ============================================================
   LOAD SCHOOL USERS
============================================================ */
$usersStmt = $pdo->prepare("
    SELECT
        u.user_id,
        u.username,
        u.first_name,
        u.middle_name,
        u.last_name,
        u.email,
        u.phone,
        u.is_active,
        u.created_at,
        r.role_code,
        r.role_name
    FROM users u
    INNER JOIN user_roles ur
        ON ur.user_id = u.user_id
    INNER JOIN roles r
        ON r.role_id = ur.role_id
    WHERE ur.school_id = ?
      AND r.role_code IN ('ACADEMIC_OFFICER', 'TEACHER')
    ORDER BY
        CASE
            WHEN r.role_code = 'ACADEMIC_OFFICER' THEN 1
            WHEN r.role_code = 'TEACHER' THEN 2
            ELSE 3
        END,
        u.first_name,
        u.last_name,
        u.username
");
$usersStmt->execute([$school_id]);
$schoolUsers = $usersStmt->fetchAll(PDO::FETCH_ASSOC);

$academicOfficerCount = 0;
$teacherCount = 0;

foreach ($schoolUsers as $schoolUser) {
    if ((int)$schoolUser["is_active"] !== 1) {
        continue;
    }

    if ($schoolUser["role_code"] === "ACADEMIC_OFFICER") {
        $academicOfficerCount++;
    } elseif ($schoolUser["role_code"] === "TEACHER") {
        $teacherCount++;
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Users | SRMS</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>
        :root {
            --blue: #0876d1;
            --blue-dark: #0667b7;
            --pale: #eef6fd;
            --bg: #f5f8fc;
            --heading: #20364d;
            --text: #68788a;
            --muted: #91a0b0;
            --border: #dfe7ef;
            --green: #1d9a5a;
            --green-soft: #eaf8f0;
            --red: #d64545;
            --red-soft: #fff0f0;
            --orange: #d88a00;
            --orange-soft: #fff6df;
        }

        .show-user-password {
            display: flex;
            align-items: center;
            gap: 9px;
            margin-top: -8px;
            margin-bottom: 20px;
            color: #6b7585;
            font-size: 14px;
            cursor: pointer;
            user-select: none;
        }

        .show-user-password input {
            width: 18px;
            height: 18px;
            accent-color: #0876d1;
            cursor: pointer;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: "Poppins", "Segoe UI", Arial, Helvetica, sans-serif;
            background: var(--bg);
            color: var(--text);
        }

        a {
            text-decoration: none;
        }

        .school-admin-page {
            min-height: 100vh;
            display: flex;
        }

        /* ========================================================
           SIDEBAR
        ======================================================== */
        .sa-sidebar {
            width: 250px;
            min-height: 100vh;
            background: #0b2a43;
            border-right: 1px solid #0b2a43;
            position: fixed;
            left: 0;
            top: 0;
            bottom: 0;
            z-index: 20;
        }

        .sa-brand {
            height: 144px;
            display: flex;
            align-items: center;
            gap: 16px;
            padding: 18px 24px;
            border-bottom: 1px solid rgba(255,255,255,.12);
        }

        .sa-brand img {
            width: 62px;
            height: 62px;
            object-fit: contain;
        }

        .sa-brand-title {
            margin: 0;
            color: #fff;
            font-size: 25px;
            line-height: 1.05;
        }

        .sa-brand-subtitle {
            margin-top: 8px;
            color: rgba(255,255,255,.68);
            font-size: 14px;
            line-height: 1.35;
        }

        .sa-menu-label {
            padding: 34px 30px 14px;
            color: rgba(255,255,255,.52);
            font-size: 13px;
            font-weight: 700;
            letter-spacing: 1.1px;
        }

        .sa-nav {
            padding: 0 14px;
        }

        .sa-nav a {
            display: flex;
            align-items: center;
            gap: 13px;
            min-height: 54px;
            padding: 0 16px;
            margin-bottom: 7px;
            border-radius: 12px;
            color: rgba(255,255,255,.82);
            font-size: 15px;
            font-weight: 600;
        }

        .sa-nav a:hover {
            background: #f0f7fd;
            color: var(--blue);
        }

        .sa-nav a.active {
            background: rgba(255,255,255,.14);
            color: #fff;
            box-shadow: 0 7px 18px rgba(8, 118, 209, .18);
        }

        .sa-nav-icon {
            width: 25px;
            text-align: center;
            font-size: 18px;
        }

        .sa-nav .logout {
            margin-top: 26px;
            color: #e34b4b;
        }

        .sa-nav .logout:hover {
            background: #fff2f2;
            color: #d73c3c;
        }

        /* ========================================================
           MAIN / TOPBAR
        ======================================================== */
        .sa-main {
            width: calc(100% - 250px);
            margin-left: 250px;
            min-height: 100vh;
        }

        .sa-topbar {
            min-height: 80px;
            background: #0b2a43;
            border-bottom: 2px solid #123c5d;
            display: flex;
            align-items: center;
            justify-content: center;
            position: relative;
            padding: 0 20px;
        }

        .sa-topbar-title {
            text-align: center;
        }

        .sa-topbar-title h1 {
            margin: 0;
            color: #fff;
            font-size: 26px;
            line-height: 1.15;
            font-weight: 700;
        }

        .sa-topbar-user {
            position: absolute;
            right: 20px;
            top: 50%;
            transform: translateY(-50%);
            text-align: right;
        }

        .sa-user-details strong {
            display: block;
            color: #fff;
            font-size: 15px;
        }

        .sa-user-details span {
            display: block;
            margin-top: 4px;
            color: rgba(255,255,255,.68);
            font-size: 13px;
        }

        /* ========================================================
           CONTENT
        ======================================================== */
        .sa-content {
            padding: 42px 50px 55px;
        }

        .page-heading {
            margin-bottom: 28px;
        }

        .page-heading h2 {
            margin: 0;
            color: var(--heading);
            font-size: 31px;
            line-height: 1.2;
        }

        .page-heading p {
            margin: 9px 0 0;
            color: var(--muted);
            font-size: 15px;
        }

        .school-banner {
            background: #fff;
            border: 1px solid var(--border);
            border-left: 5px solid var(--blue);
            border-radius: 14px;
            padding: 18px 22px;
            margin-bottom: 24px;
            box-shadow: 0 8px 25px rgba(28, 61, 88, .05);
        }

        .school-banner-label {
            color: #94a1b0;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 1px;
            text-transform: uppercase;
        }

        .school-banner-name {
            margin-top: 5px;
            color: var(--heading);
            font-size: 19px;
            font-weight: 700;
        }

        .school-banner-code {
            margin-top: 3px;
            color: var(--muted);
            font-size: 13px;
        }

        .alert {
            border-radius: 11px;
            padding: 15px 18px;
            margin-bottom: 22px;
            font-size: 14px;
            line-height: 1.5;
        }

        .alert-success {
            background: var(--green-soft);
            border: 1px solid #ccebd9;
            color: #187b48;
        }

        .alert-error {
            background: var(--red-soft);
            border: 1px solid #f1cccc;
            color: #b63232;
        }

        .grid {
            display: grid;
            grid-template-columns: minmax(330px, .9fr) minmax(520px, 1.6fr);
            gap: 25px;
            align-items: start;
        }

        .panel {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 15px;
            box-shadow: 0 8px 25px rgba(28, 61, 88, .06);
            overflow: hidden;
        }

        .panel-header {
            padding: 24px 26px 18px;
            border-bottom: 1px solid #edf1f5;
        }

        .panel-header h3 {
            margin: 0;
            color: var(--heading);
            font-size: 20px;
        }

        .panel-header p {
            margin: 7px 0 0;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.55;
        }

        .panel-body {
            padding: 25px 26px 28px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 17px;
        }

        .field {
            display: flex;
            flex-direction: column;
            gap: 7px;
        }

        .field.full {
            grid-column: 1 / -1;
        }

        .field label {
            color: #4d6074;
            font-size: 13px;
            font-weight: 600;
        }

        .field input,
        .field select {
            width: 100%;
            min-height: 45px;
            border: 1px solid #d7e0e8;
            border-radius: 9px;
            padding: 0 13px;
            background: #fff;
            color: #42566b;
            font-family: inherit;
            font-size: 13px;
            outline: none;
        }

        .field input:focus,
        .field select:focus {
            border-color: var(--blue);
            box-shadow: 0 0 0 3px rgba(8, 118, 209, .08);
        }

        .field small {
            color: #9aa7b6;
            font-size: 11px;
            line-height: 1.4;
        }

        .role-choice {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
        }

        .role-option {
            position: relative;
        }

        .role-option input {
            position: absolute;
            opacity: 0;
            pointer-events: none;
        }

        .role-option label {
            min-height: 78px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            gap: 4px;
            padding: 12px 14px;
            border: 1px solid #d7e0e8;
            border-radius: 10px;
            cursor: pointer;
            transition: .2s ease;
        }

        .role-option label strong {
            color: #42566b;
            font-size: 13px;
        }

        .role-option label span {
            color: #98a5b4;
            font-size: 11px;
            line-height: 1.35;
        }

        .role-option input:checked + label {
            border-color: var(--blue);
            background: #eef7ff;
            box-shadow: 0 0 0 2px rgba(8, 118, 209, .08);
        }

        .role-option input:checked + label strong {
            color: var(--blue);
        }

        .form-actions {
            margin-top: 23px;
            display: flex;
            justify-content: flex-end;
        }

        .btn-primary {
            min-height: 46px;
            border: 0;
            border-radius: 9px;
            padding: 0 22px;
            background: var(--blue);
            color: #fff;
            font-family: inherit;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            box-shadow: 0 7px 16px rgba(8, 118, 209, .17);
        }

        .btn-primary:hover {
            background: var(--blue-dark);
        }

        .summary-strip {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
            padding: 20px 22px;
            background: #f8fafc;
            border-bottom: 1px solid #edf1f5;
        }

        .summary-box {
            background: #fff;
            border: 1px solid #e4ebf1;
            border-radius: 10px;
            padding: 13px 15px;
        }

        .summary-box span {
            display: block;
            color: #9aa7b6;
            font-size: 11px;
        }

        .summary-box strong {
            display: block;
            margin-top: 3px;
            color: var(--heading);
            font-size: 21px;
        }

        .table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 790px;
        }

        th {
            padding: 14px 17px;
            background: #f8fafc;
            border-bottom: 1px solid #e4ebf1;
            color: #788798;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .4px;
            text-align: left;
            text-transform: uppercase;
        }

        td {
            padding: 16px 17px;
            border-bottom: 1px solid #edf1f5;
            color: #536579;
            font-size: 13px;
            vertical-align: middle;
        }

        tbody tr:last-child td {
            border-bottom: 0;
        }

        tbody tr:hover {
            background: #fbfdff;
        }

        .user-name {
            color: #334b63;
            font-weight: 700;
        }

        .user-username {
            margin-top: 3px;
            color: #9aa7b6;
            font-size: 11px;
        }

        .role-badge,
        .status-badge {
            display: inline-flex;
            align-items: center;
            min-height: 27px;
            padding: 4px 9px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .role-badge {
            background: #eef6fd;
            color: var(--blue);
        }

        .status-active {
            background: var(--green-soft);
            color: var(--green);
        }

        .status-inactive {
            background: #f0f3f6;
            color: #758293;
        }

        .action-cell {
            white-space: nowrap;
        }

        .btn-remove {
            min-height: 34px;
            border: 1px solid #efcaca;
            border-radius: 8px;
            padding: 0 12px;
            background: #fff5f5;
            color: #c53b3b;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }

        .btn-remove:hover {
            background: #ffe9e9;
            border-color: #e7aaaa;
        }

        .removed-text {
            color: #9aa7b6;
            font-size: 12px;
            font-weight: 600;
        }

        .empty-state {
            padding: 45px 25px;
            text-align: center;
        }

        .empty-state strong {
            display: block;
            color: var(--heading);
            font-size: 16px;
        }

        .empty-state p {
            margin: 7px auto 0;
            max-width: 420px;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.5;
        }

        .security-note {
            margin-top: 18px;
            padding: 13px 15px;
            border-radius: 9px;
            background: #f8fafc;
            border: 1px solid #e6edf3;
            color: #8391a0;
            font-size: 11px;
            line-height: 1.5;
        }

        @media (max-width: 1150px) {
            .grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 850px) {
            .sa-sidebar {
                width: 250px;
                transform: translateX(-100%);
            }

            .sa-main {
                width: 100%;
                margin-left: 0;
            }

            .sa-content {
                padding: 30px 22px 45px;
            }

            .sa-topbar {
                padding: 0 22px;
            }

            .sa-topbar-title h1 {
                font-size: 23px;
            }
        }

        @media (max-width: 650px) {
            .form-grid,
            .role-choice {
                grid-template-columns: 1fr;
            }

            .sa-topbar-user {
                display: none;
            }

            .page-heading h2 {
                font-size: 26px;
            }
        }
    </style>
</head>

<body>

<div class="school-admin-page">

    <aside class="sa-sidebar">

        <div class="sa-brand">
            <img src="../assets/images/srms-logo.png" alt="SRMS Logo">

            <div>
                <h1 class="sa-brand-title">SRMS</h1>
                <div class="sa-brand-subtitle">School Administration</div>
            </div>
        </div>

        <div class="sa-menu-label">MAIN MENU</div>

        <nav class="sa-nav">

            <a href="dashboard.php">
                <span class="sa-nav-icon">⌂</span>
                <span>Dashboard</span>
            </a>

            <a href="subscription.php">
                <span class="sa-nav-icon">▣</span>
                <span>Subscription</span>
            </a>

            <a href="payments.php">
                <span class="sa-nav-icon">◉</span>
                <span>Payments</span>
            </a>

            <a href="school_profile.php">
                <span class="sa-nav-icon">▤</span>
                <span>School Profile</span>
            </a>

            <a href="users.php" class="active">
                <span class="sa-nav-icon">♟</span>
                <span>Users</span>
            </a>

            <a href="../auth/logout.php" class="logout">
                <span class="sa-nav-icon">⇥</span>
                <span>Logout</span>
            </a>

        </nav>

    </aside>

    <main class="sa-main">

        <header class="sa-topbar">

            <div class="sa-topbar-title">
                <h1>Student Results Management System</h1>
            </div>

            <div class="sa-topbar-user">
                <div class="sa-user-details">
                    <strong><?php echo e($full_name); ?></strong>
                    <span><?php echo e($role_name); ?></span>
                </div>
            </div>

        </header>

        <section class="sa-content">

            <div class="page-heading">
                <h2>User Management</h2>
                <p>Create and manage academic staff accounts belonging to your school.</p>
            </div>

            <div class="school-banner">
                <div class="school-banner-label">School Account</div>
                <div class="school-banner-name"><?php echo e($school["school_name"]); ?></div>
                <div class="school-banner-code">
                    <?php echo e($school["school_code"]); ?> &nbsp;•&nbsp;
                    <?php echo e($school["school_type"]); ?>
                </div>
            </div>

            <?php if ($success !== ""): ?>
                <div class="alert alert-success">
                    <?php echo e($success); ?>
                </div>
            <?php endif; ?>

            <?php if ($error !== ""): ?>
                <div class="alert alert-error">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <div class="grid">

                <!-- =================================================
                     CREATE USER
                ================================================== -->
                <section class="panel">

                    <div class="panel-header">
                        <h3>Create New User</h3>
                        <p>
                            Create an Academic Officer or Teacher account
                            for this school.
                        </p>
                    </div>

                    <div class="panel-body">

                        <form method="post" action="users.php">

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?php echo e($csrf); ?>"
                            >

                            <div class="form-grid">

                                <div class="field full">
                                    <label>Account Type</label>

                                    <div class="role-choice">

                                        <div class="role-option">
                                            <input
                                                type="radio"
                                                id="academic_officer"
                                                name="account_type"
                                                value="ACADEMIC_OFFICER"
                                                checked
                                            >

                                            <label for="academic_officer">
                                                <strong>Academic Officer</strong>
                                                <span>Manages school academic results and approvals.</span>
                                            </label>
                                        </div>

                                        <div class="role-option">
                                            <input
                                                type="radio"
                                                id="teacher"
                                                name="account_type"
                                                value="TEACHER"
                                            >

                                            <label for="teacher">
                                                <strong>Teacher</strong>
                                                <span>Enters and manages results for assigned classes and subjects.</span>
                                            </label>
                                        </div>

                                    </div>
                                </div>

                                <div class="field">
                                    <label for="first_name">First Name *</label>
                                    <input
                                        type="text"
                                        id="first_name"
                                        name="first_name"
                                        maxlength="100"
                                        required
                                    >
                                </div>

                                <div class="field">
                                    <label for="middle_name">Middle Name</label>
                                    <input
                                        type="text"
                                        id="middle_name"
                                        name="middle_name"
                                        maxlength="100"
                                    >
                                </div>

                                <div class="field">
                                    <label for="last_name">Last Name *</label>
                                    <input
                                        type="text"
                                        id="last_name"
                                        name="last_name"
                                        maxlength="100"
                                        required
                                    >
                                </div>

                                <div class="field">
                                    <label for="username">Username *</label>
                                    <input
                                        type="text"
                                        id="username"
                                        name="username"
                                        maxlength="100"
                                        autocomplete="username"
                                        required
                                    >
                                </div>

                                <div class="field">
                                    <label for="email">Email</label>
                                    <input
                                        type="email"
                                        id="email"
                                        name="email"
                                        maxlength="150"
                                        autocomplete="email"
                                    >
                                </div>

                                <div class="field">
                                    <label for="phone">Phone</label>
                                    <input
                                        type="text"
                                        id="phone"
                                        name="phone"
                                        maxlength="30"
                                        autocomplete="tel"
                                    >
                                </div>

                                <div class="field">
                                    <label for="password">Password *</label>
                                    <input
                                        type="password"
                                        id="password"
                                        name="password"
                                        minlength="8"
                                        autocomplete="new-password"
                                        required
                                    >
                                    <small>Minimum 8 characters.</small>
                                </div>

                                <div class="field">
                                    <label for="confirm_password">Confirm Password *</label>
                                    <input
                                        type="password"
                                        id="confirm_password"
                                        name="confirm_password"
                                        minlength="8"
                                        autocomplete="new-password"
                                        required
                                    >
                                </div>

                                <label class="show-user-password">
                                    <input
                                        type="checkbox"
                                        id="showUserPassword"
                                    >
                                    <span>Show Password</span>
                                </label>

                            </div>

                            <div class="form-actions">
                                <button type="submit" class="btn-primary">
                                    Create Account
                                </button>
                            </div>

                            <div class="security-note">
                                The account will automatically be assigned to
                                <strong><?php echo e($school["school_name"]); ?></strong>.
                                The School Administrator cannot select or change another school's scope.
                            </div>

                        </form>

                    </div>

                </section>

                <!-- =================================================
                     EXISTING USERS
                ================================================== -->
                <section class="panel">

                    <div class="panel-header">
                        <h3>School Users</h3>
                        <p>
                            Academic Officers and Teachers currently registered
                            under this school.
                        </p>
                    </div>

                    <div class="summary-strip">

                        <div class="summary-box">
                            <span>Academic Officers</span>
                            <strong><?php echo number_format($academicOfficerCount); ?></strong>
                        </div>

                        <div class="summary-box">
                            <span>Teachers</span>
                            <strong><?php echo number_format($teacherCount); ?></strong>
                        </div>

                    </div>

                    <?php if (!$schoolUsers): ?>

                        <div class="empty-state">
                            <strong>No school users yet</strong>
                            <p>
                                Create an Academic Officer or Teacher account
                                using the form on the left.
                            </p>
                        </div>

                    <?php else: ?>

                        <div class="table-wrap">

                            <table>

                                <thead>
                                    <tr>
                                        <th>User</th>
                                        <th>Role</th>
                                        <th>Contact</th>
                                        <th>Status</th>
                                        <th>Created</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>

                                <tbody>

                                <?php foreach ($schoolUsers as $schoolUser): ?>

                                    <?php
                                    $displayUserName = trim(
                                        $schoolUser["first_name"] . " " .
                                        ($schoolUser["middle_name"] !== null && $schoolUser["middle_name"] !== ""
                                            ? $schoolUser["middle_name"] . " "
                                            : "") .
                                        $schoolUser["last_name"]
                                    );

                                    $statusClass = (int)$schoolUser["is_active"] === 1
                                        ? "status-active"
                                        : "status-inactive";

                                    $statusText = (int)$schoolUser["is_active"] === 1
                                        ? "ACTIVE"
                                        : "INACTIVE";
                                    ?>

                                    <tr>

                                        <td>
                                            <div class="user-name">
                                                <?php echo e($displayUserName); ?>
                                            </div>

                                            <div class="user-username">
                                                @<?php echo e($schoolUser["username"]); ?>
                                            </div>
                                        </td>

                                        <td>
                                            <span class="role-badge">
                                                <?php echo e($schoolUser["role_name"]); ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?php if ($schoolUser["phone"] !== null && $schoolUser["phone"] !== ""): ?>
                                                <?php echo e($schoolUser["phone"]); ?>
                                            <?php elseif ($schoolUser["email"] !== null && $schoolUser["email"] !== ""): ?>
                                                <?php echo e($schoolUser["email"]); ?>
                                            <?php else: ?>
                                                <span style="color:#a5afbb;">—</span>
                                            <?php endif; ?>
                                        </td>

                                        <td>
                                            <span class="status-badge <?php echo e($statusClass); ?>">
                                                <?php echo e($statusText); ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?php echo e(date("d M Y", strtotime($schoolUser["created_at"]))); ?>
                                        </td>

                                        <td class="action-cell">
                                            <?php if ((int)$schoolUser["is_active"] === 1): ?>
                                                <form method="post" action="users.php" onsubmit="return confirm('Remove this user from the school? The account will be deactivated and the user will no longer be able to log in. Historical records will be preserved.');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo e($csrf); ?>">
                                                    <input type="hidden" name="action" value="remove_user">
                                                    <input type="hidden" name="user_id" value="<?php echo (int)$schoolUser["user_id"]; ?>">
                                                    <button type="submit" class="btn-remove">Remove</button>
                                                </form>
                                            <?php else: ?>
                                                <span class="removed-text">Removed</span>
                                            <?php endif; ?>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php endif; ?>

                </section>

            </div>

        </section>

    </main>

</div>

<script>
    const showUserPassword =
        document.getElementById("showUserPassword");

    const userPassword =
        document.getElementById("password");

    const userConfirmPassword =
        document.getElementById("confirm_password");

    if (
        showUserPassword &&
        userPassword &&
        userConfirmPassword
    ) {
        showUserPassword.addEventListener(
            "change",
            function () {
                const inputType = this.checked
                    ? "text"
                    : "password";

                userPassword.type = inputType;
                userConfirmPassword.type = inputType;
            }
        );
    }
</script>

</body>
</html>
