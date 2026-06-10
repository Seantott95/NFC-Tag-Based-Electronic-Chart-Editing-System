<?php
// Start session management
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// Check if user is logged in AND is an admin
if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true || $_SESSION["role"] !== 'admin') {
    header("location: login.php?error=unauthorized");
    exit;
}
// Session Timeout Check
$timeout_duration = 1800; // 30 minutes
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout_duration) {
    session_unset(); session_destroy(); header("location: login.php?timeout=true"); exit;
}
$_SESSION['last_activity'] = time(); // Update activity

// Include database connection and audit function
require_once 'db_setup.php'; // Or db_connect.php if using separate connection
require_once 'audit_log_function.php';

$admin_id = $_SESSION["user_id"];
$admin_username = $_SESSION["username"];
$user_to_edit_id = null;
$user_data = null;
$message = '';
$form_values = [ // Store current values for form display
    'username' => '', 'role' => '', 'first_name' => '', 'last_name' => '',
    'employee_id' => '', 'department' => '', 'contact_number' => '', 'email' => '',
    'license_number' => '', 'specialty' => '', 'is_active' => 1
];

// --- Get User ID from URL ---
if (isset($_GET['user_id']) && filter_var($_GET['user_id'], FILTER_VALIDATE_INT)) {
    $user_to_edit_id = (int)$_GET['user_id'];

    // Prevent admin from editing themselves via this form (use profile/password change)
    if ($user_to_edit_id === $admin_id) {
        header("location: admin_dashboard.php?message=" . urlencode("<div class='message error'>Cannot edit your own account here. Use Profile page.</div>"));
        exit;
    }

} else {
    header("location: admin_dashboard.php?message=" . urlencode("<div class='message error'>Invalid or missing User ID for editing.</div>"));
    exit;
}

