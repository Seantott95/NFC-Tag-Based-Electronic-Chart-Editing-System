<?php
// Start session management
if (session_status() === PHP_SESSION_NONE) { session_start(); }

require_once 'db_setup.php'; // Or db_connect.php
require_once 'audit_log_function.php';

$token = "";
$user_id = null;
$username = null;
$message = "";
$error = "";
$show_form = false; // Flag to control form display

// --- Verify Token from URL ---
if (isset($_GET['token'])) {
    $token = trim($_GET['token']);

    if (empty($token) || !ctype_xdigit($token) || strlen($token) !== 64) {
        $error = "Invalid or missing password reset token format.";
        log_audit($conn, null, null, 'RESET_PASSWORD_TOKEN_INVALID', 'System', null, 'Invalid token format');
    } else {
        // Find user by valid, non-expired token
        $sql = "SELECT id, username FROM users WHERE reset_token = ? AND reset_expires > NOW() AND is_active = 1 LIMIT 1";
        $stmt_check = $conn->prepare($sql); // Renamed to avoid conflict
        if ($stmt_check) {
            $stmt_check->bind_param("s", $token);
            if ($stmt_check->execute()) {
                $stmt_check->store_result();
                if ($stmt_check->num_rows == 1) {
                    $stmt_check->bind_result($user_id, $username);
                    $stmt_check->fetch();
                    $show_form = true;
                    log_audit($conn, $user_id, $username, 'RESET_PASSWORD_TOKEN_VALID', 'User', $user_id, 'Valid token presented');
                } else {
                    $error = "Password reset link is invalid, has expired, or account inactive.";
                    log_audit($conn, null, null, 'RESET_PASSWORD_TOKEN_INVALID', 'System', null, 'Invalid/expired/inactive token');
                    error_log("Reset Token Check: No valid user found for token: " . htmlspecialchars($token));
                }
            } else {
                $error = "Error verifying token. Please try again.";
                error_log("Reset Token Check Execute Error: " . $stmt_check->error);
            }
            $stmt_check->close();
        } else {
            $error = "Error preparing token check. Please contact support.";
            error_log("Reset Token Check Prepare Error: " . $conn->error);
        }
    }
} else {
    $error = "No password reset token provided.";
}


// --- Process New Password Submission ---
if ($conn && $_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['reset_password'])) {
    error_log("--- RESET PASSWORD POST DEBUG ---"); // Log POST start

    $token_from_form = trim($_POST['token']);
    $user_id_from_form = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
    $new_password = trim($_POST['new_password']);
    $confirm_password = trim($_POST['confirm_new_password']);
    $reset_err = '';
    $show_form = true; // Keep form visible on error

    // Re-fetch username for logging
    $username_for_log = '(unknown)';
    if($user_id_from_form){
        $sql_get_user = "SELECT username FROM users WHERE id = ?";
        $stmt_get_user = $conn->prepare($sql_get_user);
        if($stmt_get_user){ $stmt_get_user->bind_param("i", $user_id_from_form); if($stmt_get_user->execute()){ $stmt_get_user->bind_result($username_for_log); $stmt_get_user->fetch(); } $stmt_get_user->close(); }
    }
    error_log("Attempting reset for User ID: {$user_id_from_form}, Username: {$username_for_log}, Token (form): " . substr($token_from_form, 0, 10) . "...");


    // Validate token and ID again server-side
    // Compare token from hidden form field ($token_from_form) with token from original GET request ($token)
    if ($token !== $token_from_form || !$user_id_from_form || $user_id !== $user_id_from_form) { // Added check if ID matches GET ID
         $reset_err = "Token or User ID mismatch. Please use the original link.";
         error_log("Reset Password POST Error: Token/ID mismatch. FormToken: [".substr($token_from_form,0,10)."...], URLToken: [".substr($token,0,10)."...], FormID: [{$user_id_from_form}], GetID: [{$user_id}]");
    } elseif (empty($new_password)) { $reset_err = "New password cannot be empty."; }
    elseif (strlen($new_password) < 8) { $reset_err = "New password must be at least 8 characters long."; }
    elseif ($new_password !== $confirm_password) { $reset_err = "New password and confirmation do not match."; }

    if (empty($reset_err)) {
        error_log("POST Validation passed. Hashing new password.");
        // Hash the new password
        $new_hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
        if ($new_hashed_password === false) {
             $reset_err = "Security Error: Could not process the new password.";
             error_log("Reset Password Hash Error for User ID: " . $user_id_from_form);
        } else {
            error_log("New password hashed. Preparing UPDATE statement.");
            $stmt_update = null; // Initialize
            try {
                // Update password AND clear the reset token/expiry
                // Verify token and expiry AGAIN in WHERE clause
                $sql_update = "UPDATE users SET password = ?, reset_token = NULL, reset_expires = NULL WHERE id = ? AND reset_token = ? AND reset_expires > NOW()";
                error_log("SQL Update: " . $sql_update); // Log the SQL
                $stmt_update = $conn->prepare($sql_update);
                if (!$stmt_update) throw new Exception("Database prepare error (reset password): " . $conn->error);

                error_log("Binding params: NewHash=[...], UserID=[{$user_id_from_form}], Token=[".substr($token_from_form,0,10)."...]");
                $stmt_update->bind_param("sis", $new_hashed_password, $user_id_from_form, $token_from_form);

                error_log("Executing UPDATE statement...");
                if ($stmt_update->execute()) {
                    $affected_rows = $stmt_update->affected_rows; // Get affected rows
                    error_log("UPDATE Execute successful. Affected rows: " . $affected_rows); // Log affected rows

                    // Check if exactly one row was updated
                    if ($affected_rows == 1) {
                        $message = "Your password has been reset successfully. You can now log in.";
                        log_audit($conn, $user_id_from_form, $username_for_log, 'RESET_PASSWORD_SUCCESS', 'User', $user_id_from_form, 'Password reset via token');
                        $show_form = false;
                    } else {
                         // Token might have expired/been used/invalid ID
                         $reset_err = "Failed to update password. Link may be expired or already used.";
                         log_audit($conn, $user_id_from_form, $username_for_log, 'RESET_PASSWORD_FAIL', 'User', $user_id_from_form, 'Token invalid/expired during UPDATE (0 rows affected)');
                         error_log("Reset Password Update Error: Affected rows = {$affected_rows} for User ID {$user_id_from_form}");
                    }
                } else {
                     error_log("DB Execute Error (reset password): " . $stmt_update->error); // Log the specific DB error
                     throw new Exception("Database execute error (reset password).");
                }
                $stmt_update->close(); // Close here after execute

            } catch (Exception $e) {
                 $reset_err = "An error occurred while resetting your password."; // Generic error to user
                 error_log("Reset Password Exception for User ID {$user_id_from_form}: " . $e->getMessage()); // Detailed log
                 if (isset($stmt_update) && $stmt_update instanceof mysqli_stmt && isset($stmt_update->sqlstate)) { $stmt_update->close(); } // Close if open on exception
            }
        } // end hash check
    } // end validation check

    // If there was an error during POST, update the $error variable
    if (!empty($reset_err)) {
        $error = $reset_err; // Display reset specific errors
        error_log("Reset Password Error Displayed: " . $error); // Log error shown to user
    }

} // End POST handling


