<?php

session_start();

/**
 * Check whether a user is logged in.
 */
function is_logged_in()
{
    return isset($_SESSION['user_id']);
}

/**
 * Get the currently logged-in user's ID.
 */
function get_user_id()
{
    return $_SESSION['user_id'] ?? null;
}

/**
 * Get the currently logged-in user's username.
 */
function get_username()
{
    return $_SESSION['username'] ?? null;
}

/**
 * Log the user out.
 */
function logout_user()
{
    $_SESSION = [];

    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params["path"],
            $params["domain"],
            $params["secure"],
            $params["httponly"]
        );
    }

    session_destroy();
}