// --- Handle Form Submission (Update User) ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_user'])) {
    // Sanitize and validate inputs (similar to add user, but allow username change carefully or disallow)
    $edit_username = trim(filter_input(INPUT_POST, 'username', FILTER_SANITIZE_STRING)); // Consider if username should be editable
    $edit_role = filter_input(INPUT_POST, 'role', FILTER_SANITIZE_STRING);
    $edit_first_name = trim(filter_input(INPUT_POST, 'first_name', FILTER_SANITIZE_STRING));
    $edit_last_name = trim(filter_input(INPUT_POST, 'last_name', FILTER_SANITIZE_STRING));
    $edit_employee_id = trim(filter_input(INPUT_POST, 'employee_id', FILTER_SANITIZE_STRING));
    $edit_department = trim(filter_input(INPUT_POST, 'department', FILTER_SANITIZE_STRING));
    $edit_contact_number = trim(filter_input(INPUT_POST, 'contact_number', FILTER_SANITIZE_STRING));
    $edit_email = trim(filter_input(INPUT_POST, 'email', FILTER_VALIDATE_EMAIL));
    $edit_license_number = trim(filter_input(INPUT_POST, 'license_number', FILTER_SANITIZE_STRING));
    $edit_specialty = trim(filter_input(INPUT_POST, 'specialty', FILTER_SANITIZE_STRING));
    $edit_is_active = isset($_POST['is_active']) ? 1 : 0;
    $edit_err = '';

    // Validation (reuse logic from admin_dashboard, check uniqueness if needed)
    if (empty($edit_username)) { $edit_err = "Username is required."; }
    elseif (!in_array($edit_role, ['nurse', 'doctor', 'admin'])) { $edit_err = "Invalid role selected."; }
    elseif (empty($edit_first_name) || empty($edit_last_name)) { $edit_err = "First and Last name are required.";}
    elseif (empty($edit_employee_id)) { $edit_err = "Employee ID is required."; }
    elseif ($edit_email === false) { $edit_err = "Invalid email format entered."; }
    // Add checks for uniqueness of username, employee_id, email *excluding the current user*

    if (empty($edit_err)) {
        try {
            $sql_update = "UPDATE users SET
                            username = ?, role = ?, first_name = ?, last_name = ?,
                            employee_id = ?, department = ?, contact_number = ?, email = ?,
                            license_number = ?, specialty = ?, is_active = ?
                           WHERE id = ?"; // Update based on ID
            $stmt_update = $conn->prepare($sql_update);
            if (!$stmt_update) throw new Exception("Prepare failed (Update User): " . $conn->error);

            $stmt_update->bind_param("ssssssssssii",
                $edit_username, $edit_role, $edit_first_name, $edit_last_name,
                $edit_employee_id, $edit_department, $edit_contact_number, $edit_email,
                $edit_license_number, $edit_specialty, $edit_is_active,
                $user_to_edit_id // The WHERE clause parameter
            );

            if ($stmt_update->execute()) {
                if ($stmt_update->affected_rows > 0) {
                    $message = "<div class='message success'>User details updated successfully.</div>";
                    log_audit($conn, $admin_id, $admin_username, 'EDIT_USER', 'User', $user_to_edit_id, "Details updated for user {$edit_username}");
                    // Optionally redirect back to admin dashboard after success
                    // header("location: admin_dashboard.php?message=" . urlencode($message)); exit;
                } else {
                     $message = "<div class='message info'>No changes were made to the user details.</div>";
                }
            } else {
                 throw new Exception("Execute failed (Update User): " . $stmt_update->error);
            }
            $stmt_update->close();

        } catch (Exception $e) {
             if ($conn->errno == 1062) { // Duplicate entry check
                 $message = "<div class='message error'>Error: Username, Employee ID, or Email already exists for another user.</div>";
             } else {
                 $message = "<div class='message error'>Error updating user: " . htmlspecialchars($e->getMessage()) . "</div>";
             }
             error_log("Edit User Error (ID: {$user_to_edit_id}): " . $e->getMessage());
        }
    } else {
        $message = "<div class='message error'>" . htmlspecialchars($edit_err) . "</div>";
    }
     // Repopulate form values after POST attempt (whether success or fail)
     $form_values = $_POST;
     $form_values['is_active'] = isset($_POST['is_active']) ? 1 : 0; // Ensure checkbox state retained

} else {
    // --- Fetch Existing User Data for Editing (Initial Load GET request) ---
    try {
        $sql_fetch = "SELECT username, role, first_name, last_name, employee_id, department, contact_number, email, license_number, specialty, is_active FROM users WHERE id = ?";
        $stmt_fetch = $conn->prepare($sql_fetch);
        if (!$stmt_fetch) throw new Exception("Prepare failed (Fetch User): " . $conn->error);

        $stmt_fetch->bind_param("i", $user_to_edit_id);
        if (!$stmt_fetch->execute()) throw new Exception("Execute failed (Fetch User): " . $stmt_fetch->error);

        $result = $stmt_fetch->get_result();
        if ($result->num_rows === 1) {
            $user_data = $result->fetch_assoc();
            $form_values = $user_data; // Populate form with fetched data
        } else {
            $message = "<div class='message error'>User with ID {$user_to_edit_id} not found.</div>";
            // Disable form or redirect if user not found?
        }
        $stmt_fetch->close();
    } catch (Exception $e) {
        $message = "<div class='message error'>Error fetching user details: " . htmlspecialchars($e->getMessage()) . "</div>";
        error_log("Fetch User for Edit Error (ID: {$user_to_edit_id}): " . $e->getMessage());
    }
}

