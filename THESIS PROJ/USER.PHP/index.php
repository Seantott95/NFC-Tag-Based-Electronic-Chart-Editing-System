<?php
// Initialize the session management. Must be the very first thing.
session_start();

// --- Check User Login Status ---
// Verify if the session indicates a logged-in user
if (isset($_SESSION["loggedin"]) && $_SESSION["loggedin"] === true && isset($_SESSION["role"])) {

    // --- Redirect Based on Role ---
    // Direct the user to the appropriate dashboard based on their stored role.
    $role = $_SESSION["role"];

    switch ($role) {
        case 'nurse':
            header("location: nurse_dashboard.php");
            exit; // Stop script execution after redirect
        case 'doctor':
            header("location: doctor_dashboard.php");
            exit; // Stop script execution after redirect
        case 'admin':
            header("location: admin_dashboard.php");
            exit; // Stop script execution after redirect
        default:
            // If the role stored in the session is somehow invalid or unexpected,
            // it's safest to log the user out and send them back to the login page.
            // This prevents potential access issues.
            error_log("Invalid role detected in session: " . $role . " for user ID: " . ($_SESSION["user_id"] ?? 'N/A'));
            // Clear session data and destroy the session
            $_SESSION = array();
            session_destroy();
            // Redirect to login
            header("location: login.php");
            exit; // Stop script execution after redirect
    }

} else {
    // --- User Not Logged In ---
    // If the session does not indicate a logged-in user,
    // redirect them to the login page to authenticate.
    header("location: login.php");
    exit; // Stop script execution after redirect
}
?>

