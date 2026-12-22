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


/*
|--------------------------------------------------------------------------
| Handle Login
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $username = trim($_POST["username"] ?? "");
    $password = $_POST["password"] ?? "";


    /*
    |--------------------------------------------------------------------------
    | Validate input
    |--------------------------------------------------------------------------
    */

    if ($username === "" || $password === "") {

        $error = "Please enter your username and password.";

    } else {

        /*
        |--------------------------------------------------------------------------
        | Get user account and role
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        | The users table does not contain a "status" column.
        | Therefore, we do not reference u.status here.
        |
        */

        $stmt = $pdo->prepare("
            SELECT
                u.user_id,
                u.username,
                u.password_hash,
                u.first_name,
                u.middle_name,
                u.last_name,
                r.role_code,
                r.role_name,
                ur.department_id,
                ur.school_id
            FROM users u
            JOIN user_roles ur
                ON u.user_id = ur.user_id
            JOIN roles r
                ON ur.role_id = r.role_id
            WHERE u.username = ?
            LIMIT 1
        ");

        $stmt->execute([
            $username
        ]);

        $user = $stmt->fetch(PDO::FETCH_ASSOC);


        /*
        |--------------------------------------------------------------------------
        | Verify password
        |--------------------------------------------------------------------------
        */

        if (
            $user &&
            password_verify(
                $password,
                $user["password_hash"]
            )
        ) {

            /*
            |--------------------------------------------------------------------------
            | Regenerate session ID after successful login
            |--------------------------------------------------------------------------
            */

            session_regenerate_id(true);


            /*
            |--------------------------------------------------------------------------
            | Store authenticated user information
            |--------------------------------------------------------------------------
            */

            $_SESSION["user_id"] = $user["user_id"];
            $_SESSION["username"] = $user["username"];

            $_SESSION["first_name"] = $user["first_name"];
            $_SESSION["middle_name"] = $user["middle_name"];
            $_SESSION["last_name"] = $user["last_name"];

            $_SESSION["role_code"] = $user["role_code"];
            $_SESSION["role_name"] = $user["role_name"];

            $_SESSION["department_id"] = $user["department_id"];
            $_SESSION["school_id"] = $user["school_id"];


            /*
            |--------------------------------------------------------------------------
            | Redirect to role router
            |--------------------------------------------------------------------------
            */

            header("Location: ../dashboards/index.php");
            exit;


        } else {

            /*
            |--------------------------------------------------------------------------
            | Invalid login
            |--------------------------------------------------------------------------
            */

            $error = "Please! Enter Correct username or password.";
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

    <title>
        Login | Student Results Management System
    </title>


    <style>

        :root {

            --blue: #0876d1;
            --blue-dark: #0667b7;
            --gold: #efa900;
            --navy: #143754;
            --heading: #233b53;
            --text: #68788a;
            --muted: #93a0ae;
            --border: #d8dde4;
            --line: #dbe5ee;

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

            background: #f7f9fc;

            color: var(--text);

        }


        .login-topbar {
            width: 100%;
            min-height: 80px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0 20px;
            background: var(--navy);
            border-bottom: 3px solid var(--blue);
        }

        .login-topbar-title {
            color: #fff;
            font-size: 28px;
            line-height: 1.15;
            font-weight: 700;
            text-align: center;
            white-space: nowrap;
        }

        .login-page {

            flex: 1;
            width: 100%;

            display: flex;

            align-items: center;

            justify-content: center;

            padding: 36px 42px;

        }


        .login-container {

            width: 100%;

            max-width: 1480px;

            display: grid;

            grid-template-columns:
                minmax(0, 1.48fr)
                minmax(410px, .82fr);

            gap: 72px;

            align-items: center;

        }


        .login-image-panel {

            width: 100%;

            aspect-ratio: 1.58 / 1;

            overflow: hidden;

            border-radius: 21px;

            background: #edf3f7;

            box-shadow:
                0 13px 32px
                rgba(18, 75, 111, .13);

        }


        .login-image-panel img {

            width: 100%;

            height: 100%;

            display: block;

            object-fit: cover;

            object-position: center center;

        }


        .login-panel {

            width: 100%;

            max-width: 500px;

            justify-self: center;

            text-align: center;

        }


        .brand-logo {

            width: 128px;

            height: 128px;

            margin: 0 auto 29px;

            display: flex;

            align-items: center;

            justify-content: center;

        }


        .brand-logo img {

            width: 128px;

            height: 128px;

            display: block;

            object-fit: contain;

        }


        .login-title {

            max-width: 490px;

            margin: 0 auto 9px;

            color: var(--heading);

            font-size: 29px;

            line-height: 1.52;

            font-weight: 700;

        }


        .login-subtitle {

            margin-bottom: 34px;

            color: var(--muted);

            font-size: 15.5px;

            line-height: 1.6;

        }


        .login-error {

            padding: 12px 15px;

            margin-bottom: 20px;

            border: 1px solid #efb4b0;

            border-radius: 7px;

            background: #fff5f5;

            color: #b42318;

            font-size: 14px;

            text-align: left;

        }


        .login-form {

            width: 100%;

            text-align: left;

        }


        .form-group {

            margin-bottom: 22px;

        }


        .form-group label {

            display: block;

            margin-bottom: 8px;

            color: #566174;

            font-size: 14px;

            font-weight: 600;

        }


        .form-group input {

            width: 100%;

            height: 49px;

            padding: 0 17px;

            border: 1px solid var(--border);

            border-radius: 7px;

            background: #fff;

            color: #394454;

            font-family: inherit;

            font-size: 15px;

            outline: none;

            transition:
                border-color .2s ease,
                box-shadow .2s ease;

        }


        .form-group input::placeholder {
            color: #b2bac6;
        }


        .form-group input:focus {

            border-color: var(--blue);

            box-shadow:
                0 0 0 3px
                rgba(8, 118, 209, .09);

        }


        .show-password {

            display: flex;

            align-items: center;

            gap: 9px;

            margin-top: -3px;

            margin-bottom: 22px;

            color: #6b7585;

            font-size: 14px;

            cursor: pointer;

            user-select: none;

        }


        .show-password input {

            width: 19px;

            height: 19px;

            accent-color: var(--blue);

            cursor: pointer;

        }


        .login-button {

            width: 100%;

            height: 49px;

            border: 0;

            border-radius: 7px;

            background: var(--blue);

            color: #fff;

            font-family: inherit;

            font-size: 16px;

            font-weight: 600;

            cursor: pointer;

            transition:
                background .2s ease,
                box-shadow .2s ease,
                transform .1s ease;

        }


        .login-button:hover {

            background: var(--blue-dark);

            box-shadow:
                0 5px 14px
                rgba(8, 118, 209, .17);

        }


        .login-button:active {

            transform: translateY(1px);

        }


        .create-account {
            width: 100%;
            height: 49px;
            margin-top: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            border: 1px solid var(--blue);
            border-radius: 7px;
            background: #fff;
            color: var(--blue);
            font-family: inherit;
            font-size: 15px;
            font-weight: 600;
            text-decoration: none;
            transition: background .2s ease, color .2s ease, box-shadow .2s ease;
        }

        .create-account:hover {
            background: #edf6ff;
            color: var(--blue-dark);
            box-shadow: 0 5px 14px rgba(8, 118, 209, .10);
        }

        .password-help {

            margin-top: 23px;

            color: var(--blue);

            font-size: 14px;

            font-weight: 600;

            text-align: center;

        }


        .login-footer {

            display: flex;

            align-items: center;

            justify-content: center;

            gap: 19px;

            margin-top: 43px;

            color: #7b8492;

            font-size: 13px;

        }


        .login-footer::before,
        .login-footer::after {

            content: "";

            height: 1px;

            flex: 1;

            background: var(--line);

        }


        .login-footer span {

            white-space: nowrap;

        }


        @media (max-width: 900px) {
            .login-topbar {
                min-height: 80px;
                padding: 0 20px;
            }

            .login-topbar-title {
                font-size: 24px;
                white-space: normal;
            }
        }

        @media (max-width: 600px) {
            .login-topbar {
                min-height: 80px;
                padding: 10px 17px;
            }

            .login-topbar-title {
                font-size: 20px;
                white-space: normal;
            }
        }

        @media (max-width: 1100px) {

            .login-container {

                grid-template-columns:
                    minmax(0, 1.25fr)
                    minmax(360px, .85fr);

                gap: 48px;

            }


            .login-title {

                font-size: 26px;

            }

        }


        @media (max-width: 900px) {

            .login-page {

                padding: 30px 22px;

            }


            .login-container {

                grid-template-columns: 1fr;

                gap: 40px;

                max-width: 650px;

            }


            .login-panel {

                order: 1;

            }


            .login-image-panel {

                order: 2;

                aspect-ratio: 1.58 / 1;

            }

        }


        @media (max-width: 600px) {

            .login-page {

                padding: 24px 17px;

            }


            .login-container {

                gap: 30px;

            }


            .brand-logo {

                width: 94px;

                height: 94px;

                margin-bottom: 23px;

            }


            .brand-logo img {

                width: 94px;

                height: 94px;

            }


            .login-title {

                font-size: 23px;

                line-height: 1.45;

            }


            .login-subtitle {

                font-size: 14px;

                margin-bottom: 27px;

            }


            .login-image-panel {

                border-radius: 16px;

            }


            .login-footer {

                margin-top: 33px;

                font-size: 10.5px;

            }

        }

    </style>

</head>


<body>


<header class="login-topbar">
    <div class="login-topbar-title">
        Student Results Management System
    </div>
</header>

<div class="login-page">

    <div class="login-container">


        <!-- ============================================================
             LOGIN IMAGE
             ============================================================ -->

        <div class="login-image-panel">

            <img
                src="../assets/images/login-student.png"
                alt="Student learning in a classroom"
            >

        </div>


        <!-- ============================================================
             LOGIN PANEL
             ============================================================ -->

        <div class="login-panel">


            <div
                class="brand-logo"
                aria-label="Student Results Management System"
            >

                <img
                    src="../assets/images/srms-logo.png"
                    alt="Student Results Management System logo"
                >

            </div>


            <h1 class="login-title">

                Welcome to Student Results Management System (SRMS)

            </h1>


            <p class="login-subtitle">

                Please sign in to your account and start the session

            </p>


            <?php if ($error !== ""): ?>

                <div class="login-error">

                    <?php
                    echo htmlspecialchars($error);
                    ?>

                </div>

            <?php endif; ?>


            <form
                method="POST"
                action=""
                class="login-form"
                autocomplete="on"
            >


                <div class="form-group">

                    <label for="username">
                        Username
                    </label>

                    <input
                        type="text"
                        id="username"
                        name="username"
                        placeholder="Enter your username"
                        value="<?php
                            echo htmlspecialchars(
                                $_POST["username"] ?? ""
                            );
                        ?>"
                        autocomplete="username"
                        required
                        autofocus
                    >

                </div>


                <div class="form-group">

                    <label for="password">
                        Password
                    </label>

                    <input
                        type="password"
                        id="password"
                        name="password"
                        placeholder="Enter your password"
                        autocomplete="current-password"
                        required
                    >

                </div>


                <label class="show-password">

                    <input
                        type="checkbox"
                        id="showPassword"
                    >

                    <span>
                        Show Password
                    </span>

                </label>


                <button
                    type="submit"
                    class="login-button"
                >
                    Sign in
                </button>

                <a
                    href="create_account.php"
                    class="create-account"
                >
                    Create Account
                </a>


            </form>


            <p class="password-help">

                Forgot Password? Contact your system administrator.

            </p>


            <div class="login-footer">

                <span>

                    &copy;
                    <?php echo date("Y"); ?>
                    Student Results Management System

                </span>

            </div>


        </div>

    </div>

</div>


<script>

    const showPassword =
        document.getElementById("showPassword");

    const passwordInput =
        document.getElementById("password");


    showPassword.addEventListener(
        "change",
        function () {

            passwordInput.type =
                this.checked
                    ? "text"
                    : "password";

        }
    );

</script>


</body>

</html>