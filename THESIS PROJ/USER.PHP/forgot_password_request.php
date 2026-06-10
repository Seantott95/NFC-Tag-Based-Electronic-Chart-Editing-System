<?php
// Start session management
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// Initialize variables BEFORE including DB setup
$email = "";
$message = "";
$error = "";
$conn = null; // Initialize connection variable

// --- Include Database Connection and Audit Function ---
try {
    require_once 'db_setup.php'; // Should establish $conn
    require_once 'audit_log_function.php';
} catch (Throwable $e) { // Catch Throwable for PHP 7+ errors like connection failure
    error_log("CRITICAL ERROR in forgot_password_request.php: Failed to include setup files or connect to DB: " . $e->getMessage());
    $error = "System configuration error. Please contact support.";
    // Error is displayed in HTML below
}


// --- Process form submission ---
// Proceed only if the database connection was successful
if ($conn && $_SERVER["REQUEST_METHOD"] == "POST") {
    error_log("--- FORGOT PASSWORD DEBUG --- POST request received ---"); // Log start

    $email = trim(filter_input(INPUT_POST, 'email', FILTER_VALIDATE_EMAIL));
    error_log("Email received from form: [" . ($email ?: 'empty') . "]"); // Log email

    if (empty($email)) {
        $error = "Please enter your email address.";
        error_log("Validation Error: Email empty.");
    } elseif ($email === false) {
        $error = "Invalid email format.";
        error_log("Validation Error: Invalid email format.");
    } else {
        // --- Database Interaction ---
        $stmt = null; // Initialize statement variable
        $stmt_update = null; // Initialize update statement variable
        try {
            // Check if email exists AND user is active
            $sql = "SELECT id, username, is_active FROM users WHERE email = ? LIMIT 1";
            error_log("Preparing SQL to check email: " . $sql);
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                 error_log("DB Prepare Error (check email): " . $conn->error);
                 throw new Exception("Database error during email check preparation."); // Generic to user
            }
            error_log("Prepare successful (check email). Binding email: " . $email);

            $stmt->bind_param("s", $email);
            if (!$stmt->execute()) {
                 error_log("DB Execute Error (check email): " . $stmt->error);
                 // Close stmt before throwing IF it was successfully prepared
                 if ($stmt instanceof mysqli_stmt) { $stmt->close(); }
                 throw new Exception("Database error during email check execution."); // Generic to user
            }
            error_log("Execute successful (check email). Storing result.");
            $stmt->store_result();

            if ($stmt->num_rows == 1) {
                error_log("Email found in database.");
                $stmt->bind_result($user_id, $username, $is_active);
                $stmt->fetch();
                $stmt->close(); // Close select statement HERE after fetching

                if (!$is_active) {
                     $error = "This account is deactivated. Please contact the administrator.";
                     error_log("Account deactivated for email: " . $email . " (User: {$username})");
                     log_audit($conn, null, $username, 'FORGOT_PASSWORD_FAIL', 'User', $user_id, 'Attempt on deactivated account');
                } else {
                    error_log("Account is active. Generating token for User ID: {$user_id}");
                    // --- Generate Secure Token ---
                    $token = bin2hex(random_bytes(32));
                    $expires = date("U") + 3600; // Token expires in 1 hour
                    error_log("Token generated. Expires: " . date('Y-m-d H:i:s', $expires));

                    // --- Store Token in Database ---
                    $sql_update = "UPDATE users SET reset_token = ?, reset_expires = FROM_UNIXTIME(?) WHERE id = ?";
                    error_log("Preparing SQL to store token for User ID: {$user_id}");
                    $stmt_update = $conn->prepare($sql_update);
                     if (!$stmt_update) {
                        error_log("DB Prepare Error (store token): " . $conn->error);
                        throw new Exception("Database error preparing token storage."); // Generic to user
                     }
                    error_log("Prepare successful (store token). Binding token, expires, user_id: {$user_id}");

                    $stmt_update->bind_param("sii", $token, $expires, $user_id);

                    if ($stmt_update->execute()) {
                        error_log("Execute successful (store token). Affected rows: " . $stmt_update->affected_rows);
                        // Ensure update actually happened
                        if ($stmt_update->affected_rows === 1) {
                            // --- Simulate Sending Email ---
                            $reset_link = "http://" . $_SERVER['HTTP_HOST'] . dirname($_SERVER['PHP_SELF']) . "/reset_password.php?token=" . $token;

                            $message = "If an account with that email exists and is active, a password reset link has been generated. In a real system, this would be emailed.<br><br>";
                            $message .= "<strong>DEMO ONLY - Click this link to reset:</strong> <a href='" . htmlspecialchars($reset_link) . "'>" . htmlspecialchars($reset_link) . "</a>";
                            log_audit($conn, $user_id, $username, 'FORGOT_PASSWORD_REQUEST', 'User', $user_id, 'Reset token generated');
                        } else {
                             error_log("DB Update Warning (store token): Affected rows was not 1. User ID: {$user_id}");
                             // Close stmt_update before throwing IF IT EXISTS
                             if ($stmt_update instanceof mysqli_stmt) { $stmt_update->close(); }
                             throw new Exception("Failed to store reset token properly."); // Generic to user
                        }
                    } else {
                        error_log("DB Execute Error (store token): " . $stmt_update->error);
                        // Close stmt_update before throwing IF IT EXISTS
                        if ($stmt_update instanceof mysqli_stmt) { $stmt_update->close(); }
                        // Check for specific errors like unknown column more reliably
                        if ($conn->errno == 1054) { // Error code specifically for Unknown column
                             error_log("!!! SCHEMA ISSUE DETECTED: Column 'reset_token' or 'reset_expires' likely missing in 'users' table.");
                             throw new Exception("Database configuration error (Code: 1054)."); // More specific internal error
                        } else {
                             throw new Exception("Database error storing reset token."); // Generic to user
                        }
                    }
                    // Close update statement HERE after successful execution or handled error
                    // Check if it's an object and hasn't already been closed and connection is still valid
                    if (isset($stmt_update) && $stmt_update instanceof mysqli_stmt && isset($stmt_update->sqlstate) && $conn->thread_id) {
                         $stmt_update->close();
                     }
                } // end is_active check

            } else {
                // Email not found - show generic message
                error_log("Email not found in database: " . $email);
                $message = "If an account with that email exists, instructions will be sent."; // Standard security practice message
                log_audit($conn, null, $email, 'FORGOT_PASSWORD_FAIL', 'User', null, 'Email not found or invalid');
                // Close select statement if num_rows was 0 and it wasn't closed before
                 if ($stmt instanceof mysqli_stmt && isset($stmt->sqlstate) && $conn->thread_id) { $stmt->close(); } // Close only if not already closed
            }


        } catch (Exception $e) {
            // Log the detailed exception message ONLY in the server log
            error_log("Forgot Password Exception: " . $e->getMessage());
            // Show a generic error to the user
            $error = "An unexpected error occurred. Please try again later or contact support.";
            // *** NO LONGER TRYING TO CLOSE STATEMENTS IN CATCH BLOCK ***
        }
    }

     // Close connection if it was established and is still open
     if (isset($conn) && $conn instanceof mysqli && $conn->thread_id) {
        closeDbConnection($conn);
    }
} // End POST handling
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password - RTECES</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
</head>
<body>
    <div class="login-page-wrapper">
        <div class="login-box small-container">
            <div class="login-header">
                <h2>Forgot Your Password?</h2>
                <p>Enter your email address below, and we'll (simulate) sending instructions to reset your password.</p>
            </div>

            <?php if (!empty($error)): ?>
                <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>
            <?php if (!empty($message)): ?>
                <div class="message success"><?php echo $message; // Contains HTML link ?></div>
            <?php endif; ?>

            <?php if (empty($message) && empty($error) || (!empty($error) && $_SERVER["REQUEST_METHOD"] != "POST")): // Show form if no message/error OR if validation error on POST ?>
            <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>" method="post" class="login-form">
                <div class="input-group">
                    <label for="email"><i class="fas fa-envelope icon"></i> Email Address</label>
                    <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($email); ?>" placeholder="Enter your registered email" required>
                </div>
                <button type="submit" class="btn-login">Send Reset Instructions</button>
            </form>
            <?php endif; ?>

            <div class="signup-link" style="margin-top: 20px;">
                <p><a href="login.php" class="link-back">Back to Login</a></p>
            </div>
        </div>
    </div>
</body>
</html>

