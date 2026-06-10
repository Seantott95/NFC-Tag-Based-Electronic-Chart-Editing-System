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

// Include database connection (needed to fetch full details)
require_once 'db_setup.php'; // Or db_connect.php

$user_id = $_SESSION["user_id"];
$username = $_SESSION["username"];
$role = $_SESSION["role"];
$user_details = null;
$message = '';

// Fetch full user details from the database
try {
    $sql = "SELECT first_name, last_name, employee_id, department, contact_number, email, license_number, specialty, is_active, created_at, last_login
            FROM users WHERE id = ?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);

    $stmt->bind_param("i", $user_id);
    if (!$stmt->execute()) throw new Exception("Execute failed: " . $stmt->error);

    $result = $stmt->get_result();
    if ($result->num_rows === 1) {
        $user_details = $result->fetch_assoc();
    } else {
        // Should not happen for a logged-in user, but handle defensively
        $message = "<div class='message error'>Could not retrieve your profile details. Please log out and back in.</div>";
        error_log("Profile Error: User ID {$user_id} not found in database.");
    }
    $stmt->close();
} catch (Exception $e) {
    $message = "<div class='message error'>Error loading profile: " . htmlspecialchars($e->getMessage()) . "</div>";
    error_log("Profile Page Error: " . $e->getMessage());
}

// Close connection
if (isset($conn) && $conn instanceof mysqli) {
    closeDbConnection($conn);
}

// Function to determine dashboard URL based on role
function getDashboardUrl($userRole) {
    switch ($userRole) {
        case 'admin': return 'admin_dashboard.php';
        case 'doctor': return 'doctor_dashboard.php';
        case 'nurse': return 'nurse_dashboard.php';
        default: return 'login.php'; // Fallback
    }
}
$dashboard_url = getDashboardUrl($role);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile - RTECES</title>
    <link rel="stylesheet" href="style.css">
     <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
</head>
<body>
    <header class="main-header">
        <div class="header-content">
            <h1 class="header-title">RTECES</h1>
            <div class="user-info">
                <span><?php echo htmlspecialchars($username); ?> (<?php echo ucfirst(htmlspecialchars($role)); ?>)</span>
                 | <a href="<?php echo $dashboard_url; ?>">Dashboard</a>
                 | <a href="logout.php" class="btn btn-logout">Logout</a>
            </div>
        </div>
         <div class="dashboard-subtitle">User Profile</div>
    </header>

    <div class="container small-container profile-container"> <!-- Specific class for profile styling -->
        <h2><i class="fas fa-id-card"></i> Your Profile Information</h2>

        <?php echo $message; ?>

        <?php if ($user_details): ?>
            <div class="profile-details">
                <p><strong>Username:</strong> <?php echo htmlspecialchars($username); ?></p>
                <p><strong>Role:</strong> <?php echo ucfirst(htmlspecialchars($role)); ?></p>
                <hr>
                <p><strong>Full Name:</strong> <?php echo htmlspecialchars($user_details['first_name'] ?? 'N/A') . ' ' . htmlspecialchars($user_details['last_name'] ?? ''); ?></p>
                <p><strong>Employee ID:</strong> <?php echo htmlspecialchars($user_details['employee_id'] ?? 'N/A'); ?></p>
                <p><strong>Department:</strong> <?php echo htmlspecialchars($user_details['department'] ?? 'N/A'); ?></p>
                <p><strong>Email:</strong> <?php echo htmlspecialchars($user_details['email'] ?? 'N/A'); ?></p>
                <p><strong>Contact Number:</strong> <?php echo htmlspecialchars($user_details['contact_number'] ?? 'N/A'); ?></p>
                <?php if (!empty($user_details['license_number'])): ?>
                    <p><strong>License Number:</strong> <?php echo htmlspecialchars($user_details['license_number']); ?></p>
                <?php endif; ?>
                <?php if ($role === 'doctor' && !empty($user_details['specialty'])): ?>
                    <p><strong>Specialty:</strong> <?php echo htmlspecialchars($user_details['specialty']); ?></p>
                <?php endif; ?>
                 <hr>
                 <p><strong>Account Status:</strong> <?php echo $user_details['is_active'] ? '<span class="status-active">Active</span>' : '<span class="status-inactive">Inactive</span>'; ?></p>
                 <p><strong>Member Since:</strong> <?php echo htmlspecialchars($user_details['created_at'] ? date('Y-m-d', strtotime($user_details['created_at'])) : 'N/A'); ?></p>
                 <p><strong>Last Login:</strong> <?php echo htmlspecialchars($user_details['last_login'] ? date('Y-m-d H:i:s', strtotime($user_details['last_login'])) : 'Never'); ?></p>
                 <hr>
                 <div class="profile-actions">
                     <a href="change_password.php" class="btn"><i class="fas fa-key"></i> Change Password</a>
                     <!-- Add Edit Profile link if needed -->
                     <!-- <a href="edit_profile.php" class="btn btn-secondary">Edit Profile Details</a> -->
                 </div>

            </div>
        <?php endif; ?>

        <div style="margin-top: 20px;">
             <a href="<?php echo $dashboard_url; ?>" class="link-back"><i class="fas fa-arrow-left"></i> Back to Dashboard</a>
        </div>

    </div>

    <footer>
        <p>&copy; <?php echo date("Y"); ?> RTECES - The Premier Medical Center</p>
    </footer>
</body>
</html>