// Close connection
if (isset($conn) && $conn instanceof mysqli) {
    closeDbConnection($conn);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit User - RTECES Admin</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
</head>
<body>
    <header class="main-header">
        <div class="header-content">
            <h1 class="header-title">RTECES</h1>
            <div class="user-info">
                <span><?php echo htmlspecialchars($admin_username); ?> (Admin)</span>
                | <a href="profile.php">My Profile</a>
                | <a href="admin_dashboard.php">Admin Dashboard</a>
                | <a href="logout.php" class="btn btn-logout">Logout</a>
            </div>
        </div>
        <div class="dashboard-subtitle">Edit User Details</div>
    </header>

    <div class="container small-container"> <!-- Use smaller container for forms -->
        <h2>Edit User: <?php echo htmlspecialchars($form_values['username'] ?? 'Not Found'); ?></h2>

        <?php echo $message; // Display feedback messages ?>

        <?php if ($user_data || $_SERVER["REQUEST_METHOD"] == "POST"): // Show form if data loaded or if submitting ?>
            <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>?user_id=<?php echo $user_to_edit_id; ?>" method="POST" class="edit-user-form">
                <input type="hidden" name="user_id" value="<?php echo $user_to_edit_id; ?>">

                 <div class="form-row">
                    <div class="input-group">
                        <label for="username">Username:*</label>
                        <input type="text" id="username" name="username" value="<?php echo htmlspecialchars($form_values['username']); ?>" required>
                    </div>
                     <div class="input-group">
                         <label>Password:</label>
                         <p style="padding: 10px; background-color: #eee; border-radius: 6px; font-size: 0.9em;">Password cannot be changed here. Use password reset function.</p>
                     </div>
                </div>
                 <div class="form-row">
                    <div class="input-group">
                        <label for="first_name">First Name:*</label>
                        <input type="text" id="first_name" name="first_name" value="<?php echo htmlspecialchars($form_values['first_name']); ?>" required>
                    </div>
                    <div class="input-group">
                        <label for="last_name">Last Name:*</label>
                        <input type="text" id="last_name" name="last_name" value="<?php echo htmlspecialchars($form_values['last_name']); ?>" required>
                    </div>
                 </div>
                  <div class="form-row">
                    <div class="input-group">
                        <label for="employee_id">Employee ID:*</label>
                        <input type="text" id="employee_id" name="employee_id" value="<?php echo htmlspecialchars($form_values['employee_id']); ?>" required>
                    </div>
                     <div class="input-group">
                        <label for="department">Department:</label>
                        <input type="text" id="department" name="department" value="<?php echo htmlspecialchars($form_values['department']); ?>">
                    </div>
                 </div>
                 <div class="form-row">
                    <div class="input-group">
                        <label for="contact_number">Contact Number:</label>
                        <input type="text" id="contact_number" name="contact_number" value="<?php echo htmlspecialchars($form_values['contact_number']); ?>">
                    </div>
                    <div class="input-group">
                        <label for="email">Email:*</label>
                        <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($form_values['email']); ?>" required>
                    </div>
                 </div>
                 <div class="form-row">
                    <div class="input-group">
                        <label for="license_number">License Number:</label>
                        <input type="text" id="license_number" name="license_number" value="<?php echo htmlspecialchars($form_values['license_number']); ?>">
                    </div>
                     <div class="input-group">
                        <label for="specialty">Specialty (Doctors):</label>
                        <input type="text" id="specialty" name="specialty" value="<?php echo htmlspecialchars($form_values['specialty']); ?>">
                    </div>
                 </div>
                <div class="form-row">
                    <div class="input-group">
                        <label for="role">Role:*</label>
                        <select id="role" name="role" required>
                            <option value="nurse" <?php echo ($form_values['role'] == 'nurse') ? 'selected' : ''; ?>>Nurse</option>
                            <option value="doctor" <?php echo ($form_values['role'] == 'doctor') ? 'selected' : ''; ?>>Doctor</option>
                            <option value="admin" <?php echo ($form_values['role'] == 'admin') ? 'selected' : ''; ?>>Admin</option>
                        </select>
                    </div>
                    <div class="input-group checkbox-group">
                        <label for="is_active">
                            <input type="checkbox" id="is_active" name="is_active" value="1" <?php echo ($form_values['is_active'] == 1) ? 'checked' : ''; ?>> Active Account
                        </label>
                    </div>
                </div>
                <button type="submit" name="update_user" class="btn">Update User Details</button>
                <a href="admin_dashboard.php" class="link-back" style="margin-left: 15px;">Cancel</a>
            </form>
        <?php else: ?>
            <p>Could not load user data. Please return to the admin dashboard.</p>
            <a href="admin_dashboard.php" class="btn">Back to Admin Dashboard</a>
        <?php endif; ?>
    </div>

    <footer>
        <p>&copy; <?php echo date("Y"); ?> RTECES - The Premier Medical Center</p>
    </footer>

     <!-- Reconnect to DB if needed by footer or other elements -->
     <?php // require_once 'db_setup.php'; // Might not be needed if connection closed earlier ?>
</body>
</html>

