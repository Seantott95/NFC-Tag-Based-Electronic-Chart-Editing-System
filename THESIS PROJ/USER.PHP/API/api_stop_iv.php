<?php
// api/api_stop_iv.php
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
$iv_infusion_id = filter_input(INPUT_POST, 'iv_infusion_id', FILTER_VALIDATE_INT);

if (!$patient_id || !$iv_infusion_id) {
    send_json_response(false, 'Invalid Patient or IV ID.');
}

try {
    $sql = "UPDATE iv_infusions SET stop_time = NOW(), stopped_by_user_id = ? WHERE id = ? AND patient_id = ? AND stop_time IS NULL";
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
    
    $stmt->bind_param("iii", $nurse_id, $iv_infusion_id, $patient_id);
    
    if ($stmt->execute()) {
        if ($stmt->affected_rows > 0) {
            log_audit($conn, $nurse_id, $nurse_username, 'STOP_IV', 'Patient', $patient_id, "IV (ID: {$iv_infusion_id}) stopped.");
            send_json_response(true, 'IV infusion stopped.');
        } else {
            send_json_response(false, 'IV already stopped or not found.');
        }
    } else {
        throw new Exception("Execute failed: " . $stmt->error);
    }
    $stmt->close();

} catch (Exception $e) {
    error_log("API Error (api_stop_iv): " . $e->getMessage());
    send_json_response(false, 'An error occurred: ' . $e->getMessage());
}
closeDbConnection($conn);
?>
