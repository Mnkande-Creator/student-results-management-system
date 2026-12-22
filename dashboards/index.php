<?php

require_once "../includes/auth.php";

if (!is_logged_in()) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role_code"] ?? "") === "SYSTEM_ADMIN") {
    header("Location: ../system_admin/system_administration.php");
    exit;
}

$role = $_SESSION["role_code"] ?? null;

switch ($role) {

    case "TEACHER":
        header("Location: ../teacher/dashboard.php");
        exit;

    case "ACADEMIC_OFFICER":
        header("Location: ../academic_officer/dashboard.php");
        exit;

    case "DEO_PRIMARY":
    case "DEO_SECONDARY":
        header("Location: ../deo/dashboard.php");
        exit;

    case "PARENT":
        header("Location: ../parent/dashboard.php");
        exit;

    case "SCHOOL_ADMIN":
        header("Location: ../school_admin/dashboard.php");
        exit;

    default:
        http_response_code(403);
        echo "<h1>Access Denied</h1>";
        echo "<p>Your account does not have a valid role.</p>";
        exit;
}