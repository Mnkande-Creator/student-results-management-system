<?php

require_once "../config/database.php";
require_once "../includes/auth.php";

/*
|--------------------------------------------------------------------------
| Redirect already logged-in users
|--------------------------------------------------------------------------
*/
if (is_logged_in()) {
    header("Location: ../dashboards/index.php");
    exit;
}

$error = "";
$success = "";

/*
|--------------------------------------------------------------------------
| Helper
|--------------------------------------------------------------------------
*/
function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

/*
|--------------------------------------------------------------------------
| CSRF token
|--------------------------------------------------------------------------
*/
if (empty($_SESSION["parent_registration_csrf"])) {
    $_SESSION["parent_registration_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["parent_registration_csrf"];

/*
|--------------------------------------------------------------------------
| Handle parent registration
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $submittedToken = $_POST["csrf_token"] ?? "";

    $firstName      = trim($_POST["first_name"] ?? "");
    $middleName     = trim($_POST["middle_name"] ?? "");
    $lastName       = trim($_POST["last_name"] ?? "");
    $username       = trim($_POST["username"] ?? "");
    $password       = $_POST["password"] ?? "";
    $confirmPassword = $_POST["confirm_password"] ?? "";
    $relationship   = strtoupper(trim($_POST["relationship_type"] ?? ""));
    $registrationCode = strtoupper(trim($_POST["registration_code"] ?? ""));

    if (!hash_equals($csrfToken, $submittedToken)) {
        $error = "Invalid registration request. Please refresh the page and try again.";
    } elseif (
        $firstName === "" ||
        $lastName === "" ||
        $username === "" ||
        $password === "" ||
        $confirmPassword === "" ||
        $relationship === "" ||
        $registrationCode === ""
    ) {
        $error = "Please complete all required fields.";
    } elseif (!in_array($relationship, ["FATHER", "MOTHER", "GUARDIAN"], true)) {
        $error = "Please select a valid relationship type.";
    } elseif (!preg_match('/^[A-Za-z0-9._-]{4,100}$/', $username)) {
        $error = "Username must be 4–100 characters and may contain letters, numbers, dots, underscores and hyphens.";
    } elseif (strlen($password) < 8) {
        $error = "Password must contain at least 8 characters.";
    } elseif ($password !== $confirmPassword) {
        $error = "Passwords do not match.";
    } elseif (!preg_match('/^[A-Z0-9]{10}$/', $registrationCode)) {
        $error = "Please enter a valid 10-character relationship code.";
    } else {

        try {
            /*
            |--------------------------------------------------------------------------
            | Verify code, student and school scope
            |--------------------------------------------------------------------------
            |
            | The code is locked with FOR UPDATE so two registration attempts
            | cannot successfully consume the same code at the same time.
            |
            */
            $pdo->beginTransaction();

            $codeStmt = $pdo->prepare("
                SELECT
                    prc.code_id,
                    prc.student_id,
                    prc.registration_code,
                    prc.is_used,
                    prc.expires_at,
                    s.first_name AS student_first_name,
                    s.middle_name AS student_middle_name,
                    s.last_name AS student_last_name,
                    s.admission_number,
                    c.school_id
                FROM parent_registration_codes prc
                INNER JOIN students s
                    ON s.student_id = prc.student_id
                INNER JOIN student_enrollments se
                    ON se.student_id = s.student_id
                INNER JOIN classes c
                    ON c.class_id = se.class_id
                WHERE prc.registration_code = ?
                ORDER BY se.enrollment_id DESC
                LIMIT 1
                FOR UPDATE
            ");

            $codeStmt->execute([$registrationCode]);
            $code = $codeStmt->fetch(PDO::FETCH_ASSOC);

            if (!$code) {
                throw new RuntimeException("The relationship code is invalid.");
            }

            if ((int)$code["is_used"] === 1) {
                throw new RuntimeException("This relationship code has already been used.");
            }

            if (
                $code["expires_at"] !== null &&
                strtotime($code["expires_at"]) <= time()
            ) {
                throw new RuntimeException("This relationship code has expired. Please contact the school for a new code.");
            }

            /*
            |--------------------------------------------------------------------------
            | Check username uniqueness
            |--------------------------------------------------------------------------
            */
            $usernameStmt = $pdo->prepare("
                SELECT user_id
                FROM users
                WHERE username = ?
                LIMIT 1
            ");
            $usernameStmt->execute([$username]);

            if ($usernameStmt->fetchColumn()) {
                throw new RuntimeException("That username is already in use. Please choose another username.");
            }

            /*
            |--------------------------------------------------------------------------
            | Get PARENT role
            |--------------------------------------------------------------------------
            */
            $roleStmt = $pdo->prepare("
                SELECT role_id
                FROM roles
                WHERE role_code = 'PARENT'
                LIMIT 1
            ");
            $roleStmt->execute();

            $parentRoleId = $roleStmt->fetchColumn();

            if (!$parentRoleId) {
                throw new RuntimeException("The Parent role is not configured in the system.");
            }

            /*
            |--------------------------------------------------------------------------
            | Create parent user
            |--------------------------------------------------------------------------
            */
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);

            $userStmt = $pdo->prepare("
                INSERT INTO users (
                    username,
                    password_hash,
                    first_name,
                    middle_name,
                    last_name
                ) VALUES (?, ?, ?, ?, ?)
            ");

            $userStmt->execute([
                $username,
                $passwordHash,
                $firstName,
                $middleName !== "" ? $middleName : null,
                $lastName
            ]);

            $parentUserId = (int)$pdo->lastInsertId();

            /*
            |--------------------------------------------------------------------------
            | Assign PARENT role to the student's school
            |--------------------------------------------------------------------------
            */
            $userRoleStmt = $pdo->prepare("
                INSERT INTO user_roles (
                    user_id,
                    role_id,
                    department_id,
                    school_id
                ) VALUES (?, ?, NULL, ?)
            ");

            $userRoleStmt->execute([
                $parentUserId,
                (int)$parentRoleId,
                (int)$code["school_id"]
            ]);

            /*
            |--------------------------------------------------------------------------
            | Create parent ↔ student relationship
            |--------------------------------------------------------------------------
            */
            $parentStudentStmt = $pdo->prepare("
                INSERT INTO parent_students (
                    parent_user_id,
                    student_id,
                    relationship_type,
                    is_primary_contact
                ) VALUES (?, ?, ?, 0)
            ");

            $parentStudentStmt->execute([
                $parentUserId,
                (int)$code["student_id"],
                $relationship
            ]);

            /*
            |--------------------------------------------------------------------------
            | Consume registration code
            |--------------------------------------------------------------------------
            */
            $consumeCodeStmt = $pdo->prepare("
                UPDATE parent_registration_codes
                SET
                    is_used = 1,
                    used_at = NOW()
                WHERE code_id = ?
                  AND is_used = 0
            ");

            $consumeCodeStmt->execute([
                (int)$code["code_id"]
            ]);

            if ($consumeCodeStmt->rowCount() !== 1) {
                throw new RuntimeException("The relationship code could not be consumed. Please try again.");
            }

            $pdo->commit();

            $success = "Your parent account has been created successfully. You can now sign in.";
            $_POST = [];

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = $e instanceof RuntimeException
                ? $e->getMessage()
                : "We could not create your account. Please try again.";
        }
    }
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

    <title>Create Parent Account | Student Results Management System</title>

    <style>
        :root {
            --navy: #143754;
            --blue: #0876d1;
            --blue-dark: #0667b7;
            --heading: #25344a;
            --text: #687385;
            --muted: #98a2b1;
            --border: #d8e0e8;
            --page: #f7f9fc;
            --white: #ffffff;
            --success: #17824b;
            --success-soft: #eaf8f0;
            --danger: #b42318;
            --danger-soft: #fff5f5;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        html,
        body {
            min-height: 100%;
        }

        body {
            font-family:
                "Poppins",
                "Segoe UI",
                Arial,
                Helvetica,
                sans-serif;
            background: var(--page);
            color: var(--text);
        }

        .topbar {
            min-height: 80px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 20px;
            background: var(--navy);
            border-bottom: 3px solid var(--blue);
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 13px;
        }

        .brand img {
            width: 58px;
            height: 58px;
            object-fit: contain;
        }

        .brand-text strong {
            display: block;
            color: #fff;
            font-size: 18px;
            line-height: 1.1;
        }

        .brand-text span {
            display: block;
            margin-top: 4px;
            color: #9eb0c2;
            font-size: 11px;
        }

        .system-title {
              color: #fff;
              font-size: 24px;
              font-weight: 700;
              text-align: center;
              position: absolute;
              left: 50%;
              transform: translateX(-50%);
              white-space: nowrap;
          }

        .page {
            min-height: calc(100vh - 80px);
            display: flex;
            align-items: flex-start;
            justify-content: center;
            padding: 48px 22px 55px;
        }

        .container {
            width: 100%;
            max-width: 760px;
        }

        .heading {
            text-align: center;
            margin-bottom: 28px;
        }

        .heading img {
            width: 82px;
            height: 82px;
            object-fit: contain;
            margin-bottom: 14px;
        }

        .heading h1 {
            color: var(--heading);
            font-size: 28px;
            line-height: 1.35;
            font-weight: 700;
        }

        .heading p {
            margin-top: 8px;
            color: var(--muted);
            font-size: 14px;
            line-height: 1.6;
        }

        .card {
            background: var(--white);
            border: 1px solid #dce5ee;
            border-radius: 16px;
            box-shadow: 0 8px 25px rgba(28, 61, 88, .07);
            padding: 32px;
        }

        .alert {
            padding: 13px 15px;
            margin-bottom: 22px;
            border-radius: 8px;
            font-size: 13px;
            line-height: 1.5;
        }

        .alert-error {
            border: 1px solid #efb4b0;
            background: var(--danger-soft);
            color: var(--danger);
        }

        .alert-success {
            border: 1px solid #b9e2ca;
            background: var(--success-soft);
            color: var(--success);
        }

        .section-title {
            color: var(--heading);
            font-size: 17px;
            font-weight: 700;
            margin-bottom: 20px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 19px 18px;
        }

        .form-group {
            min-width: 0;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        .form-group label {
            display: block;
            margin-bottom: 7px;
            color: #566174;
            font-size: 13px;
            font-weight: 600;
        }

        .required {
            color: #c52b2b;
        }

        .form-group input,
        .form-group select {
            width: 100%;
            height: 47px;
            padding: 0 14px;
            border: 1px solid var(--border);
            border-radius: 7px;
            background: #fff;
            color: #394454;
            font-family: inherit;
            font-size: 14px;
            outline: none;
            transition:
                border-color .2s ease,
                box-shadow .2s ease;
        }

        .form-group input:focus,
        .form-group select:focus {
            border-color: var(--blue);
            box-shadow: 0 0 0 3px rgba(8, 118, 209, .09);
        }

        .code-input {
            letter-spacing: 2px;
            text-transform: uppercase;
            font-weight: 700;
        }

        .hint {
            margin-top: 6px;
            color: var(--muted);
            font-size: 11px;
            line-height: 1.5;
        }

        .password-row {
            margin-top: 20px;
        }

        .actions {
            display: flex;
            gap: 12px;
            margin-top: 27px;
        }

        .button {
            min-height: 47px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 7px;
            padding: 0 22px;
            font-family: inherit;
            font-size: 14px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            transition: .2s ease;
        }

        .button-primary {
            flex: 1;
            border: 1px solid var(--blue);
            background: var(--blue);
            color: #fff;
        }

        .button-primary:hover {
            background: var(--blue-dark);
        }

        .button-secondary {
            min-width: 150px;
            border: 1px solid var(--blue);
            background: #fff;
            color: var(--blue);
        }

        .button-secondary:hover {
            background: #f4f9fe;
        }

        .login-link {
            margin-top: 22px;
            text-align: center;
            color: var(--muted);
            font-size: 13px;
        }

        .login-link a {
            color: var(--blue);
            font-weight: 600;
            text-decoration: none;
        }

        .success-actions {
            margin-top: 22px;
        }

        .footer {
            margin-top: 30px;
            text-align: center;
            color: #8995a7;
            font-size: 11px;
        }

        @media (max-width: 700px) {
            .topbar {
                min-height: 78px;
                padding: 0 18px;
            }

            .brand img {
                width: 48px;
                height: 48px;
            }

            .brand-text strong {
                font-size: 15px;
            }

            .system-title {
                display: none;
            }

            .page {
                min-height: calc(100vh - 78px);
                padding: 32px 16px 40px;
            }

            .heading h1 {
                font-size: 23px;
            }

            .card {
                padding: 23px 18px;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .form-group.full {
                grid-column: auto;
            }

            .actions {
                flex-direction: column;
            }

            .button-secondary {
                width: 100%;
            }
        }
    </style>
</head>

<body>

<header class="topbar">

    <div class="brand">

    <div class="system-title">
       Students Results Management System
    </div>

</header>

<main class="page">

    <div class="container">

        <div class="heading">

            <img
                src="../assets/images/srms-logo.png"
                alt="SRMS Logo"
            >

            <h1>Create Parent Account</h1>

            <p>
                Create your account using the relationship code provided by your school.
            </p>

        </div>

        <?php if ($error !== ""): ?>

            <div class="alert alert-error">
                <?= e($error) ?>
            </div>

        <?php endif; ?>

        <?php if ($success !== ""): ?>

            <div class="card">

                <div class="alert alert-success">
                    <?= e($success) ?>
                </div>

                <div class="success-actions">
                    <a
                        href="login.php"
                        class="button button-primary"
                    >
                        Go to Login
                    </a>
                </div>

            </div>

        <?php else: ?>

            <div class="card">

                <div class="section-title">
                    Parent Account Information
                </div>

                <form method="POST" action="" autocomplete="off">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($csrfToken) ?>"
                    >

                    <div class="form-grid">

                        <div class="form-group">
                            <label for="first_name">
                                First Name <span class="required">*</span>
                            </label>

                            <input
                                type="text"
                                id="first_name"
                                name="first_name"
                                placeholder="Enter first name"
                                value="<?= e($_POST["first_name"] ?? "") ?>"
                                maxlength="100"
                                autocomplete="given-name"
                                required
                            >
                        </div>

                        <div class="form-group">
                            <label for="middle_name">
                                Middle Name
                            </label>

                            <input
                                type="text"
                                id="middle_name"
                                name="middle_name"
                                placeholder="Enter middle name"
                                value="<?= e($_POST["middle_name"] ?? "") ?>"
                                maxlength="100"
                                autocomplete="additional-name"
                            >
                        </div>

                        <div class="form-group">
                            <label for="last_name">
                                Last Name <span class="required">*</span>
                            </label>

                            <input
                                type="text"
                                id="last_name"
                                name="last_name"
                                placeholder="Enter last name"
                                value="<?= e($_POST["last_name"] ?? "") ?>"
                                maxlength="100"
                                autocomplete="family-name"
                                required
                            >
                        </div>

                        <div class="form-group">
                            <label for="relationship_type">
                                Relationship <span class="required">*</span>
                            </label>

                            <select
                                id="relationship_type"
                                name="relationship_type"
                                required
                            >
                                <option value="">-- Select Relationship --</option>
                                <option
                                    value="FATHER"
                                    <?= (($_POST["relationship_type"] ?? "") === "FATHER") ? "selected" : "" ?>
                                >
                                    Father
                                </option>
                                <option
                                    value="MOTHER"
                                    <?= (($_POST["relationship_type"] ?? "") === "MOTHER") ? "selected" : "" ?>
                                >
                                    Mother
                                </option>
                                <option
                                    value="GUARDIAN"
                                    <?= (($_POST["relationship_type"] ?? "") === "GUARDIAN") ? "selected" : "" ?>
                                >
                                    Guardian
                                </option>
                            </select>
                        </div>

                        <div class="form-group full">
                            <label for="username">
                                Username <span class="required">*</span>
                            </label>

                            <input
                                type="text"
                                id="username"
                                name="username"
                                placeholder="Choose a username"
                                value="<?= e($_POST["username"] ?? "") ?>"
                                maxlength="100"
                                autocomplete="username"
                                required
                            >

                            <div class="hint">
                                Use 4–100 characters: letters, numbers, dots, underscores or hyphens.
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="password">
                                Password <span class="required">*</span>
                            </label>

                            <input
                                type="password"
                                id="password"
                                name="password"
                                placeholder="Create a password"
                                autocomplete="new-password"
                                required
                            >

                            <div class="hint">
                                Minimum 8 characters.
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="confirm_password">
                                Confirm Password <span class="required">*</span>
                            </label>

                            <input
                                type="password"
                                id="confirm_password"
                                name="confirm_password"
                                placeholder="Re-enter your password"
                                autocomplete="new-password"
                                required
                            >
                        </div>

                        <div class="form-group full">
                            <label for="registration_code">
                                Relationship Code <span class="required">*</span>
                            </label>

                            <input
                                type="text"
                                id="registration_code"
                                name="registration_code"
                                class="code-input"
                                placeholder="Enter the code provided by the school"
                                value="<?= e($_POST["registration_code"] ?? "") ?>"
                                maxlength="10"
                                minlength="10"
                                pattern="[A-Za-z0-9]{10}"
                                autocomplete="off"
                                required
                            >

                            <div class="hint">
                                Enter the 10-character code provided by your child's school.
                            </div>
                        </div>

                    </div>

                    <div class="actions">

                        <a
                            href="login.php"
                            class="button button-secondary"
                        >
                            Back to Login
                        </a>

                        <button
                            type="submit"
                            class="button button-primary"
                        >
                            Create Account
                        </button>

                    </div>

                </form>

                <div class="login-link">
                    Already have an account?
                    <a href="login.php">Sign in</a>
                </div>

            </div>

        <?php endif; ?>

        <div class="footer">
            &copy; <?= date("Y") ?> Student Results Management System
        </div>

    </div>

</main>

</body>
</html>
