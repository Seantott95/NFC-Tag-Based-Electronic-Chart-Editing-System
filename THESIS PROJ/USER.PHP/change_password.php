<?php
// Start session management
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// Check if user is logged in
if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true) {
    header("location: login.php");
    exit;
}
// Session Timeout Check
$timeout_duration = 1800;
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout_duration) {
    session_unset(); session_destroy(); header("location: login.php?timeout=true"); exit;
}
$_SESSION['last_activity'] = time();

// Include database connection and audit function
require_once 'db_setup.php'; // Or db_connect.php
require_once 'audit_log_function.php';

$user_id = $_SESSION["user_id"];
$username = $_SESSION["username"];
$message = '';
$current_password = '';
$new_password = '';
$confirm_new_password = '';

// Process form submission
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    error_log("--- CHANGE PASSWORD DEBUG (PLAIN TEXT) --- User: {$username} (ID: {$user_id}) ---");

    $current_password = trim($_POST['current_password']);
    $new_password = trim($_POST['new_password']);
    $confirm_new_password = trim($_POST['confirm_new_password']);
    $change_err = '';

    // Validation
    if (empty($current_password)) { $change_err = "Current password is required."; }
    elseif (empty($new_password)) { $change_err = "New password is required."; }
    // elseif (strlen($new_password) < 8) { $change_err = "New password must be at least 8 characters long."; } // Optional
    elseif ($new_password !== $confirm_new_password) { $change_err = "New password and confirmation do not match."; }

    if (empty($change_err)) {
        error_log("Validation passed. Fetching current plain text password.");
        $stmt_fetch = null;
        $stmt_update = null;
        try {
            // Fetch current PLAIN TEXT password from DB
            $sql_fetch = "SELECT password FROM users WHERE id = ?"; // Fetch plain text
            $stmt_fetch = $conn->prepare($sql_fetch);
            if (!$stmt_fetch) throw new Exception("Prepare failed (Fetch Plain PW): " . $conn->error);

            $stmt_fetch->bind_param("i", $user_id);
            if (!$stmt_fetch->execute()) throw new Exception("Execute failed (Fetch Plain PW): " . $stmt_fetch->error);
            $stmt_fetch->store_result();

            if ($stmt_fetch->num_rows == 1) {
                $stmt_fetch->bind_result($current_db_password); // Get plain text from DB
                $stmt_fetch->fetch();
                $stmt_fetch->close();
                error_log("Current Plain Password from DB: [" . $current_db_password . "]");

                // !! INSECURE: Verify the CURRENT password using direct comparison !!
                if ($current_password === $current_db_password) {
                    error_log("Current password matches (plain text). Proceeding to update.");
                    // Current password is correct, update with the NEW plain text password

                    // !! INSECURE: Store new password as plain text !!
                    $new_password_to_store = $new_password;
                    error_log("New password (plain text) to store: [" . $new_password_to_store . "]");

                    // Prepare update statement
                    $sql_update = "UPDATE users SET password = ? WHERE id = ?";
                    $stmt_update = $conn->prepare($sql_update);
                    if (!$stmt_update) throw new Exception("Prepare failed (Update Plain PW): " . $conn->error);

                    $stmt_update->bind_param("si", $new_password_to_store, $user_id);

                    if ($stmt_update->execute()) {
                        error_log("UPDATE statement executed successfully (plain text). Affected rows: " . $stmt_update->affected_rows);
                        if ($stmt_update->affected_rows === 1) {
                            $message = "<div class='message success'>Password updated successfully!</div>";
                            log_audit($conn, $user_id, $username, 'CHANGE_PASSWORD_SUCCESS', 'User', $user_id, 'User changed own password (plain text)');
                        } else {
                            error_log("UPDATE affected 0 rows for User ID: {$user_id}");
                            throw new Exception("Password update failed (0 rows affected).");
                        }
                    } else {
                        throw new Exception("Execute failed (Update Plain PW): " . $stmt_update->error);
                    }
                    $stmt_update->close();

                } else {
                    $change_err = "Incorrect current password.";
                    error_log("Current password verification FAILED (plain text check). Typed: [{$current_password}], DB: [{$current_db_password}]");
                    log_audit($conn, $user_id, $username, 'CHANGE_PASSWORD_FAIL', 'User', $user_id, 'Incorrect current password (plain text)');
                }
            } else {
                $change_err = "User not found.";
                 error_log("Change Password Error: User ID {$user_id} not found.");
                 if ($stmt_fetch instanceof mysqli_stmt) { $stmt_fetch->close(); }
            }

        } catch (Exception $e) {
            $message = "<div class='message error'>Error changing password: " . htmlspecialchars($e->getMessage()) . "</div>";
            error_log("Change Password Exception (Plain Text) for User ID {$user_id}: " . $e->getMessage());
            if (isset($stmt_fetch) && $stmt_fetch instanceof mysqli_stmt && isset($stmt_fetch->sqlstate)) { $stmt_fetch->close(); }
            if (isset($stmt_update) && $stmt_update instanceof mysqli_stmt && isset($stmt_update->sqlstate)) { $stmt_update->close(); }
        }
    } else {
         $message = "<div class='message error'>" . htmlspecialchars($change_err) . "</div>";
         error_log("Change Password Validation Error: " . $change_err);
    }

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
    <title>Change Password - RTECES</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
</head>
<body>
    <header class="main-header">
         <!-- Header remains the same -->
        <div class="header-content">
            <h1 class="header-title">RTECES</h1>
            <div class="user-info">
                <span><?php echo htmlspecialchars($_SESSION["username"]); ?> (<?php echo ucfirst(htmlspecialchars($_SESSION["role"])); ?>)</span>
                 | <a href="profile.php">My Profile</a> | <a href="logout.php" class="btn btn-logout">Logout</a>
            </div>
        </div>
        <div class="dashboard-subtitle">Change Password</div>
    </header>

    <div class="container small-container">
        <h2>Change Your Password</h2>

        <?php echo $message; ?>
         <?php if (!empty($change_err)) echo "<div class='error-message'>" . htmlspecialchars($change_err) . "</div>"; ?>

        <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>" method="post" class="change-password-form">
             <!-- Form fields remain the same -->
            <div class="input-group"> <label for="current_password"><i class="fas fa-key icon"></i> Current Password:*</label> <input type="password" id="current_password" name="current_password" required> </div>
            <div class="input-group"> <label for="new_password"><i class="fas fa-lock icon"></i> New Password:*</label> <input type="password" id="new_password" name="new_password" required placeholder="Min 8 characters (optional)"> </div>
            <div class="input-group"> <label for="confirm_new_password"><i class="fas fa-lock icon"></i> Confirm New Password:*</label> <input type="password" id="confirm_new_password" name="confirm_new_password" required> </div>
            <button type="submit" class="btn">Update Password</button>
            <br><br>
            <a href="<?php switch ($_SESSION['role']) { case 'admin': echo 'admin_dashboard.php'; break; case 'doctor': echo 'doctor_dashboard.php'; break; case 'nurse': echo 'nurse_dashboard.php'; break; default: echo 'login.php'; } ?>" class="link-back">Back to Dashboard</a>
        </form>
    </div>

    <footer>
        <p>&copy; <?php echo date("Y"); ?> RTECES - The Premier Medical Center</p>
    </footer>
</body>
</html>

