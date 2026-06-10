<?php
// api/api_add_io.php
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
    $shift_date = filter_input(INPUT_POST, 'shift_date', FILTER_SANITIZE_STRING);
    $shift_time = filter_input(INPUT_POST, 'shift_time', FILTER_SANITIZE_STRING);
    // --- FIX: Now looking for 'entry_type' instead of 'type' ---
    $entry_type = filter_input(INPUT_POST, 'entry_type', FILTER_SANITIZE_STRING);
    $volume_ml = filter_input(INPUT_POST, 'volume_ml', FILTER_VALIDATE_INT);

    if (empty($shift_date) || empty($shift_time) || empty($entry_type) || $volume_ml === false) {
        send_json_response(false, 'Missing required I&O fields.');
    }

    $sql = "INSERT INTO intake_output (patient_id, recorded_by_user_id, shift_date, shift_time, entry_type, volume_ml, recorded_at) VALUES (?, ?, ?, ?, ?, ?, NOW())";
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new Exception("Prepare failed: ". $conn->error);
    
    // Updated bind param to use $entry_type
    $stmt->bind_param("iisssi", $patient_id, $nurse_id, $shift_date, $shift_time, $entry_type, $volume_ml);
    
    if ($stmt->execute()) {
        log_audit($conn, $nurse_id, $nurse_username, 'ADD_IO', 'Patient', $patient_id, "I&O Recorded: {$entry_type} {$volume_ml}ml");
        send_json_response(true, 'I&O recorded successfully.');
    } else {
        throw new Exception("Execute failed: " . $stmt->error);
    }
    $stmt->close();
} catch (Exception $e) {
    send_json_response(false, 'Error adding I&O: ' . $e->getMessage());
}

if (isset($conn)) $conn->close();
?>