// Close connection if it's still open
if (isset($conn) && $conn instanceof mysqli && $conn->thread_id) {
    closeDbConnection($conn);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password - RTECES</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
</head>
<body>
     <div class="login-page-wrapper">
        <div class="login-box small-container">
            <div class="login-header">
                <h2>Reset Your Password</h2>
            </div>

             <?php if (!empty($error)): ?>
                <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>
             <?php if (!empty($message)): ?>
                <div class="message success"><?php echo htmlspecialchars($message); ?></div>
            <?php endif; ?>


            <?php if ($show_form): ?>
                <p>Please enter your new password below for user <strong><?php echo htmlspecialchars($username ?? 'unknown'); ?></strong>.</p>
                <!-- Ensure token is passed in action URL for GET fallback if needed -->
                <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]) . '?token=' . htmlspecialchars($token); ?>" method="post" class="login-form">
                    <!-- Hidden fields to pass token and user ID securely -->
                    <input type="hidden" name="token" value="<?php echo htmlspecialchars($token); ?>">
                    <input type="hidden" name="user_id" value="<?php echo htmlspecialchars($user_id); ?>">

                    <div class="input-group">
                        <label for="new_password"><i class="fas fa-lock icon"></i> New Password</label>
                        <input type="password" id="new_password" name="new_password" required placeholder="Min 8 characters">
                    </div>
                    <div class="input-group">
                        <label for="confirm_new_password"><i class="fas fa-lock icon"></i> Confirm New Password</label>
                        <input type="password" id="confirm_new_password" name="confirm_new_password" required>
                    </div>
                    <button type="submit" name="reset_password" class="btn-login">Reset Password</button>
                </form>
            <?php endif; ?>

             <div class="signup-link" style="margin-top: 20px;">
                <?php if ($show_form || !empty($error)): // Show if form is visible or there was an error ?>
                    <p><a href="login.php" class="link-back">Back to Login</a></p>
                <?php else: // Only show on success message ?>
                     <p>Redirecting to login page...</p>
                     <script> setTimeout(function(){ window.location.href = 'login.php?reset=success'; }, 3000); </script> <!-- Redirect after 3 seconds -->
                     <p><a href="login.php" class="link-back">Click here if you are not redirected.</a></p>
                <?php endif; ?>
            </div>

        </div>
    </div>
</body>
</html>

