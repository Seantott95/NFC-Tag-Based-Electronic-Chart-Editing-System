<?php
// Start session management - MUST be the very first line
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// Include database connection and audit function
require_once 'db_setup.php'; // Or db_connect.php
require_once 'audit_log_function.php';

$user_id_logout = $_SESSION["user_id"] ?? null;
$username_logout = $_SESSION["username"] ?? 'Unknown';

// --- Clear "Remember Me" Token from Database ---
if ($user_id_logout && $conn) {
    try {
        // Clear the token in the database for this user
        $sql_clear_token = "UPDATE users SET remember_token = NULL, remember_expires = NULL WHERE id = ?";
        $stmt_clear = $conn->prepare($sql_clear_token);
        if ($stmt_clear) {
            $stmt_clear->bind_param("i", $user_id_logout);
            $stmt_clear->execute();
            $stmt_clear->close();
            error_log("Remember Me: Token cleared from DB for user ID: {$user_id_logout}");
        } else {
             error_log("Remember Me: Failed to prepare statement to clear token for user ID: {$user_id_logout} - Error: " . $conn->error);
        }
    } catch (Exception $e) {
         error_log("Remember Me: Error clearing token from DB for user ID: {$user_id_logout} - " . $e->getMessage());
    }
}

// --- Clear "Remember Me" Cookie from Browser ---
// Expire the cookie by setting its time in the past
if (isset($_COOKIE['remember_me_token'])) {
    unset($_COOKIE['remember_me_token']); // Unset from $_COOKIE array
    setcookie('remember_me_token', '', time() - 3600, '/'); // Expire in browser
    error_log("Remember Me: Cookie cleared from browser.");
}

// Log the logout action
if ($user_id_logout) {
    log_audit($conn, $user_id_logout, $username_logout, 'LOGOUT_SUCCESS', 'User', $user_id_logout, 'User logged out.');
} else {
     log_audit($conn, null, null, 'LOGOUT_ATTEMPT', 'System', null, 'Logout initiated without valid session user ID.');
}

// Unset all session variables
$_SESSION = array();

// Destroy the session completely
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}
session_destroy();

// Close the database connection
if (isset($conn) && $conn instanceof mysqli) {
    closeDbConnection($conn);
}

// Redirect to login page
header("location: login.php?loggedout=true");
exit;
?>

