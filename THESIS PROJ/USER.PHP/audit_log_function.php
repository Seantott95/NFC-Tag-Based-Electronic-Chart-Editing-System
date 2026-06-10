<?php
// Function to log audit trail events to the database
// Should be included via require_once in files that need to log actions.

/**
 * Logs an action to the audit_log table.
 *
 * @param mysqli $db_conn The database connection object.
 * @param int|null $user_id The ID of the user performing the action (null if system or unknown).
 * @param string|null $username The username of the user performing the action (null if system or unknown).
 * @param string $action_type A short code describing the action (e.g., 'LOGIN_SUCCESS', 'ADD_USER', 'EDIT_PATIENT').
 * @param string|null $target_type The type of object being acted upon (e.g., 'User', 'Patient', 'Prescription', 'System').
 * @param int|null $target_id The ID of the object being acted upon (if applicable).
 * @param string|null $details Additional descriptive text about the action.
 * @return bool True on success, False on failure.
 */
function log_audit($db_conn, $user_id, $username, $action_type, $target_type = null, $target_id = null, $details = null) {
    // Basic check for valid connection
    if (!$db_conn || $db_conn->connect_error) {
        error_log("Audit Log Error: Invalid database connection provided to log_audit function.");
        return false;
    }

    // Get user's IP address - handle potential proxy situations if necessary
    $ip_address = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
    if (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip_address = filter_var($_SERVER['HTTP_X_FORWARDED_FOR'], FILTER_VALIDATE_IP) ?: $ip_address;
    } elseif (isset($_SERVER['HTTP_CLIENT_IP'])) {
        $ip_address = filter_var($_SERVER['HTTP_CLIENT_IP'], FILTER_VALIDATE_IP) ?: $ip_address;
    }

    // Sanitize inputs slightly (more robust sanitization might be needed depending on context)
    $action_type_clean = substr(preg_replace('/[^A-Z0-9_]/', '', strtoupper($action_type)), 0, 100); // Allow uppercase, numbers, underscore
    $target_type_clean = $target_type ? substr(preg_replace('/[^A-Za-z0-9_]/', '', $target_type), 0, 50) : null;
    $details_clean = $details ? substr(htmlspecialchars($details, ENT_QUOTES, 'UTF-8'), 0, 1000) : null; // Basic HTML escaping for details

    // Use prepared statement to prevent SQL injection in audit log
    $sql = "INSERT INTO audit_log (user_id, username, action_type, target_type, target_id, details, ip_address)
            VALUES (?, ?, ?, ?, ?, ?, ?)";

    $stmt = $db_conn->prepare($sql);

    // Check if statement preparation was successful
    if ($stmt === false) {
        error_log("Audit Log Error: Prepare statement failed: " . $db_conn->error);
        return false;
    }

    // Bind parameters - use appropriate types (i for integer, s for string)
    // Need to handle null values correctly for bind_param
    $null_user_id = $user_id === null ? null : (int)$user_id;
    $null_username = $username === null ? null : (string)$username;
    $null_target_id = $target_id === null ? null : (int)$target_id;

    // Correct binding types: i s s s i s s
    $stmt->bind_param("isssiss",
        $null_user_id,
        $null_username,
        $action_type_clean,
        $target_type_clean,
        $null_target_id,
        $details_clean,
        $ip_address
    );

    // Execute the statement
    if ($stmt->execute()) {
        $stmt->close();
        return true; // Log successful
    } else {
        // Log error if execution fails
        error_log("Audit Log Error: Execute statement failed: " . $stmt->error);
        $stmt->close();
        return false; // Log failed
    }
}

?>

