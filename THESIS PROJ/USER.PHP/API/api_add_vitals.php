<?php
// api/api_add_vitals.php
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

require_once '../db_setup.php'; // Use ../ to go up one directory
require_once '../audit_log_function.php'; // Use ../

if (!$conn) {
    error_log("Database connection failed in api_add_vitals.php");
    send_json_response(false, 'Database connection error.');
}

// --- Get User Info ---
$nurse_id = $_SESSION["user_id"];
$nurse_username = $_SESSION["username"];
$patient_id = filter_input(INPUT_POST, 'patient_id', FILTER_VALIDATE_INT);

if (!$patient_id) {
    send_json_response(false, 'Invalid Patient ID.');
}

try {
    // --- Handle Add Vitals (Copied from original file) ---
    $bp = filter_input(INPUT_POST, 'bp', FILTER_SANITIZE_STRING);
    $hr = filter_input(INPUT_POST, 'hr', FILTER_VALIDATE_INT, ['options' => ['default' => null, 'min_range' => 0]]);
    $temp = filter_input(INPUT_POST, 'temp', FILTER_VALIDATE_FLOAT, ['options' => ['default' => null]]);
    $rr = filter_input(INPUT_POST, 'rr', FILTER_VALIDATE_INT, ['options' => ['default' => null, 'min_range' => 0]]);
    $spo2 = filter_input(INPUT_POST, 'spo2', FILTER_VALIDATE_INT, ['options' => ['default' => null, 'min_range' => 0, 'max_range' => 100]]);
    $pain = filter_input(INPUT_POST, 'pain', FILTER_VALIDATE_INT, ['options' => ['default' => null, 'min_range' => 0, 'max_range' => 10]]);

    $sql_vitals = "INSERT INTO vital_signs (patient_id, recorded_by_user_id, blood_pressure, heart_rate, temperature, respiratory_rate, oxygen_saturation, pain_scale) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
    $stmt_vitals = $conn->prepare($sql_vitals);
    if (!$stmt_vitals) throw new Exception("Prepare failed (Add Vitals): " . $conn->error);
    
    $stmt_vitals->bind_param("iisidiii", $patient_id, $nurse_id, $bp, $hr, $temp, $rr, $spo2, $pain);
    
    if ($stmt_vitals->execute()) {
        log_audit($conn, $nurse_id, $nurse_username, 'ADD_VITALS', 'Patient', $patient_id, "Vitals recorded (BP: {$bp}, HR: {$hr})");
        send_json_response(true, 'New vital signs recorded.');
    } else {
        throw new Exception("Execute failed (Add Vitals): " . $stmt_vitals->error);
    }
    $stmt_vitals->close();

} catch (Exception $e) {
    error_log("API Error (api_add_vitals): " . $e->getMessage());
    send_json_response(false, 'An error occurred: ' . $e->getMessage());
}
closeDbConnection($conn);
?>
