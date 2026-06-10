<?php
// api/api_start_iv.php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
header('Content-Type: application/json');

function send_json_response($success, $message, $data = []) {
    echo json_encode(['success' => $success, 'message' => $message, 'data' => $data]);
    exit;
}

if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true || $_SESSION["role"] !== 'nurse') {
    send_json_response(false, 'Unauthorized.');
}

require_once '../db_setup.php';
require_once '../audit_log_function.php';

if (!$conn) { send_json_response(false, 'Database connection error.'); }

$nurse_id = $_SESSION["user_id"];
$nurse_username = $_SESSION["username"];
$patient_id = filter_input(INPUT_POST, 'patient_id', FILTER_VALIDATE_INT);

if (!$patient_id) { send_json_response(false, 'Invalid Patient ID.'); }

try {
    // These variables come from the HTML form and match correctly
    $iv_fluid_type = filter_input(INPUT_POST, 'iv_fluid_type', FILTER_SANITIZE_STRING);
    $iv_rate = filter_input(INPUT_POST, 'iv_rate', FILTER_SANITIZE_STRING);
    $iv_site = filter_input(INPUT_POST, 'iv_site', FILTER_SANITIZE_STRING);

    if (empty($iv_fluid_type) || empty($iv_rate) || empty($iv_site)) {
        send_json_response(false, 'Missing required IV fields.');
    }

    $sql = "INSERT INTO iv_infusions (
                patient_id, 
                started_by_user_id, 
                fluid_name, 
                rate, 
                site, 
                start_time
            ) VALUES (?, ?, ?, ?, ?, NOW())";
            
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
    
    $stmt->bind_param("iisss", $patient_id, $nurse_id, $iv_fluid_type, $iv_rate, $iv_site);
    
    if ($stmt->execute()) {
        log_audit($conn, $nurse_id, $nurse_username, 'START_IV', 'Patient', $patient_id, "IV Started: {$iv_fluid_type} at {$iv_site}");
        send_json_response(true, 'IV infusion started.');
    } else {
        throw new Exception("Execute failed: " . $stmt->error);
    }
    $stmt->close();

} catch (Exception $e) {
    send_json_response(false, 'Error starting IV: ' . $e->getMessage());
}

if (isset($conn)) $conn->close();
?>