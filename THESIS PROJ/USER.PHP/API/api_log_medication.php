<?php
// api/api_log_medication.php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
header('Content-Type: application/json');

// --- Response Helper Function ---
function send_json_response($success, $message, $data = []) {
    echo json_encode(['success' => $success, 'message' => $message, 'data' => $data]);
    exit;
}

// --- Security Check ---
if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true || $_SESSION["role"] !== 'nurse') {
    send_json_response(false, 'Unauthorized. Please log in again.');
}

require_once '../db_setup.php'; // Use ../
require_once '../audit_log_function.php'; // Use ../

if (!$conn) {
    error_log("Database connection failed in api_log_medication.php");
    send_json_response(false, 'Database connection error.');
}

// --- Get User Info ---
$nurse_id = $_SESSION["user_id"];
$nurse_username = $_SESSION["username"];
$patient_id = filter_input(INPUT_POST, 'patient_id', FILTER_VALIDATE_INT);
$prescription_id_to_log = filter_input(INPUT_POST, 'prescription_id', FILTER_VALIDATE_INT);

if (!$patient_id || !$prescription_id_to_log) {
    send_json_response(false, 'Invalid Patient or Prescription ID.');
}

try {
    // --- Handle Log Medication (Copied from original file) ---
    $med_name = filter_input(INPUT_POST, 'med_name', FILTER_SANITIZE_STRING);
    $med_dosage = filter_input(INPUT_POST, 'med_dosage', FILTER_SANITIZE_STRING);
    $med_route = filter_input(INPUT_POST, 'med_route', FILTER_SANITIZE_STRING);
    $log_notes = filter_input(INPUT_POST, 'log_notes', FILTER_SANITIZE_STRING);

    if ($med_name && $med_dosage) {
        $conn->begin_transaction();
        
        // 1. Insert into medication_logs
        $sql_log = "INSERT INTO medication_logs (patient_id, prescription_id, medication_name, dosage, route, administered_by_nurse_id, notes) VALUES (?, ?, ?, ?, ?, ?, ?)";
        $stmt_log = $conn->prepare($sql_log);
        if (!$stmt_log) throw new Exception("Prepare failed (log med): " . $conn->error);
        $stmt_log->bind_param("iisssis", $patient_id, $prescription_id_to_log, $med_name, $med_dosage, $med_route, $nurse_id, $log_notes);
        if (!$stmt_log->execute()) throw new Exception("Execute failed (log med): " . $stmt_log->error);
        $stmt_log->close();

        // 2. Update prescription status
        $sql_update = "UPDATE prescriptions SET status = 'administered' WHERE id = ? AND status = 'pending'";
        $stmt_update = $conn->prepare($sql_update);
        if (!$stmt_update) throw new Exception("Prepare failed (update presc): " . $conn->error);
        $stmt_update->bind_param("i", $prescription_id_to_log);
        if (!$stmt_update->execute()) throw new Exception("Execute failed (update presc): " . $stmt_update->error);
        $stmt_update->close();

        $conn->commit();
        
        log_audit($conn, $nurse_id, $nurse_username, 'LOG_MEDICATION', 'Patient', $patient_id, "Logged {$med_name} {$med_dosage}");
        send_json_response(true, 'Medication logged successfully.');
        
    } else {
        send_json_response(false, 'Invalid data for logging medication.');
    }

} catch (Exception $e) {
    $conn->rollback(); // Rollback on any error
    error_log("API Error (api_log_medication): " . $e->getMessage());
    send_json_response(false, 'An error occurred: ' . $e->getMessage());
}
closeDbConnection($conn);
?>
